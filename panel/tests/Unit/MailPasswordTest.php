<?php

namespace Tests\Unit;

use App\Services\Mail\MailPassword;
use Tests\TestCase;

class MailPasswordTest extends TestCase
{
    public function test_hash_is_a_dovecot_sha512_crypt_hash(): void
    {
        $hash = MailPassword::hash('Secret-password-42');

        // Agent 的模式（agent/internal/mail/domain.go）。
        $this->assertMatchesRegularExpression('/^\{(SHA512-CRYPT|BLF-CRYPT|ARGON2ID)\}\$[^\s:]{10,200}$/', $hash);
        $this->assertStringStartsWith('{SHA512-CRYPT}$6$', $hash);
        $this->assertTrue(MailPassword::verify('Secret-password-42', $hash));
        $this->assertFalse(MailPassword::verify('secret-password-42', $hash));
        $this->assertNotSame($hash, MailPassword::hash('Secret-password-42'), 'each hash has its own salt');
    }

    public function test_generated_passwords_are_strong_and_readable(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $password = MailPassword::generate();
            $this->assertMatchesRegularExpression('/^[a-zA-Z2-9]{4}-[a-zA-Z2-9]{4}-[a-zA-Z2-9]{4}$/', $password);
            $this->assertNull(MailPassword::weakness($password));
            $this->assertDoesNotMatchRegularExpression('/[0O1lI]/', $password);
        }
    }

    public function test_weak_passwords_are_explained(): void
    {
        $this->assertNotNull(MailPassword::weakness('short1'));
        $this->assertNotNull(MailPassword::weakness('onlyletters'));
        $this->assertNotNull(MailPassword::weakness('12345678'));
        $this->assertNotNull(MailPassword::weakness('ali-1234-ali', 'ali@coffee.example.com'));
        $this->assertNotNull(MailPassword::weakness('Orders2026', 'orders@coffee.example.com'));
        $this->assertNull(MailPassword::weakness('Coffee-cup-7', 'orders@coffee.example.com'));
    }
}
