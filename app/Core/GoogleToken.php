<?php
declare(strict_types=1);

/**
 * A Google access token from a stored refresh token.
 *
 * The YouTube Data API takes either an API key or an OAuth bearer
 * token; the endpoints and quota are the same. This exists because the
 * business supplied an OAuth client (consent screen already approved)
 * rather than an API key, and a refresh token obtained once through
 * that client is as permanent as a key: it mints hour-long access
 * tokens forever, without a browser, until revoked.
 *
 * GOOGLE_OAUTH_CLIENT_ID / _CLIENT_SECRET / _REFRESH_TOKEN live in the
 * environment next to the other credentials. The access token is cached
 * for the request only -- a CLI sweep runs minutes, tokens live an
 * hour, and persisting short-lived secrets to disk buys nothing.
 */
final class GoogleToken
{
    private static ?string $token = null;
    private static bool $tried = false;

    public static function available(): bool
    {
        return Env::get('GOOGLE_OAUTH_REFRESH_TOKEN', '') !== ''
            && Env::get('GOOGLE_OAUTH_CLIENT_ID', '') !== ''
            && Env::get('GOOGLE_OAUTH_CLIENT_SECRET', '') !== '';
    }

    public static function accessToken(): ?string
    {
        if (self::$tried) return self::$token;
        self::$tried = true;
        if (!self::available()) return null;

        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query([
                'client_id'     => Env::get('GOOGLE_OAUTH_CLIENT_ID', ''),
                'client_secret' => Env::get('GOOGLE_OAUTH_CLIENT_SECRET', ''),
                'refresh_token' => Env::get('GOOGLE_OAUTH_REFRESH_TOKEN', ''),
                'grant_type'    => 'refresh_token',
            ]),
        ]);
        $body = curl_exec($ch);
        curl_close($ch);

        $j = is_string($body) ? json_decode($body, true) : null;
        $t = is_array($j) ? (string)($j['access_token'] ?? '') : '';
        if ($t === '') {
            // Say why in the log; a silent null here reads as "no key"
            // on every screen and sends somebody to mint a key that
            // exists.
            error_log('GoogleToken: refresh failed: '
                . mb_substr(is_array($j) ? json_encode($j) : (string)$body, 0, 300));
            return self::$token = null;
        }
        return self::$token = $t;
    }
}
