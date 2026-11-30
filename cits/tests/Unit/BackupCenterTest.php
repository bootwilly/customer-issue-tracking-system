<?php

namespace Tests\Unit;

use App\Http\Controllers\Admin\BackupController;
use App\Http\Middleware\EnsureAdmin;
use App\Jobs\ManualFullBackup;
use App\Models\User;
use App\Repositories\BackupRepository;
use App\Services\AuthService;
use App\Services\Backup\BackupRestoreSet;
use App\Services\Backup\BackupRetention;
use App\Services\Backup\BackupTransport;
use App\Services\Backup\FullBackupArchive;
use App\Services\Backup\ManualBackupService;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

class BackupCenterTest extends TestCase
{
    public function test_native_sqlite_archive_using_existing_isolated_fixture(): void
    {
        $fixture = getenv('BACKUP_TEST_SQLITE');
        if (! $fixture || ! getenv('BACKUP_TEST_AGE')) {
            $this->markTestSkipped('Requires a disposable CITS fixture with an empty attachments table.');
        }
        $root = sys_get_temp_dir().'/cits-backup-sqlite-'.Str::uuid();
        $files = app(Filesystem::class);
        $previousBase = base_path();
        $previousPublic = public_path();
        try {
            foreach (['app', 'bootstrap', 'config', 'database/migrations', 'database/seeders', 'resources', 'routes',
                'vendor', 'public', 'uploads', 'public-files', 'work'] as $directory) {
                $files->ensureDirectoryExists($root.'/'.$directory, 0700);
            }
            foreach (['artisan', 'composer.json', 'composer.lock', 'public/index.php'] as $path) {
                file_put_contents($root.'/'.$path, 'isolated fixture');
            }
            // Operate only on a disposable copy, never on the supplied fixture itself.
            copy($fixture, $root.'/source.sqlite');
            $db = new \SQLite3($root.'/source.sqlite', SQLITE3_OPEN_READONLY);
            $this->assertSame(0, $db->querySingle('SELECT count(*) FROM attachments'));
            $db->close();
            (new Process([getenv('BACKUP_TEST_KEYGEN'), '-o', $root.'/identity']))->mustRun();
            $pub = trim((new Process([getenv('BACKUP_TEST_KEYGEN'), '-y', $root.'/identity']))->mustRun()->getOutput());
            config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $root.'/source.sqlite',
                'backup.state' => $root.'/state', 'backup.snapshot_program' => null, 'backup.age' => getenv('BACKUP_TEST_AGE'), 'backup.recipient' => $pub,
                'filesystems.disks.local.root' => $root.'/uploads', 'filesystems.disks.public.root' => $root.'/public-files']);
            app()->setBasePath($root);
            app()->usePublicPath($root.'/public');
            $id = (string) Str::uuid();
            app(FullBackupArchive::class)->create($root.'/work', $id);
            (new Process([getenv('BACKUP_TEST_AGE'), '-d', '-i', $root.'/identity', '-o', $root.'/restore.zip', $root.'/work/full.zip.age']))->mustRun();
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($root.'/restore.zip'));
            $this->assertSame($id, json_decode($zip->getFromName('manifest.json'), true)['id']);
            $this->assertTrue($zip->extractTo($root.'/restore', ['database.sqlite']));
            $zip->close();
            $restored = new \SQLite3($root.'/restore/database.sqlite', SQLITE3_OPEN_READONLY);
            $this->assertSame('ok', $restored->querySingle('SELECT integrity_check FROM pragma_integrity_check'));
            $restored->close();
        } finally {
            app()->setBasePath($previousBase);
            app()->usePublicPath($previousPublic);
            $files->deleteDirectory($root);
        }
    }

    public function test_http_entry_points_and_admin_page(): void
    {
        $root = sys_get_temp_dir().'/cits-backup-http-'.Str::uuid();
        config(['backup.state' => $root, 'backup.remote_config' => null, 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->withoutVite();
        $this->mock(AuthService::class, function ($mock) {
            $mock->shouldReceive('idleMinutes')->andReturn(0);
            $mock->shouldReceive('projectsFor')->andReturn(new Collection);
        });
        $this->mock(NotificationService::class)->shouldReceive('unreadCount')->andReturn(0);
        try {
            $this->get(route('admin.backups.index'))->assertRedirect(route('home'));
            // The shared navigation checks unrelated project permissions; backup routes use EnsureAdmin.
            $user = new class extends User
            {
                protected $table = 'users';

                public function can($abilities, $arguments = []): bool
                {
                    return (bool) $this->is_admin;
                }
            };
            $user->setRawAttributes(['status' => 'active', 'is_admin' => false]);
            $user->id = 5;
            $this->actingAs($user)->get(route('admin.backups.index'))->assertForbidden();
            $this->post(route('admin.backups.start'))->assertForbidden();
            $this->post(route('admin.backups.cleanup.preview'))->assertForbidden();
            $this->post(route('admin.backups.cleanup.approve', Str::uuid()), ['confirm' => 1])->assertForbidden();
            $this->post(route('admin.backups.schedules.create'))->assertForbidden();
            $this->get(route('admin.backups.download', [Str::uuid(), Str::uuid()]))->assertForbidden();
            $this->get(route('admin.backups.restore-set', [Str::uuid(), Str::uuid()]))->assertForbidden();
            $this->get(route('admin.backups.receipt', [Str::uuid(), Str::uuid()]))->assertForbidden();
            $user->is_admin = true;
            $this->actingAs($user)->get(route('admin.backups.index'))->assertOk()->assertSee('手動備份');
            $reportPath = app(BackupRepository::class)->directory('monitor').'/test.json';
            config(['backup.monitor_report' => $reportPath]);
            file_put_contents($reportPath, json_encode(['site' => ['level' => 'breach', 'checked_at' => now()->utc()->toIso8601String(), 'data_at' => null]]));
            $this->get(route('admin.backups.index'))->assertOk()->assertSee('無可用還原點')->assertSee('未達標');
            $this->post(route('admin.backups.cleanup.preview'))->assertRedirect();
            $batch = app(BackupRepository::class)->records('cleanup')[0];
            $this->post(route('admin.backups.cleanup.approve', $batch['id']))->assertSessionHasErrors('confirm');
            $this->assertSame('preview', app(BackupRepository::class)->get('cleanup', $batch['id'])['status']);
            $this->post(route('admin.backups.cleanup.approve', $batch['id']), ['confirm' => 1])->assertRedirect();
            $this->assertSame(5, app(BackupRepository::class)->get('cleanup', $batch['id'])['approved_by']);
            $destinationId = (string) Str::uuid();
            $store = app(BackupRepository::class);
            $store->save('destinations', ['id' => $destinationId, 'created_at' => now()->toIso8601String(),
                'name' => 'lab', 'protocol' => 'webdav', 'profile' => 'lab', 'folder' => 'snapshots', 'endpoint' => 'lab']);
            $settings = ['name' => '夜間差異', 'mode' => 'differential', 'time' => '02:00',
                'weekday' => 1, 'destinations' => [$destinationId]];
            $this->post(route('admin.backups.schedules.create'), ['time' => '02:03'] + $settings)->assertSessionHasErrors('time');
            $this->post(route('admin.backups.schedules.create'), $settings)->assertRedirect(route('admin.backups.index'));
            $schedule = $store->records('schedules')[0];
            $this->assertSame('twice', $schedule['frequency']);
            $this->put(route('admin.backups.schedules.update', $schedule['id']), ['time' => '03:00'] + $settings)->assertRedirect();
            $this->assertSame('03:00', $store->get('schedules', $schedule['id'])['time']);
            $this->put(route('admin.backups.schedules.toggle', $schedule['id']), ['enabled' => 0])->assertRedirect();
            $this->get(route('admin.backups.index'))->assertOk()->assertSee('夜間差異')->assertSee('已暫停');
            $this->post(route('admin.backups.destination'), ['name' => 'lab', 'folder' => '../escape'])->assertSessionHasErrors('folder');
            $this->post(route('admin.backups.start'), ['request_id' => Str::uuid(), 'expires' => '2020-01-01'])
                ->assertSessionHasErrors(['destinations', 'expires']);
        } finally {
            app(Filesystem::class)->deleteDirectory($root);
        }
    }

    public function test_all_backup_endpoints_require_active_system_administrator(): void
    {
        $routes = collect(app('router')->getRoutes())->filter(fn ($r) => str_starts_with((string) $r->getName(), 'admin.backups.'));
        $this->assertGreaterThanOrEqual(5, $routes->count());
        foreach ($routes as $route) {
            foreach (['auth', 'active', 'admin'] as $name) {
                $this->assertContains($name, $route->gatherMiddleware());
            }
        }
        $request = Request::create('/admin/backups');
        $user = new User;
        $user->is_admin = false;
        $request->setUserResolver(fn () => $user);
        try {
            (new EnsureAdmin)->handle($request, fn () => response('ok'));
            $this->fail('Non-admin request accepted');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $user->is_admin = true;
        $this->assertSame(200, (new EnsureAdmin)->handle($request, fn () => response('ok'))->getStatusCode());
    }

    public function test_verified_encrypted_round_trip_and_retry(): void
    {
        $rclone = getenv('BACKUP_TEST_RCLONE');
        $age = getenv('BACKUP_TEST_AGE');
        $keygen = getenv('BACKUP_TEST_KEYGEN');
        $openssl = getenv('BACKUP_TEST_OPENSSL');
        if (! $rclone || ! $age || ! $keygen || ! $openssl) {
            $this->markTestSkipped('Set BACKUP_TEST_RCLONE, AGE, KEYGEN and OPENSSL tool paths.');
        }
        $root = sys_get_temp_dir().'/cits-backup-test-'.Str::uuid();
        $files = app(Filesystem::class);
        $files->ensureDirectoryExists($root.'/remote', 0700);
        $server = null;
        try {
            (new Process([$openssl, 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
                '-subj', '/CN=localhost', '-addext', 'subjectAltName=IP:127.0.0.1',
                '-keyout', $root.'/tls.key', '-out', $root.'/tls.crt']))->mustRun();
            (new Process([$keygen, '-o', $root.'/identity']))->mustRun();
            $recipient = trim((new Process([$keygen, '-y', $root.'/identity']))->mustRun()->getOutput());
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            $address = stream_socket_get_name($socket, false);
            fclose($socket);
            $password = bin2hex(random_bytes(16));
            $server = new Process([$rclone, 'serve', 'webdav', $root.'/remote', '--addr', $address,
                '--cert', $root.'/tls.crt', '--key', $root.'/tls.key', '--user', 'tester', '--pass', $password]);
            $server->start();
            for ($i = 0; $i < 100; $i++) {
                $probe = @stream_socket_client('tcp://'.$address, timeout: 0.1);
                if ($probe) {
                    fclose($probe);
                    break;
                }
                usleep(50000);
            }
            $_SERVER['RCLONE_CA_CERT'] = $root.'/tls.crt';
            putenv('RCLONE_CA_CERT='.$root.'/tls.crt');
            $provider = $root.'/fixture.php';
            file_put_contents($provider, <<<'PHP'
<?php
$zip = new ZipArchive;
$zip->open($argv[1].'/full.zip', ZipArchive::CREATE);
$zip->addFromString('manifest.json', json_encode(['id'=>$argv[2], 'consistent'=>true, 'data_at'=>gmdate(DATE_ATOM),
    'attachments'=>[['disk_path'=>'attachments/demo.txt', 'size'=>18, 'sha256'=>hash('sha256','fixture attachment')]]]));
$zip->addFromString('database.sql', "-- isolated fixture\nCREATE TABLE tickets (id INTEGER);\n");
$zip->addFromString('private/artisan', 'fixture');
$zip->addFromString('public/index.php', 'fixture');
foreach (['private/bootstrap/app.php', 'private/vendor/autoload.php', 'private/composer.lock',
    'public/.htaccess', 'public/build/manifest.json', 'public/drawio/index.html'] as $path) {
    $zip->addFromString($path, 'fixture');
}
$zip->addFromString('private/storage/app/private/attachments/demo.txt', 'fixture attachment');
$zip->close();
PHP);
            config(['backup.state' => $root.'/state', 'backup.age' => $age, 'backup.rclone' => $rclone,
                'backup.recipient' => $recipient, 'backup.snapshot_program' => $provider, 'backup.remote_config' => null,
                'app.key' => 'base64:'.base64_encode(random_bytes(32)), 'queue.default' => 'database']);
            Queue::fake();
            $store = app(BackupRepository::class);
            $transport = app(BackupTransport::class);
            $service = app(ManualBackupService::class);
            $controller = app(BackupController::class);
            $request = Request::create('/admin/backups/destinations', 'POST', ['name' => 'Test DAV', 'folder' => 'cits',
                'type' => 'webdav', 'endpoint' => 'https://'.$address, 'username' => 'tester', 'password' => $password]);
            $controller->destination($request, $store, $transport);
            $destination = $store->records('destinations')[0];
            $key = $destination['id'];
            $this->assertStringNotContainsString($password, json_encode($store->get('credentials', $key)));
            $probe = $controller->probe($key, $store, $transport);
            $this->assertSame(302, $probe->getStatusCode());
            $this->assertSame(128, filesize($root.'/remote/cits/'.$key.'.zip.age.probe'));
            $transport->rotateCredentials($destination, 'tester', $password);
            $bad = $destination;
            $bad['id'] = (string) Str::uuid();
            $bad['profile'] = 'missing';
            unset($bad['credential_id']);
            $store->save('destinations', $bad);
            // Register an initially valid second profile, then simulate its loss before transfer.
            config(['backup.remote_config' => $root.'/remotes.conf']);
            file_put_contents($root.'/remotes.conf', "[missing]\ntype = webdav\nurl = https://".$address."\n");
            $id = (string) Str::uuid();
            $end = now()->addDays(30)->toDateString();
            $service->start($id, [$key, $bad['id']], 1, $end);
            $service->start($id, [$key, $bad['id']], 1, $end);
            Queue::assertPushed(ManualFullBackup::class, 1);
            $controller->update(Request::create('/', 'PUT', ['name' => 'Updated', 'folder' => 'new-folder', 'enabled' => 0]), $key, $store);
            $this->assertFalse($store->get('destinations', $key)['enabled']);
            $this->assertSame('cits', $store->get('runs', $id)['destinations'][$key]['folder']);
            file_put_contents($root.'/remotes.conf', '');
            (new ManualFullBackup($id))->handle($service);
            $run = $store->get('runs', $id);
            $this->assertSame('partial', $run['status'], json_encode($run));
            $this->assertSame('verified', $run['destinations'][$key]['status']);
            $cipher = $service->download($id, $key);
            $this->assertSame($run['sha256'], hash_file('sha256', $cipher));
            (new Process([$age, '-d', '-i', $root.'/identity', '-o', $root.'/restore.zip', $cipher]))->mustRun();
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($root.'/restore.zip'));
            $this->assertSame('fixture attachment', $zip->getFromName('private/storage/app/private/attachments/demo.txt'));
            $zip->close();
            $this->assertFileExists($root.'/remote/cits/'.$id.'.zip.age.verified.json');
            $receiptResponse = $controller->receipt($id, $key, $store, $transport);
            $this->assertSame($run['sha256'], json_decode(file_get_contents($receiptResponse->getFile()->getPathname()), true)['sha256']);
            $obscure = new Process([$rclone, 'obscure', '-']);
            $obscure->setInput($password);
            file_put_contents($root.'/remotes.conf', "[missing]\ntype = webdav\nurl = https://".$address."\nuser = tester\npass = ".trim($obscure->mustRun()->getOutput())."\n");
            $service->execute($id);
            $this->assertSame('verified', $store->get('runs', $id)['status']);
            $this->assertSame($run['data_at'], $store->get('runs', $id)['data_at']);
            // Phase-one batches predate the mode field and still offer a standalone restore set.
            $legacy = $store->get('runs', $id);
            unset($legacy['mode']);
            $store->save('runs', $legacy);
            $legacyPath = $root.'/remote/cits/'.$id.'.zip.age.verified.json';
            $originalReceipt = file_get_contents($legacyPath);
            $earlyReceipt = json_decode($originalReceipt, true);
            unset($earlyReceipt['object'], $earlyReceipt['type'], $earlyReceipt['base_id']);
            file_put_contents($legacyPath, json_encode($earlyReceipt));
            $this->assertSame(200, $controller->receipt($id, $key, $store, $transport)->getStatusCode());
            $earlyReceipt['bytes']++;
            file_put_contents($legacyPath, json_encode($earlyReceipt));
            try {
                $controller->receipt($id, $key, $store, $transport);
                $this->fail('Mismatched receipt returned');
            } catch (HttpException $e) {
                $this->assertSame(503, $e->getStatusCode());
            }
            file_put_contents($legacyPath, $originalReceipt);
            $sets = app(BackupRestoreSet::class);
            $legacyBundle = $sets->build($id, $key);
            $this->assertTrue($zip->open($legacyBundle));
            $this->assertSame([$id], array_column(json_decode($zip->getFromName('restore-set.json'), true)['parts'], 'id'));
            $zip->close();
            $controller->update(Request::create('/', 'PUT', ['name' => 'Updated', 'folder' => 'cits', 'enabled' => 1]), $key, $store);
            $base = (string) Str::uuid();
            $service->start($base, [$key], 1, $end, 'differential');
            $service->execute($base);
            $this->assertSame('base', $store->get('runs', $base)['destinations'][$key]['type']);
            $diff = (string) Str::uuid();
            $extended = now()->addDays(80)->toDateString();
            $service->start($diff, [$key], 1, $extended, 'differential');
            $service->execute($diff);
            $this->assertSame($extended, $store->get('runs', $base)['destinations'][$key]['required_until']);
            $this->assertTrue($zip->open($sets->build($diff, $key)));
            $this->assertSame([$base, $diff], array_column(json_decode($zip->getFromName('restore-set.json'), true)['parts'], 'id'));
            $zip->close();
            file_put_contents($root.'/remote/cits/'.$id.'.zip.age', 'bad ciphertext');
            try {
                $service->download($id, $key);
                $this->fail('Corrupt remote accepted');
            } catch (HttpException $e) {
                $this->assertSame(503, $e->getStatusCode());
            }
            $this->assertSame('failed', $store->get('runs', $id)['destinations'][$key]['status']);
            foreach (['s3', 'sftp'] as $type) {
                $this->verifyAdditionalTransport($type, $root, $rclone, $password, $transport);
            }
            $store->save('destinations', ['limit_bytes' => 1] + $bad);
            $limited = (string) Str::uuid();
            $service->start($limited, [$bad['id'], $key], 1, $end);
            $service->execute($limited);
            $copies = $store->get('runs', $limited)['destinations'];
            $this->assertSame('容量檢查失敗', $copies[$bad['id']]['error']);
            $this->assertSame('verified', $copies[$key]['status']);
            $sample = (string) Str::uuid();
            $before = $transport->usage($destination);
            $transport->transfer($cipher, $transport->remote($destination, $sample), $destination);
            $this->assertSame($before + filesize($cipher), $transport->usage($destination));
            $oldAt = '2000-01-20T00:00:00Z';
            $receipt = $root.'/cleanup-receipt.json';
            file_put_contents($receipt, json_encode(['id' => $sample, 'sha256' => $run['sha256'], 'key_id' => $run['key_id']]));
            $transport->transfer($receipt, $transport->remote($destination, $sample).'.verified.json', $destination);
            $store->save('runs', ['id' => $sample, 'created_at' => $oldAt, 'data_at' => $oldAt, 'expires' => '2000-02-20',
                'status' => 'verified', 'bytes' => filesize($cipher), 'destinations' => [$key => $destination + ['status' => 'verified', 'verified_at' => $oldAt]]]);
            $retention = app(BackupRetention::class);
            $cleanup = $retention->preview(1);
            $this->assertSame([$sample], array_column($cleanup['items'], 'run'));
            $this->assertFileExists($root.'/remote/cits/'.$sample.'.zip.age');
            $retention->approve($cleanup['id'], 1);
            $this->assertSame('cleaned', $store->get('cleanup', $cleanup['id'])['items'][0]['result']);
            $this->assertSame($before, $transport->usage($destination));
            file_put_contents($provider, str_replace("'size'=>18", "'size'=>17", file_get_contents($provider)));
            $controller->update(Request::create('/', 'PUT', ['name' => 'Updated', 'folder' => 'cits', 'enabled' => 1]), $key, $store);
            $mismatch = (string) Str::uuid();
            $service->start($mismatch, [$key], 1, $end);
            $service->execute($mismatch);
            $this->assertSame('failed', $store->get('runs', $mismatch)['status']);
            $this->assertFileDoesNotExist($root.'/remote/cits/'.$mismatch.'.zip.age.verified.json');
            $this->assertDirectoryDoesNotExist($root.'/state/work/'.$mismatch);
        } finally {
            $server?->stop();
            unset($_SERVER['RCLONE_CA_CERT']);
            putenv('RCLONE_CA_CERT');
            $files->deleteDirectory($root);
        }
    }

    private function verifyAdditionalTransport(string $type, string $root, string $rclone, string $password, BackupTransport $transport): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        [, $port] = explode(':', $address);
        $settings = ['type' => $type, 'username' => 'tester', 'password' => $password,
            'region' => 'us-east-1', 'port' => $port];
        if ($type === 's3') {
            $settings['endpoint'] = 'https://'.$address;
            $flags = ['--auth-key', 'tester,'.$password, '--cert', $root.'/tls.crt', '--key', $root.'/tls.key'];
        } else {
            $settings['endpoint'] = '127.0.0.1';
            (new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-f', $root.'/hostkey']))->mustRun();
            file_put_contents($root.'/known_hosts', '[127.0.0.1]:'.$port.' '.trim(file_get_contents($root.'/hostkey.pub'))."\n");
            config(['backup.known_hosts' => $root.'/known_hosts']);
            $flags = ['--user', 'tester', '--pass', $password, '--key', $root.'/hostkey'];
        }
        $server = new Process([$rclone, 'serve', $type, $root.'/remote', '--addr', $address, ...$flags]);
        $server->start();
        try {
            for ($i = 0; $i < 100; $i++) {
                $probe = @stream_socket_client('tcp://'.$address, timeout: 0.1);
                if ($probe) {
                    fclose($probe);
                    break;
                }
                usleep(50000);
            }
            $destination = $transport->configure((string) Str::uuid(), $settings) + ['folder' => 'cits-test'];
            $remote = $transport->remote($destination, (string) Str::uuid());
            $source = $root.'/sample';
            file_put_contents($source, random_bytes(8192));
            $transport->transfer($source, $remote, $destination);
            $transport->retrieve($remote, $source.'.readback', hash_file('sha256', $source), $destination);
            $this->assertFileEquals($source, $source.'.readback');
        } finally {
            $server->stop();
        }
    }
}
