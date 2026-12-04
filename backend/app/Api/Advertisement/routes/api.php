<?php

use App\Api\Advertisement\Controllers\AdvertisementController;
use App\Api\Advertisement\Controllers\FactoryAdvertisementController;
use App\Api\Guest\Middleware\EnsureKioskId;
use Illuminate\Support\Facades\Route;

// 後台廣告管理。/order 要放在 /{id} 之前（{id} 已限數字，保持順序一致較不易出錯）。
Route::middleware(['module:advertisement', 'jwt.auth'])->prefix('advertisements')->group(function () {
    Route::middleware('permission.api:api.advertisement.index')->get('/', [AdvertisementController::class, 'index']);
    Route::middleware('permission.api:api.advertisement.store')->post('/', [AdvertisementController::class, 'store']);
    Route::middleware('permission.api:api.advertisement.reorder')->put('/order', [AdvertisementController::class, 'reorder']);
    Route::middleware('permission.api:api.advertisement.show')->get('/{id}', [AdvertisementController::class, 'show'])->whereNumber('id');
    Route::middleware('permission.api:api.advertisement.update')->put('/{id}', [AdvertisementController::class, 'update'])->whereNumber('id');
    Route::middleware('permission.api:api.advertisement.destroy')->delete('/{id}', [AdvertisementController::class, 'destroy'])->whereNumber('id');
    Route::middleware('permission.api:api.advertisement.replaceFile')->post('/{id}/file', [AdvertisementController::class, 'replaceFile'])->whereNumber('id');
    Route::middleware('permission.api:api.advertisement.file')->get('/{id}/file', [AdvertisementController::class, 'file'])->whereNumber('id');
});

// 訪客機同步廣告（App Token）：路徑一律在 /api/factory/*，每支都要帶 kiosk_id（GET 放 query string，EnsureKioskId 檢查）。
// 新增接口後執行 `php artisan factory:sync-scopes` 登記 scope。
Route::prefix('factory/advertisement')->middleware(['module:advertisement', 'factory.auth', EnsureKioskId::class])->group(function () {
    Route::get('sync', [FactoryAdvertisementController::class, 'sync'])->middleware('factory.scope:advertisement.sync');
    Route::get('files/{id}', [FactoryAdvertisementController::class, 'file'])->whereNumber('id')->middleware('factory.scope:advertisement.file');
});
