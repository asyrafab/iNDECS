<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Services\Signing\PyHankoSigner;
use App\Support\Signing\SignatureRequest;
use App\Support\Signing\SigningFailed;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Opt-in: SIGNING_INTEGRATION=1 with tools/signer/.venv installed. */
final class PyHankoSignerIntegrationTest extends TestCase
{
    private string $dir;

    private string $python;

    protected function setUp(): void
    {
        parent::setUp();
        $this->python = base_path('tools/signer/.venv/Scripts/python.exe');
        if (getenv('SIGNING_INTEGRATION') !== '1' || ! is_file($this->python)) {
            $this->markTestSkipped('Set SIGNING_INTEGRATION=1 and install tools/signer/.venv to run.');
        }
        $this->dir = sys_get_temp_dir().'/indecs-pyhanko-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        config(['signing.pkcs12.passphrase' => 'integration-secret', 'signing.pkcs12.path' => $this->dir.'/pilot.p12',
            'signing.python' => $this->python, 'signing.tsa_url' => null, 'signing.with_ltv' => false]);
        $this->artisan('signing:pilot-certificate', ['--path' => $this->dir.'/pilot.p12'])->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            array_map('unlink', glob($this->dir.'/*') ?: []);
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    public function test_real_signature_validates(): void
    {
        $in = base_path('tests/Fixtures/signing/sample.pdf');
        $out = $this->dir.'/signed.pdf';

        $result = app(PyHankoSigner::class)->sign($in, $out, new SignatureRequest('Dikeluarkan oleh iNDECS', 'Seberang Perai'));

        $this->assertStringStartsWith((string) file_get_contents($in), (string) file_get_contents($out));
        $this->assertSame(hash_file('sha256', $out), $result->signedSha256);
        $this->assertSame('PAdES-B-B', $result->level);
        $this->assertStringContainsString('MBSP iNDECS (Perintis)', $result->certificateSubject);

        $validate = new Process([$this->python, '-I', base_path('tools/signer/sign.py'), 'validate', '--in', $out]);
        $validate->mustRun();
        $report = json_decode($validate->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($report['intact']);
        $this->assertTrue($report['valid']);
    }

    public function test_tampered_copy_fails_validation(): void
    {
        $out = $this->dir.'/signed.pdf';
        app(PyHankoSigner::class)->sign(base_path('tests/Fixtures/signing/sample.pdf'), $out, new SignatureRequest('Ujian', 'Seberang Perai'));
        $bytes = (string) file_get_contents($out);
        $bytes[12] = chr(ord($bytes[12]) ^ 1); // one byte inside the signed range
        file_put_contents($out, $bytes);

        $validate = new Process([$this->python, '-I', base_path('tools/signer/sign.py'), 'validate', '--in', $out]);
        $validate->run();
        $report = json_decode($validate->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($report['intact']);
    }

    public function test_wrong_passphrase_raises_signing_failed(): void
    {
        config(['signing.pkcs12.passphrase' => 'wrong']);

        $this->expectException(SigningFailed::class);
        app(PyHankoSigner::class)->sign(base_path('tests/Fixtures/signing/sample.pdf'), $this->dir.'/x.pdf', new SignatureRequest('Ujian', 'Seberang Perai'));
    }
}
