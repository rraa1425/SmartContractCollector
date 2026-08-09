<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    /**
     * Locales supported by the interface.
     *
     * @var array<int, string>
     */
    private const SUPPORTED_LOCALES = ['ar', 'en'];

    /**
     * Default locale when none is stored in the session yet.
     */
    private const DEFAULT_LOCALE = 'ar';

    /**
     * Apply the session-stored interface locale (Arabic by default) to every
     * web request, so the chosen language persists across page navigation
     * without requiring authentication.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->session()->get('locale', self::DEFAULT_LOCALE);

        if (! in_array($locale, self::SUPPORTED_LOCALES, true)) {
            $locale = self::DEFAULT_LOCALE;
        }

        App::setLocale($locale);

        return $next($request);
    }
}
