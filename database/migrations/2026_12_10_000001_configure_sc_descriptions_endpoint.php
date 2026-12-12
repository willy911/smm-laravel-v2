<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Aktifkan sumber deskripsi "mode endpoint" untuk provider id 16 (SC / smmcost.com).
     *
     * Panel SC bukan Perfect-Panel yang menyertakan deskripsi inline di respons
     * daftar layanan, sehingga mode html (scrape markup halaman services) tidak
     * bisa dipakai: deskripsi hanya tersedia lewat endpoint JSON per-layanan
     *     GET https://smmcost.com/services/get-service-description/{id}
     * Endpoint ini mewajibkan header X-Requested-With: XMLHttpRequest (tanpa
     * header tersebut sistem membalas HTTP 400) dan mengembalikan payload
     * {"description": "...", "create_order": true} dengan description bisa null.
     * Endpoint sudah diverifikasi bekerja: id 10794 -> 402 karakter, id 10793 ->
     * 404 karakter.
     *
     * max_requests sengaja dibatasi 150 (bukan 300): FetchProviderServicesJob
     * memakai timeout 120 detik, sedangkan 150 request terukur ~61 detik (aman)
     * dan 300 request ~116 detik (hanya menyisakan 4 detik dari batas).
     *
     * Blok descriptions_endpoint ditulis apa adanya (nama key harus persis,
     * kontrak dengan ProviderServicesFetcher::fillFromPerServiceEndpoint()).
     * Provider lain tidak disentuh. Idempoten: bila nilainya sudah sama persis,
     * tidak ada penulisan.
     */
    public function up(): void
    {
        $this->enableDescriptionsEndpoint(16, [
            'enabled'           => true,
            'url_template'      => 'https://smmcost.com/services/get-service-description/{id}',
            'description_field' => 'description',
            'max_requests'      => 150,
            'concurrency'       => 20,
            'timeout'           => 15,
        ]);
    }

    public function down(): void
    {
        $this->disableDescriptionsEndpoint(16);
    }

    /**
     * Tambahkan blok descriptions_endpoint untuk provider (bila belum sama).
     */
    protected function enableDescriptionsEndpoint(int $serviceProviderId, array $endpoint): void
    {
        $config = $this->readConfig($serviceProviderId);

        if ($config === null) {
            return;
        }

        $existing = $config['descriptions_endpoint'] ?? null;

        // Bandingkan sebagai array asosiatif, bukan string JSON mentah, agar
        // urutan key tidak memengaruhi keputusan idempoten. Blok ini datar
        // (semua nilai skalar) sehingga ksort satu level sudah cukup.
        if (is_array($existing)) {
            $sortedExisting = $existing;
            $sortedExpected = $endpoint;
            ksort($sortedExisting);
            ksort($sortedExpected);

            if ($sortedExisting === $sortedExpected) {
                return;
            }
        }

        $config['descriptions_endpoint'] = $endpoint;

        $this->persist($serviceProviderId, $config);
    }

    /**
     * Hapus blok descriptions_endpoint (key lain pada config tetap utuh).
     */
    protected function disableDescriptionsEndpoint(int $serviceProviderId): void
    {
        $config = $this->readConfig($serviceProviderId);

        if ($config === null || !isset($config['descriptions_endpoint'])) {
            return;
        }

        unset($config['descriptions_endpoint']);

        $this->persist($serviceProviderId, $config);
    }

    protected function readConfig(int $serviceProviderId): ?array
    {
        $row = DB::table('service_provider_configurations')
            ->where('service_provider_id', $serviceProviderId)
            ->first();

        if (!$row) {
            return null;
        }

        $config = json_decode($row->services_configuration, true);

        return is_array($config) ? $config : null;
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
