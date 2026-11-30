<?php

return [
    'state' => storage_path('app/backup-center'),
    'operations_email' => env('CITS_BACKUP_OPERATIONS_EMAIL'),
    'monitor_report' => env('CITS_BACKUP_MONITOR_REPORT'),
    'lock_probe' => env('CITS_BACKUP_LOCK_PROBE'),
    's3_prune' => env('CITS_BACKUP_S3_PRUNE'),
    'snapshot_program' => env('CITS_BACKUP_SNAPSHOT_PROGRAM'),
    'age' => env('CITS_BACKUP_AGE', 'age'),
    'recipient' => env('CITS_BACKUP_RECIPIENT'),
    'rclone' => env('CITS_BACKUP_RCLONE', 'rclone'),
    'smbclient' => env('CITS_BACKUP_SMBCLIENT', 'smbclient'),
    'remote_config' => env('CITS_BACKUP_REMOTE_CONFIG'),
    'known_hosts' => env('CITS_BACKUP_KNOWN_HOSTS'),
    'timeout' => (int) env('CITS_BACKUP_TIMEOUT', 3600),
];
