<?php

namespace App\Services\Backup;

use App\Jobs\ScheduledBackup;
use App\Repositories\BackupRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;
use Throwable;

class BackupScheduler
{
    public const ZONE = 'Asia/Taipei';

    private const MINUTES = ['twice' => 720, 'daily' => 1440, 'weekly' => 10080];

    private const RETRY_MINUTES = [5, 15];

    public function __construct(private BackupRepository $store, private ManualBackupService $backup) {}

    private function first(array $schedule): CarbonImmutable
    {
        $now = CarbonImmutable::now(self::ZONE);
        $due = $now->setTimeFromTimeString($schedule['time']);
        if ($schedule['frequency'] === 'weekly') {
            $due = $due->addDays(((int) $schedule['weekday'] - $due->dayOfWeek + 7) % 7);
        } elseif ($schedule['frequency'] === 'twice') {
            $due = $due->subHours(12);
        }
        while ($due->lt($now)) {
            $due = $due->addMinutes(self::MINUTES[$schedule['frequency']]);
        }

        return $due->utc();
    }

    public function preview(array $schedule): array
    {
        $due = CarbonImmutable::parse($schedule['next_due']);

        return array_map(fn ($i) => $due->addMinutes($i * self::MINUTES[$schedule['frequency']])
            ->tz(self::ZONE)->format('m/d H:i'), [0, 1, 2]);
    }

    public function save(array $settings, int $actor, ?string $id = null): void
    {
        $editing = $id !== null;
        $id ??= (string) Str::uuid();
        $this->store->synchronized('schedule-'.$id, function () use ($settings, $actor, $id, $editing) {
            $old = $editing ? $this->store->get('schedules', $id) : [];
            foreach ($settings['destinations'] as $key) {
                if (! ($this->store->get('destinations', $key)['enabled'] ?? true)) {
                    throw ValidationException::withMessages(['destinations' => '所選目的地已停用。']);
                }
            }
            $settings['frequency'] ??= $settings['mode'] === 'base' ? 'weekly' : 'twice';
            $this->store->save('schedules', $settings + ['id' => $id, 'actor' => $actor,
                'enabled' => $old['enabled'] ?? true, 'created_at' => $old['created_at'] ?? now()->utc()->toIso8601String(),
                'next_due' => $this->first($settings)->toIso8601String()]);
        });
    }

    public function toggle(string $id, bool $enabled): void
    {
        $this->store->synchronized('schedule-'.$id, function () use ($id, $enabled) {
            $s = $this->store->get('schedules', $id);
            if ($s['enabled'] === $enabled) {
                return;
            }
            $s['enabled'] = $enabled;
            if ($enabled) {
                $s['next_due'] = $this->first($s)->toIso8601String();
            }
            $this->store->save('schedules', $s);
        });
    }

    private function claim(string $id): void
    {
        $this->store->synchronized('schedule-'.$id, function () use ($id) {
            $s = $this->store->get('schedules', $id);
            $first = CarbonImmutable::parse($s['next_due']);
            $now = CarbonImmutable::now('UTC');
            if (! $s['enabled'] || $first->gt($now)) {
                return;
            }
            $minutes = self::MINUTES[$s['frequency']];
            $missed = intdiv($now->timestamp - $first->timestamp, $minutes * 60);
            $due = $first->addMinutes($missed * $minutes);
            $slot = Uuid::uuid5($id, $due->toIso8601String())->toString();
            // Persist the slot first. Replaying after a crash derives the same ID.
            if (! is_file($this->store->directory('slots').'/'.$slot.'.json')) {
                $this->store->save('slots', ['id' => $slot, 'schedule_id' => $id, 'name' => $s['name'],
                    'actor' => $s['actor'], 'mode' => $s['mode'], 'destinations' => $s['destinations'],
                    'due' => $due->toIso8601String(), 'missed' => $missed, 'first_due' => $s['next_due'],
                    'created_at' => $now->toIso8601String(), 'status' => 'pending', 'attempt' => 1,
                    'run' => $slot, 'next_try' => $now->toIso8601String(), 'notices' => []]);
            }
            $s['next_due'] = $due->addMinutes($minutes)->toIso8601String();
            $this->store->save('schedules', $s);
        });
    }

    public function tick(): void
    {
        foreach ($this->store->records('schedules') as $s) {
            if ($s['enabled'] && ! CarbonImmutable::parse($s['next_due'])->isFuture()) {
                $this->claim($s['id']);
            }
        }
        foreach ($this->store->records('slots') as $slot) {
            if ($slot['status'] === 'pending' || $slot['notices']) {
                $this->dispatchSlot($slot['id']);
            }
        }
    }

