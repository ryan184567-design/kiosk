<?php

use Illuminate\Support\Facades\Route;
use App\Api\Guest\Controllers\GuestApplyController;
use App\Api\Guest\Controllers\GuestApprovalController;
use App\Api\Guest\Controllers\GuestRecordController;
use App\Api\Guest\Controllers\GuestIdController;
use App\Api\Guest\Controllers\GuestReportController;
use App\Api\Guest\Controllers\GuestClearController;
use App\Api\Guest\Controllers\GuestSlotController;
use App\Api\Guest\Controllers\FactoryGuestApplyController;
use App\Api\Guest\Controllers\FactoryGuestKioskController;
use App\Api\Guest\Controllers\GuestDashboardReportController;
use App\Api\Guest\Controllers\GuestCompanyController;
use App\Api\Guest\Controllers\GuestCompanyAdminController;
use App\Api\Guest\Middleware\EnsureGuestCompanyScope;
use App\Api\Guest\Middleware\EnsureKioskId;


// EnsureGuestCompanyScope 必須在 jwt.auth 之後：登入 company 端口時套上「只看自己公司」的資料範圍，
// 同一組 API admin 端口看全部、company 端口只看自己公司（見 GuestApply::booted）。
Route::middleware(['module:guest', 'jwt.auth', EnsureGuestCompanyScope::class])->prefix('guest')->group(function () {
    // 公司端口（company）專用：本公司資訊、審核設定、員工管理
    Route::prefix('company')->group(function () {
        Route::middleware('permission.api:api.guest.companyProfile')->get('/', [GuestCompanyController::class, 'companyProfile']);
        Route::middleware('permission.api:api.guest.companySettingUpdate')->put('/setting', [GuestCompanyController::class, 'companySettingUpdate']);
        Route::middleware('permission.api:api.guest.employeeIndex')->get('/employees', [GuestCompanyController::class, 'employeeIndex']);
        Route::middleware('permission.api:api.guest.employeeStore')->post('/employees', [GuestCompanyController::class, 'employeeStore']);
        Route::middleware('permission.api:api.guest.employeeUpdate')->put('/employees/{id}', [GuestCompanyController::class, 'employeeUpdate'])->whereNumber('id');
        Route::middleware('permission.api:api.guest.employeeResetPassword')->put('/employees/{id}/password', [GuestCompanyController::class, 'employeeResetPassword'])->whereNumber('id');
        Route::middleware('permission.api:api.guest.employeeDestroy')->delete('/employees/{id}', [GuestCompanyController::class, 'employeeDestroy'])->whereNumber('id');
    });

    // 後台公司帳號管理（admin 端口）
    Route::prefix('companies')->group(function () {
        Route::middleware('permission.api:api.guest.companyIndex')->get('/', [GuestCompanyAdminController::class, 'companyIndex']);
        Route::middleware('permission.api:api.guest.companyApprovalUpdate')->put('/{doorplateId}/setting', [GuestCompanyAdminController::class, 'companyApprovalUpdate'])->whereNumber('doorplateId');
        Route::middleware('permission.api:api.guest.companyMemberIndex')->get('/{doorplateId}/members', [GuestCompanyAdminController::class, 'companyMemberIndex'])->whereNumber('doorplateId');
        Route::middleware('permission.api:api.guest.companyMemberStore')->post('/{doorplateId}/members', [GuestCompanyAdminController::class, 'companyMemberStore'])->whereNumber('doorplateId');
        Route::middleware('permission.api:api.guest.companyMemberUpdate')->put('/{doorplateId}/members/{id}', [GuestCompanyAdminController::class, 'companyMemberUpdate'])->whereNumber(['doorplateId', 'id']);
        Route::middleware('permission.api:api.guest.companyMemberResetPassword')->put('/{doorplateId}/members/{id}/password', [GuestCompanyAdminController::class, 'companyMemberResetPassword'])->whereNumber(['doorplateId', 'id']);
        Route::middleware('permission.api:api.guest.companyMemberDestroy')->delete('/{doorplateId}/members/{id}', [GuestCompanyAdminController::class, 'companyMemberDestroy'])->whereNumber(['doorplateId', 'id']);
    });

    // 預約管理
    Route::prefix('applies')->group(function () {
        Route::middleware('permission.api:api.guest.index')->get('/', [GuestApplyController::class, 'index']);
        Route::middleware('permission.api:api.guest.show')->get('/{id}', [GuestApplyController::class, 'show'])->whereNumber('id');
        Route::middleware('permission.api:api.guest.store')->post('/', [GuestApplyController::class, 'store']);
        Route::middleware('permission.api:api.guest.update')->put('/{id}', [GuestApplyController::class, 'update'])->whereNumber('id');
        Route::middleware('permission.api:api.guest.cancel')->put('/{id}/cancel', [GuestApplyController::class, 'cancel'])->whereNumber('id');
        Route::middleware('permission.api:api.guest.statusChange')->put('/{id}/status', [GuestApplyController::class, 'statusChange'])->whereNumber('id');
        Route::middleware('permission.api:api.guest.destroy')->delete('/{id}', [GuestApplyController::class, 'destroy'])->whereNumber('id');
        Route::middleware('permission.api:api.guest.leave')->put('{id}/leave', [GuestApplyController::class, 'leave'])->whereNumber('id');
        Route::middleware('permission.api:api.guest.bell')->get('/bell', [GuestApplyController::class, 'bell']);
        Route::middleware('permission.api:api.guest.extend')->put('/{id}/extend', [GuestApplyController::class, 'extend'])->whereNumber('id');
    });

    // 訪客審核
    Route::prefix('approvals')->group(function () {
        Route::middleware('permission.api:api.guest.approval')->get('/', [GuestApprovalController::class, 'approval']);
        Route::middleware('permission.api:api.guest.approvalStatus')->get('/data', [GuestApprovalController::class, 'approvalStatus']);
    });

    // 訪客記錄：/stats 要放在 /{id} 之前（雖然 {id} 已限數字，保持順序一致較不易出錯）
    Route::prefix('records')->group(function () {
        Route::middleware('permission.api:api.guest.recordStats')->get('/stats', [GuestRecordController::class, 'recordStats']);
        Route::middleware('permission.api:api.guest.records')->get('/', [GuestRecordController::class, 'records']);
        Route::middleware('permission.api:api.guest.recordShow')->get('/{id}', [GuestRecordController::class, 'recordShow'])->whereNumber('id');
        // 身分證明文／影像：解密後回傳並寫查看日誌；權限碼只給 admin 端口角色，不發給公司端口
        Route::middleware('permission.api:api.guest.idInfo')->get('/{id}/id-info', [GuestIdController::class, 'idInfo'])->whereNumber('id');
        Route::middleware('permission.api:api.guest.idImage')->get('/{id}/id-image', [GuestIdController::class, 'idImage'])->whereNumber('id');
    });

    // 身分證資料查看日誌
    Route::middleware('permission.api:api.guest.idViewLogs')->get('id-view-logs', [GuestIdController::class, 'idViewLogs']);
    Route::middleware('permission.api:api.guest.idViewLogs')->get('id-view-logs/summary', [GuestIdController::class, 'idViewLogSummary']);

    // 訪客資料清除設定
    Route::prefix('clear')->group(function () {
        Route::middleware('permission.api:api.guest.clearIndex')->get('/', [GuestClearController::class, 'clearIndex']);
        Route::middleware('permission.api:api.guest.clearUpdate')->put('/{id}', [GuestClearController::class, 'clearUpdate'])->whereNumber('id');
    });

    // 統計報表：兩支 API，總覽（卡片＋圖表）與明細（列表，支援匯出）
    Route::prefix('reports')->group(function () {
        Route::middleware('permission.api:api.guest.reports')->get('/', [GuestReportController::class, 'reports']);
        Route::middleware('permission.api:api.guest.reportDetails')->get('/details', [GuestReportController::class, 'reportDetails']);
    });

    // 儀錶板上報記錄：每次送出與儀錶板的回應
    Route::middleware('permission.api:api.guest.dashboardLogs')->get('dashboard-logs', [GuestDashboardReportController::class, 'dashboardLogs']);

    // 儀錶板上報設定：讀取、儲存、連線測試（手動上報一次心跳）
    Route::prefix('dashboard-settings')->group(function () {
        Route::middleware('permission.api:api.guest.dashboardSettingShow')->get('/', [GuestDashboardReportController::class, 'dashboardSettingShow']);
        Route::middleware('permission.api:api.guest.dashboardSettingUpdate')->put('/', [GuestDashboardReportController::class, 'dashboardSettingUpdate']);
        Route::middleware('permission.api:api.guest.dashboardSettingTest')->post('/test', [GuestDashboardReportController::class, 'dashboardSettingTest']);
    });

    // 證件櫃管理
    Route::prefix('slots')->group(function () {
        Route::middleware('permission.api:api.guest.slotIndex')->get('/', [GuestSlotController::class, 'slotIndex']);
        Route::middleware('permission.api:api.guest.slotStore')->post('/', [GuestSlotController::class, 'slotStore']);
        Route::middleware('permission.api:api.guest.slotUpdate')->put('/{id}', [GuestSlotController::class, 'slotUpdate'])->whereNumber('id');
        Route::middleware('permission.api:api.guest.slotDestroy')->delete('/{id}', [GuestSlotController::class, 'slotDestroy'])->whereNumber('id');
    });
});

