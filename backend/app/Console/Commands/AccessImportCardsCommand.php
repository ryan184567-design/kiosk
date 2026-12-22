<?php

namespace App\Console\Commands;

use App\Api\Access\Models\AccessCard;
use Illuminate\Console\Command;
use App\Console\Commands\Concerns\SelectsSite;
use App\Support\Hq\HqPresence;
use Illuminate\Support\Facades\DB;

class AccessImportCardsCommand extends Command
{
    use SelectsSite;
    protected $signature = 'access:import-cards {cardno : 起始卡號} {personid : 起始PersonId} {count : 張數} {--site= : 站台 ID} {--dry-run : 只預覽，不寫入}';
    protected $description = '依連續卡號批次建立訪客卡';

    public function handle(): int
    {
        if (! $this->resolveSiteOrFail() && HqPresence::available()) {
            return self::FAILURE;
        }
        // 多站架構：CLI 沒有 EnsureSiteContext，要先還原子站連線（比照 permission:sync-api 的做法），
        // 否則會寫進錯的資料庫
        // $this->restoreSiteContext($this->option('site'));

        $cardno = (int) $this->argument('cardno');
        $personid = (int) $this->argument('personid');
        $count = (int) $this->argument('count');
        $dry = (bool) $this->option('dry-run');
        $created = $restored = $skipped = 0;

        $run = function () use ($cardno, $personid, $count, $dry, &$created, &$restored, &$skipped) {
            for ($i = 0; $i < $count; $i++) {
                $cardNo = str_pad((string) ($cardno + $i), 10, '0', STR_PAD_LEFT); // 字串，保留前導零
                $personId = str_pad((string) ($personid + $i), 3, '0', STR_PAD_LEFT); // 字串，保留前導零

                // withTrashed：軟刪除的資料仍佔著唯一索引，要還原而不是重建
                $card = AccessCard::withTrashed()->where('card_number', $cardNo)->first();

                if ($card) {
                    if ($card->trashed()) {
                        $dry || $card->restore();
                        $restored++;
                    } else {
                        $skipped++;
                    }
                    continue;
                }

                echo $cardNo." ".$personId. " ". $i. "\n";
                $dry || AccessCard::create([
                    'card_number' => $cardNo,
                    'access_number' => $cardNo,
                    'person_id' => "Guest" . $personId,
                ]);
                $created++;
            }
        };

        // 全部成功才寫入，中途失敗就整批退回
        $dry ? $run() : DB::connection((new AccessCard)->getConnectionName())->transaction($run);

        $this->info(($dry ? '[預覽] ' : '')."新增 {$created}、還原 {$restored}、已存在略過 {$skipped}");
        return self::SUCCESS;
    }
}
