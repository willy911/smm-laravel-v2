<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReliableSmmDescriptionsMigrationTest extends TestCase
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
        // disentuh migration deskripsi ReliableSMM secara manual.
        Schema::create('service_provider_configurations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('service_provider_id');
            $table->json('services_configuration')->nullable();
            $table->timestamps();
        });
    }

    protected function seedRow(int $serviceProviderId, ?string $rawServicesConfiguration): int
    {
        return (int) DB::table('service_provider_configurations')->insertGetId([
            'service_provider_id' => $serviceProviderId,
            'services_configuration' => $rawServicesConfiguration,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function seedConfig(int $serviceProviderId, array $config): int
    {
        return $this->seedRow(
            $serviceProviderId,
            json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
    }

    protected function raw(int $rowId): ?string
    {
        $value = DB::table('service_provider_configurations')
            ->where('id', $rowId)
            ->value('services_configuration');

        return $value === null ? null : (string) $value;
    }

    protected function decoded(int $rowId): array
    {
        return json_decode((string) $this->raw($rowId), true);
    }

    protected function runUp(): void
    {
        $migration = require database_path('migrations/2026_12_16_000001_configure_reliablesmm_descriptions.php');
        $migration->up();
    }

    protected function runDown(): void
    {
        $migration = require database_path('migrations/2026_12_16_000001_configure_reliablesmm_descriptions.php');
        $migration->down();
    }

    protected function baseConfig(string $endpoint): array
    {
        return [
            'endpoint' => $endpoint,
            'method' => 'POST',
            'params' => [
                ['key' => 'key', 'type' => 'custom', 'value' => 'secret-key'],
                ['key' => 'action', 'type' => 'custom', 'value' => 'services'],
            ],
            'parse_response' => [
                'looping' => 'data',
                'id' => 'service',
                'price' => 'rate',
                'min' => 'min',
                'max' => 'max',
                'description' => 'desc',
            ],
            'profit_configs' => [
                'type' => 'percentage',
                'value' => 10,
            ],
        ];
    }

    protected function expectedEndpoint(): array
    {
        return [
            'enabled' => true,
            'url_template' => 'https://reliablesmm.com/services/get-service-description/{id}',
            'description_field' => 'description',
            'timeout' => 15,
            'concurrency' => 20,
            'max_requests' => 150,
        ];
    }

    public function test_up_memasang_blok_descriptions_endpoint_dan_mempertahankan_key_lain(): void
    {
        $original = $this->baseConfig('https://reliablesmm.com/api/v2');
        $rowId = $this->seedConfig(1, $original);

        $this->runUp();

        $raw = $this->raw($rowId);
        $config = $this->decoded($rowId);

        $this->assertSame($this->expectedEndpoint(), $config['descriptions_endpoint']);
        $this->assertSame($original['endpoint'], $config['endpoint']);
        $this->assertSame($original['method'], $config['method']);
        $this->assertSame($original['params'], $config['params']);
        $this->assertSame($original['parse_response'], $config['parse_response']);
        $this->assertSame($original['profit_configs'], $config['profit_configs']);
        $this->assertCount(count($original) + 1, $config);
        $this->assertStringContainsString(
            '"url_template":"https://reliablesmm.com/services/get-service-description/{id}"',
            $raw
        );
    }

    public function test_host_match_menerima_case_insensitive_tanpa_skema_dan_www(): void
    {
        $endpoints = [
            'https://RELIABLESMM.com/api/v2',
            'reliablesmm.com/api/v2',
            'https://www.reliablesmm.com/api/v2',
        ];

        $rowIds = [];

        foreach ($endpoints as $index => $endpoint) {
            $rowIds[] = $this->seedConfig($index + 1, $this->baseConfig($endpoint));
        }

        $this->runUp();

        foreach ($rowIds as $rowId) {
            $config = $this->decoded($rowId);
            $this->assertSame($this->expectedEndpoint(), $config['descriptions_endpoint']);
        }
    }

    public function test_host_non_match_dan_config_tidak_valid_tidak_disentuh(): void
    {
        $nonMatchingEndpoints = [
            'https://godofpanel.com/api/v2',
            'https://notreliablesmm.com/api/v2',
            'https://reliablesmm.com.evil.test/api/v2',
            'https://sub.reliablesmm.com/api/v2',
            '',
        ];

        $rawBefore = [];
        $providerId = 1;

        foreach ($nonMatchingEndpoints as $endpoint) {
            $rowId = $this->seedConfig($providerId++, $this->baseConfig($endpoint));
            $rawBefore[$rowId] = $this->raw($rowId);
        }

        // Config valid tanpa key endpoint dan endpoint yang bukan string.
        $rowId = $this->seedConfig($providerId++, ['method' => 'POST', 'parse_response' => ['id' => 'service']]);
        $rawBefore[$rowId] = $this->raw($rowId);

        $rowId = $this->seedConfig($providerId++, ['endpoint' => ['https://reliablesmm.com/api/v2']]);
        $rawBefore[$rowId] = $this->raw($rowId);

        // services_configuration NULL.
        $rowId = $this->seedRow($providerId++, null);
        $rawBefore[$rowId] = $this->raw($rowId);

        // JSON invalid / bukan object.
        $rowId = $this->seedRow($providerId++, '{invalid-json');
        $rawBefore[$rowId] = $this->raw($rowId);

        $rowId = $this->seedRow($providerId++, '"hanya-string"');
        $rawBefore[$rowId] = $this->raw($rowId);

        $rowId = $this->seedRow($providerId++, 'null');
        $rawBefore[$rowId] = $this->raw($rowId);

        $this->runUp();

        foreach ($rawBefore as $rowId => $raw) {
            $this->assertSame($raw, $this->raw($rowId), "Baris {$rowId} tidak boleh berubah oleh up()");
        }

        $this->runDown();

        foreach ($rawBefore as $rowId => $raw) {
            $this->assertSame($raw, $this->raw($rowId), "Baris {$rowId} tidak boleh berubah oleh down()");
        }
    }

    public function test_idempoten_up_dua_kali_dan_blok_urutan_key_berbeda_tidak_ditulis_ulang(): void
    {
        $rowId = $this->seedConfig(1, $this->baseConfig('https://reliablesmm.com/api/v2'));

        $this->runUp();
        $afterFirstUp = $this->raw($rowId);

        $this->runUp();
        $this->assertSame($afterFirstUp, $this->raw($rowId));

        // Blok sudah ada dengan urutan key berbeda, nilai sama -> tidak ditulis ulang.
        $shuffledEndpoint = [
            'max_requests' => 150,
            'timeout' => 15,
            'description_field' => 'description',
            'concurrency' => 20,
            'url_template' => 'https://reliablesmm.com/services/get-service-description/{id}',
            'enabled' => true,
        ];
        $config = $this->baseConfig('https://reliablesmm.com/api/v2');
        $config['descriptions_endpoint'] = $shuffledEndpoint;
        $shuffledRowId = $this->seedConfig(2, $config);
        $rawBefore = $this->raw($shuffledRowId);

        $this->runUp();
        $this->assertSame($rawBefore, $this->raw($shuffledRowId));
        $this->assertSame($shuffledEndpoint, $this->decoded($shuffledRowId)['descriptions_endpoint']);

        // Blok ada tetapi nilai berbeda (max_requests 300) -> diperbarui.
        $config = $this->baseConfig('https://reliablesmm.com/api/v2');
        $config['descriptions_endpoint'] = array_merge($shuffledEndpoint, ['max_requests' => 300]);
        $staleRowId = $this->seedConfig(3, $config);

        $this->runUp();
        $this->assertSame($this->expectedEndpoint(), $this->decoded($staleRowId)['descriptions_endpoint']);
    }

    public function test_down_hanya_menghapus_descriptions_endpoint_dan_up_lagi_mengembalikan(): void
    {
        $original = $this->baseConfig('https://reliablesmm.com/api/v2');
        $matchingRowId = $this->seedConfig(1, $original);
        $originalNonMatch = $this->baseConfig('https://godofpanel.com/api/v2');
        $nonMatchRowId = $this->seedConfig(2, $originalNonMatch);
        $nullRowId = $this->seedRow(3, null);
        $invalidRowId = $this->seedRow(4, '{rusak');
        $nonMatchRawBefore = $this->raw($nonMatchRowId);

        $this->runUp();

        $this->assertSame($this->expectedEndpoint(), $this->decoded($matchingRowId)['descriptions_endpoint']);
        $this->assertSame($nonMatchRawBefore, $this->raw($nonMatchRowId));

        $this->runDown();

        $afterDown = $this->decoded($matchingRowId);
        $this->assertArrayNotHasKey('descriptions_endpoint', $afterDown);
        $this->assertSame($original, $afterDown);
        $this->assertSame($nonMatchRawBefore, $this->raw($nonMatchRowId));
        $this->assertNull($this->raw($nullRowId));
        $this->assertSame('{rusak', $this->raw($invalidRowId));

        // down() dua kali aman: tidak ada penulisan ulang.
        $rawAfterFirstDown = $this->raw($matchingRowId);
        $this->runDown();
        $this->assertSame($rawAfterFirstDown, $this->raw($matchingRowId));

        // up() lagi mengembalikan blok, key lain tetap utuh.
        $this->runUp();
        $afterUpAgain = $this->decoded($matchingRowId);
        $this->assertSame($this->expectedEndpoint(), $afterUpAgain['descriptions_endpoint']);
        $this->assertSame($original, array_diff_key($afterUpAgain, ['descriptions_endpoint' => true]));
    }

    public function test_descriptions_scrape_yang_sudah_ada_dipertahankan_saat_up_dan_down(): void
    {
        $original = $this->baseConfig('https://reliablesmm.com/api/v2');
        $original['descriptions_scrape'] = [
            'enabled' => true,
            'url' => 'https://reliablesmm.com/services',
            'mode' => 'json',
            'data_key' => 'services',
            'id_field' => 'service',
            'description_field' => 'desc',
        ];
        $rowId = $this->seedConfig(1, $original);

        $this->runUp();

        $afterUp = $this->decoded($rowId);
        $this->assertSame($original['descriptions_scrape'], $afterUp['descriptions_scrape']);
        $this->assertSame($this->expectedEndpoint(), $afterUp['descriptions_endpoint']);
        $this->assertSame($original['endpoint'], $afterUp['endpoint']);

        $this->runDown();

        $afterDown = $this->decoded($rowId);
        $this->assertArrayNotHasKey('descriptions_endpoint', $afterDown);
        $this->assertSame($original, $afterDown);
        $this->assertSame($original['descriptions_scrape'], $afterDown['descriptions_scrape']);
    }

    public function test_update_per_id_baris_tidak_menimpa_baris_lain_dengan_service_provider_id_sama(): void
    {
        $matchRowId = $this->seedConfig(7, $this->baseConfig('https://reliablesmm.com/api/v2'));
        $otherRowId = $this->seedConfig(7, $this->baseConfig('https://godofpanel.com/api/v2'));
        $otherRawBefore = $this->raw($otherRowId);

        $this->runUp();

        $this->assertSame($this->expectedEndpoint(), $this->decoded($matchRowId)['descriptions_endpoint']);
        $this->assertSame($otherRawBefore, $this->raw($otherRowId));

        $this->runDown();

        $this->assertArrayNotHasKey('descriptions_endpoint', $this->decoded($matchRowId));
        $this->assertSame($otherRawBefore, $this->raw($otherRowId));
    }
}
