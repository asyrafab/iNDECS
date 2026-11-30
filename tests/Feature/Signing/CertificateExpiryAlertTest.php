<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Models\User;
use App\Notifications\SigningCertificateExpiring;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** KEJ-001 Task 8: administrators hear about the signing certificate at 90, 60 and 30 days before expiry. */
final class CertificateExpiryAlertTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/indecs-expiry-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        config(['signing.enabled' => true, 'signing.pkcs12.path' => $this->dir.'/pilot.p12', 'signing.pkcs12.passphrase' => 'expiry-test', 'signing.cert_pem_path' => null]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function test_alerts_once_per_threshold(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => 'system_admin', 'is_active' => true]);
        $inactive = User::factory()->create(['role' => 'system_admin', 'is_active' => false]);
        $officer = User::factory()->create(['role' => 'engineering_officer', 'department_id' => 'JKEJ']);
        $this->artisan('signing:pilot-certificate', ['--path' => $this->dir.'/pilot.p12', '--days' => 85])->assertExitCode(0);

        $this->artisan('signing:check-certificate')->assertExitCode(0);
        Notification::assertSentToTimes($admin, SigningCertificateExpiring::class, 1);
        Notification::assertNotSentTo([$inactive, $officer], SigningCertificateExpiring::class);
        $this->assertSame([90], DB::table('core.signing_certificate_alerts')->pluck('threshold_days')->map(fn ($v) => (int) $v)->all());

        $this->artisan('signing:check-certificate')->assertExitCode(0);
        Notification::assertSentToTimes($admin, SigningCertificateExpiring::class, 1);

        $this->travel(26)->days();
        $this->artisan('signing:check-certificate')->assertExitCode(0);
        Notification::assertSentToTimes($admin, SigningCertificateExpiring::class, 2);
        $this->assertSame([60, 90], DB::table('core.signing_certificate_alerts')->orderBy('threshold_days')->pluck('threshold_days')->map(fn ($v) => (int) $v)->all());
    }

    public function test_no_alert_when_far_from_expiry(): void
    {
        Notification::fake();
        User::factory()->create(['role' => 'system_admin', 'is_active' => true]);
        $this->artisan('signing:pilot-certificate', ['--path' => $this->dir.'/pilot.p12', '--days' => 400])->assertExitCode(0);

        $this->artisan('signing:check-certificate')->assertExitCode(0);
        Notification::assertNothingSent();
    }

    public function test_no_certificate_is_quiet(): void
    {
        Notification::fake();
        User::factory()->create(['role' => 'system_admin', 'is_active' => true]);

        $this->artisan('signing:check-certificate')->assertExitCode(0);
        config(['signing.enabled' => false]);
        $this->artisan('signing:check-certificate')->assertExitCode(0);
        Notification::assertNothingSent();
    }

    public function test_wrong_passphrase_is_reported_not_thrown(): void
    {
        Notification::fake();
        $this->artisan('signing:pilot-certificate', ['--path' => $this->dir.'/pilot.p12', '--days' => 10])->assertExitCode(0);
        config(['signing.pkcs12.passphrase' => 'wrong']);

        $this->artisan('signing:check-certificate')->assertExitCode(1);
        Notification::assertNothingSent();
    }
}
