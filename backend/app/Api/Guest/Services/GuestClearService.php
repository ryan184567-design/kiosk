<?php

namespace App\Api\Guest\Services;

use App\Api\Guest\Models\GuestDataClearSetting;

class GuestClearService
{
    /**
     * 訪客資料清除設定，如無設定給預設值
     */
    public function clearSettingData(): GuestDataClearSetting
    {
        $setting = GuestDataClearSetting::first();
        if(!$setting){
            $setting = new GuestDataClearSetting();
            $setting->time_type = GuestDataClearSetting::TYPE_DAY;
            $setting->time_value = 180;
            $setting->del_type = GuestDataClearSetting::TYPE_FOREVER_DEL;
            $setting->save();
        }
        return $setting;
    }

    /**
     *  訪客資料清除設定更新
     */
    public function clearSettingUpdate(int $id, int $time_type, int $time_value)
    {
        $setting = GuestDataClearSetting::query()->find($id);

        $setting->update([
            'time_type' => $time_type,
            'time_value' => $time_value
        ]);

        return $setting;
    }
}
