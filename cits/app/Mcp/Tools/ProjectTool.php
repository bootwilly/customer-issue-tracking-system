<?php

namespace App\Mcp\Tools;

use App\Services\Dev\DevService;
use App\Services\Pm\PmQueryService;
use App\Services\Test\TestService;
use App\Services\WorkbenchService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

abstract class ProjectTool extends McpTool
{
    protected const MODULE = '';

    protected const DETAIL = false;

    public function handle(Request $request): Response
    {
        $fields = $this->fields();
        if (array_diff(array_keys($request->all()), $fields)) {
            return Response::error('查詢包含不支援的參數。');
        }
        $rules = [
            'project' => ['required', 'string', 'max:30'], 'issue_no' => ['required', 'string', 'max:30'],
            'tab' => ['sometimes', 'string', Rule::in($this->tabs())], 'page' => ['sometimes', 'integer', 'between:1,10000000'],
            'status' => ['sometimes', 'string', 'max:30'], 'mine' => ['sometimes', 'boolean'],
            'overdue' => ['sometimes', 'boolean'], 'q' => ['sometimes', 'string', 'max:100'],
            'stage' => ['sometimes', 'string', 'max:10'], 'origin' => ['sometimes', 'string', 'max:10'],
            'provenance' => ['sometimes', 'string', 'max:30'], 'tags' => ['sometimes', 'array', 'list', 'max:50'],
            'sort' => ['sometimes', Rule::in(array_keys(PmQueryService::SORT_OPTIONS))],
        ];
        $rules = array_intersect_key($rules, array_flip($fields));
        if (isset($rules['tags'])) {
            $rules['tags.*'] = ['string', 'max:30'];
        }
        $args = $request->validate($rules);

        return $this->run($request, fn ($svc, $user) => $svc->query($user, static::MODULE, $args));
    }

    private function tabs(): array
    {
        return match (static::MODULE) {
            'workbench' => array_keys(WorkbenchService::TABS),
            'dev' => array_keys(DevService::TABS), 'test' => array_keys(TestService::TABS),
            'pm' => ['issues', 'close'],
        };
    }

    private function fields(): array
    {
        if (static::DETAIL) {
            return ['project', 'issue_no'];
        }
        $base = ['project', 'tab', 'page'];
        if (static::MODULE === 'workbench') {
            return $base;
        }

        return array_merge($base, ['q', 'status', 'mine'], match (static::MODULE) {
            'dev' => ['overdue'], 'pm' => ['stage', 'origin', 'provenance', 'tags', 'sort'], default => [],
        });
    }

    public function schema(JsonSchema $schema): array
    {
        $all = [
            'project' => $schema->string()->description('list_projects 回傳的專案代碼')->required(),
            'issue_no' => $schema->string()->description('內部問題單號')->required(),
            'tab' => $schema->string()->enum($this->tabs()), 'page' => $schema->integer()->min(1),
            'mine' => $schema->boolean()->description('我負責的；收尾頁為我待確認'),
            'overdue' => $schema->boolean()->description('僅逾期'), 'q' => $schema->string()->description('單號或標題'),
            'status' => $schema->string()->description('頁籤狀態代碼'), 'stage' => $schema->string(),
            'origin' => $schema->string(), 'provenance' => $schema->string(), 'tags' => $schema->array()->items($schema->string()),
            'sort' => $schema->string()->enum(array_keys(PmQueryService::SORT_OPTIONS)),
        ];

        return array_intersect_key($all, array_flip($this->fields()));
    }
}
