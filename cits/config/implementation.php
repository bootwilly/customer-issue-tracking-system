<?php

return [
    'pm_role' => 'internal_pm',
    'bug_type' => 'bug',
    'buffer_days' => 1,
    'kinds' => ['task' => '任務', 'milestone' => '里程碑'],
    'decisions' => ['pending' => '待評估', 'current' => '本期', 'later' => '下期', 'declined' => '不採納'],
    'impacts' => ['affected' => '受影響', 'blocked' => '阻塞'],
    'weekdays' => [1, 2, 3, 4, 5],
    // Company calendar: ISO date => true (working) or false (closed).
    'calendar' => [],
];
