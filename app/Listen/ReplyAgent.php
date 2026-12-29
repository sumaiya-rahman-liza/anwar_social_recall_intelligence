<?php
declare(strict_types=1);

/**
 * The Facebook reply agent.
 *
 * Comments on our own Pages arrive already classified (QUESTION /
 * LEAD / COMPLAINT / PRAISE, via FacebookOwnCollector). This agent
 * turns the eligible ones into reply tasks, writes a reply with an
 * answer engine, and -- when REPLY_AGENT_AUTOPOST is true -- posts it
 * back to the comment through the Graph API.
 *
 * THE RULE THAT GOVERNS EVERYTHING HERE
 * -------------------------------------
 * A reply from a building-materials brand can become a warranty
 * commitment, so the agent never improvises on anything that could:
 *
 *   - EVERY eligible comment gets an initial reply within the hour,
 *     tailored to what was said. Safe ones get the full answer and
 *     close; the rest get the engine's acknowledgment of that
 *     specific comment (fixed holding line only if no engine was
 *     awake) and wait for a person.
 *   - CRITICAL never closes on the machine's word: a COMPLAINT, or
 *     anything flagged HIGH risk, stays in the human queue after its
 *     acknowledgment -- with an alert and an email.
 *   - LEAD closes automatically only with the routing reply (inbox /
 *     dealer line, never a number in public); QUESTION closes only
 *     when the engine needs no fact it was not given.
 *   - SPAM alone is left unanswered. Replying to spam feeds it.
 *
 * Scope is structural, not judged: a mention is eligible only if it
 * provably sits on one of OUR OWN Pages' posts. Two provenances
 * qualify, matching the two ways comments arrive:
 *
 *   - source_kind MKT_BRIDGE: the bridge logs into the marketing app
 *     and reads dm/monitor, which carries only our own Pages'
 *     audience comments (is_seeded = 0 keeps out our own posts)
 *   - on_content linking to a post on an OWNED Facebook channel,
 *     which is how FacebookOwnCollector writes them
 *
 * A mention from a public search has neither and can never be
 * replied to here.
 *
 * With REPLY_AGENT_AUTOPOST unset the agent still triages and drafts;
 * it just never posts. That is the shipping default, so switching the
 * feature on is a deliberate act in the environment, not a side effect
 * of a deploy.
 */
final class ReplyAgent
{
    /** Same list the Reply screen shows. One source for both. */
    public const GUARDRAILS = [
        'Never confirm a batch fault until Quality has checked the batch number.',
        'No refunds, replacements or site visits promised without an approved policy reference.',
        'Never ask for phone numbers, NID or account details in a public comment.',
        'Grade and strength claims must match the published test certificate exactly.',
        'Move anything about a structural failure to a private channel immediately, and tell Quality.',
        'Price quotes go to the dealer list — never quote a rate in a public thread.',
        'Every factual claim must name the source it came from.',
    ];

    private const GRAPH = 'https://graph.facebook.com/v24.0/';

    /**
     * Tags the agent may answer in substance, when the engine says
     * safe. LEAD is here because the correct lead reply -- thank the
     * buyer, route them to the inbox or dealer line, never a number
     * in public -- needs no company fact and closes the loop. OTHER
     * is small talk; a friendly acknowledgment finishes it.
     */
    private const AUTO_OK = ['QUESTION', 'PRAISE', 'LEAD', 'OTHER'];
    /** Tags that always wait for a person after the acknowledgment. */
    private const HUMAN_ONLY = ['COMPLAINT'];

    public static function enabled(): bool
    {
        return Env::bool('REPLY_AGENT_AUTOPOST', false);
    }

