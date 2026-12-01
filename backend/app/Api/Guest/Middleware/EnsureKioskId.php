<?php

/* *****************************************
File: EnsureKioskId.php
Author: cliffdean yangtinghui@gmail.com
Date: 2026-12-01
Description: 訪客機接口（/api/factory/guest/*）必須帶上訪客機編號 kiosk_id（例 KIOSK-01）：
GET 放在 query string，POST 放在請求內容（JSON body），不混用。
所有訪客機共用同一個 App（app_id），App 只代表「訪客機系統」這個呼叫方，哪一台機器一律看這個編號；
檢查通過後放進 $request->attributes 的 kiosk_id，Controller 用 EnsureKioskId::of($request) 取得。
***************************************** */

namespace App\Api\Guest\Middleware;

use App\Support\Api\ApiResponder;
use App\Support\Api\ErrorCode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureKioskId
{
    /** 參數名稱 */
    public const FIELD = 'kiosk_id';

    /** 編號格式：英數字、底線、連字號，最多 32 字（例 KIOSK-01） */
    public const PATTERN = '/^[A-Za-z0-9_-]{1,32}$/';

    public function handle(Request $request, Closure $next): Response
    {
        // GET／HEAD／DELETE 只看 query string；POST／PUT／PATCH 只看請求內容，不從 query string 取
        $value = in_array($request->method(), ['GET', 'HEAD', 'DELETE'], true)
            ? $request->query(self::FIELD)
            : ($request->isJson() ? $request->json(self::FIELD) : $request->post(self::FIELD));
        $kioskId = is_string($value) ? trim($value) : '';

        if ($kioskId === '') {
            return ApiResponder::fail(ErrorCode::VALIDATION_FAILED, __('api.guest_kiosk.kiosk_id_missing'), 422);
        }
        if (! preg_match(self::PATTERN, $kioskId)) {
            return ApiResponder::fail(ErrorCode::VALIDATION_FAILED, __('api.guest_kiosk.kiosk_id_invalid'), 422);
        }

        // 一律轉大寫，避免 kiosk-01 與 KIOSK-01 被當成兩台
        $request->attributes->set('kiosk_id', strtoupper($kioskId));

        return $next($request);
    }

    /** 取得這次請求的訪客機編號（路由必須掛了這個 middleware） */
    public static function of(Request $request): string
    {
        return (string) $request->attributes->get('kiosk_id');
    }
}
