<?php

namespace App\Services\Backup;

use App\Repositories\BackupRepository;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

class BackupTransport
{
    public function __construct(private BackupRepository $store) {}

    public const TYPES = ['webdav' => 'HTTPS WebDAV', 'sftp' => 'SFTP', 's3' => 'S3', 'smb' => 'SMB 3'];

    public function configure(string $id, array $input): array
    {
        $type = $input['type'];
        $settings = ['type' => $type];
        if ($type === 's3') {
            $settings += ['provider' => 'Other', 'endpoint' => $input['endpoint'], 'region' => $input['region'] ?: 'us-east-1',
                'access_key_id' => $input['username'], 'secret_access_key' => $input['password']];
        } elseif ($type === 'smb') {
            $settings += ['host' => $input['endpoint'], 'port' => $input['port'] ?? 445,
                'user' => $input['username'], 'password' => $input['password']];
        } else {
            $process = new Process([config('backup.rclone'), 'obscure', '-']);
            $process->setInput($input['password']);
            if ($process->run() !== 0) {
                throw new RuntimeException('無法準備遠端憑證。');
            }
            $settings += ['user' => $input['username'], 'pass' => trim($process->getOutput())];
            if ($type === 'webdav') {
                $settings += ['url' => $input['endpoint'], 'vendor' => 'other'];
            } else {
                $settings += ['host' => $input['endpoint'], 'port' => $input['port'] ?? ($type === 'sftp' ? 22 : 445)];
                if ($type === 'sftp') {
                    $known = config('backup.known_hosts');
                    if (! $known || ! is_readable($known)) {
                        throw new RuntimeException('請維運人員先配置 SFTP 主機指紋清單。');
                    }
                    $settings['known_hosts_file'] = $known;
                }
            }
        }
        $this->store->save('credentials', ['id' => $id, 'cipher' => Crypt::encryptString(json_encode($settings, JSON_THROW_ON_ERROR))]);

        return ['profile' => 'managed', 'protocol' => self::TYPES[$type], 'credential_id' => $id];
    }

