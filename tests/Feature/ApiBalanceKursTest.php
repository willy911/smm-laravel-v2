<?php

namespace Tests\Feature;

/*
 * Integrasi fix "saldo API vs web" (api-balance-kurs):
 * response saldo API harus menyertakan kurs yang dipakai server —
 *   kurs_rate    = kurs BELI (usd_rate_buy, fallback usd_rate) → dipakai deposit
 *   kurs_display = kurs JUAL (usd_rate)                         → dipakai tampilan saldo
 * sehingga selisih angka saldo API vs web bisa ditelusuri tanpa menebak.
 * Kontrak lama (`balance`, `currency`) tidak boleh berubah nilainya.
 *
 * Controller dipanggil langsung (pola ApiOrderRaceTest) karena bootstrap HTTP
 * penuh butuh workaround payment_gateway flazpay.
 */

use App\Http\Controllers\API\ProfileController;
use App\Http\Controllers\API\V2Controller;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ApiBalanceKursTest extends TestCase
{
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

        $app->instance('request', Request::capture());

        $app->bootstrapWith([
            \Illuminate\Foundation\Bootstrap\BootProviders::class,
        ]);

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('locales', function (Blueprint $table) {
            $table->id();
            $table->string('currency_code', 3);
            $table->string('currency_symbol', 10)->nullable();
            $table->string('language_name', 100)->nullable();
            $table->decimal('usd_rate', 15, 6)->default(1);
            $table->decimal('usd_rate_buy', 15, 6)->nullable();
            $table->string('locale', 5)->default('id');
            $table->string('locale_code', 10)->default('id-ID');
            $table->unsignedTinyInteger('max_decimal_digits')->default(0);
            $table->string('decimal_separator', 1)->default(',');
            $table->string('thousand_separator', 1)->default('.');
            $table->json('translations')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('locale_id')->nullable();
            $table->string('username', 50);
            $table->string('full_name', 100)->nullable();
            $table->string('email', 100)->nullable();
            $table->string('whatsapp', 30)->nullable();
            $table->string('password')->nullable();
            $table->decimal('balance', 15, 8)->default(0);
            $table->decimal('commission', 15, 8)->default(0);
            $table->double('service_discount')->default(0);
            $table->json('api')->nullable();
            $table->json('notification')->nullable();
            $table->boolean('status')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->decimal('price', 15, 8)->default(0);
            $table->string('status')->default('pending');
            $table->timestamps();
        });

        Schema::create('deposits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->decimal('amount', 15, 8)->default(0);
            $table->string('status')->default('pending');
            $table->timestamps();
        });

        // Kurs IDR: jual 18.379,44 / beli 18.196,56 (spread 1%) — kondisi produksi.
        DB::table('locales')->insert([
            'id' => 1,
            'currency_code' => 'IDR',
            'locale' => 'id',
            'usd_rate' => 18379.44,
            'usd_rate_buy' => 18196.56,
            'max_decimal_digits' => 0,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // balance 0,2597 kredit → tampilan web: 0,2597 × 18.379,44 ≈ Rp 4.773.
        DB::table('users')->insert([
            'id' => 1,
            'locale_id' => 1,
            'username' => 'kurstester',
            'email' => 'kurs@example.com',
            'balance' => 0.2597,
            'api' => json_encode([
                'api_key' => 'kurs-api-key',
                'secret_key' => 'kurs-secret-key',
            ]),
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('orders')->insert([
            'user_id' => 1,
            'price' => 0.1,
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('deposits')->insert([
            'user_id' => 1,
            'amount' => 0.3,
            'status' => 'success',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function v1Profile(string $apiKey = 'kurs-api-key', string $secretKey = 'kurs-secret-key')
    {
        $request = Request::create('/api/account/profile', 'POST', [
            'api_key' => $apiKey,
            'secret_key' => $secretKey,
        ]);

        return (new ProfileController())($request);
    }

    private function v2Balance(string $apiKey = 'kurs-api-key')
    {
        $request = Request::create('/api/v2', 'POST', [
            'key' => $apiKey,
            'action' => 'balance',
        ]);

        return (new V2Controller())->profile($request);
    }

    public function test_v1_profile_memuat_kurs_beli_dan_jual_tanpa_mengubah_balance(): void
    {
        $response = $this->v1Profile();
        $this->assertSame(200, $response->getStatusCode());

        $data = json_decode($response->getContent(), true)['data'];

        // Kontrak lama tidak berubah: 0.2597 × 18379.44 = 4773.07 → dibulatkan 4773.
        $this->assertSame(4773, $data['balance']);
        $this->assertSame('IDR', $data['currency']);

        // Kurs yang dipakai server disertakan apa adanya.
        $this->assertEqualsWithDelta(18196.56, $data['kurs_rate'], 0.001);
        $this->assertEqualsWithDelta(18379.44, $data['kurs_display'], 0.001);

        // orders & deposits tetap dikonversi dengan kurs jual seperti sebelumnya.
        $this->assertSame(1838, $data['orders']);
        $this->assertSame(5514, $data['deposits']);
    }

    public function test_v1_profile_fallback_kurs_beli_ke_kurs_jual_bila_usd_rate_buy_kosong(): void
    {
        DB::table('locales')->where('id', 1)->update(['usd_rate_buy' => null]);

        $data = json_decode($this->v1Profile()->getContent(), true)['data'];

        $this->assertEqualsWithDelta(18379.44, $data['kurs_rate'], 0.001);
        $this->assertEqualsWithDelta(18379.44, $data['kurs_display'], 0.001);
    }

    public function test_v2_balance_memuat_kurs_dan_balance_sama_dengan_v1(): void
    {
        $response = $this->v2Balance();
        $this->assertSame(200, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);

        $this->assertSame(4773, $data['balance']);
        $this->assertSame('IDR', $data['currency']);
        $this->assertEqualsWithDelta(18196.56, $data['kurs_rate'], 0.001);
        $this->assertEqualsWithDelta(18379.44, $data['kurs_display'], 0.001);
    }

    public function test_v2_balance_tanpa_key_valid_mengembalikan_401(): void
    {
        $response = $this->v2Balance('key-tidak-ada');

        $this->assertSame(401, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $this->assertSame('Invalid API Key', $body['error']);
    }
}
