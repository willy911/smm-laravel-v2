<?php

namespace Tests\Unit;

use App\Services\General\Service\ProviderServicesFetcher;
use PHPUnit\Framework\TestCase;

/**
 * Uji helper murni supportsDescriptionFetch() pada ProviderServicesFetcher
 * tanpa boot Laravel (tanpa DB/HTTP/model).
 */
class ProviderServicesFetcherDescriptionSupportTest extends TestCase
{
    public function test_endpoint_reliablesmm_generik_dianggap_support()
    {
        $this->assertTrue(ProviderServicesFetcher::supportsDescriptionFetch(
            (object) ['endpoint' => 'https://reliablesmm.com/api/v2']
        ));
    }

    public function test_endpoint_godofpanel_tanpa_skema_generik_dianggap_support()
    {
        $this->assertTrue(ProviderServicesFetcher::supportsDescriptionFetch(
            (object) ['endpoint' => 'godofpanel.com/api/v2']
        ));
    }

    public function test_endpoint_dengan_query_dan_fragment_generik_dianggap_support()
    {
        $this->assertTrue(ProviderServicesFetcher::supportsDescriptionFetch(
            (object) ['endpoint' => 'https://reliablesmm.com/api/v2?x=1#frag']
        ));
    }

    public function test_descriptions_scrape_aktif_dianggap_support_walau_endpoint_kosong()
    {
        $this->assertTrue(ProviderServicesFetcher::supportsDescriptionFetch(
            (object) [
                'descriptions_scrape' => (object) ['enabled' => true],
                'endpoint' => '',
            ]
        ));
    }

    public function test_descriptions_endpoint_aktif_dianggap_support_walau_endpoint_kosong()
    {
        $this->assertTrue(ProviderServicesFetcher::supportsDescriptionFetch(
            (object) [
                'descriptions_endpoint' => (object) ['enabled' => true],
                'endpoint' => '',
            ]
        ));
    }

    public function test_parse_response_description_terisi_dianggap_support_walau_endpoint_kosong()
    {
        $this->assertTrue(ProviderServicesFetcher::supportsDescriptionFetch(
            (object) [
                'parse_response' => (object) ['description' => 'description'],
                'endpoint' => '',
            ]
        ));
    }

    public function test_endpoint_tidak_valid_atau_kosong_dianggap_tidak_support()
    {
        $this->assertFalse(ProviderServicesFetcher::supportsDescriptionFetch((object) ['endpoint' => '']));
        $this->assertFalse(ProviderServicesFetcher::supportsDescriptionFetch((object) ['endpoint' => '   ']));
        $this->assertFalse(ProviderServicesFetcher::supportsDescriptionFetch((object) ['endpoint' => '/api/v2']));
        $this->assertFalse(ProviderServicesFetcher::supportsDescriptionFetch((object) ['endpoint' => 'ftp://example.com/api/v2']));
        $this->assertFalse(ProviderServicesFetcher::supportsDescriptionFetch((object) ['endpoint' => 'not a url']));
    }

    public function test_config_tanpa_endpoint_atau_blok_dianggap_tidak_support()
    {
        $this->assertFalse(ProviderServicesFetcher::supportsDescriptionFetch((object) []));
        $this->assertFalse(ProviderServicesFetcher::supportsDescriptionFetch(
            (object) ['descriptions_scrape' => (object) ['enabled' => false]]
        ));
    }

    public function test_config_non_object_dianggap_tidak_support()
    {
        $this->assertFalse(ProviderServicesFetcher::supportsDescriptionFetch(null));
        $this->assertFalse(ProviderServicesFetcher::supportsDescriptionFetch('https://reliablesmm.com/api/v2'));
        $this->assertFalse(ProviderServicesFetcher::supportsDescriptionFetch(['endpoint' => 'https://reliablesmm.com/api/v2']));
    }

    public function test_semua_sumber_mati_dan_endpoint_kosong_dianggap_tidak_support()
    {
        $this->assertFalse(ProviderServicesFetcher::supportsDescriptionFetch(
            (object) [
                'descriptions_endpoint' => (object) ['enabled' => false],
                'descriptions_scrape' => (object) ['enabled' => false],
                'parse_response' => (object) ['description' => ''],
                'endpoint' => '',
            ]
        ));
    }

    public function test_descriptions_endpoint_mati_tapi_endpoint_valid_generik_tetap_support()
    {
        $this->assertTrue(ProviderServicesFetcher::supportsDescriptionFetch(
            (object) [
                'descriptions_endpoint' => (object) ['enabled' => false],
                'endpoint' => 'https://reliablesmm.com/api/v2',
            ]
        ));
    }
}
