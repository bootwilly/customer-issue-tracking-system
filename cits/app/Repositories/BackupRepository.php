<?php

namespace App\Repositories;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use RuntimeException;

class BackupRepository
{
    public function __construct(private Filesystem $files) {}

    public function directory(string $child): string
    {
        $path = config('backup.state').DIRECTORY_SEPARATOR.$child;
        $this->files->ensureDirectoryExists($path, 0700, true);

        return $path;
    }

    private function path(string $kind, string $id): string
    {
        abort_unless(Str::isUuid($id), 404);

        return $this->directory($kind).DIRECTORY_SEPARATOR.$id.'.json';
    }

    public function save(string $kind, array $record): void
    {
        $path = $this->path($kind, $record['id']);
        $this->synchronized('metadata-'.$kind.'-'.$record['id'], function () use ($path, $record) {
            $this->files->replace($path, json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 0600);
        });
    }

    public function get(string $kind, string $id): array
    {
        $file = $this->path($kind, $id);
        abort_unless(is_file($file), 404);

        return $this->synchronized('metadata-'.$kind.'-'.$id, fn () => json_decode($this->files->get($file), true, flags: JSON_THROW_ON_ERROR));
    }

    public function records(string $kind): array
    {
        $records = [];
        foreach ($this->files->glob($this->directory($kind).'/*.json') as $file) {
            $records[] = $this->get($kind, basename($file, '.json'));
        }
        usort($records, fn ($a, $b) => strcmp($b['created_at'], $a['created_at']));

        return $records;
    }

    public function monitorReport(): array
    {
        $path = config('backup.monitor_report');
        if (! $path || ! is_file($path) || ! is_readable($path) || filesize($path) > 1024 * 1024) {
            return [];
        }
        try {
            $report = json_decode($this->files->get($path), true);
        } catch (\Illuminate\Contracts\Filesystem\FileNotFoundException) {
            return [];
        }
        if (! is_array($report)) {
            return [];
        }

        return array_filter($report, fn ($row, $name) => is_string($name) && is_array($row)
            && ($name === 'site' || str_starts_with($name, 'destination/'))
            && in_array($row['level'] ?? null, ['ok', 'warning', 'breach', 'unavailable'], true)
            && is_string($row['checked_at'] ?? null) && (is_null($row['data_at'] ?? null) || is_string($row['data_at'])),
            ARRAY_FILTER_USE_BOTH);
    }

    public function synchronized(string $name, callable $action, bool $wait = true): mixed
    {
        $handle = fopen($this->directory('locks').DIRECTORY_SEPARATOR.$name.'.lock', 'c');
        if (! $handle) {
            throw new RuntimeException('無法開啟備份工作鎖。');
        }
        try {
            if (! flock($handle, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
                if (! $wait) {
                    return null;
                }
                throw new RuntimeException('無法取得備份工作鎖。');
            }

            return $action();
        } finally {
            fclose($handle);
        }
    }
}
