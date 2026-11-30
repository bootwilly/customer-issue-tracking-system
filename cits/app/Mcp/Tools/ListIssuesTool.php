<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('list_issues')]
#[Description('列出內部問題單（唯讀）。可依狀態、階段、負責人、關鍵字篩選；預設只列未結束的單。')]
class ListIssuesTool extends McpTool
{
    public function handle(Request $request): Response
    {
        return Response::error('此工具已停用。請重新取得工具清單。');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('專案代碼（可省略；省略時查所有可存取專案）'),
            'status' => $schema->string()->description('狀態代碼'),
            'stage' => $schema->string()->description('階段（PM / DEV / TEST / RELEASE）'),
            'assignee' => $schema->string()->description('負責人帳號（開發或測試）'),
            'keyword' => $schema->string()->description('標題或單號關鍵字'),
            'open_only' => $schema->boolean()->description('只列未結束的單，預設 true'),
            'limit' => $schema->integer()->description('筆數，預設 50，最大 200'),
        ];
    }
}
