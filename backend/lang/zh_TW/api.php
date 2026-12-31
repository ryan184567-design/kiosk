<?php

// 見 README 開發約定第 11 點：API 代碼中不允許直接寫死文字，一律透過語言包。
// 涵蓋範圍：app/Api、app/Support/Api（含 ErrorCatalog 的預設訊息）、
// app/Support/Http/Middleware（子站／API 共用的驗證中介層）、app/Web/Sso
// 與 app/Web/Impersonation（SSO／跳轉登入流程雖然在 Web 命名空間下，但本質上
// 是登入類 API 行為）。
// app/Hq 是完全獨立的程式碼／資料庫（見 6.5），文字另外放在 hq.php。

return [

    // 見 ErrorCatalog：錯誤碼對應的預設訊息，Api／Hq 共用同一組錯誤碼。
    'error_catalog' => [
        'validation_failed' => '驗證失敗',
        'post_too_large' => '上傳的內容太大，超過伺服器單次請求上限（:limit）。請壓縮檔案後再上傳；若需要上傳更大的檔案，請聯絡系統管理員調整伺服器的 upload_max_filesize 與 post_max_size。',
        'credentials_missing' => '缺少憑證',
        'permission_denied' => '沒有權限',
        'app_disabled' => 'APP 已停用',
        'signature_invalid' => '簽章錯誤',
        'token_replaced_by_new_login' => '此帳號已於其他裝置登入',
        'module_not_enabled' => '模組未開通',
        'portal_admin_only' => '此入口僅開放入口管理員登入',
        'portal_mismatch' => '此帳號不能登入這個入口，請改用所屬的登入入口',
        'resource_not_found' => '找不到資源',
        'system_error' => '系統異常',
        'unknown_error' => '未知錯誤',
    ],

    'auth' => [
        'invalid_credentials' => '帳號、密碼或入口錯誤',
        'token_invalid' => 'token 無效或已過期',
        'session_replaced' => '登入已失效，請重新登入',
        'exchange_code_invalid' => '交換碼無效或已過期',
        'exchange_code_required' => '缺少交換碼',
        'exchange_site_mismatch' => '交換碼與目前網站不符',
        'no_super_admin' => '此站尚未有超級管理員帳號',
        'portal_not_found' => '入口不存在',
        'current_password_incorrect' => '目前密碼不正確',
    ],

    // 見 DEVELOP.MD 6.11：主站跳轉登入子站。子站端的 Blade 落地頁會用到
    // （失敗訊息沿用上方 api.auth.*，與 JSON API 同一套錯誤碼對應）。
    'impersonation' => [
        'landing_title' => '正在登入子站後臺',
        'landing_hint' => '已取得子站身份，正在為您進入後臺。',
        'landing_link' => '若沒有自動導向，請點此進入後臺',
        'landing_note' => '提醒：目前是以此站的超級管理員身份操作，請留意操作影響範圍。',
        'failed_title' => '導向登入失敗',
        'failed' => '導向登入失敗，請回到主站重新核發交換碼。',
    ],

    'module' => [
        'not_registered' => '模組未登記：:code',
    ],

    'role' => [
        'still_assigned' => '此角色仍有使用者指派中，請先改派或移除該使用者的入口權限，才能刪除角色。',
        'name_exists' => '角色名稱已存在：:name',
        'permission_code_not_found' => '權限碼在目錄中不存在，可能是打字錯誤：:code',
        'permission_code_wrong_portal' => '權限碼 :code 標註的適用入口不含此角色所屬的入口，無法指派（可能是跨入口選錯了權限碼）。',
        'exceeds_delegation_ceiling' => '您在此入口持有的權限不足以授權這些權限碼給角色，只能授予自己目前實際持有的權限子集（見 README 7.1 授權上限）。',
    ],

    'user' => [
        'username_exists' => '帳號已存在。',
        'identity_type_invalid' => '指定的身份別不存在，或您無權指派此身份別。',
        'system_no_portal_access' => '超級管理員不透過入口存取表授權，不需要（也不能）指派入口。',
        'role_invalid' => '指定的角色不存在，或不屬於目前入口。',
        'exceeds_delegation_ceiling' => '您在此入口持有的權限不足以做這項授權，只能授予自己目前實際持有的權限子集（見 README 7.1 授權上限）。',
    ],

    'menu' => [
        'has_children' => '此選單仍有子選單，請先刪除或改掛子選單，才能刪除此節點。',
        'module_not_found' => '模組未登記於 modules 主表：:code',
        'permission_code_not_found' => '權限碼在目錄中不存在，可能是打字錯誤：:code',
        'parent_cannot_be_self' => '父節點不能是自己。',
        'parent_invalid' => '指定的父節點不存在，或不屬於目前入口。',
        'key_exists' => '選單識別碼在此入口已存在：:key',
        'max_depth_exceeded' => '選單最多只能有兩層，不能把節點掛在已經是子節點的項目底下。',
        'reorder_invalid_items' => '排序清單包含不存在或不屬於此入口的選單節點，請重新整理後再試。',
    ],

    'sso' => [
        'default_identity_type_missing' => 'sso_default_identity_type 設定的身份別不存在：:code',
        'driver_not_registered' => 'SSO 串接方式未註冊：:key（見 config/sso.php drivers）',
        'driver_not_implementing_interface' => ':class 未實作 :interface',
    ],

    'plugin' => [
        'not_configured' => '此站尚未設定擴充功能：:function/:slot',
        'not_registered_in_config' => '找不到指定的擴充功能，或尚未登記於 config/plugins.php：:key',
        'entry_not_found' => '找不到指定的擴充功能項目：:function/:key',
    ],

    'portal' => [
        'not_found' => '找不到指定的入口',
        'key_exists' => '入口代碼已存在：:key',
    ],

    'system_config' => [
        'not_found' => '找不到指定的系統設定項',
        'value_not_in_options' => ':name 的值不在允許的選項範圍內',
        'value_must_be_int' => ':name 必須是整數',
        'value_must_be_float' => ':name 必須是數字',
        'value_must_be_bool' => ':name 只能是 0 或 1',
        'value_must_be_json' => ':name 必須是合法的 JSON 字串',
        'value_must_be_json_array' => ':name 必須是 JSON 陣列字串，例如 ["a","b"]',
        'value_must_be_email' => ':name 必須是合法的信箱格式',
        'value_must_be_url' => ':name 必須是合法的網址格式',
        'value_must_be_color' => ':name 必須是 #RRGGBB 色碼格式',
        'options_source_empty' => ':name 的選項來源（選項類別或 cfg_option）不存在或為空，請檢查設定項結構',
        'value_too_long' => ':name 超過最大長度限制（:max）',
        'dictionary_not_found' => ':name 對應的選項類別不存在或已停用：:code',
        'value_not_in_dictionary' => ':name 的值不在選項類別 :code 允許的選項範圍內',
        'type_invalid' => ':name 的類型 :type 尚未支援，請檢查設定項結構',
        'not_image_type' => ':name 不是圖片類型的設定項',
        'image_mime_not_allowed' => '不支援的圖片格式，僅接受 JPEG／PNG／GIF／WEBP',
        'image_too_large' => '圖片檔案超過大小限制（:max KB）',
        'image_no_original' => '尚未上傳過原圖，無法編輯裁切',
    ],

    'dictionary' => [
        'not_found' => '找不到指定的選項類別',
        'code_exists' => '選項類別代碼已存在：:code',
        'in_use' => '此選項類別仍有系統設定項引用中，請先修改該設定項的類型，才能刪除選項類別。',
        'item_not_found' => '找不到指定的選項',
        'item_value_exists' => '此選項類別底下該值已存在：:value',
    ],

    'data_setting' => [
        'doorplate_exists' => '門牌號碼已存在'
    ],

    'guest_apply' => [
        'not_found' => '找不到此訪客預約單。',
        'invalid_time_range' => '預約時段的結束時間必須晚於開始時間。',
        'status_not_editable' => '此預約單目前狀態不可修改或取消。',
        'already_checked_in' => '此預約單已報到，不可修改或取消。',
        'visitor_count_mismatch' => '來訪者名單共 :count 位，超過來訪人數 :max 人。',
        'no_generate_failed' => '預約單號產生失敗，請稍後再試。',
        'not_checkable' => '此預約單目前狀態不可報到。',
        'not_pending' => '此預約單不是待審核狀態，無法核准或拒絕。',
        'not_owner' => '一般員工只能修改或取消自己建立的預約單。',
    ],

    // 訪客模組公司端口（company）
    'guest_company' => [
        'not_member' => '此帳號未隸屬任何公司，無法使用公司入口，請聯絡公司管理員。',
        'company_portal_only' => '此功能只能在公司入口使用。',
        'company_admin_only' => '只有公司管理員可以執行此操作。',
        'company_not_found' => '找不到此公司（門牌）。',
        'member_not_found' => '找不到此公司成員。',
        'cannot_remove_self' => '不能移除自己的帳號。',
        'cannot_manage_admin' => '公司管理員帳號只能由後臺管理。',
        'last_admin' => '每家公司至少要保留一位公司管理員。',
        'portal_missing' => '尚未建立公司入口（company），請重跑 baseline seed（site:migrate --seed=Database\\Seeders\\SiteBaselineSeeder）。',
        'role_missing' => '公司入口缺少「:name」角色，請重跑 baseline seed（site:migrate --seed=Database\\Seeders\\SiteBaselineSeeder）。',
    ],

    'guest_record' => [
        'not_found' => '找不到此訪客記錄。',
        'export_title' => '訪客記錄',
        'export_headers' => [
            'reservation_id' => '預約單號',
            'visit_at' => '來訪時間',
            'guest_name' => '訪客姓名',
            'guest_id_type' => '證件類型',
            'guest_id_number' => '證件號碼',
            'guest_company_name' => '公司名稱',
            'visit_reason' => '來訪事由',
            'host_company_name' => '受訪公司',
            'host_floor' => '接待樓層',
            'host_name' => '受訪人',
            'check_in_at' => '進場時間',
            'check_out_at' => '離場時間',
            'status' => '狀態',
        ],
        'status' => [
            '30' => '未入場',
            '40' => '在場中',
            '50' => '已離場',
        ],
    ],

    'guest_id' => [
        'not_found' => '找不到此訪客的身分證資料。',
        'passport_number_required' => '證件類型為護照（passport）時，passport_number 為必填。',
        'type_invalid' => '證件類型只能是 twid（身分證）、passport（護照）、insurance（健保卡）。',
        'image_invalid' => '身分證影像不是合法的 base64 JPEG／PNG 圖片。',
        'image_too_large' => '身分證影像超過大小限制（:max KB）。',
        'decrypt_failed' => '身分證資料解密失敗，請聯絡系統管理員檢查加密金鑰設定。',
    ],

    'guest_kiosk' => [
        'kiosk_id_missing' => '缺少訪客機編號 kiosk_id（例 KIOSK-01）：GET 放在 query string，POST 放在請求內容',
        'kiosk_id_invalid' => '訪客機編號格式錯誤，只能使用英數字、底線、連字號，最多 32 字',
        'fault_messages' => [
            'PRINTER_PAPER_OUT' => '熱敏出單機缺紙',
            'PRINTER_DISCONNECTED' => '熱敏出單機連接故障',
            'ID_SCANNER_DISCONNECTED' => '身份證掃描器連接故障',
            'SYSTEM_OK' => '系統正常',
        ],
    ],

    'dashboard_report' => [
        'url_missing' => '尚未設定儀錶板網址，請先填寫網址再測試。',
        'auth_duplicate' => '同一位置下的欄位名稱不可重複。',
        'auth_reserved' => '放進 POST 內容的欄位名稱不可使用 notify_type、message_id、sent_at。',
        'auth_value_required' => '這一組尚未設定值，請填寫值。',
    ],

    'guest_report' => [
        'range_too_long' => '統計期間最多 :days 天，請縮小日期範圍。',
        'export_title' => '訪客統計明細',
        'export_headers' => [
            'date' => '日期',
            'total' => '來訪總人次',
            'reserved' => '預約人次',
            'onsite' => '臨時人次',
            'companies' => '來訪公司數',
            'top_visit_reason' => '最主要來訪事由',
        ],
    ],

    'factory' => [
        'auth_failed' => '認證失敗',
        'app_not_found' => '找不到此 App。',
        'log_not_found' => '找不到此記錄。',
        'scope_invalid' => 'scope 格式不正確：:scope',
    ],

    'advertisement' => [
        'not_found' => '找不到此廣告。',
        'mime_not_allowed' => '不支援的檔案格式，只能上傳 jpg、png、gif、webp 圖片或 mp4、webm 影片。',
        'file_too_large' => ':type檔案不可超過 :max MB。',
        'store_failed' => '素材儲存失敗，請稍後再試。',
        'upload_too_large' => '檔案太大，無法上傳：伺服器目前一次最多接收 :server（圖片上限 :image MB、影片上限 :video MB）。請壓縮檔案後再上傳；若需要上傳更大的檔案，請聯絡系統管理員調整伺服器的 upload_max_filesize 與 post_max_size。',
        'upload_failed' => '檔案上傳失敗：:reason',
        'end_before_start' => '有效期間的結束時間不可早於開始時間。',
        'daily_range_invalid' => '每日播放時段的起訖必須成對填寫，且不可相同。',
        'type' => [
            'image' => '圖片',
            'video' => '影片',
        ],
    ],

    'guest_slot' => [
        'not_found' => '找不到此證件櫃。',
        'in_use' => '此證件櫃正在使用中。',
    ],

    'guest_approval' => [
        'export_title' => '訪客審核紀錄',
        'export_headers' => [
            'created_at' => '申請時間',
            'reservation_id' => '預約單號',
            'name' => '訪客姓名',
            'company_name' => '公司名稱',
            'visit_at' => '來訪時間',
            'visit_reason' => '來訪事由',
            'status' => '審核狀態',
        ],
        'status' => [
            0 => '待審核',
            1 => '修改待審核',
            10 => '已核准',
            11 => '修改已核准',
            20 => '已通知',
            30 => '未入場',
            40 => '已到',
            50 => '已離場',
            70 => '已拒絕',
        ],
    ],

    'access' => [
        'has_card' => '此卡號已存在',
        'card_not_found' => '此訪客卡不存在',
        'cannot_add_access_floor' => '此樓層已有門禁權限設定',
        'access_floor_not_found' => '此樓層無門禁權限設定',
        'access_floor_has_guest' => '此樓層還有訪客，禁止修改/刪除',
        'cannot_edit_access_floor' => '無法編輯此樓層門禁權限',
        'not_found_url' => '無門禁API的URL',
        'url_connection_failed' => '門禁API的URL連線失敗',
        'not_found_organize_id' => '找不到組織ID',
        'add_card_failed' => '新增卡片權限失敗',
        'add_card_api_failed' => '新增卡片權限(API)失敗',
        'del_card_failed' => '刪除卡片權限失敗',
        'del_card_api_failed' => '刪除卡片權限(API)失敗',
        'invalid_card_no' => '卡號格式不正確',
        'card_in_use' => '卡片正在使用中',
        'not_card_empty' => '目前無卡片可使用',
        'has_person_id' => '訪客卡ID已存在',
        'extend_access_api_failed' => '延長門禁權限失敗'
    ],

];
