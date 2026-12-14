<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Pasang konfigurasi deskripsi LOTP (thelordofthepanels.com) berdasarkan host endpoint.
     *
     * Target ditentukan dari konfigurasi tersimpan (host-based, bukan
     * service_provider_id hardcode seperti pola lama): semua baris
     * service_provider_configurations dibaca, services_configuration di-decode,
     * dan hanya baris yang host dari `endpoint`-nya adalah
     * thelordofthepanels.com yang disentuh. Host dicek case-insensitive dan
     * endpoint tanpa skema (mis. "thelordofthepanels.com/api/v2") ditangani
     * via fallback parse "//...". Key config lain dipertahankan apa adanya.
     *
     * Endpoint-only (tanpa blok descriptions_scrape): halaman
     * https://thelordofthepanels.com/services bersifat publik, tetapi
     * HTML-nya tidak memuat teks deskripsi inline (hanya tombol
     * <button data-description-id="{id}">View</button>), sehingga scrape
     * tidak berguna untuk provider ini — sama seperti preseden SC,
     * deskripsi hanya tersedia lewat endpoint JSON per-layanan:
     *     GET https://thelordofthepanels.com/services/get-service-description/{id}
     * dengan header X-Requested-With: XMLHttpRequest. Payload terverifikasi
     * hari ini (probing langsung, 3 ID: 11752, 14962, 4733 — semua HTTP 200
     * JSON non-kosong): {"description":"...","create_order":true} tanpa
     * login/API key/cookie.
     *
     * max_requests sengaja 150 (bukan 300): mengikuti preseden SC,
     * FetchProviderServicesJob memakai timeout 120 detik, jadi beri margin
     * aman dari batas tersebut. Fill per siklus dibatasi 150 request;
     * siklus berikutnya melanjutkan dari layanan yang masih kosong.
     *
     * Blok descriptions_endpoint ditulis apa adanya (nama key harus persis,
     * kontrak dengan ProviderServicesFetcher::fillFromPerServiceEndpoint()).
     * Idempoten: bila blok yang ada sudah sama persis (dibandingkan via
     * ksort), tidak ada penulisan. Bila tidak ada provider yang cocok,
     * migration sukses tanpa mengubah data apa pun.
     */
    public function up(): void
    {
        // Sengaja tanpa blok descriptions_scrape: halaman services provider
        // tidak memuat deskripsi inline, jadi hanya endpoint per-layanan.
        $endpoint = [
            'enabled'           => true,
            'url_template'      => 'https://thelordofthepanels.com/services/get-service-description/{id}',
            'description_field' => 'description',
            'timeout'           => 15,
            'concurrency'       => 20,
            // 150 (bukan generik 300): FetchProviderServicesJob timeout 120
            // detik — beri margin aman; fill per siklus dibatasi, siklus
            // berikutnya melanjutkan dari yang masih kosong.
            'max_requests'      => 150,
        ];

        foreach ($this->matchingConfigurations() as [$serviceProviderId, $config]) {
            if ($this->blocksEqual($config['descriptions_endpoint'] ?? null, $endpoint)) {
                continue;
            }

            $config['descriptions_endpoint'] = $endpoint;

            $this->persist($serviceProviderId, $config);
        }
    }

    public function down(): void
    {
        foreach ($this->matchingConfigurations() as [$serviceProviderId, $config]) {
            if (!isset($config['descriptions_endpoint'])) {
                continue;
            }

            unset($config['descriptions_endpoint']);

            $this->persist($serviceProviderId, $config);
        }
    }

    /**
     * Semua [service_provider_id, services_configuration] yang endpoint-nya
     * berada di host thelordofthepanels.com.
     *
     * @return array<int, array{0: int, 1: array}>
     */
    protected function matchingConfigurations(): array
    {
        $matches = [];

        $rows = DB::table('service_provider_configurations')->get();

        foreach ($rows as $row) {
            $config = $this->decodeConfig($row->services_configuration ?? null);

            if ($config === null || !$this->isLordofthepanelsHost($config)) {
                continue;
            }

            $matches[] = [(int) $row->service_provider_id, $config];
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

    protected function isLordofthepanelsHost(array $config): bool
    {
        $endpoint = $config['endpoint'] ?? null;

        if (!is_string($endpoint) || $endpoint === '') {
            return false;
        }

        $host = parse_url($endpoint, PHP_URL_HOST);

        // Endpoint tanpa skema (mis. "thelordofthepanels.com/api/v2") tidak
        // menghasilkan host dari parse_url(); ulangi dengan awalan
        // protokol relatif.
        if (!is_string($host) || $host === '') {
            $host = parse_url('//' . ltrim($endpoint, '/'), PHP_URL_HOST);
        }

        return is_string($host) && strtolower($host) === 'thelordofthepanels.com';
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

    protected function persist(int $serviceProviderId, array $config): void
    {
        DB::table('service_provider_configurations')
            ->where('service_provider_id', $serviceProviderId)
            ->update([
                'services_configuration' => json_encode(
                    $config,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                ),
            ]);
    }
};
