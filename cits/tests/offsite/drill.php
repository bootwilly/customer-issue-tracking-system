<?php

// Local subprocess of drill.py. All runtime files live under its private temporary directory.
use App\Exceptions\BusinessException;
use App\Http\Controllers\Upload\AttachmentController;
use App\Http\Middleware\EnsureAdmin;
use App\Models\Attachment;
use App\Models\User;
use App\Repositories\AttachmentRepository;
use App\Repositories\BackupRepository;
use App\Repositories\UserRepository;
use App\Services\AuthLogService;
use App\Services\Backup\BackupTransport;
use App\Services\Backup\ManualBackupService;
use App\Services\Flow\FlowRenderer;
use App\Services\IssueService;
use App\Services\TicketService;
use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpKernel\Exception\HttpException;

[$script, $operation, $appRoot, $work] = $argv;
require $appRoot.'/vendor/autoload.php';
$app = require $appRoot.'/bootstrap/app.php';
if (PHP_OS_FAMILY === 'Windows') {
    $app->addAbsoluteCachePathPrefix(substr($work, 0, 3));
}
$app->loadEnvironmentFrom('.env.offline-unused');
$app->useStoragePath($operation === 'verify' ? $appRoot.'/storage' : $work.'/runtime');
$app->usePublicPath($appRoot.'/public');
$app->make(Kernel::class)->bootstrap();
config(['app.key' => getenv('APP_KEY'), 'database.default' => 'sqlite',
    'database.connections.sqlite.database' => getenv('DRILL_DB'),
    'database.connections.sqlite.options' => [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY],
    'database.connections.sqlite.foreign_key_constraints' => null,
    'queue.default' => 'null', 'mail.default' => 'array', 'session.driver' => 'array', 'cache.default' => 'array',
    'backup.state' => $work.'/state', 'backup.snapshot_program' => null, 'backup.age' => getenv('DRILL_AGE'),
    'backup.recipient' => getenv('DRILL_RECIPIENT'), 'filesystems.disks.local.root' => $work.'/uploads',
    'filesystems.disks.public.root' => $work.'/public-files']);
DB::purge('sqlite');

if ($operation === 'capture' || $operation === 'escrow-demo') {
    // The bundled demo database has a site-specific seed password. Escrow it only for that fixture.
    if (getenv('DRILL_BUNDLED_DEMO') && is_file($appRoot.'/.env')) {
        $values = Dotenv::parse(file_get_contents($appRoot.'/.env'));
        $value = $values['ADMIN_INITIAL_PASSWORD'] ?? '';
        if ($value !== '') {
            file_put_contents($work.'/vault/demo-login', $value);
        }
    }
    if ($operation === 'escrow-demo') {
        return;
    }
    if ($release = getenv('DRILL_SOURCE_RELEASE')) {
        $app->setBasePath($release);
        $app->usePublicPath($release.'/public');
    }
    $store = app(BackupRepository::class);
    $disk = new class($store) extends BackupTransport
    {
        public function remote(array $d, string $id): string
        {
            return $d['folder'].'/'.$id.'.zip.age';
        }

        public function transfer(string $from, string $to, array $d, ?int $timeout = null): void
        {
            if (! copy($from, $to)) {
                throw new RuntimeException('Local transfer failed');
            }
        }
    };
    $app->instance(BackupTransport::class, $disk);
    $id = (string) Str::uuid();
    $key = (string) Str::uuid();
    $store->save('destinations', ['id' => $key, 'name' => 'lab', 'folder' => $work.'/remote', 'protocol' => 'SFTP', 'endpoint' => 'lab', 'profile' => 'fixture', 'created_at' => now()->toIso8601String()]);
    file_put_contents($work.'/uploads/escrow-check', Crypt::encryptString('recovery-canary'));
    $service = app(ManualBackupService::class);
    $service->start($id, [$key], 1, now()->addMonth()->toDateString(), 'full', ['drill' => true]);
    $service->execute($id);
    $run = $store->get('runs', $id);
    if ($run['status'] !== 'verified') {
        throw new RuntimeException($run['error'] ?? 'Capture failed');
    }
    echo json_encode(['id' => $id, 'data_at' => $run['data_at'], 'key_id' => $run['key_id']]);

    return;
}

