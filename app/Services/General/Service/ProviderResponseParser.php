<?php

namespace App\Services\General\Service;

use Illuminate\Http\Client\Response;

/**
 * Helper parsing respons API provider berdasarkan path `parse_response`.
 *
 * Sebagian provider (mis. Perfect Panel v2) mengembalikan respons ber-root
 * ARRAY JSON, bukan objek, contoh:
 *
 *     [{"order":80129951,"cancel":3647715}]
 *
 * `data_get($payload, 'cancel')` pada root array tersebut mengembalikan null
 * karena key `cancel` berada di dalam elemen list. Helper ini mempertahankan
 * perilaku lama untuk respons ber-root objek (mis. `{"refill":421257}`), lalu
 * fallback menelusuri elemen list untuk mencari nilai non-null pertama.
 */
class ProviderResponseParser
{
    /**
     * Ambil nilai dari payload provider berdasarkan path yang dikonfigurasi.
     *
     * Urutan pencarian:
     * 1. `data_get($payload, $path)` langsung — perilaku lama untuk root objek
     *    (`{"refill":421257}` dengan path `refill` menghasilkan 421257).
     * 2. Bila hasilnya null dan `$payload` adalah daftar berindeks
     *    (`array_is_list`), coba `data_get($item, $path)` untuk tiap elemen
     *    dan kembalikan nilai non-null pertama yang ditemukan. Ini menangani
     *    root list Perfect Panel v2, mis.
     *    `[{"order":80129951,"cancel":3647715}]` dengan path `cancel`.
     * 3. Selain itu null.
     *
     * Path kosong/null sengaja mengembalikan null agar `data_get($payload, null)`
     * tidak mengembalikan seluruh payload.
     *
     * @param  mixed       $payload  Payload hasil decode JSON (array/object).
     * @param  string|null $path     Path `parse_response` (mis. `cancel`, `data.cancel`).
     * @return mixed                 Nilai yang ditemukan atau null bila tidak ada.
     */
    public static function extract(mixed $payload, ?string $path): mixed
    {
        if (!is_string($path) || trim($path) === '') {
            return null;
        }

        if (!is_array($payload) && !is_object($payload)) {
            return null;
        }

        $path = trim($path);

        $value = data_get($payload, $path);
        if ($value !== null) {
            return $value;
        }

        if (is_array($payload) && array_is_list($payload)) {
            foreach ($payload as $item) {
                if (!is_array($item) && !is_object($item)) {
                    continue;
                }

                $itemValue = data_get($item, $path);
                if ($itemValue !== null) {
                    return $itemValue;
                }
            }
        }

        return null;
    }

    /**
     * Ambil ID (cancel/refill) yang aman disimpan ke kolom string.
     *
     * Provider Perfect Panel v2 dapat membalas HTTP 200 dengan objek error
     * per-pesanan, mis. `[{"order":1,"cancel":{"error":"Incorrect order ID"}}]`.
     * `extract()` akan mengembalikan objek tersebut; nilai non-skalar BUKAN ID
     * sehingga harus dianggap tidak ada (null) agar pemanggil masuk jalur gagal,
     * bukan menyisipkan objek ke kolom varchar (PDO: Object of class stdClass
     * could not be converted to string).
     *
     * @return int|string|null
     */
    public static function extractId(mixed $payload, ?string $path): int|string|null
    {
        $value = static::extract($payload, $path);

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            $value = trim($value);

            return $value === '' ? null : $value;
        }

        return null;
    }

    /**
     * Ambil nilai dari respons HTTP Laravel menggunakan object()-nya.
     */
    public static function extractFromResponse(Response $response, ?string $path): mixed
    {
        return static::extract($response->object(), $path);
    }
}
