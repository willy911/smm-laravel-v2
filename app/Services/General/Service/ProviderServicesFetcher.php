<?php

namespace App\Services\General\Service;

use App\Enums\Service\Service as ServiceEnum;
use App\Models\Service\ServiceProvider;
use Illuminate\Support\Facades\Http;

/**
 * Sumber logika tunggal fetch + mapping layanan provider (dipakai cron
 * FetchProviderServicesJob dan tombol manual sync di admin/services).
 */
class ProviderServicesFetcher
{
    /**
     * Guard rekurensi: saat descriptionsForIds() jatuh ke API fallback (fetch()),
     * probe generik tidak boleh dijalankan ulang oleh fillMissingDescriptions()
     * di dalam fetch() tersebut — satu panggilan descriptionsForIds() paling
     * banyak satu probe deteksi.
     */
    protected bool $suppressGenericDescriptionProbe = false;

    /**
     * Fetch layanan dari API provider dan petahkan ke format internal.
     *
     * @return array{ok: bool, services: array[], error: ?string}
     */
    public function fetch(ServiceProvider $serviceProvider): array
    {
        $config = optional(
            $serviceProvider->serviceProviderConfiguration->services_configuration
        );

        $formData = collect($config->params)->mapWithKeys(function ($param) use ($serviceProvider) {
            if ($param->type === 'custom') {
                return [$param->key => $param->value];
            }
            if ($param->type === 'default_parameter') {
                return [
                    $param->key => collect($serviceProvider->default_parameters)
                        ->pluck('value', 'key')
                        ->get($param->key),
                ];
            }

            return [];
        })->toArray();

        $response = Http::asForm()
            ->withoutVerifying()
            ->timeout(120)
            ->send(
                $config->method,
                $config->endpoint,
                ['form_params' => $formData]
            );

        if (!$response->successful() || empty($response->body())) {
            return ['ok' => false, 'services' => [], 'error' => 'HTTP gagal'];
        }

        $rawServices = data_get(
            $response->object(),
            $config->parse_response->looping,
            []
        );

        if (!is_array($rawServices) || empty($rawServices)) {
            return ['ok' => false, 'services' => [], 'error' => 'Respons tidak berisi layanan'];
        }

        $rate = $serviceProvider->locale->usd_rate;
        $profitConfig = $config->profit_configs;

        $mappedServices = [];

        foreach ($rawServices as $service) {
            $serviceId = data_get($service, $config->parse_response->id);

            if (!$serviceId) {
                continue;
            }

            $basePrice = data_get($service, $config->parse_response->price) / $rate;

            $profit = $profitConfig->type === 'fixed'
                ? $profitConfig->value
                : ($profitConfig->value / 100) * $basePrice;

            $rawType = $config->parse_response->type
                ? data_get($service, $config->parse_response->type)
                : null;
            $rawRefill = $config->parse_response->is_refill_support
                ? data_get($service, $config->parse_response->is_refill_support)
                : null;
            $rawCancel = $config->parse_response->is_cancel_support
                ? data_get($service, $config->parse_response->is_cancel_support)
                : null;

            $mappedServices[] = [
                'service_provider_service_id' => $serviceId,
                'original_price' => $basePrice,
                'price' => $basePrice + $profit,
                'profit' => $profit,
                'min' => (int) data_get($service, $config->parse_response->min),
                'max' => (int) data_get($service, $config->parse_response->max),
                'description' => $config->parse_response->description
                    ? data_get($service, $config->parse_response->description)
                    : null,
                'type' => self::normalizeProviderType($rawType, $config->parse_text->type ?? null),
                'is_refill_support' => $rawRefill === null
                    ? null
                    : (filter_var($rawRefill, FILTER_VALIDATE_BOOLEAN) ? 1 : 0),
                'is_cancel_support' => $rawCancel === null
                    ? null
                    : (filter_var($rawCancel, FILTER_VALIDATE_BOOLEAN) ? 1 : 0),
            ];
        }

        if (empty($mappedServices)) {
            return ['ok' => false, 'services' => [], 'error' => 'Tidak ada layanan valid'];
        }

        // Deskripsi tambahan: bila API tidak menyediakan, coba ambil per-layanan.
        if (!empty($mappedServices) && collect($mappedServices)->contains(fn($s) => empty($s['description']))) {
            $this->fillMissingDescriptions($config, $mappedServices);
        }

        // Normalisasi semua deskripsi ke teks polos ber-newline (tag <br> dsb. dari
        // provider diubah jadi newline agar tidak tampil literal di UI).
        foreach ($mappedServices as $index => $mappedService) {
            if (!empty($mappedService['description'])) {
                $mappedServices[$index]['description'] = $this->normalizeDescription($mappedService['description']);
            }
        }

        return ['ok' => true, 'services' => $mappedServices, 'error' => null];
    }

    /**
     * Kurs konversi harga mentah provider -> kredit internal (USD-ekuivalen):
     * raw selalu dalam mata uang locale provider, jadi konversinya membagi
     * dengan usd_rate locale (kontrak yang sama dengan fetch()).
     */
    public static function resolveKurs(ServiceProvider $serviceProvider): float
    {
        $rate = (float) ($serviceProvider->locale?->usd_rate ?? 0);

        return $rate > 0 ? $rate : 1;
    }

