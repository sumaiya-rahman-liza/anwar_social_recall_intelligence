<?php
declare(strict_types=1);

/**
 * One run: read everything that is due, then recompute what depends on it.
 *
 * DISPATCH
 * --------
 * Which collector handles a channel is decided by (platform, access),
 * not by platform alone -- Facebook has two completely different
 * collectors depending on whether we own the Page, and the difference
 * between them is the difference between measured reach and no reach:
 *
 *   FACEBOOK  + OWNED       FacebookOwnCollector     (via aop_mkt),
 *                           else MktBridgeCollector  (HTTP, cloud host)
 *   FACEBOOK  + PUBLIC_API  FacebookPublicCollector  (off unless PPCA)
 *   INSTAGRAM + any         InstagramCollector
 *   YOUTUBE   + any         YouTubeCollector         (API key/OAuth),
 *                           else YouTubeFeedCollector (public feed, keyless)
 *   anything  + MANUAL      ManualCollector
 *   anything  + UNRESOLVED  skipped, and counted as a gap
 *
 * ORDER MATTERS AT THE END
 * ------------------------
 * The three closing steps have to run in this order, because each feeds
 * the next:
 *
 *   1. calibrate  -- refit the reach multipliers on our own fresh
 *                    Facebook data
 *   2. backfill   -- apply those multipliers to competitors' engagement
 *   3. rebuild    -- recompute share of voice from the result
 *
 * Reversed, share of voice would be built from last week's multipliers
 * and nobody would notice.
 *
 * CATCH-UP INSTEAD OF CRON
 * ------------------------
 * The marketing box's BT-Panel scheduler is not reachable from outside
 * the building, and there is no shell on it. The marketing app solved
 * that by watching the clock itself and catching up whenever somebody
 * opens Digital Marketing (app/bootstrap.php documents the pattern).
 * This portal does the same -- `catchUp()` is called from the dashboard.
 * A real scheduled task calling bin/sync.php is better and the README
 * says how; this is what makes the portal correct without one.
 */
final class SyncRunner
{
    /** Longest a run may take when it was triggered by a page view. */
    private const WEB_BUDGET_S = 25;

    private string $runId;
    private array $collectors = [];

    public function __construct(?string $runId = null)
    {
        $this->runId = $runId ?: bin2hex(random_bytes(16));
    }

    public function runId(): string { return $this->runId; }

    private function collector(string $platform, string $access): ?Collector
    {
        $key = $platform . '/' . $access;
        if (isset($this->collectors[$key])) return $this->collectors[$key];

        $c = match (true) {
            $access === 'MANUAL'                           => new ManualCollector($this->runId),
            $platform === 'YOUTUBE'                        => $this->youTube(),
            $platform === 'INSTAGRAM'                      => new InstagramCollector($this->runId),
            $platform === 'FACEBOOK' && $access === 'OWNED' => $this->facebookOwned(),
            $platform === 'FACEBOOK'                       => new FacebookPublicCollector($this->runId),
            default                                        => null,
        };
        return $this->collectors[$key] = $c;
    }

    /**
     * YouTube with a credential, else the public Atom feed.
     *
     * The Data API gives history, comments and search; the feed gives
     * the latest ~15 videos per channel with no key, no quota and no
     * approval. A deployment with no key used to collect NOTHING from a
     * page load even though the free route existed, because the
     * dispatch table only knew the metered collector -- so every
     * competitor's YouTube column sat empty for want of a key nobody
     * had pasted yet. Fifteen fresh videos per rival beats zero.
     */
    private function youTube(): Collector
    {
        $api = new YouTubeCollector($this->runId);
        return $api->ready() ? $api : new YouTubeFeedCollector($this->runId);
    }

    /**
     * Our own Facebook: the aop_mkt database when reachable, else the
     * marketing app's HTTP bridge.
     *
     * The direct read only works on the office LAN; the cloud host
     * cannot reach that MySQL, which is the entire reason
     * MktBridgeCollector exists -- yet it was only wired to
     * bin/mkt-bridge.php, so a cloud deploy collected no Facebook at
     * all from catchUp(). That starves ReachModel::calibrate() of
     * fresh OWNED samples, and every competitor's est_reach quietly
     * goes stale -- the bridge in the dispatch table is what keeps
     * competitor reach honest, not just our own numbers current.
     *
     * When neither is available the direct collector is returned so
     * its blockedReason() -- which names the actual obstacle -- is
     * what the run reports.
     */
    private function facebookOwned(): Collector
    {
        $own = new FacebookOwnCollector($this->runId);
        if ($own->ready()) return $own;
        $bridge = new MktBridgeCollector($this->runId);
        return $bridge->ready() ? $bridge : $own;
    }

