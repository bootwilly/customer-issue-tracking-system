<?php

namespace App\Services\Backup;

use App\Repositories\BackupRepository;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

class BackupLineage
{
    public function __construct(private BackupRepository $store, private FullBackupArchive $archive) {}

    /** Later retries of older captures must never displace a newer verified Base. */
    public function active(array $history, array $destination): ?array
    {
        $latest = null;
        foreach ($history as $run) {
            $copy = $run['destinations'][$destination['id']] ?? [];
            if (($copy['type'] ?? '') !== 'base' || empty($copy['verified_at']) ||
                $copy['folder'] !== $destination['folder'] ||
                ($copy['scope'] ?? null) !== ($destination['scope'] ?? null)) {
                continue;
            }
            if ($latest === null || $run['sequence'] > $latest['sequence']) {
                $latest = $run;
            }
        }

        return $latest;
    }

    public function prepare(array &$run, string $work): void
    {
        $history = $this->store->records('runs');
        $run['sequence'] = max([0, ...array_column($history, 'sequence')]) + 1;
        $run['data_at'] = $this->archive->capture($work, $run['id']);
        $plain = $work.'/full.zip';
        $files = $this->inventory($plain);
        $index = ['id' => $run['id'], 'files' => $files];
        $run['index_digest'] = $this->digest($files);
        if (file_put_contents($work.'/index.json', json_encode($index, JSON_THROW_ON_ERROR)) === false) {
            throw new RuntimeException('無法保存擷取清單。');
        }
        // Keep a single encrypted full fallback in case a destination's Base disappears before publication.
        $run += $this->archive->encrypt($plain, $work.'/full.zip.age');
        $variants = [];
        foreach ($run['destinations'] as &$copy) {
            $base = $run['mode'] === 'differential' ? $this->active($history, $copy) : null;
            $copy['type'] = 'base';
            if ($base === null || $base['destinations'][$copy['id']]['status'] !== 'verified') {
                if ($run['mode'] === 'differential') {
                    $copy['base_reason'] = $base ? '舊 Base 已失效' : '此目的地尚無 Base';
                }

                continue;
            }
            $baseId = $base['id'];
            if (! isset($variants[$baseId])) {
                if (! is_file($this->store->directory('indexes').'/'.$baseId.'.json')) {
                    $copy['base_reason'] = '本機缺少 Base 比對清單';

                    continue;
                }
                $before = $this->store->get('indexes', $baseId)['files'];
                if (! hash_equals($base['index_digest'], $this->digest($before))) {
                    throw new RuntimeException('Base 比對清單校驗失敗。');
                }
                $object = (string) Str::uuid();
                $delta = $work.'/delta.zip';
                $this->makeDelta($plain, $delta, $run['id'], $baseId, $before, $files);
                $variants[$baseId] = $this->archive->encrypt($delta, $work.'/'.$object.'.age') +
                    ['object_id' => $object, 'base_id' => $baseId, 'type' => 'differential'];
                unlink($delta);
            }
            $copy = array_replace($copy, $variants[$baseId]);
        }
        unset($copy);
        unlink($plain);
    }

    public function retainBaseIndex(array $run, string $work): void
    {
        $index = json_decode(file_get_contents($work.'/index.json'), true, flags: JSON_THROW_ON_ERROR);
        if ($index['id'] !== $run['id'] || ! hash_equals($run['index_digest'], $this->digest($index['files']))) {
            throw new RuntimeException('新 Base 比對清單校驗失敗。');
        }
        $this->store->save('indexes', $index);
    }

    private function digest(array $files): string
    {
        return hash('sha256', json_encode($files, JSON_THROW_ON_ERROR));
    }

    private function inventory(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('無法讀取來源封裝。');
        }
        try {
            $files = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'];
                if ($name === 'backup-diff.json' || array_key_exists($name, $files)) {
                    throw new RuntimeException('來源封裝包含保留或重複的路徑。');
                }
                if (str_ends_with($name, '/')) {
                    $files[$name] = null;

                    continue;
                }
                $stream = $zip->getStream($name);
                if (! $stream) {
                    throw new RuntimeException('無法讀取封裝檔案。');
                }
                try {
                    $hash = hash_init('sha256');
                    if (hash_update_stream($hash, $stream) !== $stat['size']) {
                        throw new RuntimeException('來源封裝檔案不完整。');
                    }
                    $files[$name] = hash_final($hash);
                } finally {
                    fclose($stream);
                }
            }
            ksort($files, SORT_STRING);

            return $files;
        } finally {
            $zip->close();
        }
    }

    private function makeDelta(string $full, string $delta, string $id, string $base, array $before, array $files): void
    {
        $zip = new ZipArchive;
        if (! copy($full, $delta) || $zip->open($delta) !== true) {
            throw new RuntimeException('無法建立差異封裝。');
        }
        try {
            foreach ($files as $name => $digest) {
                if (array_key_exists($name, $before) && $before[$name] === $digest &&
                    ! in_array($name, ['manifest.json', 'database.sql', 'database.sqlite'], true) &&
                    ! $zip->deleteName($name)) {
                    throw new RuntimeException('無法產生累積差異。');
                }
            }
            $metadata = ['format' => 1, 'id' => $id, 'base_id' => $base, 'files' => (object) $files,
                'removed' => array_keys(array_diff_key($before, $files))];
            if (! $zip->addFromString('backup-diff.json', json_encode($metadata, JSON_THROW_ON_ERROR))) {
                throw new RuntimeException('無法寫入差異清單。');
            }
        } finally {
            if (! $zip->close()) {
                throw new RuntimeException('差異封裝未完整寫入。');
            }
        }
    }
}
