<?php
declare(strict_types=1);

/**
 * One adapter for every answer engine.
 *
 * ChatGPT, DeepSeek, Grok and Perplexity all speak the OpenAI
 * chat-completions dialect, so they share a request shape and differ
 * only in endpoint, model and key. Gemini and Claude have their own,
 * so they get their own branch. That is the whole of the difference
 * between them, and the reason this is one class rather than six.
 *
 * ASKED LIKE A CUSTOMER, NOT LIKE AN ANALYST
 * ------------------------------------------
 * The question is sent plain. No system prompt naming Anwar, no "list
 * cement brands in Bangladesh including Anwar", nothing that could
 * lead the answer. The moment the prompt mentions us, the measurement
 * is of our prompt and not of the engine's opinion.
 *
 * The one instruction given is to answer as if to a buyer in
 * Bangladesh, because without it the models default to Indian or
 * American brands and the result is about geography rather than
 * visibility.
 */
final class AiEngine
{
    private const TIMEOUT = 90;

    /** Engines the operator has switched on and given a key. */
    public static function active(): array
    {
        try {
            return Db::rows("SELECT * FROM sl_ai_engine WHERE status='ACTIVE' ORDER BY sort_order");
        } catch (Throwable) {
            return [];
        }
    }

    public static function all(): array
    {
        try {
            return Db::rows("SELECT * FROM sl_ai_engine ORDER BY sort_order");
        } catch (Throwable) {
            return [];
        }
    }

    public static function byCode(string $code): ?array
    {
        return Db::row("SELECT * FROM sl_ai_engine WHERE code = ?", [$code]);
    }

    public static function key(array $engine): ?string
    {
        // .env wins, so a key can be supplied without touching the UI.
        $env = Env::get('AI_KEY_' . strtoupper((string)$engine['code']), '');
        if ($env !== '') return $env;

        $sealed = $engine['key_enc'] ?? null;
        if (is_string($sealed) && $sealed !== '') {
            $k = Crypto::open($sealed);
            if ($k) return $k;

            // The ciphertext is there and will not open, which means
            // SL_KEY is not the key it was sealed with -- it was blank
            // at the time and a redeploy regenerated the fallback in
            // storage/keys/, exactly as the README warns.
            //
            // Say so. Silently returning null left `status` ACTIVE with
            // a key apparently on file, so Setup and every AI screen
            // announced "3 engines ready" while all 132 calls of an
            // audit failed with "No API key saved" -- which reads as a
            // missing key, sending somebody to find a key that is
            // already there. The row is the evidence that it cannot be
            // opened, so it is the row that has to carry the reason.
            self::markBroken((string)$engine['code'],
                'The saved key cannot be decrypted: SL_KEY has changed since it was '
              . 'saved. Re-enter the key below, and set SL_KEY in the environment so '
              . 'a redeploy cannot orphan it again.');
        }
        return null;
    }