    /**
     * Channels worth asking about now.
     *
     * `access <> 'UNRESOLVED'` is the whole filter that keeps a sync
     * cheap: 208 channel rows exist, but only the ones pointed at a real
     * account cost an API call.
     */
    public function due(int $everyMinutes = 180, ?string $platform = null, bool $force = false): array
    {
        $sql = "SELECT c.*, b.name AS brand_name, b.kind AS brand_kind, b.sbu_id
                  FROM sl_channel c
                  JOIN sl_brand b ON b.id = c.brand_id
                 WHERE c.status = 'ACTIVE' AND b.status = 'ACTIVE'
                   AND c.access <> 'UNRESOLVED'";
        $args = [];
        if ($platform) { $sql .= ' AND c.platform = ?'; $args[] = $platform; }
        if (!$force) {
            $sql .= ' AND (c.last_sync_at IS NULL OR c.last_sync_at < (NOW() - INTERVAL ? MINUTE))';
            $args[] = $everyMinutes;
        }
        // Our own channels first: they are what the reach model is
        // calibrated on, so if a run is cut short the model still gets
        // fresh data and every estimate stays current.
        $sql .= " ORDER BY FIELD(c.access,'OWNED','PUBLIC_API','MANUAL'), c.last_sync_at IS NOT NULL, c.last_sync_at";
        return Db::rows($sql, $args);
    }

    /**
     * @return array{run_id:string, channels:int, ok:int, failed:int, skipped:int,
     *               items:int, quota:int, seconds:float, blocked:array, errors:array}
     */
    public function run(array $opts = []): array
    {
        $days     = (int)($opts['days'] ?? 90);
        $every    = (int)($opts['every'] ?? 180);
        $platform = $opts['platform'] ?? null;
        $force    = (bool)($opts['force'] ?? false);
        $deadline = isset($opts['budget_s']) ? microtime(true) + (float)$opts['budget_s'] : null;
        $limit    = (int)($opts['limit'] ?? 0);

        $started = microtime(true);
        $out = ['run_id' => $this->runId, 'channels' => 0, 'ok' => 0, 'failed' => 0,
                'skipped' => 0, 'items' => 0, 'quota' => 0, 'seconds' => 0.0,
                'blocked' => [], 'errors' => [], 'stopped_early' => false];

        $channels = $this->due($every, $platform, $force);
        if ($limit > 0) $channels = array_slice($channels, 0, $limit);
        $out['channels'] = count($channels);

        foreach ($channels as $ch) {
            if ($deadline !== null && microtime(true) > $deadline) {
                $out['stopped_early'] = true;
                break;
            }

            $col = $this->collector((string)$ch['platform'], (string)$ch['access']);
            if ($col === null) {
                $out['skipped']++;
                continue;
            }

            // A collector that is switched off is reported once, by
            // platform, not forty times by channel.
            if (!$col->ready()) {
                $out['blocked'][$ch['platform'] . '/' . $ch['access']] ??= $col->blockedReason();
                $out['skipped']++;
                continue;
            }

            try {
                $r = $col->collect($ch, $days);
            } catch (Throwable $e) {
                // A collector that throws must not take the run with it:
                // one dead competitor Page should not stop the other
                // thirty-nine from being read.
                error_log('SyncRunner: ' . $ch['platform'] . ' #' . $ch['id'] . ': ' . $e->getMessage());
                BrandRegistry::noteSync((int)$ch['id'], false, $e->getMessage());
                $r = ['ok' => false, 'items' => 0, 'error' => $e->getMessage()];
            }

            $out['items'] += (int)$r['items'];
            if ($r['ok']) {
                $out['ok']++;
            } else {
                $out['failed']++;
                $out['errors'][] = sprintf('%s / %s: %s',
                    $ch['brand_name'], $ch['platform'], $r['error']);
            }

            if ($col instanceof YouTubeCollector) {
                $out['quota'] = max($out['quota'], $col->quotaUsed());
            }
        }

        // Own-page mentions, so the Mentions screen is not empty.
        if ($platform === null || $platform === 'FACEBOOK') {
            $this->ownMentions($days);
        }

        $out['seconds'] = round(microtime(true) - $started, 1);
        return $out;
    }

    /** Pull classified comments from the marketing app for our Pages. */
    private function ownMentions(int $days): void
    {
        try {
            $fb = new FacebookOwnCollector($this->runId);
            if (!$fb->ready()) return;
            foreach (BrandRegistry::channels(null, 'FACEBOOK', 'OWNED') as $ch) {
                $fb->mentions((int)$ch['channel_id'], (int)$ch['brand_id'], min($days, 30));
            }
        } catch (Throwable $e) {
            error_log('SyncRunner::ownMentions: ' . $e->getMessage());
        }
    }

