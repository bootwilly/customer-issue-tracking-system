<?php

namespace Tests\Unit;

use App\Repositories\BackupRepository;
use App\Services\Backup\BackupCapacity;
use App\Services\Backup\BackupRetention;
use App\Services\Backup\BackupTransport;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackupRetentionTest extends TestCase
{
    private BackupRepository $store;

    private BackupTransport $disk;

    private string $dir;

    private array $dest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/cits-retention-'.Str::uuid();
        config(['backup.state' => $this->dir.'/state', 'backup.operations_email' => 'ops@example.invalid', 'mail.default' => 'array']);
        $this->store = app(BackupRepository::class);
        $this->dest = ['id' => (string) Str::uuid(), 'name' => 'NAS', 'folder' => $this->store->directory('remote'),
            'created_at' => now()->toIso8601String(), 'limit_bytes' => 1000, 'protocol' => 'SFTP'];
        $this->store->save('destinations', $this->dest);
        $this->disk = new class($this->store) extends BackupTransport
        {
            public array $locked = [];

            public bool $interrupt = false;

            public function removable(array $destination, string $object): bool
            {
                return ! in_array($object, $this->locked, true);
            }

            public function removeObject(array $destination, string $object, bool $receipt): void
            {
                if ($receipt && $this->interrupt) {
                    throw new \RuntimeException('simulated connection loss');
                }
                $file = $destination['folder'].'/'.$object.($receipt ? '.receipt' : '');
                if (is_file($file)) {
                    unlink($file);
                }
            }

            public function usage(array $destination): int
            {
                clearstatcache();

                return array_sum(array_map('filesize', glob($destination['folder'].'/*')));
            }
        };
        app()->instance(BackupTransport::class, $this->disk);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(Filesystem::class)->deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function point(string $day, string $until, string $type = 'full', ?string $base = null): string
    {
        $id = (string) Str::uuid();
        $at = '2026-01-'.$day.'T15:00:00+00:00';
        $copy = $this->dest + ['status' => 'verified', 'verified_at' => $at, 'type' => $type];
        if ($base !== null) {
            $copy['base_id'] = $base;
        }
        $this->store->save('runs', ['id' => $id, 'created_at' => $at, 'data_at' => $at, 'status' => 'verified',
            'expires' => $until, 'sequence' => (int) $day, 'bytes' => 3, 'destinations' => [$this->dest['id'] => $copy]]);
        file_put_contents($this->dest['folder'].'/'.$id, 'zip');
        file_put_contents($this->dest['folder'].'/'.$id.'.receipt', 'ok');

        return $id;
    }

    public function test_month_end_approval_recheck_and_dependency_release(): void
    {
        Carbon::setTestNow('2026-02-01 00:00:00 +08:00');
        $service = app(BackupRetention::class);
        $old = $this->point('01', '2026-01-31', 'base');
        $active = $this->point('20', '2026-01-31', 'base');
        $expired = $this->point('02', '2026-01-31');
        $extended = $this->point('03', '2026-01-31');
        $locked = $this->point('04', '2026-01-31');
        $late = $this->point('05', '2026-02-01');
        $last = $this->point('31', '2026-03-02', 'differential', $old);
        $preview = $service->preview(8);
        $this->assertEqualsCanonicalizing([$expired, $extended, $locked], array_column($preview['items'], 'run'));
        $this->assertSame('2026-07-31', $this->store->get('runs', $last)['expires']);
        $this->assertSame('2026-07-31', $this->store->get('runs', $old)['destinations'][$this->dest['id']]['required_until']);
        $this->assertFileExists($this->dest['folder'].'/'.$expired);
        $service->extend($extended, '2026-12-31', 12);
        Carbon::setTestNow('2026-02-02 00:00:00 +08:00');
        $this->disk->locked = [$locked];
        $this->disk->interrupt = true;
        $service->approve($preview['id'], 17);
        $this->assertFileExists($this->dest['folder'].'/'.$expired.'.receipt');
        $this->assertSame('approved', $this->store->get('cleanup', $preview['id'])['status']);
        $this->disk->interrupt = false;
        $service->approve($preview['id'], 19);
        $batch = $this->store->get('cleanup', $preview['id']);
        $this->assertSame(17, $batch['approved_by']);
        $this->assertSame('complete', $batch['status']);
        $this->assertFileDoesNotExist($this->dest['folder'].'/'.$expired);
        $this->assertFileDoesNotExist($this->dest['folder'].'/'.$expired.'.receipt');
        foreach ([$old, $active, $extended, $locked, $late, $last] as $id) {
            $this->assertFileExists($this->dest['folder'].'/'.$id);
        }
        Carbon::setTestNow('2026-07-31 23:59:59 +08:00');
        $this->assertNotContains($last, array_column($service->preview(8)['items'], 'run'));
        Carbon::setTestNow('2026-08-01 00:00:00 +08:00');
        $next = $service->preview(8);
        $this->assertContains($last, array_column($next['items'], 'run'));
        $this->assertNotContains($old, array_column($next['items'], 'run'));
        $service->approve($next['id'], 17);
        $ids = array_column($service->preview(8)['items'], 'run');
        $this->assertContains($old, $ids);
        $this->assertNotContains($active, $ids);
    }

    public function test_august_month_end_clamps_to_february_and_unknown_locks_fail_closed(): void
    {
        Carbon::setTestNow('2026-09-01 00:00:00 +08:00');
        $id = $this->point('31', '2026-09-30');
        $run = $this->store->get('runs', $id);
        $run['data_at'] = $run['destinations'][$this->dest['id']]['verified_at'] = '2026-08-31T15:59:59Z';
        $this->store->save('runs', $run);
        app(BackupRetention::class)->calendar();
        $this->assertSame('2027-02-28', $this->store->get('runs', $id)['expires']);
        $real = new BackupTransport($this->store);
        config(['backup.lock_probe' => null]);
        $this->assertFalse($real->removable(['protocol' => 'S3'] + $this->dest, $id));
        $this->assertFalse($real->removable(['check_lock' => true] + $this->dest, $id));
    }

    public function test_measured_capacity_thresholds_and_pending_mail(): void
    {
        $capacity = app(BackupCapacity::class);
        $file = $this->dest['folder'].'/payload';
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        foreach ([799, 800, 899, 900, 900] as $bytes) {
            file_put_contents($file, str_repeat('x', $bytes));
            $capacity->poll();
            $this->assertCount($bytes < 800 ? 0 : ($bytes < 900 ? 1 : 2), $messages);
        }
        $this->assertStringContainsString('80% 預警', $messages->first()->getOriginalMessage()->getTextBody());
        $this->assertStringContainsString('90% 嚴重告警', $messages->last()->getOriginalMessage()->getTextBody());
        $capacity->beforeWrite($this->dest, 100, 'fits');
        try {
            $capacity->beforeWrite($this->dest, 101, 'excess');
            $this->fail('Expected quota gate');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('超過', $e->getMessage());
        }
        config(['backup.operations_email' => null]);
        $capacity->poll();
        $this->assertCount(2, $messages);
        config(['backup.operations_email' => 'ops@example.invalid']);
        $capacity->poll();
        $this->assertCount(3, $messages);
        $this->assertStringContainsString('暫停此處寫入',$messages->last()->getOriginalMessage()->getTextBody());
        $this->assertSame(900,filesize($file));
        $this->assertEmpty($this->store->records('cleanup'));
    }
}
