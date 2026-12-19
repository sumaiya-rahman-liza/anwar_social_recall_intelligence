<?php
declare(strict_types=1);

/**
 * The one place this portal talks to the outside world.
 *
 * Everything funnels through here so that rate limits, retries and
 * timeouts are decided once. The platforms all throttle, and they
 * throttle differently:
 *
 *   YouTube    bills in quota units, not calls -- 10,000 a day, and a
 *              search costs 100 of them while a channel read costs 1.
 *              Running out is silent until every call 403s, so
 *              YouTubeCollector counts units and stops itself.
 *   Instagram  roughly 200 calls an hour per connected user.
 *   Facebook   per-app and per-Page sliding windows.
 *
 * A 429 or a 5xx is retried with a widening wait; a 4xx is not,
 * because asking the same wrong question again just burns quota.
 */
final class Http
{
    public const UA = 'AnwarSocialListening/1.0 (+https://mkt.a1polymer.net)';

    /** @return array{status:int, body:string, json:?array, error:string} */
    public static function get(string $url, array $headers = [], int $tries = 3): array
    {
        $wait = 1;
        $last = ['status' => 0, 'body' => '', 'json' => null, 'error' => 'not attempted'];

        for ($i = 0; $i < max(1, $tries); $i++) {
            $last = self::once($url, $headers);

            // worth another go
            if ($last['status'] === 429 || $last['status'] >= 500 || $last['status'] === 0) {
                if ($i < $tries - 1) {
                    sleep($wait);
                    $wait *= 2;
                    continue;
                }
            }
            break;
        }
        return $last;
    }

    private static function once(string $url, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => Env::int('HTTP_TIMEOUT', 30),
            CURLOPT_USERAGENT      => self::UA,
            CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $headers),
            // The marketing box is Windows + BT-Panel and its curl CA
            // bundle is not always current. HTTP_CA_BUNDLE in .env
            // points at a cacert.pem when that bites. Verification is
            // never switched off: these calls carry API keys.
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($ca = Env::get('HTTP_CA_BUNDLE', '')) {
            curl_setopt($ch, CURLOPT_CAINFO, $ca);
        }

        $body   = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err    = curl_error($ch);
        curl_close($ch);

        $body = is_string($body) ? $body : '';
        $json = null;
        if ($body !== '') {
            $d = json_decode($body, true);
            if (is_array($d)) $json = $d;
        }

        return [
            'status' => $status,
            'body'   => $body,
            'json'   => $json,
            'error'  => $err !== '' ? $err : self::apiError($json, $status),
        ];
    }

    /**
     * Platforms bury the real reason in the body. Surfacing it is the
     * difference between "the key is wrong" and "you are out of quota",
     * which look identical from the status code alone.
     */
    private static function apiError(?array $json, int $status): string
    {
        if ($json !== null) {
            if (isset($json['error']['message'])) {
                $m = (string)$json['error']['message'];
                $code = $json['error']['code'] ?? null;
                $reason = $json['error']['errors'][0]['reason'] ?? null;
                if ($reason === 'quotaExceeded') {
                    return 'YouTube daily quota is spent. It resets at midnight Pacific time (14:00 Dhaka).';
                }
                if ((int)$code === 190) {
                    return 'The access token is dead. Reconnect the account. (' . $m . ')';
                }
                return $m . ($code !== null ? " (code $code)" : '');
            }
            if (isset($json['error_description'])) return (string)$json['error_description'];
        }
        if ($status >= 400) return "HTTP $status";
        return '';
    }

    public static function url(string $base, array $params): string
    {
        return $base . (str_contains($base, '?') ? '&' : '?')
             . http_build_query(array_filter($params, static fn($v) => $v !== null && $v !== ''));
    }
}
