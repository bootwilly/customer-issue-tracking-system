<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('dev_get_work')]
#[Description('讀取內部單與 development_brief。null 為尚未登錄，draft 可協助分析，clarification_needed 請核對阻擋題，ready 依當版目標與驗收案例處理；開始工作前核對 revision。')]
#[IsReadOnly]
class DevGetWorkTool extends ProjectTool
{
    protected const MODULE = 'dev';

    protected const DETAIL = true;
}
