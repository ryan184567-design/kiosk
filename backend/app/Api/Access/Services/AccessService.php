<?php

namespace App\Api\Access\Services;

use GuzzleHttp\Client;

use Illuminate\Support\Carbon;

use App\Api\Access\Models\AccessSetting;
use App\Api\Access\Models\AccessFloor;
use App\Api\Access\Models\AccessCard;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class AccessService
{
        // 查詢頁用的連線逾時秒數，避免測試環境連不上時卡住畫面太久
    const BUILDING_PLUS_QUERY_TIMEOUT = 5;

    // DelPerson 等待回應秒數：群英刪除人員需同步到卡機，實測 10 秒會逾時、20 秒可成功
    const BUILDING_PLUS_DELETE_TIMEOUT = 20;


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

    // 取得群英 Building API 帳密驗證字串(Basic Auth)
    protected function get_building_plus_credentials()
    {
        $username = config('access.username');
        $password = config('access.password');
        return base64_encode("$username:$password");
    }

    // 訪客卡建立/刪除使用的組織 ID(.env BUILDINGPLUS_ORGANIZE_ID)；未設定時才依名稱查「訪客」組織
    // 組織裝置(例如住戶的電梯)只對同組織人員生效，要讓訪客使用某組織的裝置時，改這個 ID 即可
    protected function get_guest_organize_id()
    {
        $organizeId = config('access.buildingplus_organize_id');
        return !empty($organizeId) ? $organizeId : $this->GetOrganize("義享天地");
    }

    // 獲取 Building+ API 地址
    public function get_building_plus_url(string $type_mode)
    {
        // 到 access_settings 表格找尋 name 為 'BuildingPlus' 的紀錄
        $accessSetting = AccessSetting::query()->where('name', 'BuildingPlus')->first();

        // 檢查是否找到紀錄，並取得 API 網址
        if (!$accessSetting) {
            throw new RuntimeException(__('api.access.not_found_url'), 404);
        }

        $url = $accessSetting->url.$type_mode;

        return $url;
    }

    // 檢查柏聯 Building API 連線狀態(查詢頁用)
    public function CheckConnection()
    {
        $apiUrl = $this->get_building_plus_url("GetOrganize");
        $credentials = $this->get_building_plus_credentials();

        try {
            $client = new Client();
            $client->request('GET', $apiUrl, [
                'headers' => [
                    'Authorization' => "Basic $credentials"
                ],
                'timeout' => self::BUILDING_PLUS_QUERY_TIMEOUT,
                'connect_timeout' => self::BUILDING_PLUS_QUERY_TIMEOUT,
            ]);

            return [
                'connected' => true,
                'message' => '連線成功',
            ];
        } catch (\Exception $e) {
            throw new RuntimeException(__('api.access.url_connection_failed'), 404);
        }
    }

    // 連線柏聯 Building API
    public function ConnectionApi(string $apiUrlType, array $josnData)
    {
        $apiUrl = $this->get_building_plus_url($apiUrlType);
        $credentials = $this->get_building_plus_credentials();

        try {
            $client = new Client();
            $response = $client->post($apiUrl, [
                'headers' => [
                    'Authorization' => "Basic $credentials"
                ],
                'json' => empty($josnData) ? (object) [] : $josnData,
                'timeout' => self::BUILDING_PLUS_QUERY_TIMEOUT,
                'connect_timeout' => self::BUILDING_PLUS_QUERY_TIMEOUT,
            ]);

            $result = json_decode($response->getBody()->getContents());
            return (isset($result->Data) && is_array($result->Data)) ? $result->Data : [];
        } catch (\Exception $e) {
            return [];
        }
    }

    public function ConnectionApiGet(string $apiUrlType){

        $apiUrl = $this->get_building_plus_url($apiUrlType);
        $credentials = $this->get_building_plus_credentials();

        $client = new Client();
        $response = $client->request('GET', $apiUrl, [
            'headers' => [
                'Authorization' => "Basic $credentials"//需先將驗證身分轉碼Base64
            ]
        ]);

        $result = json_decode($response->getBody()->getContents());
        return (isset($result->Data) && is_array($result->Data)) ? $result->Data : [];
    }

    // 取得指定組織 ID
    public function GetOrganize(string $firm_name)
    {
        $result = null;
        $Organizes = $this->ConnectionApiGet("GetOrganize");

        foreach ($Organizes as $Organize){
            $OrganizeName = $Organize->OrganizeName; //取出每個組織名

            if($OrganizeName === $firm_name){
                $OrganizeId = $Organize->OrganizeId; //取出組織ID
                $result = $OrganizeId;
                return $result;
            }
        }

        if(!$result){
            throw new RuntimeException(__('api.access.not_found_organize_id'), 404);
        }
    }

    // 取得組織列表GetOrganize
    public function GetOrganizeList()
    {
        return $this->ConnectionApiGet("GetOrganize");
    }

    // 取得通行時段資訊列表 GetSchedule
    public function GetSchedule($params = [])
    {
        return $this->ConnectionApi("GetSchedule", $params);
    }

    public function buildScheduleWeekSummaries(array $schedules)
    {
        $weekDayNames = array('日', '一', '二', '三', '四', '五', '六');

        foreach ($schedules as $schedule) {
            $summaries = array();

            if (isset($schedule->WeekList) && is_array($schedule->WeekList)) {
                foreach ($schedule->WeekList as $weekType) {
                    if (isset($weekType->DayList) && is_array($weekType->DayList)) {
                        foreach ($weekType->DayList as $day) {
                            $dayLabel = isset($weekDayNames[$day->WeekDay]) ? $weekDayNames[$day->WeekDay] : $day->WeekDay;
                            $summaries[] = "週{$dayLabel} {$day->StartTime}~{$day->EndTime}";
                        }
                    }
                }
            }

            unset($schedule->DateList);
            unset($schedule->WeekList);
            unset($schedule->ResultList);
            $schedule->WeekSummary = implode('、', $summaries);
        }

        return $schedules;
    }

    // 取得裝置資訊列表GetDevice
    public function GetDevice($params = [])
    {
        return $this->ConnectionApi("GetDevice", $params);
    }

    // 依 GetDevice() 的裝置歸屬，把本地設定的卡機/梯控拆成 AddPerson 的 OrganizeDevices 與 ShareDevices：
    // - 共用裝置(OrganizeId = -1)放 ShareDevices，其餘放 OrganizeDevices；查無的裝置(API 失敗或已移除)沿用放 OrganizeDevices
    // - 梯控(有設定可到樓層的裝置)同時放 AccessControlList(依表單設定的通行模式/時段)與 FloorList
    // - 組織裝置須屬於人員所在組織才會生效，不同組織的裝置記 warning 方便現場排查
    protected function split_devices_by_type(array $accessControlList, array $floorList, array $eleGroupList)
    {
        $deviceOrganizeIds = [];

        foreach ((array) $this->GetDevice() as $device) {
            if (isset($device->DeviceId)) {
                $deviceOrganizeIds[$device->DeviceId] = isset($device->OrganizeId) ? (string) $device->OrganizeId : '';
            }
        }

        $isShare = function ($deviceId) use ($deviceOrganizeIds) {
            return isset($deviceOrganizeIds[$deviceId]) && $deviceOrganizeIds[$deviceId] === '-1';
        };

        $result = [
            'organize' => ['AccessControlList' => [], 'FloorList' => [], 'EleGroupList' => []],
            'share' => ['AccessControlList' => [], 'FloorList' => [], 'EleGroupList' => []],
        ];
        foreach ((array) $accessControlList as $row) {
            if (!isset($row['DeviceId'])) {
                continue;
            }

            $result[$isShare($row['DeviceId']) ? 'share' : 'organize']['AccessControlList'][] = $row;
        }
        foreach ((array) $floorList as $floorItem) {
            if (!isset($floorItem['DeviceId'])) {
                continue;
            }

            $result[$isShare($floorItem['DeviceId']) ? 'share' : 'organize']['FloorList'][] = $floorItem;
        }
        foreach ((array) $eleGroupList as $eleItem) {
            if (!isset($eleItem['DeviceId'])) {
                continue;
            }

            $result[$isShare($row['DeviceId']) ? 'share' : 'organize']['EleGroupList'][] = $eleItem;
        }

        // 沒有任何資料時維持原本的空物件格式
        foreach ($result as $key => $section) {
            if (
                empty($section['AccessControlList']) &&
                empty($section['FloorList']) &&
                empty($section['EleGroupList'])
            ) {
                $result[$key] = (object) [];
            }
        }

        return $result;
    }


    // 取得指定樓層的訪客卡片門禁權限設定(本地資料庫)，查無設定回傳 null
    public function GetFloorAccess(int $floor)
    {
        $floorAccess = AccessFloor::query()
            ->where('floor', $floor)
            ->where('status', 1)
            ->first();

        if (!$floorAccess) {
            throw new RuntimeException(__('api.access.access_floor_not_found'), 404);
        }

        $accessControlList = json_decode($floorAccess->access_control_list, true);
        $floorList = json_decode($floorAccess->floor_list, true);
        $eleGroupList = json_decode($floorAccess->ele_group_list, true);

        $floorAccess->access_control_list = is_array($accessControlList) ? $accessControlList : [];
        $floorAccess->floor_list = is_array($floorList) ? $floorList : [];
        $floorAccess->ele_group_list = is_array($eleGroupList) ? $eleGroupList : [];

        return $floorAccess;
    }

    //人員新增設定 AddPerson
    public function AddPerson(int $card_number, int $door_floor, int $insert_card_id, string $PersonId)
    {
        $access_number = $card_number;   // 預設卡片編碼就是卡號本身
        $access_card_type = config('access.access_card_type');
        if($access_card_type == 1){
            $access_number = $this->convert_four_h10d_card($card_number);
        }else if($access_card_type == 2){
            $access_number = $this->convert_eight_h10d_card($card_number);
        }

        $OrganizeId = $this->get_guest_organize_id();
        // 获取 API 地址
        $apiUrl = $this->get_building_plus_url("AddPerson");
        //先獲取訪客唯一值組織ID


        $credentials = $this->get_building_plus_credentials();

        //----------------------------------------------------------------------------//
        $reserve_date = date('Y/m/d');
        // 构建要发送的 JSON 数据
        $jsonData = [
            "OrganizeId" => $OrganizeId,//組織(訪客)唯一值ID
            "PersonId" => $PersonId,//人員ID(先暫時用寫入訪可卡號的唯一ID)
            "PersonName" => "訪客".$insert_card_id,
            "RealTimeEventPicture" => "",//訪客暫時先不帶考勤照片
            "RecognitionPicture" => "",//訪客暫時先不帶人臉辨識照片
            "PINCode" => "",//數字密碼都先帶不帶
            "CardIds" => [$access_number],//(有限制一定要10碼數字)門禁卡卡號轉4H10D格式碼卡號
            "LicensePlates" => [],//車牌先不帶
            "GroupName" => "",//群組名稱先不帶
            "Email" => "",
            "Remark" => "",//備註
            "ValidEnable" => true,//啟用有效時間
            "ValidBeginTime" => $reserve_date." 00:00",//有效開始時間 例:(2021/03/01 00:00)
            "ValidEndTime" => $reserve_date." 23:59",//有效結束時間 例:(2031/03/01 23:59)
            "AccessType" => 1,//設定通行門禁方式
                                // 0為手動設定，則DeviceSetting將為必填
                                // 1為套用預設門禁
                                // 2則不進行修改
            "DefaultAccessName" => "預設".$door_floor."F訪客",//資料庫絕對條件查詢預設門禁名稱(預設1F訪客).....(預設11F訪客)
            "OrganizeDevices" =>  (object)[], // 空物件，組織裝置、梯控(綁定組織的卡機、電梯QRCode讀頭)
            "ShareDevices" => (object)[], // 空物件，共用裝置、梯控(例如一樓大廳通關機、電梯QRCode讀頭)
        ];

        // 若本地有針對此樓層設定訪客卡片門禁權限，改用手動指定裝置權限(AccessType=0)，不再套用柏聯後台的預設門禁群組
        $floorAccess = $this->GetFloorAccess($door_floor);
        if ($floorAccess) {
            $devices = $this->split_devices_by_type($floorAccess->access_control_list, $floorAccess->floor_list, $floorAccess->ele_group_list);
            $jsonData["AccessType"] = 0;
            $jsonData["DefaultAccessName"] = "";
            $jsonData["OrganizeDevices"] = $devices['organize'];
            $jsonData["ShareDevices"] = $devices['share'];
        }

        Log::info('新增人員', $jsonData);
        try {
            $client = new Client();
            $response = $client->post($apiUrl, [
                'headers' => [
                    'Authorization' => "Basic $credentials"//需先將驗證身分轉碼Base64
                ],
                'json' => $jsonData,
            ]);

            // 处理响应结果
            $result = $response->getBody()->getContents();
        } catch (\Exception $e) {
            throw new RuntimeException(__('api.access.url_connection_failed'), 404);
        }

        $data = json_decode($result, true);

        if (! is_array($data) || (int) ($data['Code'] ?? 0) !== 200) {
            throw new RuntimeException(__('api.access.add_card_api_failed'), 404);
        }

        // 送出後若連線逾時、例外或回應異常，群英端仍可能已建立人員，本地要留著 person_id 才刪得到
        $updated = AccessCard::query()
            ->where('id', $insert_card_id)//找到指定的加卡資料ID
            ->update([
                'person_id' => $PersonId,
                'status' => AccessCard::STATUS_USED,
                'reserve_date' => $reserve_date,//訪客在前台網站預約的日期、或訪客機抓取當天的日期
                'updated_at' => Carbon::now()
            ]);

        if (!$updated) {
            throw new RuntimeException(__('api.access.add_card_failed'), 404);
        }

        return true;
    }

    //人員新增權限 AddAccess
    public function AddAccess(int $card_number, int $door_floor, int $insert_card_id, string $PersonId, string $start_time, string $end_time)
    {
        $access_number = $card_number;   // 預設卡片編碼就是卡號本身
        $access_card_type = config('access.access_card_type');
        if($access_card_type == 1){
            $access_number = $this->convert_four_h10d_card($card_number);
        }else if($access_card_type == 2){
            $access_number = $this->convert_eight_h10d_card($card_number);
        }

        $OrganizeId = $this->get_guest_organize_id();
        // 获取 API 地址
        $apiUrl = $this->get_building_plus_url("SetPerson");
        //先獲取訪客唯一值組織ID
        $credentials = $this->get_building_plus_credentials();

        $PersonName = str_replace("Guest", "訪客", $PersonId);

        //----------------------------------------------------------------------------//
        $reserve_date = date('Y/m/d');
        // 构建要发送的 JSON 数据
        $jsonData = [
            "OrganizeId" => $OrganizeId,//組織(訪客)唯一值ID
            "PersonId" => $PersonId,//人員ID(先暫時用寫入訪可卡號的唯一ID)
            "PersonName" => $PersonName, //人員名稱
            "ValidEnable" => true,//啟用有效時間
            "ValidBeginTime" => $reserve_date." ".$start_time, //有效開始時間 例:(2021/03/01 00:00)
            "ValidEndTime" => $reserve_date." ".$end_time, //有效結束時間 例:(2031/03/01 23:59)
            "AccessType" => 0,//設定通行門禁方式
                                // 0為手動設定，則DeviceSetting將為必填
                                // 1為套用預設門禁
                                // 2則不進行修改
            "DefaultAccessName" => "預設".$door_floor."F訪客",
            "OrganizeDevices" =>  (object)[], // 空物件，組織裝置、梯控(綁定組織的卡機、電梯QRCode讀頭)
            "ShareDevices" => (object)[], // 空物件，共用裝置、梯控(例如一樓大廳通關機、電梯QRCode讀頭)
        ];

        // 若本地有針對此樓層設定訪客卡片門禁權限，改用手動指定裝置權限(AccessType=0)，不再套用柏聯後台的預設門禁群組
        $floorAccess = $this->GetFloorAccess($door_floor);
        if ($floorAccess) {
            $devices = $this->split_devices_by_type($floorAccess->access_control_list, $floorAccess->floor_list, $floorAccess->ele_group_list);
            $jsonData["AccessType"] = 0;
            $jsonData["DefaultAccessName"] = "";
            $jsonData["OrganizeDevices"] = $devices['organize'];
            $jsonData["ShareDevices"] = $devices['share'];
        }

        Log::info('新增門禁', $jsonData);
        try {
            $client = new Client();
            $response = $client->put($apiUrl, [
                'headers' => [
                    'Authorization' => "Basic $credentials"//需先將驗證身分轉碼Base64
                ],
                'json' => $jsonData,
            ]);

            // 处理响应结果
            $result = $response->getBody()->getContents();
        } catch (\Exception $e) {
            throw new RuntimeException(__('api.access.url_connection_failed'), 404);
        }

        $data = json_decode($result, true);

        if (! is_array($data) || (int) ($data['Code'] ?? 0) !== 200) {
            throw new RuntimeException(__('api.access.add_card_api_failed'), 404);
        }

        // 送出後若連線逾時、例外或回應異常，群英端仍可能已建立人員，本地要留著 person_id 才刪得到
        $updated = AccessCard::query()
            ->where('id', $insert_card_id)//找到指定的加卡資料ID
            ->update([
                'person_id' => $PersonId,
                'status' => AccessCard::STATUS_USED,
                'reserve_date' => $reserve_date,//訪客在前台網站預約的日期、或訪客機抓取當天的日期
                'updated_at' => Carbon::now()
            ]);

        if (!$updated) {
            throw new RuntimeException(__('api.access.add_card_failed'), 404);
        }

        return true;
    }

    // 刪除柏聯的線上訪客卡資料
    // $timeout：等待回應秒數，柏聯刪除人員需同步到卡機，裝置多或離線時回應較慢
    public function DeletePersonInOrganize(string $card_no)
    {
        $card = AccessCard::query()->where('card_number', $card_no)->first();

        $organizeId = $this->get_guest_organize_id();

        $timeout = self::BUILDING_PLUS_DELETE_TIMEOUT;

        $apiUrl = $this->get_building_plus_url("DelPerson");

        $credentials = $this->get_building_plus_credentials();

        $jsonData = [
            "OrganizeId" => $organizeId,
            "PersonId" => $card->person_id
        ];

        try {
            $client = new Client();
            $response = $client->delete($apiUrl, [
                'headers' => [
                    'Authorization' => "Basic $credentials"
                ],
                'json' => $jsonData,
                'timeout' => $timeout,
                'connect_timeout' => self::BUILDING_PLUS_QUERY_TIMEOUT
            ]);

            $result = $response->getBody()->getContents();

        } catch (\Exception $e) {
            throw new RuntimeException(__('api.access.url_connection_failed'), 404);
        }

        $data = json_decode($result, true);

        if (! is_array($data) || (int) ($data['Code'] ?? 0) !== 200) {
            throw new RuntimeException(__('api.access.del_card_api_failed'), 404);
        }

        $updated = $card->update([
                'reserve_date' => null,
                'status' => 0,
                'updated_at' => Carbon::now(),
                'guest_applies_id' => 0,
                'reservation_id' => null
            ]);

        if (!$updated) {
            throw new RuntimeException(__('api.access.del_card_failed'), 404);
        }

        return true;
    }

    //人員刪除權限 DeleteAccess
    public function DeleteAccess(string $card_no)
    {
        $card = AccessCard::query()->where('card_number', $card_no)->first();

        if (!$card) {
            throw new RuntimeException(__('api.access.card_not_found'), 404);
        }

        // 如果為純數字代表，非一般訪客卡，不做權限移除
        if (ctype_digit($card->person_id)) {
            return true;
        }

        // 檢查是否找到紀錄，並取得 API 網址
        $OrganizeId = $this->get_guest_organize_id();
        // 获取 API 地址
        $apiUrl = $this->get_building_plus_url("SetPersonOnlyAccess");
        //先獲取訪客唯一值組織ID

        $credentials = $this->get_building_plus_credentials();

        //----------------------------------------------------------------------------//
        // 构建要发送的 JSON 数据
        $jsonData = [
            "OrganizeId" => $OrganizeId,//組織(訪客)唯一值ID
            "PersonId" => $card->person_id,//人員ID
            "AccessType" => 1,//設定通行門禁方式
                                // 0為手動設定，則DeviceSetting將為必填
                                // 1為套用預設門禁
                                // 2則不進行修改
            "DefaultAccessName" => "訪客",//資料庫絕對條件查詢預設門禁名稱(預設1F訪客).....(預設11F訪客)
            "OrganizeDevices" =>  (object)[], // 空物件，組織裝置、梯控(綁定組織的卡機、電梯QRCode讀頭)
            "ShareDevices" => (object)[], // 空物件，共用裝置、梯控(例如一樓大廳通關機、電梯QRCode讀頭)
        ];

        Log::info('刪除門禁', $jsonData);

        try {
            $client = new Client();
            $response = $client->put($apiUrl, [
                'headers' => [
                    'Authorization' => "Basic $credentials"//需先將驗證身分轉碼Base64
                ],
                'json' => $jsonData,
            ]);

            // 处理响应结果
            $result = $response->getBody()->getContents();
        } catch (\Exception $e) {
            throw new RuntimeException(__('api.access.url_connection_failed'), 404);
        }

        $data = json_decode($result, true);

        if (! is_array($data) || (int) ($data['Code'] ?? 0) !== 200) {
            throw new RuntimeException(__('api.access.del_card_api_failed'), 404);
        }

        $updated = $card->update([
                'reserve_date' => null,
                'status' => AccessCard::STATUS_FREE,
                'updated_at' => Carbon::now(),
                'guest_applies_id' => 0,
                'reservation_id' => null
            ]);

        if (!$updated) {
            throw new RuntimeException(__('api.access.del_card_failed'), 404);
        }

        return true;
    }

    //卡片延長權限時間 extendAccess
    public function extendAccess(int $card_no, string $end_time)
    {
        $card = AccessCard::query()->where('card_number', $card_no)->first();

        if (!$card) {
            throw new RuntimeException(__('api.access.card_not_found'), 404);
        }

        // 如果為純數字代表，非一般訪客卡，不做權限移除
        if (ctype_digit($card->person_id)) {
            Log::info('特殊門禁卡不做修改門禁時間');
            return true;
        }

        $PersonId = $card->person_id;

        $OrganizeId = $this->get_guest_organize_id();
        // 获取 API 地址
        $apiUrl = $this->get_building_plus_url("SetPerson");
        //先獲取訪客唯一值組織ID
        $credentials = $this->get_building_plus_credentials();

        $PersonName = str_replace("Guest", "訪客", $PersonId);

        //----------------------------------------------------------------------------//
        $reserve_date = date('Y/m/d');
        // 构建要发送的 JSON 数据
        $jsonData = [
            "OrganizeId" => $OrganizeId,//組織(訪客)唯一值ID
            "PersonId" => $PersonId,//人員ID(先暫時用寫入訪可卡號的唯一ID)
            "PersonName" => $PersonName, //人員名稱
            "ValidEndTime" => $reserve_date." ".$end_time, //有效結束時間 例:(2031/03/01 23:59)
        ];

        Log::info('修改門禁時間', $jsonData);
        try {
            $client = new Client();
            $response = $client->put($apiUrl, [
                'headers' => [
                    'Authorization' => "Basic $credentials"//需先將驗證身分轉碼Base64
                ],
                'json' => $jsonData,
            ]);

            // 处理响应结果
            $result = $response->getBody()->getContents();
        } catch (\Exception $e) {
            throw new RuntimeException(__('api.access.url_connection_failed'), 404);
        }

        $data = json_decode($result, true);

        if (! is_array($data) || (int) ($data['Code'] ?? 0) !== 200) {
            throw new RuntimeException(__('api.access.extend_access_api_failed'), 404);
        }

        return true;
    }

    // 新增電梯群組
    public function add_elegroup(string $groupName, array $floorList, string $scheduleId){
        $OrganizeId = $this->get_guest_organize_id();
        // 获取 API 地址
        $apiUrl = $this->get_building_plus_url("AddEleGroup");
        //先獲取訪客唯一值組織ID

        $credentials = $this->get_building_plus_credentials();

        //----------------------------------------------------------------------------//
        // 构建要发送的 JSON 数据
        $jsonData = [
            "OrganizeId" => $OrganizeId,
            "Name" => $groupName, //群組名稱
            "ScheduleId" => $scheduleId, //通行時段ID
            "Floors" => $floorList, //樓層清單
        ];

        Log::info('新增電梯群組', $jsonData);

        try {
            $client = new Client();
            $response = $client->post($apiUrl, [
                'headers' => [
                    'Authorization' => "Basic $credentials"//需先將驗證身分轉碼Base64
                ],
                'json' => $jsonData,
            ]);

            // 处理响应结果
            $result = $response->getBody()->getContents();
        } catch (\Exception $e) {
            throw new RuntimeException(__('api.access.url_connection_failed'), 404);
        }

        // 因新增API電梯群組成功也會返回錯誤訊息，所以直接忽略返回值
        // 直接用`Name`去搜尋取得電梯群組ID
        $apiUrl2 = $this->get_building_plus_url("GetEleGroup");

        $jsonData2 = [
            "Name" => $groupName, //群組名稱
        ];

        try {
            $client = new Client();
            $response = $client->post($apiUrl2, [
                'headers' => [
                    'Authorization' => "Basic $credentials"//需先將驗證身分轉碼Base64
                ],
                'json' => $jsonData2,
            ]);

            // 处理响应结果
            $result = $response->getBody()->getContents();
        } catch (\Exception $e) {
            throw new RuntimeException(__('api.access.url_connection_failed'), 404);
        }

        $data = json_decode($result, true);

        if (! is_array($data) || (int) ($data['Code'] ?? 0) !== 200) {
            throw new RuntimeException(__('api.access.add_card_api_failed'), 404);
        }

        // return $data['Id'];
        return $data['Data'][0]['EleGroupId'];
    }

    //刪除電梯群組
    public function delete_elegroup(string $eleGroundId){
        $OrganizeId = $this->get_guest_organize_id();
        // 获取 API 地址
        $apiUrl = $this->get_building_plus_url("DelEleGroup");
        //先獲取訪客唯一值組織ID

        $credentials = $this->get_building_plus_credentials();

        //----------------------------------------------------------------------------//
        // 构建要发送的 JSON 数据
        $jsonData = [
            "OrganizeId" => $OrganizeId,
            "EleGroupId" => $eleGroundId,
        ];

        Log::info('刪除電梯群組', $jsonData);

        try {
            $client = new Client();
            $response = $client->post($apiUrl, [
                'headers' => [
                    'Authorization' => "Basic $credentials"//需先將驗證身分轉碼Base64
                ],
                'json' => $jsonData,
            ]);

            // 处理响应结果
            $result = $response->getBody()->getContents();
        } catch (\Exception $e) {
            throw new RuntimeException(__('api.access.url_connection_failed'), 404);
        }

        $data = json_decode($result, true);

        return true;
    }

    protected function get_ele_group_id_by_device(string $deviceId): ?string
    {
        foreach ($this->ElevatorSetting() as $elevator) {
            if (!empty($elevator['device_ids']) && in_array($deviceId, $elevator['device_ids'], true)) {
                if (!empty($elevator['EleGroupId']) && is_array($elevator['EleGroupId'])) {
                    return (string) $elevator['EleGroupId'][0];
                }
            }
        }

        return null;
    }

    // 電梯樓層對照(來源：電梯廠商 EANF 設定的樓層名稱)
    public function ElevatorSetting(){
        return
            [
                [
                    'id' => 1,
                    'name' => '貨梯',
                    'device_ids' => ['382110ab-06bb-47e0-af31-925c0c800d8c'], #貨梯
                    'floors' => [
                        1 => 'B2F', 2 => 'B1F', 3 => '1F', 4 => '2F', 5 => '3F',
                        6 => '4F', 7 => '5F', 8 => '6F', 9 => '7F', 10 => '8F',
                        11 => '9F', 12 => '9MF', 13 => '10F', 14 => '11F', 15 => '12F',
                        16 => '13F', 17 => '14F', 18 => '15F', 19 => '16F', 20 => '17F',
                        21 => '18F', 22 => '19F', 23 => '20F', 24 => '21F', 25 => '22F',
                        26 => '23F', 27 => '24F', 28 => '25F', 29 => '26F', 30 => '27F',
                        31 => '28F', 32 => 'R'
                    ],
                ],
                [
                    'id' => 2,
                    'name' => '電梯',
                    'device_ids' => [
                        'f41ef1db-17aa-44c6-9361-6f1e9beec469', // 電梯#13
                        'fa071f5b-21db-459d-b6eb-e88269c061a1', // 電梯#15
                        'ae92e658-cfa6-4da9-a03a-fb941e84c013', // 電梯#16
                        'f4578883-f1a6-4d8e-9701-c54575cc2607', // 電梯#17
                        'd0e5b2cd-033e-4fd9-addc-86b947037f46', // 電梯#18
                        '2eb91769-b5dc-4c7c-8d1f-4019f2df3793'  // 電梯#19
                    ],
                    'floors' => [
                        1 => '1F', 2 => '15F', 3 => '16F', 4 => '17F', 5 => '18F',
                        6 => '19F', 7 => '20F', 8 => '21F', 9 => '22F', 10 => '23F',
                        11 => '24F', 12 => '25F', 13 => '26F', 14 => '27F', 15 => '28F',
                    ],
                ]
            ];
    }
}
