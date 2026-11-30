<?php

declare(strict_types=1);

namespace Tests\Unit\Signing;

use App\Services\Signing\VerificationCode;
use PHPUnit\Framework\TestCase;

final class VerificationCodeTest extends TestCase
{
    public function test_codes_use_the_unambiguous_alphabet_and_are_unique(): void
    {
        $codes = [];
        foreach (range(1, 1000) as $ignored) {
            $code = VerificationCode::generate();
            $this->assertMatchesRegularExpression('/^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{12}$/', $code);
            $codes[$code] = true;
        }
        $this->assertCount(1000, $codes);
    }

    public function test_normalise_and_format(): void
    {
        $this->assertSame('ABCDEFGHJKMN', VerificationCode::normalise(' abcd-efgh-jkmn '));
        $this->assertSame('ABCD-EFGH-JKMN', VerificationCode::format('ABCDEFGHJKMN'));
        $this->assertSame('', VerificationCode::normalise('0O1I-!!'));
    }
}
