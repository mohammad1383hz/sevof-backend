<?php

namespace App\Services\Wp\Concerns;

use App\Models\SiteConnection;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Laravel -> WordPress, directly (Sevof has no relay). Survives CDN cookie challenges and the
 * site's own http→https / www redirects, strips a BOM before the JSON, and turns an HTTP error
 * response into a real [status, body] instead of a transport failure.
 * The using class provides sendDirect(), returning [status, body, error|null].
 */
trait SwitchesWpRoute
{
    protected function sendOverWorkingRoute(SiteConnection $connection, string $url, string $method, array $headers, string $body): array
    {
        return $this->sendOverRoute($url, $method, $headers, $body);
    }

    private function sendOverRoute(string $url, string $method, array $headers, string $body): array
    {
        try {
            $result = $this->sendDirect($url, $method, $headers, $body);
        } catch (\Illuminate\Http\Client\RequestException $e) {
            // the site did answer (e.g. an HTML page with 401): that is a real response, not a lost connection;
            // otherwise SEO Doctor treated the whole site as unreachable and stopped
            $result = [$e->response->status(), $e->response->body(), null];
        } catch (Throwable $e) {
            return [0, null, $e->getMessage()];
        }

        // a BOM printed by some theme/plugin file before the JSON breaks json_decode (karenprint.com)
        if (is_string($result[1] ?? null)) {
            $result[1] = (string) preg_replace('/^(?:\xEF\xBB\xBF|\s)+/', '', $result[1]);
        }

        return $result;
    }

    /**
     * Direct request that survives what sits in front of WordPress: a CDN cookie challenge
     * (ArvanCloud answers 307 to the same URL with Set-Cookie) and the site's own http→https
     * or www redirect. At most two hops and only within the same site, because the request
     * carries the site's signed headers.
     *
     * @return array{0:int, 1:string, 2:null}
     */
    protected function directRequest(string $url, string $method, array $headers, string $body, int $timeout, int $connectTimeout = 10): array
    {
        $jar = new CookieJar;

        for ($hop = 0; $hop <= 2; $hop++) {
            $request = Http::withHeaders($headers)
                ->withOptions(['allow_redirects' => false, 'cookies' => $jar])
                ->connectTimeout($connectTimeout)
                ->timeout($timeout);

            if ($body !== '') {
                $request = $request->withBody($body, 'application/json');
            }

            $response = $request->send(strtoupper($method), $url);
            $next = self::sameSiteRedirect($url, $response, $jar->count() > 0);

            if ($next === null) {
                break;
            }

            $url = $next;
        }

        return [$response->status(), $response->body(), null];
    }

    /** Where a 301/302/307/308 of the same site points to; null for another site or a pointless loop. */
    public static function sameSiteRedirect(string $url, Response $response, bool $hasCookies): ?string
    {
        $location = trim((string) $response->header('Location'));

        if (! in_array($response->status(), [301, 302, 307, 308], true) || $location === '') {
            return null;
        }

        $from = parse_url($url);
        if (! preg_match('#^https?://#i', $location)) {
            $origin = $from['scheme'].'://'.$from['host'].(isset($from['port']) ? ':'.$from['port'] : '');
            $location = str_starts_with($location, '/') ? $origin.$location : rtrim($origin.dirname($from['path'] ?? '/'), '/').'/'.$location;
        }

        $to = parse_url($location);
        $site = fn (array $p) => preg_replace('/^www\./', '', strtolower((string) ($p['host'] ?? '')));

        if (! in_array(strtolower((string) ($to['scheme'] ?? '')), ['http', 'https'], true) || $site($to) === '' || $site($to) !== $site($from)) {
            return null;
        }

        // the same URL again only makes sense when the redirect set a cookie (CDN challenge)
        return ($location !== $url || $hasCookies) ? $location : null;
    }

    /**
     * True only when WordPress certainly never ran the request, so sending it again (even an article
     * POST) cannot publish twice: the TCP connection never opened, or the host firewall answered 403
     * with its own page. A read timeout after connecting is NOT a block: the post may already exist.
     */
    public static function blockedBeforeWordPress(array $result, string $method = 'POST'): bool
    {
        [$status, $body, $error] = $result + [0, null, null];

        if ($error !== null) {
            return (bool) preg_match('/cURL error (6|7):|Connection timed out after|Failed to connect|Could not resolve host|Connection refused/i', (string) $error);
        }

        if ((int) $status !== 403) {
            return false;
        }

        // WordPress REST errors (the plugin's own 403s included) are JSON with a "code" key
        $json = json_decode((string) $body, true);

        return ! (is_array($json) && isset($json['code']));
    }
}
