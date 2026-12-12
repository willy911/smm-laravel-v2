<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Pasang konfigurasi deskripsi GOD (godofpanel.com) berdasarkan host endpoint.
     *
     * Migration lama untuk GOP pernah menargetkan provider secara hardcode,
     * sehingga setelah database dibuat ulang provider GOD yang endpoint-nya
     * berada di host godofpanel.com tidak lagi menerima blok deskripsi.
     * Akibatnya ProviderServicesFetcher::resolveDescriptions() berhenti pada
     * jalur scrape/endpoint (keduanya tidak aktif) dan Fetch Single tidak
     * mengisi deskripsi.
     *
     * Target ditentukan dari konfigurasi tersimpan: semua baris
     * service_provider_configurations dibaca, services_configuration di-decode,
     * dan hanya baris yang host dari `endpoint`-nya adalah godofpanel.com yang
     * disentuh. Key lama selain dua blok deskripsi dipertahankan apa adanya.
     * Idempoten: bila kedua blok sudah sama persis, tidak ada penulisan.
     * Bila tidak ada provider yang cocok, migration sukses tanpa mengubah data.
     */
    public function up(): void
    {
        $scrape = [
            'enabled'           => true,
            'url'               => 'https://godofpanel.com/services',
            'data_key'          => 'SERVICES_DATA',
            'id_field'          => 'id',
            'description_field' => 'description',
        ];

        $endpoint = [
            'enabled'           => true,
            'url_template'      => 'https://godofpanel.com/services/get-service-description/{id}',
            'description_field' => 'description',
            'timeout'           => 15,
            'concurrency'       => 20,
            'max_requests'      => 300,
        ];

        foreach ($this->matchingConfigurations() as [$serviceProviderId, $config]) {
            if ($this->blocksEqual($config['descriptions_scrape'] ?? null, $scrape)
                && $this->blocksEqual($config['descriptions_endpoint'] ?? null, $endpoint)
            ) {
                continue;
            }

            $config['descriptions_scrape'] = $scrape;
            $config['descriptions_endpoint'] = $endpoint;

            $this->persist($serviceProviderId, $config);
        }
    }

    public function down(): void
    {
        foreach ($this->matchingConfigurations() as [$serviceProviderId, $config]) {
            if (!isset($config['descriptions_scrape']) && !isset($config['descriptions_endpoint'])) {
                continue;
            }

            unset($config['descriptions_scrape'], $config['descriptions_endpoint']);

            $this->persist($serviceProviderId, $config);
        }
    }

    /**
     * Semua [service_provider_id, services_configuration] yang endpoint-nya
     * berada di host godofpanel.com.
     *
     * @return array<int, array{0: int, 1: array}>
     */
    protected function matchingConfigurations(): array
    {
        $matches = [];

        $rows = DB::table('service_provider_configurations')->get();

        foreach ($rows as $row) {
            $config = $this->decodeConfig($row->services_configuration ?? null);

            if ($config === null || !$this->isGodOfPanelHost($config)) {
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

    protected function isGodOfPanelHost(array $config): bool
    {
        $endpoint = $config['endpoint'] ?? null;

        if (!is_string($endpoint) || $endpoint === '') {
            return false;
        }

        $host = parse_url($endpoint, PHP_URL_HOST);

        // Endpoint tanpa skema (mis. "godofpanel.com/api/v2") tidak menghasilkan
        // host dari parse_url(); ulangi dengan awalan protokol relatif.
        if (!is_string($host) || $host === '') {
            $host = parse_url('//' . ltrim($endpoint, '/'), PHP_URL_HOST);
        }

        return is_string($host) && strtolower($host) === 'godofpanel.com';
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