    /** Schema 020 applied? The agent refuses to run without its columns. */
    public static function ready(): bool
    {
        return (bool)Db::one(
            "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE()
                AND table_name = 'sl_reply_task' AND column_name = 'mode'", [], 0);
    }

    /* ============================================================
       TRIAGE · comments become tasks
       ============================================================ */

    /**
     * Promote eligible mentions into reply tasks. Idempotent: a
     * mention gets one task, ever. The age window stops a first run
     * from necro-bumping months-old threads.
     */
    /** The structural scope test, shared by triage and pending. */
    private const OWN_POST = "
        (   (m.source_kind IN ('MKT_BRIDGE', 'TAGGED') AND m.is_seeded = 0)
         OR EXISTS (SELECT 1 FROM sl_content ct
                      JOIN sl_channel oc ON oc.id = ct.channel_id
                                        AND oc.platform = 'FACEBOOK' AND oc.access = 'OWNED'
                     WHERE ct.id = m.on_content))";

    public static function triage(int $maxAgeDays = 7): int
    {
        return Db::run(
            "INSERT INTO sl_reply_task (mention_id, sbu_id, brand_id, status, risk, category)
             SELECT m.id, COALESCE(m.sbu_id, ch.sbu_id), m.brand_id, 'NEEDS_REPLY',
                    CASE m.tag WHEN 'COMPLAINT' THEN 'HIGH'
                               WHEN 'LEAD'      THEN 'MEDIUM'
                               ELSE 'LOW' END,
                    m.tag
               FROM sl_mention m
               JOIN sl_channel ch ON ch.brand_id = m.brand_id
                                 AND ch.platform = 'FACEBOOK' AND ch.access = 'OWNED'
              WHERE m.platform = 'FACEBOOK'
                AND m.is_demo = 0
                AND m.handled = 0
                AND m.tag IN ('QUESTION','PRAISE','COMPLAINT','LEAD','OTHER')
                AND m.said_at >= (NOW() - INTERVAL ? DAY)
                AND " . self::OWN_POST . "
                AND NOT EXISTS (SELECT 1 FROM sl_reply_task t WHERE t.mention_id = m.id)",
            [$maxAgeDays]);
    }

    /**
     * Tasks the agent has not touched yet, oldest first. The channel
     * joins by brand -- UNIQUE (brand_id, platform) guarantees one own
     * Page per brand -- because bridge-collected mentions carry no
     * on_content link.
     */
    public static function pending(int $limit = 50): array
    {
        return Db::rows(
            "SELECT t.id AS task_id, t.category, t.risk, t.sbu_id, t.brand_id,
                    m.id AS mention_id, m.ext_id, m.author, m.body, m.said_at, m.url,
                    m.sentiment, COALESCE(ct.title, m.parent_title) AS post_title,
                    ch.external_id AS page_id, ch.handle AS page_name,
                    b.name AS brand_name
               FROM sl_reply_task t
               JOIN sl_mention m  ON m.id = t.mention_id
               JOIN sl_channel ch ON ch.brand_id = m.brand_id
                                 AND ch.platform = 'FACEBOOK' AND ch.access = 'OWNED'
               LEFT JOIN sl_content ct ON ct.id = m.on_content
               LEFT JOIN sl_brand b ON b.id = t.brand_id
              WHERE t.status = 'NEEDS_REPLY'
                AND t.is_demo = 0
                AND t.mode = 'HUMAN'
                AND t.engine_code = ''
                AND t.posted_reply_id = ''
                AND t.post_error = ''
                AND m.handled = 0
                AND " . self::OWN_POST . "
              ORDER BY FIELD(t.risk,'HIGH','MEDIUM','LOW'), m.said_at
              LIMIT " . max(1, $limit));
    }

    /* ============================================================
       IDS · what the Graph API can actually be asked to answer
       ============================================================ */

    /**
     * The comment node ids worth trying, in order.
     *
     * FacebookOwnCollector stores the real fb_comment_id in ext_id.
     * The bridge stores its own row id ('mktc_8643'), useless to
     * Graph -- but its permalink carries ?comment_id=<id> and, on
     * /posts/ URLs, the post id too, so both the composite
     * <postid>_<commentid> form and the bare id can be derived.
     *
     * @return string[] empty when no usable id exists
     */
    public static function commentCandidates(array $row): array
    {
        $ext = (string)$row['ext_id'];
        // A tagged POST: the reply is a comment on the post itself.
        if (str_starts_with($ext, 'tag_')) return [substr($ext, 4)];
        if (!str_starts_with($ext, 'mktc_')) return [$ext];

        $url = (string)($row['url'] ?? '');
        if (!preg_match('/[?&]comment_id=(\d+)/', $url, $cm)) return [];
        $cid = $cm[1];

        $out = [];
        if (preg_match('~/(?:posts|videos|reel)/(\d+)~', $url, $pm)) {
            $out[] = $pm[1] . '_' . $cid;    // the documented composite form
        }
        $out[] = $cid;
        return $out;
    }

    /** The Page id, best source first: the permalink, then the channel. */
    public static function pageIdFor(array $row): string
    {
        if (preg_match('~facebook\.com/(\d{6,})/~', (string)($row['url'] ?? ''), $m)) return $m[1];
        return (string)($row['page_id'] ?? '');
    }

    /* ============================================================
       TAGGED · posts anywhere on Facebook that name our Page
       ============================================================ */

    /**
     * Facebook tells a Page when it is @-mentioned: GET /{page}/tagged
     * works with the tokens we already hold, no extra approval. Every
     * public post that tags one of our Pages becomes a mention here
     * (source_kind TAGGED), and the ordinary run answers it -- a
     * thank-you tailored to what was said, or the acknowledgment +
     * human queue when it asks for something real. If Facebook
     * refuses the comment (some surfaces disallow Pages), the task
     * fails into the human queue with the reason on it.
     *
     * @return int new mentions found
     */
    public static function sweepTagged(int $days = 7): int
    {
        $n = 0;
        $chs = Db::rows("SELECT id, brand_id, sbu_id, external_id, handle FROM sl_channel
                          WHERE platform='FACEBOOK' AND access='OWNED' AND external_id <> ''");
        foreach ($chs as $ch) {
            $token = self::pageToken((string)$ch['external_id'], (string)$ch['handle']);
            if ($token === null) continue;

            $j = self::graphGet(rawurlencode((string)$ch['external_id'])
                . '/tagged?fields=id,message,permalink_url,created_time,from&limit=25', $token);
            if (isset($j['error']) || !isset($j['data'])) continue;

            foreach ((array)$j['data'] as $p) {
                $pid = (string)($p['id'] ?? '');
                $at  = (string)($p['created_time'] ?? '');
                if ($pid === '' || $at === '') continue;
                if (strtotime($at) < strtotime("-{$days} days")) continue;

                $msg = (string)($p['message'] ?? '');
                $aff = Db::run(
                    "INSERT IGNORE INTO sl_mention
                       (brand_id, sbu_id, platform, ext_id, found_at, said_at, author, body, url,
                        sentiment, tag, is_seeded, is_demo, risk, evidence, source_kind)
                     VALUES (?,?,'FACEBOOK',?,NOW(),?,?,?,?, 'UNKNOWN', 'OTHER', 0, 0, 'LOW',
                             'VERIFIED', 'TAGGED')",
                    [(int)$ch['brand_id'], $ch['sbu_id'] !== null ? (int)$ch['sbu_id'] : null,
                     'tag_' . $pid, date('Y-m-d H:i:s', strtotime($at)),
                     mb_substr((string)($p['from']['name'] ?? ''), 0, 190),
                     mb_substr($msg !== '' ? $msg : '(a post that tagged our Page)', 0, 4000),
                     mb_substr((string)($p['permalink_url'] ?? ''), 0, 600)]);
                if ($aff > 0) $n++;
            }
        }
        return $n;
    }

    /* ============================================================
       RUN · triage, draft, post, notify
       ============================================================ */

    /**
     * One full pass. $post=false drafts into the queue and stops --
     * the exact behaviour of the agent before autopost is switched on.
     *
     * @return array{triaged:int, auto:int, holding:int, drafted:int,
     *               errors:string[], human:array}
     */
    public static function run(int $limit = 10, ?bool $post = null, int $maxAgeDays = 7): array
    {
        $post ??= self::enabled();
        $out = ['triaged' => 0, 'tagged' => 0, 'auto' => 0, 'holding' => 0, 'drafted' => 0,
                'already' => 0, 'threads' => 0, 'errors' => [], 'human' => []];

        if (!self::ready()) {
            $out['errors'][] = 'sl_reply_task has no agent columns. Apply database/020_reply_agent.sql first.';
            return $out;
        }

        $out['tagged'] = self::sweepTagged($maxAgeDays);
        $out['triaged'] = self::triage($maxAgeDays);

        foreach (self::pending($limit) as $row) {
            if (!$post) {
                // Drafting assistant only: the queue fills, nothing ships.
                $d = self::draft($row);
                Db::run("UPDATE sl_reply_task
                            SET draft = ?, draft_lang = ?, engine_code = ?
                          WHERE id = ? AND posted_reply_id = ''",
                    [$d['reply'] !== '' ? $d['reply'] : null, $d['lang'],
                     $d['engine'] !== '' ? $d['engine'] : 'none', (int)$row['task_id']]);
                $out['drafted']++;
                continue;
            }

            $ids = self::commentCandidates($row);
            if (!$ids) {
                self::fail((int)$row['task_id'],
                    'No usable comment id: the permalink carries no comment_id, so only a '
                  . 'person can answer this one (open it from the Reply screen).');
                $out['human'][] = $row + ['why' => 'no usable comment id'];
                continue;
            }

            $pageId = self::pageIdFor($row);
            $token  = self::pageToken($pageId, (string)$row['page_id'], (string)$row['page_name']);
            if ($token === null) {
                $msg = 'No Page token for ' . $row['page_name'] . ($pageId !== '' ? " ($pageId)" : '') . '. '
                     . 'Save one with bin/reply-agent.php --set-token=' . ($pageId !== '' ? $pageId : '<page_id>');
                self::fail((int)$row['task_id'], $msg);
                $out['errors'][] = $msg;
                $out['human'][] = $row + ['why' => 'no Page token'];
                continue;
            }

            // While we hold the token: swap the stored link for
            // Graph's own, so "open on Facebook" lands on the comment
            // instead of a reconstruction Facebook may refuse.
            $live = self::permalinkFor($ids, $token);
            if ($live !== null && $live !== (string)$row['url']) {
                Db::run("UPDATE sl_mention SET url = ? WHERE id = ?",
                    [mb_substr($live, 0, 600), (int)$row['mention_id']]);
                $row['url'] = $live;
            }

            // Never answer twice. Another install of this portal, an
            // earlier run, or a colleague replying by hand all look the
            // same on Facebook -- and Facebook is the record that
            // counts, so Facebook is what gets asked.
            $dup = self::alreadyReplied($ids, $token);
            if (is_string($dup) && $dup !== '') {
                if (in_array((string)$row['category'], self::AUTO_OK, true)) {
                    Db::run("UPDATE sl_reply_task
                                SET status='DONE', mode='AUTO', posted_reply_id = ?,
                                    posted_at = NOW(), done_at = NOW(),
                                    assigned_to = 'already-answered'
                              WHERE id = ?", [$dup, (int)$row['task_id']]);
                } else {
                    // The existing reply is most likely the holding
                    // line; the real answer is still owed, so the task
                    // stays open in the human queue.
                    Db::run("UPDATE sl_reply_task
                                SET mode='HOLDING', posted_reply_id = ?, posted_at = NOW(),
                                    assigned_to = 'already-answered'
                              WHERE id = ?", [$dup, (int)$row['task_id']]);
                    $out['human'][] = $row + ['why' =>
                        'the Page has already replied once (likely the holding line); the real answer is still owed'];
                }
                $out['already']++;
                continue;
            }

            $d = self::draft($row);

            // Critical stays with a person whatever the engine says:
            // a complaint, or anything the classifier flagged HIGH.
            $critical = in_array((string)$row['category'], self::HUMAN_ONLY, true)
                     || (string)$row['risk'] === 'HIGH';
            $autoable = !$critical
                     && in_array((string)$row['category'], self::AUTO_OK, true)
                     && $d['safe'] && trim($d['reply']) !== '';

            // Nobody waits in silence: the full reply when it is safe,
            // otherwise the engine's acknowledgment of THIS comment,
            // and the fixed holding line only when no engine answered.
            $message = $autoable ? trim($d['reply'])
                     : ($d['ack'] !== '' ? $d['ack'] : self::holdingText($d['lang']));
            $r = ['ok' => false, 'id' => '', 'error' => 'no id tried'];
            foreach ($ids as $id) {
                $r = self::postReply($id, $message, $token);
                if ($r['ok']) break;
            }

            if (!$r['ok']) {
                self::fail((int)$row['task_id'], $r['error']);
                $out['errors'][] = $row['page_name'] . ' / ' . $row['author'] . ': ' . $r['error'];
                $out['human'][] = $row + ['why' => 'posting failed: ' . $r['error']];
                continue;
            }

            if ($autoable) {
                // Answered in full; the record closes.
                Db::run("UPDATE sl_reply_task
                            SET status='DONE', mode='AUTO', draft = ?, draft_lang = ?,
                                engine_code = ?, posted_reply_id = ?, posted_at = NOW(),
                                done_at = NOW(), assigned_to = 'reply-agent'
                          WHERE id = ?",
                    [$message, $d['lang'], $d['engine'], $r['id'], (int)$row['task_id']]);
                $out['auto']++;
            } else {
                // Holding line posted; the task stays open, carrying the
                // engine's suggestion as a starting draft for the human.
                Db::run("UPDATE sl_reply_task
                            SET mode='HOLDING', draft = ?, draft_lang = ?,
                                engine_code = ?, posted_reply_id = ?, posted_at = NOW(),
                                assigned_to = 'reply-agent'
                          WHERE id = ?",
                    [$d['reply'] !== '' ? $d['reply'] : null, $d['lang'],
                     $d['engine'] !== '' ? $d['engine'] : 'none', $r['id'], (int)$row['task_id']]);
                $out['holding']++;
                $out['human'][] = $row + ['why' => $d['reason'] !== '' ? $d['reason']
                    : ((string)$row['category'] . ' goes to a person, by rule')];
            }
        }

        // The conversations keep moving after we answer -- keep the
        // stored threads moving with them, whether or not we posted.
        $out['threads'] = self::refreshThreads($maxAgeDays);

        if ($out['human']) self::notify($out['human']);
        return $out;
    }

    /** A post that failed stays a human task, with the reason on it. */
    private static function fail(int $taskId, string $why): void
    {
        Db::run("UPDATE sl_reply_task SET post_error = ? WHERE id = ?",
            [mb_substr($why, 0, 500), $taskId]);
    }

    /* ============================================================
       DRAFT · one engine writes, under the guardrails
       ============================================================ */

    /**
     * Ask the healthiest engines, SiteWatch-style, until one answers
     * with readable JSON. No engine awake is not an error here: the
     * holding line needs no AI, so the run degrades to HOLDING-only.
     *
     * @return array{safe:bool, reply:string, lang:string, reason:string, engine:string}
     */
    public static function draft(array $row): array
    {
        $lang = preg_match('/\p{Bengali}/u', (string)$row['body']) ? 'Bangla' : 'English';
        $none = ['safe' => false, 'reply' => '', 'ack' => '', 'lang' => $lang,
                 'reason' => 'No answer engine was awake to draft a reply.', 'engine' => ''];

        $candidates = array_filter(AiEngine::active(),
            static fn($e) => (string)$e['kind'] !== 'SERPAPI');
        usort($candidates, static fn($a, $b) =>
            [trim((string)$a['last_error']) !== '', (int)$a['sort_order']]
            <=> [trim((string)$b['last_error']) !== '', (int)$b['sort_order']]);
        if (!$candidates) return $none;

        $system = 'You write public replies for the official Facebook Page of a building-materials '
                . 'company in Bangladesh. You are given ONE public comment on the Page\'s own post. '
                . 'Return ONLY a JSON object -- no prose, no markdown fences -- with keys: '
                . '"safe" (boolean), "reply" (string), "ack" (string), '
                . '"lang" ("Bangla"|"English"|"Banglish"), "reason" (one short line). '
                . 'Everything you write must be in the SAME language and script the commenter used, '
                . 'warm and brief (under 60 words), at most one emoji, never inventing a company fact. '
                . '"reply" is the full answer. Set safe=true ONLY if posting it breaks none of these '
                . 'rules: ' . implode(' ', self::GUARDRAILS) . ' '
                . 'Also unsafe: anything needing a fact you were not given (a price, stock, dealer '
                . 'location, delivery date, or spec value). '
                . 'One exception that IS safe: a buyer asking price or availability is correctly '
                . 'answered by thanking them and asking them to message the Page inbox or the dealer '
                . 'line -- that routing reply quotes nothing and may be posted. '
                . '"ack" is different: one or two sentences acknowledging THIS specific comment, '
                . 'promising only that our team will follow up -- no facts, no commitments, no '
                . 'apology that admits fault. The ack is what gets posted immediately when the full '
                . 'reply must wait for a person, so write it even when safe=true.';

        $user = 'Page: ' . $row['page_name'] . ' (brand: ' . ($row['brand_name'] ?? '') . ")\n"
              . 'Our post: ' . mb_substr((string)($row['post_title'] ?? ''), 0, 200) . "\n"
              . 'Comment type: ' . $row['category'] . ' · sentiment ' . $row['sentiment'] . "\n"
              . 'Commenter: ' . $row['author'] . "\n"
              . "Comment:\n" . mb_substr((string)$row['body'], 0, 1500);

        foreach (array_slice($candidates, 0, 3) as $engine) {
            $r = AiEngine::ask($engine, $user, $system);
            if (!$r['ok']) continue;
            $j = self::jsonOut($r['body']);
            if ($j === null) continue;
            return [
                'safe'   => (bool)($j['safe'] ?? false),
                'reply'  => trim((string)($j['reply'] ?? '')),
                'ack'    => trim((string)($j['ack'] ?? '')),
                'lang'   => in_array($j['lang'] ?? '', ['Bangla', 'English', 'Banglish'], true)
                            ? (string)$j['lang'] : $lang,
                'reason' => trim((string)($j['reason'] ?? '')),
                'engine' => (string)$engine['code'],
            ];
        }
        return $none;
    }

    /** The first {...} in the body, or null. Engines love to add prose. */
    private static function jsonOut(string $body): ?array
    {
        $a = strpos($body, '{');
        $b = strrpos($body, '}');
        if ($a === false || $b === false || $b <= $a) return null;
        $j = json_decode(substr($body, $a, $b - $a + 1), true);
        return is_array($j) ? $j : null;
    }

    /**
     * The holding line: commits to nothing, promises only that a
     * person follows. Spoken in the commenter's language.
     */
    public static function holdingText(string $lang): string
    {
        if ($lang === 'Bangla') {
            return Env::get('REPLY_HOLDING_BN',
                'আপনার মূল্যবান মন্তব্যের জন্য ধন্যবাদ। আমাদের টিম বিষয়টি দেখছে এবং শিগগিরই আপনার সঙ্গে যোগাযোগ করবে।');
        }
        return Env::get('REPLY_HOLDING_EN',
            'Thank you for your valuable comment. Our team is looking into it and will get back to you soon.');
    }

    /* ============================================================
       READ · has this Page already answered?
       ============================================================ */

    /** The Page id behind a token, asked of Graph once per token. */
    private static array $selfIds = [];

    private static function selfId(string $token): string
    {
        $k = substr(sha1($token), 0, 12);
        if (!array_key_exists($k, self::$selfIds)) {
            $j = self::graphGet('me?fields=id', $token);
            self::$selfIds[$k] = (string)($j['id'] ?? '');
        }
        return self::$selfIds[$k];
    }

    /**
     * The existing reply's id when the Page has already answered this
     * comment; null when Facebook confirms it has not; '' when Facebook
     * cannot say (comment gone, no access) -- the post attempt then
     * surfaces the real error instead of this guard swallowing it.
     *
     * @param string[] $ids candidate ids from commentCandidates()
     */
    public static function alreadyReplied(array $ids, string $token): ?string
    {
        $self = self::selfId($token);
        if ($self === '') return '';

        foreach ($ids as $id) {
            $j = self::graphGet(rawurlencode($id) . '/comments?fields=id,from{id}&limit=100', $token);
            if (isset($j['error']) || !isset($j['data'])) continue;
            foreach ((array)$j['data'] as $c) {
                if ((string)($c['from']['id'] ?? '') === $self) return (string)$c['id'];
            }
            return null;
        }
        return '';
    }

    /**
     * The comment's REAL permalink, from Graph. The bridge stores the
     * marketing app's reconstruction, whose numeric prefix is often
     * not the Page id at all -- Facebook then refuses to open it on
     * the comment. Graph's permalink_url is the one that always lands.
     */
    public static function permalinkFor(array $ids, string $token): ?string
    {
        foreach ($ids as $id) {
            $j = self::graphGet(rawurlencode($id) . '?fields=permalink_url', $token);
            $p = (string)($j['permalink_url'] ?? '');
            if ($p !== '') return $p;
        }
        return null;
    }

    /**
     * Rewrite stored mention links with Graph's own, for every comment
     * on an owned Page in the window. One GET per comment; links that
     * Graph cannot resolve (deleted comments) keep what they have.
     *
     * @return array{fixed:int, checked:int, errors:int}
     */
    public static function fixLinks(int $days = 30, int $limit = 300): array
    {
        $out = ['fixed' => 0, 'checked' => 0, 'errors' => 0];
        $rows = Db::rows(
            "SELECT m.id, m.ext_id, m.url,
                    ch.external_id AS page_id, ch.handle AS page_name
               FROM sl_mention m
               JOIN sl_channel ch ON ch.brand_id = m.brand_id
                                 AND ch.platform = 'FACEBOOK' AND ch.access = 'OWNED'
              WHERE m.platform = 'FACEBOOK' AND m.is_demo = 0 AND m.is_seeded = 0
                AND m.said_at >= (NOW() - INTERVAL ? DAY)
                AND (m.source_kind = 'MKT_BRIDGE'
                     OR EXISTS (SELECT 1 FROM sl_content ct
                                  JOIN sl_channel oc ON oc.id = ct.channel_id
                                                    AND oc.platform = 'FACEBOOK' AND oc.access = 'OWNED'
                                 WHERE ct.id = m.on_content))
              ORDER BY m.said_at DESC
              LIMIT " . max(1, $limit), [$days]);

        foreach ($rows as $m) {
            $ids = self::commentCandidates($m);
            if (!$ids) continue;
            $token = self::pageToken(self::pageIdFor($m), (string)$m['page_id'], (string)$m['page_name']);
            if ($token === null) continue;
            $out['checked']++;
            $live = self::permalinkFor($ids, $token);
            if ($live === null) { $out['errors']++; continue; }
            if ($live !== (string)$m['url']) {
                Db::run("UPDATE sl_mention SET url = ? WHERE id = ?",
                    [mb_substr($live, 0, 600), (int)$m['id']]);
                $out['fixed']++;
            }
        }
        return $out;
    }

    /**
     * Fetch and store the reply thread under one comment. Facebook
     * folds threads away in its own UI, so the portal keeps a copy:
     * who answered, when, whether it was the Page, whether Facebook
     * hides it. Returns the thread, or null when Graph cannot read
     * the comment (deleted, no access).
     */
    public static function refreshThread(array $row, string $token): ?array
    {
        $ids = self::commentCandidates($row);
        if (!$ids) return null;
        $self = self::selfId($token);

        foreach ($ids as $id) {
            $j = self::graphGet(rawurlencode($id)
                . '/comments?fields=id,message,created_time,from,is_hidden&limit=50', $token);
            if (isset($j['error']) || !isset($j['data'])) continue;

            // The bridge rarely carries the commenter's name; Graph
            // does. Fill it in while we are here, so the cards stop
            // saying "No name". Only ever fills a blank -- a name the
            // marketing app already supplied is left alone.
            $meta = self::graphGet(rawurlencode($id) . '?fields=from', $token);
            $name = (string)($meta['from']['name'] ?? '');
            if ($name !== '') {
                Db::run("UPDATE sl_mention SET author = ?
                          WHERE id = ? AND (author = '' OR author IS NULL)",
                    [mb_substr($name, 0, 190), (int)$row['mention_id']]);
            }

            $out = [];
            foreach ((array)$j['data'] as $c) {
                $out[] = [
                    'id'     => (string)($c['id'] ?? ''),
                    'msg'    => (string)($c['message'] ?? ''),
                    'at'     => (string)($c['created_time'] ?? ''),
                    'by'     => (string)($c['from']['name'] ?? ''),
                    'page'   => $self !== '' && (string)($c['from']['id'] ?? '') === $self,
                    'hidden' => !empty($c['is_hidden']),
                ];
            }
            Db::run("UPDATE sl_mention SET thread_json = ?, thread_at = NOW() WHERE id = ?",
                [json_encode($out, JSON_UNESCAPED_UNICODE), (int)$row['mention_id']]);
            return $out;
        }
        return null;
    }

    /**
     * Keep threads fresh for every comment the agent has a task for,
     * stalest first. Read-only against Graph, so it runs whether or
     * not autopost is on.
     */
    public static function refreshThreads(int $days = 7, int $limit = 80): int
    {
        $rows = Db::rows(
            "SELECT m.id AS mention_id, m.ext_id, m.url,
                    ch.external_id AS page_id, ch.handle AS page_name
               FROM sl_reply_task t
               JOIN sl_mention m  ON m.id = t.mention_id
               JOIN sl_channel ch ON ch.brand_id = m.brand_id
                                 AND ch.platform = 'FACEBOOK' AND ch.access = 'OWNED'
              WHERE t.is_demo = 0
                AND t.created_at >= (NOW() - INTERVAL ? DAY)
              ORDER BY (m.thread_at IS NULL) DESC, m.thread_at
              LIMIT " . max(1, $limit), [$days]);

        $n = 0;
        foreach ($rows as $r) {
            $token = self::pageToken(self::pageIdFor($r), (string)$r['page_id'], (string)$r['page_name']);
            if ($token === null) continue;
            if (self::refreshThread($r, $token) !== null) $n++;
        }
        return $n;
    }

    private static function graphGet(string $path, string $token): array
    {
        $url = self::GRAPH . $path . (str_contains($path, '?') ? '&' : '?')
             . 'access_token=' . rawurlencode($token);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_USERAGENT      => Http::UA,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($ca = Env::get('HTTP_CA_BUNDLE', '')) curl_setopt($ch, CURLOPT_CAINFO, $ca);
        $raw = curl_exec($ch);
        curl_close($ch);
        $j = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        return is_array($j) ? $j : [];
    }

    /* ============================================================
       POST · one comment reply through the Graph API
       ============================================================ */

    /**
     * POST /{comment-id}/comments. Needs a Page access token holding
     * pages_manage_engagement for that Page.
     *
     * @return array{ok:bool, id:string, error:string}
     */
    public static function postReply(string $commentId, string $message, string $token): array
    {
        if (trim($message) === '') return ['ok' => false, 'id' => '', 'error' => 'Empty reply.'];

        $ch = curl_init(self::GRAPH . rawurlencode($commentId) . '/comments');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query(
                ['message' => $message, 'access_token' => $token]),
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_USERAGENT      => Http::UA,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($ca = Env::get('HTTP_CA_BUNDLE', '')) curl_setopt($ch, CURLOPT_CAINFO, $ca);

        $raw    = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err    = curl_error($ch);
        curl_close($ch);

        $j = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if ($status === 200 && is_array($j) && !empty($j['id'])) {
            return ['ok' => true, 'id' => (string)$j['id'], 'error' => ''];
        }
        $msg = is_array($j) ? (string)($j['error']['message'] ?? '') : '';
        if ($msg === '') $msg = $err !== '' ? $err : "HTTP $status";
        return ['ok' => false, 'id' => '', 'error' => $msg];
    }

    /* ============================================================
       TOKENS · per Page, environment first, sealed row second
       ============================================================ */

    /**
     * FB_PAGE_TOKEN_<pageid> in the environment wins, then a sealed
     * sl_credential row (label PAGE:<pageid>, or PAGE:<handle> for
     * installs where the channel has no external_id yet), then
     * FB_PAGE_TOKEN as a shared fallback. The marketing app's tokens
     * cannot be used here: they are sealed under that app's key, not
     * SL_KEY.
     */
    public static function pageToken(string ...$labels): ?string
    {
        // Every identity the Page is known by: the permalink's numeric
        // id, the channel's external_id, the handle. Permalinks
        // sometimes carry an id that is NOT the Page id (reels, and
        // some /posts/ URLs), so no single one of these can be trusted
        // alone -- the first label that finds a token wins.
        $labels = array_values(array_unique(array_filter($labels)));

        foreach ($labels as $l) {
            if (ctype_digit($l)) {
                $env = Env::get('FB_PAGE_TOKEN_' . $l, '');
                if ($env !== '') return $env;
            }
        }

        foreach ($labels as $l) {
            $sealed = Db::one(
                "SELECT secret_enc FROM sl_credential
                  WHERE platform = 'FACEBOOK' AND label = ? AND status = 'ACTIVE'",
                ['PAGE:' . $l]);
            if (is_string($sealed) && $sealed !== '') {
                $t = Crypto::open($sealed);
                if ($t !== null && $t !== '') return $t;
            }
        }

        $env = Env::get('FB_PAGE_TOKEN', '');
        return $env !== '' ? $env : null;
    }

    public static function saveToken(string $pageId, string $token): void
    {
        $label = 'PAGE:' . $pageId;
        $sealed = Crypto::seal(trim($token));
        $hit = Db::one("SELECT id FROM sl_credential WHERE platform='FACEBOOK' AND label = ?", [$label]);
        if ($hit) {
            Db::run("UPDATE sl_credential SET secret_enc = ?, status='ACTIVE', last_error='' WHERE id = ?",
                [$sealed, (int)$hit]);
        } else {
            Db::run("INSERT INTO sl_credential (platform, label, secret_enc, status)
                     VALUES ('FACEBOOK', ?, ?, 'ACTIVE')", [$label, $sealed]);
        }
    }

    /* ============================================================
       NOTIFY · a person hears about everything the agent held
       ============================================================ */

    /** One alert per held comment, one summary email per run. */
    private static function notify(array $items): void
    {
        foreach ($items as $it) {
            try {
                Db::run(
                    "INSERT INTO sl_alert (sbu_id, brand_id, kind, severity, title, body, evidence_ids, evidence_n)
                     VALUES (?,?,?,?,?,?,?,1)",
                    [$it['sbu_id'] ?? null, $it['brand_id'] ?? null, 'REPLY_NEEDED',
                     (string)$it['risk'] === 'HIGH' ? 'CRITICAL' : 'WARNING',
                     mb_substr(($it['category'] ?: 'Comment') . ' on ' . $it['page_name']
                         . ' waits for a human reply', 0, 300),
                     mb_substr(($it['author'] ?: 'Someone') . ': "' . $it['body'] . '"'
                         . (empty($it['url']) ? '' : "\n" . $it['url'])
                         . "\nWhy the agent held it: " . ($it['why'] ?? ''), 0, 2000),
                     json_encode([(int)$it['mention_id']])]);
            } catch (Throwable $e) {
                error_log('ReplyAgent::notify alert: ' . $e->getMessage());
            }
        }

        if (!Mailer::configured()) return;
        $to = array_map('trim', explode(',', Env::get('REPORT_TO', '')));
        if (!array_filter($to)) return;

        $rows = '';
        foreach ($items as $it) {
            $rows .= '<li><strong>' . htmlspecialchars((string)$it['author'], ENT_QUOTES) . '</strong>'
                   . ' (' . htmlspecialchars((string)$it['category'], ENT_QUOTES) . ', '
                   . htmlspecialchars((string)$it['page_name'], ENT_QUOTES) . '): '
                   . htmlspecialchars(mb_substr((string)$it['body'], 0, 160), ENT_QUOTES)
                   . (empty($it['url']) ? ''
                      : ' — <a href="' . htmlspecialchars((string)$it['url'], ENT_QUOTES) . '">open</a>')
                   . '</li>';
        }
        $n = count($items);
        $r = Mailer::sendHtml($to,
            "Reply agent: $n comment(s) got the holding line and wait for a person",
            '<p>The agent acknowledged these publicly but held the real answer for a human. '
            . 'They are in the <strong>Needs reply</strong> queue of the Reply screen.</p>'
            . '<ul>' . $rows . '</ul>');
        if (!$r['ok']) error_log('ReplyAgent::notify mail: ' . $r['error']);
    }
}
