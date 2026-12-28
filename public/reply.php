<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';
Auth::require();

$scope = Auth::scope();
$msg = ''; $tone = 'good';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::checkToken($_POST['_t'] ?? null)) {
        $msg = 'That form had gone stale. Nothing was saved.'; $tone = 'bad';
    } else {
        $id = (int)($_POST['id'] ?? 0);
        $do = (string)($_POST['do'] ?? '');
        if ($id && $do === 'save') {
            Db::run("UPDATE sl_reply_task SET draft = ?, draft_lang = ? WHERE id = ?",
                [(string)($_POST['draft'] ?? ''), (string)($_POST['lang'] ?? 'Bangla'), $id]);
            $msg = 'Draft saved. Nothing is posted until you press Submit.';
        } elseif ($id && $do === 'complete') {
            Db::run("UPDATE sl_reply_task SET status='DONE', done_at=NOW() WHERE id = ?", [$id]);
            $msg = 'Marked as handled.';
        } elseif ($id && $do === 'submit') {
            // Submit = post this reply to Facebook as the Page, now.
            // No approval step: the person writing the words is the
            // person sending them, exactly as it would be on Facebook
            // itself. The guardrails on the right are the review.
            $draft = trim((string)($_POST['draft'] ?? ''));
            $lang  = (string)($_POST['lang'] ?? 'Bangla');
            Db::run("UPDATE sl_reply_task SET draft = ?, draft_lang = ? WHERE id = ?",
                [$draft, $lang, $id]);

            $row = Db::row(
                "SELECT t.id AS task_id, m.ext_id, m.url,
                        ch.external_id AS page_id, ch.handle AS page_name
                   FROM sl_reply_task t
                   JOIN sl_mention m  ON m.id = t.mention_id
                   JOIN sl_channel ch ON ch.brand_id = m.brand_id
                                     AND ch.platform = 'FACEBOOK' AND ch.access = 'OWNED'
                  WHERE t.id = ?", [$id]);

            if ($draft === '') {
                $msg = 'Write the reply first — Submit sends exactly what is in the box.'; $tone = 'bad';
            } elseif (!$row) {
                $msg = 'This task has no Facebook comment behind it (or the Page is not an owned channel), '
                     . 'so there is nowhere to post. Reply from the permalink and mark it handled.'; $tone = 'bad';
            } else {
                $ids   = ReplyAgent::commentCandidates($row);
                $token = ReplyAgent::pageToken(ReplyAgent::pageIdFor($row),
                    (string)$row['page_id'], (string)$row['page_name']);
                if (!$ids) {
                    $msg = 'The collected permalink carries no comment id, so the portal cannot aim the reply. '
                         . 'Open the live comment, reply there, and mark this handled.'; $tone = 'bad';
                } elseif ($token === null) {
                    $msg = 'No Page token for ' . e((string)$row['page_name'])
                         . '. Save one with bin/reply-agent.php --set-token, then Submit again.'; $tone = 'bad';
                } else {
                    $r = ['ok' => false, 'id' => '', 'error' => 'no id tried'];
                    foreach ($ids as $cid) {
                        $r = ReplyAgent::postReply($cid, $draft, $token);
                        if ($r['ok']) break;
                    }
                    if ($r['ok']) {
                        Db::run("UPDATE sl_reply_task
                                    SET status='DONE', done_at=NOW(), posted_reply_id = ?,
                                        posted_at=NOW(), post_error='', assigned_to = ?
                                  WHERE id = ?",
                            [$r['id'], mb_substr((string)(Auth::user()['full_name'] ?? 'portal'), 0, 120), $id]);
                        $msg = 'Posted to Facebook as ' . e((string)$row['page_name']) . '. The record is kept here.';
                    } else {
                        Db::run("UPDATE sl_reply_task SET post_error = ? WHERE id = ?",
                            [mb_substr($r['error'], 0, 500), $id]);
                        $msg = 'Facebook refused it: ' . e($r['error'])
                             . ' — the draft is saved; reply from the permalink if this persists.'; $tone = 'bad';
                    }
                }
            }
        }
    }
}

// One queue. The approval tab is gone: whoever writes the reply
// submits it, and Submit posts it to Facebook as the Page.
$queue = Insights::replyQueue('OPEN', $scope);

