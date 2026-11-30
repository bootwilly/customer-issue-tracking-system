<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ManualFullBackup;
use App\Repositories\BackupRepository;
use App\Services\Backup\BackupLineage;
use App\Services\Backup\BackupRestoreSet;
use App\Services\Backup\BackupRetention;
use App\Services\Backup\BackupScheduler;
use App\Services\Backup\BackupTransport;
use App\Services\Backup\ManualBackupService;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BackupController extends Controller
{
    public function index(BackupRepository $store, BackupTransport $transport, BackupLineage $lineage)
    {
        $runs = $store->records('runs');
        $byRun = array_column($runs, null, 'id');
        $destinations = $store->records('destinations');
        foreach ($destinations as &$destination) {
            $base = $lineage->active($runs, $destination);
            $destination['active_base'] = ($base['destinations'][$destination['id']]['status'] ?? null) === 'verified' ? $base['id'] : null;
            $destination['latest_data'] = null;
            $key = $destination['id'];
            foreach ($runs as $run) {
                $copy = $run['destinations'][$key] ?? [];
                if (($copy['status'] ?? '') !== 'verified' || empty($run['data_at']) ||
                    $copy['folder'] !== $destination['folder'] || ($copy['scope'] ?? null) !== ($destination['scope'] ?? null) ||
                    (isset($copy['base_id']) && ($byRun[$copy['base_id']]['destinations'][$key]['status'] ?? '') !== 'verified')) {
                    continue;
                }
                $at = Carbon::parse($run['data_at']);
                if (! $at->isFuture() && (! $destination['latest_data'] || $at->gt($destination['latest_data']))) {
                    $destination['latest_data'] = $at;
                    $destination['last_verified'] = $copy['verified_at'] ?? null;
                }
            }
        }
        unset($destination);
        $schedules = $store->records('schedules');
        foreach ($schedules as &$schedule) {
            $schedule['preview'] = app(BackupScheduler::class)->preview($schedule);
        }
        unset($schedule);

        return view('admin.backups.index', [
            'profiles' => $transport->profiles(), 'protocols' => BackupTransport::TYPES,
            'destinations' => $destinations, 'byId' => $byRun,
            'runs' => $runs, 'requestId' => (string) Str::uuid(),
            'schedules' => $schedules, 'slots' => $store->records('slots'),
            'monitorReport' => $store->monitorReport(),
            'cleanupBatches' => $store->records('cleanup'), 'capacityStates' => array_column($store->records('capacity'), null, 'id'),
            'statusLabels' => ['queued' => '等待執行', 'capturing' => '擷取中', 'transferring' => '傳輸中',
                'verified' => '已校驗', 'partial' => '部分成功', 'failed' => '失敗', 'skipped' => '未傳輸',
                'cleaning' => '清理待完成', 'cleaned' => '已依核准清理'],
        ]);
    }

    public function schedule(Request $request, BackupScheduler $scheduler, ?string $schedule = null)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80'],
            'mode' => ['required', Rule::in(['full', 'base', 'differential'])],
            'frequency' => ['nullable', Rule::in(['twice', 'daily', 'weekly'])],
            'time' => ['required', 'date_format:H:i', 'regex:/:[0-5][05]$/'],
            'weekday' => ['required', 'integer', 'between:0,6'],
            'destinations' => ['required', 'array', 'min:1'], 'destinations.*' => ['required', 'uuid', 'distinct']]);
        $scheduler->save($data, (int) $request->user()->getKey(), $schedule);

        return to_route('admin.backups.index')->with('status', '排程已儲存。');
    }

    public function toggleSchedule(Request $request, BackupScheduler $scheduler, string $schedule)
    {
        $request->validate(['enabled' => ['required', 'boolean']]);
        $scheduler->toggle($schedule, $request->boolean('enabled'));

        return to_route('admin.backups.index')->with('status', '排程狀態已更新。');
    }

    public function destination(Request $request, BackupRepository $store, BackupTransport $transport)
    {
        $profiles = $transport->profiles();
        $rules = [
            'name' => ['required', 'string', 'max:80'],
            'folder' => $this->folderRules(),
            'limit_bytes' => ['nullable', 'integer', 'min:1', 'max:9007199254740991'],
        ];
        $id = (string) Str::uuid();
        if ($request->filled('profile')) {
            $data = $request->validate($rules + ['profile' => ['required', Rule::in(array_keys($profiles))]]);
            $connection = ['profile' => $data['profile'], 'protocol' => $profiles[$data['profile']]];
        } else {
            $url = in_array($request->input('type'), ['webdav', 's3'], true);
            $data = $request->validate($rules + [
                'type' => ['required', Rule::in(array_keys(BackupTransport::TYPES))],
                'endpoint' => ['required', 'string', 'max:500', $url ? 'url:https' : 'regex:/\A[a-zA-Z0-9.-]+\z/D'],
                'username' => ['required', 'string', 'max:250'], 'password' => ['required', 'string', 'max:4096'],
                'region' => ['nullable', 'string', 'max:80'], 'port' => ['nullable', 'integer', 'between:1,65535'],
            ]);
            if ($url && (parse_url($data['endpoint'], PHP_URL_USER) !== null || parse_url($data['endpoint'], PHP_URL_QUERY) !== null)) {
                throw ValidationException::withMessages(['endpoint' => '網址不可包含憑證或查詢參數。']);
            }
            try {
                $connection = $transport->configure($id, $data + ['region' => null]);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['endpoint' => '無法保存連線，請檢查傳輸工具、應用金鑰及 SFTP 主機指紋設定。']);
            }
        }
        $store->save('destinations', $connection + ['name' => $data['name'], 'folder' => $data['folder'], 'id' => $id, 'limit_bytes' => $data['limit_bytes'] ?? null,
            'endpoint' => $data['endpoint'] ?? $data['profile'],
            'created_at' => now()->utc()->toIso8601String()]);

        return to_route('admin.backups.index')->with('status', '已新增目的地。');
    }

    private function folderRules(): array
    {
        return ['required', 'string', 'max:240', 'regex:~\A[\pL\pN_-][\pL\pN_. -]*(?:/[\pL\pN_-][\pL\pN_. -]*)*\z~uD'];
    }

    public function update(Request $request, string $destination, BackupRepository $store)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'folder' => $this->folderRules(),
            'limit_bytes' => ['nullable', 'integer', 'min:1', 'max:9007199254740991'], 'check_lock' => ['sometimes', 'boolean'],
            'enabled' => ['required', 'boolean']]);
        $store->synchronized('capture', function () use ($store, $destination, $request, $data) {
            $record = $store->get('destinations', $destination);
            if ($record['folder'] !== $data['folder']) {
                $record['scope'] = (string) Str::uuid();
            }
            $store->save('destinations', array_replace($record, $data, ['enabled' => $request->boolean('enabled')]));
        });

        return to_route('admin.backups.index')->with('status', '已更新目的地。歷史備份沿用原目錄。');
    }

    public function cleanupPreview(Request $request, BackupRetention $retention)
    {
        $retention->preview((int) $request->user()->getKey());

        return to_route('admin.backups.index')->with('status', '清理候選已建立，請核對後核准。');
    }

    public function cleanupApprove(Request $request, string $batch, BackupRetention $retention)
    {
        $request->validate(['confirm' => ['accepted']]);
        $retention->approve($batch, (int) $request->user()->getKey());

        return to_route('admin.backups.index')->with('status', '已更新核准批次，請查閱逐項結果。');
    }

    public function extend(Request $request, string $run, BackupRetention $retention)
    {
        $data = $request->validate(['until' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now('Asia/Taipei')->toDateString()]]);
        $retention->extend($run, $data['until'], (int) $request->user()->getKey());

        return to_route('admin.backups.index')->with('status', '已延長保留期限。');
    }

    public function probe(string $destination, BackupRepository $store, BackupTransport $transport)
    {
        $record = $store->get('destinations', $destination);
        $temp = $store->directory('probes').'/'.Str::uuid();
        $readback = $temp.'.readback';
        try {
            $store->synchronized('probe-'.$destination, function () use ($temp, $record, $transport, $readback, $destination) {
                file_put_contents($temp, random_bytes(128));
                $remote = $transport->remote($record, $destination).'.probe';
                $transport->transfer($temp, $remote, $record, 15);
                $transport->retrieve($remote, $readback, hash_file('sha256', $temp), $record, 15);
            });
        } catch (\Throwable) {
            return to_route('admin.backups.index')->withErrors(['probe' => '測試失敗：請檢查目的地連線、寫入與讀回權限。']);
        } finally {
            app(Filesystem::class)->delete([$temp, $readback]);
        }

        return to_route('admin.backups.index')->with('status', '已驗證測試檔寫入、讀回及 SHA-256。');
    }

    public function credentials(Request $request, string $destination, BackupRepository $store, BackupTransport $transport)
    {
        $record = $store->get('destinations', $destination);
        abort_unless(isset($record['credential_id']), 409);
        $data = $request->validate(['username' => ['required', 'string', 'max:250'], 'password' => ['required', 'string', 'max:4096']]);
        try {
            $transport->rotateCredentials($record, $data['username'], $data['password']);
        } catch (\Throwable) {
            return to_route('admin.backups.index')->withErrors(['credentials' => '無法更新憑證，請檢查連線工具設定。']);
        }

        return to_route('admin.backups.index')->with('status', '已更新同一端點的憑證，請測試連線。');
    }

    public function start(Request $request, ManualBackupService $service)
    {
        $data = $request->validate(['mode' => ['sometimes', Rule::in(['full', 'base', 'differential'])],
            'request_id' => ['required', 'uuid'], 'destinations' => ['required', 'array', 'min:1'],
            'destinations.*' => ['required', 'uuid', 'distinct'], 'expires' => ['required', 'date_format:Y-m-d',
                'after_or_equal:'.now('Asia/Taipei')->addDays(30)->toDateString()]]);
        $service->start($data['request_id'], $data['destinations'], (int) $request->user()->getKey(), $data['expires'], $data['mode'] ?? 'full');

        return to_route('admin.backups.index')->with('status', '備份已排入背景佇列。');
    }

    public function restoreSet(string $run, string $destination, BackupRestoreSet $sets)
    {
        $path = $sets->build($run, $destination);
        logger()->info('backup.restore-set.download', ['run' => $run, 'destination' => $destination, 'actor' => auth()->id()]);

        return response()->download($path, $run.'-restore.zip', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend(true);
    }

    public function receipt(string $run, string $destination, BackupRepository $store, BackupTransport $transport)
    {
        $batch = $store->get('runs', $run);
        $copy = $batch['destinations'][$destination] ?? [];
        abort_unless(($copy['status'] ?? '') === 'verified', 404);
        $tmp = $store->directory('downloads').'/'.Str::uuid().'.json';
        $remote = $transport->remote($copy, $copy['object_id'] ?? $run);
        try {
            $transport->transfer($remote.'.verified.json', $tmp, $copy);
            $data = json_decode(file_get_contents($tmp), true, flags: JSON_THROW_ON_ERROR);
            $legacy = ! isset($batch['mode']) && ! isset($copy['object_id']) && ! isset($data['type']) && ! isset($data['object']) &&
                empty($data['base_id']) && empty($copy['base_id']);
            if (($data['id'] ?? null) !== $run || ($data['sha256'] ?? null) !== ($copy['sha256'] ?? $batch['sha256']) ||
                ($data['base_id'] ?? null) !== ($copy['base_id'] ?? null) || ($data['data_at'] ?? null) !== $batch['data_at'] ||
                ($data['key_id'] ?? null) !== ($copy['key_id'] ?? $batch['key_id']) ||
                ($data['bytes'] ?? null) !== ($copy['bytes'] ?? $batch['bytes']) ||
                (! $legacy && ($data['object'] ?? null) !== ($copy['object_id'] ?? $run).'.zip.age')) {
                throw new \RuntimeException('Receipt mismatch');
            }
        } catch (\Throwable) {
            app(Filesystem::class)->delete($tmp);
            abort(503, '遠端驗證清單無法核對。');
        }

        return response()->download($tmp, $run.'.verified.json', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend(true);
    }

    public function retry(string $run, BackupRepository $store)
    {
        $record = $store->get('runs', $run);
        abort_unless(($record['can_retry'] ?? false) && in_array($record['status'], ['failed', 'partial'], true), 409);
        dispatch(new ManualFullBackup($run));

        return to_route('admin.backups.index')->with('status', '已排入重傳。');
    }

    public function download(string $run, string $destination, ManualBackupService $service)
    {
        $file = $service->download($run, $destination);
        logger()->info('backup.download.authorized', ['run' => $run, 'destination' => $destination, 'actor' => auth()->id()]);

        return response()->download($file, $run.'.zip.age',
            ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend(true);
    }
}
