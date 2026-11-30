<?php

namespace App\Services\Backup;

use App\Repositories\BackupRepository;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class BackupCapacity
{
    public function __construct(private BackupRepository $store, private BackupTransport $transport) {}

    /** The capture lock serializes competing writes from this installation. */
    public function beforeWrite(array $destination, int $additional, string $run): void
    {
        $current = $this->store->get('destinations', $destination['id']);
        if (($current['scope'] ?? null) === ($destination['scope'] ?? null)) {
            $destination['limit_bytes'] = $current['limit_bytes'] ?? null;
        }
        if (! empty($destination['limit_bytes'])) {
            $this->measure($destination, $additional, $run);
        }
    }

    private function measure(array $destination, int $additional = 0, ?string $run = null): void
    {
        $id = $destination['id'];
        $this->store->synchronized('capacity-'.$id, function () use ($destination, $id, $additional, $run) {
            $file = $this->store->directory('capacity').'/'.$id.'.json';
            $state = is_file($file) ? $this->store->get('capacity', $id) : [
                'id' => $id, 'created_at' => now()->utc()->toIso8601String(), 'pending' => []];
            $limit = (int) $destination['limit_bytes'];
            try {
                $used = $this->transport->usage($destination);
            } catch (Throwable) {
                if (empty($state['error'])) {
                    $state['pending'][] = $destination['name'].'：無法量測容量，已設上限的寫入將暫停。';
                }
                $state['error'] = true;
                $this->store->save('capacity', $state);
                throw new RuntimeException('無法量測容量。');
            }
            $level = $used >= ceil($limit * .9) ? 90 : ($used >= ceil($limit * .8) ? 80 : 0);
            if ($level > ($state['level'] ?? 0)) {
                $state['pending'][] = $destination['name'].'：用量 '.$used.' / '.$limit.' bytes，'.($level === 90 ? '90% 嚴重告警' : '80% 預警').'。';
            }
            $state = array_replace($state, ['used' => $used, 'limit' => $limit, 'level' => $level, 'error' => false,
                'measured_at' => now()->utc()->toIso8601String()]);
            $blocked = $run !== null && $additional > 0 && $additional > $limit - $used;
            if ($blocked && ($state['blocked_run'] ?? null) !== $run) {
                $state['blocked_run'] = $run;
                $state['pending'][] = $destination['name']."：批次 {$run} 預估新增 {$additional} bytes，超過容量上限，已暫停此處寫入。";
            }
            $this->store->save('capacity', $state);
            if ($blocked) {
                throw new RuntimeException('本批預估用量超過容量上限。');
            }
        });
    }

    public function poll(): void
    {
        foreach ($this->store->records('destinations') as $destination) {
            if (! empty($destination['limit_bytes']) && ($destination['enabled'] ?? true)) {
                try {
                    $this->measure($destination);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }
        foreach ($this->store->records('capacity') as $old) {
            if (! $old['pending'] || ! config('backup.operations_email')) {
                continue;
            }
            $this->store->synchronized('capacity-'.$old['id'], function () use ($old) {
                $state = $this->store->get('capacity', $old['id']);
                while ($state['pending']) {
                    try {
                        if (! Mail::raw($state['pending'][0], fn ($m) => $m->to(config('backup.operations_email'))->subject('CITS 備份容量告警'))) {
                            return;
                        }
                    } catch (Throwable $e) {
                        report($e);

                        return;
                    }
                    array_shift($state['pending']);
                    $this->store->save('capacity', $state);
                }
            });
        }
    }
}
