<?php

namespace App\Api\DataSetting\Controllers;

use App\Support\Http\Controllers\BaseApiController;
use Illuminate\Http\Request;


use App\Api\DataSetting\Models\Doorplate;
use App\Api\DataSetting\Models\Building;
use App\Api\DataSetting\Models\Floor;
use App\Api\DataSetting\Services\DataSettingService;
use App\Support\Api\Concerns\PaginationHelper;
use App\Support\Api\ErrorCode;
use RuntimeException;
class DataSettingController extends BaseApiController
{
    use PaginationHelper;

    public function index(Request $request)
    {
        // TODO: $this->validateInput($request, [...]) + 呼叫 Service。
        return $this->success([]);
    }

    /**
     * @api-method GET
     * @api-path /api/data-setting/doorplate
     * @api-tag DataSetting
     * @api-summary 門牌資料
     * @api-description
     * 獲取所有門牌資訊
     * @api-portal *
     * @api-query-field page int optional 頁碼（預設 1）
     * @api-query-field per_page int optional 每頁筆數，-1 代表全部，未傳則使用配置值
     * @api-response-field data.items[].id int 門牌ID
     * @api-response-field data.items[].doorplate int 門牌號碼
     * @api-response-field data.items[].floor int 樓層
     * @api-response-field data.items[].household int 室/戶/之
     * @api-response-field data.items[].company_name string 公司名稱
     * @api-response-field data.items[].status int 使用狀態
     * @api-response-field data.total int 總筆數
     * @api-response-field data.per_page int 每頁筆數，-1 代表不分頁
     * @api-response-field data.current_page int 目前頁碼
     */
    public function doorplate(Request $request, DataSettingService $dataSetting)
    {
        $data = $this->validateInput($request, [
            'page' => 'nullable|int|min:1',
            'per_page' => 'nullable|int|min:-1|max:200',
        ]);

        $perPage = (int) ($data['per_page'] ?? -1);

        $result = $this->paginateOrGet(
            $dataSetting->doorplate(),
            $perPage === 0 ? 10 : $perPage,
            (int) ($data['page'] ?? 1),
        );

        $result['items'] = collect($result['items'])
            ->map(fn ($doorplate) => $this->presentDoorplate($doorplate))
            ->all();

        return $this->success($result);
    }

    /**
     * @api-method POST
     * @api-path /api/data-setting/doorplate/create
     * @api-tag DataSetting
     * @api-summary 新增門牌
     * @api-description
     *
     * @api-portal *
     * @api-request-field doorplate int 門牌號碼
     * @api-request-field floor int 樓層
     * @api-request-field household int 室/戶/之
     * @api-request-field company_name string 公司名稱
     * @api-request-example
     * {"doorplate": 132, "floor": 2, "household": 3, "company_name":"有限公司" }
     * @api-response-field data.id int 門牌ID
     * @api-response-field data.doorplate int 門牌號碼
     * @api-response-field data.floor int 樓層
     * @api-response-field data.household int 室/戶/之
     * @api-response-field data.company_name string 公司名稱
     * @api-response-field data.status int 使用狀態
     */
    public function addDoorplate(Request $request, DataSettingService $dataSetting)
    {
        $data = $this->validateInput($request, [
            'doorplate' => 'required|int|max:1000',
	        'floor'	=> 'required|int|max:100',
	        'household' => 'required|int|max:10',
            'company_name'=> 'nullable|string|max:255'
        ]);

        $doorplate = $dataSetting->addDoorplate(
            $data['doorplate'],
            $data['floor'],
            $data['household'],
            $data['company_name'] ?? ''
        );

        return $this->success($this->presentDoorplate($doorplate), 201);
    }

    /**
     * @api-method POST
     * @api-path /api/data-setting/doorplate/update
     * @api-tag DataSetting
     * @api-summary 更新門牌
     * @api-description
     *
     * @api-portal *
     * @api-request-field id int 門牌ID
     * @api-request-field doorplate int 門牌號碼
     * @api-request-field floor int 樓層
     * @api-request-field household int 室/戶/之
     * @api-request-field company_name string 公司名稱
     * @api-request-field status int 使用狀態
     * @api-request-example
     * {"id": 1, "doorplate": 132, "floor": 2, "household": 3, "company_name":"有限公司", "status": 1 }
     * @api-response-field data.id int 門牌ID
     * @api-response-field data.doorplate int 門牌號碼
     * @api-response-field data.floor int 樓層
     * @api-response-field data.household int 室/戶/之
     * @api-response-field data.company_name string 公司名稱
     * @api-response-field data.status int 使用狀態
     */
    public function updateDoorplate(Request $request, DataSettingService $dataSetting)
    {
        $data = $this->validateInput($request, [
            'id' => 'required|int',
            'doorplate' => 'required|int|max:1000',
	        'floor'	=> 'required|int|max:100',
	        'household' => 'required|int|max:10',
            'company_name'=> 'required|string|max:255',
            'status' => 'required|int|max:10',
        ]);

        $doorplate = $dataSetting->updateDoorplate(
            $data['id'],
            $data['doorplate'],
            $data['floor'],
            $data['household'],
            $data['company_name'],
            $data['status'],
        );

        return $this->success($this->presentDoorplate($doorplate), 201);
    }

    /**
     * @api-method POST
     * @api-path /api/data-setting/doorplate/delete
     * @api-tag DataSetting
     * @api-summary 刪除門牌
     * @api-description
     *
     * @api-portal *
     * @api-request-field id int 門牌ID
     * @api-request-example
     * {"id": 1}
     * @api-response-empty
     */
    public function deleteDoorplate (request $request, DataSettingService $dataSetting)
    {
        $model = Doorplate::findOrFail($request->id);

        try {
            $dataSetting->deleteDoorplate($model);
        } catch (RuntimeException $e) {
            return $this->fail(ErrorCode::VALIDATION_FAILED, $e->getMessage());
        }

        return $this->success();
    }

    private function presentDoorplate(Doorplate $doorplate): array
    {
        return [
            'id' => $doorplate->id,
            'doorplate' => $doorplate->doorplate,
            'floor' => $doorplate->floor,
            'household' => $doorplate->household,
            'company_name' => $doorplate->company_name,
            'status' => $doorplate->status
        ];
    }
}
