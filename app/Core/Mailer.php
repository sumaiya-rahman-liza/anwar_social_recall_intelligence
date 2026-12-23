<?php
declare(strict_types=1);

/**
 * The smallest SMTP client that can send our weekly report.
 *
 * No Composer on this server (app/bootstrap.php states the rule), and
 * PHP's mail() needs an MTA the container does not carry -- so this
 * speaks just enough SMTP to hand one HTML message to a real relay:
 * EHLO, STARTTLS (or implicit TLS on 465), AUTH LOGIN, one message,
 * QUIT. A Gmail app password, Office 365, or any transactional
 * provider works; the relay does the deliverability fight for us.
 *
 * Configuration is environment only -- SMTP_HOST, SMTP_PORT (587),
 * SMTP_USER, SMTP_PASS, SMTP_FROM -- because a credential that can
 * send mail as the company does not belong in a browser form.
 */
final class Mailer
{
    private const TIMEOUT = 20;

    public static function configured(): bool
    {
        return Env::get('SMTP_HOST', '') !== ''
            && Env::get('SMTP_USER', '') !== ''
            && Env::get('SMTP_PASS', '') !== ''
            && Env::get('SMTP_FROM', '') !== '';
    }

    public static function blockedReason(): string
    {
        if (self::configured()) return '';
        return 'Email is off: set SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASS and SMTP_FROM in the '
             . 'environment (a Gmail app password is enough to start), and REPORT_TO with the '
             . 'recipient list.';
    }

    /**
     * @param string[] $to
     * @return array{ok:bool, error:string}
     */
    public static function sendHtml(array $to, string $subject, string $html): array
    {
        if (!self::configured()) return ['ok' => false, 'error' => self::blockedReason()];
        $to = array_values(array_filter(array_map('trim', $to), static fn($a) =>
            filter_var($a, FILTER_VALIDATE_EMAIL) !== false));
        if (!$to) return ['ok' => false, 'error' => 'No valid recipient address.'];

        $host = Env::get('SMTP_HOST');
        $port = Env::int('SMTP_PORT', 587);
        $from = Env::get('SMTP_FROM');

        $fp = null;
        try {
            // 465 is TLS from the first byte; everything else starts
            // plain and upgrades with STARTTLS.
            $implicit = $port === 465;
            $fp = @stream_socket_client(($implicit ? 'tls://' : 'tcp://') . $host . ':' . $port,
                $ec, $em, self::TIMEOUT);
            if ($fp === false) return ['ok' => false, 'error' => "Cannot reach $host:$port — $em"];
            stream_set_timeout($fp, self::TIMEOUT);

            $expect = function (string $codes) use ($fp): string {
                // SMTP multiline replies repeat the code with a dash
                // until the last line; read to the "250 " form.
                $line = '';
                do { $line = (string)fgets($fp, 2048); }
                while ($line !== '' && isset($line[3]) && $line[3] === '-');
                if ($line === '' || !str_contains($codes, substr($line, 0, 3))) {
                    throw new RuntimeException('SMTP said: ' . trim($line ?: '(nothing)'));
                }
                return $line;
            };
            $say = static function (string $cmd) use ($fp): void { fwrite($fp, $cmd . "\r\n"); };

            $expect('220');
            $say('EHLO anwar-social-listening'); $expect('250');

            if (!$implicit) {
                $say('STARTTLS'); $expect('220');
                if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('STARTTLS negotiation failed.');
                }
                $say('EHLO anwar-social-listening'); $expect('250');
            }

            $say('AUTH LOGIN');                              $expect('334');
            $say(base64_encode(Env::get('SMTP_USER')));      $expect('334');
            $say(base64_encode(Env::get('SMTP_PASS')));      $expect('235');

            $say('MAIL FROM:<' . $from . '>'); $expect('250');
            foreach ($to as $rcpt) { $say('RCPT TO:<' . $rcpt . '>'); $expect('250,251'); }
            $say('DATA'); $expect('354');

            $headers = 'From: Anwar Social Listening <' . $from . ">\r\n"
                     . 'To: ' . implode(', ', $to) . "\r\n"
                     . 'Subject: =?UTF-8?B?' . base64_encode($subject) . "?=\r\n"
                     . 'Date: ' . date(DATE_RFC2822) . "\r\n"
                     . 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $host . ">\r\n"
                     . "MIME-Version: 1.0\r\n"
                     . "Content-Type: text/html; charset=utf-8\r\n"
                     . "Content-Transfer-Encoding: base64\r\n";
            // Base64 body: no dot-stuffing or line-length worries, and
            // Bangla survives every relay untouched.
            $say($headers . "\r\n" . chunk_split(base64_encode($html), 76, "\r\n") . '.');
            $expect('250');
            $say('QUIT');

            return ['ok' => true, 'error' => ''];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } finally {
            if (is_resource($fp)) fclose($fp);
        }
    }
}