    /**
     * Bangun template URL endpoint deskripsi per-layanan standar platform dari
     * base URL layanan provider (services_configuration.endpoint). MURNI STATIS
     * (tanpa DB/HTTP/model) agar bisa diuji tanpa boot Laravel.
     *
     * Hanya scheme + host (+ port) yang dipertahankan; path (mis. versi API),
     * query, fragment, dan userinfo dibuang. Bentuk tanpa skema yang diawali
     * host diperlakukan sebagai https. Path relatif murni, skema selain
     * http/https, host kosong, dan string sampah ditolak (null) — tanpa
     * mengasumsikan domain/provider tertentu.
     *
     * @return string|null `{scheme}://{host}[:{port}]/services/get-service-description/{id}` atau null bila tidak valid.
     */
    public static function buildPerfectPanelDescriptionUrlTemplate(?string $endpoint): ?string
    {
        if ($endpoint === null) {
            return null;
        }

        $endpoint = trim($endpoint);

        if ($endpoint === '' || preg_match('/\s/', $endpoint)) {
            return null;
        }

        // Path relatif murni (termasuk bentuk protocol-relative) tidak punya host.
        if (str_starts_with($endpoint, '/')) {
            return null;
        }

        $candidate = $endpoint;
        $hadScheme = false;

        if (preg_match('#^([a-zA-Z][a-zA-Z0-9+.-]*)://#', $endpoint, $matches)) {
            $hadScheme = true;

            if (!in_array(strtolower($matches[1]), ['http', 'https'], true)) {
                return null;
            }
        } elseif (str_contains($endpoint, '://')) {
            return null;
        } else {
            // Tanpa skema hanya bentuk host[:port][/...] yang diterima. Titik dua
            // yang bukan pemisah port berarti skema tanpa "//" dan ditolak.
            if (preg_match('~^[a-zA-Z][a-zA-Z0-9+.-]*:(?!\d+(?:[/?#]|$))~', $endpoint)) {
                return null;
            }

            $candidate = 'https://' . $endpoint;
        }

        $parts = parse_url($candidate);

        if ($parts === false || empty($parts['host']) || empty($parts['scheme'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $port = $parts['port'] ?? null;

        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        $host = trim($parts['host']);
        $hostForUrl = null;

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $ip = substr($host, 1, -1);

            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }

            $hostForUrl = '[' . strtolower($ip) . ']';
        } elseif (str_contains($host, ':')) {
            // parse_url dapat mengembalikan IPv6 tanpa kurung siku.
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }

            $hostForUrl = '[' . strtolower($host) . ']';
        } else {
            $host = strtolower(rtrim($host, '.'));

            if ($host === '') {
                return null;
            }

            $isIp = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
            $isLocalhost = $host === 'localhost';
            $validHostname = preg_match(
                '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/',
                $host
            ) === 1;

            // Quad numerik yang bukan IP valid (mis. oktet di luar rentang) ditolak.
            if (!$isIp && preg_match('/^[\d.]+$/', $host)) {
                return null;
            }

            if (!$isIp && !$validHostname) {
                return null;
            }

            // Bentuk tanpa skema wajib berupa host sungguhan: IP, localhost,
            // atau nama ber-titik — kata tunggal bukan host.
            if (!$hadScheme && !$isIp && !$isLocalhost && !str_contains($host, '.')) {
                return null;
            }

            $hostForUrl = $host;
        }

        $portPart = $port !== null ? ':' . $port : '';

        return $scheme . '://' . $hostForUrl . $portPart . '/services/get-service-description/{id}';
    }

    /**
     * Apakah konfigurasi layanan provider punya minimal satu sumber deskripsi
     * yang bisa dipakai: descriptions_scrape aktif, descriptions_endpoint aktif,
     * parse_response.description terisi, atau endpoint layanan bisa diturunkan
     * menjadi template generik Perfect Panel. MURNI STATIS (tanpa DB/HTTP/model).
     */
    public static function supportsDescriptionFetch(mixed $config): bool
    {
        if (!is_object($config)) {
            return false;
        }

        if (!empty($config->descriptions_scrape->enabled)
            || !empty($config->descriptions_endpoint->enabled)
            || !empty($config->parse_response->description)
        ) {
            return true;
        }

        $endpoint = $config->endpoint ?? null;

        return static::buildPerfectPanelDescriptionUrlTemplate(
            is_string($endpoint) ? $endpoint : (is_scalar($endpoint) ? (string) $endpoint : null)
        ) !== null;
    }

    /**
     * Payload endpoint deskripsi standar platform dianggap valid HANYA bila
     * berupa array dengan key `description` bernilai string (termasuk kosong)
     * atau null. MURNI STATIS (tanpa DB/HTTP/model).
     */
    public static function isPerfectPanelDescriptionPayload(mixed $payload): bool
    {
        return is_array($payload)
            && array_key_exists('description', $payload)
            && (is_string($payload['description']) || $payload['description'] === null);
    }

