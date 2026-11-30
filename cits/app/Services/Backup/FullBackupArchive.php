<?php

namespace App\Services\Backup;

use App\Repositories\BackupRepository;
use App\Repositories\BackupSnapshotRepository;
use FilesystemIterator;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

class FullBackupArchive
{
    public function __construct(private BackupSnapshotRepository $snapshots, private BackupRepository $metadata) {}

    public function create(string $work, string $id): array
    {
        $time = $this->capture($work, $id);
        $package = $this->encrypt($work.'/full.zip', $work.'/full.zip.age');
        unlink($work.'/full.zip');

        return ['data_at' => $time] + $package;
    }

    public function capture(string $work, string $id): string
    {
        $time = now()->utc()->toIso8601String();
        $plain = $work.'/full.zip';
        $driver = config('database.connections.'.config('database.default').'.driver');
        if ($driver === 'sqlite' && ! config('backup.snapshot_program')) {
            $this->sqliteArchive($work, $plain, $id, $time);
        } else {
            $time = $this->providerArchive($work, $plain, $id, $time);
        }
        $this->includeBackupSettings($plain);

        return $time;
    }

    public function encrypt(string $plain, string $encrypted): array
    {
        $recipient = config('backup.recipient');
        if (! is_string($recipient) || ! preg_match('/^age1[0-9a-z]+$/D', $recipient)) {
            throw new RuntimeException('尚未設定 age 備份公鑰。');
        }
        $this->run([config('backup.age'), '-r', $recipient, '-o', $encrypted, $plain], 'age 封裝加密失敗。');

        return ['sha256' => hash_file('sha256', $encrypted), 'bytes' => filesize($encrypted),
            'key_id' => hash('sha256', $recipient)];
    }

