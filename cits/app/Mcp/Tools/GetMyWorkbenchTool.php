<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_my_workbench')]
#[Description('查本人在指定專案的工作台、各頁籤筆數及工作日期。')]
#[IsReadOnly]
class GetMyWorkbenchTool extends ProjectTool
{
    protected const MODULE = 'workbench';
}