    /**
     * Normalisasi type mentah dari API provider menjadi kunci enum yang dikenal:
     * - Sudah kunci enum ("custom_comments") -> dipakai apa adanya.
     * - Label enum ("Custom Comments" — pola GOP) -> dipetakan balik ke kunci.
     * - Value config parse_text.type ({kunci: label}) yang cocok -> kuncinya.
     * - Kosong/tidak dikenal -> 'primary' (nilai tak dikenal tidak boleh masuk
     *   services.type — pola sama dengan normalizeType GetServicesController).
     */
    public static function normalizeProviderType(?string $rawType, ?object $parseTextType): string
    {
        $rawType = $rawType === null ? '' : trim(mb_strtolower($rawType));

        if ($rawType === '') {
            return 'primary';
        }

        // Sudah berupa kunci enum ("custom_comments").
        if (in_array($rawType, ServiceEnum::getValue('ARRAY_TYPE_KEYS'), true)) {
            return $rawType;
        }

        // Berupa label enum ("Custom Comments") -> petakan balik ke kunci.
        foreach (ServiceEnum::getValue('ARRAY_TYPE_LABELS') as $key => $label) {
            if (mb_strtolower($label) === $rawType) {
                return $key;
            }
        }

        // Cocok dengan value config parse_text.type ({kunci: label}).
        if ($parseTextType !== null) {
            foreach (get_object_vars($parseTextType) as $key => $label) {
                if (mb_strtolower((string) $label) === $rawType) {
                    return $key;
                }
            }
        }

        return 'primary';
    }

