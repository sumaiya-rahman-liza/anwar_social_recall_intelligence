<?php
declare(strict_types=1);

/**
 * Competitors' Facebook Pages.
 *
 * OFF BY DEFAULT, AND DELIBERATELY SO.
 *
 * Reading a Page we do not own needs Meta's "Page Public Content
 * Access" feature. That is not a scope you can tick: it needs App
 * Review with a screencast, plus Business Verification, and it is
 * assessed by a human over weeks with a real chance of rejection. Until
 * it is granted, the endpoints answer with an empty `data` array rather
 * than an error -- which is the trap this class exists to avoid, because
 * an empty array quietly looks like "this competitor posted nothing"
 * and would put a zero on a chart.
 *
 * So the flag must be turned on by hand (FB_PPCA_APPROVED=true) once
 * approval actually lands, and until then every call refuses with an
 * explanation instead of returning nothing. A refusal is a fact the
 * portal can display; a silent zero is not.
 *
 * WHAT IT GIVES WHEN IT IS ON
 *   followers_count / fan_count on the Page
 *   per post: message, created_time, permalink,
 *             reactions.summary(total_count), comments.summary(total_count),
 *             shares.count
 *
 * WHAT IT NEVER GIVES, APPROVED OR NOT
 *   reach, impressions, video views, demographics, ad spend.
 *   Those are insights, and insights belong to the Page's owner. A
 *   competitor's reach does not exist as a readable number anywhere --
 *   which is what ReachModel is for.
 *
 * THE HONEST ALTERNATIVE, IF APPROVAL NEVER COMES
 *   Meta's Ad Library covers Bangladesh in the web UI, but the
 *   ads_archive API only returns commercial ads for the EU/UK -- for a
 *   Bangladesh-only advertiser it answers with nothing. So that is not
 *   a substitute either, and it is not wired up here.
 *   What is left is: YouTube (complete), Instagram business_discovery
 *   (partial), and a person recording follower counts once a month on
 *   the Channels screen. The portal is built to be useful in exactly
 *   that state.
 */
final class FacebookPublicCollector extends Collector
{
    private const GRAPH = 'https://graph.facebook.com';
    // Matched to the marketing app's DigitalSync::GRAPH_VERSION so both
    // apps speak one version of the API and a deprecation hits once.
    private const VERSION = 'v24.0';

    public function platform(): string { return 'FACEBOOK'; }

    public function ready(): bool
    {
        return Env::bool('FB_PPCA_APPROVED', false) && $this->token() !== null;
    }

    public function blockedReason(): string
    {
        if ($this->ready()) return '';
        if (!Env::bool('FB_PPCA_APPROVED', false)) {
            return 'Competitor Facebook Pages are not being read. Meta requires "Page Public Content '
                 . 'Access" -- App Review plus Business Verification -- before any app may read a Page '
                 . 'it does not own. Until that is granted the API returns an empty list rather than an '
                 . 'error, so this is switched off on purpose: a silent empty list would show every '
                 . 'competitor as posting nothing. Set FB_PPCA_APPROVED=true in .env once approval lands. '
                 . 'Meanwhile competitor follower counts can be recorded by hand on the Channels screen, '
                 . 'and YouTube gives the complete picture with no approval at all.';
        }
        return 'Page Public Content Access is marked approved, but there is no app token. Add '
             . 'FB_APP_ID and FB_APP_SECRET to .env, or save a system-user token on the Setup screen.';
    }

