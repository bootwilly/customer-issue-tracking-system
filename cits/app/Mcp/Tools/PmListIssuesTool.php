<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('pm_list_issues')]
#[Description('專案內部 PM 查內部問題清單及收尾。')]
#[IsReadOnly]
class PmListIssuesTool extends ProjectTool
{
    protected const MODULE = 'pm';
}
