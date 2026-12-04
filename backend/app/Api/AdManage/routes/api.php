<?php

use Illuminate\Support\Facades\Route;
use App\Api\AdManage\Controllers\AdManageController;

// 見 README 6.9：模塊路由需掛載 module:{code} middleware。
Route::middleware('module:ad_manage')->prefix('ad_manage')->group(function () {
    Route::get('/', [AdManageController::class, 'index']);
});
