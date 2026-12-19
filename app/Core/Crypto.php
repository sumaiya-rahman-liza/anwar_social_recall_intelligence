<?php
declare(strict_types=1);

/**
 * Sealing API keys at rest.
 *
 * Same wire format as the marketing app's FacebookGraph -- 'v1:' plus
 * base64(iv . tag . ciphertext), AES-256-GCM -- so a value moved
 * between the two databases stays readable and there is one format to
 * remember rather than two.
 *
 * What goes in here: the YouTube Data API key, the Instagram user
 * token. What does NOT: Facebook Page tokens. Those stay in
 * aop_mkt.dm_pages where the marketing app already keeps them sealed;
 * this portal reads the numbers through that app and never holds a
 * second copy of a Page credential.
 *
 * SL_KEY in .env is the key. Unset, one is generated into
 * storage/keys/social.key on first use -- which works until a deploy
 * wipes storage/ and every sealed value becomes unreadable. Set it
 * BEFORE anyone saves a key; the marketing app learned this the same way.
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';

    private static function key(): string
    {
        $raw = Env::get('SL_KEY', '');
        if ($raw !== '') {
            // a hex or base64 key is used as given; anything else is hashed
            if (preg_match('/^[0-9a-f]{64}$/i', $raw)) return (string)hex2bin($raw);
            $b = base64_decode($raw, true);
            if ($b !== false && strlen($b) === 32) return $b;
            return hash('sha256', $raw, true);
        }

        $file = SL_ROOT . '/storage/keys/social.key';
        if (is_readable($file)) {
            $k = trim((string)file_get_contents($file));
            if ($k !== '') return hash('sha256', $k, true);
        }
        if (!is_dir(dirname($file))) @mkdir(dirname($file), 0770, true);
        $k = bin2hex(random_bytes(32));
        file_put_contents($file, $k, LOCK_EX);
        @chmod($file, 0600);
        error_log('Crypto: generated storage/keys/social.key. Copy it into SL_KEY in .env '
                . 'before this directory is ever wiped.');
        return hash('sha256', $k, true);
    }

    public static function seal(string $plain): string
    {
        $iv  = random_bytes(12);
        $tag = '';
        $ct  = openssl_encrypt($plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) throw new RuntimeException('Could not seal the value.');
        return 'v1:' . base64_encode($iv . $tag . $ct);
    }

    /** Null, not an exception, when a value cannot be opened: a key
     *  changed under us is an operational fact the caller reports, not
     *  a crash. */
    public static function open(?string $sealed): ?string
    {
        if ($sealed === null || !str_starts_with($sealed, 'v1:')) return null;
        $raw = base64_decode(substr($sealed, 3), true);
        if ($raw === false || strlen($raw) < 29) return null;
        $plain = openssl_decrypt(
            substr($raw, 28), self::CIPHER, self::key(), OPENSSL_RAW_DATA,
            substr($raw, 0, 12), substr($raw, 12, 16)
        );
        return $plain === false ? null : $plain;
    }
}
