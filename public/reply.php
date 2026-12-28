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
            $msg = 'Draft saved. It still needs a human to post it — this portal never publishes.';
        } elseif ($id && $do === 'complete') {
            Db::run("UPDATE sl_reply_task SET status='DONE', done_at=NOW() WHERE id = ?", [$id]);
            $msg = 'Marked as handled.';
        } elseif ($id && $do === 'approve') {
            Db::run("UPDATE sl_reply_task SET status='NEEDS_APPROVAL' WHERE id = ?", [$id]);
            $msg = 'Sent for approval.';
        }
    }
}

$tab = ($_GET['tab'] ?? 'NEEDS_REPLY') === 'NEEDS_APPROVAL' ? 'NEEDS_APPROVAL' : 'NEEDS_REPLY';
$queue = Insights::replyQueue($tab, $scope);
$nReply   = count(Insights::replyQueue('NEEDS_REPLY', $scope));
$nApprove = count(Insights::replyQueue('NEEDS_APPROVAL', $scope));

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
    The reply agent answers safe questions and praise itself; everything here got only the
    holding line (“our team will get back to you”), so <strong>the commenter is waiting on you</strong>.
  <?php else: ?>
    The reply agent drafts here but <strong>posting stays manual</strong> until
    REPLY_AGENT_AUTOPOST is switched on in the environment.
  <?php endif; ?>
</p>

<?php notice($msg === '' ? '' : e($msg), $tone); ?>

<div class="toolbar">
  <div class="tabs">
    <a href="reply.php?tab=NEEDS_REPLY" class="<?= $tab === 'NEEDS_REPLY' ? 'is-active' : '' ?>">Needs reply <?= $nReply ?></a>
    <a href="reply.php?tab=NEEDS_APPROVAL" class="<?= $tab === 'NEEDS_APPROVAL' ? 'is-active' : '' ?>">Needs approval <?= $nApprove ?></a>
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
         href="reply.php?tab=<?= $tab ?>&id=<?= (int)$q['id'] ?>">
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
          <?php if ($tab === 'NEEDS_REPLY'): ?>
            <button class="btn btn--ghost" name="do" value="approve">Send for approval</button>
          <?php endif; ?>
          <button class="btn btn--dark" name="do" value="complete">Mark as handled</button>
        </div>
      </form>
      <p class="muted" style="font-size:11.5px;margin:11px 0 0">
        <?php if ($agentOn): ?>
          <strong>What lands here is held back on purpose.</strong> The agent answers only what
          is safe under the guardrails; complaints, buyers and anything needing a company fact
          wait for a person. You write it, you post it from the permalink, and this portal
          keeps the record.
        <?php else: ?>
          <strong>No auto-send, by design.</strong> A reply from a building-materials brand can
          become a warranty commitment. A person writes it, a person posts it, and this portal
          keeps the record.
        <?php endif; ?>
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