$sel = (int)($_GET['id'] ?? 0);
$current = null;
foreach ($queue as $q) if ((int)$q['id'] === $sel) { $current = $q; break; }
$current ??= $queue[0] ?? null;

/* The guardrails. Deliberately specific to building materials: a
   careless reply about a structural product is a warranty problem,
   not just a PR one. The reply agent is bound by the same list --
   ReplyAgent bakes it into the drafting prompt. */
$guardrails = ReplyAgent::GUARDRAILS;
$agentOn = ReplyAgent::enabled();

$arms = BrandRegistry::arms(Unit::id());
$bn = static fn($id, $name) => $arms[(int)$id] ?? (string)$name;
shell_head('Reply agent', 'reply.php', ['Action']);
?>

<h1>Reply agent</h1>
<p class="lede">
  The queue of public comments waiting on a person — complaints and buyers first.
  <?php if ($agentOn): ?>
    The agent answers safe questions and praise itself; everything here got only the holding
    line (“our team will get back to you”), so <strong>the commenter is waiting on you</strong>.
  <?php endif; ?>
  Write the answer and press <strong>Submit</strong> — the portal posts it to Facebook as the Page.
</p>

<?php notice($msg === '' ? '' : e($msg), $tone); ?>

<div class="toolbar">
  <div class="tabs">
    <span class="is-active" style="padding:6px 10px">Needs a person · <?= count($queue) ?></span>
  </div>
</div>

<?php if (!$queue): ?>
  <?php notice('<strong>Nothing in this queue.</strong> Tasks arrive from comments on our own Pages, '
    . 'which the marketing app already reads and classifies. If this is a fresh install, run '
    . '<span class="kbd">php tools/seed_demo.php</span> to populate it.', 'info'); ?>
<?php else: ?>

