<?php

/* *****************************************
File: DashboardReportHeartbeatCommand.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-11-23
Description: 每分鐘給檢查有無已核准的預約單寄信通知，由 routes/console.php 排程執行
***************************************** */

namespace App\Console\Commands;

use App\Api\Guest\Services\GuestApplyService;
use App\Hq\Site\Models\Site;
use App\Support\Hq\HqPresence;
use App\Support\Site\SiteDatabaseConfig;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

class GuestCloseAppliesCommand extends Command
{
    protected $signature = 'guest:close-applies {--site= : 只處理指定子站（多站模式）；不帶則遍歷全部啟用的子站}';

    protected $description = '檢查預約單是否已結案';

    public function handle(GuestApplyService $service): int
    {
        if (! HqPresence::available()) {
            $this->bindConnection(SiteDatabaseConfig::singleSiteConnection());
            $this->report($service, (string) config('multisite.single_site.template_namespace', 'site'));

            return self::SUCCESS;
        }

        $sites = Site::query()->where('is_enabled', true)
            ->when($this->option('site'), fn ($q, $id) => $q->whereKey($id))
            ->get();

        if ($sites->isEmpty()) {
            $this->error($this->option('site') ? "找不到啟用中的站點：{$this->option('site')}" : '找不到任何啟用的子站。');

            return self::FAILURE;
        }

        foreach ($sites as $site) {
            $this->bindConnection(SiteDatabaseConfig::connection($site->db_name));
            $this->report($service, (string) $site->code);
        }

        return self::SUCCESS;
    }

    private function report(GuestApplyService $service, string $label): void
    {
        $r = $service->closeCompletedApplies();
        $this->info("已取消／拒絕 {$r['cancelled']}、已有進出 {$r['visited']}、未到 {$r['noShow']}");
    }

    private function bindConnection(array $connection): void
    {
        Config::set('database.connections.site_current', $connection);
        DB::purge('site_current');
    }
}
