<?php

namespace App\Repositories;

use RuntimeException;
use SQLite3;

class BackupSnapshotRepository
{
    /** Copy the source through SQLite's online backup API, including committed WAL pages. */
    public function sqlite(string $target): array
    {
        $connection = config('database.connections.'.config('database.default'));
        $source = realpath($connection['database']);
        if (! $source || ! is_file($source)) {
            throw new RuntimeException('找不到可擷取的 SQLite 資料庫。');
        }
        $db = new SQLite3($source, SQLITE3_OPEN_READONLY);
        $copy = new SQLite3($target);
        try {
            if (! $db->backup($copy) || $copy->querySingle('SELECT integrity_check FROM pragma_integrity_check') !== 'ok') {
                throw new RuntimeException('SQLite 快照驗證失敗。');
            }
            $rows = $copy->query('SELECT disk_path, size, sha256 FROM attachments');
            if (! $rows) {
                throw new RuntimeException('快照缺少附件索引。');
            }
            $index = [];
            while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
                $index[] = $row;
            }

            return $index;
        } finally {
            $copy->close();
            $db->close();
        }
    }
}
