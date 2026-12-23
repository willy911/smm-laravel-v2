<?php

namespace Tests\Unit;

use App\Services\General\Service\ProviderResponseParser;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Http\Client\Response;
use PHPUnit\Framework\TestCase;

/**
 * Uji ProviderResponseParser tanpa boot Laravel: memastikan parsing ID tetap
 * bekerja untuk respons ber-root objek maupun ber-root array (Perfect Panel v2).
 */
class ProviderResponseParserTest extends TestCase
{
    public function test_objek_root_mengembalikan_nilai_path()
    {
        $this->assertSame(
            421257,
            ProviderResponseParser::extract((object) ['refill' => 421257], 'refill')
        );
    }

    public function test_root_array_objek_perfect_panel_cancel_mengembalikan_id()
    {
        $payload = json_decode('[{"order":80129951,"cancel":3647715}]');

        $this->assertSame(3647715, ProviderResponseParser::extract($payload, 'cancel'));
    }

    public function test_root_array_asosiatif_hasil_decode_true_mengembalikan_id()
    {
        $payload = json_decode('[{"order":1,"cancel":99}]', true);

        $this->assertSame(99, ProviderResponseParser::extract($payload, 'cancel'));
    }

    public function test_path_bertingkat_pada_objek_root()
    {
        $payload = (object) ['data' => (object) ['cancel' => 77]];

        $this->assertSame(77, ProviderResponseParser::extract($payload, 'data.cancel'));
    }

    public function test_path_bertingkat_pada_elemen_list()
    {
        $payload = [['data' => ['cancel' => 55]]];

        $this->assertSame(55, ProviderResponseParser::extract($payload, 'data.cancel'));
    }

    public function test_list_multi_elemen_mengembalikan_elemen_pertama_yang_punya_path()
    {
        $payload = [
            ['order' => 1],
            ['order' => 2, 'cancel' => 321],
        ];

        $this->assertSame(321, ProviderResponseParser::extract($payload, 'cancel'));
    }

    public function test_list_multi_elemen_melewati_nilai_null_menuju_elemen_berikutnya()
    {
        $payload = [
            ['cancel' => null],
            (object) ['cancel' => 8],
        ];

        $this->assertSame(8, ProviderResponseParser::extract($payload, 'cancel'));
    }

    public function test_nilai_falsy_nol_valid_dikembalikan_bukan_null()
    {
        $this->assertSame(0, ProviderResponseParser::extract(['cancel' => 0], 'cancel'));
        $this->assertSame('0', ProviderResponseParser::extract((object) ['cancel' => '0'], 'cancel'));
        $this->assertSame(0, ProviderResponseParser::extract([['cancel' => 0]], 'cancel'));
    }

    public function test_path_kosong_null_atau_whitespace_menghasilkan_null()
    {
        $payload = ['cancel' => 123];

        $this->assertNull(ProviderResponseParser::extract($payload, ''));
        $this->assertNull(ProviderResponseParser::extract($payload, '   '));
        $this->assertNull(ProviderResponseParser::extract($payload, null));
    }

    public function test_path_tidak_ada_menghasilkan_null()
    {
        $this->assertNull(ProviderResponseParser::extract((object) ['refill' => 421257], 'cancel'));
        $this->assertNull(ProviderResponseParser::extract([['order' => 1]], 'cancel'));
    }

    public function test_payload_skalar_menghasilkan_null()
    {
        $this->assertNull(ProviderResponseParser::extract('ok', 'cancel'));
        $this->assertNull(ProviderResponseParser::extract(123, 'cancel'));
        $this->assertNull(ProviderResponseParser::extract(null, 'cancel'));
    }

    public function test_extract_from_response_root_array_mengembalikan_id()
    {
        $response = new Response(
            new GuzzleResponse(
                200,
                ['Content-Type' => 'application/json'],
                '[{"order":1,"cancel":2}]'
            )
        );

        $this->assertSame(2, ProviderResponseParser::extractFromResponse($response, 'cancel'));
    }

    public function test_extract_from_response_root_objek_mengembalikan_id()
    {
        $response = new Response(
            new GuzzleResponse(
                200,
                ['Content-Type' => 'application/json'],
                '{"refill":421257}'
            )
        );

        $this->assertSame(421257, ProviderResponseParser::extractFromResponse($response, 'refill'));
    }

    public function test_extract_id_root_array_perfect_panel_sukses_mengembalikan_id()
    {
        $payload = json_decode('[{"order":80129951,"cancel":3647715}]');

        $this->assertSame(3647715, ProviderResponseParser::extractId($payload, 'cancel'));
    }

    public function test_extract_id_error_object_perfect_panel_menghasilkan_null()
    {
        $payload = json_decode('[{"order":80129951,"cancel":{"error":"Incorrect order ID"}}]');

        $this->assertNull(ProviderResponseParser::extractId($payload, 'cancel'));
    }

    public function test_extract_id_asosiatif_error_object_menghasilkan_null()
    {
        $this->assertNull(
            ProviderResponseParser::extractId(
                ['cancel' => ['error' => 'Incorrect order ID']],
                'cancel'
            )
        );
    }

    public function test_extract_id_root_object_error_menghasilkan_null()
    {
        $payload = (object) ['cancel' => (object) ['error' => 'x']];

        $this->assertNull(ProviderResponseParser::extractId($payload, 'cancel'));
    }

    public function test_extract_id_string_dengan_spasi_di_trim()
    {
        $this->assertSame('3647715', ProviderResponseParser::extractId(['cancel' => ' 3647715 '], 'cancel'));
    }

    public function test_extract_id_string_kosong_atau_spasi_menghasilkan_null()
    {
        $this->assertNull(ProviderResponseParser::extractId(['cancel' => '   '], 'cancel'));
        $this->assertNull(ProviderResponseParser::extractId(['cancel' => ''], 'cancel'));
    }

    public function test_extract_id_bool_dan_null_menghasilkan_null()
    {
        $this->assertNull(ProviderResponseParser::extractId(['cancel' => true], 'cancel'));
        $this->assertNull(ProviderResponseParser::extractId(['cancel' => null], 'cancel'));
    }

    public function test_extract_id_path_kosong_whitespace_atau_null_menghasilkan_null()
    {
        $payload = ['cancel' => 3647715];

        $this->assertNull(ProviderResponseParser::extractId($payload, ''));
        $this->assertNull(ProviderResponseParser::extractId($payload, '   '));
        $this->assertNull(ProviderResponseParser::extractId($payload, null));
    }

    public function test_extract_id_root_object_mengembalikan_id()
    {
        $this->assertSame(
            421257,
            ProviderResponseParser::extractId((object) ['refill' => 421257], 'refill')
        );
    }
}
