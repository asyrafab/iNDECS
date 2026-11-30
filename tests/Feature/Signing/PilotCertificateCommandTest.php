<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use Tests\TestCase;

final class PilotCertificateCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/indecs-pilot-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        config(['signing.pkcs12.passphrase' => 'secret-test']);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function test_creates_pkcs12_outside_repo(): void
    {
        $path = $this->dir.'/pilot.p12';

        $this->artisan('signing:pilot-certificate', ['--path' => $path, '--days' => 730])->assertExitCode(0);

        $this->assertTrue(openssl_pkcs12_read((string) file_get_contents($path), $certs, 'secret-test'));
        $cert = openssl_x509_parse($certs['cert']);
        $this->assertSame('MBSP iNDECS (Perintis)', $cert['subject']['CN']);
        $this->assertSame('Majlis Bandaraya Seberang Perai', $cert['subject']['O']);
        $details = openssl_pkey_get_details(openssl_pkey_get_private($certs['pkey']));
        $this->assertSame(OPENSSL_KEYTYPE_RSA, $details['type']);
        $this->assertSame(3072, $details['bits']);
        $days = ($cert['validTo_time_t'] - $cert['validFrom_time_t']) / 86400;
        $this->assertEqualsWithDelta(730, $days, 1);
        $this->assertStringContainsString('Non Repudiation', $cert['extensions']['keyUsage']);
    }

    public function test_refuses_to_overwrite_without_force(): void
    {
        $path = $this->dir.'/pilot.p12';
        file_put_contents($path, 'existing');

        $this->artisan('signing:pilot-certificate', ['--path' => $path])->assertExitCode(1);
        $this->assertSame('existing', file_get_contents($path));
    }

    public function test_refuses_paths_inside_the_repository(): void
    {
        $path = base_path('pilot-test.p12');

        $this->artisan('signing:pilot-certificate', ['--path' => $path])->assertExitCode(1);
        $this->assertFileDoesNotExist($path);
    }

    public function test_refuses_empty_passphrase(): void
    {
        config(['signing.pkcs12.passphrase' => '']);

        $this->artisan('signing:pilot-certificate', ['--path' => $this->dir.'/pilot.p12'])->assertExitCode(1);
        $this->assertFileDoesNotExist($this->dir.'/pilot.p12');
    }
}
