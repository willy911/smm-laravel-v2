<?php

namespace Tests\Feature;

/*
 * Integrasi fix kurs-sync-guard:
 * kurs:sync tidak boleh menulis kurs ekstrem (>20% dari kurs_tengah tersimpan)
 * yang hanya berasal dari SATU sumber. Bila Yahoo menyimpang, wajib ada
 * konfirmasi dari open.er-api.com (dua sumber sepakat); bila sumbernya hanya
 * er-api → locale dilewati tanpa update. Tujuannya agar satu cetakan harga
 * keliru tidak meracuni saldo API (yang membaca DB langsung).
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class KursSyncGuardTest extends TestCase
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

        config([
            'services.kurs.enabled' => true,
            'services.kurs.spread_percent' => 1.0,
        ]);

        Schema::create('locales', function (Blueprint $table) {
            $table->id();
            $table->string('currency_code', 3);
            $table->string('locale', 5)->default('id');
            $table->decimal('usd_rate', 15, 6)->default(1);
            $table->decimal('usd_rate_buy', 15, 6)->nullable();
            $table->decimal('kurs_tengah', 15, 6)->nullable();
            $table->string('kurs_source', 100)->nullable();
            $table->timestamp('kurs_synced_at')->nullable();
            $table->boolean('kurs_auto')->default(true);
            $table->boolean('status')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        // Kurs tersimpan: tengah 18.000 → jual 18.090, beli 17.910.
        DB::table('locales')->insert([
            'id' => 1,
            'currency_code' => 'IDR',
            'locale' => 'id',
            'usd_rate' => 18090,
            'usd_rate_buy' => 17910,
            'kurs_tengah' => 18000,
            'status' => 1,
            'kurs_auto' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function yahoo(float $price)
    {
        return Http::response([
            'chart' => ['result' => [['meta' => ['regularMarketPrice' => $price]]], 'error' => null],
        ], 200);
    }

    private function erapi(float $idr)
    {
        return Http::response([
            'result' => 'success',
            'rates' => ['IDR' => $idr],
        ], 200);
    }

    private function localeRow(): object
    {
        return DB::table('locales')->where('id', 1)->first();
    }

    public function test_yahoo_wajar_tetap_mengupdate_kurs(): void
    {
        // deviasi 1,67% ≤ 20% → update biasa (jual 18300×1.005 = 18391.5, beli 18208.5)
        Http::fake([
            'query1.finance.yahoo.com/*' => $this->yahoo(18300),
            '*' => $this->erapi(18350),
        ]);

        $this->artisan('kurs:sync')->assertExitCode(0);

        $row = $this->localeRow();
        $this->assertEqualsWithDelta(18391.5, (float) $row->usd_rate, 0.001);
        $this->assertEqualsWithDelta(18208.5, (float) $row->usd_rate_buy, 0.001);
        $this->assertEqualsWithDelta(18300, (float) $row->kurs_tengah, 0.001);
    }

    public function test_yahoo_menyimpang_tanpa_konfirmasi_erapi_tidak_mengupdate(): void
    {
        // tengah 9.000 (deviasi 50%) tetapi er-api 18.200 → tidak sepakat → skip.
        Http::fake([
            'query1.finance.yahoo.com/*' => $this->yahoo(9000),
            '*' => $this->erapi(18200),
        ]);

        $this->artisan('kurs:sync')->assertExitCode(0);

        $row = $this->localeRow();
        $this->assertEqualsWithDelta(18000, (float) $row->kurs_tengah, 0.001);
        $this->assertEqualsWithDelta(18090, (float) $row->usd_rate, 0.001);
        $this->assertEqualsWithDelta(17910, (float) $row->usd_rate_buy, 0.001);
    }

    public function test_yahoo_menyimpang_dengan_konfirmasi_erapi_sepakat_tetap_mengupdate(): void
    {
        // tengah 9.000 dan er-api 9.100 (selisih 1,11%) → dua sumber sepakat → update.
        Http::fake([
            'query1.finance.yahoo.com/*' => $this->yahoo(9000),
            '*' => $this->erapi(9100),
        ]);

        $this->artisan('kurs:sync')->assertExitCode(0);

        $row = $this->localeRow();
        $this->assertEqualsWithDelta(9000, (float) $row->kurs_tengah, 0.001);
        $this->assertEqualsWithDelta(9045, (float) $row->usd_rate, 0.001);
        $this->assertEqualsWithDelta(8955, (float) $row->usd_rate_buy, 0.001);
    }

    public function test_erapi_satu_satunya_sumber_yang_menyimpang_dilewati(): void
    {
        // Yahoo gagal total → tengah dari er-api 9.000 (sumber tunggal, deviasi 50%) → skip.
        Http::fake([
            'query1.finance.yahoo.com/*' => Http::response([], 500),
            '*' => $this->erapi(9000),
        ]);

        $this->artisan('kurs:sync')->assertExitCode(0);

        $row = $this->localeRow();
        $this->assertEqualsWithDelta(18000, (float) $row->kurs_tengah, 0.001);
        $this->assertEqualsWithDelta(18090, (float) $row->usd_rate, 0.001);
    }
}
