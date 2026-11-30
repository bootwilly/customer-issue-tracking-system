<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('pm_get_issue')]
#[Description('專案內部 PM 查內部問題明細。')]
#[IsReadOnly]
class PmGetIssueTool extends ProjectTool
{
    protected const MODULE = 'pm';

    protected const DETAIL = true;
}
