<?php

/*
|--------------------------------------------------------------------------
| Source by jhonroot
|--------------------------------------------------------------------------
| * Facebook : https://fb.me/jhonroott
| * Whatsapp : https://wa.me/6285349680016
| * Telegram : https://t.me/jhonroott
| * Web      : www.jhonroot.dev
|--------------------------------------------------------------------------
*/

namespace App\Http\Controllers\Cronjob;

use App\Http\Controllers\Controller;
use App\Models\MobileNotification;

class MobileNotificationController extends Controller
{
    public function update()
    {
        $this->guardCronSecret();

        // Skema DB `smm` (wuzzuser) tidak punya kolom is_expired ->
        // semantik kedaluwarsa: hapus notifikasi is_used=0 yang dibuat sebelum hari ini.
        $deleted = MobileNotification::whereDate('created_at', '<', date('Y-m-d'))
            ->where('is_used', '0')
            ->delete();

        if ($deleted == 0) {
            return response('Tidak ada mutasi.', 200)->header('Content-Type', 'text/plain');
        }

        return response($deleted . ' mutasi kedaluwarsa dihapus.', 200)->header('Content-Type', 'text/plain');
    }

    /**
     * Guard secret fail-closed (pola sama dengan /cron/run/{secret}):
     * secret WAJIB via query ?secret= atau header X-Cron-Secret; secret
     * kosong di config (services.cron.secret) atau tanpa secret valid => 404.
     */
    private function guardCronSecret(): void
    {
        $expected = trim((string) config('services.cron.secret', ''));
        $given = trim((string) (request()->header('X-Cron-Secret') ?: request()->query('secret', '')));
        if ($expected === '' || $given === '' || !hash_equals($expected, $given)) abort(404);
    }
}