    public function profiles(): array
    {
        $config = config('backup.remote_config');
        if (! $config || ! is_readable($config)) {
            return [];
        }
        $sections = parse_ini_file($config, true, INI_SCANNER_RAW);
        if ($sections === false) {
            throw new RuntimeException('遠端連線設定無法讀取。');
        }
        $profiles = [];
        foreach ($sections as $name => $settings) {
            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $name)) {
                continue;
            }
            $protocol = match ($settings['type'] ?? '') {
                'webdav' => 'HTTPS WebDAV',
                's3' => 'S3',
                'sftp' => 'SFTP',
                default => null,
            };
            if ($protocol === 'HTTPS WebDAV' && ! str_starts_with(strtolower($settings['url'] ?? ''), 'https://')) {
                continue;
            }
            if ($protocol === 'S3' && ! empty($settings['endpoint']) && ! str_starts_with(strtolower($settings['endpoint']), 'https://')) {
                continue;
            }
            if ($protocol === 'SFTP' && empty($settings['known_hosts_file'])) {
                continue;
            }
            if ($protocol) {
                $profiles[$name] = $protocol;
            }
        }

        return $profiles;
    }

    public function rotateCredentials(array $destination, string $user, string $password): void
    {
        $id = $destination['credential_id'];
        $record = $this->store->get('credentials', $id);
        $settings = json_decode(Crypt::decryptString($record['cipher']), true, flags: JSON_THROW_ON_ERROR);
        $this->configure($id, ['type' => $settings['type'], 'username' => $user, 'password' => $password,
            'endpoint' => $settings['endpoint'] ?? $settings['url'] ?? $settings['host'],
            'port' => $settings['port'] ?? null, 'region' => $settings['region'] ?? null]);
    }

    private function connection(array $destination): array
    {
        $config = config('backup.remote_config');
        $environment = [];
        if (isset($destination['credential_id'])) {
            $credential = $this->store->get('credentials', $destination['credential_id']);
            $settings = json_decode(Crypt::decryptString($credential['cipher']), true, flags: JSON_THROW_ON_ERROR);
            if ($settings['type'] === 'smb') {
                return [null, [], $settings];
            }
            foreach ($settings as $key => $value) {
                $environment['RCLONE_CONFIG_MANAGED_'.strtoupper($key)] = (string) $value;
            }
            $config = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        }

        return [$config, $environment, null];
    }

    public function transfer(string $source, string $target, array $destination, ?int $timeout = null): void
    {
        [$config, $environment, $smb] = $this->connection($destination);
        if ($smb !== null) {
            $this->smbTransfer($source, $target, $smb, $timeout);

            return;
        }
        $process = new Process([config('backup.rclone'), '--config', $config, 'copyto', '--ignore-times', $source, $target], env: $environment);
        $process->setTimeout($timeout ?? config('backup.timeout'));
        $process->disableOutput();
        $exit = $process->run();
        if (in_array($exit, [3, 4], true) && str_starts_with($source, $destination['profile'].':')) {
            throw new \UnexpectedValueException('遠端目錄或物件不存在。');
        }
        if ($exit !== 0) {
            throw new RuntimeException('遠端傳輸失敗，請檢查目的地、憑證與空間。');
        }
    }

    private function smbTransfer(string $source, string $target, array $settings, ?int $timeout): void
    {
        $upload = str_starts_with($target, 'managed:');
        $remote = substr($upload ? $target : $source, strlen('managed:'));
        $local = $upload ? $source : $target;
        if (preg_match('/[";\r\n]/', $local) || ! preg_match('~\A[\pL\pN_./ -]+\z~uD', $remote)) {
            throw new RuntimeException('SMB 路徑包含無法使用的字元。');
        }
        [$share, $path] = explode('/', $remote, 2);
        $command = $upload ? sprintf('put "%s" "%s"', $local, $path) : sprintf('get "%s" "%s"', $path, $local);
        $process = new Process([config('backup.smbclient'), '//'.$settings['host'].'/'.$share,
            '--option=client min protocol=SMB3', '--port', (string) $settings['port'],
            '--user', $settings['user'], '-c', $command], env: ['PASSWD' => $settings['password']]);
        $process->setTimeout($timeout ?? config('backup.timeout'));
        if ($process->run() !== 0) {
            if (! $upload && preg_match('/\bNT_STATUS_(OBJECT_NAME_NOT_FOUND|OBJECT_PATH_NOT_FOUND|NO_SUCH_FILE)\b/',
                $process->getOutput().$process->getErrorOutput())) {
                throw new \UnexpectedValueException('遠端物件不存在。');
            }
            throw new RuntimeException('SMB 3 傳輸失敗，請檢查分享目錄與帳號。');
        }
    }

    public function remote(array $destination, string $id): string
    {
        if (! Str::isUuid($id) || (! isset($destination['credential_id']) && ($this->profiles()[$destination['profile']] ?? null) !== $destination['protocol'])) {
            throw new RuntimeException('連線設定已變更或無法使用。');
        }

        return $destination['profile'].':'.$destination['folder'].'/'.$id.'.zip.age';
    }

    public function usage(array $destination): int
    {
        $root = dirname($this->remote($destination, $destination['id']));
        [$config, $env, $smb] = $this->connection($destination);
        if ($smb) {
            [$share, $dir] = array_pad(explode('/', $destination['folder'], 2), 2, '');
            $process = $this->smbAdmin($smb, $share, $dir, 'recurse ON;du');
            $output = $process->getOutput();
            if ($process->isSuccessful() && ! str_contains($output.$process->getErrorOutput(), 'NT_STATUS_')
                && preg_match('/^\h*Total number of bytes:\h*([0-9]+)\h*\r?$/mi', $output, $match)) {
                return (int) $match[1];
            }
        } else {
            $versions = $destination['protocol'] === self::TYPES['s3'] ? ['--s3-versions'] : [];
            $p = new Process([config('backup.rclone'), '--config', $config, 'size', '--json', ...$versions, $root], env: $env);
            $p->setTimeout(config('backup.timeout'));
            $p->run();
            $data = json_decode($p->getOutput(), true);
            if ($p->isSuccessful() && is_int($data['bytes'] ?? null) && $data['bytes'] >= 0 && empty($data['sizeless'])) {
                return $data['bytes'];
            }
        }
        throw new RuntimeException('無法量測目的地容量。');
    }

    private function smbAdmin(array $smb, string $share, string $dir, string $command): Process
    {
        $p = new Process([config('backup.smbclient'), '//'.$smb['host'].'/'.$share, '--option=client min protocol=SMB3',
            '--port', (string) $smb['port'], '--user', $smb['user'], '-D', $dir ?: '.', '-c', $command],
            env: ['PASSWD' => $smb['password'], 'LC_ALL' => 'C']);
        $p->setTimeout(config('backup.timeout'));
        $p->run();

        return $p;
    }

    public function removable(array $destination, string $object): bool
    {
        if (empty($destination['check_lock']) && $destination['protocol'] !== self::TYPES['s3']) {
            return true;
        }
        $program = config('backup.lock_probe');
        if (! $program) {
            return false;
        }
        // A site-specific reader must confirm both payload and receipt, including object versions.
        $p = new Process([$program, $destination['id'], $this->remote($destination, $object)]);
        $p->setTimeout(30);
        if ($p->run() !== 0) {
            return false;
        }
        $result = trim($p->getOutput());
        if ($destination['protocol'] === self::TYPES['s3']) {
            return $result === 'unlocked-unversioned' || ($result === 'unlocked' && config('backup.s3_prune'));
        }

        return $result === 'unlocked';
    }

    public function removeObject(array $destination, string $object, bool $receipt): void
    {
        $remote = $this->remote($destination, $object).($receipt ? '.verified.json' : '');
        if ($destination['protocol'] === self::TYPES['s3'] && config('backup.s3_prune')) {
            // Versioned buckets need version-aware removal; an ordinary delete can merely insert a delete marker.
            $p = new Process([config('backup.s3_prune'), $destination['id'], $remote]);
            $p->setTimeout(config('backup.timeout'));
            if ($p->run() === 0 && trim($p->getOutput()) === 'absent') {
                return;
            }
            throw new RuntimeException('無法確認 S3 指定物件版本已清理。');
        }
        [$config, $env, $smb] = $this->connection($destination);
        if ($smb) {
            [$share, $dir] = array_pad(explode('/', $destination['folder'], 2), 2, '');
            $p = $this->smbAdmin($smb, $share, $dir, 'del "'.basename($remote).'"');
            $out = $p->getOutput().$p->getErrorOutput();
            if (($p->isSuccessful() && ! str_contains($out, 'NT_STATUS_')) || str_contains($out, 'NT_STATUS_OBJECT_NAME_NOT_FOUND')) {
                return;
            }
        } else {
            $p = new Process([config('backup.rclone'), '--config', $config, 'deletefile', $remote], env: $env);
            $p->setTimeout(config('backup.timeout'));
            if (in_array($p->run(), [0, 4], true)) {
                return;
            }
        }
        throw new RuntimeException('遠端拒絕清理或連線失敗。');
    }

    public function retrieve(string $remote, string $local, string $digest, array $destination, ?int $timeout = null): void
    {
        $this->transfer($remote, $local, $destination, $timeout);
        if (! hash_equals($digest, hash_file('sha256', $local))) {
            throw new \UnexpectedValueException('遠端檔案 SHA-256 不符。');
        }
    }
}
