<?php

namespace App\Jobs;

use App\Services\Backup\BackupScheduler;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ScheduledBackup implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $slot, public int $attempt)
    {
        $this->onQueue('backups');
    }

    public function handle(BackupScheduler $scheduler): void
    {
        $scheduler->execute($this->slot, $this->attempt);
    }
}
