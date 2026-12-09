<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Aktifkan sumber deskripsi "mode html" untuk provider id 15 (SL / smmlive.com).
     *
     * Panel SL tidak menyediakan deskripsi lewat API maupun endpoint JSON
     * per-layanan, sehingga deskripsi diambil dari markup halaman services:
     * setiap layanan dirender sebagai
     * <span id="serviceDesc{id}" class="d-none">{desc}</span>.
     *
     * Blok descriptions_scrape ditulis apa adanya (key harus persis, kontrak
     * dengan ProviderServicesFetcher). Provider lain tidak disentuh. Idempoten:
     * bila nilainya sudah sama persis, tidak ada penulisan.
     */
    public function up(): void
    {
        $this->enableDescriptionsScrape(15, [
            'enabled'             => true,
            'mode'                => 'html',
            'url'                 => 'https://smmlive.com/services',
            'description_pattern' => '<span id="serviceDesc{id}" class="d-none">{desc}</span>',
            'id_pattern'          => '\\d+',
        ]);
    }

    public function down(): void
    {
        $this->disableDescriptionsScrape(15);
    }

    /**
     * Tambahkan blok descriptions_scrape untuk provider (bila belum sama).
     */
    protected function enableDescriptionsScrape(int $serviceProviderId, array $scrape): void
    {
        $config = $this->readConfig($serviceProviderId);

        if ($config === null) {
            return;
        }

        if (($config['descriptions_scrape'] ?? null) === $scrape) {
            return;
        }

        $config['descriptions_scrape'] = $scrape;

        $this->persist($serviceProviderId, $config);
    }

    /**
     * Hapus blok descriptions_scrape (key lain pada config tetap utuh).
     */
    protected function disableDescriptionsScrape(int $serviceProviderId): void
    {
        $config = $this->readConfig($serviceProviderId);

        if ($config === null || !isset($config['descriptions_scrape'])) {
            return;
        }

        unset($config['descriptions_scrape']);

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
