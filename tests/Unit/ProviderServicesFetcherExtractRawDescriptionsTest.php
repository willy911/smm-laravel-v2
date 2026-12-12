<?php

namespace Tests\Unit;

use App\Services\General\Service\ProviderServicesFetcher;
use PHPUnit\Framework\TestCase;

/**
 * Uji ProviderServicesFetcher::extractRawDescriptions() tanpa boot Laravel.
 *
 * Method yang diuji murni statis (tanpa database/HTTP/model), sehingga cukup
 * extends PHPUnit\Framework\TestCase polos. Boot aplikasi sengaja dihindari
 * karena ada bug pra-ada di routes/callback.php (Undefined property:
 * stdClass::$flazpay).
 */
class ProviderServicesFetcherExtractRawDescriptionsTest extends TestCase
{
    /**
     * Bangun config parse_response sederhana (stdClass) seperti dari DB.
     */
    private function parseResponse(?string $id, ?string $description): object
    {
        $parseResponse = new \stdClass();
        $parseResponse->id = $id;
        $parseResponse->description = $description;

        return $parseResponse;
    }

    public function test_tanpa_description_path_semua_id_masuk_dengan_nilai_null()
    {
        $parseResponse = $this->parseResponse('service', null);

        $services = [
            (object) ['service' => 591, 'description' => 'Tidak boleh dipakai'],
            (object) ['service' => 592, 'description' => 'Tidak boleh dipakai juga'],
        ];

        $raw = ProviderServicesFetcher::extractRawDescriptions($parseResponse, $services);

        $this->assertSame([591 => null, 592 => null], $raw);
    }

    public function test_dengan_description_path_mengambil_dari_data_get_dan_melewati_tanpa_id()
    {
        $parseResponse = $this->parseResponse('service', 'description');

        $services = [
            (object) ['service' => 591, 'description' => 'Isi 591'],
            (object) ['service' => null, 'description' => 'Tanpa id'],
            (object) ['service' => 0, 'description' => 'Id nol juga dilewati'],
            (object) ['service' => 593, 'description' => null],
        ];

        $raw = ProviderServicesFetcher::extractRawDescriptions($parseResponse, $services);

        $this->assertSame([591 => 'Isi 591', 593 => null], $raw);
    }

    public function test_parse_texts_diterapkan_dan_deskripsi_null_menjadi_string_kosong()
    {
        $parseResponse = $this->parseResponse('service', 'description');

        $services = [
            (object) ['service' => 591, 'description' => 'Kontak jhondelton untuk order'],
            (object) ['service' => 592, 'description' => null],
        ];

        $parseTexts = [
            (object) ['from' => 'jhondelton', 'to' => 'jhonroot.dev'],
        ];

        $raw = ProviderServicesFetcher::extractRawDescriptions($parseResponse, $services, $parseTexts);

        $this->assertSame('Kontak jhonroot.dev untuk order', $raw[591]);
        // Ada minimal satu replace -> null menjadi ''.
        $this->assertSame('', $raw[592]);
    }

    public function test_tanpa_parse_texts_deskripsi_null_tetap_null()
    {
        $parseResponse = $this->parseResponse('service', 'description');

        $services = [
            (object) ['service' => 591, 'description' => null],
        ];

        $this->assertSame([591 => null], ProviderServicesFetcher::extractRawDescriptions($parseResponse, $services));
        $this->assertSame([591 => null], ProviderServicesFetcher::extractRawDescriptions($parseResponse, $services, []));
        $this->assertSame([591 => null], ProviderServicesFetcher::extractRawDescriptions($parseResponse, $services, null));
    }

    public function test_only_ids_memfilter_dengan_perbandingan_loose()
    {
        $parseResponse = $this->parseResponse('service', 'description');

        $services = [
            (object) ['service' => 591, 'description' => 'Masuk karena string "591"'],
            (object) ['service' => 592, 'description' => 'Tidak masuk'],
        ];

        // '591' (string) harus cocok dengan id integer 591 (in_array loose).
        $raw = ProviderServicesFetcher::extractRawDescriptions($parseResponse, $services, null, ['591']);

        $this->assertSame([591 => 'Masuk karena string "591"'], $raw);
    }

    public function test_path_description_null_atau_kosong_tidak_memakai_seluruh_objek()
    {
        $services = [
            (object) ['service' => 591, 'description' => 'Isi asli'],
        ];

        foreach ([null, ''] as $descriptionPath) {
            $raw = ProviderServicesFetcher::extractRawDescriptions(
                $this->parseResponse('service', $descriptionPath),
                $services
            );

            // Regresi data_get($obj, null) akan mengembalikan SELURUH objek.
            $this->assertArrayHasKey(591, $raw);
            $this->assertNotSame($services[0], $raw[591]);
            $this->assertFalse(is_array($raw[591]));
            $this->assertFalse(is_object($raw[591]));
            $this->assertNull($raw[591]);
        }
    }

    public function test_parse_texts_boleh_array_asosiatif_maupun_object()
    {
        $parseResponse = $this->parseResponse('service', 'description');

        $services = [
            (object) ['service' => 591, 'description' => 'hubungi jhondelton'],
            (object) ['service' => 592, 'description' => 'kontak jhondelton'],
        ];

        // Campuran array asosiatif dan object dalam satu parseTexts.
        $parseTexts = [
            ['from' => 'jhondelton', 'to' => 'jhonroot.dev'],
            (object) ['from' => 'kontak', 'to' => 'chat'],
        ];

        $raw = ProviderServicesFetcher::extractRawDescriptions($parseResponse, $services, $parseTexts);

        $this->assertSame('hubungi jhonroot.dev', $raw[591]);
        $this->assertSame('chat jhonroot.dev', $raw[592]);
    }

    public function test_services_traversable_dan_tanpa_id_path_menghasilkan_map_kosong()
    {
        // Tanpa path id, $serviceId selalu null sehingga semua layanan dilewati.
        $parseResponse = $this->parseResponse(null, 'description');

        $services = new \ArrayIterator([
            (object) ['service' => 591, 'description' => 'Isi'],
        ]);

        $this->assertSame([], ProviderServicesFetcher::extractRawDescriptions($parseResponse, $services));
    }
}