    /**
     * Ambil deskripsi untuk id layanan provider tertentu, urut prioritas sumber:
     * 1. Scrape bulk JSON inline halaman provider (config descriptions_scrape).
     * 2. Endpoint JSON per-layanan (config descriptions_endpoint) untuk id yang masih kosong.
     * 3. Deteksi generik endpoint deskripsi standar platform dari base URL
     *    services_configuration.endpoint — hanya bila endpoint eksplisit tidak
     *    diaktifkan: satu probe id kosong pertama, lalu batch id sisanya.
     * 4. API provider (fetch()) — hanya bila $allowApiFallback true, scrape &
     *    endpoint eksplisit tidak diaktifkan, deteksi generik tidak berhasil,
     *    dan parse_response.description terisi.
     *
     * @return array<int, string> map [service_provider_service_id => description] (hanya id di $serviceIds, deskripsi non-empty).
     */
    public function descriptionsForIds(ServiceProvider $serviceProvider, array $serviceIds, bool $allowApiFallback = true): array
    {
        $config = optional(
            $serviceProvider->serviceProviderConfiguration->services_configuration
        );

        $wanted = array_flip($serviceIds);
        $descriptions = [];
        $genericDetected = false;

        // 1) Scrape bulk JSON inline halaman provider.
        if (!empty($config->descriptions_scrape->enabled)) {
            try {
                $scraped = $this->scrapeDescriptions($config->descriptions_scrape);

                foreach ($scraped as $id => $description) {
                    if (isset($wanted[$id]) && is_string($description) && trim($description) !== '') {
                        $descriptions[$id] = $this->normalizeDescription($description);
                    }
                }
            } catch (\Throwable $e) {
                // Non-fatal: lanjut ke sumber berikutnya.
            }
        }

        // 2) Endpoint JSON per-layanan untuk id yang masih kosong.
        if (!empty($config->descriptions_endpoint->enabled)) {
            $missingIds = array_values(array_filter($serviceIds, function ($id) use ($descriptions) {
                return !isset($descriptions[$id]);
            }));

            if (!empty($missingIds)) {
                try {
                    $synthetic = array_map(
                        fn ($id) => ['service_provider_service_id' => $id, 'description' => null],
                        $missingIds
                    );

                    $this->fillFromPerServiceEndpoint($config->descriptions_endpoint, $synthetic);

                    foreach ($synthetic as $item) {
                        if (!empty($item['description'])
                            && isset($wanted[$item['service_provider_service_id']])
                        ) {
                            $descriptions[$item['service_provider_service_id']] = $this->normalizeDescription($item['description']);
                        }
                    }
                } catch (\Throwable $e) {
                    // Non-fatal.
                }
            }
        }

        // 3) Generik: endpoint deskripsi standar platform dari base URL layanan.
        // Hanya bila endpoint eksplisit tidak diaktifkan dan masih ada id kosong.
        // Deteksi maksimum satu probe per panggilan; semua kegagalan non-fatal.
        if (empty($config->descriptions_endpoint->enabled)) {
            $missingIds = array_values(array_filter($serviceIds, function ($id) use ($descriptions) {
                return !isset($descriptions[$id]);
            }));

            if (!empty($missingIds)) {
                try {
                    $detection = $this->detectPerfectPanelDescriptionEndpoint($config, $missingIds[0]);

                    if ($detection !== null) {
                        $genericDetected = true;
                        $probeId = $detection['probe_id'];
                        $probeDescription = $detection['probe_description'] ?? null;

                        if (is_string($probeDescription) && trim($probeDescription) !== '') {
                            $normalizedProbe = $this->normalizeDescription($probeDescription);

                            if ($normalizedProbe !== null && isset($wanted[$probeId])) {
                                $descriptions[$probeId] = $normalizedProbe;
                            }
                        }

                        // Id probe tidak di-request ulang dalam batch yang sama,
                        // baik deskripsinya terisi maupun kosong/null.
                        $batchIds = array_values(array_filter(
                            $missingIds,
                            fn ($id) => (string) $id !== (string) $probeId
                        ));

                        if (!empty($batchIds)) {
                            $synthetic = array_map(
                                fn ($id) => ['service_provider_service_id' => $id, 'description' => null],
                                $batchIds
                            );

                            $this->fillFromPerServiceEndpoint($detection['config'], $synthetic);

                            foreach ($synthetic as $item) {
                                if (empty($item['description'])
                                    || !isset($wanted[$item['service_provider_service_id']])
                                ) {
                                    continue;
                                }

                                $normalized = $this->normalizeDescription($item['description']);

                                if ($normalized !== null) {
                                    $descriptions[$item['service_provider_service_id']] = $normalized;
                                }
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    // Non-fatal: hasil parsial dari sumber sebelumnya tetap dipakai.
                }
            }
        }

        // 4) API provider (parse_response.description) — hanya bila diizinkan,
        // scrape & endpoint eksplisit tidak diaktifkan, deteksi generik gagal,
        // dan parse_response.description terisi.
        if ($allowApiFallback
            && empty($config->descriptions_scrape->enabled)
            && empty($config->descriptions_endpoint->enabled)
            && empty($genericDetected)
            && !empty($config->parse_response->description)
        ) {
            try {
                // fetch() memanggil fillMissingDescriptions(); cegah probe generik
                // kedua di jalur bersarang ini (maksimum satu probe per panggilan).
                $previousSuppress = $this->suppressGenericDescriptionProbe;
                $this->suppressGenericDescriptionProbe = true;

                try {
                    $result = $this->fetch($serviceProvider);
                } finally {
                    $this->suppressGenericDescriptionProbe = $previousSuppress;
                }

                if (!empty($result['ok']) && !empty($result['services'])) {
                    foreach ($result['services'] as $mapped) {
                        $id = $mapped['service_provider_service_id'];

                        if (isset($wanted[$id])
                            && isset($mapped['description'])
                            && is_string($mapped['description'])
                            && trim($mapped['description']) !== ''
                        ) {
                            $descriptions[$id] = $this->normalizeDescription($mapped['description']);
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Non-fatal.
            }
        }

        return $descriptions;
    }

    /**
     * Normalisasi + lengkapi deskripsi layanan provider dalam SATU tempat.
     *
     * Pintu tunggal ini dipakai semua jalur fetch admin (cron job, tombol sync,
     * preview/import) agar tidak ada lagi logika normalisasi yang diduplikasi dan
     * tidak perlu tombol "sync deskripsi" terpisah.
     *
     * Fallback API di descriptionsForIds() (memanggil ulang fetch()) SENGAJA
     * dilewati di sini lewat $allowApiFallback=false: pada titik ini data
     * layanan sudah didapat dari fetch(), jadi memanggilnya lagi hanya
     * membuang satu request HTTP tanpa hasil baru. Scrape, endpoint eksplisit,
     * dan deteksi generik endpoint standar dari base URL layanan tetap dicoba.
     *
     * @param  ServiceProvider $serviceProvider
     * @param  array<int|string, string|null> $rawDescriptions  map [service_provider_service_id => deskripsi mentah]
     * @return array<int|string, string>  map [id => deskripsi non-empty yang sudah dinormalisasi]
     */
    public function resolveDescriptions(ServiceProvider $serviceProvider, array $rawDescriptions): array
    {
        $config = optional(
            $serviceProvider->serviceProviderConfiguration->services_configuration
        );

        $resolved = [];
        $missing = [];

        foreach ($rawDescriptions as $id => $rawDescription) {
            $normalized = $this->normalizeDescription(
                is_string($rawDescription) ? $rawDescription : null
            );

            if ($normalized !== null) {
                $resolved[$id] = $normalized;
                continue;
            }

            // Kosong setelah normalisasi -> catat untuk dicoba dari sumber tambahan.
            $missing[] = $id;
        }

        // Sumber tambahan dicoba bila scrape/endpoint eksplisit aktif, atau
        // template generik bisa dibangun dari base URL layanan. descriptionsForIds()
        // dipanggil dengan $allowApiFallback=false agar tidak fetch ulang API
        // yang responsnya sudah ada di tangan.
        $endpointValue = $config->endpoint ?? null;
        $genericTemplate = static::buildPerfectPanelDescriptionUrlTemplate(
            is_string($endpointValue) ? $endpointValue : null
        );

        if (empty($missing)
            || (empty($config->descriptions_scrape->enabled)
                && empty($config->descriptions_endpoint->enabled)
                && $genericTemplate === null)
        ) {
            return $resolved;
        }

        try {
            $extra = $this->descriptionsForIds($serviceProvider, $missing, false);

            foreach ($extra as $id => $description) {
                // descriptionsForIds() sudah menormalisasi, tapi tetap jaga agar
                // hasil null (mis. sumber mengembalikan teks kosong) tidak masuk.
                if (is_string($description) && trim($description) !== '') {
                    $resolved[$id] = $description;
                }
            }
        } catch (\Throwable $e) {
            // Non-fatal: kegagalan sumber tambahan tidak boleh menggagalkan fetch.
        }

        return $resolved;
    }

    /**
     * Ekstrak map [service_provider_service_id => deskripsi mentah] dari daftar
     * layanan respons API provider. MURNI STATIS (tanpa DB/HTTP/model) agar bisa
     * diuji tanpa boot Laravel, dan agar controller tidak lagi menyalin pre-pass
     * deskripsi ke-7 kalinya.
     *
     * Perilaku sengaja identik dengan blok lama:
     * - Path id/description dibaca dari $parseResponse; path description yang
     *   null/'' TIDAK boleh dipakai memanggil data_get() — data_get($obj, null)
     *   mengembalikan SELURUH objek, itu regresi yang harus dicegah.
     * - Layanan tanpa id dilewati.
     * - $onlyIds (bila diisi) memfilter dengan perbandingan LOOSE, karena id dari
     *   request bisa berupa string ('591') sementara dari API berupa integer.
     * - Setiap parseTexts diterapkan sebagai str_replace(from, to, deskripsi);
     *   begitu ada minimal satu replace, deskripsi null ikut menjadi string ''.
     *   Tanpa parseTexts, deskripsi null TETAP null.
     *
     * @param  object $parseResponse  config parse_response (memuat path id/description).
     * @param  iterable $services  daftar layanan mentah dari respons provider.
     * @param  iterable|null $parseTexts  daftar {from, to} (object/array) untuk replace teks.
     * @param  array|null $onlyIds  bila diisi, hanya id di daftar ini yang diambil (loose).
     * @return array<int|string, string|null> map [service_provider_service_id => deskripsi mentah]
     */
    public static function extractRawDescriptions(
        object $parseResponse,
        iterable $services,
        ?iterable $parseTexts = null,
        ?array $onlyIds = null
    ): array {
        $idPath = $parseResponse->id ?? null;
        $descriptionPath = $parseResponse->description ?? null;

        // Normalisasi sekali agar iterasi aman untuk array maupun Traversable.
        $texts = [];
        foreach ($parseTexts ?? [] as $item) {
            $texts[] = [
                'from' => data_get($item, 'from'),
                'to' => data_get($item, 'to'),
            ];
        }

        $rawDescriptions = [];

        foreach ($services as $service) {
            $serviceId = $idPath ? data_get($service, $idPath) : null;

            if (!$serviceId) {
                continue;
            }

            // Perbandingan LOOSE disengaja: id request berupa string, id API integer.
            if ($onlyIds !== null && !in_array($serviceId, $onlyIds)) {
                continue;
            }

            // Jangan pernah memanggil data_get dengan path null/''.
            $description = (is_string($descriptionPath) && $descriptionPath !== '')
                ? data_get($service, $descriptionPath)
                : null;

            foreach ($texts as $text) {
                // Cast ke string: from/to null aman di PHP 8.3 (setara '').
                $description = str_replace(
                    (string) $text['from'],
                    (string) $text['to'],
                    $description ?? ''
                );
            }

            $rawDescriptions[$serviceId] = $description;
        }

        return $rawDescriptions;
    }

    /**
     * Pintu tunggal pre-pass deskripsi dari respons API: ekstrak deskripsi mentah
     * lalu normalisasi + lengkapi lewat resolveDescriptions().
     *
     * Controller cukup memanggil method ini sekali per batch sehingga logika
     * ekstraksi tidak lagi disalin di setiap controller fetch.
     *
     * @param  ServiceProvider $serviceProvider  provider yang sedang di-fetch.
     * @param  object $parseResponse  config parse_response (path id/description).
     * @param  iterable $services  daftar layanan mentah dari respons provider.
     * @param  iterable|null $parseTexts  daftar {from, to} untuk replace teks deskripsi.
     * @param  array|null $onlyIds  bila diisi, hanya id ini yang diproses (loose).
     * @return array<int|string, string> map [id => deskripsi non-empty yang sudah dinormalisasi]
     */
    public function resolveDescriptionsFromApi(
        ServiceProvider $serviceProvider,
        object $parseResponse,
        iterable $services,
        ?iterable $parseTexts = null,
        ?array $onlyIds = null
    ): array {
        return $this->resolveDescriptions(
            $serviceProvider,
            static::extractRawDescriptions($parseResponse, $services, $parseTexts, $onlyIds)
        );
    }

    /**
     * Deteksi runtime endpoint deskripsi standar platform dari base URL
     * layanan: bangun template generik, lalu probe SATU id kandidat.
     *
     * Deteksi berhasil hanya bila response sukses dan payload JSON-nya lolos
     * isPerfectPanelDescriptionPayload(). Hasil probe dikembalikan apa adanya
     * agar pemanggil bisa memakainya langsung dan tidak me-request ulang id
     * probe dalam batch yang sama (termasuk bila deskripsinya kosong/null).
     *
     * @return array{config: object, probe_id: mixed, probe_description: string|null}|null
     */
    protected function detectPerfectPanelDescriptionEndpoint(object $config, mixed $probeId): ?array
    {
        if ($probeId === null || $probeId === '') {
            return null;
        }

        $endpoint = $config->endpoint ?? null;
        $template = static::buildPerfectPanelDescriptionUrlTemplate(
            is_string($endpoint) ? $endpoint : (is_scalar($endpoint) ? (string) $endpoint : null)
        );

        if ($template === null) {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
                'X-Requested-With' => 'XMLHttpRequest',
            ])
                ->withoutVerifying()
                ->timeout(15)
                ->get(str_replace('{id}', (string) $probeId, $template));

            if (!$response->successful()) {
                return null;
            }

            $payload = $response->json();

            if (!static::isPerfectPanelDescriptionPayload($payload)) {
                return null;
            }

            $synthetic = (object) [
                'enabled' => true,
                'url_template' => $template,
                'description_field' => 'description',
                'timeout' => 15,
                'concurrency' => 20,
                'max_requests' => 300,
            ];

            return [
                'config' => $synthetic,
                'probe_id' => $probeId,
                'probe_description' => $payload['description'],
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Isi deskripsi yang masih kosong dari sumber per-layanan, urut prioritas:
     * 1. Endpoint eksplisit (config descriptions_endpoint).
     * 2. Scrape JSON inline halaman services (config descriptions_scrape) — untuk panel non-Perfect-Panel.
     * 3. Generik: deteksi endpoint standar platform dari base URL layanan
     *    (probe satu id kosong pertama, lalu batch sisanya) — hanya bila
     *    endpoint eksplisit tidak diaktifkan.
     * Gagal bersifat non-fatal: layanan tetap tersinkron tanpa deskripsi.
     */
    protected function fillMissingDescriptions(object $config, array &$mappedServices): void
    {
        // 1) Endpoint standar platform Perfect Panel (banyak panel SMM memakainya).
        if (!empty($config->descriptions_endpoint->enabled)) {
            $this->fillFromPerServiceEndpoint($config->descriptions_endpoint, $mappedServices);
        }

        // 2) Scrape JSON inline halaman services (untuk panel non-Perfect-Panel).
        if (!empty($config->descriptions_scrape->enabled)) {
            $descriptions = $this->scrapeDescriptions($config->descriptions_scrape);

            if (!empty($descriptions)) {
                foreach ($mappedServices as $index => $mappedService) {
                    if (empty($mappedService['description'])
                        && array_key_exists($mappedService['service_provider_service_id'], $descriptions)
                        && !empty($descriptions[$mappedService['service_provider_service_id']])
                    ) {
                        $mappedServices[$index]['description'] = $descriptions[$mappedService['service_provider_service_id']];
                    }
                }
            }
        }

        // 3) Generik: endpoint standar platform dari base URL layanan. Tanpa
        // rekursi ke descriptionsForIds()/fetch() — probe id kosong pertama
        // lalu isi sisanya lewat fillFromPerServiceEndpoint() yang sama.
        if (empty($config->descriptions_endpoint->enabled)
            && !$this->suppressGenericDescriptionProbe
        ) {
            $probeIndex = null;

            foreach ($mappedServices as $index => $mappedService) {
                if (empty($mappedService['description'])) {
                    $probeIndex = $index;
                    break;
                }
            }

            if ($probeIndex !== null) {
                try {
                    $detection = $this->detectPerfectPanelDescriptionEndpoint(
                        $config,
                        $mappedServices[$probeIndex]['service_provider_service_id'] ?? null
                    );

                    if ($detection !== null) {
                        $probeDescription = $detection['probe_description'] ?? null;

                        if (is_string($probeDescription) && trim($probeDescription) !== '') {
                            // Hasil mentah: fetch() menormalisasi setelah ini.
                            $mappedServices[$probeIndex]['description'] = $probeDescription;
                            $this->fillFromPerServiceEndpoint($detection['config'], $mappedServices);
                        } else {
                            // Deskripsi probe kosong/null: id probe tidak
                            // di-request ulang dalam batch yang sama.
                            $batchServices = $mappedServices;
                            unset($batchServices[$probeIndex]);

                            $this->fillFromPerServiceEndpoint($detection['config'], $batchServices);

                            foreach ($batchServices as $index => $batchService) {
                                if (!empty($batchService['description'])
                                    && empty($mappedServices[$index]['description'])
                                ) {
                                    $mappedServices[$index]['description'] = $batchService['description'];
                                }
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    // Non-fatal: layanan tetap tersinkron tanpa deskripsi.
                }
            }
        }
    }

    /**
     * Ambil deskripsi via endpoint JSON per layanan secara BATCH (Http::pool),
     * pola Perfect Panel: {base}/services/get-service-description/{id} -> {"description": "..."}.
     * Konkurensi & jumlah request dibatasi agar tidak membombardir provider.
     *
     * @return bool true bila minimal satu deskripsi berhasil diambil.
     */
    protected function fillFromPerServiceEndpoint(object $endpointConfig, array &$mappedServices): bool
    {
        $urlTemplate = $endpointConfig->url_template ?? '';

        if ($urlTemplate === '' || empty($endpointConfig->description_field)) {
            return false;
        }

        // Hanya layanan yang belum punya deskripsi, dibatasi max_requests per siklus.
        $maxRequests = (int) ($endpointConfig->max_requests ?? 300);
        $concurrency = max(1, (int) ($endpointConfig->concurrency ?? 20));
        $timeout = (int) ($endpointConfig->timeout ?? 15);

        $pending = [];
        foreach ($mappedServices as $index => $mappedService) {
            if (count($pending) >= $maxRequests) {
                break;
            }
            if (empty($mappedService['description'])) {
                $pending[$index] = str_replace('{id}', (string) $mappedService['service_provider_service_id'], $urlTemplate);
            }
        }

        if (empty($pending)) {
            return false;
        }

        $filled = false;

        try {
            foreach (array_chunk($pending, $concurrency, true) as $chunk) {
                $responses = Http::pool(function ($pool) use ($chunk, $timeout) {
                    foreach ($chunk as $url) {
                        $pool->as($url)
                            ->withHeaders([
                                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
                                'X-Requested-With' => 'XMLHttpRequest',
                            ])
                            ->withoutVerifying()
                            ->timeout($timeout)
                            ->get($url);
                    }
                });

                foreach ($responses as $url => $response) {
                    $index = array_search($url, $chunk, true);

                    if ($index === false || !$response || !$response->successful()) {
                        continue;
                    }

                    $payload = $response->json();

                    if (!is_array($payload)) {
                        continue;
                    }

                    $description = data_get($payload, $endpointConfig->description_field);

                    if (is_string($description) && trim($description) !== '') {
                        $mappedServices[$index]['description'] = $description;
                        $filled = true;
                    }
                }
            }
        } catch (\Throwable $e) {
            return $filled;
        }

        return $filled;
    }

    /**
     * Normalisasi deskripsi dari provider menjadi teks polos dengan newline:
     * - Tag <br>, <br/>, <br /> (case-insensitive, dengan atribut) -> newline.
     * - Tag <p>...</p> -> dibungkus newline.
     * - Satu baris baru maksimal (CRLF/CR -> LF, newline ganda maksimal).
     * - Entity HTML umum di-decode (tanpa membuka celah tag baru).
     *
     * Alasan: GOP mengirim deskripsi berformat HTML (<br />) yang akan tampil
     * literal di UI yang merender deskripsi sebagai teks pre-line.
     * Public: juga dipakai alur fetch lama di ServiceController.
     */
    public function normalizeDescription(?string $description): ?string
    {
        if ($description === null) {
            return null;
        }

        $text = $description;

        // Decode entity dulu agar &lt;br&gt; ikut tertangani; hanya entity aman
        // yang dikembalikan (htmlspecialchars dengan flag entitas dikutip).
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // <br> varian apa pun (+ whitespace/newline setelahnya) -> SATU newline,
        // agar "<br />\n" dari provider tidak menjadi baris kosong ganda.
        $text = preg_replace('/<br\s*\/?>\s*(?:\r\n|\r|\n)?/i', "\n", $text);

        // </p> atau <p> -> newline (paragraf).
        $text = preg_replace('/<\/p\s*>|<p\b[^>]*>/i', "\n", $text);

        // Lepas tag HTML lain yang tersisa (tanpa membuka celah: tag dibuang, bukan dieksekusi).
        $text = strip_tags($text);

        // Normalisasi whitespace per baris + newline maksimal ganda.
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $lines = array_map(fn ($line) => trim($line), $lines);

        $result = [];
        $blank = 0;
        foreach ($lines as $line) {
            if ($line === '') {
                $blank++;
                if ($blank > 1) {
                    continue; // maksimal satu baris kosong berurutan
                }
                $result[] = '';
                continue;
            }
            $blank = 0;
            $result[] = $line;
        }

        $text = implode("\n", $result);

        return trim($text) === '' ? null : trim($text);
    }

    /**
     * Scrape deskripsi seluruh layanan dari halaman provider dalam SATU request,
     * mendukung dua mode berdasarkan isi konfigurasi:
     *
     * - mode "html": ambil body HTML lalu ekstrak pasangan id/deskripsi dengan
     *   regex berpola token ({id}, {desc}, {*}) dari description_pattern.
     *   Cocok untuk panel yang menaruh deskripsi di atribut/elemen HTML.
     * - mode "json" (default bila data_key terisi): baca payload JSON inline
     *   `window.{data_key} = [...]` lewat extractInlineJson(), lalu petakan
     *   id_field/description_field. Perilaku ini dipertahankan apa adanya untuk
     *   provider lama (mis. GOP id 13).
     *
     * @return array<int|string, string> map [service_provider_service_id => description].
     */
    protected function scrapeDescriptions(object $scrapeConfig): array
    {
        try {
            $response = Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
            ])
                ->withoutVerifying()
                ->timeout(180)
                ->get($scrapeConfig->url);

            if (!$response->successful() || empty($response->body())) {
                return [];
            }

            $body = $response->body();

            $mode = $scrapeConfig->mode ?? (!empty($scrapeConfig->data_key) ? 'json' : 'html');

            if ($mode === 'html') {
                $pattern = (string) ($scrapeConfig->description_pattern ?? '');

                if ($pattern === '') {
                    return [];
                }

                $idPattern = (string) ($scrapeConfig->id_pattern ?? '');

                if ($idPattern === '') {
                    $idPattern = '\d+';
                }

                return static::extractDescriptionsByPattern($body, $pattern, $idPattern);
            }

            $json = $this->extractInlineJson($body, $scrapeConfig->data_key);

            if ($json === null) {
                return [];
            }

            $items = json_decode($json);

            if (!is_array($items)) {
                return [];
            }

            $idField = $scrapeConfig->id_field;
            $descriptionField = $scrapeConfig->description_field;

            $descriptions = [];

            foreach ($items as $item) {
                $id = data_get($item, $idField);

                if (!$id) {
                    continue;
                }

                $descriptions[$id] = data_get($item, $descriptionField);
            }

            return $descriptions;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Bangun regex PCRE dari pattern bertoken untuk mode scrape "html".
     *
     * Kontrak sintaks:
     * - {id}   -> capture group bernama "id" berisi regex $idPattern (default \d+).
     * - {desc} -> capture group bernama "desc" berisi .*? (non-greedy).
     * - {*}    -> .*? (wildcard non-greedy) tanpa capture.
     * - Teks lain diperlakukan literal dan di-escape dengan preg_quote().
     *
     * @return string|null regex ber-delimiter "~" + flag "s", atau null bila pattern
     *                     tidak memuat {id} dan/atau {desc}, atau token-nya duplikat.
     */
    public static function buildDescriptionPatternRegex(string $pattern, string $idPattern = '\\d+'): ?string
    {
        if (strpos($pattern, '{id}') === false || strpos($pattern, '{desc}') === false) {
            return null;
        }

        // Token ganda akan menghasilkan dua named group ber-nama sama, dan PCRE
        // menolaknya ("two named subpatterns have the same name"). Tolak di sini.
        if (substr_count($pattern, '{id}') > 1 || substr_count($pattern, '{desc}') > 1) {
            return null;
        }

        // id_pattern diambil dari konfigurasi provider. Bila admin mengisinya dengan
        // regex yang tidak valid atau yang membawa named group sendiri (bentrok
        // dengan (?<id>...)), jatuh ke pola default yang aman.
        if ($idPattern === ''
            || preg_match('/\(\?P?<|\(\?\'/', $idPattern)
            || !static::isValidRegexFragment($idPattern)
        ) {
            $idPattern = '\\d+';
        }

        $regex = static::compileDescriptionPattern($pattern, $idPattern);

        // Jaring pengaman terakhir: bila gabungannya tetap gagal dikompilasi,
        // ulangi dengan id_pattern default. Null hanya bila pattern-nya sendiri
        // yang tidak bisa dipakai.
        if (!static::isValidRegex($regex) && $idPattern !== '\\d+') {
            $regex = static::compileDescriptionPattern($pattern, '\\d+');
        }

        return static::isValidRegex($regex) ? $regex : null;
    }

    /**
     * Rangkai literal pattern + token menjadi string regex (tanpa validasi).
     */
    protected static function compileDescriptionPattern(string $pattern, string $idPattern): string
    {
        $regex = '';
        $offset = 0;

        // Pecah pattern berdasarkan token yang dikenali, escape literal di antaranya.
        preg_match_all('/\{id\}|\{desc\}|\{\*\}/', $pattern, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as $match) {
            $token = $match[0];
            $position = $match[1];

            $literal = substr($pattern, $offset, $position - $offset);

            if ($literal !== '') {
                $regex .= preg_quote($literal, '~');
            }

            if ($token === '{id}') {
                $regex .= '(?<id>' . $idPattern . ')';
            } elseif ($token === '{desc}') {
                $regex .= '(?<desc>.*?)';
            } else {
                $regex .= '.*?';
            }

            $offset = $position + strlen($token);
        }

        $tail = substr($pattern, $offset);

        if ($tail !== '') {
            $regex .= preg_quote($tail, '~');
        }

        return '~' . $regex . '~s';
    }

    /**
     * Fragment regex dari konfigurasi provider valid? Warning PCRE diredam lokal.
     */
    protected static function isValidRegexFragment(string $fragment): bool
    {
        return static::isValidRegex('~^(?:' . $fragment . ')$~');
    }

    /**
     * Regex lengkap bisa dikompilasi? Warning PCRE diredam lokal.
     */
    protected static function isValidRegex(?string $regex): bool
    {
        if ($regex === null || $regex === '') {
            return false;
        }

        set_error_handler(static fn () => true);

        try {
            $valid = preg_match($regex, '') !== false;
        } finally {
            restore_error_handler();
        }

        return $valid;
    }

    /**
     * Ekstrak map [id => deskripsi] dari body HTML memakai pattern bertoken.
     *
     * Bila sebuah id muncul lebih dari sekali (mis. panel merender blok desktop
     * dan mobile dengan id sama), kemunculan PERTAMA yang dipertahankan. Isi
     * deskripsi TIDAK dinormalisasi di sini — itu tugas normalizeDescription()
     * di pemanggil.
     *
     * @return array<string, string>
     */
    public static function extractDescriptionsByPattern(string $body, string $pattern, string $idPattern = '\\d+'): array
    {
        // Pola dasar (id_pattern default) yang tidak bisa dikompilasi berarti
        // konfigurasi pattern-nya sendiri rusak; jangan coba mencocokkan apa pun.
        $regex = static::buildDescriptionPatternRegex($pattern, $idPattern);

        if ($regex === null) {
            return [];
        }

        set_error_handler(static fn () => true);

        try {
            $matched = preg_match_all($regex, $body, $matches, PREG_SET_ORDER);
        } finally {
            restore_error_handler();
        }

        if (!$matched || empty($matches)) {
            return [];
        }

        $map = [];

        foreach ($matches as $match) {
            if (!isset($match['id'], $match['desc'])) {
                continue;
            }

            $id = (string) $match['id'];
            $desc = (string) $match['desc'];

            if (!array_key_exists($id, $map)) {
                $map[$id] = $desc;
            }
        }

        return $map;
    }

    /**
     * Ekstrak payload JSON inline `window.{dataKey} = [...];` dari body HTML,
     * dengan fallback bertahap bila JSON mengandung literal `];` di dalam string.
     */
    protected function extractInlineJson(string $body, string $dataKey): ?string
    {
        if (preg_match('/window\.' . preg_quote($dataKey, '/') . '\s*=\s*(\[.*?\]);/s', $body, $matches)) {
            if (json_decode($matches[1]) !== null) {
                return $matches[1];
            }
        }

        // Fallback: decode prefix yang berakhir di tiap kemunculan `];` berikutnya.
        $start = strpos($body, '= [');

        if ($start === false) {
            return null;
        }

        $offset = $start + 2;

        while (($end = strpos($body, '];', $offset)) !== false) {
            $candidate = substr($body, $start + 2, $end - $start - 1);

            $decoded = json_decode($candidate);

            if ($decoded !== null && is_array($decoded)) {
                return $candidate;
            }

            $offset = $end + 1;
        }

        return null;
    }
}
