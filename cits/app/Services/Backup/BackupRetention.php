<?php

namespace App\Services\Backup;

use App\Repositories\BackupRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

class BackupRetention
{
    public function __construct(private BackupRepository $store, private BackupLineage $lineage, private BackupTransport $transport) {}

    private function today(): string
    {
        return now(BackupScheduler::ZONE)->toDateString();
    }

    public function calendar(): void
    {
        $this->store->synchronized('capture', fn () => $this->markMonths(), false);
    }

    /** Called under the same lock as capture, extensions and cleanup. */
    private function markMonths(): void
    {
        $runs = array_column($this->store->records('runs'), null, 'id');
        $selected = $latest = [];
        $current = substr($this->today(), 0, 7);
        foreach ($runs as $id => $run) {
            if (isset($run['month_end'])) {
                $selected[$run['month_end']] = true;
            }
            if (empty($run['data_at'])) {
                continue;
            }
            $at = CarbonImmutable::parse($run['data_at'])->tz(BackupScheduler::ZONE);
            $month = $at->format('Y-m');
            if ($month >= $current) {
                continue;
            }
            foreach ($run['destinations'] as $key => $copy) {
                if ($copy['status'] !== 'verified' || empty($copy['verified_at']) ||
                    CarbonImmutable::parse($copy['verified_at'])->gt($at->endOfMonth()) ||
                    (isset($copy['base_id']) && ($runs[$copy['base_id']]['destinations'][$key]['status'] ?? null) !== 'verified')) {
                    continue;
                }
                if (! isset($latest[$month]) || [$at->timestamp, $id] > $latest[$month]) {
                    $latest[$month] = [$at->timestamp, $id];
                }
                break;
            }
        }
        foreach ($latest as $month => [, $id]) {
            if (! isset($selected[$month])) {
                $run = $runs[$id];
                $run['month_end'] = $month;
                $until = CarbonImmutable::parse($month.'-01', BackupScheduler::ZONE)->addMonthsNoOverflow(6)->endOfMonth()->toDateString();
                $run['expires'] = max($until, $run['expires']);
                $this->saveExpiry($run);
            }
        }
    }

    public function extend(string $id, string $until, int $actor): void
    {
        $this->store->synchronized('capture', function () use ($id, $until, $actor) {
            $run = $this->store->get('runs', $id);
            $states = array_column($run['destinations'], 'status');
            abort_unless($until > $run['expires'] && in_array('verified', $states, true) && ! in_array('cleaning', $states, true), 409);
            $run['extensions'][] = ['from' => $run['expires'], 'until' => $until, 'actor' => $actor, 'at' => now()->utc()->toIso8601String()];
            $run['expires'] = $until;
            $this->saveExpiry($run);
        });
    }

    private function saveExpiry(array $run): void
    {
        $fresh = $this->store->get('runs', $run['id']);
        $run['destinations'] = $fresh['destinations'];
        $this->store->save('runs', $run);
        foreach ($run['destinations'] as $key => $copy) {
            if ($copy['status'] === 'verified' && isset($copy['base_id'])) {
                $base = $this->store->get('runs', $copy['base_id']);
                $base['destinations'][$key]['required_until'] = max($base['destinations'][$key]['required_until'] ?? '', $run['expires']);
                $this->store->save('runs', $base);
            }
        }
    }

    private function eligible(array $run, string $key, array $runs, array $current): bool
    {
        $copy = $run['destinations'][$key];
        $today = $this->today();
        if ($copy['status'] !== 'verified' || ! empty($run['can_retry']) ||
            ! in_array($run['status'], ['verified', 'partial', 'failed'], true) ||
            max($run['expires'], $copy['required_until'] ?? '') >= $today) {
            return false;
        }
        // Preserve a potential month-end selection until the month is actually closed.
        if (isset($run['data_at']) && CarbonImmutable::parse($run['data_at'])->tz(BackupScheduler::ZONE)->format('Y-m') === substr($today, 0, 7)) {
            return false;
        }
        if (($copy['type'] ?? '') === 'base' && isset($current[$key]) &&
            ($this->lineage->active($runs, $current[$key])['id'] ?? null) === $run['id']) {
            return false;
        }
        foreach ($runs as $child) {
            // One frozen capture can publish identical object names to two connection aliases.
            // Never delete a shared path through just one approved destination.
            if ($child['id'] === $run['id']) {
                foreach ($child['destinations'] as $otherKey => $other) {
                    if ($key !== $otherKey && $copy['folder'] === $other['folder'] &&
                        ($copy['object_id'] ?? null) === ($other['object_id'] ?? null) &&
                        ($copy['protocol'] ?? null) === ($other['protocol'] ?? null) &&
                        (empty($copy['credential_id']) || empty($other['credential_id']) ||
                        ($copy['endpoint'] ?? null) === ($other['endpoint'] ?? null))) {
                        return false;
                    }
                }
            }
            $ref = $child['destinations'][$key] ?? [];
            // Also retain dependencies of expired copies pending approval or remote unlock.
            if (($ref['base_id'] ?? null) === $run['id'] && ($ref['status'] !== 'cleaned') &&
                ($ref['status'] === 'verified' || $ref['status'] === 'cleaning' || ! empty($child['can_retry']))) {
                return false;
            }
        }

        return true;
    }

