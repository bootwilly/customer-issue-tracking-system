<?php

use App\Repositories\ImplementationPlanRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

it('checks standalone MariaDB table and column coverage against the Laravel migration without executing DDL', function () {
    $migration = require database_path('migrations/2026_12_06_000100_create_implementation_plans.php');
    $tables = [];
    Schema::shouldReceive('create')->andReturnUsing(function ($name, $define) use (&$tables) {
        $blueprint = new Blueprint(DB::connection(), $name);
        $define($blueprint);
        $tables[$name] = collect($blueprint->getColumns())->pluck('name')->all();
    });
    $migration->up();
    $sql = file_get_contents(base_path('../deploy/sql/implementation-plans.sql'));
    preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+) \(\s*(.*?)\s*\) ENGINE=/s', $sql, $blocks, PREG_SET_ORDER);
    expect(array_column($blocks, 1))->toBe(array_keys($tables));
    foreach ($blocks as [, $name, $body]) {
        preg_match_all('/^\s*(\w+)\s+(?:BIGINT|INT|CHAR|VARCHAR|TEXT|TINYINT|DATETIME|DATE|JSON)\b/im', $body, $columns);
        expect($columns[1])->toBe($tables[$name]);
    }
});

it('T07 executes both cross-project overlap queries on SQLite and redacts inaccessible project and task titles before returning rows', function () {
    // Supply constant rows as SELECT inputs so the real repository SQL can run without creating or populating tables.
    $connection = new class(new PDO('sqlite::memory:')) extends SQLiteConnection
    {
        public function select($query, $bindings = [], $useReadPdo = true, $fetchUsing = [])
        {
            if (! str_starts_with(strtolower(ltrim($query)), 'select ')) {
                throw new LogicException('Expected a SELECT query');
            }
            $fixture = <<<'SQL'
WITH plan_archives(id,plan_id,restored_at) AS (SELECT 1,1,NULL WHERE 0), implementation_plans(id,project_id,name) AS (
    VALUES (1,10,'本專案'),(2,20,'可見計畫'),(3,30,'不可見計畫')
), plan_tasks(plan_id,owner_id,starts_on,ends_on,exception_days,participation_days,actual_on,title) AS (
    VALUES (1,7,'2026-06-01','2026-06-12',NULL,NULL,NULL,'本專案任務'),
           (2,7,'2026-06-08','2026-06-12',NULL,NULL,NULL,'可見任務'),
           (3,7,'2026-06-08','2026-06-12',NULL,'["2026-06-10"]',NULL,'不可見任務'),
           (3,7,'2026-06-08','2026-06-12',NULL,NULL,'2026-06-09','已結束'),
           (3,8,'2026-06-08','2026-06-12',NULL,NULL,NULL,'別人的任務')
)
SQL;

            return parent::select($fixture."\n".$query, $bindings, $useReadPdo, $fetchUsing);
        }
    };
    config(['database.connections.plan_read_fixture' => ['driver' => 'plan_read_fixture', 'database' => ':memory:']]);
    DB::extend('plan_read_fixture', fn () => $connection);
    DB::setDefaultConnection('plan_read_fixture');
    $rows = (new ImplementationPlanRepository)->otherAssignments([7], 10, [10, 20], '2026-06-08', '2026-06-12');
    expect($rows)->toHaveCount(2)->and($rows[0]->plan_name)->toBe('可見計畫')
        ->and($rows[0]->title)->toBe('可見任務')->and($rows[1]->participation_days)->toBe('["2026-06-10"]')
        ->and(property_exists($rows[1], 'title'))->toBeFalse()->and(property_exists($rows[1], 'plan_name'))->toBeFalse()
        ->and(property_exists($rows[1], 'plan_id'))->toBeFalse();
});