<div class="reply">

  <!-- the queue -->
  <div class="qlist">
    <?php foreach ($queue as $q): ?>
      <a class="qitem<?= $current && (int)$q['id'] === (int)$current['id'] ? ' is-active' : '' ?>"
         href="reply.php?id=<?= (int)$q['id'] ?>">
        <span class="qitem__top">
          <span class="qitem__who"><?= e((string)($q['author'] ?? 'Unknown')) ?></span>
          <span class="qitem__when"><?= $q['said_at'] ? e(date('M j, g:i A', strtotime((string)$q['said_at']))) : '' ?></span>
        </span>
        <span class="qitem__txt"><?= e(mb_substr((string)$q['body'], 0, 110)) ?></span>
        <span class="kan__meta">
          <?= riskPill((string)$q['risk']) ?>
          <?php if ($q['category']): ?><span class="pill"><?= e((string)$q['category']) ?></span><?php endif; ?>
          <?php if (($q['mode'] ?? '') === 'HOLDING'): ?><span class="pill">holding sent</span><?php endif; ?>
        </span>
      </a>
    <?php endforeach; ?>
  </div>

  <!-- the post -->
  <div>
    <?php if ($current): ?>
    <div class="post">
      <div class="post__hd">
        <span class="post__av"><?= e(mb_strtoupper(mb_substr((string)($current['author'] ?? '?'), 0, 2))) ?></span>
        <div>
          <strong style="font-size:13px"><?= e((string)$current['author']) ?></strong>
          <div class="muted" style="font-size:11.5px">
            <?= e((string)$current['author_handle']) ?>
            <?php if ($current['community_name']): ?> · in <?= e((string)$current['community_name']) ?><?php endif; ?>
          </div>
        </div>
      </div>
      <p class="post__body"><?= e((string)$current['body']) ?></p>
      <?php if (!empty($current['url'])): ?>
        <p style="margin:6px 0 0"><a href="<?= e((string)$current['url']) ?>" target="_blank"
           rel="noopener">Open the live comment ↗</a>
           <span class="muted" style="font-size:11px">— always read it in place before replying;
           the thread may have moved on since it was collected.</span></p>
      <?php endif; ?>
      <div class="post__stats">
        <span><?= num($current['likes']) ?> reactions</span>
        <span><?= num($current['comments_n']) ?> comments</span>
        <span><?= num($current['shares_n']) ?> shares</span>
        <span><?= e((string)$current['platform']) ?></span>
        <?php if ($current['lang']): ?><span><?= strtolower((string)$current['lang']) === 'bn' ? 'Bangla' : 'English' ?></span><?php endif; ?>
      </div>
    </div>

    <div class="post" style="margin-top:12px">
      <h3 style="font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:var(--ink-3);margin:0 0 9px">Draft a reply</h3>
      <?php if (($current['mode'] ?? '') === 'HOLDING' && !empty($current['posted_at'])): ?>
        <?php notice('The agent already posted the holding line on '
          . e(date('M j, g:i A', strtotime((string)$current['posted_at'])))
          . ' — the commenter has been acknowledged and is waiting for the real answer. '
          . 'The draft below is the engine\'s suggestion'
          . (empty($current['engine_code']) || $current['engine_code'] === 'none'
             ? '' : ' (' . e((string)$current['engine_code']) . ')')
          . '; it has not been checked by anyone.', 'info'); ?>
      <?php elseif (!empty($current['post_error'])): ?>
        <?php notice('<strong>Posting failed:</strong> ' . e((string)$current['post_error'])
          . ' — nothing reached the commenter. Reply by hand from the permalink above.', 'bad'); ?>
      <?php endif; ?>
      <form method="post">
        <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
        <input type="hidden" name="id" value="<?= (int)$current['id'] ?>">
        <div class="field">
          <textarea name="draft" placeholder="Write the reply here. The guardrails on the right are not advice — a careless answer about a structural product creates a warranty obligation."><?= e((string)($current['draft'] ?? '')) ?></textarea>
        </div>
        <div class="toolbar" style="margin:0">
          <select name="lang" style="width:auto">
            <?php foreach (['Bangla', 'English', 'Banglish'] as $l): ?>
              <option value="<?= $l ?>"<?= ($current['draft_lang'] ?? '') === $l ? ' selected' : '' ?>><?= $l ?></option>
            <?php endforeach; ?>
          </select>
          <span class="toolbar__sp"></span>
          <button class="btn btn--ghost" name="do" value="save">Save draft</button>
          <button class="btn btn--ghost" name="do" value="complete">Mark as handled</button>
          <button class="btn btn--dark" name="do" value="submit"
                  onclick="return confirm('Post this reply to Facebook as the Page?')">Submit — post to Facebook</button>
        </div>
      </form>
      <p class="muted" style="font-size:11.5px;margin:11px 0 0">
        <strong>Submit posts for real.</strong> What lands in this queue is held back on
        purpose — complaints, buyers and anything needing a company fact wait for a person.
        You write it, Submit sends it as the Page, and this portal keeps the record: who
        posted what, when, and Facebook's id for the reply.
      </p>
    </div>
    <?php endif; ?>
  </div>

  <!-- context -->
  <div>
    <?php if ($current): ?>
    <div class="sidebox">
      <h3>About the author</h3>
      <div class="kvs">
        <div class="kv"><span>Followers</span><span><?= num($current['author_followers'] ?? null) ?></span></div>
        <div class="kv"><span>Community</span><span><?= e((string)($current['community_name'] ?? '—')) ?></span></div>
        <div class="kv"><span>Sentiment</span><span><?= sentimentPill($current['sentiment'] ?? null) ?></span></div>
        <div class="kv"><span>Est. reach</span><span><?= num($current['est_reach'] ?? null) ?> <?= provenance('ESTIMATED') ?></span></div>
      </div>
    </div>

    <div class="sidebox">
      <h3>Reply guardrails</h3>
      <ul class="rail">
        <?php foreach ($guardrails as $g): ?><li><?= e($g) ?></li><?php endforeach; ?>
      </ul>
    </div>

    <div class="sidebox">
      <h3>Activity</h3>
      <div class="kvs">
        <div class="kv"><span>Detected</span><span><?= $current['said_at'] ? e(date('M j, g:i A', strtotime((string)$current['said_at']))) : '—' ?></span></div>
        <div class="kv"><span>Brand</span><span><?= ($current['brand_name'] ?? null) === null ? '—' : e($bn($current['brand_id'] ?? 0, $current['brand_name'])) ?></span></div>
        <div class="kv"><span>Category</span><span><?= e((string)$current['category']) ?: '—' ?></span></div>
        <div class="kv"><span>Risk</span><span><?= riskPill((string)$current['risk']) ?></span></div>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php shell_foot();
