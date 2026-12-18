<?php

namespace App\Api\Access\Services;

use Illuminate\Support\Carbon;
use App\Api\Access\Models\AccessFloor;
use App\Api\Access\Services\AccessService;
use App\Api\Guest\Models\GuestApply;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class AccessFloorService
{
    public function __construct(private AccessService $accessService) {
        $this->accessService = $accessService;
    }

    /**
     * 樓層門禁列表
     */
    public function getFloorAccessList()
    {
        $devices = (array) $this->accessService->GetDevice();
        $devicesById = [];
        foreach ($devices as $device) {
            $devicesById[$device->DeviceId] = $device;
        }

        $floorAccessList = AccessFloor::query()->orderBy('floor')->get();
        foreach ($floorAccessList as $floorAccessItem) {
            $this->attachFloorListSummary($floorAccessItem, $devicesById);
        }

        return $floorAccessList;
    }

    // 新增訪客樓層門禁權限設定
    public function addFloorAccess(int $floor, string $access_control_list, string $floor_list, string $remark)
    {
        if ($this->floorAccessTaken($floor)) {
            throw new RuntimeException(__('api.access.cannot_add_access_floor'), 404);
        }

        // 整理梯控樓層，有填樓層的卡機才組進 FloorList
        $floorList = $this->buildFloorList($floor_list, $access_control_list);
        $accessControlList = json_decode($access_control_list, true); // 驗證 JSON 格式正確性
        $eleList = $this->buildEleGroupList($floorList, $accessControlList, $remark);

        $result = AccessFloor::query()->create([
            'floor' => $floor,
            'access_control_list' => json_encode($accessControlList, JSON_UNESCAPED_UNICODE),
            'floor_list' => json_encode($floorList, JSON_UNESCAPED_UNICODE),
            'ele_group_list' => json_encode($eleList, JSON_UNESCAPED_UNICODE),
            'remark' => $remark,
            'status' => 1,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        return $result;
    }

    // 樓層重複檢查(編輯時排除自己)；GetFloorAccess() 依樓層只取第一筆，同樓層多筆設定會讓後面的設定失效
    protected function floorAccessTaken(int $floor, $exceptId = null)
    {
        $query = AccessFloor::query()->where('floor', $floor);
        if ($exceptId) {
            $query->where('id', '!=', $exceptId);
        }
        return $query->exists();
    }

    // 取得單筆訪客樓層門禁權限設定(給編輯表單使用)
    public function getFloorAccessId(int $id)
    {
        $access = AccessFloor::query()->find($id);

        if (! $access) {
            throw new RuntimeException(__('api.access.access_floor_not_found'), 404);
        }

        $result = $this->expandAccessFields($access);

        return $result;
    }

    // 編輯表單用：把 floor_list(JSON) 依 DeviceId 併回 access_control_list 各卡機列的 Floors，供表單逐列帶出可到樓層
    protected function expandAccessFields(AccessFloor $item)
    {
        $accessControlList = json_decode((string) $item->access_control_list, true);
        $floorList = json_decode((string) $item->floor_list, true);
        $accessControlList = is_array($accessControlList) ? $accessControlList : [];
        $floorList = is_array($floorList) ? $floorList : [];

        $item->access_control_list = $accessControlList;
        $item->floor_list = $floorList;

        return $item;
    }

    // 修改訪客樓層門禁權限設定
    public function editFloorAccess(int $id, int $floor, string $access_control_list, string $floor_list, string $remark)
    {
        $access = AccessFloor::query()->find($id);
        if (! $access) {
            throw new RuntimeException(__('api.access.access_floor_not_found'), 404);
        }

        if ($this->floorAccessTaken($floor, $access->id)) {
            throw new RuntimeException(__('api.access.cannot_edit_access_floor'), 404);
        }

        if ($this->floorHasCheckedInGuests($access->floor)) {
            throw new RuntimeException(__('api.access.access_floor_has_guest'), 409);
        }

        $floorList = $this->buildFloorList($floor_list, $access_control_list);
        $accessControlList = json_decode($access_control_list, true); // 驗證 JSON 格式正確性

        // 先刪除已有的梯控門禁
        $eleGroupIds = collect(json_decode((string) $access->ele_group_list, true) ?: [])
            ->pluck('EleGroupId')->filter()->unique()->values();

        foreach ($eleGroupIds as $eleGroupId) {
            $this->accessService->delete_elegroup($eleGroupId);
        }
        // 新增門禁的梯控
        $eleList = $this->buildEleGroupList($floorList, $accessControlList, $remark);

        $result = $access->update([
            'floor' => $floor,
            'access_control_list' => json_encode($accessControlList, JSON_UNESCAPED_UNICODE),
            'floor_list' => json_encode($floorList, JSON_UNESCAPED_UNICODE),
            'ele_group_list' => json_encode($eleList, JSON_UNESCAPED_UNICODE),
            'remark' => $remark,
            'updated_at' => Carbon::now(),
        ]);

        return $result;
    }

    // 該樓層是否還有已入場的訪客
    private function floorHasCheckedInGuests(int $floor): bool
    {
        return GuestApply::query()
            ->where('reservation_status', GuestApply::STATUS_CHECKED_IN)
            ->whereHas('doorplate', fn ($q) => $q->where('floor', $floor))
            ->exists();
    }

    // 整理表單送來的梯控樓層，有使用的卡機與有填樓層的才組進 FloorList(格式同 AddPerson 的 FloorList)
    public function buildFloorList(string $floor_list, string $access_control_list)
    {
        $floorListArr = json_decode($floor_list, true);
        $accessControlListArr = json_decode($access_control_list, true);
        $accessList = [];
        foreach($accessControlListArr as $item){
            $accessList[] = $item['DeviceId'];
        }

        $result = [];
        foreach ((array) $floorListArr as $floorListItem) {
            if (empty($floorListItem['DeviceId']) || !isset($floorListItem['Floors']) || !is_array($floorListItem['Floors'])) {
                continue;
            }
            $floors = array_values(array_unique(array_map('intval', $floorListItem['Floors'])));
            if (empty($floors)) {
                continue;
            }
            $DeviceId = $floorListItem['DeviceId'];

            if(in_array($DeviceId, $accessList)){
                $result[] = [
                    'DeviceId' => $DeviceId,
                    'Floors' => $floors,
                ];
            }
        }
        return $result;
    }

    // 建立梯控群組，並在門禁新增梯控群組
    public function buildEleGroupList(array $floorList, array $accessControlList, string $remark)
    {
        // 電梯設定整理成 DeviceId => 該電梯群組（同群組的裝置，樓層點位對照相同）
        $groupByDevice = [];
        foreach ($this->accessService->ElevatorSetting() as $eleItem) {
            foreach ($eleItem['device_ids'] as $deviceId) {
                $groupByDevice[$deviceId] = $eleItem;
            }
        }

        // 卡機設定整理成 DeviceId => 該列（取 AccessMode、AccessScheduleId）
        // (array) 同時相容物件與陣列兩種資料來源
        $accessByDevice = [];
        foreach ($accessControlList as $accessItem) {
            $accessItem = (array) $accessItem;
            if (! empty($accessItem['DeviceId'])) {
                $accessByDevice[$accessItem['DeviceId']] = $accessItem;
            }
        }

        $createdIds = []; // 群組鍵 => EleGroupId：同電梯群組、同通行時段、同樓層的裝置共用一個梯控群組
        $seqByEle = [];   // 電梯群組 id => 已建立幾組（命名用）
        $result = [];

        foreach ($floorList as $floorItem) {
            $floorItem = (array) $floorItem;
            $deviceId = $floorItem['DeviceId'] ?? null;
            $floors = array_values(array_unique(array_map('intval', (array) ($floorItem['Floors'] ?? []))));
            sort($floors);

            // 沒有樓層的電梯不建群組
            if (! $deviceId || $floors === []) {
                continue;
            }

            $eleItem = $groupByDevice[$deviceId] ?? null;
            $access  = $accessByDevice[$deviceId] ?? null;

            // 不在電梯設定、不在卡機清單、或沒有時段，都無法建群組；
            // 靜默略過會讓訪客沒有電梯權限卻不報錯，所以直接丟錯
            if ($eleItem === null || $access === null || empty($access['AccessScheduleId'])) {
                continue;
            }
            foreach ($floors as $code) {
                if (! isset($eleItem['floors'][$code])) { // 樓層點位不存在於該電梯
                    throw new RuntimeException(__('api.access.invalid_floor_list'));
                }
            }

            $scheduleId = (string) $access['AccessScheduleId'];
            $key = $eleItem['id'].'|'.$scheduleId.'|'.implode(',', $floors);

            if (! isset($createdIds[$key])) {
                $seq = $seqByEle[$eleItem['id']] = ($seqByEle[$eleItem['id']] ?? 0) + 1;
                $name = $remark.'-'.$eleItem['name'].($seq === 1 ? '' : '-'.$seq);

                $createdIds[$key] = $this->accessService->add_elegroup($name, $floors, $scheduleId);
            }

            $result[] = [
                'DeviceId' => $deviceId,
                'AccessMode' => (int) ($access['AccessMode'] ?? 2),
                'EleGroupId' => $createdIds[$key],
            ];
        }

        return $result;
    }

    // 刪除訪客樓層門禁權限設定
    public function delFloorAccess(int $id)
    {
        $access = AccessFloor::query()->find($id);
        if (! $access) {
            throw new RuntimeException(__('api.access.access_floor_not_found'), 404);
        }

        if ($this->floorHasCheckedInGuests($access->floor)) {
            throw new RuntimeException(__('api.access.access_floor_has_guest'), 409);
        }

        // 每台卡機一列，多台卡機共用同一個梯控群組，要先去重；
        // json_decode 得到 null（欄位空白）時用 [] 代替，避免 foreach 噴警告
        $eleGroupIds = collect(json_decode((string) $access->ele_group_list, true) ?: [])
            ->pluck('EleGroupId')
            ->filter()
            ->unique()
            ->values();

        foreach ($eleGroupIds as $eleGroupId) {
            $this->accessService->delete_elegroup($eleGroupId);
        }

        $access->delete();
    }

    // 列表頁用：由 floor_list(JSON) 逐台電梯列出可到樓層(樓層代碼換成樓層名稱，對不到的保留代碼)與梯控卡機數
    protected function attachFloorListSummary(AccessFloor $item, array $devicesById = [])
    {
        $floorListDecoded = json_decode((string) $item->floor_list, true);
        $floorsByDevice = [];

        if (is_array($floorListDecoded)) {
            foreach ($floorListDecoded as $floorListItem) {
                if (!isset($floorListItem['DeviceId'], $floorListItem['Floors']) || !is_array($floorListItem['Floors'])) {
                    continue;
                }
                $deviceId = $floorListItem['DeviceId'];
                $device = isset($devicesById[$deviceId]) ? $devicesById[$deviceId] : null;
                $deviceName = ($device && isset($device->DeviceName)) ? $device->DeviceName : $deviceId;
                $floorLabels = $this->GetElevatorFloorLabels($deviceId);

                $floors = array_unique(array_map('intval', $floorListItem['Floors']));
                sort($floors);
                $labels = [];
                foreach ($floors as $floor) {
                    $labels[] = isset($floorLabels[$floor]) ? $floorLabels[$floor] : (string) $floor;
                }
                $floorsByDevice[] = ['device_name' => $deviceName, 'floors' => implode(', ', $labels)];
            }
        }
        $item->floors_by_device = $floorsByDevice;
        $item->ele_group_count = is_array($floorListDecoded) ? count($floorListDecoded) : 0;
        $item->access_control_count = count((array) json_decode((string)$item->access_control_list, true));
    }

    /**
     * 電梯裝置標籤列表
     */
    public function elevatorList(){
        $elevatorFloors = [];
        foreach ($this->GetElevatorFloorsByDeviceId() as $deviceId => $floorLabels) {
            $data = [];
            $data['deviceId'] = $deviceId;
            $data['floors'] = [];
            foreach ($floorLabels as $floorCode => $floorLabel) {
                $data['floors'][] = ['Floor' => (int) $floorCode, 'Label' => $floorLabel];
            }
            $elevatorFloors[] = $data;
        }
        return $elevatorFloors;
    }

    // 依電梯樓層對照(以 DeviceId 比對)，回傳該裝置的 [樓層代碼 => 樓層名稱]；非電梯回傳空陣列
    public function GetElevatorFloorLabels(string $deviceId)
    {
        $floorsByDeviceId = $this->GetElevatorFloorsByDeviceId();
        return isset($floorsByDeviceId[(string) $deviceId]) ? $floorsByDeviceId[(string) $deviceId] : [];
    }

    // 電梯樓層對照整理成 [DeviceId => [樓層代碼 => 樓層名稱]]
    public function GetElevatorFloorsByDeviceId()
    {
        $elevators = $this->accessService->ElevatorSetting();
        $result = [];
        foreach ((array) $elevators as $elevator) {
            $floors = isset($elevator['floors']) ? (array) $elevator['floors'] : [];
            foreach (isset($elevator['device_ids']) ? (array) $elevator['device_ids'] : [] as $deviceId) {
                $result[(string) $deviceId] = $floors;
            }
        }
        return $result;
    }

}
