<?php

/* *****************************************
File: console.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-09-12
Description: Laravel Scheduler 排程登記：JWT 會話清理，見 README 18.4。
***************************************** */

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 見 README 18.4：JWT 會話清理排程，實際觸發時間由 JWT_SESSION_PRUNE_TIME 決定。
// 廠商模式（App Token）記錄：保留 FACTORY_LOG_RETENTION_DAYS 天（預設 30）後自動移除，見 docs/APP_DEVELOP.MD 7.5。
if (config('factory.log_prune_enabled')) {
    Schedule::command('factory:logs-prune')
        ->dailyAt((string) config('factory.log_prune_time'))
        ->withoutOverlapping();
}

if (config('jwt_session.prune_enabled')) {
    Schedule::command('jwt:sessions:prune')
        ->dailyAt((string) config('jwt_session.prune_time'))
        ->withoutOverlapping();
}

// 訪客統計緩存：每天 00:05 彙整前一日資料到 guest_daily_stats（統計報表只查這張表），見 GuestStatsAggregateCommand。
Schedule::command('guest:stats-aggregate')
    ->dailyAt('00:05')
    ->withoutOverlapping();

// 儀錶板心跳：每分鐘給儀錶板上報一次（各子站依「儀錶板上報設定」決定要不要上報），見 DashboardReportHeartbeatCommand。
Schedule::command('dashboard:report-heartbeat')
    ->everyMinute()
    ->withoutOverlapping();

// 預約單寄信通知
Schedule::command('guest:apply-email')
    ->everyMinute()
    ->withoutOverlapping();

// 預約單提前通知:每五分鐘查詢一次要提醒的預約單寄信通知
Schedule::command('guest:apply-remind')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// 每天 01:00 做訪客舊資料清除作業
Schedule::command('guest:data-clear')
    ->dailyAt('01:00')
    ->withoutOverlapping();

// 每分鐘查詢有無離線資料需要寫入作業
Schedule::command('guest:reconnect-data')
    ->everyMinute()
    ->withoutOverlapping();

// 每小時檢查預約單是否已結案
Schedule::command('guest:close-applies')
    ->hourly()
    ->withoutOverlapping();