    public function preview(int $actor): array
    {
        return $this->store->synchronized('capture', function () use ($actor) {
            $this->markMonths();
            $runs = $this->store->records('runs');
            $current = array_column($this->store->records('destinations'), null, 'id');
            $batch = ['id' => (string) Str::uuid(), 'created_at' => now()->utc()->toIso8601String(),
                'preview_by' => $actor, 'status' => 'preview', 'items' => []];
            foreach ($runs as $run) {
                foreach ($run['destinations'] as $key => $copy) {
                    if ($this->eligible($run, $key, $runs, $current)) {
                        $batch['items'][] = ['run' => $run['id'], 'destination' => $key, 'name' => $copy['name'],
                            'object' => $copy['object_id'] ?? $run['id'], 'base' => $copy['base_id'] ?? null,
                            'expires' => $run['expires'], 'required_until' => $copy['required_until'] ?? null,
                            'bytes' => $copy['bytes'] ?? $run['bytes'], 'result' => 'pending'];
                    }
                }
            }
            $this->store->save('cleanup', $batch);

            return $batch;
        });
    }

    private function stillIntact(array $run, array $copy, string $object): bool
    {
        $package = $copy + $run;
        if (! isset($package['sha256'], $package['key_id'])) {
            return false;
        }
        $temp = $this->store->directory('probes').'/'.Str::uuid();
        try {
            $remote = $this->transport->remote($copy, $object);
            $this->transport->retrieve($remote, $temp, $package['sha256'], $copy);
            $this->transport->transfer($remote.'.verified.json', $temp, $copy);
            $receipt = json_decode(file_get_contents($temp), true, flags: JSON_THROW_ON_ERROR);

            return ($receipt['id'] ?? null) === $run['id'] && ($receipt['sha256'] ?? null) === $package['sha256']
                && ($receipt['key_id'] ?? null) === $package['key_id'];
        } catch (Throwable) {
            return false;
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }

    public function approve(string $id, int $actor): void
    {
        $this->store->synchronized('capture', function () use ($id, $actor) {
            $this->markMonths();
            $batch = $this->store->get('cleanup', $id);
            if ($batch['status'] === 'complete') {
                return;
            }
            $batch['approved_by'] ??= $actor;
            $batch['approved_at'] ??= now()->utc()->toIso8601String();
            $batch['status'] = 'approved';
            $this->store->save('cleanup', $batch);
            $runs = array_column($this->store->records('runs'), null, 'id');
            $current = array_column($this->store->records('destinations'), null, 'id');
            foreach ($batch['items'] as &$item) {
                if (! in_array($item['result'], ['pending', 'retry'], true)) {
                    continue;
                }
                $run = &$runs[$item['run']];
                $key = $item['destination'];
                $copy = $run['destinations'][$key];
                $resume = ($copy['cleanup_id'] ?? null) === $id && $copy['status'] === 'cleaning';
                try {
                    if (($copy['cleanup_id'] ?? null) === $id && $copy['status'] === 'cleaned') {
                        $item['result'] = 'cleaned';
                    } elseif (! $resume && ($run['expires'] !== $item['expires'] ||
                        ($copy['required_until'] ?? null) !== ($item['required_until'] ?? null) || ! $this->eligible($run, $key, $runs, $current))) {
                        $item['result'] = '保留期限、狀態或相依關係已變更';
                    } elseif (! $this->transport->removable(array_replace($copy, ['check_lock' => ! empty($copy['check_lock']) || ! empty($current[$key]['check_lock'])]), $item['object'])) {
                        $item['result'] = $resume ? 'retry' : '遠端仍鎖定或無法確認解鎖';
                    } else {
                        $run['destinations'][$key]['cleanup_id'] = $id;
                        $run['destinations'][$key]['status'] = 'cleaning';
                        $this->store->save('runs', $run);
                        if (empty($item['payload_removed'])) {
                            $this->transport->removeObject($copy, $item['object'], false);
                            $item['payload_removed'] = true;
                            $this->store->save('cleanup', $batch);
                        }
                        $this->transport->removeObject($copy, $item['object'], true);
                        $run['destinations'][$key]['status'] = 'cleaned';
                        if (! in_array('verified', array_column($run['destinations'], 'status'), true)) {
                            $run['status'] = 'cleaned';
                        } else {
                            $run['status'] = 'partial';
                        }
                        $this->store->save('runs', $run);
                        $item['result'] = 'cleaned';
                    }
                } catch (Throwable $e) {
                    report($e);
                    $item['result'] = 'retry';
                    if (empty($item['payload_removed']) && $run['destinations'][$key]['status'] === 'cleaning' &&
                        $this->stillIntact($run, $copy, $item['object'])) {
                        $run['destinations'][$key]['status'] = 'verified';
                        unset($run['destinations'][$key]['cleanup_id']);
                        $this->store->save('runs', $run);
                        $item['result'] = '移除失敗；已讀回確認副本與驗證清單仍在';
                    }
                }
                unset($run);
                $this->store->save('cleanup', $batch);
            }
            unset($item);
            $batch['status'] = in_array('retry', array_column($batch['items'], 'result'), true) ? 'approved' : 'complete';
            $this->store->save('cleanup', $batch);
        });
    }
}