    private function includeBackupSettings(string $plain): void
    {
        $zip = new ZipArchive;
        if ($zip->open($plain) !== true) {
            throw new RuntimeException('無法開啟封裝。');
        }
        try {
            // Capture encrypted connection records, never work files, locks or partially written backup archives.
            foreach (['destinations', 'credentials', 'runs', 'schedules', 'slots', 'cleanup', 'capacity', 'indexes'] as $kind) {
                $dir = config('backup.state').'/'.$kind;
                foreach (glob($dir.'/*.json') ?: [] as $path) {
                    $content = json_encode($this->metadata->get($kind, basename($path, '.json')), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    if (! $zip->addFromString('private/storage/app/backup-center/'.$kind.'/'.basename($path), $content)) {
                        throw new RuntimeException('無法收錄備份中心設定。');
                    }
                }
            }
        } finally {
            if (! $zip->close()) {
                throw new RuntimeException('無法保存備份中心設定。');
            }
        }
    }

    private function run(array $args, string $message): void
    {
        $process = new Process($args);
        $process->setTimeout(config('backup.timeout'));
        $process->disableOutput();
        if ($process->run() !== 0) {
            throw new RuntimeException($message);
        }
    }

    private function providerArchive(string $work, string $plain, string $id, string $start): string
    {
        $program = config('backup.snapshot_program');
        if (! $program || ! is_file($program)) {
            throw new RuntimeException('正式主機的一致性快照工具尚未配置。');
        }
        $args = str_ends_with(strtolower($program), '.php') ? [PHP_BINARY, $program] : [$program];
        $this->run([...$args, $work, $id], '一致性快照工具執行失敗。');
        $zip = new ZipArchive;
        if ($zip->open($plain, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('快照工具未交付完整 ZIP。');
        }
        try {
            $receipt = json_decode($zip->getFromName('manifest.json') ?: 'null', true);
            $at = strtotime($receipt['data_at'] ?? '');
            if (($receipt['id'] ?? null) !== $id || ($receipt['consistent'] ?? false) !== true ||
                $at === false || $at < strtotime($start) || $at > now()->timestamp ||
                $zip->locateName('database.sql') === false || $zip->statName('database.sql')['size'] < 1 ||
                $zip->locateName('private/artisan') === false || $zip->locateName('public/index.php') === false) {
                throw new RuntimeException('快照缺少一致性證明、資料庫或版本檔。');
            }
            foreach (['private/bootstrap/app.php', 'private/vendor/autoload.php', 'private/composer.lock',
                'public/.htaccess', 'public/build/manifest.json', 'public/drawio/index.html'] as $required) {
                if ($zip->locateName($required) === false) {
                    throw new RuntimeException('快照未包含整站還原需要的程式與前端資產。');
                }
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $path = $zip->getNameIndex($i);
                if (str_contains($path, '\\') || str_contains($path, ':') || preg_match('~(^|/)\.\.(/|$)|^/|[\x00-\x1f]~', $path) ||
                    in_array($path, ['private/.env', 'public/.env'], true) ||
                    str_starts_with($path, 'private/storage/app/backup-center/work/')) {
                    throw new RuntimeException('快照含不應收錄的路徑或環境設定。');
                }
            }
            if (! is_array($receipt['attachments'] ?? null)) {
                throw new RuntimeException('快照缺少同一資料時間的附件索引。');
            }
            $this->verifyAttachments($zip, $receipt['attachments']);

            return gmdate(DATE_ATOM, $at);
        } finally {
            $zip->close();
        }
    }

    private function sqliteArchive(string $work, string $plain, string $id, string $time): void
    {
        $dbFile = $work.'/database.sqlite';
        $attachments = $this->snapshots->sqlite($dbFile);
        $zip = new ZipArchive;
        if ($zip->open($plain, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('無法建立備份封裝。');
        }
        try {
            $zip->addFile($dbFile, 'database.sqlite');
            foreach (['app', 'bootstrap', 'config', 'database/migrations', 'database/seeders', 'resources', 'routes', 'vendor', 'artisan', 'composer.json', 'composer.lock'] as $path) {
                $this->addPath($zip, base_path($path), 'private/'.$path);
            }
            $this->addPath($zip, public_path(), 'public', ['storage', 'hot']);
            $private = config('filesystems.disks.local.root');
            $this->addPath($zip, $private, 'private/storage/app/private', ['chunks', 'attachments']);
            foreach (array_unique(array_column($attachments, 'disk_path')) as $relative) {
                $this->attachmentName($relative);
                $source = realpath($private.'/'.$relative);
                if (! $source || ! str_starts_with($source, realpath($private).DIRECTORY_SEPARATOR) || ! is_file($source)) {
                    throw new RuntimeException('附件索引指向缺少的檔案。');
                }
                $this->addPath($zip, $source, $this->attachmentName($relative));
            }
            $this->addPath($zip, config('filesystems.disks.public.root'), 'private/storage/app/public');
            $zip->addFromString('manifest.json', json_encode(['id' => $id, 'data_at' => $time, 'database' => 'database.sqlite',
                'environment' => 'restore separately from escrow', 'attachments' => count($attachments)], JSON_THROW_ON_ERROR));
        } finally {
            if (! $zip->close()) {
                throw new RuntimeException('封裝檔未完整寫入。');
            }
        }
        if ($zip->open($plain, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('無法驗證完整封裝。');
        }
        try {
            $this->verifyAttachments($zip, $attachments);
        } finally {
            $zip->close();
        }
        unlink($dbFile);
    }

    private function attachmentName(string $relative): string
    {
        if (! str_starts_with($relative, 'attachments/') || str_contains($relative, '\\') ||
            preg_match('~(^|/)\.{1,2}(/|$)|[\x00-\x1f]~', $relative)) {
            throw new RuntimeException('附件索引路徑無效。');
        }

        return 'private/storage/app/private/'.$relative;
    }

    private function verifyAttachments(ZipArchive $zip, array $rows): void
    {
        foreach ($rows as $row) {
            $stream = $zip->getStream($this->attachmentName($row['disk_path']));
            if (! $stream) {
                throw new RuntimeException('附件索引指向缺少的檔案。');
            }
            try {
                $hash = hash_init('sha256');
                $bytes = hash_update_stream($hash, $stream);
                if ($bytes !== (int) $row['size'] || ! hash_equals($row['sha256'], hash_final($hash))) {
                    throw new RuntimeException('附件版本與資料庫快照不一致。');
                }
            } finally {
                fclose($stream);
            }
        }
    }

    private function addPath(ZipArchive $zip, string $path, string $name, array $skip = []): void
    {
        if (is_link($path)) {
            throw new RuntimeException('備份範圍含未配置的符號連結。');
        }
        if (is_file($path)) {
            if (! $zip->addFile($path, $name)) {
                throw new RuntimeException('無法讀取應收錄檔案。');
            }

            return;
        }
        if (! is_dir($path)) {
            throw new RuntimeException('必要的備份來源不存在。');
        }
        $zip->addEmptyDir($name);
        foreach (new FilesystemIterator($path) as $item) {
            $child = $item->getFilename();
            if (in_array($child, $skip, true) || ($name === 'private/bootstrap' && $child === 'cache')) {
                continue;
            }
            $this->addPath($zip, $item->getPathname(), $name.'/'.$child);
        }
    }
}
