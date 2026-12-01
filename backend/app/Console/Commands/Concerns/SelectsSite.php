<?php

/* *****************************************
File: SelectsSite.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-09-12
Description: 共用給「單一站點層級」的指令（permission:sync-api/sync-web/audit-ceiling 等） 用，統一提供 --site= 選項並切換 site_current 連線。
***************************************** */

namespace App\Console\Commands\Concerns;

use App\Hq\Site\Models\Site;
use App\Support\Hq\HqPresence;
use App\Support\Site\SiteDatabaseConfig;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

// 共用給「單一站點層級」的指令（permission:sync-api/sync-web/audit-ceiling 等）
// 用，統一提供 --site= 選項並切換 site_current 連線。這幾支指令本身只查
// site_current（不像 site:migrate 那樣本來就要遍歷全部站點），需要呼叫端
// 明確指定要對哪個站點操作，不能假設「目前預設連線剛好是對的」。
trait SelectsSite
{
    protected function resolveSiteOrFail(): ?Site
    {
        // 單站部署包沒有站點清單可選（見 HqPresence），--site 沒有意義。
        // 但 CLI 不經過 EnsureSiteContext，site_current 仍是佔位設定；固定用
        // site_current 的 Model（例 FactoryApp）會連到不存在的主機，所以這裡
        // 比照 DashboardReportHeartbeatCommand 等排程指令，綁到單站連線。
        if (! HqPresence::available()) {
            Config::set('database.connections.site_current', SiteDatabaseConfig::singleSiteConnection());
            DB::purge('site_current');

            return null;
        }

        $siteId = $this->option('site');

        if (! $siteId) {
            $this->error('請帶 --site={site_id} 指定要操作哪個子站。');

            return null;
        }

        $site = Site::query()->find($siteId);

        if (! $site) {
            $this->error("找不到站點：{$siteId}");

            return null;
        }

        Config::set('database.connections.site_current', SiteDatabaseConfig::connection($site->db_name));
        DB::purge('site_current');

        return $site;
    }
}
