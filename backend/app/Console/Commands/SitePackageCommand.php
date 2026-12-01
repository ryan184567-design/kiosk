<?php

/* *****************************************
File: SitePackageCommand.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-09-12
Description: 單一客戶現場部署打包，見 README 6.8。
***************************************** */

namespace App\Console\Commands;

use App\Hq\Site\Models\Site;
use App\Hq\Site\Services\SitePackageService;
use Illuminate\Console\Command;
use InvalidArgumentException;

// 單一客戶現場部署打包，見 README 6.8。核心原則：保留客製化目錄結構，
// 只做「篩選」不做「合併攤平」。
//
// 實際邏輯在 SitePackageService：主站後台（POST /api/hq/sites/{siteId}/package）
// 走同一份，指令這層只負責參數解析與終端機輸出（見開發約定第 11 點，CLI
// 輸出不受「禁止硬編碼文案」限制）。
class SitePackageCommand extends Command
{
    protected $signature = 'site:package
        {site_code : 要打包的子站代碼}
        {--type=update : 部署包類型：update＝更新包（不含 .env、storage/），full＝首次完整包}
        {--output= : 輸出目錄，預設 storage/app/packages/[site_code]_[type]_[時間]}';

    protected $description = '打包單一客製化子站為現場部署包（見 README 6.8）';

    public function handle(SitePackageService $packager): int
    {
        $siteCode = $this->argument('site_code');
        $site = Site::query()->where('code', $siteCode)->first();

        if (! $site) {
            $this->error("找不到站點：{$siteCode}");

            return self::FAILURE;
        }

        // CLI 允許 --output 指定任何路徑（現場工程師輸出到 D:\deploy\xxx），
        // 不經過後台那套「只能寫在 storage/app/packages 底下」的限制。
        $type = (string) $this->option('type');

        if (! in_array($type, SitePackageService::TYPES, true)) {
            $this->error('--type 只能是 update（更新包）或 full（首次完整包）。');

            return self::FAILURE;
        }

        $output = $this->option('output') ?: $packager->defaultOutputPath($siteCode, $type);

        try {
            $result = $packager->package($site, $output, $type);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("打包完成（{$type}）：{$result['output_path']}（{$result['file_count']} 個檔案）");
        $this->warn('打包不做程式碼合併，見 6.8 第 7 點：共用程式碼不可有寫死判斷其他 site_code 的例外邏輯。');

        if ($type === SitePackageService::TYPE_FULL) {
            $this->warn('首次完整包：已產生 .env（APP_KEY/JWT secret 自動產生）與 storage/ 骨架，只能用於全新現場，不可覆蓋到已運行的現場。');
        } else {
            $this->warn('更新包：不含 .env、storage/ 與上傳檔案，可覆蓋到已運行的現場；全新現場請改用 --type=full。');
        }

        return self::SUCCESS;
    }
}