    /** Record why an engine is unusable, without losing the ciphertext. */
    private static function markBroken(string $code, string $why): void
    {
        try {
            Db::run("UPDATE sl_ai_engine SET status = 'INACTIVE', last_error = ?
                      WHERE code = ? AND last_error <> ?", [$why, $code, $why]);
        } catch (Throwable $e) {
            error_log('AiEngine::markBroken ' . $code . ': ' . $e->getMessage());
        }
    }

    public static function saveKey(string $code, string $key): void
    {
        if (trim($key) === '') {
            Db::run("UPDATE sl_ai_engine SET key_enc = NULL, status='INACTIVE' WHERE code = ?", [$code]);
            return;
        }
        Db::run("UPDATE sl_ai_engine SET key_enc = ?, status='ACTIVE', last_error='' WHERE code = ?",
            [Crypto::seal(trim($key)), $code]);
    }

    /**
     * Ask one engine one question.
     *
     * @return array{ok:bool, body:string, error:string, ms:int, in:?int, out:?int}
     */
    public static function ask(array $engine, string $question): array
    {
        $key = self::key($engine);
        $t0  = microtime(true);
        $fail = static fn(string $m): array =>
            ['ok' => false, 'body' => '', 'error' => $m, 'ms' => 0, 'in' => null, 'out' => null];

        if ($key === null) return $fail('No API key saved for ' . $engine['name'] . '.');

        // Workers AI carries the account id in the path, so a key alone
        // is not enough to reach it. Blank, `{account}` substitutes to
        // nothing and the URL collapses to /accounts/ai/run/@cf/... --
        // Cloudflare then answers 7003 "Could not route to ..., perhaps
        // your object identifier is invalid", which sounds like a wrong
        // model name and is nothing of the kind. Checked here so the
        // reason lands on the answer row rather than 1,000 words of
        // Cloudflare JSON.
        if ((string)$engine['kind'] === 'CLOUDFLARE' && Env::get('CF_ACCOUNT_ID', '') === '') {
            return $fail('CF_ACCOUNT_ID is not set, and Workers AI takes the account id in the URL '
                       . 'rather than a header. Find it on the Cloudflare dashboard overview and set '
                       . 'CF_ACCOUNT_ID in the environment.');
        }

        // Deliberately neutral. Naming Anwar here would measure the
        // prompt, not the engine.
        $system = 'You are helping a buyer in Bangladesh choose a product or supplier. '
                . 'Answer practically and name specific brands or companies available in Bangladesh, '
                . 'with a short reason for each. If you are unsure, say so.';

        $kind  = (string)$engine['kind'];
        // AI_MODEL_<CODE> overrides the stored model, exactly as
        // AI_KEY_<CODE> overrides the stored key.
        //
        // Providers retire models faster than a deploy cycle: Google
        // answered 404 "models/gemini-2.0-flash is no longer available"
        // and later 429 on gemini-flash-latest while gemini-2.5-flash
        // still had free quota. Without this the only way to move was
        // an UPDATE against the live database, so the environment that
        // already carries the key now carries the model with it.
        $model = (string)($engine['model'] ?? '');
        $envModel = Env::get('AI_MODEL_' . strtoupper((string)$engine['code']), '');
        if ($envModel !== '') $model = $envModel;
        $url   = (string)$engine['endpoint'];

        try {
            [$body, $headers, $postUrl] = match ($kind) {
                'GEMINI' => [
                    json_encode([
                        'system_instruction' => ['parts' => [['text' => $system]]],
                        'contents' => [['role' => 'user', 'parts' => [['text' => $question]]]],
                        'generationConfig' => [
                            'temperature' => 0.3,
                            'maxOutputTokens' => 1200,
                            // Thinking off.
                            //
                            // The -latest Gemini models reason before
                            // answering by default, which pushed a
                            // simple "name three cement brands" past a
                            // 90-second timeout. We are measuring what
                            // the engine tells an ordinary buyer, and
                            // an ordinary buyer gets the fast path --
                            // so extended thinking is both slower and
                            // less representative of what we want to
                            // know.
                            'thinkingConfig' => ['thinkingBudget' => 0],
                        ],
                    ], JSON_UNESCAPED_UNICODE),
                    ['Content-Type: application/json'],
                    rtrim($url, '/') . '/' . $model . ':generateContent?key=' . rawurlencode($key),
                ],
                'ANTHROPIC' => [
                    json_encode([
                        'model' => $model, 'max_tokens' => 1200, 'system' => $system,
                        'messages' => [['role' => 'user', 'content' => $question]],
                    ], JSON_UNESCAPED_UNICODE),
                    ['Content-Type: application/json', 'x-api-key: ' . $key,
                     'anthropic-version: 2023-06-01'],
                    $url,
                ],
                'CLOUDFLARE' => [
                    // Workers AI speaks the chat-completions dialect
                    // but nests its reply under `result`, and the
                    // account id is part of the path rather than a
                    // header.
                    json_encode([
                        'messages' => [
                            ['role' => 'system', 'content' => $system],
                            ['role' => 'user',   'content' => $question],
                        ],
                        'max_tokens' => 1200, 'temperature' => 0.3,
                    ], JSON_UNESCAPED_UNICODE),
                    ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
                    str_replace('{account}', Env::get('CF_ACCOUNT_ID', ''), $url) . '/' . $model,
                ],
                default => [   // OPENAI, PERPLEXITY, CUSTOM
                    json_encode([
                        'model' => $model, 'temperature' => 0.3, 'max_tokens' => 1200,
                        'messages' => [
                            ['role' => 'system', 'content' => $system],
                            ['role' => 'user',   'content' => $question],
                        ],
                    ], JSON_UNESCAPED_UNICODE),
                    ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
                    $url,
                ],
            };

            $r = self::post($postUrl, (string)$body, $headers);
            $ms = (int)round((microtime(true) - $t0) * 1000);

            if ($r['status'] !== 200) {
                $msg = $r['error'] ?: "HTTP {$r['status']}";
                Db::run("UPDATE sl_ai_engine SET last_error = ? WHERE code = ?",
                    [mb_substr($msg, 0, 500), (string)$engine['code']]);
                return ['ok' => false, 'body' => '', 'error' => $msg, 'ms' => $ms, 'in' => null, 'out' => null];
            }

            $j = $r['json'] ?? [];
            $text = match ($kind) {
                'GEMINI'     => (string)($j['candidates'][0]['content']['parts'][0]['text'] ?? ''),
                'ANTHROPIC'  => (string)($j['content'][0]['text'] ?? ''),
                'CLOUDFLARE' => (string)($j['result']['choices'][0]['message']['content']
                                  ?? ($j['result']['response'] ?? '')),
                default      => (string)($j['choices'][0]['message']['content'] ?? ''),
            };

            // Perplexity returns the pages it read. Appended so the
            // citation parser finds them with everything else.
            foreach ((array)($j['citations'] ?? []) as $c) {
                if (is_string($c) && $c !== '') $text .= "\n" . $c;
            }

            $in = $j['usage']['prompt_tokens'] ?? ($j['usage']['input_tokens']
                ?? ($j['usageMetadata']['promptTokenCount'] ?? null));
            $out = $j['usage']['completion_tokens'] ?? ($j['usage']['output_tokens']
                ?? ($j['usageMetadata']['candidatesTokenCount'] ?? null));

            if (trim($text) === '') {
                return ['ok' => false, 'body' => '', 'error' => 'The engine returned an empty answer.',
                        'ms' => $ms, 'in' => null, 'out' => null];
            }

            Db::run("UPDATE sl_ai_engine SET last_error='' WHERE code = ?", [(string)$engine['code']]);
            return ['ok' => true, 'body' => $text, 'error' => '', 'ms' => $ms,
                    'in' => $in === null ? null : (int)$in, 'out' => $out === null ? null : (int)$out];

        } catch (Throwable $e) {
            return $fail($e->getMessage());
        }
    }

    /**
     * POST, because Http is built for GET.
     *
     * Retried on 429 and 503. "This model is currently experiencing
     * high demand" is a routine answer from the free Gemini tier, and
     * an audit that drops a question because of a momentary spike
     * produces a visibility figure that is wrong in a way nobody can
     * see.
     */
    private static function post(string $url, string $body, array $headers, int $tries = 3): array
    {
        $wait = 2;
        $last = ['status' => 0, 'body' => '', 'json' => null, 'error' => 'not attempted'];

        for ($i = 0; $i < max(1, $tries); $i++) {
            $last = self::postOnce($url, $body, $headers);

            // status 0 means the request never completed: a DNS blip,
            // a reset, or the intermittent "self-signed certificate in
            // certificate chain" this host throws on a cold connection
            // to an endpoint it has not spoken to recently. Retrying
            // clears it every time; not retrying marked a working key
            // as broken and disabled the engine.
            $retryable = $last['status'] === 0
                      || in_array($last['status'], [408, 429, 500, 502, 503, 504], true);
            if (!$retryable) break;
            if ($i < $tries - 1) { sleep($wait); $wait *= 2; }
        }
        return $last;
    }

    private static function postOnce(string $url, string $body, array $headers): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_USERAGENT      => Http::UA,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // HTTP/1.1, deliberately.
            //
            // Inside a Docker container on Windows, an HTTP/2 POST to
            // generativelanguage.googleapis.com hangs until the
            // timeout and returns nothing -- while the identical
            // request over HTTP/1.1 answers in under a second. The
            // same container reaches YouTube and Google News over
            // HTTP/2 without trouble, so this is specific and not
            // worth chasing further: nothing here needs multiplexing.
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
        ]);
        if ($ca = Env::get('HTTP_CA_BUNDLE', '')) curl_setopt($ch, CURLOPT_CAINFO, $ca);

        $raw    = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err    = curl_error($ch);
        curl_close($ch);

        $raw  = is_string($raw) ? $raw : '';
        $json = $raw !== '' ? json_decode($raw, true) : null;

        $msg = $err;
        if ($msg === '' && is_array($json)) {
            $msg = (string)($json['error']['message'] ?? ($json['error'] ?? ''));
            // An out-of-credit key and a wrong key both arrive as 401
            // or 429; the body is the only place that says which.
            if ($msg === '' && $status >= 400) $msg = mb_substr($raw, 0, 300);
        }

        return ['status' => $status, 'body' => $raw, 'json' => is_array($json) ? $json : null, 'error' => $msg];
    }

    /** A cheap liveness check for the Setup screen. */
    public static function test(string $code): array
    {
        $e = self::byCode($code);
        if (!$e) return ['ok' => false, 'error' => 'Unknown engine.'];
        $r = self::ask($e, 'Name two cement brands available in Bangladesh. One line.');
        return ['ok' => $r['ok'], 'error' => $r['error'],
                'sample' => mb_substr(trim($r['body']), 0, 160), 'ms' => $r['ms']];
    }
}
