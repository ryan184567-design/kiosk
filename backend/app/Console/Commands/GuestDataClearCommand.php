<?php

namespace App\Console\Commands;

use App\Api\Guest\Models\GuestDataClearSetting;
use App\Api\Guest\Services\GuestIdService;
use Illuminate\Console\Command;
use App\Console\Commands\Concerns\SelectsSite;
use App\Support\Hq\HqPresence;
use Carbon\Carbon;
use App\Api\Guest\Models\GuestApply;
use Illuminate\Support\Facades\Log;

class GuestDataClearCommand extends Command
{
    use SelectsSite;
    protected $signature = 'guest:data-clear {--site= : 站台 ID} {--dry-run : 只統計筆數，不刪除}';
    protected $description = '定時清除訪客資料';

    public function handle()
    {
        if (! $this->resolveSiteOrFail() && HqPresence::available()) {
            return self::FAILURE;
        }

        $setting = GuestDataClearSetting::first();
        $value = (int) ($setting->time_value ?? 180);
        $time_type = (int) ($setting->time_type ?? GuestDataClearSetting::TYPE_DAY);
        $del_type = (int) ($setting->del_type ?? GuestDataClearSetting::TYPE_FOREVER_DEL);

        // 沒設定、或保留時間小於 1：不執行（0 會讓「今天以前」的資料全被清掉）
        if ($value < 1) {
            $this->warn('清除日期小於1，略過');
            return self::SUCCESS;
        }

        $forceDelete = (int) $del_type === GuestDataClearSetting::TYPE_FOREVER_DEL; // 0=軟刪除, 1=永久刪除
        $today = Carbon::today();

        $deleteDate = match ((int) $time_type) { // 0=日, 1=月, 2=年
            0 => $today->copy()->subDays($value),
            1 => $today->copy()->subMonths($value),
            2 => $today->copy()->subYears($value),
            default => null,
        };

        if ($deleteDate === null) {
            $this->error('time_type 不合法：'.$time_type);
            return self::FAILURE;
        }

        // 永久刪除要連已軟刪除的舊資料一起清；軟刪除只處理還沒被刪的
        $query = ($forceDelete ? GuestApply::withTrashed() : GuestApply::query())
            ->where('visit_date', '<', $deleteDate->toDateString());

        if ($this->option('dry-run')) {
            $this->info('[預覽] 截止日 '.$deleteDate->toDateString().'，符合 '.$query->count().' 筆（'.($forceDelete ? '永久' : '軟').'刪除）');
            return self::SUCCESS;
        }

        $total = 0;
        $connection = (new GuestApply)->getConnection();

        $query->chunkById(200, function ($applies) use (&$total, $forceDelete, $connection) {
            // 一批一個交易：主檔與訪客明細要一起成功或一起退回
            // 身分證資料（密文與加密影像檔）不論軟刪除或永久刪除，到期一律實體清除；查看日誌依稽核需求保留
            $idPurged = app(GuestIdService::class)->purgeByApplyIds($applies->pluck('id')->all());
            if ($idPurged > 0) {
                Log::info('訪客身分證資料到期清除', ['count' => $idPurged]);
            }

            $connection->transaction(function () use ($applies, &$total, $forceDelete) {
                foreach ($applies as $apply) {
                    if ($forceDelete) {
                        $apply->guests()->withTrashed()->forceDelete();
                        $apply->forceDelete();
                    } else {
                        $apply->guests()->delete();
                        $apply->delete();
                    }
                    $total++;
                }
            });
        });

        // 只記筆數，不記個資
        Log::info('訪客資料清除完成', ['count' => $total, 'before' => $deleteDate->toDateString(), 'force' => $forceDelete]);
        $this->info("已清除 {$total} 筆（截止日 {$deleteDate->toDateString()}）");

        return self::SUCCESS;

    }
}
