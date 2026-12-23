<?php

namespace Tests\Feature;

/*
 * Kontrak endpoint API v2 `action=cancel` (format SMM API v2 / Perfect Panel):
 * respons selalu array JSON berisi satu objek per pesanan:
 *   {"order": <id order lokal>, "cancel": <id cancel lokal>}
 * atau bila gagal per pesanan:
 *   {"order": <id order lokal>, "cancel": {"error": "<pesan>"}}
 * Mendukung `orders` (comma-separated) dan legacy `order` (single).
 */

use App\Models\Order\OrderCancel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ApiV2CancelTest extends TestCase
{
    /**
     * Workaround test-only untuk blocker bootstrap pre-existing: routes/callback.php
     * me-referensikan website_config('payment_gateway')->flazpay, yang tidak ada di
     * fallback config/app.php. Suntikkan payment_gateway dengan flazpay di antara
     * RegisterProviders dan BootProviders agar fallback AppServiceProvider memuatnya
     * sebelum routes di-load.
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
        // Request dibuat dengan host valid (bukan capture()) agar url() yang
        // dipakai HTTP test tidak menghasilkan root "http://:".
        $app->instance('request', \Illuminate\Http\Request::create('http://localhost/', 'GET'));

        $app->bootstrapWith([
            \Illuminate\Foundation\Bootstrap\BootProviders::class,
        ]);

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase tidak dipakai: suite migrasi penuh mengandung SQL
        // MySQL-only yang gagal di sqlite :memory:. Buat hanya tabel yang
        // disentuh endpoint cancel secara manual (sqlite :memory: baru per test).
        Schema::create('locales', function (Blueprint $table) {
            $table->id();
            $table->string('currency_code', 3);
            $table->string('currency_symbol', 10)->nullable();
            $table->string('language_name', 100)->nullable();
            $table->decimal('usd_rate', 15, 6)->default(1);
            $table->decimal('usd_rate_buy', 15, 6)->nullable();
            $table->string('locale', 5)->default('id');
            $table->string('locale_code', 10)->default('id');
            $table->unsignedTinyInteger('max_decimal_digits')->default(4);
            $table->string('decimal_separator', 1)->default('.');
            $table->string('thousand_separator', 1)->default(',');
            $table->json('translations')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('minimum_deposit', 15, 8)->default(0);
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

        Schema::create('order_cancels', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('service_id');
            $table->string('service_provider_order_cancel_id')->nullable();
            $table->json('service_provider_order_cancel_log')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
        });

        Schema::create('service_provider_responses', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->string('status');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('order_refill_id')->nullable();
            $table->unsignedBigInteger('order_cancel_id')->nullable();
            $table->unsignedBigInteger('service_id')->nullable();
            $table->unsignedBigInteger('service_provider_id');
            $table->json('logs');
            $table->timestamp('created_at')->useCurrent();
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

        $now = now();

        DB::table('locales')->insert([
            'id' => 1,
            'currency_code' => 'IDR',
            'currency_symbol' => 'Rp',
            'language_name' => 'Indonesia',
            'usd_rate' => 1,
            'max_decimal_digits' => 2,
            'decimal_separator' => '.',
            'thousand_separator' => ',',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('user_groups')->insert([
            'id' => 1,
            'name' => 'Default',
            'minimum_deposit' => 0,
            'is_primary' => 1,
            'is_api_access_enabled' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('users')->insert([
            [
                'id' => 1,
                'user_group_id' => 1,
                'locale_id' => 1,
                'username' => 'canceltester',
                'password' => 'secret',
                'full_name' => 'Cancel Tester',
                'email' => 'cancel@example.com',
                'whatsapp' => '081234567890',
                'balance' => 0,
                'service_discount' => 0,
                'api' => json_encode([
                    'api_key' => 'test-v2-key',
                    'secret_key' => 'test-v2-secret',
                    'whitelist_ip' => '',
                ]),
                'notification' => json_encode([
                    'order' => ['email' => 0, 'whatsapp' => 0, 'telegram' => 0],
                ]),
                'status' => 1,
                'referral_code' => 'abcde',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 2,
                'user_group_id' => 1,
                'locale_id' => 1,
                'username' => 'otheruser',
                'password' => 'secret',
                'full_name' => 'Other User',
                'email' => 'other@example.com',
                'whatsapp' => '081234567891',
                'balance' => 0,
                'service_discount' => 0,
                'api' => json_encode([
                    'api_key' => 'other-v2-key',
                    'secret_key' => 'other-v2-secret',
                    'whitelist_ip' => '',
                ]),
                'notification' => json_encode([
                    'order' => ['email' => 0, 'whatsapp' => 0, 'telegram' => 0],
                ]),
                'status' => 1,
                'referral_code' => 'fghij',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        DB::table('service_providers')->insert([
            'id' => 1,
            'locale_id' => 1,
            'type' => 'auto',
            'name' => 'Auto Provider',
            'alias' => 'autoprovider',
            'default_parameters' => json_encode([]),
            'settings' => null,
            'last_balance' => null,
            'is_refill_support' => 0,
            'is_cancel_support' => 1,
            'status' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('service_provider_configurations')->insert([
            'id' => 1,
            'service_provider_id' => 1,
            'order_cancel_create_configuration' => json_encode([
                'method' => 'POST',
                'endpoint' => 'https://provider.test/api/v2',
                'params' => [
                    ['key' => 'key', 'type' => 'custom', 'value' => 'prov-key'],
                    ['key' => 'action', 'type' => 'custom', 'value' => 'cancel'],
                    ['key' => 'order', 'type' => 'order_id'],
                ],
                'parse_response' => [
                    'order_cancel_id' => 'cancel',
                ],
            ]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('services')->insert([
            'id' => 1,
            'service_category_id' => null,
            'service_provider_id' => 1,
            'service_provider_service_id' => 80501,
            'name' => 'Cancel Test Service',
            'type' => 'primary',
            'original_price' => 9000,
            'price' => 10000,
            'profit' => 1000,
            'min' => 10,
            'max' => 100000,
            'is_refill_support' => 0,
            'is_cancel_support' => 1,
            'status' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $orders = [
            ['id' => 101, 'user_id' => 1, 'status' => 'processing', 'service_provider_order_id' => '80501'],
            ['id' => 102, 'user_id' => 1, 'status' => 'pending', 'service_provider_order_id' => '80502'],
            ['id' => 103, 'user_id' => 1, 'status' => 'completed', 'service_provider_order_id' => '80503'],
            ['id' => 104, 'user_id' => 2, 'status' => 'processing', 'service_provider_order_id' => '80504'],
        ];
        foreach ($orders as $order) {
            DB::table('orders')->insert(array_merge($order, [
                'service_provider_id' => 1,
                'service_id' => 1,
                'service_name' => 'Cancel Test Service',
                'target' => 'https://example.com/' . $order['id'],
                'quantity' => 100,
                'price' => 1000,
                'profit' => 100,
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        }

    }

    protected function fakeProviderSuccess(): void
    {
        Http::fake([
            'https://provider.test/api/v2' => Http::response('[{"order":80501,"cancel":3647715}]', 200),
        ]);
    }

    protected function postCancel(array $payload)
    {
        return $this->post('/api/v2', array_merge([
            'key' => 'test-v2-key',
            'action' => 'cancel',
        ], $payload));
    }

    private function decode($response): array
    {
        return json_decode($response->getContent(), true);
    }

    public function test_cancel_order_legacy_param_mengembalikan_array_dengan_order_dan_cancel_lokal(): void
    {
        $this->fakeProviderSuccess();

        $response = $this->postCancel(['order' => '101']);

        $response->assertStatus(200);
        $body = $this->decode($response);

        $this->assertTrue(array_is_list($body));
        $this->assertCount(1, $body);

        $orderCancel = OrderCancel::where('order_id', 101)->first();
        $this->assertNotNull($orderCancel);

        $this->assertSame(101, $body[0]['order']);
        $this->assertIsInt($body[0]['cancel']);
        $this->assertSame((int) $orderCancel->id, $body[0]['cancel']);
        // Bukan ID cancel dari provider (3647715), melainkan ID lokal order_cancels.
        $this->assertNotSame(3647715, $body[0]['cancel']);

        $this->assertSame(1, OrderCancel::where('order_id', 101)->count());
        $this->assertSame('3647715', (string) $orderCancel->service_provider_order_cancel_id);

        $spr = DB::table('service_provider_responses')
            ->where('type', 'order_cancel_create')
            ->where('order_id', 101)
            ->first();
        $this->assertNotNull($spr);
        $this->assertSame('success', $spr->status);
        $this->assertSame((int) $orderCancel->id, (int) $spr->order_cancel_id);

        $activity = DB::table('user_activity_logs')
            ->where('content_key', 'orders:log.cancel-successful')
            ->first();
        $this->assertNotNull($activity);
        $this->assertSame(1, (int) $activity->user_id);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://provider.test/api/v2'
                && ($request->data()['key'] ?? null) === 'prov-key'
                && ($request->data()['action'] ?? null) === 'cancel'
                && ($request->data()['order'] ?? null) === '80501';
        });
    }

    public function test_orders_banyak_dengan_satu_id_tidak_ada_tetap_memproses_pesanan_lain(): void
    {
        $this->fakeProviderSuccess();

        $response = $this->postCancel(['orders' => '999, 102']);

        $response->assertStatus(200);
        $body = $this->decode($response);

        $this->assertTrue(array_is_list($body));
        $this->assertCount(2, $body);

        $this->assertSame(999, $body[0]['order']);
        $this->assertSame(['error' => 'Incorrect order ID'], $body[0]['cancel']);

        $orderCancel = OrderCancel::where('order_id', 102)->first();
        $this->assertNotNull($orderCancel);
        $this->assertSame(102, $body[1]['order']);
        $this->assertSame((int) $orderCancel->id, $body[1]['cancel']);
        $this->assertIsInt($body[1]['cancel']);

        $this->assertSame(1, OrderCancel::count());
        $this->assertSame(1, OrderCancel::where('order_id', 102)->count());
    }

    public function test_order_milik_user_lain_ditolak_sebagai_incorrect_order_id(): void
    {
        $response = $this->postCancel(['orders' => '104']);

        $response->assertStatus(200);
        $body = $this->decode($response);

        $this->assertTrue(array_is_list($body));
        $this->assertSame([
            ['order' => 104, 'cancel' => ['error' => 'Incorrect order ID']],
        ], $body);
        $this->assertSame(0, OrderCancel::count());
    }

    public function test_order_berstatus_completed_tidak_dapat_dibatalkan(): void
    {
        $response = $this->postCancel(['order' => '103']);

        $response->assertStatus(200);
        $body = $this->decode($response);

        $this->assertTrue(array_is_list($body));
        $this->assertSame(103, $body[0]['order']);
        $this->assertSame(['error' => 'Pesanan tidak dapat dibatalkan.'], $body[0]['cancel']);
        $this->assertSame(0, OrderCancel::count());
    }

    public function test_cancel_dua_kali_pesanan_sama_ditolak_dan_tidak_menambah_order_cancels(): void
    {
        $this->fakeProviderSuccess();

        $first = $this->postCancel(['orders' => '102']);
        $first->assertStatus(200);
        $firstBody = $this->decode($first);
        $cancelId = $firstBody[0]['cancel'];
        $this->assertIsInt($cancelId);
        $this->assertSame(1, OrderCancel::where('order_id', 102)->count());

        $second = $this->postCancel(['orders' => '102']);
        $second->assertStatus(200);
        $secondBody = $this->decode($second);

        $this->assertTrue(array_is_list($secondBody));
        $this->assertSame(102, $secondBody[0]['order']);
        $this->assertSame(
            ['error' => 'Permintaan pembatalan untuk pesanan ini sudah dibuat.'],
            $secondBody[0]['cancel']
        );
        $this->assertSame(1, OrderCancel::where('order_id', 102)->count());
        $this->assertSame($cancelId, (int) OrderCancel::where('order_id', 102)->first()->id);
    }

    public function test_provider_http_500_menghasilkan_error_per_pesanan_dan_mencatat_fail(): void
    {
        Http::fake([
            'https://provider.test/api/v2' => Http::response('{"error":"fail"}', 500),
        ]);

        $response = $this->postCancel(['orders' => '102']);

        $response->assertStatus(200);
        $body = $this->decode($response);

        $this->assertTrue(array_is_list($body));
        $this->assertSame(102, $body[0]['order']);
        $this->assertSame(
            ['error' => 'Pesanan tidak dapat dibatalkan, silahkan coba lagi dalam beberapa saat.'],
            $body[0]['cancel']
        );

        $spr = DB::table('service_provider_responses')
            ->where('type', 'order_cancel_create')
            ->where('order_id', 102)
            ->first();
        $this->assertNotNull($spr);
        $this->assertSame('fail', $spr->status);
        $this->assertSame(0, OrderCancel::count());
    }

    public function test_provider_200_tanpa_cancel_id_menghasilkan_error_per_pesanan_dan_mencatat_fail(): void
    {
        Http::fake([
            'https://provider.test/api/v2' => Http::response('[{"order":80502}]', 200),
        ]);

        $response = $this->postCancel(['orders' => '102']);

        $response->assertStatus(200);
        $body = $this->decode($response);

        $this->assertTrue(array_is_list($body));
        $this->assertSame(102, $body[0]['order']);
        $this->assertSame(
            ['error' => 'Pesanan tidak dapat dibatalkan, silahkan coba lagi dalam beberapa saat.'],
            $body[0]['cancel']
        );

        $spr = DB::table('service_provider_responses')
            ->where('type', 'order_cancel_create')
            ->where('order_id', 102)
            ->first();
        $this->assertNotNull($spr);
        $this->assertSame('fail', $spr->status);
        $this->assertSame(0, OrderCancel::count());
    }

    public function test_provider_200_dengan_cancel_error_object_sebagai_id_menghasilkan_error_per_pesanan_dan_mencatat_fail(): void
    {
        Http::fake([
            'https://provider.test/api/v2' => Http::response('[{"order":80502,"cancel":{"error":"Incorrect order ID"}}]', 200),
        ]);

        $response = $this->postCancel(['orders' => '102']);

        $response->assertStatus(200);
        $body = $this->decode($response);

        $this->assertTrue(array_is_list($body));
        $this->assertSame(102, $body[0]['order']);
        $this->assertSame(
            ['error' => 'Pesanan tidak dapat dibatalkan, silahkan coba lagi dalam beberapa saat.'],
            $body[0]['cancel']
        );

        $spr = DB::table('service_provider_responses')
            ->where('type', 'order_cancel_create')
            ->where('order_id', 102)
            ->first();
        $this->assertNotNull($spr);
        $this->assertSame('fail', $spr->status);
        $this->assertSame(0, OrderCancel::count());
    }

    public function test_orders_kosong_atau_tidak_dikirim_menghasilkan_400_incorrect_request(): void
    {
        $response = $this->postCancel([]);
        $response->assertStatus(400);
        $this->assertSame(['error' => 'Incorrect Request'], $this->decode($response));

        $response = $this->postCancel(['orders' => '   ']);
        $response->assertStatus(400);
        $this->assertSame(['error' => 'Incorrect Request'], $this->decode($response));

        $response = $this->postCancel(['order' => '']);
        $response->assertStatus(400);
        $this->assertSame(['error' => 'Incorrect Request'], $this->decode($response));
    }

    public function test_orders_lebih_dari_100_id_menghasilkan_400_incorrect_request(): void
    {
        $response = $this->postCancel(['orders' => implode(',', range(1, 101))]);

        $response->assertStatus(400);
        $this->assertSame(['error' => 'Incorrect Request'], $this->decode($response));
    }

    public function test_key_salah_menghasilkan_401_invalid_api_key(): void
    {
        $response = $this->post('/api/v2', [
            'key' => 'wrong-v2-key',
            'action' => 'cancel',
            'order' => '101',
        ]);

        $response->assertStatus(401);
        $this->assertSame(['error' => 'Invalid API Key'], $this->decode($response));
    }
}
