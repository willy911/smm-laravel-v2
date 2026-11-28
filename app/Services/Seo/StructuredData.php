<?php

namespace App\Services\Seo;

use App\Models\Service\Service;
use App\Models\Service\ServiceCategoryGroup;

class StructuredData
{
    /** Base URL situs, tanpa trailing slash. */
    public function baseUrl(): string
    {
        return rtrim(url('/'), '/');
    }

    /** Identitas situs, dipakai sebagai isPartOf oleh halaman lain. */
    public function website(): array
    {
        $website = website_config('website');

        return [
            '@type' => 'WebSite',
            '@id'   => $this->baseUrl() . '/#website',
            'url'   => $this->baseUrl(),
            'name'  => trim((string) data_get($website, 'name')) ?: (string) config('app.name'),
            'publisher' => ['@id' => $this->baseUrl() . '/#organization'],
        ];
    }

    /** Organization schema untuk landing page. */
    public function organization(): array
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

        $url  = $this->baseUrl();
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

        $sameAs = $this->socialProfiles($social);
        if (!empty($sameAs)) {
            $schema['sameAs'] = $sameAs;
        }

        $offers = $this->serviceOffers();
        if (!empty($offers)) {
            $schema['hasOfferCatalog'] = [
                '@type'           => 'OfferCatalog',
                'name'            => 'SMM Panel Services',
                'itemListElement' => $offers,
            ];
        }

        return $schema;
    }

    /** Profil sosial dari config; hanya yang terisi. */
    public function socialProfiles($social): array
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

    /** Daftar grup kategori layanan aktif sebagai Offer. */
    public function serviceOffers(int $limit = 6): array
    {
        $groups = $this->activeGroupNames($limit);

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

    /**
     * Nama grup kategori yang punya minimal satu kategori berstatus aktif.
     * Grup penampung seperti "Other"/"E-Commerce" tidak layak jadi Service
     * di structured data, jadi disaring keluar.
     */
    public function activeGroupNames(int $limit = 6): array
    {
        $excluded = ['other', 'lainnya', 'e-commerce', 'ecommerce', 'uncategorized'];

        try {
            $groups = ServiceCategoryGroup::whereHas('serviceCategories', function ($query) {
                $query->where('status', 1);
            })
                ->orderByRaw('ISNULL(sort_number), sort_number ASC')
                ->pluck('name')
                ->all();
        } catch (\Throwable $e) {
            return [];
        }

        $groups = array_values(array_filter($groups, function ($name) use ($excluded) {
            return !in_array(mb_strtolower(trim((string) $name)), $excluded, true);
        }));

        return array_slice($groups, 0, $limit);
    }

    /** Jumlah layanan aktif (numberOfItems). */
    public function activeServiceCount(): int
    {
        try {
            return (int) Service::where('status', '1')->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** Schema halaman dengan LoginAction / RegisterAction. */
    public function authPage(string $path, string $pageName, string $actionType, string $actionName, string $description = ''): array
    {
        $url = $this->baseUrl() . $path;

        $schema = [
            '@context'   => 'https://schema.org',
            '@type'      => 'WebPage',
            '@id'        => $url . '#webpage',
            'url'        => $url,
            'name'       => $pageName,
            'inLanguage' => str_replace('_', '-', app()->getLocale()),
            'isPartOf'   => $this->website(),
            'about'      => ['@id' => $this->baseUrl() . '/#organization'],
            'potentialAction' => [
                '@type'         => $actionType,
                'name'          => $actionName,
                'target'        => [
                    '@type'          => 'EntryPoint',
                    'urlTemplate'   => $url,
                    'actionPlatform' => [
                        'http://schema.org/DesktopWebPlatform',
                        'http://schema.org/MobileWebPlatform',
                    ],
                ],
            ],
        ];

        if ($description !== '') {
            $schema['description'] = $description;
        }

        return $schema;
    }

    /** Schema CollectionPage + ItemList untuk halaman daftar layanan. */
    public function serviceCollectionPage(): array
    {
        $url     = $this->baseUrl() . '/services';
        $website = website_config('website');
        $name    = trim((string) data_get($website, 'name')) ?: (string) config('app.name');

        $groups = $this->activeGroupNames(100);

        $items = [];
        foreach (array_values($groups) as $index => $group) {
            $items[] = [
                '@type'    => 'ListItem',
                'position' => $index + 1,
                'item'     => [
                    '@type' => 'Service',
                    'name'  => $group,
                    'url'   => $url,
                ],
            ];
        }

        $schema = [
            '@context'   => 'https://schema.org',
            '@type'      => 'CollectionPage',
            '@id'        => $url . '#webpage',
            'url'        => $url,
            'name'       => 'Daftar Layanan - ' . $name,
            'description' => 'Daftar layanan ' . $name . ' untuk Instagram, TikTok, YouTube, Facebook, dan platform media sosial lainnya.',
            'inLanguage' => str_replace('_', '-', app()->getLocale()),
            'isPartOf'   => $this->website(),
            'about'      => ['@id' => $this->baseUrl() . '/#organization'],
        ];

        $schema['mainEntity'] = [
            '@type'          => 'ItemList',
            'name'           => 'Kategori Layanan',
            'numberOfItems'  => $this->activeServiceCount(),
            'itemListElement' => $items,
        ];

        return $schema;
    }
}
