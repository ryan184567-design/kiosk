<?php

/* *****************************************
File: ConfigInstaller.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-12-24
Description: 供 migration 新增／移除模組設定項，見 README 17。
***************************************** */

namespace App\Api\SystemConfig\Support;

use Illuminate\Support\Facades\DB;

// 模組要新增設定項時，在自己的 migration 呼叫 ensure()，cfg_module 填模塊代碼（module.json 的 code），
// 後台「系統環境配置」就會在該模組開通時自動顯示分頁，不需要改前端。
// 用 migration 而非 seeder：seeder 不會自動套用到既有子站，且重跑時會覆蓋掉後台改過的值。
class ConfigInstaller
{
    // 只補缺少的設定項，已存在就完全不動（保留後台改過的值）。
    // $extra 可帶 cfg_option／cfg_style（陣列）與 sort。
    public static function ensure(string $module, string $name, string $title, string $type, ?string $default, array $extra = []): void
    {
        $key = ['cfg_module' => $module, 'cfg_name' => $name];

        if (DB::table('system_configs')->where($key)->exists()) {
            return;
        }

        DB::table('system_configs')->insert($key + [
            'cfg_title' => $title,
            'cfg_type' => $type,
            'cfg_option' => isset($extra['cfg_option']) ? json_encode($extra['cfg_option'], JSON_UNESCAPED_UNICODE) : null,
            'cfg_style' => isset($extra['cfg_style']) ? json_encode($extra['cfg_style'], JSON_UNESCAPED_UNICODE) : null,
            'cfg_value' => $default,
            'cfg_default' => $default,
            'sort' => $extra['sort'] ?? 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function remove(string $module, string $name): void
    {
        DB::table('system_configs')->where('cfg_module', $module)->where('cfg_name', $name)->delete();
    }
}
