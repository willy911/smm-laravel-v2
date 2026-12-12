<?php

namespace App\Http\Controllers\Admin\Service\Fetch;

use Exception;
use App\Http\Controllers\Controller;
use App\Enums\Service\Service as ServiceEnum;
use App\Models\Admin\AdminActivityLog;
use App\Models\Service\Service;
use App\Models\Service\ServiceCategory;
use App\Models\Service\ServiceProvider;
use App\Models\Service\ServiceUpdate;
use App\Services\General\Service\ProviderServicesFetcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class FetchServiceSingleController extends Controller
{
    public function index()
    {
        abort_unless(auth('admin')->user()->hasRole('service.create'), 403);
        return inertia('admin/service/fetch/single', [
            'pageProps' => [
                'serviceProviders' => $this->serviceProviderOptions(),
                'serviceCategories' => ServiceCategory::orderBy('name')->get(['id AS value', 'name AS label']),
                'types' => collect(ServiceEnum::getValue('ARRAY_TYPE_LABELS'))
                    ->map(fn($label, $value) => ['value' => $value, 'label' => $label])
                    ->values(),
            ]
        ]);
    }

    /**
     * AJAX: List categories dari provider API
     */
    public function listCategory(ServiceProvider $provider)
    {
        abort_unless(auth('admin')->user()->hasRole('service.create'), 403);
        abort_if(!request()->ajax(), 404);

        try {
            $config = optional($provider->serviceProviderConfiguration->services_configuration);
            $formData = collect($config->params)->mapWithKeys(function ($param) use ($provider) {
                if ($param->type === 'custom') return [$param->key => $param->value];
                if ($param->type === 'default_parameter') {
                    return [$param->key => collect($provider->default_parameters)->pluck('value', 'key')->get($param->key)];
                }
                return [];
            })->toArray();

            $response = Http::asForm()->withoutVerifying()->send($config->method, $config->endpoint, [
                'form_params' => $formData
            ]);

            if (!$response->successful()) {
                return response()->json(['status' => false, 'message' => 'Gagal mendapatkan data dari provider.']);
            }

            $services = data_get($response->json(), $config->parse_response->looping) ?? $response->json();
            if (!is_array($services)) {
                return response()->json(['status' => false, 'message' => 'Format data tidak valid.']);
            }

            $categoryKey = $config->parse_response->category ?? 'category';
            $categories = collect($services)
                ->pluck($categoryKey)
                ->filter()
                ->unique()
                ->values()
                ->map(fn($cat) => ['value' => $cat, 'label' => $cat])
                ->all();

            return response()->json(['status' => true, 'categories' => $categories]);
        } catch (Exception $e) {
            return response()->json(['status' => false, 'message' => 'Gagal: ' . $e->getMessage()]);
        }
    }

    /**
     * AJAX: Fetch all services dari provider (dengan filter kategori opsional)
     */
    public function fetchServices(Request $request)
    {
        abort_unless(auth('admin')->user()->hasRole('service.create'), 403);
        abort_if(!request()->ajax(), 404);

        $request->validate([
            'provider_id' => 'required|exists:service_providers,id',
            'category'    => 'nullable|string',
        ]);

        $provider = ServiceProvider::findOrFail($request->input('provider_id'));
        $kurs = ProviderServicesFetcher::resolveKurs($provider);

        try {
            $config = optional($provider->serviceProviderConfiguration->services_configuration);
            $profitConfig = optional($provider->serviceProviderConfiguration->services_configuration)->profit_configs;
            $formData = collect($config->params)->mapWithKeys(function ($param) use ($provider) {
                if ($param->type === 'custom') return [$param->key => $param->value];
                if ($param->type === 'default_parameter') {
                    return [$param->key => collect($provider->default_parameters)->pluck('value', 'key')->get($param->key)];
                }
                return [];
            })->toArray();

            $response = Http::asForm()->withoutVerifying()->send($config->method, $config->endpoint, [
                'form_params' => $formData
            ]);

            if (!$response->successful()) {
                return response()->json(['status' => false, 'message' => 'Gagal mendapatkan data dari provider.']);
            }

            $services = data_get($response->json(), $config->parse_response->looping) ?? $response->json();
            if (!is_array($services)) {
                return response()->json(['status' => false, 'message' => 'Format data tidak valid.']);
            }

            $parseResponse = $config->parse_response;
            $parseTexts = isset($config->parse_text->name) ? collect($config->parse_text->name) : collect();

            // Filter kategori DULU: deskripsi hanya diambil untuk layanan yang akan ditampilkan.
            // Sebelumnya filter dilakukan setelah deskripsi, sehingga untuk provider besar
            // kuota request habis pada 300 layanan pertama yang belum tentu dipilih user.
            $filterCategory = $request->input('category');
            if ($filterCategory) {
                $services = array_values(array_filter(
                    $services,
                    fn ($svc) => (string) data_get($svc, $parseResponse->category) === (string) $filterCategory
                ));
            }

            // Deskripsi: satu pintu (scrape/endpoint/API provider), dibatasi ke id yang ditampilkan saja.
            $descriptionIds = [];
            foreach ($services as $svc) {
                $descriptionId = data_get($svc, $parseResponse->id);
                if ($descriptionId) $descriptionIds[] = $descriptionId;
            }

            $descriptionMap = empty($descriptionIds)
                ? []
                : app(ProviderServicesFetcher::class)
                    ->resolveDescriptionsFromApi($provider, $parseResponse, $services, $parseTexts, $descriptionIds);

            $result = [];
            foreach ($services as $svc) {
                $serviceId = data_get($svc, $parseResponse->id);
                $category = data_get($svc, $parseResponse->category);
                $name = data_get($svc, $parseResponse->name);
                $rawPrice = data_get($svc, $parseResponse->price);
                // Kontrak sync (ProviderServicesFetcher::fetch): original = raw / usd_rate locale provider, tanpa pembulatan.
                $originalPrice = $rawPrice / $kurs;
                $min = data_get($svc, $parseResponse->min);
                $max = data_get($svc, $parseResponse->max);
                $description = $descriptionMap[$serviceId] ?? '';
                $type = isset($parseResponse->type) ? data_get($svc, $parseResponse->type) : 'primary';
                $isRefill = isset($parseResponse->is_refill_support) ? data_get($svc, $parseResponse->is_refill_support) : '0';
                $isCancel = isset($parseResponse->is_cancel_support) ? data_get($svc, $parseResponse->is_cancel_support) : '0';

                // Apply parse text replacements
                $parseTexts->each(function ($item) use (&$name, &$category) {
                    $name = str_replace($item->from, $item->to, $name);
                    $category = str_replace($item->from, $item->to, $category);
                });

                // Profit otomatis dari konfigurasi keuntungan provider (USD-ekuivalen internal).
                $profit = ($profitConfig && ($profitConfig->type ?? null) === 'fixed')
                    ? (float) ($profitConfig->value ?? 0)
                    : (($profitConfig && ($profitConfig->type ?? null) === 'percentage')
                        ? ((float) ($profitConfig->value ?? 0) / 100) * $originalPrice
                        : 0);

                $result[] = [
                    'service_id'     => $serviceId,
                    'category'       => $category,
                    'name'           => $name,
                    'original_price' => $originalPrice,
                    'profit'         => $profit,
                    'price'          => $originalPrice + $profit,
                    'min'            => $min,
                    'max'            => $max,
                    'description'    => $description ?? '',
                    'type'           => $this->normalizeType($type),
                    'is_refill'      => filter_var($isRefill, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
                    'is_cancel'      => filter_var($isCancel, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
                ];
            }

            return response()->json([
                'status'        => true,
                'message'       => 'Berhasil mengambil ' . count($result) . ' layanan.',
                'services'      => $result,
                'profit_config' => [
                    'type'  => $profitConfig->type ?? 'percentage',
                    'value' => (float) ($profitConfig->value ?? 0),
                ],
            ]);
        } catch (Exception $e) {
            return response()->json(['status' => false, 'message' => 'Gagal: ' . $e->getMessage()]);
        }
    }

    /**
     * AJAX: Simpan single service
     */
    public function storeService(Request $request)
    {
        abort_unless(auth('admin')->user()->hasRole('service.create'), 403);
        abort_if(!request()->ajax(), 404);

        $request->validate([
            'provider_id'          => 'required|exists:service_providers,id',
            'service_category_id'  => 'required|exists:service_categories,id',
            'service_id'           => 'required',
            'name'                 => 'required|string|max:255',
            'price'                => 'nullable|numeric|min:0',
            'original_price'       => 'required|numeric|min:0',
            'profit'               => 'nullable|numeric|min:0',
            'min'                  => 'required|numeric|min:0',
            'max'                  => 'required|numeric|min:1',
            'description'          => 'nullable|string',
            'type'                 => 'nullable|string',
            'is_refill'            => 'nullable',
            'is_cancel'            => 'nullable',
            'is_auto_update_price' => 'nullable',
        ]);

        // Deskripsi: bila client tidak mengirim (mis. preview tidak membawa deskripsi),
        // ambil dari sumber provider agar layanan tidak tersimpan tanpa deskripsi.
        $incomingDescription = (string) ($request->input('description') ?? '');
        if (trim($incomingDescription) === '') {
            try {
                $fetched = app(ProviderServicesFetcher::class)->descriptionsForIds(
                    ServiceProvider::find($request->input('provider_id')),
                    [(string) $request->input('service_id')]
                );
                $incomingDescription = (string) ($fetched[(string) $request->input('service_id')] ?? '');
            } catch (\Throwable $e) {
                // Non-fatal: layanan tetap disimpan tanpa deskripsi.
            }
        }

        // Check duplicate
        $exists = Service::where('service_provider_id', $request->input('provider_id'))
            ->where('service_provider_service_id', $request->input('service_id'))
            ->exists();

        if ($exists) {
            return response()->json([
                'status'  => false,
                'message' => 'Layanan dengan ID provider ini sudah ada di database.',
            ]);
        }

        $originalPrice = (float) $request->input('original_price', 0);

        // Profit opsional: bila tidak dikirim, pakai konfigurasi keuntungan provider.
        if ($request->input('profit') === null || $request->input('profit') === '') {
            $provider     = ServiceProvider::find($request->input('provider_id'));
            $profitConfig = optional($provider?->serviceProviderConfiguration?->services_configuration)->profit_configs;

            if ($profitConfig && ($profitConfig->type ?? null) === 'fixed') {
                $profit = (float) ($profitConfig->value ?? 0);
            } elseif ($profitConfig && ($profitConfig->type ?? null) === 'percentage') {
                $profit = ((float) ($profitConfig->value ?? 0) / 100) * $originalPrice;
            } else {
                $profit = 0;
            }
        } else {
            $profit = (float) $request->input('profit', 0);
        }

        $price = $originalPrice + $profit;

        $service = Service::create([
            'service_category_id'         => $request->input('service_category_id'),
            'service_provider_id'         => $request->input('provider_id'),
            'service_provider_service_id' => $request->input('service_id'),
            'name'                        => $request->input('name'),
            'original_price'              => $originalPrice,
            'price'                       => $price,
            'profit'                      => $profit,
            'min'                         => $request->input('min'),
            'max'                         => $request->input('max'),
            'description'                 => $incomingDescription,
            'type'                        => $this->normalizeType($request->input('type')),
            'is_refill_support'           => $request->input('is_refill') ? '1' : '0',
            'is_cancel_support'           => $request->input('is_cancel') ? '1' : '0',
            'is_auto_update_price'        => $request->boolean('is_auto_update_price', true) ? '1' : '0',
        ]);

        ServiceUpdate::create([
            'service_id'     => $service->id,
            'type'           => 'added',
            'content_key'    => 'services:updates.description.added',
            'content_params' => (object) [],
        ]);

        AdminActivityLog::create([
            'admin_id'       => auth('admin')->user()->id,
            'ip_address'     => request()->ip(),
            'user_agent'     => request()->header('User-Agent'),
            'content_key'    => 'admin/common:log.create-successful',
            'content_params' => (object) [
                'item' => 'common:labels.service',
                'id'   => $service->id,
            ],
        ]);

        return response()->json([
            'status'  => true,
            'message' => 'Layanan #' . $service->id . ' berhasil ditambahkan.',
        ]);
    }

    /**
     * AJAX: Simpan banyak service terpilih sekaligus (batch).
     * Satu item gagal tidak membatalkan item lain (tanpa transaction global).
     */
    public function storeBulk(Request $request)
    {
        abort_unless(auth('admin')->user()->hasRole('service.create'), 403);
        abort_if(!request()->ajax(), 404);

        $request->validate([
            'provider_id'                => 'required|exists:service_providers,id',
            'service_category_id'        => 'required|exists:service_categories,id',
            'profit_value'               => 'nullable|numeric|min:0',
            'profit_type'                => 'nullable|in:fixed,percentage',
            'services'                   => 'required|array|min:1|max:200',
            'services.*.service_id'      => 'required',
            'services.*.name'            => 'required|string|max:255',
            'services.*.original_price'  => 'required|numeric|min:0',
            'services.*.min'             => 'required|numeric|min:0',
            'services.*.max'             => 'required|numeric|min:1',
            'services.*.description'     => 'nullable|string',
            'services.*.type'            => 'nullable|string',
            'services.*.is_refill'       => 'nullable',
            'services.*.is_cancel'       => 'nullable',
        ]);

        $providerId        = $request->input('provider_id');
        $serviceCategoryId = $request->input('service_category_id');
        $provider          = ServiceProvider::find($providerId);
        $profitConfig      = optional($provider?->serviceProviderConfiguration?->services_configuration)->profit_configs;

        $profitType = $request->input('profit_type') ?: ($profitConfig->type ?? 'percentage');
        $profitValue = ($request->input('profit_value') !== null && $request->input('profit_value') !== '')
            ? (float) $request->input('profit_value')
            : (float) ($profitConfig->value ?? 0);

        // Deskripsi: ambil HANYA untuk layanan terpilih yang belum membawa deskripsi.
        // Satu panggilan batch (bukan per item); gagal bersifat non-fatal.
        $missingDescriptionIds = [];
        foreach ($request->input('services', []) as $item) {
            $providerServiceId = $item['service_id'] ?? null;
            if ($providerServiceId && trim((string) ($item['description'] ?? '')) === '') {
                $missingDescriptionIds[(string) $providerServiceId] = (string) $providerServiceId;
            }
        }

        $fetchedDescriptions = [];
        if (!empty($missingDescriptionIds)) {
            try {
                $fetchedDescriptions = app(ProviderServicesFetcher::class)
                    ->descriptionsForIds($provider, array_values($missingDescriptionIds));
            } catch (\Throwable $e) {
                // Non-fatal: item tetap disimpan tanpa deskripsi.
            }
        }

        $created = 0;
        $skipped = 0;
        $failed  = 0;
        $items   = [];

        foreach ($request->input('services', []) as $item) {
            $providerServiceId = $item['service_id'] ?? null;

            try {
                $exists = Service::where('service_provider_id', $providerId)
                    ->where('service_provider_service_id', $providerServiceId)
                    ->exists();

                if ($exists) {
                    $skipped++;
                    $items[] = [
                        'service_id' => $providerServiceId,
                        'ok'         => false,
                        'local_id'   => null,
                        'message'    => 'Layanan sudah ada di database.',
                    ];
                    continue;
                }

                $originalPrice = (float) $item['original_price'];
                $profit        = $profitType === 'percentage'
                    ? ($profitValue / 100) * $originalPrice
                    : $profitValue;
                $price = $originalPrice + $profit;

                $service = Service::create([
                    'service_category_id'         => $serviceCategoryId,
                    'service_provider_id'         => $providerId,
                    'service_provider_service_id' => $providerServiceId,
                    'name'                        => $item['name'],
                    'original_price'              => $originalPrice,
                    'price'                       => $price,
                    'profit'                      => $profit,
                    'min'                         => $item['min'],
                    'max'                         => $item['max'],
                    'description'                 => trim((string) ($item['description'] ?? '')) === ''
                        ? (string) ($fetchedDescriptions[(string) $providerServiceId] ?? '')
                        : $item['description'],
                    'type'                        => $this->normalizeType($item['type'] ?? null),
                    'is_refill_support'           => !empty($item['is_refill']) ? '1' : '0',
                    'is_cancel_support'           => !empty($item['is_cancel']) ? '1' : '0',
                    'is_auto_update_price'        => '1',
                ]);

                ServiceUpdate::create([
                    'service_id'     => $service->id,
                    'type'           => 'added',
                    'content_key'    => 'services:updates.description.added',
                    'content_params' => (object) [],
                ]);

                AdminActivityLog::create([
                    'admin_id'       => auth('admin')->user()->id,
                    'ip_address'     => request()->ip(),
                    'user_agent'     => request()->header('User-Agent'),
                    'content_key'    => 'admin/common:log.create-successful',
                    'content_params' => (object) [
                        'item' => 'common:labels.service',
                        'id'   => $service->id,
                    ],
                ]);

                $created++;
                $items[] = [
                    'service_id' => $providerServiceId,
                    'ok'         => true,
                    'local_id'   => $service->id,
                    'message'    => 'Layanan #' . $service->id . ' berhasil ditambahkan.',
                ];
            } catch (\Throwable $e) {
                $failed++;
                $items[] = [
                    'service_id' => $providerServiceId,
                    'ok'         => false,
                    'local_id'   => null,
                    'message'    => 'Gagal: ' . $e->getMessage(),
                ];
            }
        }

        return response()->json([
            'status'  => $created > 0,
            'message' => $created . ' layanan ditambahkan, ' . $skipped . ' dilewati, ' . $failed . ' gagal.',
            'created' => $created,
            'skipped' => $skipped,
            'failed'  => $failed,
            'items'   => $items,
        ]);
    }

    /**
     * Opsi provider untuk halaman fetch (mata uang & kurs diambil dari locale provider).
     */
    private function serviceProviderOptions()
    {
        return ServiceProvider::with('locale')->where([
            ['type', 'auto'],
            ['status', '1'],
        ])->latest()->get(['id', 'alias', 'locale_id'])->map(fn($provider) => [
            'value'    => $provider->id,
            'label'    => $provider->alias,
            'currency' => $provider->locale?->currency_code ?? 'IDR',
            'rate'     => (float) ($provider->locale?->usd_rate ?? 1),
        ]);
    }

    /**
     * Provider API dapat mengirim string type mentah yang tidak dikenal (mis.
     * "Invites from Groups"), baik sebagai kunci enum ("custom_comments") maupun
     * sebagai label enum ("Custom Comments" — pola yang dikirim provider GOP).
     * Nilai tidak dikenal membuat pemetaan label enum di halaman daftar layanan
     * meledak (undefined array key), jadi paksa selalu menjadi salah satu tipe
     * yang dikenal enum; yang tidak dikenal jatuh ke 'primary'.
     */
    private function normalizeType(?string $type): string
    {
        if ($type === null || $type === '') {
            return 'primary';
        }

        $labels = ServiceEnum::getValue('ARRAY_TYPE_LABELS');

        // Sudah berupa kunci enum ("custom_comments").
        if (array_key_exists($type, $labels)) {
            return $type;
        }

        // Berupa label enum ("Custom Comments") -> petakan balik ke kunci.
        $key = array_search($type, $labels, true);

        return $key !== false ? $key : 'primary';
    }
}
