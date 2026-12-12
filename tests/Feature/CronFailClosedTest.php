<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HandleLocale;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Bootstrap\RegisterFacades;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Bootstrap\SetRequestForConsole;
use Tests\TestCase;

class CronFailClosedTest extends TestCase
{
    /**
     * Workaround env testing (pra-ada, bukan dari patch H-05): fallback
     * config('app.jhonroot.payment_gateway') tidak punya properti
     * "flazpay", sehingga registrasi route di routes/callback.php
     * melempar "Undefined property: stdClass::$flazpay" saat aplikasi
     * di-bootstrap untuk test (DB sqlite :memory: kosong -> fallback
     * config dipakai AppServiceProvider + website_config()). Suntik
     * properti flazpay (callback dummy, tidak pernah dipanggil test ini)
     * ke config SEBELUM bootstrap penuh, agar route files bisa dimuat.
     */
    public function createApplication()
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';

        $app->bootstrapWith([
            LoadEnvironmentVariables::class,
            LoadConfiguration::class,
        ]);

        $paymentGateway = json_decode((string) config('app.jhonroot.payment_gateway', ''));
        if (is_object($paymentGateway) && !isset($paymentGateway->flazpay)) {
            $paymentGateway->flazpay = (object) [
                'merchant_id' => '',
                'client_id' => '',
                'client_secret' => '',
                'prefix_callback_url' => 'test-flazpay-callback',
            ];
            config(['app.jhonroot.payment_gateway' => json_encode($paymentGateway)]);
        }

        // Sisa bootstrapper Console Kernel (bootstrapWith parsial di atas
        // menandai hasBeenBootstrapped, jadi Kernel::bootstrap() akan
        // melewatkannya bila dipanggil).
        $app->bootstrapWith([
            HandleExceptions::class,
            RegisterFacades::class,
            SetRequestForConsole::class,
            RegisterProviders::class,
            BootProviders::class,
        ]);

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Fail-closed: secret kosong di config => endpoint cron HTTP 404.
        config(['services.cron.secret' => '']);

        // Middleware grup web menyentuh DB sebelum controller tercapai:
        // HandleInertiaRequests::share() query website_news dengan
        // ISNULL() ala MySQL (error di sqlite testing) dan HandleLocale
        // query tabel locales (tidak ada di sqlite :memory:). Keduanya
        // pra-ada dan tidak terkait patch H-05. Nonaktifkan kedua
        // middleware itu saja di test ini agar guard controller yang diuji.
        $this->withoutMiddleware([
            HandleInertiaRequests::class,
            HandleLocale::class,
        ]);
    }

    public function test_cron_check_status_without_secret_returns_404_when_config_secret_is_empty()
    {
        $this->get('/cron/check-status')->assertNotFound();
    }

    public function test_tasks_sync_services_without_secret_returns_404_when_config_secret_is_empty()
    {
        $this->get('/tasks/sync-services')->assertNotFound();
    }

    public function test_cron_update_mobile_notification_without_secret_returns_404_when_config_secret_is_empty()
    {
        $this->get('/cron/update-mobile-notification')->assertNotFound();
    }

    public function test_cron_update_mobile_notification_with_any_secret_returns_404_when_config_secret_is_empty()
    {
        $this->get('/cron/update-mobile-notification?secret=anything')->assertNotFound();
    }

    public function test_cron_update_mobile_notification_with_wrong_secret_returns_404_when_config_secret_is_set()
    {
        config(['services.cron.secret' => 'correct-secret']);

        $this->get('/cron/update-mobile-notification?secret=wrong-secret')->assertNotFound();
    }
}