function check(bool $pass, string $label): void
{
    if (! $pass) {
        throw new RuntimeException($label);
    }
}
check(DB::selectOne('SELECT integrity_check FROM pragma_integrity_check')->integrity_check === 'ok', 'Restored database integrity');
check(realpath(DB::selectOne("SELECT file FROM pragma_database_list WHERE name='main'")->file) === realpath(getenv('DRILL_DB')), 'Restored database path');
check(Crypt::decryptString(file_get_contents($appRoot.'/storage/app/private/escrow-check')) === 'recovery-canary', 'Escrow app key');
$document = file_get_contents($appRoot.'/storage/app/private/meeting.md');
file_put_contents($work.'/meeting.html', app(FlowRenderer::class)->render($document));
if (getenv('DRILL_SCHEMA_SMOKE')) {
    config(['backup.state' => $appRoot.'/storage/app/backup-center']);
    check(DB::selectOne("SELECT COUNT(*) AS n FROM pragma_table_info('issues') WHERE name='deleted_at'")->n === 1, 'Current schema');
    $http = app(Illuminate\Contracts\Http\Kernel::class);
    $guest = $http->handle(Request::create('/admin/backups'));
    check($guest->isRedirect(), 'Guest backup route');
    Auth::setUser(User::query()->where('is_admin', true)->firstOrFail());
    $page = $http->handle(Request::create('/admin/backups'));
    check($page->getStatusCode() === 200 && str_contains($page->getContent(), '站外 RPO') && str_contains($page->getContent(), 'lab'), 'Restored current backup center');
    echo json_encode(['admin_page' => 200, 'guest_route' => $guest->getStatusCode(), 'database' => 'ok', 'escrow' => 'ok']);

    return;
}
$seed = file_get_contents($appRoot.'/database/seeders/DemoSeeder.php');
preg_match("/'password'\s*=>\s*'([^']+)'/", $seed, $demo);
$adminSeed = file_get_contents($appRoot.'/database/seeders/DatabaseSeeder.php');
preg_match("/'password'\s*=>\s*'([^']+)'/", $adminSeed, $admin);
$roles = [];
$users = DB::table('users')->where('status', 'active')->get();
$vaultPassword = is_file($work.'/offline/demo-login') ? file_get_contents($work.'/offline/demo-login') : '';
$app->instance(UserRepository::class, new class extends UserRepository
{
    public function touchLogin(User $user): void {}
});
$app->instance(AuthLogService::class, new class extends AuthLogService
{
    public function __construct() {}

    public function record(Request $request, string $event, ?User $user = null, ?string $login = null, ?string $detail = null): void {}
});
$issue = DB::table('issues')->first();
check($issue !== null, 'Restored issues missing');
$comment = DB::table('ticket_comments')->first();
check($comment !== null, 'Restored customer ticket comment');
$png = Finder::create()->files()->in($appRoot.'/public/drawio')->name('*.png')->getIterator();
$png->rewind();
$image = $appRoot.'/public/drawio/'.$png->current()->getRelativePathname();
config(['filesystems.disks.local.root' => $appRoot]);
// The bundled demo has a real ticket comment but no attachment rows. Inject only the two
// document descriptors; authorization, project lookups, restored bytes and HTTP responses are real.
$app->instance(AttachmentRepository::class, new class($image, $appRoot, $comment->id) extends AttachmentRepository
{
    public function __construct(private string $image, private string $root, private int $comment) {}

    public function find(int $id): ?Attachment
    {
        $a = new Attachment;
        $a->setRawAttributes(['id' => $id, 'state' => 'bound', 'owner_type' => 'ticket_comment', 'owner_id' => $this->comment,
            'disk_path' => $id === 1 ? 'storage/app/private/drill-attachment.bin' : substr($this->image, strlen($this->root) + 1),
            'original_name' => $id === 1 ? 'sample.bin' : 'picture.png', 'mime' => $id === 1 ? 'application/octet-stream' : 'image/png']);

        return $a;
    }
});
$http = app(Illuminate\Contracts\Http\Kernel::class);
foreach ($users as $u) {
    $role = $u->is_admin ? 'admin' : $u->user_type;
    if (isset($roles[$role])) {
        continue;
    }
    foreach (array_filter([$u->is_admin ? ($vaultPassword ?: getenv('DRILL_ADMIN_PASSWORD')) : '', $admin[1] ?? '', $demo[1] ?? '']) as $password) {
        $login = $http->handle(Request::create('/login', 'POST', ['login' => $u->account, 'password' => $password]));
        if ($login->isRedirect() && Auth::id() === $u->id) {
            $request = Request::create('/admin/backups');
            $request->setUserResolver(fn () => Auth::user());
            try {
                $result = app(EnsureAdmin::class)->handle($request, fn () => response('ok'))->getStatusCode();
            } catch (HttpException $e) {
                $result = $e->getStatusCode();
            }
            check($result === ($u->is_admin ? 200 : 403), 'Administrator boundary');
            $ticket = app(TicketService::class)->get($comment->ticket_id, $issue->project_id);
            check($ticket->id === $comment->ticket_id, 'Restored customer ticket and comment');
            try {
                $found = app(IssueService::class)->get($issue->id, $issue->project_id, Auth::user());
                check($role !== 'client' && $found->id === $issue->id, 'Internal issue visibility');
            } catch (BusinessException $e) {
                check($role === 'client', 'Unexpected issue denial');
            }
            foreach ([1, 2] as $part) {
                $download = app(AttachmentController::class)->show($request, $part);
                $expected = $part === 1 ? $appRoot.'/storage/app/private/drill-attachment.bin' : $image;
                check($download->getStatusCode() === 200 && hash_file('sha256', $download->getFile()->getPathname()) === hash_file('sha256', $expected), 'Restored attachment bytes');
                check(str_starts_with($download->headers->get('Content-Disposition'), $part === 1 ? 'attachment' : 'inline'), 'Disposition');
            }
            $roles[$role] = $result;
            session()->flush();
            Auth::forgetGuards();
            break;
        }
    }
}
$page = $http->handle(Request::create('/mescits/', 'GET', server: [
    'SCRIPT_NAME' => '/mescits/index.php', 'SCRIPT_FILENAME' => $appRoot.'/public/index.php', 'PHP_SELF' => '/mescits/index.php',
]));
check($page->getStatusCode() === 200, 'Restored login page '.$page->getStatusCode());
check(str_contains($page->getContent(), '/mescits/build/'), 'Restored login page asset prefix');
echo json_encode(['roles' => $roles, 'login_page' => 200, 'issues' => DB::table('issues')->count(),
    'ticket_comments' => DB::table('ticket_comments')->count(), 'attachment_rows' => DB::table('attachments')->count(), 'fixture_attachments' => 2,
    'projects' => DB::table('projects')->count(), 'database' => 'ok', 'escrow' => 'ok']);
