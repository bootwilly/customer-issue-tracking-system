<?php

namespace App\Services\Backup;

use App\Jobs\ManualFullBackup;
use App\Repositories\BackupRepository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ManualBackupService
{
    public function __construct(
        private BackupRepository $store,
        private FullBackupArchive $archive,
        private BackupTransport $transport,
        private Filesystem $files,
        private BackupLineage $lineage,
        private BackupCapacity $capacity,
    ) {}

    public function start(string $id, array $ids, int $actor, string $expires, string $mode = 'full', ?array $schedule = null): void
    {
        if (! in_array($mode, ['full', 'base', 'differential'], true)) {
            throw ValidationException::withMessages(['mode' => '備份模式無效。']);
        }
        $this->store->synchronized('submission-'.$id, function () use ($id, $ids, $actor, $expires, $mode, $schedule) {
            if (is_file($this->store->directory('runs').'/'.$id.'.json')) {
                return;
            }
            if ($schedule === null && in_array(config('queue.default'), ['sync', 'null', 'deferred'], true)) {
                throw ValidationException::withMessages(['queue' => '請設定可執行背景工作的佇列。']);
            }
            $destinations = [];
            foreach ($ids as $key) {
                $destination = $this->store->get('destinations', $key);
                if (! ($destination['enabled'] ?? true)) {
                    throw ValidationException::withMessages(['destinations' => '所選目的地已停用。']);
                }
                $this->transport->remote($destination, $id);
                $destinations[$key] = $destination + ['status' => 'queued'];
            }
            $record = ['id' => $id, 'created_at' => now()->utc()->toIso8601String(),
                'actor' => $actor, 'mode' => $mode, 'expires' => $expires, 'status' => 'queued', 'destinations' => $destinations];
            if ($schedule !== null) {
                // The scheduled job already runs on the backups queue.
                $this->store->save('runs', $record + ['schedule' => $schedule]);

                return;
            }
            $this->store->save('runs', $record);
            try {
                dispatch(new ManualFullBackup($id));
            } catch (Throwable $e) {
                $record['status'] = 'failed';
                $record['error'] = '無法派送背景工作。';
                $this->store->save('runs', $record);
                throw $e;
            }
        });
    }

    public function execute(string $id): void
    {
        $this->store->synchronized('capture', function () use ($id) {
            $record = $this->store->get('runs', $id);
            if ($record['status'] === 'verified' || array_intersect(['cleaning', 'cleaned'], array_column($record['destinations'], 'status'))) {
                return;
            }
            $work = $this->store->directory('work/'.$id);
            $cipher = $work.'/full.zip.age';
            try {
                if (! isset($record['sha256'])) {
                    if ($record['status'] !== 'queued') {
                        throw new \RuntimeException('原擷取未完成，請建立新批次。');
                    }
                    $this->files->cleanDirectory($work);
                    $record['status'] = 'capturing';
                    $record['started_at'] = now()->utc()->toIso8601String();
                    $this->store->save('runs', $record);
                    if (($record['mode'] ?? 'full') === 'full') {
                        $record += $this->archive->create($work, $id);
                    } else {
                        $prepared = $record;
                        $this->lineage->prepare($prepared, $work);
                        $record = $prepared;
                    }
                }
                if (! is_file($cipher) || ! hash_equals($record['sha256'], hash_file('sha256', $cipher))) {
                    throw new \RuntimeException('暫存密文校驗失敗。');
                }
                $record['status'] = 'transferring';
                unset($record['error']);
                $this->store->save('runs', $record);
                foreach ($record['destinations'] as $key => $destination) {
                    if ($destination['status'] === 'verified') {
                        continue;
                    }
                    $stage = '連線設定';
                    try {
                        $base = null;
                        if (isset($destination['base_id'])) {
                            $stage = '驗證相依 Base';
                            $base = $this->checkBase($record, $key, $work);
                            $destination = $record['destinations'][$key];
                        }
                        $package = $destination + $record;
                        $object = $destination['object_id'] ?? $id;
                        $payload = isset($destination['object_id']) ? $work.'/'.$object.'.age' : $cipher;
                        if (! hash_equals($package['sha256'], hash_file('sha256', $payload))) {
                            throw new \RuntimeException('暫存產物校驗失敗。');
                        }
                        $remote = $this->transport->remote($destination, $object);
                        $receipt = $work.'/verified.json';
                        $this->files->put($receipt, json_encode(['id' => $id, 'type' => $destination['type'] ?? 'full',
                            'base_id' => $destination['base_id'] ?? null, 'object' => $object.'.zip.age',
                            'data_at' => $record['data_at'], 'sha256' => $package['sha256'], 'key_id' => $package['key_id'],
                            'bytes' => $package['bytes']], JSON_THROW_ON_ERROR));
                        $stage = '容量檢查';
                        clearstatcache(true, $receipt);
                        $reusePayload = $reuseReceipt = false;
                        if ($destination['status'] === 'failed') {
                            $reusePayload = $this->alreadyUploaded($remote, $work.'/readback', $package['sha256'], $destination);
                            $reuseReceipt = $this->alreadyUploaded($remote.'.verified.json', $work.'/readback', hash_file('sha256', $receipt), $destination);
                        }
                        $this->capacity->beforeWrite($destination, ($reusePayload ? 0 : $package['bytes']) + ($reuseReceipt ? 0 : filesize($receipt)), $id);
                        $stage = '上傳密文';
                        if (! $reusePayload) {
                            $this->transport->transfer($payload, $remote, $destination);
                        }
                        $stage = '讀回密文與 SHA-256 校驗';
                        $this->transport->retrieve($remote, $work.'/readback', $package['sha256'], $destination);
                        if (($destination['type'] ?? null) === 'base') {
                            $stage = '保存 Base 比對清單';
                            $this->lineage->retainBaseIndex($record, $work);
                        }
                        $stage = '發布驗證清單';
                        if (! $reuseReceipt) {
                            $this->transport->transfer($receipt, $remote.'.verified.json', $destination);
                        }
                        $this->transport->retrieve($remote.'.verified.json', $work.'/readback', hash_file('sha256', $receipt), $destination);
                        if (isset($destination['base_id'])) {
                            $base['destinations'][$key]['required_until'] = max($record['expires'], $base['expires'],
                                $base['destinations'][$key]['required_until'] ?? '');
                            $this->store->save('runs', $base);
                        }
                        $record['destinations'][$key]['status'] = 'verified';
                        $record['destinations'][$key]['verified_at'] = now()->utc()->toIso8601String();
                        unset($record['destinations'][$key]['error']);
                    } catch (Throwable) {
                        $record['destinations'][$key]['status'] = 'failed';
                        $record['destinations'][$key]['error'] = $stage.'失敗';
                    } finally {
                        $this->files->delete($work.'/readback');
                    }
                    $this->store->save('runs', $record);
                }
                $states = array_column($record['destinations'], 'status');
                $record['status'] = ! in_array('failed', $states, true) ? 'verified' :
                    (in_array('verified', $states, true) ? 'partial' : 'failed');
            } catch (Throwable $e) {
                $record['status'] = 'failed';
                $record['error'] = get_class($e) === \RuntimeException::class
                    ? $e->getMessage() : '擷取或封裝失敗，請檢查來源與備份工具。';
                foreach ($record['destinations'] as $key => $destination) {
                    if ($destination['status'] === 'queued') {
                        $record['destinations'][$key]['status'] = 'skipped';
                    }
                }
            } finally {
                $record['finished_at'] = now()->utc()->toIso8601String();
                $record['can_retry'] = isset($record['sha256']) && $record['status'] !== 'verified' && is_file($cipher);
                $this->store->save('runs', $record);
                if ($record['status'] === 'verified' || ! isset($record['sha256'])) {
                    $this->files->deleteDirectory($work);
                } else {
                    $keep = ['full.zip.age', 'index.json'];
                    foreach (array_column($record['destinations'], 'object_id') as $object) {
                        $keep[] = $object.'.age';
                    }
                    foreach ($this->files->files($work) as $file) {
                        if (! in_array($file->getFilename(), $keep, true)) {
                            $this->files->delete($file->getPathname());
                        }
                    }
                    foreach ($this->files->directories($work) as $directory) {
                        $this->files->deleteDirectory($directory);
                    }
                }
            }
        });
    }

    private function alreadyUploaded(string $remote, string $local, string $hash, array $destination): bool
    {
        try {
            $this->transport->retrieve($remote, $local, $hash, $destination);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** Run under the capture lock. Only definitive loss can promote the frozen full fallback. */
    private function checkBase(array &$run, string $key, string $work): ?array
    {
        $destination = $run['destinations'][$key];
        $base = $this->store->get('runs', $destination['base_id']);
        $copy = $base['destinations'][$key];
        if ($copy['status'] === 'verified') {
            try {
                $this->transport->retrieve($this->transport->remote($copy, $base['id']), $work.'/readback', $base['sha256'], $copy);

                return $base;
            } catch (\UnexpectedValueException) {
                $this->invalidate($base, $key, '相依 Base 缺件或雜湊不符');
            }
        }

        foreach (['base_id', 'object_id', 'sha256', 'bytes', 'key_id'] as $field) {
            unset($destination[$field]);
        }
        $destination['type'] = 'base';
        $destination['base_reason'] = '原 Base 缺件或校驗失敗';
        $run['destinations'][$key] = $destination;
        $this->store->save('runs', $run);

        return null;
    }

    public function interrupted(string $id): void
    {
        $this->store->synchronized('capture', function () use ($id) {
            $record = $this->store->get('runs', $id);
            if (! in_array($record['status'], ['queued', 'capturing', 'transferring'], true)) {
                return;
            }
            $record['error'] = '背景工作中斷。';
            $record['status'] = in_array('verified', array_column($record['destinations'], 'status'), true) ? 'partial' : 'failed';
            if (! isset($record['sha256'])) {
                $this->files->deleteDirectory($this->store->directory('work/'.$id));
            }
            $record['can_retry'] = isset($record['sha256']) && is_file($this->store->directory('work').'/'.$id.'/full.zip.age');
            $this->store->save('runs', $record);
        });
    }

    public function download(string $id, string $key): string
    {
        $record = $this->store->get('runs', $id);
        $destination = $record['destinations'][$key] ?? null;
        abort_unless(($destination['status'] ?? null) === 'verified', 404);
        $file = $this->store->directory('downloads').'/'.Str::uuid().'.age';
        try {
            $this->transport->retrieve($this->transport->remote($destination, $destination['object_id'] ?? $id), $file, $destination['sha256'] ?? $record['sha256'], $destination);
        } catch (Throwable $e) {
            $this->files->delete($file);
            if ($e instanceof \UnexpectedValueException) {
                $this->store->synchronized('capture', function () use ($id, $key) {
                    $run = $this->store->get('runs', $id);
                    if ($run['destinations'][$key]['status'] === 'verified') {
                        $this->invalidate($run, $key, '下載時缺件或 SHA-256 不符');
                    }
                });
            }
            abort(503, '遠端下載或校驗失敗。');
        }

        return $file;
    }

    private function invalidate(array $run, string $key, string $reason): void
    {
        $run['destinations'][$key]['status'] = 'failed';
        $run['destinations'][$key]['error'] = $reason;
        $run['status'] = in_array('verified', array_column($run['destinations'], 'status'), true) ? 'partial' : 'failed';
        $this->store->save('runs', $run);
    }
}
