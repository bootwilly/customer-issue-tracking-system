<?php

use App\Http\Middleware\McpReadConnection;
use App\Services\ApiTokenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pdo\Sqlite;
use Tests\TestCase;

uses(TestCase::class);

it('fails closed before token lookup when the MCP database account is absent or is the writer', function (?string $reader) {
    config(['database.default' => 'mariadb', 'database.connections.mariadb.url' => null,
        'database.connections.mariadb.username' => 'writer', 'database.mcp_username' => $reader]);
    $this->mock(ApiTokenService::class)->shouldNotReceive('authenticate');
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(503);
})->with([null, 'writer']);

it('uses a read-only SQLite file and restores database and cache settings after exceptions', function () {
    $fixture = tmpfile();
    $file = stream_get_meta_data($fixture)['uri'];
    try {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $file,
            'database.connections.sqlite.url' => null, 'cache.default' => 'database']);
        $probe = function () {
            expect(DB::getDefaultConnection())->toBe('mcp_read')
                ->and(DB::connection()->getName())->toBe('mcp_read')
                ->and(DB::connection()->getConfig('options')[Sqlite::ATTR_OPEN_FLAGS])->toBe(Sqlite::OPEN_READONLY)
                ->and(DB::selectOne('select 1 as n')->n)->toBe(1)
                ->and(config('cache.default'))->toBe('mcp_request');
            throw new DomainException('end probe');
        };
        expect(fn () => app(McpReadConnection::class)->handle(Request::create('/mcp'), $probe))
            ->toThrow(DomainException::class, 'end probe');
        expect(DB::getDefaultConnection())->toBe('sqlite')->and(config('cache.default'))->toBe('database')
            ->and(config('database.connections.mcp_read'))->toBeNull();
    } finally {
        fclose($fixture);
    }
});