    /**
     * The three closing steps, in the order they depend on each other.
     *
     * @return array{calibrated:array, backfilled:int, sov:array}
     */
    public function finish(int $months = 3): array
    {
        $calibrated = [];
        foreach (['FACEBOOK', 'INSTAGRAM', 'LINKEDIN'] as $p) {
            try {
                $calibrated[$p] = ReachModel::calibrate($p);
            } catch (Throwable $e) {
                error_log("calibrate $p: " . $e->getMessage());
                $calibrated[$p] = ['ok' => false, 'note' => $e->getMessage()];
            }
        }

        $backfilled = 0;
        try {
            $backfilled = ReachModel::backfill();
        } catch (Throwable $e) {
            error_log('backfill: ' . $e->getMessage());
        }

        $sov = [];
        try {
            $sov = ShareOfVoice::rebuildRecent($months);
        } catch (Throwable $e) {
            error_log('sov rebuild: ' . $e->getMessage());
        }

        Db::run("INSERT INTO sl_sync_log (run_id, platform, started_at, finished_at, ok, items, error)
                 VALUES (?, 'FINISH', NOW(), NOW(), 1, ?, '')",
            [$this->runId, $backfilled]);

        return ['calibrated' => $calibrated, 'backfilled' => $backfilled, 'sov' => $sov];
    }

    /* ============================================================
       Catch-up -- what stands in for a cron job
       ============================================================ */

    /**
     * Called from the dashboard. Does a bounded amount of work and
     * returns, so a page view never hangs.
     *
     * Two runs never overlap: a lock file, the same way the marketing
     * app's facebook cron guards itself. Without it, two people opening
     * the dashboard at once would each start a sync and both would write
     * the same snapshots.
     */
    public static function catchUp(int $everyMinutes = 180): ?array
    {
        if (!Env::bool('SYNC_ON_PAGELOAD', true)) return null;
        if (!Db::installed()) return null;

        $lockFile = SL_ROOT . '/storage/.sync.lock';
        if (!is_dir(dirname($lockFile))) @mkdir(dirname($lockFile), 0770, true);
        $lock = @fopen($lockFile, 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock !== false) fclose($lock);
            return null;                      // another run has it
        }

        try {
            $runner = new self();
            if (!$runner->due($everyMinutes)) return null;

            // Deliberately small. The point is to keep the portal
            // current for whoever is looking at it, not to do a full
            // sweep inside somebody's page load.
            $res = $runner->run([
                'every'    => $everyMinutes,
                'days'     => 45,
                'budget_s' => self::WEB_BUDGET_S,
                'limit'    => 12,
            ]);

            // Only recompute when nothing is left over -- a half-swept
            // run would rebuild share of voice from partial data and
            // publish a share that changes again in ten minutes.
            if (!$res['stopped_early'] && !$runner->due($everyMinutes)) {
                $runner->finish(2);
            }
            return $res;

        } catch (Throwable $e) {
            error_log('SyncRunner::catchUp: ' . $e->getMessage());
            return null;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** What the Setup screen shows about each collector. */
    public static function health(): array
    {
        $runId = bin2hex(random_bytes(16));
        $out = [];
        foreach ([
            'YOUTUBE'          => new YouTubeCollector($runId),
            'YOUTUBE (feed, keyless)' => new YouTubeFeedCollector($runId),
            'FACEBOOK (ours)'  => new FacebookOwnCollector($runId),
            'FACEBOOK (ours, bridge)' => new MktBridgeCollector($runId),
            'FACEBOOK (rivals)'=> new FacebookPublicCollector($runId),
            'INSTAGRAM'        => new InstagramCollector($runId),
            'MANUAL'           => new ManualCollector($runId),
        ] as $label => $c) {
            $out[$label] = [
                'ready'  => $c->ready(),
                'reason' => $c->blockedReason(),
            ];
        }
        return $out;
    }

    /** Recent runs, newest first, for the Setup screen. */
    public static function recentRuns(int $limit = 10): array
    {
        return Db::rows(
            "SELECT run_id,
                    MIN(started_at)  AS started_at,
                    MAX(finished_at) AS finished_at,
                    COUNT(*)         AS calls,
                    SUM(ok)          AS ok,
                    SUM(items)       AS items,
                    SUM(quota_used)  AS quota,
                    SUM(CASE WHEN ok = 0 AND error <> '' THEN 1 ELSE 0 END) AS failures
               FROM sl_sync_log
              GROUP BY run_id
              ORDER BY MIN(started_at) DESC
              LIMIT " . max(1, min(100, $limit)));
    }
}
