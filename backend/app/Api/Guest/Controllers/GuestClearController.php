<?php

/* *****************************************
File: GuestRecordController.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-11-23
Description: 訪客記錄控制器：儀表板統計、記錄列表（JSON／Excel／PDF）、記錄詳情
***************************************** */

namespace App\Api\Guest\Controllers;

use App\Api\Guest\Models\GuestDataClearSetting;

use App\Api\Guest\Services\GuestClearService;
use App\Support\Api\Concerns\MapsServiceExceptions;
use App\Support\Api\Concerns\PaginationHelper;
use App\Support\Http\Controllers\BaseApiController;
use Illuminate\Http\Request;
use RuntimeException;

class GuestClearController extends BaseApiController
{
    use MapsServiceExceptions, PaginationHelper;

    /**
     * @api-method GET
     * @api-path /api/guest/clear
     * @api-tag GuestClear
     * @api-summary 訪客清除設定
     * @api-description
     * 取得訪客清除設定。
     * @api-portal admin,company
     * @api-dict time_type_status 0=日,1=月,2=年
     * @api-no-request-body
     * @api-response-field data.id int 設定ID
     * @api-response-field data.time_type dict:time_type_status 時間類型
     * @api-response-field data.time_value int 時間長度
     */
    public function clearIndex(GuestClearService $service)
    {
        try {
            return $this->success($this->presentClear($service->clearSettingData()));
        } catch (RuntimeException $e) {
            return $this->failFromService($e);
        }
    }

    /**
     * @api-method PUT
     * @api-path /api/guest/clear/{id}
     * @api-tag GuestClear
     * @api-summary 訪客清除設定更新
     * @api-description
     * 更新訪客清除設定
     * @api-portal admin,company
     * @api-dict time_type_status 0=日,1=月,2=年
     * @api-request-field time_type int 時間類型，0=日,1=月,2=年，預設 0
     * @api-request-field time_value int 保留時間，預設 180
     * @api-request-example {"time_type":0, "time_value":180}
     * @api-response-field data.id int 設定ID
     * @api-response-field data.time_type dict:time_type_status 時間類型
     * @api-response-field data.time_value int 時間長度
     */
    public function clearUpdate(int $id, Request $request, GuestClearService $service)
    {
        $data = $this->validateInput($request, [
            'time_type' => 'required|integer|in:0,1,2',
            'time_value' => 'required|integer|min:1',
        ]);

        try {
            $setting = $service->clearSettingUpdate(
                $id,
                $data['time_type'],
                $data['time_value']
            );
        } catch (RuntimeException $e) {
            return $this->failFromService($e);
        }

        return $this->success($this->presentClear($setting), 201);
    }

    private function presentClear(GuestDataClearSetting $setting): array
    {
        return [
            'id' => $setting->id,
            'time_type' => $setting->time_type,
            'time_value' => $setting->time_value
        ];
    }
}
