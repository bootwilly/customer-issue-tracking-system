<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('dev_list_work')]
#[Description('查開發管理清單、排程、更新包與結案收尾。')]
#[IsReadOnly]
class DevListWorkTool extends ProjectTool
{
    protected const MODULE = 'dev';
}
