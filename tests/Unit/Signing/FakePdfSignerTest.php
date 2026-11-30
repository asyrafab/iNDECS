<?php

declare(strict_types=1);

namespace Tests\Unit\Signing;

use App\Services\Signing\FakePdfSigner;
use App\Support\Signing\SignatureRequest;
use App\Support\Signing\SigningFailed;
use PHPUnit\Framework\TestCase;

final class FakePdfSignerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/indecs-fake-signer-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function test_signed_copy_differs_and_reports_pilot_level(): void
    {
        $in = dirname(__DIR__, 2).'/Fixtures/signing/sample.pdf';
        $out = $this->dir.'/signed.pdf';

        $result = (new FakePdfSigner)->sign($in, $out, new SignatureRequest('Ujian', 'Seberang Perai'));

        $this->assertFileExists($out);
        $this->assertNotSame(hash_file('sha256', $in), hash_file('sha256', $out));
        $this->assertSame(hash_file('sha256', $out), $result->signedSha256);
        $this->assertSame('PAdES-B-B', $result->level);
        $this->assertStringStartsWith(file_get_contents($in), file_get_contents($out));
    }

    public function test_encrypted_pdf_is_refused(): void
    {
        $in = $this->dir.'/locked.pdf';
        file_put_contents($in, "%PDF-1.7\n1 0 obj << /Encrypt 2 0 R >> endobj\n%%EOF");

        $this->expectException(SigningFailed::class);
        $this->expectExceptionMessage('encrypted');

        (new FakePdfSigner)->sign($in, $this->dir.'/out.pdf', new SignatureRequest('Ujian', 'Seberang Perai'));
    }
}
