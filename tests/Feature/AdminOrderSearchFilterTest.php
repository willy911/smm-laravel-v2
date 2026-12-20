<?php

namespace Tests\Feature;

use App\Models\Order\Order;
use App\Services\Admin\Order\OrderService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class AdminOrderSearchFilterTest extends TestCase
{
    /**
     * Workaround test-only untuk blocker bootstrap pre-existing: routes/callback.php
     * me-referensikan website_config('payment_gateway')->flazpay, yang tidak ada di
     * fallback config/app.php. Suntikkan payment_gateway dengan flazpay di antara
     * RegisterProviders dan BootProviders agar fallback AppServiceProvider memuatnya
     * sebelum routes di-load. Tanpa ini semua test yang me-bootstrap aplikasi gagal.
     */
    public function createApplication()
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';

        $app->bootstrapWith([
            \Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables::class,
            \Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
            \Illuminate\Foundation\Bootstrap\HandleExceptions::class,
            \Illuminate\Foundation\Bootstrap\RegisterFacades::class,
            \Illuminate\Foundation\Bootstrap\RegisterProviders::class,
        ]);

        config(['app.jhonroot.payment_gateway' => json_encode([
            'paydisini' => ['api_key' => '', 'merchant_id' => '', 'prefix_callback_url' => 'test-paydisini'],
            'tripay' => ['api_key' => '', 'merchant_id' => '', 'private_key' => '', 'prefix_callback_url' => 'test-tripay'],
            'tokopay' => ['merchant_id' => '', 'secret_key' => '', 'prefix_callback_url' => 'test-tokopay'],
            'duitku' => ['api_key' => '', 'merchant_id' => '', 'prefix_callback_url' => 'test-duitku'],
            'midtrans' => ['server_key' => '', 'prefix_callback_url' => 'test-midtrans'],
            'flazpay' => ['api_key' => '', 'secret_key' => '', 'prefix_callback_url' => 'test-flazpay'],
        ])]);

        // Routes di-load saat provider boot selesai dan sebagian route file
        // me-resolve UrlGenerator yang membutuhkan instance request terikat.
        $app->instance('request', \Illuminate\Http\Request::capture());

        $app->bootstrapWith([
            \Illuminate\Foundation\Bootstrap\BootProviders::class,
        ]);

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase tidak dipakai: migrasi penuh mengandung SQL
        // MySQL-only yang gagal di sqlite :memory:. Buat tabel orders minimal
        // yang dibutuhkan query admin orders.
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('service_id')->nullable();
            $table->unsignedBigInteger('service_provider_id')->nullable();
            $table->string('target')->nullable();
            $table->string('status')->nullable();
            $table->string('ordered_via')->nullable();
            $table->string('service_provider_order_id')->nullable();
            $table->timestamps();
        });

        $now = now();

        DB::table('orders')->insert([
            [
                'id' => 101,
                'service_provider_order_id' => '80129951',
                'target' => 'user_alpha',
                'status' => 'completed',
                'user_id' => null,
                'service_id' => null,
                'service_provider_id' => null,
                'ordered_via' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 102,
                'service_provider_order_id' => 'FLZ-9001',
                'target' => 'user_beta',
                'status' => 'pending',
                'user_id' => null,
                'service_id' => null,
                'service_provider_id' => null,
                'ordered_via' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 103,
                'service_provider_order_id' => '9001',
                'target' => 'user_gamma',
                'status' => 'completed',
                'user_id' => null,
                'service_id' => null,
                'service_provider_id' => null,
                'ordered_via' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 104,
                'service_provider_order_id' => null,
                'target' => '8012 target',
                'status' => 'completed',
                'user_id' => null,
                'service_id' => null,
                'service_provider_id' => null,
                'ordered_via' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    private function searchOrderIds(array $filter): array
    {
        $request = Request::create('/admin/orders', 'GET', [
            'page' => 1,
            'filter' => $filter,
        ]);

        $service = new OrderService($request);

        $method = new ReflectionMethod($service, 'applyFilters');
        $method->setAccessible(true);

        /** @var \Illuminate\Database\Eloquent\Builder $query */
        $query = $method->invoke($service, Order::query());

        $ids = $query->pluck('id')->all();
        sort($ids);

        return $ids;
    }

    public function test_full_numeric_provider_order_id_matches(): void
    {
        $this->assertSame([101], $this->searchOrderIds(['search' => '80129951']));
    }

    public function test_partial_numeric_search_matches_provider_id_and_target(): void
    {
        $this->assertSame([101, 104], $this->searchOrderIds(['search' => '8012']));
    }

    public function test_non_numeric_provider_order_id_matches(): void
    {
        $this->assertSame([102], $this->searchOrderIds(['search' => 'FLZ-9001']));
    }

    public function test_numeric_search_also_matches_non_numeric_provider_id(): void
    {
        $this->assertSame([102, 103], $this->searchOrderIds(['search' => '9001']));
    }

    public function test_target_search_still_works(): void
    {
        $this->assertSame([101], $this->searchOrderIds(['search' => 'user_alpha']));
    }

    public function test_local_order_id_search_still_works(): void
    {
        $this->assertSame([101], $this->searchOrderIds(['search' => '101']));
    }

    public function test_comma_separated_order_ids_still_work(): void
    {
        $this->assertSame([101, 102], $this->searchOrderIds(['search' => '101, 102']));
    }

    public function test_search_or_group_does_not_leak_past_status_filter(): void
    {
        $this->assertSame(
            [101],
            $this->searchOrderIds(['status' => 'completed', 'search' => '80129951'])
        );
        $this->assertSame(
            [],
            $this->searchOrderIds(['status' => 'pending', 'search' => '80129951'])
        );
    }

    public function test_search_term_is_trimmed(): void
    {
        $this->assertSame([102], $this->searchOrderIds(['search' => '  FLZ-9001  ']));
    }
}
