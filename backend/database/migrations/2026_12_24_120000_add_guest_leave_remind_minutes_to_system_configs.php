<?php

/* *****************************************
File: 2026_12_24_120000_add_guest_leave_remind_minutes_to_system_configs.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-12-24
Description: 系統環境配置新增訪客模組的「預定離場前提醒分鐘數」（預設 10 分鐘）；只補缺少的資料，不覆寫既有設定值。
***************************************** */

use App\Api\SystemConfig\Support\ConfigInstaller;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ConfigInstaller::ensure('guest', 'leave_remind_minutes', '預定離場前提醒（分鐘）', 'int', '10');
    }

    public function down(): void
    {
        ConfigInstaller::remove('guest', 'leave_remind_minutes');
    }
};
