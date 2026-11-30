<?php

namespace Tests\Unit;

use App\Jobs\ScheduledBackup;
use App\Repositories\BackupRepository;
use App\Services\Backup\BackupScheduler;
use App\Services\Backup\BackupTransport;
use App\Services\Backup\FullBackupArchive;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class BackupScheduleTest extends TestCase
{
    private string $root;

    private BackupRepository $store;

    private string $destination;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/cits-schedule-'.Str::uuid();
        config(['backup.state' => $this->root, 'backup.operations_email' => 'ops@example.invalid',
            'queue.default' => 'isolated', 'queue.connections.isolated' => ['driver' => 'sync'],
            'mail.default' => 'array']);
        $this->clock('11-30 01:55');
        $this->store = app(BackupRepository::class);
        $this->destination = (string) Str::uuid();
        $this->store->save('destinations', ['id' => $this->destination, 'name' => 'lab',
            'folder' => $this->store->directory('local-remote'), 'created_at' => now()->toIso8601String()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(Filesystem::class)->deleteDirectory($this->root);
        parent::tearDown();
    }

    private function clock(string $local): void
    {
        Carbon::setTestNow(Carbon::parse('2026-'.$local, BackupScheduler::ZONE));
    }

    private function schedule(string $mode): array
    {
        app(BackupScheduler::class)->save(['mode' => $mode, 'name' => '隔離測試', 'weekday' => 1,
            'time' => '02:00', 'destinations' => [$this->destination]], 17);

        return $this->store->records('schedules')[0];
    }

    private function tick(): void
    {
        $this->artisan('cits:backup-tick')->assertSuccessful();
    }

    public function test_due_slot_retry_duplicate_delivery_and_recovery_notice(): void
    {
        $this->mock(FullBackupArchive::class)->shouldReceive('create')->once()->andReturnUsing(function ($work) {
            $file = $work.'/full.zip.age';
            file_put_contents($file, 'isolated frozen payload');

            return ['data_at' => now()->utc()->toIso8601String(), 'sha256' => hash_file('sha256', $file),
                'bytes' => filesize($file), 'key_id' => 'fixture'];
        });
        $local = new class($this->store) extends BackupTransport
        {
            public bool $offline = true;

            public function remote(array $destination, string $id): string
            {
                return $destination['folder'].'/'.$id;
            }

            public function transfer(string $source, string $target, array $destination, ?int $timeout = null): void
            {
                if ($this->offline || ! copy($source, $target)) {
                    throw new \RuntimeException('isolated outage');
                }
            }
        };
        app()->instance(BackupTransport::class, $local);
        $schedule = $this->schedule('full');
        $this->assertSame(['11/30 02:00', '11/30 14:00', '12/01 02:00'], app(BackupScheduler::class)->preview($schedule));
        $this->tick();
        $this->assertEmpty($this->store->records('runs'));
        $this->clock('11-30 02:00');
        $this->assertTrue(Schedule::dueEvents(app())->contains(fn ($e) => str_contains($e->command, 'cits:backup-tick')));
        $this->tick();
        $slot = $this->store->records('slots')[0];
        $id = $slot['id'];
        $this->assertSame('2026-11-29T18:00:00+00:00', $slot['due']);
        $this->assertSame($slot['due'], $this->store->get('runs', $id)['started_at']);
        $this->assertSame('failed', $this->store->get('runs', $id)['status']);
        $this->assertSame($id, $slot['run']);
        $local->offline = false;
        (new ScheduledBackup($id, 1))->handle(app(BackupScheduler::class));
        $this->clock('11-30 02:04');
        $this->tick();
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $message = $messages->first()->getOriginalMessage();
        $this->assertSame('ops@example.invalid', $message->getTo()[0]->getAddress());
        $this->assertStringContainsString('5 分鐘後重試', $message->getTextBody());
        $this->assertCount(1, $this->store->get('slots', $id)['attempts']);
        $this->clock('11-30 02:05');
        $this->tick();
        $this->tick();
        (new ScheduledBackup($id, 2))->handle(app(BackupScheduler::class));
        $this->assertSame('verified', $this->store->get('runs', $id)['status']);
        $this->assertSame(['failed', 'verified'], array_column($this->store->get('slots', $id)['attempts'], 'status'));
        $this->assertCount(1, $this->store->records('runs'));
        $this->assertCount(1, $this->store->records('slots'));
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('已恢復', $messages->last()->getOriginalMessage()->getTextBody());
    }

    public function test_concurrent_artisan_ticks_claim_and_dispatch_only_once(): void
    {
        $this->schedule('differential');
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
            $kernel->bootstrap();
            config(['backup.state' => $argv[1], 'queue.default' => 'database']);
            Illuminate\Support\Carbon::setTestNow('2026-11-30 02:00:00 +08:00');
            Illuminate\Support\Facades\Queue::fake();
            touch($argv[1].'/ready-'.$argv[2]);
            $deadline = microtime(true) + 10;
            while (!is_file($argv[1].'/go')) {
                if (microtime(true) > $deadline) { exit(2); }
                usleep(5000);
            }
            $code = $kernel->call('cits:backup-tick');
            echo Illuminate\Support\Facades\Queue::pushed(App\Jobs\ScheduledBackup::class)->count();
            exit($code);
            PHP;
        $processes = [];
        foreach ([1, 2] as $i) {
            $p = new Process([PHP_BINARY, '-r', $script, $this->root, (string) $i], base_path(), ['APP_ENV' => 'testing']);
            $p->start();
            $processes[] = $p;
        }
        $deadline = microtime(true) + 10;
        while (count(glob($this->root.'/ready-*')) < 2 && microtime(true) < $deadline) {
            usleep(5000);
        }
        touch($this->root.'/go');
        $sent = 0;
        foreach ($processes as $p) {
            $this->assertSame(0, $p->wait(), $p->getErrorOutput());
            $sent += (int) $p->getOutput();
        }
        $this->assertCount(2, glob($this->root.'/ready-*'));
        $this->assertSame(1, $sent);
        $this->assertCount(1, $this->store->records('slots'));
    }

    public function test_latest_missed_slot_weekly_defaults_pause_and_exhaustion(): void
    {
        $service = app(BackupScheduler::class);
        $s = $this->schedule('base');
        $this->assertSame(['11/30 02:00', '12/07 02:00', '12/14 02:00'], $service->preview($s));
        $d = $this->store->get('destinations', $this->destination);
        $this->store->save('destinations', ['enabled' => false] + $d);
        config(['backup.operations_email' => null]);
        $this->clock('12-14 02:05');
        $this->tick();
        $slot = $this->store->records('slots')[0];
        $this->assertSame(2, $slot['missed']);
        $this->assertSame('2026-12-13T18:00:00+00:00', $slot['due']);
        $this->clock('12-14 02:10');
        $this->tick();
        $this->clock('12-14 02:24');
        $this->tick();
        $this->assertCount(2, $this->store->get('slots', $slot['id'])['attempts']);
        $this->clock('12-14 02:25');
        $this->tick();
        $slot = $this->store->get('slots', $slot['id']);
        $this->assertSame('failed', $slot['status']);
        $this->assertCount(3, array_unique(array_column($slot['attempts'], 'run')));
        $this->assertCount(3, $slot['notices']);
        config(['backup.operations_email' => 'ops@example.invalid']);
        config(['mail.default' => 'unavailable-test-mailer']);
        $this->tick();
        $this->assertCount(3, $this->store->get('slots', $slot['id'])['notices']);
        config(['mail.default' => 'array']);
        $service->toggle($s['id'], false);
        $this->clock('12-21 02:05');
        $this->tick();
        $this->tick();
        $this->assertCount(1, $this->store->records('slots'));
        $this->assertCount(3, Mail::mailer()->getSymfonyTransport()->messages());
        $this->assertStringContainsString('重試已用盡', Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getTextBody());
        $service->toggle($s['id'], true);
        $this->assertSame('2026-12-27T18:00:00+00:00', $this->store->get('schedules', $s['id'])['next_due']);
    }
}
