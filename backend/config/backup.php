<?php

return [
    /*
    |--------------------------------------------------------------------------
    | PostgreSQL Automated Backup & GFS Retention Configuration (Phase 15)
    |--------------------------------------------------------------------------
    */

    'directory' => env('BACKUP_DIR', storage_path('app/private/backups/postgresql')),

    'pg_bin_dir' => env('PG_BIN_DIR', ''),

    'timeout_seconds' => (int) env('BACKUP_TIMEOUT_SECONDS', 300),

    'retention' => [
        'daily_days' => (int) env('BACKUP_RETENTION_DAILY_DAYS', 14),
        'weekly_weeks' => (int) env('BACKUP_RETENTION_WEEKLY_WEEKS', 8),
        'monthly_months' => (int) env('BACKUP_RETENTION_MONTHLY_MONTHS', 12),
        'min_keep' => (int) env('BACKUP_RETENTION_MIN_KEEP', 3),
    ],
];
