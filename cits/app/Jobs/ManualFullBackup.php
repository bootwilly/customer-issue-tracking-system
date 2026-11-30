<?php

namespace App\Jobs;

use App\Services\Backup\ManualBackupService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ManualFullBackup implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $runId)
    {
        $this->onQueue('backups');
    }

    public function handle(ManualBackupService $service): void
    {
        $service->execute($this->runId);
    }

    public function failed(?\Throwable $exception): void
    {
        app(ManualBackupService::class)->interrupted($this->runId);
    }
}
