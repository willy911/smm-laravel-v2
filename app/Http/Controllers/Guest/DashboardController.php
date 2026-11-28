<?php

/*
|--------------------------------------------------------------------------
| Source by jhonroot
|--------------------------------------------------------------------------
| * Facebook : https://fb.me/jhonroott  
| * Whatsapp : https://wa.me/6285349680016  
| * Telegram : https://t.me/jhondelton   
| * Web      : www.jhonroot.dev
|--------------------------------------------------------------------------
*/

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Auth\DashboardController as UserDashboardController;
use App\Models\Order\Order;
use App\Models\Service\Service;
use App\Models\Service\ServiceCategoryGroup;
use App\Models\Service\ServiceRecommendation;
use App\Models\User\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function __invoke(Request $request)
    {
        if (Auth::check()) return (new UserDashboardController())->__invoke($request);
        return inertia('guest/dashboard', [
            'seoSchema' => $this->seoOrganizationSchema(),
            'pageProps' => Inertia::defer(
                fn() => Cache::remember('landing_page', now()->addHours(6), function () {
                    $serviceBestSellings = Service::withWhereHas('orders', function ($query) {
                        $query->whereBetween('created_at', [now()->startOfMonth(), now()->endOfMonth()])->select('id', 'service_id', 'quantity', 'created_at', 'updated_at')->where('status', 'completed')->latest('id')->limit(10);
                    })->limit(10)->latest()->get()->map(function ($row) {
                        return [
                            'id'   => $row->id,
                            'name' => $row->name,
                            'price'   => $row->price,
                            'is_recommended' => $row->is_recommended,
                            'is_best_seller' => $row->is_best_seller,
                            'refill_days' => $row->refill_days,
                            'is_refill_support' => $row->is_refill_support,
                            'is_cancel_support' => $row->is_cancel_support,
                            'min' => $row->min,
                            'max' => $row->max,
                            'type' => $row->type,
                            'avg_quantity' => $row->get_avg_quantity,
                            'avg_time' => $row->get_avg_time,
                        ];
                    });
                    $serviceRecommendations = Service::with(['orders' => function ($query) {
                        $query->select('id', 'service_id', 'quantity', 'created_at', 'updated_at')->where('status', 'completed')->latest('id')->limit(10);
                    }])->where('is_recommended', '1')->limit(10)->latest()->get()->map(function ($row) {
                        return [
                            'id'   => $row->id,
                            'name' => $row->name,
                            'price'   => $row->price,
                            'is_recommended' => $row->is_recommended,
                            'is_best_seller' => $row->is_best_seller,
                            'refill_days' => $row->refill_days,
                            'is_refill_support' => $row->is_refill_support,
                            'is_cancel_support' => $row->is_cancel_support,
                            'min' => $row->min,
                            'max' => $row->max,
                            'type' => $row->type,
                            'avg_quantity' => $row->get_avg_quantity,
                            'avg_time' => $row->get_avg_time,
                        ];
                    });
                    return [
                        'serviceBestSellings' => $serviceBestSellings,
                        'serviceRecommendations' => $serviceRecommendations,
                    ];
                }),
            )
        ]);
    }

    private function seoOrganizationSchema(): array
    {
        $website = website_config('website');
        $social  = website_config('social');

        $name    = trim((string) data_get($website, 'name')) ?: (string) config('app.name');
        $subName = trim((string) data_get($website, 'sub_name'));

        $description = trim((string) data_get($website, 'meta_description'));
        $about       = trim((string) data_get($website, 'about'));

        if ($description === '' || $description === '-') {
            $description = ($about !== '' && $about !== '-')
                ? $about
                : trim($name . ($subName !== '' ? ' - ' . $subName : '') . '. Layanan SMM Panel untuk Instagram, TikTok, YouTube, Facebook, dan platform media sosial lainnya.');
        }

        $url  = url('/');
        $logo = data_get($website, 'logo_lg_light');

        $schema = [
            '@context'      => 'https://schema.org',
            '@type'         => 'Organization',
            '@id'           => $url . '/#organization',
            'name'          => $name,
            'alternateName' => $subName !== '' && mb_strtolower($subName) !== mb_strtolower($name) ? $subName : $name,
            'url'           => $url,
            'description'   => $description,
        ];

        if ($logo) {
            $schema['logo'] = rtrim((string) config('app.cdn_url'), '/') . '/website/' . $logo;
        }

        $schema['address'] = [
            '@type'          => 'PostalAddress',
            'addressCountry' => 'ID',
            'addressRegion'  => 'Indonesia',
        ];

        $whatsapp = preg_replace('/\D+/', '', (string) data_get($social, 'whatsapp', ''));
        if ($whatsapp !== '') {
            $schema['contactPoint'] = [
                '@type'             => 'ContactPoint',
                'telephone'         => '+' . $whatsapp,
                'contactType'       => 'customer service',
                'availableLanguage' => ['Indonesian', 'English'],
            ];
        }

        $sameAs = $this->seoSocialProfiles($social);
        if (!empty($sameAs)) {
            $schema['sameAs'] = $sameAs;
        }

        $offers = $this->seoServiceOffers();
        if (!empty($offers)) {
            $schema['hasOfferCatalog'] = [
                '@type'           => 'OfferCatalog',
                'name'            => 'SMM Panel Services',
                'itemListElement' => $offers,
            ];
        }

        return $schema;
    }

    private function seoSocialProfiles($social): array
    {
        $map = [
            'instagram'        => 'https://instagram.com/',
            'facebook'         => 'https://facebook.com/',
            'tiktok'           => 'https://tiktok.com/@',
            'telegram'         => 'https://t.me/',
            'telegram_channel' => 'https://t.me/',
            'whatsapp_channel' => 'https://whatsapp.com/channel/',
        ];

        $profiles = [];

        foreach ($map as $key => $base) {
            $value = trim((string) data_get($social, $key, ''));
            if ($value === '') {
                continue;
            }
            $profiles[] = preg_match('#^https?://#i', $value) ? $value : $base . ltrim($value, '@');
        }

        $whatsapp = preg_replace('/\D+/', '', (string) data_get($social, 'whatsapp', ''));
        if ($whatsapp !== '') {
            $profiles[] = 'https://wa.me/' . $whatsapp;
        }

        return array_values(array_unique($profiles));
    }

    private function seoServiceOffers(): array
    {
        try {
            $groups = ServiceCategoryGroup::whereHas('serviceCategories', function ($query) {
                $query->where('status', 1);
            })
                ->orderByRaw('ISNULL(sort_number), sort_number ASC')
                ->limit(6)
                ->pluck('name')
                ->all();
        } catch (\Throwable $e) {
            $groups = [];
        }

        return array_map(function ($group) {
            return [
                '@type'       => 'Offer',
                'itemOffered' => [
                    '@type'       => 'Service',
                    'name'        => $group,
                    'description' => 'Layanan ' . $group . ' untuk kebutuhan media sosial Anda.',
                ],
            ];
        }, $groups);
    }
}
