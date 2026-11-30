<?php

namespace App\Services\Backup;

use App\Repositories\BackupRepository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

class BackupRestoreSet
{
    public function __construct(private BackupRepository $store, private ManualBackupService $service, private Filesystem $files) {}

    public function build(string $id, string $key): string
    {
        $run = $this->store->get('runs', $id);
        $copy = $run['destinations'][$key] ?? [];
        abort_unless(($copy['status'] ?? null) === 'verified', 404);
        $base = $copy['base_id'] ?? null;
        $parts = $base ? [$this->store->get('runs', $base), $run] : [$run];
        $path = $this->store->directory('downloads').'/'.Str::uuid().'.zip';
        $temps = [];
        $zip = new ZipArchive;
        try {
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('無法建立還原組。');
            }
            try {
                $items = [];
                foreach ($parts as $part) {
                    $destination = $part['destinations'][$key] ?? [];
                    abort_unless(($destination['status'] ?? null) === 'verified', 409, '還原組缺少可用的相依備份。');
                    $temps[] = $temp = $this->service->download($part['id'], $key);
                    $name = $part['id'].'.zip.age';
                    if (! $zip->addFile($temp, $name) || ! $zip->setCompressionName($name, ZipArchive::CM_STORE)) {
                        throw new RuntimeException('無法加入還原組產物。');
                    }
                    $items[] = ['id' => $part['id'], 'name' => $name, 'sha256' => $destination['sha256'] ?? $part['sha256'],
                        'key_id' => $destination['key_id'] ?? $part['key_id']];
                }
                if (! $zip->addFromString('restore-set.json', json_encode(['format' => 1, 'id' => $id, 'data_at' => $run['data_at'],
                    'base_id' => $base, 'parts' => $items], JSON_THROW_ON_ERROR)) ||
                    ! $zip->addFile(__DIR__.'/restore.py', 'restore.py') ||
                    ! $zip->addFromString('README.txt', "取出 restore.py 後，於隔離環境執行：\npython restore.py 還原組.zip --identity 身分檔 --output 還原結果.zip\n需要 Python 3 與 age；使用不同金鑰時，可重複指定 --identity。輸出為所選日期的完整 ZIP。還原環境設定與資料庫方式見系統管理員手冊。")) {
                    throw new RuntimeException('無法加入還原清單。');
                }
            } finally {
                if (! $zip->close()) {
                    throw new RuntimeException('還原組封裝失敗。');
                }
            }

            return $path;
        } catch (Throwable $e) {
            $this->files->delete($path);
            throw $e;
        } finally {
            $this->files->delete($temps);
        }
    }
}
