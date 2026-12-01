<?php

/* *****************************************
File: SiteStorageInitCommand.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-11-30
Description: 補齊 Laravel 執行所需的 storage/ 目錄骨架，見 DEVELOP.MD 6.8 第 8 點。
***************************************** */

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

// 補齊 storage/ 目錄骨架，見 DEVELOP.MD 6.8 第 8 點。
//
// 單站部署包刻意不含 storage/（現場的 log、session、上傳檔案都在這裡，
// 匯出包若帶著空目錄，現場整包覆蓋時就可能把既有資料蓋掉或被誤刪），
// 改由現場第一次部署時執行這支指令建立。只建立缺少的目錄與 .gitignore，
// 既有目錄與檔案一律不動，因此重複執行也安全。
class SiteStorageInitCommand extends Command
{
    protected $signature = 'site:storage-init';

    protected $description = '建立缺少的 storage/ 目錄骨架（只新增、不覆蓋，可重複執行）';

    private const DIRECTORIES = [
        'app',
        'app/private',
        'app/public',
        'framework',
        'framework/cache',
        'framework/cache/data',
        'framework/sessions',
        'framework/testing',
        'framework/views',
        'logs',
    ];

    public function handle(): int
    {
        $created = 0;

        foreach (self::DIRECTORIES as $dir) {
            $path = storage_path($dir);

            if (! File::isDirectory($path)) {
                File::ensureDirectoryExists($path);
                $created++;
                $this->line("已建立：storage/{$dir}");
            }

            $gitignore = "{$path}/.gitignore";

            if (! File::exists($gitignore)) {
                File::put($gitignore, "*\n!.gitignore\n");
            }
        }

        $this->info($created === 0 ? 'storage/ 目錄骨架已完整，未做任何變更。' : "已補齊 {$created} 個目錄。");

        return self::SUCCESS;
    }
}
