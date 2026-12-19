<?php
declare(strict_types=1);

/**
 * Instagram, ours and theirs, through one account.
 *
 * Instagram has a genuinely useful competitor endpoint that Facebook
 * does not: business_discovery. From ONE Instagram Business account we
 * own, we may ask about any OTHER public Business or Creator account by
 * exact username, and get back:
 *
 *     followers_count, media_count, biography, website
 *     and for recent media: like_count, comments_count, caption,
 *     timestamp, permalink, media_type
 *
 * No approval beyond the usual instagram_basic / instagram_manage_insights
 * on our own account. This is the only free, sanctioned route to
 * competitor engagement on a Meta platform.
 *
 * FOUR LIMITS THAT SHAPE THE CODE
 *
 *   1. EXACT USERNAME ONLY. There is no search. "anwargroupbd" works;
 *      "Anwar Group" does not. Every handle has to be found by a person
 *      once and typed in on the Channels screen -- which is why this
 *      collector has no resolver and YouTube's does.
 *   2. PROFESSIONAL ACCOUNTS ONLY. A competitor on a personal account
 *      returns nothing at all. Distinguished from a dead handle in the
 *      error text, because the fix is different: one needs a correction,
 *      the other needs manual entry forever.
 *   3. NO REACH, EVER, FOR THEM. Same as Facebook. Our own account's
 *      reach comes from insights; theirs is modelled by ReachModel.
 *   4. ~200 CALLS AN HOUR for the whole connected user. With one
 *      business_discovery call per competitor per day, 40 competitors
 *      is comfortable; a retry storm is not. Http handles the backoff.
 *
 * The user token comes from the marketing app's Facebook connection
 * where possible -- same reason as FacebookOwnCollector, one credential
 * rather than two.
 */
final class InstagramCollector extends Collector
{
    private const GRAPH = 'https://graph.facebook.com';
    private const VERSION = 'v24.0';

    private ?string $token = null;
    private ?string $igUserId = null;

    public function platform(): string { return 'INSTAGRAM'; }

    public function ready(): bool
    {
        return $this->token() !== null && $this->igUser() !== null;
    }

    public function blockedReason(): string
    {
        if ($this->ready()) return '';
        if ($this->token() === null) {
            return 'No Instagram access. One Anwar Instagram Business account has to be connected '
                 . 'once, on the Setup screen -- it is the account every competitor lookup is made '
                 . 'through. Until then, Instagram figures can only be entered by hand.';
        }
        return 'A token is saved but no Instagram Business account is linked to it. In Meta Business '
             . 'Suite, link the Instagram account to the Facebook Page, then reconnect here. A '
             . 'personal Instagram account will not work -- it must be Business or Creator.';
    }