    private function dispatchSlot(string $id): void
    {
        $attempt = $this->store->synchronized('slot-'.$id, function () use ($id) {
            $slot = $this->store->get('slots', $id);
            $this->sendNotices($slot);
            if ($slot['status'] !== 'pending' || CarbonImmutable::parse($slot['next_try'])->isFuture()) {
                return null;
            }
            // Redeliver a lost queue message after five minutes. The job checks its attempt under lock.
            $slot['next_try'] = now()->utc()->addMinutes(5)->toIso8601String();
            $this->store->save('slots', $slot);

            return $slot['attempt'];
        }, false);
        if ($attempt === null) {
            return;
        }
        try {
            if (in_array(config('queue.default'), ['null', 'deferred', 'sync'], true)) {
                throw new \RuntimeException('Background queue required');
            }
            dispatch(new ScheduledBackup($id, $attempt));
        } catch (Throwable) {
            $this->store->synchronized('slot-'.$id, function () use ($id, $attempt) {
                $slot = $this->store->get('slots', $id);
                if ($slot['status'] === 'pending' && $slot['attempt'] === $attempt && empty($slot['dispatch_warning'])) {
                    $slot['dispatch_warning'] = true;
                    $slot['notices'][] = '佇列派送失敗，五分鐘後重試。';
                    $this->store->save('slots', $slot);
                }
            });
        }
    }

    public function execute(string $id, int $attempt): void
    {
        $this->store->synchronized('slot-'.$id, function () use ($id, $attempt) {
            $slot = $this->store->get('slots', $id);
            if ($slot['status'] !== 'pending' || $slot['attempt'] !== $attempt) {
                return;
            }
            $run = [];
            try {
                $this->backup->start($slot['run'], $slot['destinations'], $slot['actor'],
                    now(self::ZONE)->addDays(30)->toDateString(), $slot['mode'],
                    ['id' => $slot['schedule_id'], 'slot' => $id, 'due' => $slot['due'], 'attempt' => $attempt]);
                $this->backup->execute($slot['run']);
                $run = $this->store->get('runs', $slot['run']);
            } catch (Throwable $e) {
                report($e);
                $run['error'] = $e instanceof ValidationException
                    ? (collect($e->errors())->flatten()->first() ?? '排程設定驗證失敗。')
                    : '請檢查目的地設定與備份工作紀錄。';
            }
            $slot['attempts'][] = ['attempt' => $attempt, 'run' => $slot['run'], 'at' => now()->utc()->toIso8601String(),
                'status' => $run['status'] ?? 'failed'];
            if (($run['status'] ?? '') === 'verified') {
                $slot['status'] = 'verified';
                if ($attempt > 1) {
                    $slot['notices'][] = "第 {$attempt} 次執行已恢復，所有目的地皆已驗證。";
                }
            } else {
                $delay = self::RETRY_MINUTES[$attempt - 1] ?? null;
                $detail = $delay ? "{$delay} 分鐘後重試。" : '自動重試已用盡，請檢查備份中心。';
                $errors = [];
                foreach ($run['destinations'] ?? [] as $destination) {
                    if (isset($destination['error'])) {
                        $errors[] = $destination['name'].'：'.$destination['error'];
                    }
                }
                $slot['last_error'] = $run['error'] ?? implode('、', $errors);
                $slot['notices'][] = "第 {$attempt} 次執行失敗，批次 {$slot['run']}。".$slot['last_error'].$detail;
                if ($delay === null) {
                    $slot['status'] = 'failed';
                } else {
                    $slot['attempt']++;
                    $slot['next_try'] = now()->utc()->addMinutes($delay)->toIso8601String();
                    if (empty($run['can_retry'])) {
                        $slot['run'] = Uuid::uuid5($id, 'attempt-'.$slot['attempt'])->toString();
                    }
                }
            }
            $this->store->save('slots', $slot);
        });
    }

    private function sendNotices(array &$slot): void
    {
        $address = config('backup.operations_email');
        if (! $address) {
            return;
        }
        while ($slot['notices']) {
            try {
                $sent = Mail::raw($slot['notices'][0]."\n排程時段（UTC） ".$slot['due']."\n時段編號 ".$slot['id'],
                    fn ($message) => $message->to($address)->subject('CITS 排程備份：'.$slot['name']));
                if (! $sent) {
                    return;
                }
            } catch (Throwable $e) {
                report($e);

                return;
            }
            array_shift($slot['notices']);
            $this->store->save('slots', $slot);
        }
    }
}
