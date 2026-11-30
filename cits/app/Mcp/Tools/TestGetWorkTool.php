<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('test_get_work')]
#[Description('讀取測試管理可見的單一內部問題內容與歷程。')]
#[IsReadOnly]
class TestGetWorkTool extends ProjectTool
{
    protected const MODULE = 'test';

    protected const DETAIL = true;
}
