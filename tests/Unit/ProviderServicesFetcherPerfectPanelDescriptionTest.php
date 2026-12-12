<?php

namespace Tests\Unit;

use App\Services\General\Service\ProviderServicesFetcher;
use PHPUnit\Framework\TestCase;

/**
 * Uji dua helper murni PerfectPanel pada ProviderServicesFetcher tanpa boot Laravel:
 * buildPerfectPanelDescriptionUrlTemplate() dan isPerfectPanelDescriptionPayload().
 *
 * Kedua method yang diuji murni statis (tanpa database/HTTP/model), sehingga cukup
 * extends PHPUnit\Framework\TestCase polos. Boot aplikasi sengaja dihindari
 * karena ada bug pra-ada di routes/callback.php (Undefined property:
 * stdClass::$flazpay).
 */
class ProviderServicesFetcherPerfectPanelDescriptionTest extends TestCase
{
    public function test_build_template_https_menghapus_path_dan_menambah_suffix_services()
    {
        $this->assertSame(
            'https://godofpanel.com/services/get-service-description/{id}',
            ProviderServicesFetcher::buildPerfectPanelDescriptionUrlTemplate('https://godofpanel.com/api/v2')
        );
    }

    public function test_build_template_http_mempertahankan_port_dan_membuang_query_fragment()
    {
        $this->assertSame(
            'http://example.com:8080/services/get-service-description/{id}',
            ProviderServicesFetcher::buildPerfectPanelDescriptionUrlTemplate('http://example.com:8080/api/v2?x=1#frag')
        );
    }

    public function test_build_template_tanpa_skema_diperlakukan_sebagai_https()
    {
        $this->assertSame(
            'https://godofpanel.com/services/get-service-description/{id}',
            ProviderServicesFetcher::buildPerfectPanelDescriptionUrlTemplate('godofpanel.com/api/v2')
        );
    }

    public function test_build_template_null_dan_string_kosong_menghasilkan_null()
    {
        $this->assertNull(ProviderServicesFetcher::buildPerfectPanelDescriptionUrlTemplate(null));
        $this->assertNull(ProviderServicesFetcher::buildPerfectPanelDescriptionUrlTemplate(''));
        $this->assertNull(ProviderServicesFetcher::buildPerfectPanelDescriptionUrlTemplate('   '));
    }

    public function test_build_template_path_relativ_menghasilkan_null()
    {
        $this->assertNull(ProviderServicesFetcher::buildPerfectPanelDescriptionUrlTemplate('/api/v2'));
    }

    public function test_build_template_skema_selain_http_https_menghasilkan_null()
    {
        $this->assertNull(ProviderServicesFetcher::buildPerfectPanelDescriptionUrlTemplate('ftp://example.com/api/v2'));
    }

    public function test_build_template_whitespace_di_sekitar_url_valid_tetap_diterima()
    {
        $this->assertSame(
            'https://godofpanel.com/services/get-service-description/{id}',
            ProviderServicesFetcher::buildPerfectPanelDescriptionUrlTemplate('  https://godofpanel.com/api/v2  ')
        );
    }

    public function test_build_template_userinfo_dibuang()
    {
        $this->assertSame(
            'https://godofpanel.com/services/get-service-description/{id}',
            ProviderServicesFetcher::buildPerfectPanelDescriptionUrlTemplate('https://user:pass@godofpanel.com/api/v2')
        );
    }

    public function test_build_template_host_kosong_menghasilkan_null()
    {
        $this->assertNull(ProviderServicesFetcher::buildPerfectPanelDescriptionUrlTemplate('https:///api/v2'));
    }

    public function test_payload_description_string_menghasilkan_true()
    {
        $this->assertTrue(ProviderServicesFetcher::isPerfectPanelDescriptionPayload(['description' => 'Isi']));
    }

    public function test_payload_description_null_menghasilkan_true()
    {
        $this->assertTrue(ProviderServicesFetcher::isPerfectPanelDescriptionPayload(['description' => null]));
    }

    public function test_payload_description_string_kosong_menghasilkan_true()
    {
        $this->assertTrue(ProviderServicesFetcher::isPerfectPanelDescriptionPayload(['description' => '']));
    }

    public function test_payload_tanpa_key_description_menghasilkan_false()
    {
        $this->assertFalse(ProviderServicesFetcher::isPerfectPanelDescriptionPayload([]));
        $this->assertFalse(ProviderServicesFetcher::isPerfectPanelDescriptionPayload(['desc' => 'x']));
    }

    public function test_payload_description_array_menghasilkan_false()
    {
        $this->assertFalse(ProviderServicesFetcher::isPerfectPanelDescriptionPayload(['description' => ['x']]));
    }

    public function test_payload_description_integer_menghasilkan_false()
    {
        $this->assertFalse(ProviderServicesFetcher::isPerfectPanelDescriptionPayload(['description' => 123]));
    }

    public function test_payload_string_json_mentah_menghasilkan_false()
    {
        $this->assertFalse(ProviderServicesFetcher::isPerfectPanelDescriptionPayload('{"description":"x"}'));
    }

    public function test_payload_null_menghasilkan_false()
    {
        $this->assertFalse(ProviderServicesFetcher::isPerfectPanelDescriptionPayload(null));
    }
}
