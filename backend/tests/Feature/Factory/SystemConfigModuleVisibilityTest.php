<?php

/* *****************************************
File: SystemConfigModuleVisibilityTest.php
Author: cliffdean
Date: 2026-12-24
Description: 系統環境配置：模組未開通時不回傳該模組的設定項
***************************************** */

namespace Tests\Feature\Factory;

use App\Api\SystemConfig\Services\SystemConfigService;
use App\Api\SystemConfig\Support\ConfigInstaller;
use App\Support\Site\SiteContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class SystemConfigModuleVisibilityTest extends FactoryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call('migrate', [
            '--database' => 'sqlite', '--force' => true, '--realpath' => true,
            '--path' => array_map('base_path', [
                'database/migrations/2024_01_02_000006_create_system_configs_table.php',
                'database/migrations/2024_01_05_000000_extend_system_configs_cfg_type.php',
                'database/migrations/2026_12_24_120000_add_guest_leave_remind_minutes_to_system_configs.php',
            ]),
        ]);

        $this->app->instance(SiteContext::class, new SiteContext(1, 'standard', 'default'));
    }

    private function guestConfigNames(?string $module): array
    {
        return app(SystemConfigService::class)->queryByModule($module)->pluck('cfg_name')->all();
    }

    public function test_訪客模組開通時回傳離場提醒設定且預設10分鐘(): void
    {
        $this->assertSame(['leave_remind_minutes'], $this->guestConfigNames('guest'));
        $this->assertSame(['leave_remind_minutes'], $this->guestConfigNames(null));
        $this->assertSame('10', DB::table('system_configs')->value('cfg_value'));
    }

    public function test_任何模組的設定項都依開通狀態顯示且非模組設定不受影響(): void
    {
        ConfigInstaller::ensure('access', 'demo', '示範', 'string', 'a');
        ConfigInstaller::ensure('site_basic', 'demo', '示範', 'string', 'a');

        $visible = fn () => app(SystemConfigService::class)->queryByModule(null)->pluck('cfg_module')->all();

        // access 模組尚未開通
        $this->assertSame(['guest', 'site_basic'], $visible());

        DB::table('modules')->insert(['code' => 'access', 'name' => 'access', 'is_core' => false, 'is_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('site_modules')->insert(['site_id' => 1, 'module_code' => 'access', 'enabled_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(['access', 'guest', 'site_basic'], $visible());
        $this->assertSame('訪客管理', app(SystemConfigService::class)->moduleName('guest'));
        $this->assertNull(app(SystemConfigService::class)->moduleName('site_basic'));
    }

    public function test_訪客模組停用時不回傳訪客設定(): void
    {
        DB::table('site_modules')->where('module_code', 'guest')->update(['disabled_at' => now()]);

        $this->assertSame([], $this->guestConfigNames('guest'));
        $this->assertSame([], $this->guestConfigNames(null));
    }
}
