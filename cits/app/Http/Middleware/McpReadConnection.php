<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LogicException;
use Pdo\Sqlite;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

class McpReadConnection
{
    public function handle(Request $request, Closure $next): Response
    {
        $original = DB::getDefaultConnection();
        $config = DB::connection($original)->getConfig();
        if ($config['driver'] === 'sqlite') {
            $config['options'][Sqlite::ATTR_OPEN_FLAGS] = Sqlite::OPEN_READONLY;
            unset($config['journal_mode'], $config['synchronous']);
        } elseif (in_array($config['driver'], ['mysql', 'mariadb'], true)
            && filled(config('database.mcp_username')) && config('database.mcp_username') !== $config['username']) {
            $config['username'] = config('database.mcp_username');
            $config['password'] = config('database.mcp_password');
        } else {
            return response()->json(['message' => 'MCP 唯讀連線尚未設定。'], 503);
        }
        // Never inherit a writer URL or read/write replica credentials.
        unset($config['name'], $config['url'], $config['read'], $config['write']);
        $saved = [
            'database.connections.mcp_read' => config('database.connections.mcp_read'),
            'cache.default' => config('cache.default'),
            'cache.stores.mcp_request' => config('cache.stores.mcp_request'),
            'permission.cache.store' => config('permission.cache.store'),
        ];
        $registrar = app(PermissionRegistrar::class);
        try {
            config(['database.connections.mcp_read' => $config, 'cache.default' => 'mcp_request',
                'cache.stores.mcp_request' => ['driver' => 'array'], 'permission.cache.store' => 'mcp_request']);
            $registrar->initializeCache();
            DB::setDefaultConnection('mcp_read');
            $read = DB::connection();
            $read->beforeExecuting(static function (string $sql): void {
                if (! preg_match('/^\s*select\b/i', $sql)) {
                    throw new LogicException('MCP 僅允許查詢。');
                }
            });

            return $next($request);
        } finally {
            DB::setDefaultConnection($original);
            DB::purge('mcp_read');
            Cache::forgetDriver('mcp_request');
            config($saved);
            $registrar->initializeCache();
        }
    }
}
