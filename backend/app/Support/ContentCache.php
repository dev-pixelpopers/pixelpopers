<?php

namespace App\Support;

use App\Models\Setting;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Caches public API responses and drops them all whenever content changes.
 *
 * Every cached response key carries a version number; bumping the version
 * (on any content save or delete) makes every old entry unreachable at once,
 * which works on every cache store — no tags needed.
 *
 * After a bump it also pings the frontend's on-demand revalidation endpoint,
 * when one is configured under Site Settings → Frontend, so the Next.js site
 * re-renders with the new content instead of waiting for its cache to expire.
 */
class ContentCache
{
    private const VERSION_KEY = 'content-cache-version';

    private const TTL_SECONDS = 3600;

    private static bool $revalidateQueued = false;

    public static function remember(string $key, Closure $callback): mixed
    {
        return Cache::remember(self::key($key), self::TTL_SECONDS, $callback);
    }

    public static function bust(): void
    {
        Cache::forever(self::VERSION_KEY, self::version() + 1);

        // Several models can change in one request (a save plus its sections):
        // ping the frontend once, after the response is sent.
        if (! self::$revalidateQueued) {
            self::$revalidateQueued = true;
            app()->terminating(fn () => self::revalidateFrontend());
        }
    }

    private static function key(string $key): string
    {
        return 'api:v'.self::version().':'.$key;
    }

    private static function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 1);
    }

    /**
     * The admin's "Refresh website" button: drops the API cache and asks the
     * website to rebuild every page now (not just the ones using CMS data).
     *
     * @return array{ok: bool, message: string}
     */
    public static function refreshFrontend(): array
    {
        Cache::forever(self::VERSION_KEY, self::version() + 1);
        $url = (string) Setting::get('frontend_revalidate_url', '');
        $secret = (string) Setting::get('frontend_revalidate_secret', '');
        if ($url === '' || $secret === '') {
            return ['ok' => false, 'message' => 'Add the website’s revalidation URL and shared secret in Site settings → Frontend first.'];
        }

        try {
            $response = Http::timeout(15)->withHeaders(['x-revalidate-secret' => $secret])->post($url, ['tag' => 'cms', 'all' => true]);
        } catch (Throwable $exception) {
            return ['ok' => false, 'message' => 'Couldn’t reach the website: '.$exception->getMessage()];
        }

        return match (true) {
            $response->successful() => ['ok' => true, 'message' => 'Every page and the sitemap will be rebuilt with the latest content on their next visit.'],
            $response->status() === 401 => ['ok' => false, 'message' => 'The website rejected the shared secret. It must match REVALIDATE_SECRET in the website’s environment.'],
            default => ['ok' => false, 'message' => 'The website answered with an error (HTTP '.$response->status().').'],
        };
    }

    private static function revalidateFrontend(): void
    {
        self::$revalidateQueued = false;
        $url = (string) Setting::get('frontend_revalidate_url', '');
        $secret = (string) Setting::get('frontend_revalidate_secret', '');

        if ($url === '' || $secret === '') {
            return;
        }

        try {
            Http::timeout(5)->withHeaders(['x-revalidate-secret' => $secret])->post($url, ['tag' => 'cms']);
        } catch (Throwable $exception) {
            Log::warning('Frontend revalidation failed.', ['error' => $exception->getMessage()]);
        }
    }
}
