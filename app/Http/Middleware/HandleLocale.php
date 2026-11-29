<?php

namespace App\Http\Middleware;

use App\Models\Locale;
use Closure;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Session;

class HandleLocale
{
    public function handle($request, Closure $next)
    {
        $defaultLocale = config('app.locale');

        $activeLocales = Cache::get('locales');
        if (!$activeLocales) {
            $activeLocales = Locale::where('status', '1')->get();
            Cache::put('locales', $activeLocales, now()->addHours(6));
        }
        $activeLocales = collect($activeLocales);

        $locale = $request->cookie('locale');
        if (!$locale || !$activeLocales->firstWhere('locale', $locale)) {
            $locale = $defaultLocale;
            if (!$activeLocales->firstWhere('locale', $defaultLocale)) {
                $locale = $activeLocales->first()?->locale ?? $defaultLocale;
            }
            Cookie::queue(
                Cookie::make('locale', $locale, 60 * 24 * 365 * 5)
            );
        }

        App::setLocale($locale);

        $guard = $request->route()->named('admin.*') ? 'admin' : 'web';
        $user  = auth($guard)->user();
        if ($user && $user->locale && $locale !== $user->locale->locale) {
            $getLocale = $activeLocales->firstWhere('locale', $locale);
            if ($getLocale) {
                $user->update([
                    'locale_id' => $getLocale->id,
                ]);
            }
        }
        return $next($request);
    }
}
