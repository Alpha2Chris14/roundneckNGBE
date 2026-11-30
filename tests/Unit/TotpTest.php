<?php

namespace Tests\Unit;

use App\Support\Totp;
use PHPUnit\Framework\TestCase;

class TotpTest extends TestCase
{
    public function test_matches_rfc_6238_reference_vector(): void
    {
        // RFC 6238 appendix B: secret "12345678901234567890", T=59s -> 94287082 (8 digits) => 287082 (6 digits)
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $this->assertSame('287082', Totp::code($secret, intdiv(59, 30)));
        $this->assertSame('081804', Totp::code($secret, intdiv(1111111109, 30)));
        $this->assertSame('050471', Totp::code($secret, intdiv(1111111111, 30)));
    }

    public function test_verify_accepts_adjacent_window_but_not_old_or_malformed_codes(): void
    {
        $secret = Totp::generateSecret();
        $t = 1_700_000_000;
        $code = Totp::code($secret, intdiv($t, 30));
        $this->assertTrue(Totp::verify($secret, $code, 1, $t));
        $this->assertTrue(Totp::verify($secret, $code, 1, $t + 30));
        $this->assertFalse(Totp::verify($secret, $code, 1, $t + 300));
        $this->assertFalse(Totp::verify($secret, '12345', 1, $t));
        $this->assertFalse(Totp::verify($secret, 'abcdef', 1, $t));
        $this->assertTrue(Totp::verify($secret, substr($code, 0, 3).' '.substr($code, 3), 1, $t));
    }

    public function test_secrets_are_random_base32(): void
    {
        $a = Totp::generateSecret();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $a);
        $this->assertNotSame($a, Totp::generateSecret());
    }
}
