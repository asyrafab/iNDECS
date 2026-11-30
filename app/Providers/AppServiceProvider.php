<?php

namespace App\Providers;

use App\Airs\Events\AirsCheckCompleted;
use App\Contracts\DocumentScanner;
use App\Contracts\Identity\MyDigitalIdClient;
use App\Contracts\PdfSigner;
use App\Contracts\StaffAuthenticator;
use App\Contracts\StaffDirectory;
use App\Contracts\TextExtractor;
use App\Events\CheckPaymentConfirmed;
use App\Models\CheckPayment;
use App\Services\ClamAvDocumentScanner;
use App\Services\Identity\MyDigitalIdOidcClient;
use App\Services\MbspStaffAuthenticator;
use App\Services\MbspStaffDirectory;
use App\Services\PaidCheck\PaidCheckJourneyService;
use App\Services\PaidCheck\PaymentGateway;
use App\Services\PaidCheck\StagingPaymentGateway;
use App\Services\Precheck\LocalTextExtractor;
use App\Services\Referrals\DepartmentReferralService;
use App\Services\Signing\FakePdfSigner;
use App\Services\Signing\PyHankoSigner;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(MyDigitalIdClient::class, MyDigitalIdOidcClient::class);
        $this->app->bind(StaffAuthenticator::class, MbspStaffAuthenticator::class);
        $this->app->bind(StaffDirectory::class, MbspStaffDirectory::class);
        // ADR-434: one referral service per request so the menu count and record panel share permission answers.
        $this->app->scoped(DepartmentReferralService::class);
        $this->app->bind(DocumentScanner::class, ClamAvDocumentScanner::class);
        // KEJ-001: tests and SIGNING_DRIVER=fake never call pyHanko.
        $this->app->bind(PdfSigner::class, fn () => $this->app->runningUnitTests() || config('signing.driver') === 'fake'
            ? new FakePdfSigner : new PyHankoSigner);
        $this->app->bind(TextExtractor::class, LocalTextExtractor::class);
        // Only the staging driver exists until the MBSP payment gateway is integrated; it is refused in production.
        $this->app->bind(PaymentGateway::class, fn () => match ((string) config('airs.payment_driver')) {
            'staging' => new StagingPaymentGateway,
            default => throw new \RuntimeException('Unsupported AIRS_PAYMENT_DRIVER.'),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Paid AIRS check journey (synchronous listeners keep state changes in order).
        Event::listen(CheckPaymentConfirmed::class, fn ($event) => app(PaidCheckJourneyService::class)
            ->paid(CheckPayment::query()->findOrFail($event->paymentId)));
        Event::listen(AirsCheckCompleted::class, fn ($event) => app(PaidCheckJourneyService::class)
            ->checkCompleted($event));
    }
}
