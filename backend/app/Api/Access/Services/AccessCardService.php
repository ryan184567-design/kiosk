<?php

namespace App\Api\Access\Services;

use Illuminate\Contracts\Database\Eloquent\Builder;
use App\Api\Access\Models\AccessCard;
use App\Api\Access\Services\AccessService;

use RuntimeException;

class AccessCardService
{
    public function __construct(private readonly AccessService $accessService) {}

    // 8H10D（32 位元卡號以 10 碼十進位表示）→ 4H10D（高 16 位元、低 16 位元各自轉十進位，各補滿 5 碼後相接）
    public function convert_four_h10d_card(string|int $card_no): string
    {
        $value = (int) $this->normalize_card_digits($card_no);

        if ($value > 4294967295) {
            throw new RuntimeException(__('api.access.invalid_card_no'));
        }

        return sprintf('%05d%05d', $value >> 16, $value & 0xFFFF);
    }

    // 4H10D → 8H10D：前 5 碼是高 16 位元、後 5 碼是低 16 位元，各自不得超過 65535
    public function convert_eight_h10d_card(string|int $card_no): string
    {
        $digits = $this->normalize_card_digits($card_no);
        $high = (int) substr($digits, 0, 5);
        $low = (int) substr($digits, 5, 5);

        if ($high > 65535 || $low > 65535) {
            throw new RuntimeException(__('api.access.invalid_card_no'));
        }

        return sprintf('%010d', ($high << 16) | $low);
    }

    // 卡號必須是純數字且不超過 10 碼；不足 10 碼左邊補 0
    private function normalize_card_digits(string|int $card_no): string
    {
        $card_no = (string) $card_no;

        if (! ctype_digit($card_no) || strlen($card_no) > 10) {
            throw new RuntimeException(__('api.access.invalid_card_no'));
        }

        return str_pad($card_no, 10, '0', STR_PAD_LEFT);
    }

    public function list():Builder
    {
        return AccessCard::query()->orderBy('status', 'DESC')->orderBy('card_number');
    }

    /**
     * 新增卡片
     * @param string $card_number
     * @param string $person_id 空字串代表自動產生（VTOR + 卡片流水號）
     * @throws RuntimeException
     * @return AccessCard
     */
    public function add(string $card_number, string $person_id)
    {
        $card_number = (int) $this->normalize_card_digits($card_number);
        $person_id = trim($person_id);

        return (new AccessCard)->getConnection()->transaction(function () use ($card_number, $person_id) {
            // 含軟刪除一起找：已刪除的卡片要還原，不能重新新增（卡號的唯一索引仍佔著）
            $card = AccessCard::withTrashed()->where('card_number', $card_number)->first();

            if ($card) {
                if (! $card->trashed()) {
                    throw new RuntimeException(__('api.access.has_card'), 409);   // 卡號已存在
                }

                $person_id = $this->resolvePersonId($person_id, $card->id);

                // 還原後重設為空閒，並清掉上次使用留下的資料
                $card->restore();
                $card->update([
                    'status' => AccessCard::STATUS_FREE,
                    'person_id' => $person_id,
                    'access_number' => $this->accessNumberFor($card_number),
                    'reserve_date' => null,
                ]);

                return $card;
            }

            // 有指定 person_id 就先檢查，不要等卡片建立後才發現重複
            if ($person_id !== '') {
                $this->assertPersonIdFree($person_id);
            }

            $card = AccessCard::query()->create([
                'card_number' => $card_number,
                'access_number' => $this->accessNumberFor($card_number),
                'status' => AccessCard::STATUS_FREE,
            ]);

            // 沒指定時需要卡片 id，所以建立後才補
            $card->update(['person_id' => $this->resolvePersonId($person_id, $card->id)]);

            return $card;
        });
    }

    /**
     * 修改卡片狀態: 用卡號來索引，目前只做修改卡片狀態
     * @param int $id
     * @param string $status
     * @param string $date
     * @throws RuntimeException
     * @return AccessCard|\stdClass
     */
    public function update(int $id, string $status, string $date)
    {
        $card = AccessCard::query()->find($id);
        if (! $card) {
            throw new RuntimeException(__('api.access.card_not_found'), 404);
        }

        $reserve = null;

        if($status == AccessCard::STATUS_USED){
            $reserve = $date;
            $card->update([
                'status' => $status,
                'reserve_date' => $reserve
            ]);
        }else if($status == AccessCard::STATUS_FREE){
            // 釋放訪客卡時也移除門禁卡權限
            $this->accessService->DeleteAccess($card->card_number);
        }

        return $card;
    }

    /**
     * 刪除卡片
     * @param int $id
     * @throws RuntimeException
     * @return void
     */
    public function delete(int $id)
    {
        $card = AccessCard::query()->find($id);
        if (! $card) {
            throw new RuntimeException(__('api.access.card_not_found'), 404);
        }

        if($card->status == AccessCard::STATUS_USED){
            throw new RuntimeException(__('api.access.card_in_use'), 404);
        }

        $card->delete();
    }

    // 預設卡片編碼就是卡號本身；依設定轉成 4H10D 或 8H10D
    private function accessNumberFor(string $card_number): string
    {
        return match ((int) config('access.access_card_type')) {
            1 => $this->convert_four_h10d_card($card_number),
            2 => $this->convert_eight_h10d_card($card_number),
            default => $card_number,
        };
    }

    // 空字串自動產生 VTOR + 卡片 id；有指定就檢查沒被別張卡（含軟刪除）使用
    private function resolvePersonId(string $person_id, int $cardId): string
    {
        $resolved = $person_id !== '' ? $person_id : 'VTOR'.$cardId;
        $this->assertPersonIdFree($resolved, $cardId);

        return $resolved;
    }

    private function assertPersonIdFree(string $person_id, ?int $exceptCardId = null): void
    {
        $query = AccessCard::withTrashed()->where('person_id', $person_id);
        if ($exceptCardId) {
            $query->where('id', '!=', $exceptCardId);
        }

        if ($query->exists()) {
            throw new RuntimeException(__('api.access.has_person_id'), 409); // 訪客卡ID已存在
        }
    }


}
