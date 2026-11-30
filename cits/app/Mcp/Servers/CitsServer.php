<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\DevGetWorkTool;
use App\Mcp\Tools\DevListWorkTool;
use App\Mcp\Tools\GetMyWorkbenchTool;
use App\Mcp\Tools\ListProjectsTool;
use App\Mcp\Tools\PmGetIssueTool;
use App\Mcp\Tools\PmListIssuesTool;
use App\Mcp\Tools\TestGetWorkTool;
use App\Mcp\Tools\TestListWorkTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('CITS')]
#[Version('2.0.0')]
#[Instructions('客戶問題追蹤系統（CITS）唯讀查詢。先列專案，再逐案查詢。「我今天有哪些工作」應查各案工作台的 todo 和 schedule，讀完相關分頁，按專案列出逾期、今日與其他待辦。團隊工作另外列出。分開標示失敗與無結果；保留無日期工作。建議附專案、單號與紀錄依據。客戶單不在範圍內。')]
class CitsServer extends Server
{
    protected array $tools = [
        ListProjectsTool::class,
        GetMyWorkbenchTool::class,
        DevListWorkTool::class,
        DevGetWorkTool::class,
        TestListWorkTool::class,
        TestGetWorkTool::class,
        PmListIssuesTool::class,
        PmGetIssueTool::class,
    ];
}
