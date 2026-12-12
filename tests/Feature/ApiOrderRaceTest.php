<?php

namespace Tests\Feature;

/*
 * Skenario berurutan untuk fix-api-order-races (C-03):
 * dua create masing-masing <= saldo, tetapi jumlahnya > saldo,
 * sehingga create kedua harus ditolak 422 dan tidak ada debit/order tambahan.
 *
 * Controller dipanggil langsung (bukan lewat HTTP) karena suite Feature HTTP
 * saat ini gagal boot sebelum test berjalan: routes/callback.php me-referensikan
 * website_config('payment_gateway')->flazpay yang tidak tersedia dari fallback
 * config/app.php maupun tabel configs kosong di sqlite :memory: (pre-existing,
 * semua Feature test yang ada gagal dengan cara yang sama).
 */

use App\Http\Controllers\API\OrderController;
use App\Http\Requests\Order\CreateRequest;
use App\Models\Locale;
use App\Models\Order\Order;
use App\Models\Service\Service;
use App\Models\User\User;
use App\Models\User\UserBalanceLog;
use App\Models\User\UserGroup;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ApiOrderRaceTest extends TestCase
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

        // RefreshDatabase tidak dipakai: suite migrasi penuh mengandung SQL
        // MySQL-only (ALTER ... MODIFY ENUM) yang gagal di sqlite :memory:.
        // Buat hanya tabel yang disentuh controller secara manual.
        Schema::create('locales', function (Blueprint $table) {
            $table->id();
            $table->string('currency_code', 3);
            $table->string('currency_symbol', 10);
            $table->string('language_name', 100);
            $table->decimal('usd_rate', 15, 6)->default(1);
            $table->string('locale', 5)->default('id');
            $table->string('locale_code', 10)->default('id');
            $table->unsignedTinyInteger('max_decimal_digits')->default(4);
            $table->string('decimal_separator', 1)->default('.');
            $table->string('thousand_separator', 1)->default(',');
            $table->json('translations')->nullable();
            $table->decimal('usd_rate_buy', 15, 6)->nullable();
            $table->decimal('kurs_tengah', 15, 6)->nullable();
            $table->timestamp('kurs_synced_at')->nullable();
            $table->boolean('kurs_auto')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('minimum_deposit', 15, 8);
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_api_access_enabled')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_group_id');
            $table->unsignedBigInteger('locale_id');
            $table->string('username', 50);
            $table->string('password');
            $table->string('full_name', 100);
            $table->string('email', 100);
            $table->string('whatsapp', 30);
            $table->string('telegram', 30)->nullable();
            $table->decimal('balance', 15, 8)->default(0);
            $table->double('service_discount')->default(0);
            $table->json('api');
            $table->json('notification');
            $table->string('remember_token')->nullable();
            $table->boolean('status')->default(true);
            $table->string('referral_code')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestamp('whatsapp_verified_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('service_providers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('locale_id');
            $table->string('type')->default('manual');
            $table->string('name');
            $table->string('alias');
            $table->json('default_parameters')->nullable();
            $table->json('settings')->nullable();
            $table->decimal('last_balance', 15, 8)->nullable();
            $table->boolean('is_refill_support')->default(false);
            $table->boolean('is_cancel_support')->default(false);
            $table->boolean('status')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('service_provider_configurations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('service_provider_id');
            $table->json('account_configuration')->nullable();
            $table->json('services_configuration')->nullable();
            $table->json('order_create_configuration')->nullable();
            $table->json('order_status_configuration')->nullable();
            $table->json('order_cancel_create_configuration')->nullable();
            $table->json('order_refill_create_configuration')->nullable();
            $table->json('order_refill_status_configuration')->nullable();
            $table->timestamps();
        });

        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('sort_number')->nullable();
            $table->unsignedBigInteger('service_category_id')->nullable();
            $table->unsignedBigInteger('service_provider_id');
            $table->unsignedBigInteger('service_provider_service_id');
            $table->string('service_label_id')->nullable();
            $table->string('name', 500);
            $table->decimal('original_price', 15, 8)->default(0);
            $table->decimal('price', 15, 8)->default(0);
            $table->decimal('profit', 15, 8)->default(0);
            $table->double('min')->default(0);
            $table->double('max')->default(0);
            $table->text('description')->nullable();
            $table->string('type')->default('primary');
            $table->json('settings')->nullable();
            $table->boolean('is_refill_support')->default(false);
            $table->boolean('is_cancel_support')->default(false);
            $table->boolean('is_auto_update_price')->default(true);
            $table->boolean('is_manual_profit')->default(false);
            $table->boolean('is_recommended')->default(false);
            $table->boolean('is_best_seller')->default(false);
            $table->unsignedSmallInteger('refill_days')->default(30);
            $table->unsignedTinyInteger('refill_available_in_hours')->default(1);
            $table->boolean('status')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('service_custom_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_group_id');
            $table->unsignedBigInteger('service_id');
            $table->json('price_configs')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('service_provider_id');
            $table->unsignedBigInteger('service_id');
            $table->string('service_name', 500);
            $table->string('target', 500);
            $table->double('quantity')->default(0);
            $table->decimal('price', 15, 8)->default(0);
            $table->decimal('profit', 15, 8)->default(0);
            $table->double('start_count')->default(0);
            $table->double('remains')->default(0);
            $table->string('status')->default('pending');
            $table->string('service_provider_status')->nullable();
            $table->string('service_provider_order_id')->nullable();
            $table->json('service_provider_order_log')->nullable();
            $table->json('service_provider_status_log')->nullable();
            $table->json('additional_input')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('ordered_via')->default('web');
            $table->boolean('is_refunded')->default(false);
            $table->boolean('is_sent')->default(false);
            $table->decimal('initial_balance', 15, 8)->default(0);
            $table->decimal('final_balance', 15, 8)->default(0);
            $table->timestamps();
        });

        Schema::create('user_balance_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('type');
            $table->string('category');
            $table->decimal('amount', 15, 8);
            $table->decimal('initial_balance', 15, 8);
            $table->decimal('final_balance', 15, 8);
            $table->string('content_key');
            $table->json('content_params')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('user_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('ip_address')->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('content_key');
            $table->json('content_params')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Locale::create([
            'id' => 1,
            'currency_code' => 'IDR',
            'currency_symbol' => 'Rp',
            'language_name' => 'Indonesia',
            'usd_rate' => 1,
            'max_decimal_digits' => 2,
            'decimal_separator' => '.',
            'thousand_separator' => ',',
        ]);

        UserGroup::create([
            'id' => 1,
            'name' => 'Default',
            'minimum_deposit' => 0,
            'is_primary' => true,
            'is_api_access_enabled' => true,
        ]);

        DB::table('service_providers')->insert([
            'id' => 1,
            'locale_id' => 1,
            'type' => 'manual',
            'name' => 'Manual Provider',
            'alias' => 'manual',
            'default_parameters' => json_encode([]),
            'settings' => null,
            'last_balance' => null,
            'is_refill_support' => 0,
            'is_cancel_support' => 0,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // price per 1000 = 10000, quantity 100 => biaya 1000 per order.
        Service::create([
            'id' => 1,
            'service_category_id' => null,
            'service_provider_id' => 1,
            'service_provider_service_id' => 1,
            'name' => 'Race Test Service',
            'type' => 'primary',
            'original_price' => 9000,
            'price' => 10000,
            'profit' => 1000,
            'min' => 10,
            'max' => 100000,
            'status' => 1,
        ]);

        User::create([
            'user_group_id' => 1,
            'locale_id' => 1,
            'username' => 'racetester',
            'full_name' => 'Race Tester',
            'email' => 'race@example.com',
            'whatsapp' => '081234567890',
            'password' => Hash::make('password'),
            'balance' => 1500,
            'api' => [
                'api_key' => 'race-api-key',
                'secret_key' => 'race-secret-key',
                'whitelist_ip' => '',
            ],
            'notification' => [
                'order' => ['email' => 0, 'whatsapp' => 0, 'telegram' => 0],
            ],
            'status' => 1,
            'service_discount' => 0,
        ]);
    }

    private function makeCreateRequest(): CreateRequest
    {
        return CreateRequest::create('http://localhost/api/order/create', 'POST', [
            'api_key' => 'race-api-key',
            'secret_key' => 'race-secret-key',
            'service_id' => 1,
            'target' => 'https://example.com/post/race',
            'quantity' => 100,
        ], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => 'ApiOrderRaceTest',
        ]);
    }

    public function test_second_sequential_create_exceeding_balance_is_rejected_with_422(): void
    {
        $controller = new OrderController();

        $first = $controller->create($this->makeCreateRequest());
        $this->assertSame(200, $first->getStatusCode());

        $user = User::where('username', 'racetester')->first();
        $this->assertEquals(500.0, (float) $user->balance);
        $this->assertSame(1, Order::count());

        $second = $controller->create($this->makeCreateRequest());
        $this->assertSame(422, $second->getStatusCode());

        $body = json_decode($second->getContent(), true);
        $this->assertFalse($body['status']);
        $this->assertSame('Transaction Failed', $body['message']);
        $this->assertSame('Saldo anda tidak mencukupi.', $body['errors'][0]);

        // Tidak ada debit/order/log kedua yang tercatat.
        $this->assertEquals(500.0, (float) User::where('username', 'racetester')->first()->balance);
        $this->assertSame(1, Order::count());
        $this->assertSame(1, UserBalanceLog::count());
    }
}