    private function token(): ?string
    {
        if ($this->token !== null) return $this->token ?: null;
        $t = '';
        $sealed = Db::one("SELECT secret_enc FROM sl_credential
                            WHERE platform = 'INSTAGRAM' AND status = 'ACTIVE'
                            ORDER BY id DESC LIMIT 1");
        if (is_string($sealed)) $t = (string)Crypto::open($sealed);
        if ($t === '') $t = Env::get('IG_ACCESS_TOKEN', '');
        $this->token = $t;
        return $t !== '' ? $t : null;
    }

    private function igUser(): ?string
    {
        if ($this->igUserId !== null) return $this->igUserId ?: null;
        $id = Env::get('IG_USER_ID', '');
        if ($id === '') {
            $id = (string)Db::one("SELECT external_id FROM sl_channel
                                    WHERE platform = 'INSTAGRAM' AND access = 'OWNED'
                                      AND external_id <> '' LIMIT 1", [], '');
        }
        $this->igUserId = $id;
        return $id !== '' ? $id : null;
    }

    public function collect(array $channel, int $days = 90): array
    {
        $logId = $this->logStart((int)$channel['id']);
        if (!$this->ready()) {
            $this->logEnd($logId, false, 0, $this->blockedReason());
            return ['ok' => false, 'items' => 0, 'error' => $this->blockedReason()];
        }

        $username = trim((string)($channel['handle'] ?? ''));
        $username = ltrim($username, '@');
        if ($username === '') {
            $msg = 'No Instagram username on file. business_discovery needs the exact username '
                 . '(no @, no display name) -- find it once and save it on the Channels screen.';
            BrandRegistry::noteSync((int)$channel['id'], false, $msg);
            $this->logEnd($logId, false, 0, $msg);
            return ['ok' => false, 'items' => 0, 'error' => $msg];
        }

        try {
            $items = ($channel['access'] === 'OWNED')
                ? $this->own((int)$channel['id'], $days)
                : $this->discover((int)$channel['id'], $username, $days);

            BrandRegistry::noteSync((int)$channel['id'], true);
            $this->logEnd($logId, true, $items);
            return ['ok' => true, 'items' => $items, 'error' => ''];

        } catch (Throwable $e) {
            BrandRegistry::noteSync((int)$channel['id'], false, $e->getMessage());
            $this->logEnd($logId, false, 0, $e->getMessage());
            return ['ok' => false, 'items' => 0, 'error' => $e->getMessage()];
        }
    }

    /** A competitor, via business_discovery. */
    private function discover(int $channelId, string $username, int $days): int
    {
        // One nested field expression, one call. The media sub-query is
        // capped at 50 because business_discovery will not paginate it
        // the way a normal edge does.
        $fields = sprintf(
            'business_discovery.username(%s){id,username,followers_count,media_count,biography,website,'
          . 'media.limit(50){id,caption,like_count,comments_count,media_type,media_url,permalink,timestamp}}',
            $username);

        $r = Http::get(Http::url(self::GRAPH . '/' . self::VERSION . '/' . $this->igUser(), [
            'fields' => $fields,
            'access_token' => (string)$this->token(),
        ]));
        $this->apiCalls++;

        if ($r['status'] !== 200) {
            $msg = $r['error'] ?: "HTTP {$r['status']}";
            // Meta reports both of these the same way; the operator needs
            // to be able to tell them apart.
            if (stripos($msg, 'cannot be found') !== false || stripos($msg, 'does not exist') !== false) {
                throw new RuntimeException(
                    "Instagram does not recognise the username '$username'. Either it is misspelt, or "
                  . "the account is personal rather than Business/Creator -- business_discovery only "
                  . "answers about professional accounts. If it is personal, set this channel to "
                  . "Manual; Instagram will never report on it.");
            }
            throw new RuntimeException($msg);
        }

        $bd = $r['json']['business_discovery'] ?? null;
        if (!is_array($bd)) {
            throw new RuntimeException(
                "Instagram answered but returned no profile for '$username'. Most often this is an "
              . "age-gated or region-restricted professional account, which business_discovery "
              . "declines to describe. Nothing was recorded.");
        }

        $this->saveSnapshot($channelId, date('Y-m-d'), [
            'followers'     => $bd['followers_count'] ?? null,
            'content_count' => $bd['media_count'] ?? null,
            // No reach. Not available, not guessed here -- ReachModel
            // does that later, from the engagement below.
        ], 'API', array_diff_key($bd, ['media' => 1]));

        if (!empty($bd['id'])) {
            Db::run("UPDATE sl_channel SET external_id = ?, url = ? WHERE id = ?",
                [(string)$bd['id'], 'https://www.instagram.com/' . $username . '/', $channelId]);
        }

        return 1 + $this->media($channelId, (array)($bd['media']['data'] ?? []), $days, false);
    }

    /** Our own account: the same fields plus real insights. */
    private function own(int $channelId, int $days): int
    {
        $id = $this->igUser();
        $r = Http::get(Http::url(self::GRAPH . '/' . self::VERSION . '/' . $id, [
            'fields' => 'id,username,followers_count,follows_count,media_count,'
                      . 'media.limit(50){id,caption,like_count,comments_count,media_type,permalink,timestamp,'
                      . 'insights.metric(reach,saved,shares)}',
            'access_token' => (string)$this->token(),
        ]));
        $this->apiCalls++;
        if ($r['status'] !== 200 || !is_array($r['json'])) {
            throw new RuntimeException($r['error'] ?: "HTTP {$r['status']}");
        }
        $d = $r['json'];

        $this->saveSnapshot($channelId, date('Y-m-d'), [
            'followers'     => $d['followers_count'] ?? null,
            'following'     => $d['follows_count'] ?? null,
            'content_count' => $d['media_count'] ?? null,
        ], 'OWN_INSIGHTS', array_diff_key($d, ['media' => 1]));

        return 1 + $this->media($channelId, (array)($d['media']['data'] ?? []), $days, true);
    }

    /** @param bool $owned true when per-post insights (real reach) are present */
    private function media(int $channelId, array $media, int $days, bool $owned): int
    {
        $cutoff = strtotime("-$days days");
        $today  = date('Y-m-d');
        $n = 0;

        foreach ($media as $m) {
            $id = (string)($m['id'] ?? '');
            $at = strtotime((string)($m['timestamp'] ?? ''));
            if ($id === '' || !$at || $at < $cutoff) continue;

            $caption = (string)($m['caption'] ?? '');
            $contentId = $this->saveContent($channelId, 'INSTAGRAM', [
                'ext_id'       => $id,
                'published_at' => date('Y-m-d H:i:s', $at),
                'kind'         => strtolower((string)($m['media_type'] ?? '')),
                'title'        => mb_substr(trim(strtok($caption, "\n") ?: ''), 0, 400),
                'body'         => $caption !== '' ? $caption : null,
                'permalink'    => (string)($m['permalink'] ?? ''),
                'thumb_url'    => (string)($m['media_url'] ?? ''),
            ]);
            if (!$contentId) continue;

            $likes    = self::n($m['like_count'] ?? null);
            $comments = self::n($m['comments_count'] ?? null);
            $reach = $saves = $shares = null;

            if ($owned) {
                foreach ((array)($m['insights']['data'] ?? []) as $ins) {
                    $v = $ins['values'][0]['value'] ?? null;
                    match ((string)($ins['name'] ?? '')) {
                        'reach'  => $reach  = self::n($v),
                        'saved'  => $saves  = self::n($v),
                        'shares' => $shares = self::n($v),
                        default  => null,
                    };
                }
            }

            $this->saveMetric($contentId, $today, [
                'reach'      => $reach,
                'likes'      => $likes,
                'comments'   => $comments,
                'shares'     => $shares,
                'saves'      => $saves,
                'engagement' => ($likes === null && $comments === null)
                                ? null
                                : (int)$likes + (int)$comments + (int)$shares + (int)$saves,
            ], $owned ? 'OWN_INSIGHTS' : 'API', $m);
            $n++;
        }
        return $n;
    }
}