    private function token(): ?string
    {
        $sealed = Db::one("SELECT secret_enc FROM sl_credential
                            WHERE platform = 'FACEBOOK' AND status = 'ACTIVE'
                            ORDER BY id DESC LIMIT 1");
        if (is_string($sealed) && ($t = Crypto::open($sealed))) return $t;

        // An app access token is id|secret. Good enough for public reads
        // and it never expires, which suits an unattended sync.
        $id = Env::get('FB_APP_ID', '');
        $sec = Env::get('FB_APP_SECRET', '');
        return ($id !== '' && $sec !== '') ? "$id|$sec" : null;
    }

    public function collect(array $channel, int $days = 90): array
    {
        $logId = $this->logStart((int)$channel['id']);
        if (!$this->ready()) {
            $why = $this->blockedReason();
            // Not marked as a channel failure: nothing is broken, the
            // capability simply is not granted. Writing it to
            // last_error would make 40 competitors look misconfigured.
            $this->logEnd($logId, false, 0, $why);
            return ['ok' => false, 'items' => 0, 'error' => $why];
        }

        $pageId = trim((string)($channel['external_id'] ?: $channel['handle']));
        if ($pageId === '') {
            $msg = 'No Page id or username on file for this competitor.';
            BrandRegistry::noteSync((int)$channel['id'], false, $msg);
            $this->logEnd($logId, false, 0, $msg);
            return ['ok' => false, 'items' => 0, 'error' => $msg];
        }

        $token = (string)$this->token();
        try {
            // --- the Page itself
            $r = Http::get(Http::url(self::GRAPH . '/' . self::VERSION . '/' . rawurlencode($pageId), [
                'fields' => 'id,name,username,followers_count,fan_count,link',
                'access_token' => $token,
            ]));
            $this->apiCalls++;
            if ($r['status'] !== 200 || !is_array($r['json'])) {
                throw new RuntimeException($r['error'] ?: "Page read HTTP {$r['status']}");
            }
            $p = $r['json'];

            $this->saveSnapshot((int)$channel['id'], date('Y-m-d'), [
                // followers_count is the modern figure; fan_count is the
                // old "likes". Prefer the first, fall back to the second.
                'followers' => $p['followers_count'] ?? ($p['fan_count'] ?? null),
            ], 'API', $p);

            if (!empty($p['id'])) {
                Db::run("UPDATE sl_channel SET external_id = ?, url = ? WHERE id = ?",
                    [(string)$p['id'], (string)($p['link'] ?? ''), (int)$channel['id']]);
            }

            // --- recent posts and their public engagement
            $items = 1;
            $url = Http::url(self::GRAPH . '/' . self::VERSION . '/' . rawurlencode($pageId) . '/posts', [
                'fields' => 'id,message,created_time,permalink_url,full_picture,status_type,'
                          . 'reactions.summary(total_count).limit(0),'
                          . 'comments.summary(total_count).limit(0),'
                          . 'shares',
                'since'  => date('Y-m-d', strtotime("-$days days")),
                'limit'  => 50,
                'access_token' => $token,
            ]);

            $today = date('Y-m-d');
            for ($page = 0; $page < 5 && $url !== ''; $page++) {
                $r = Http::get($url);
                $this->apiCalls++;
                if ($r['status'] !== 200) {
                    throw new RuntimeException($r['error'] ?: "posts HTTP {$r['status']}");
                }
                $data = (array)($r['json']['data'] ?? []);

                // The trap, caught explicitly. An empty first page from
                // an unapproved app is indistinguishable from a Page
                // that genuinely did not post -- so it is never written
                // down as zero activity.
                if ($page === 0 && !$data) {
                    throw new RuntimeException(
                        'Facebook returned an empty list for this Page. That usually means Page Public '
                      . 'Content Access is not actually approved for this app, not that the Page is '
                      . 'quiet. Nothing was recorded, deliberately.');
                }

                foreach ($data as $post) {
                    $id = (string)($post['id'] ?? '');
                    $at = strtotime((string)($post['created_time'] ?? ''));
                    if ($id === '' || !$at) continue;

                    $contentId = $this->saveContent((int)$channel['id'], 'FACEBOOK', [
                        'ext_id'       => $id,
                        'published_at' => date('Y-m-d H:i:s', $at),
                        'kind'         => (string)($post['status_type'] ?? ''),
                        'title'        => mb_substr(trim(strtok((string)($post['message'] ?? ''), "\n")), 0, 400),
                        'body'         => $post['message'] ?? null,
                        'permalink'    => (string)($post['permalink_url'] ?? ''),
                        'thumb_url'    => (string)($post['full_picture'] ?? ''),
                    ]);
                    if (!$contentId) continue;

                    $likes    = self::n($post['reactions']['summary']['total_count'] ?? null);
                    $comments = self::n($post['comments']['summary']['total_count'] ?? null);
                    $shares   = self::n($post['shares']['count'] ?? null);

                    $this->saveMetric($contentId, $today, [
                        'likes'      => $likes,
                        'comments'   => $comments,
                        'shares'     => $shares,
                        // reach stays NULL. It is not ours to know.
                        'engagement' => (int)$likes + (int)$comments + (int)$shares,
                    ], 'API', $post);
                    $items++;
                }

                $url = (string)($r['json']['paging']['next'] ?? '');
            }

            BrandRegistry::noteSync((int)$channel['id'], true);
            $this->logEnd($logId, true, $items);
            return ['ok' => true, 'items' => $items, 'error' => ''];

        } catch (Throwable $e) {
            BrandRegistry::noteSync((int)$channel['id'], false, $e->getMessage());
            $this->logEnd($logId, false, 0, $e->getMessage());
            return ['ok' => false, 'items' => 0, 'error' => $e->getMessage()];
        }
    }
}
