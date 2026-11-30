<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('test_list_work')]
#[Description('查測試管理、交測與結案收尾。')]
#[IsReadOnly]
class TestListWorkTool extends ProjectTool
{
    protected const MODULE = 'test';
}
