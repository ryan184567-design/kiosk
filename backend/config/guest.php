<?php

/* *****************************************
File: guest.php
Author: cliffdean
Date: 2026-12-22
Description: 訪客模組設定：訪客證件資料（證件號碼、影像為敏感資料；姓名明文）的留存開關與加密設定（個資法）。
***************************************** */

return [

    // 總開關：false（預設）時，訪客機傳來的身分證欄位一律忽略、不落地，接口照常成功。
    'id_store_enabled' => (bool) env('GUEST_ID_STORE_ENABLED', false),

    // 身分證資料專用的 AES-256-GCM 金鑰（32 位元組，格式 base64:xxxx，產生方式見 .env.example）。
    // 刻意不共用 APP_KEY：APP_KEY 上線後不能換，專用金鑰才能輪替。
    'id_encrypt_key' => env('GUEST_ID_ENCRYPT_KEY'),

    // 輪替金鑰時，把舊金鑰移到這裡（逗號分隔多把），舊資料仍可解密；新資料一律用上面的新金鑰加密。
    'id_encrypt_previous_keys' => env('GUEST_ID_ENCRYPT_PREVIOUS_KEYS', ''),

    // 身分證影像加密檔存放的磁碟與子目錄（local 磁碟，在 public 之外，無法由網址直接存取）。
    'id_image_disk' => 'local',
    'id_image_dir' => 'guest_id_images',

    // 身分證影像（解 base64 後）大小上限，KB
    'id_image_max_kb' => (int) env('GUEST_ID_IMAGE_MAX_KB', 1024),
];
