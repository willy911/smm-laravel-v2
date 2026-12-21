<?php

namespace Tests\Feature;

use App\Jobs\Service\SyncServicesFromProviderJob;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Kontrak SyncServicesFromProviderJob: update non-harga (min/max/description/
 * type/refill/cancel) tetap tersinkron walau auto-update harga & manual profit
 * mati, sedangkan perubahan harga/profit/original_price tetap dijaga flag-nya.
 * Deskripsi services yang sudah terisi tidak ditimpa.
 */
class ServiceDescriptionSyncTest extends TestCase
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
        // disentuh SyncServicesFromProviderJob secara manual.
        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('service_provider_id');
            $table->unsignedBigInteger('service_provider_service_id');
            $table->string('name')->nullable();
            $table->text('description')->nullable();
            $table->string('type')->nullable();
            $table->double('min')->default(0);
            $table->double('max')->default(0);
            $table->decimal('original_price', 15, 8)->default(0);
            $table->decimal('price', 15, 8)->default(0);
            $table->decimal('profit', 15, 8)->default(0);
            $table->boolean('is_auto_update_api')->default(true);
            $table->boolean('is_auto_update_price')->default(true);
            $table->boolean('is_manual_profit')->default(false);
            $table->boolean('is_refill_support')->default(false);
            $table->boolean('is_cancel_support')->default(false);
            $table->boolean('status')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('service_provider_services', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('service_provider_id');
            $table->bigInteger('service_provider_service_id');
            $table->decimal('original_price', 15, 8)->default(0);
            $table->decimal('price', 15, 8)->default(0);
            $table->decimal('profit', 15, 8)->default(0);
            $table->double('min')->default(0);
            $table->double('max')->default(0);
            $table->text('description')->nullable();
            $table->string('type')->nullable();
            $table->boolean('is_refill_support')->nullable();
            $table->boolean('is_cancel_support')->nullable();
            $table->timestamps();
        });

        Schema::create('service_updates', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->unsignedBigInteger('service_id');
            $table->string('content_key')->nullable();
            $table->json('content_params')->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent();
        });
    }

    public function test_deskripsi_dan_metadata_tetap_tersinkron_saat_auto_update_price_dan_manual_profit_mati()
    {
        $now = now();

        DB::table('services')->insert([
            'id' => 1,
            'service_provider_id' => 1,
            'service_provider_service_id' => 501,
            'name' => 'Layanan Uji',
            'description' => null,
            'type' => 'primary',
            'min' => 10,
            'max' => 100,
            'original_price' => 900,
            'price' => 1000,
            'profit' => 100,
            'is_auto_update_api' => 1,
            'is_auto_update_price' => 0,
            'is_manual_profit' => 0,
            'is_refill_support' => 0,
            'is_cancel_support' => 0,
            'status' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('service_provider_services')->insert([
            'service_provider_id' => 1,
            'service_provider_service_id' => 501,
            'description' => 'Deskripsi ReliableSMM',
            'type' => 'custom_comments',
            'min' => 20,
            'max' => 200,
            'original_price' => 800,
            'price' => 900,
            'profit' => 100,
            'is_refill_support' => 1,
            'is_cancel_support' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        (new SyncServicesFromProviderJob(1))->handle();

        $service = DB::table('services')->where('id', 1)->first();

        $this->assertSame('Deskripsi ReliableSMM', $service->description);
        $this->assertEquals(20, $service->min);
        $this->assertEquals(200, $service->max);
        $this->assertSame('custom_comments', $service->type);
        $this->assertEquals(1, (int) $service->is_refill_support);
        $this->assertEquals(1, (int) $service->is_cancel_support);

        // Harga tidak boleh berubah karena auto-update harga & manual profit mati.
        $this->assertEquals(1000, $service->price);
        $this->assertEquals(100, $service->profit);
        $this->assertEquals(900, $service->original_price);

        $this->assertTrue(
            DB::table('service_updates')
                ->where('service_id', 1)
                ->where('content_key', 'services:updates.description.description-updated')
                ->exists()
        );
    }

    public function test_deskripsi_services_yang_sudah_terisi_tidak_ditimpa()
    {
        $now = now();

        DB::table('services')->insert([
            'id' => 1,
            'service_provider_id' => 2,
            'service_provider_service_id' => 502,
            'name' => 'Layanan Uji',
            'description' => 'Deskripsi Lama',
            'type' => 'primary',
            'min' => 0,
            'max' => 0,
            'original_price' => 900,
            'price' => 1000,
            'profit' => 100,
            'is_auto_update_api' => 1,
            'is_auto_update_price' => 0,
            'is_manual_profit' => 0,
            'is_refill_support' => 0,
            'is_cancel_support' => 0,
            'status' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('service_provider_services')->insert([
            'service_provider_id' => 2,
            'service_provider_service_id' => 502,
            'description' => 'Deskripsi Baru',
            'type' => null,
            'min' => 0,
            'max' => 0,
            'original_price' => 800,
            'price' => 900,
            'profit' => 100,
            'is_refill_support' => null,
            'is_cancel_support' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        (new SyncServicesFromProviderJob(2))->handle();

        $service = DB::table('services')->where('id', 1)->first();

        $this->assertSame('Deskripsi Lama', $service->description);
    }

    public function test_harga_tetap_diperbarui_saat_auto_update_price_aktif()
    {
        $now = now();

        DB::table('services')->insert([
            'id' => 1,
            'service_provider_id' => 3,
            'service_provider_service_id' => 503,
            'name' => 'Layanan Uji',
            'description' => null,
            'type' => 'primary',
            'min' => 0,
            'max' => 0,
            'original_price' => 900,
            'price' => 1000,
            'profit' => 100,
            'is_auto_update_api' => 1,
            'is_auto_update_price' => 1,
            'is_manual_profit' => 0,
            'is_refill_support' => 0,
            'is_cancel_support' => 0,
            'status' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('service_provider_services')->insert([
            'service_provider_id' => 3,
            'service_provider_service_id' => 503,
            'description' => 'Baru',
            'type' => null,
            'min' => 0,
            'max' => 0,
            'original_price' => 800,
            'price' => 900,
            'profit' => 100,
            'is_refill_support' => null,
            'is_cancel_support' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        (new SyncServicesFromProviderJob(3))->handle();

        $service = DB::table('services')->where('id', 1)->first();

        $this->assertEquals(900, $service->price);
        $this->assertEquals(100, $service->profit);
        $this->assertEquals(800, $service->original_price);
        $this->assertSame('Baru', $service->description);

        $this->assertTrue(
            DB::table('service_updates')
                ->where('service_id', 1)
                ->where('content_key', 'services:updates.description.price-decreased')
                ->exists()
        );
    }

    public function test_manual_profit_aktif_memakai_profit_services()
    {
        $now = now();

        DB::table('services')->insert([
            'id' => 1,
            'service_provider_id' => 4,
            'service_provider_service_id' => 504,
            'name' => 'Layanan Uji',
            'description' => null,
            'type' => 'primary',
            'min' => 0,
            'max' => 0,
            'original_price' => 900,
            'price' => 1050,
            'profit' => 150,
            'is_auto_update_api' => 1,
            'is_auto_update_price' => 0,
            'is_manual_profit' => 1,
            'is_refill_support' => 0,
            'is_cancel_support' => 0,
            'status' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('service_provider_services')->insert([
            'service_provider_id' => 4,
            'service_provider_service_id' => 504,
            'description' => null,
            'type' => null,
            'min' => 0,
            'max' => 0,
            'original_price' => 800,
            'price' => 900,
            'profit' => 100,
            'is_refill_support' => null,
            'is_cancel_support' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        (new SyncServicesFromProviderJob(4))->handle();

        $service = DB::table('services')->where('id', 1)->first();

        $this->assertEquals(950, $service->price);
        $this->assertEquals(150, $service->profit);
        $this->assertEquals(800, $service->original_price);
    }
}
