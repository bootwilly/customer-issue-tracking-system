<?php

namespace Tests\Unit;

use App\Http\Controllers\Admin\BackupController;
use App\Jobs\ScheduledBackup;
use App\Repositories\BackupRepository;
use App\Services\Backup\BackupLineage;
use App\Services\Backup\BackupRestoreSet;
use App\Services\Backup\BackupScheduler;
use App\Services\Backup\BackupTransport;
use App\Services\Backup\ManualBackupService;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

class BackupLineageTest extends TestCase
{
    public function test_historical_restore_across_verified_base_switch(): void
    {
        $age = getenv('BACKUP_TEST_AGE');
        $keygen = getenv('BACKUP_TEST_KEYGEN');
        $fixture = getenv('BACKUP_TEST_SQLITE');
        $decemberFixture = getenv('BACKUP_TEST_SQLITE_B') ?: $fixture;
        if (! $age || ! $keygen || ! $fixture) {
            $this->markTestSkipped('Requires age and a disposable CITS SQLite fixture.');
        }
        $root = sys_get_temp_dir().'/cits-lineage-'.Str::uuid();
        $files = app(Filesystem::class);
        $originalBase = base_path();
        $originalPublic = public_path();
        try {
            foreach (['app', 'bootstrap', 'config', 'database/migrations', 'database/seeders', 'resources', 'routes',
                'vendor', 'public', 'uploads', 'public-files', 'remote1', 'remote2'] as $dir) {
                $files->ensureDirectoryExists($root.'/'.$dir, 0700);
            }
            foreach (['artisan', 'composer.json', 'composer.lock', 'public/index.php'] as $file) {
                file_put_contents($root.'/'.$file, 'same release');
            }
            copy($fixture, $root.'/source.sqlite');
            (new Process([$keygen, '-o', $root.'/key-A']))->mustRun();
            (new Process([$keygen, '-o', $root.'/key-B']))->mustRun();
            $recipient = fn ($file) => trim((new Process([$keygen, '-y', $file]))->mustRun()->getOutput());
            config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $root.'/source.sqlite',
                'backup.state' => $root.'/state', 'backup.snapshot_program' => null, 'backup.age' => $age,
                'backup.recipient' => $recipient($root.'/key-A'), 'queue.default' => 'database',
                'filesystems.disks.local.root' => $root.'/uploads', 'filesystems.disks.public.root' => $root.'/public-files']);
            app()->setBasePath($root);
            app()->usePublicPath($root.'/public');
            Queue::fake();
            $store = app(BackupRepository::class);
            $disk = new class($store) extends BackupTransport
            {
                public array $offline = [];

                public function remote(array $destination, string $id): string
                {
                    return $destination['folder'].'/'.$id.'.age';
                }

                public function transfer(string $source, string $target, array $destination, ?int $timeout = null): void
                {
                    if (in_array($destination['id'], $this->offline, true)) {
                        throw new \RuntimeException('simulated offline destination');
                    }
                    if (! is_file($source)) {
                        throw new \UnexpectedValueException('missing isolated object');
                    }
                    if (! copy($source, $target)) {
                        throw new \RuntimeException('copy failed');
                    }
                }
            };
            app()->instance(BackupTransport::class, $disk);
            $service = app(ManualBackupService::class);
            $sets = app(BackupRestoreSet::class);
            $keys = [];
            foreach (['remote1', 'remote2'] as $name) {
                $keys[] = $key = (string) Str::uuid();
                $store->save('destinations', ['id' => $key, 'folder' => $root.'/'.$name, 'created_at' => now()->toIso8601String()]);
            }
            [$first, $second] = $keys;
            $capture = function ($date, $mode) use ($service, $keys, $store) {
                Carbon::setTestNow(Carbon::parse('2026-'.$date.' 02:00:00', 'Asia/Taipei'));
                $id = (string) Str::uuid();
                $service->start($id, $keys, 1, '2027-03-01', $mode);
                $service->execute($id);
                $this->assertContains($store->get('runs', $id)['status'], ['verified', 'partial']);

                return $id;
            };
            $active = fn ($key) => app(BackupLineage::class)->active($store->records('runs'), $store->get('destinations', $key))['id'];
            file_put_contents($root.'/public-files/updated.txt', 'November');
            file_put_contents($root.'/public-files/removed.txt', 'old');
            $a = $capture('11-26', 'base');
            config(['backup.recipient' => $recipient($root.'/key-B')]);
            file_put_contents($root.'/public-files/added.txt', 'added on the 23rd');
            $early = $capture('12-23', 'differential');
            unlink($root.'/public-files/removed.txt');
            copy($decemberFixture, $root.'/source.sqlite');
            if ($decemberFixture !== $fixture) {
                $this->assertNotSame($this->settingsDigest($fixture), $this->settingsDigest($decemberFixture));
            }
            file_put_contents($root.'/public-files/updated.txt', 'December 24');
            $old = $capture('12-24', 'differential');
            $this->assertSame($a, $store->get('runs', $old)['destinations'][$first]['base_id']);
            $disk->offline = [$second];
            file_put_contents($root.'/public-files/base-B.txt', 'new Base only');
            $b = $capture('12-25', 'base');
            $this->assertSame($b, $active($first));
            $this->assertSame($a, $active($second));
            $disk->offline = [];
            copy($fixture, $root.'/source.sqlite');
            file_put_contents($root.'/public-files/updated.txt', 'December 26');
            $new = $capture('12-26', 'differential');
            $targets = $store->get('runs', $new)['destinations'];
            $this->assertSame($b, $targets[$first]['base_id']);
            $this->assertSame($a, $targets[$second]['base_id']);
            $this->assertNotSame($targets[$first]['sha256'], $targets[$second]['sha256']);
            // Remove the earlier differential. Neither reconstruction can rely on a chain.
            $earlyCopy = $store->get('runs', $early)['destinations'][$first];
            unlink($disk->remote($earlyCopy, $earlyCopy['object_id']));
            $this->assertRestore($sets, $age, $root, $first, $old, $a, 'December 24', false, $decemberFixture);
            $this->assertRestore($sets, $age, $root, $first, $new, $b, 'December 26', true, $fixture);
            $this->assertRestore($sets, $age, $root, $second, $new, $a, 'December 26', true, $fixture);
            $capture('12-27', 'full');
            $this->assertSame($b, $active($first));
            $this->assertSame($a, $active($second));
            $c = $capture('12-28', 'base');
            $service->execute($b);
            $this->assertSame($c, $active($second), 'A late retry must not roll back the active Base.');
            $disk->offline = [$second];
            $blocked = $capture('12-29', 'differential');
            $this->assertSame('differential', $store->get('runs', $blocked)['destinations'][$second]['type']);
            $this->assertSame('verified', $store->get('runs', $c)['destinations'][$second]['status']);
            $disk->offline = [];
            unlink($disk->remote($store->get('destinations', $first), $c));
            $rebuilt = $capture('12-30', 'differential');
            $this->assertSame('base', $store->get('runs', $rebuilt)['destinations'][$first]['type']);
            $this->assertSame($rebuilt, $active($first));
            try {
                $sets->build($blocked, $first);
                $this->fail('Restore set returned with missing Base');
            } catch (HttpException $e) {
                $this->assertSame(409, $e->getStatusCode());
            }
            // Deliver the scheduled job twice over a real age/SQLite snapshot and local destination.
            $scheduler = app(BackupScheduler::class);
            $scheduler->save(['name' => 'scheduled difference', 'mode' => 'differential',
                'time' => '02:05', 'weekday' => 0, 'destinations' => [$first]], 1);
            Carbon::setTestNow(Carbon::parse('2026-12-30 02:05:00', BackupScheduler::ZONE));
            $scheduler->tick();
            $scheduler->tick();
            Queue::assertPushed(ScheduledBackup::class, 1);
            $job = Queue::pushed(ScheduledBackup::class)->first();
            $job->handle($scheduler);
            $job->handle($scheduler);
            $slot = $store->get('slots', $job->slot);
            $this->assertCount(1, $slot['attempts']);
            $this->assertSame('verified', $slot['status']);
            $this->assertRestore($sets, $age, $root, $first, $slot['run'], $rebuilt, 'December 26', true, $fixture);
        } finally {
            Carbon::setTestNow();
            app()->setBasePath($originalBase);
            app()->usePublicPath($originalPublic);
            $files->deleteDirectory($root);
        }
    }

    private function assertRestore(BackupRestoreSet $sets, string $age, string $root, string $key, string $id, string $base,
        string $expected, bool $hasNewFile, string $fixture): void
    {
        $response = app(BackupController::class)->restoreSet($id, $key, $sets);
        $bundle = $response->getFile()->getPathname();
        $dir = $root.'/check-'.Str::uuid();
        mkdir($dir);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($bundle));
        $meta = json_decode($zip->getFromName('restore-set.json'), true);
        $this->assertSame([$base, $id], array_column($meta['parts'], 'id'));
        $target = $id.'.zip.age';
        $this->assertTrue($zip->extractTo($dir, ['restore.py', $target]));
        $zip->close();
        (new Process([$age, '-d', '-i', $root.'/key-B', '-o', $dir.'/delta.zip', $dir.'/'.$target]))->mustRun();
        $this->assertTrue($zip->open($dir.'/delta.zip'));
        $this->assertFalse($zip->locateName('public/index.php'), 'Unchanged code must come from Base.');
        $this->assertNotFalse($zip->locateName('database.sqlite'));
        $dbDigest = hash('sha256', $zip->getFromName('database.sqlite'));
        $plan = json_decode($zip->getFromName('backup-diff.json'), true);
        if ($expected === 'December 24') {
            $this->assertContains('private/storage/app/public/removed.txt', $plan['removed']);
            $this->assertNotFalse($zip->locateName('private/storage/app/public/added.txt'));
        }
        $zip->close();
        (new Process(['python', $dir.'/restore.py', $bundle, '--age', $age, '--identity', $root.'/key-A',
            '--identity', $root.'/key-B', '--output', $dir.'/restored.zip']))->mustRun();
        $this->assertTrue($zip->open($dir.'/restored.zip'));
        $prefix = 'private/storage/app/public/';
        $this->assertSame($expected, $zip->getFromName($prefix.'updated.txt'));
        $this->assertSame('added on the 23rd', $zip->getFromName($prefix.'added.txt'));
        $this->assertFalse($zip->locateName($prefix.'removed.txt'));
        $this->assertSame($hasNewFile, $zip->locateName($prefix.'base-B.txt') !== false);
        $this->assertSame('same release', $zip->getFromName('public/index.php'));
        $this->assertSame($id, json_decode($zip->getFromName('manifest.json'), true)['id']);
        $this->assertTrue($zip->extractTo($dir, 'database.sqlite'));
        $zip->close();
        $this->assertSame($dbDigest, hash_file('sha256', $dir.'/database.sqlite'));
        $db = new \SQLite3($dir.'/database.sqlite', SQLITE3_OPEN_READONLY);
        $this->assertSame('ok', $db->querySingle('SELECT integrity_check FROM pragma_integrity_check'));
        $db->close();
        $this->assertSame($this->settingsDigest($fixture), $this->settingsDigest($dir.'/database.sqlite'));
    }

    private function settingsDigest(string $path): string
    {
        $db = new \SQLite3($path, SQLITE3_OPEN_READONLY);
        try {
            $rows = $db->query('SELECT * FROM system_settings ORDER BY "key"');
            $hash = hash_init('sha256');
            while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
                hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR));
            }

            return hash_final($hash);
        } finally {
            $db->close();
        }
    }
}
