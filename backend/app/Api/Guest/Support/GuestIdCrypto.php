<?php

/* *****************************************
File: GuestIdCrypto.php
Author: cliffdean
Date: 2026-12-22
Description: 訪客身分證資料的 AES-256-GCM 加解密與脫敏工具（個資法）
***************************************** */

namespace App\Api\Guest\Support;

use DomainException;

// 密文格式：金鑰指紋(8 字元) + IV(12) + GCM tag(16) + 密文。文字欄位再整體 base64；影像檔直接存二進位並加魔術標頭。
// 金鑰指紋讓輪替後仍能挑對舊金鑰解密（舊金鑰放 GUEST_ID_ENCRYPT_PREVIOUS_KEYS）。
class GuestIdCrypto
{
    private const CIPHER = 'aes-256-gcm';
    private const MAGIC = 'GID1';
    private const KID_LEN = 8;
    private const IV_LEN = 12;
    private const TAG_LEN = 16;

    /** 加密文字，回傳可直接存進資料表的 base64 字串 */
    public static function encryptText(string $plain): string
    {
        return base64_encode(self::seal($plain));
    }

    public static function decryptText(string $encoded): string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false) {
            throw new DomainException('密文格式錯誤');
        }

        return self::open($raw);
    }

    /** 加密二進位內容（影像檔） */
    public static function encryptBinary(string $plain): string
    {
        return self::MAGIC.self::seal($plain);
    }

    public static function decryptBinary(string $blob): string
    {
        if (! str_starts_with($blob, self::MAGIC)) {
            throw new DomainException('加密檔格式錯誤');
        }

        return self::open(substr($blob, strlen(self::MAGIC)));
    }

    /** 姓名脫敏：2 字＝王○、3 字以上＝首尾保留、中間以 ○ 取代（王○民、歐○○文）；1 字不處理 */
    public static function maskName(string $name): string
    {
        $chars = mb_str_split(trim($name));
        $n = count($chars);

        if ($n <= 1) {
            return implode('', $chars);
        }
        if ($n === 2) {
            return $chars[0].'○';
        }

        return $chars[0].str_repeat('○', $n - 2).$chars[$n - 1];
    }

    /** 身分證號脫敏：保留頭 2 碼、尾 2 碼，中間以 * 取代（10 碼 → F1******19）；過短則全遮 */
    public static function maskIdNumber(string $idNumber): string
    {
        $s = trim($idNumber);
        $n = strlen($s);

        if ($n <= 4) {
            return str_repeat('*', $n);
        }

        return substr($s, 0, 2).str_repeat('*', $n - 4).substr($s, -2);
    }

    private static function seal(string $plain): string
    {
        $key = self::currentKey();
        $iv = random_bytes(self::IV_LEN);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LEN);

        if ($cipher === false) {
            throw new DomainException('加密失敗');
        }

        return self::kid($key).$iv.$tag.$cipher;
    }

    private static function open(string $raw): string
    {
        if (strlen($raw) < self::KID_LEN + self::IV_LEN + self::TAG_LEN) {
            throw new DomainException('密文長度錯誤');
        }

        $kid = substr($raw, 0, self::KID_LEN);
        $iv = substr($raw, self::KID_LEN, self::IV_LEN);
        $tag = substr($raw, self::KID_LEN + self::IV_LEN, self::TAG_LEN);
        $cipher = substr($raw, self::KID_LEN + self::IV_LEN + self::TAG_LEN);

        foreach (self::allKeys() as $key) {
            if (hash_equals(self::kid($key), $kid)) {
                $plain = openssl_decrypt($cipher, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
                if ($plain === false) {
                    throw new DomainException('解密失敗，資料可能遭竄改');
                }

                return $plain;
            }
        }

        throw new DomainException('找不到對應的解密金鑰（請檢查 GUEST_ID_ENCRYPT_KEY／GUEST_ID_ENCRYPT_PREVIOUS_KEYS）');
    }

    private static function kid(string $key): string
    {
        return substr(hash('sha256', $key), 0, self::KID_LEN);
    }

    private static function currentKey(): string
    {
        $key = self::parseKey((string) config('guest.id_encrypt_key'));
        if ($key === null) {
            throw new DomainException('尚未設定 GUEST_ID_ENCRYPT_KEY（需為 base64: 開頭的 32 位元組金鑰）');
        }

        return $key;
    }

    /** @return string[] 目前金鑰在前，其後為輪替前的舊金鑰 */
    private static function allKeys(): array
    {
        $keys = [self::currentKey()];

        foreach (explode(',', (string) config('guest.id_encrypt_previous_keys')) as $raw) {
            $key = self::parseKey(trim($raw));
            if ($key !== null) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    private static function parseKey(string $raw): ?string
    {
        if ($raw === '') {
            return null;
        }
        if (str_starts_with($raw, 'base64:')) {
            $raw = base64_decode(substr($raw, 7), true) ?: '';
        } elseif (strlen($raw) !== 32) {
            // 容許漏寫 base64: 前綴的 44 字元 base64 字串
            $raw = base64_decode($raw, true) ?: '';
        }

        return strlen($raw) === 32 ? $raw : null;
    }
}
