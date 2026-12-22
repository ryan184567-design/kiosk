<?php

namespace Tests\Unit\Guest;

use App\Api\Guest\Support\GuestIdCrypto;
use DomainException;
use Tests\TestCase;

class GuestIdCryptoTest extends TestCase
{
    private function useKey(?string $key = null, string $previous = ''): string
    {
        $key ??= 'base64:'.base64_encode(random_bytes(32));
        config(['guest.id_encrypt_key' => $key, 'guest.id_encrypt_previous_keys' => $previous]);

        return $key;
    }

    public function test_文字加解密可還原且每次密文不同(): void
    {
        $this->useKey();

        $a = GuestIdCrypto::encryptText('F128264419');
        $b = GuestIdCrypto::encryptText('F128264419');

        $this->assertNotSame($a, $b);
        $this->assertStringNotContainsString('F128264419', $a);
        $this->assertSame('F128264419', GuestIdCrypto::decryptText($a));
    }

    public function test_二進位加解密可還原(): void
    {
        $this->useKey();
        $bin = random_bytes(5000);

        $this->assertSame($bin, GuestIdCrypto::decryptBinary(GuestIdCrypto::encryptBinary($bin)));
    }

    public function test_密文被竄改會解密失敗(): void
    {
        $this->useKey();
        $raw = base64_decode(GuestIdCrypto::encryptText('secret'));
        $raw[strlen($raw) - 1] = $raw[strlen($raw) - 1] ^ "\x01";

        $this->expectException(DomainException::class);
        GuestIdCrypto::decryptText(base64_encode($raw));
    }

    public function test_金鑰輪替後舊資料仍可解密(): void
    {
        $old = $this->useKey();
        $cipher = GuestIdCrypto::encryptText('王大明');

        $this->useKey(null, $old);

        $this->assertSame('王大明', GuestIdCrypto::decryptText($cipher));
    }

    public function test_沒有舊金鑰就無法解密(): void
    {
        $this->useKey();
        $cipher = GuestIdCrypto::encryptText('x');
        $this->useKey();

        $this->expectException(DomainException::class);
        GuestIdCrypto::decryptText($cipher);
    }

    public function test_未設定金鑰時拒絕加密(): void
    {
        config(['guest.id_encrypt_key' => '']);

        $this->expectException(DomainException::class);
        GuestIdCrypto::encryptText('x');
    }

    public function test_姓名脫敏(): void
    {
        $this->assertSame('王○', GuestIdCrypto::maskName('王明'));
        $this->assertSame('王○民', GuestIdCrypto::maskName('王大民'));
        $this->assertSame('歐○○文', GuestIdCrypto::maskName('歐陽小文'));
        $this->assertSame('王', GuestIdCrypto::maskName('王'));
    }

    public function test_身分證號脫敏(): void
    {
        $this->assertSame('F1******19', GuestIdCrypto::maskIdNumber('F128264419'));
        $this->assertSame('***', GuestIdCrypto::maskIdNumber('abc'));
    }
}