// 廠商模式（App Token）：訪客機以 App 身份呼叫，路徑一律在 /api/factory/*（DEVELOP.MD 12.8）。
// 認證用 factory.auth、權限用 factory.scope，與上面的用戶 jwt.auth／permission.api 是兩套互不相干的認證；
// 新增接口後執行 `php artisan factory:sync-scopes` 登記 scope。
// 所有訪客機共用同一個 App；是哪一台由 kiosk_id（例 KIOSK-01）區分，每支訪客機接口都必須帶：GET 放 query string、POST 放請求內容（EnsureKioskId）。
Route::prefix('factory/guest')->middleware(['module:guest', 'factory.auth', EnsureKioskId::class])->group(function () {
    Route::get('applies', [FactoryGuestApplyController::class, 'index'])->middleware('factory.scope:guest.apply.read');
    Route::post('done', [FactoryGuestApplyController::class, 'done'])->middleware('factory.scope:guest.apply.done');
    Route::post('create', [FactoryGuestApplyController::class, 'create'])->middleware('factory.scope:guest.apply.create');
    Route::get('slot', [FactoryGuestApplyController::class, 'slot'])->middleware('factory.scope:guest.apply.slot');
    Route::post('leave', [FactoryGuestApplyController::class, 'leave'])->middleware('factory.scope:guest.apply.leave');
    Route::get('data', [FactoryGuestApplyController::class, 'data'])->middleware('factory.scope:guest.apply.data');
    Route::get('card', [FactoryGuestApplyController::class, 'card'])->middleware('factory.scope:guest.apply.card');
    // 離線期間訪客機新增/進場預約單
    Route::post('create/offline', [FactoryGuestApplyController::class, 'createOffline'])->middleware('factory.scope:guest.apply.createoffline');
    Route::post('done/offline', [FactoryGuestApplyController::class, 'doneOffline'])->middleware('factory.scope:guest.apply.doneoffline');
    // 訪客機狀態回報：每 30 秒心跳；硬體故障／恢復／系統正常即時回報
    Route::post('kiosk/heartbeat', [FactoryGuestKioskController::class, 'heartbeat'])->middleware('factory.scope:guest.kiosk.heartbeat');
    Route::post('kiosk/fault', [FactoryGuestKioskController::class, 'fault'])->middleware('factory.scope:guest.kiosk.fault');
});
