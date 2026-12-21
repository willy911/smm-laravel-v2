<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Pasang konfigurasi deskripsi ReliableSMM (reliablesmm.com) berdasarkan host endpoint.
     *
     * Target ditentukan dari konfigurasi tersimpan (host-based, bukan
     * service_provider_id hardcode): semua baris service_provider_configurations
     * dibaca, services_configuration di-decode, dan hanya baris yang host dari
     * `endpoint`-nya adalah reliablesmm.com atau www.reliablesmm.com yang
     * disentuh. Host dicek case-insensitive dan endpoint tanpa skema
     * (mis. "reliablesmm.com/api/v2") ditangani via fallback parse "//...".
     * Pencocokan host sengaja eksak (bukan str_contains/suffix longgar) agar
     * "notreliablesmm.com", "reliablesmm.com.evil.test", dan
     * "sub.reliablesmm.com" tidak ikut tersentuh. Key config lain dipertahankan
     * apa adanya. Update dilakukan per `id` baris (bukan service_provider_id)
     * agar baris lain dengan service_provider_id sama tidak ikut tertimpa.
     *
     * Endpoint-only (tanpa blok descriptions_scrape): ReliableSMM adalah panel
     * Perfect Panel di https://reliablesmm.com/api/v2. Halaman
     * https://reliablesmm.com/services (±4.554 layanan) bersifat publik, tetapi
     * HTML-nya tidak memuat teks deskripsi inline — hanya tombol
     * <button data-description-id="{id}">View</button>), sehingga scrape tidak
     * berguna untuk provider ini. Deskripsi hanya tersedia lewat endpoint JSON
     * per-layanan:
     *     GET https://reliablesmm.com/services/get-service-description/{id}
     * dengan header X-Requested-With: XMLHttpRequest. Endpoint sudah
     * diverifikasi live (probing langsung): id 8681 -> HTTP 200
     * {"description":"...","create_order":true}; id yang tidak ada -> HTTP 404.
     *
     * max_requests sengaja 150 (bukan 300): FetchProviderServicesJob memakai
     * timeout 120 detik, jadi 150 request per siklus memberi margin aman dari
     * batas tersebut. Fill per siklus dibatasi 150 request; siklus berikutnya
     * melanjutkan layanan yang deskripsinya masih kosong.
     *
     * Blok descriptions_endpoint ditulis apa adanya (nama key harus persis,
     * kontrak dengan ProviderServicesFetcher::fillFromPerServiceEndpoint()).
     * Idempoten: bila blok yang ada sudah sama persis (dibandingkan via ksort
     * lalu ===), tidak ada penulisan. Bila tidak ada provider yang cocok,
     * migration sukses tanpa mengubah data apa pun. down() hanya menghapus key
     * descriptions_endpoint pada baris yang host-nya cocok; key lain utuh.
     *
     * Catatan: migration ini hanya berlaku untuk provider yang sudah ada di DB
     * saat migrate dijalankan. Provider yang ditambahkan belakangan tetap
     * tercover oleh deteksi generik endpoint deskripsi standar platform di
     * ProviderServicesFetcher (buildPerfectPanelDescriptionUrlTemplate /
     * detectPerfectPanelDescriptionEndpoint).
     */
    public function up(): void
    {
        // Sengaja tanpa blok descriptions_scrape: halaman services provider
        // tidak memuat deskripsi inline, jadi hanya endpoint per-layanan.
        $endpoint = [
            'enabled'           => true,
            'url_template'      => 'https://reliablesmm.com/services/get-service-description/{id}',
            'description_field' => 'description',
            'timeout'           => 15,
            'concurrency'       => 20,
            // 150 (bukan generik 300): FetchProviderServicesJob timeout 120
            // detik — beri margin aman; fill per siklus dibatasi, siklus
            // berikutnya melanjutkan dari yang masih kosong.
            'max_requests'      => 150,
        ];

        foreach ($this->matchingConfigurations() as [$rowId, $config]) {
            if ($this->blocksEqual($config['descriptions_endpoint'] ?? null, $endpoint)) {
                continue;
            }

            $config['descriptions_endpoint'] = $endpoint;

            $this->persist($rowId, $config);
        }
    }

    public function down(): void
    {
        foreach ($this->matchingConfigurations() as [$rowId, $config]) {
            if (!array_key_exists('descriptions_endpoint', $config)) {
                continue;
            }

            unset($config['descriptions_endpoint']);

            $this->persist($rowId, $config);
        }
    }

    /**
     * Semua [id_baris, services_configuration] yang endpoint-nya berada di
     * host reliablesmm.com / www.reliablesmm.com.
     *
     * @return array<int, array{0: int, 1: array}>
     */
    protected function matchingConfigurations(): array
    {
        $matches = [];

        $rows = DB::table('service_provider_configurations')->get();

        foreach ($rows as $row) {
            $config = $this->decodeConfig($row->services_configuration ?? null);

            if ($config === null || !$this->isReliablesmmHost($config)) {
                continue;
            }

            $matches[] = [(int) $row->id, $config];
        }

        return $matches;
    }

    protected function decodeConfig(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }

        if (is_object($raw)) {
            $raw = json_encode($raw);
        }

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $config = json_decode($raw, true);

        return is_array($config) ? $config : null;
    }

    protected function isReliablesmmHost(array $config): bool
    {
        $endpoint = $config['endpoint'] ?? null;

        if (!is_string($endpoint) || $endpoint === '') {
            return false;
        }

        $host = parse_url($endpoint, PHP_URL_HOST);

        // Endpoint tanpa skema (mis. "reliablesmm.com/api/v2") tidak
        // menghasilkan host dari parse_url(); ulangi dengan awalan
        // protokol relatif.
        if (!is_string($host) || $host === '') {
            $host = parse_url('//' . ltrim($endpoint, '/'), PHP_URL_HOST);
        }

        if (!is_string($host) || $host === '') {
            return false;
        }

        // Eksak (bukan str_contains / suffix longgar): hanya dua host ini.
        return in_array(strtolower($host), ['reliablesmm.com', 'www.reliablesmm.com'], true);
    }

    /**
     * Bandingkan blok konfigurasi datar sebagai array asosiatif, bukan string
     * JSON mentah, agar urutan key tidak memengaruhi keputusan idempoten.
     */
    protected function blocksEqual(mixed $existing, array $expected): bool
    {
        if (!is_array($existing)) {
            return false;
        }

        $sortedExisting = $existing;
        $sortedExpected = $expected;
        ksort($sortedExisting);
        ksort($sortedExpected);

        return $sortedExisting === $sortedExpected;
    }

    protected function persist(int $rowId, array $config): void
    {
        DB::table('service_provider_configurations')
            ->where('id', $rowId)
            ->update([
                'services_configuration' => json_encode(
                    $config,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                ),
            ]);
    }
};
