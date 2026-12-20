<?php
declare(strict_types=1);

/**
 * Shared furniture for the AI Recall screens.
 *
 * Every one of them is a view of ONE audit, so they all need the same
 * three things: which audit is being read, a row of tabs to move
 * between views of it, and an honest statement of whether anything is
 * switched on at all.
 */

/**
 * The audit being viewed: ?audit=N, else the latest for this unit.
 *
 * THE AUDIT ID IS SCOPED TO THE UNIT, for the same reason `Unit::set()`
 * refuses a unit outside the signer's scope: an id in a query string is
 * not a permission.
 *
 * It is also what makes the slider honest. `unitSlider()` sends you back
 * to the URL you were on, query string and all, so sliding from Ispat to
 * Cement on `ai-competitors.php?audit=9` used to re-render audit 9 --
 * Ispat's -- under the heading "Anwar Cement", with AKS rebar sitting in
 * a cement table. Every AI screen looked frozen on whichever unit ran the
 * most recent audit. An out-of-unit id now falls back to this unit's own
 * latest audit rather than being honoured.
 */
function aiAudit(): ?array
{
    $unit = Unit::id();
    $id = (int)($_GET['audit'] ?? 0);
    if ($id > 0) {
        $a = Db::row("SELECT * FROM sl_ai_audit WHERE id = ?", [$id]);
        // sbu_id NULL is a group-wide audit and belongs to every unit.
        if ($a && ($unit <= 0 || $a['sbu_id'] === null || (int)$a['sbu_id'] === $unit)) return $a;
    }
    return AiRecall::latestAudit($unit ?: null);
}

/** Tabs across the top of every AI screen, plus the run button. */
function aiNav(string $active, ?array $audit): void
{
    $tabs = [
        'ai.php'            => 'Visibility',
        'ai-competitors.php'=> 'Competitors',
        'ai-prompts.php'    => 'Questions',
        'ai-answers.php'    => 'Answers',
        'ai-citations.php'  => 'Citations',
        'ai-actions.php'    => 'Actions',
        'ai-audits.php'     => 'Audits',
    ];
    // Only pin ?audit= when looking at an OLDER run.
    //
    // Carrying the id on every tab is what made the section look
    // frozen: slide to another unit and the slider hands you back the
    // same URL, id and all. Dropping it for the unit's latest audit
    // means the normal case has a clean URL that simply follows
    // whichever unit you are in, and an explicit id only survives
    // while you are deliberately reading history.
    $latest = AiRecall::latestAudit(Unit::id() ?: null);
    $isLatest = $audit && $latest && (int)$audit['id'] === (int)$latest['id'];
    $q = ($audit && !$isLatest) ? '?audit=' . (int)$audit['id'] : '';
    ?>
    <div class="toolbar">
      <div class="tabs">
        <?php foreach ($tabs as $href => $label): ?>
          <a href="<?= e($href . $q) ?>" class="<?= $active === $href ? 'is-active' : '' ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
      </div>
      <span class="toolbar__sp"></span>
      <?php if ($audit): ?>
        <span class="muted" style="font-size:11.5px">
          <?php /* The unit is named here as well as in the heading, so
                   there is no doubt whose audit is on screen. */ ?>
          <strong><?= e(Unit::name()) ?></strong> ·
          <?= e((string)$audit['label']) ?> ·
          <?= (int)$audit['answers_n'] ?> answers ·
          <?= e(ago((string)$audit['started_at'])) ?>
          <?php if (!$isLatest): ?>
            · <a href="<?= e($active) ?>">back to latest</a>
          <?php endif; ?>
        </span>
      <?php endif; ?>
      <form method="post" action="ai.php" style="margin:0;display:flex;gap:6px;align-items:center">
        <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
        <input type="hidden" name="do" value="run">
        <select name="max" style="width:auto;font-size:12px;padding:5px 8px">
          <option value="5">5 questions</option>
          <option value="8" selected>8 questions</option>
          <option value="16">16 questions</option>
          <option value="0">All questions</option>
        </select>
        <button class="btn btn--dark btn--sm" type="submit">+ New audit</button>
      </form>
    </div>
    <?php
}

/**
 * Is anything actually switched on?
 *
 * Shown on every AI screen rather than only on Setup, because the
 * commonest reason one of these pages is empty is that no engine has
 * a key — and a reader should never have to go hunting for that.
 */
function aiReadiness(?array $audit): void
{
    $engines = AiEngine::all();
    $live = array_values(array_filter($engines, static fn($e) => $e['status'] === 'ACTIVE'));

    if (!$live) {
        notice('<strong>No answer engine is connected yet, so nothing can be measured.</strong> '
            . 'This section needs an API key from at least one of ChatGPT, Gemini, DeepSeek, '
            . 'Perplexity, Claude or Grok. <strong>DeepSeek and Gemini are the cheapest to start '
            . 'with</strong> — a full audit of 34 questions costs a few US cents. '
            . 'Add one on <a href="setup.php">Setup</a>.', 'warn');
        return;
    }

    $names = implode(', ', array_column($live, 'name'));
    $broken = array_values(array_filter($live, static fn($e) => trim((string)$e['last_error']) !== ''));

    if ($broken) {
        // One engine failing is not the section failing: say which one,
        // say how many are fine, and keep it short -- a full quota
        // error body on every screen reads as if everything is broken.
        $okCount = count($live) - count($broken);
        $msg = $okCount > 0
            ? sprintf('%s is failing (%s). The other %d engine(s) are fine.',
                e($broken[0]['name']), e(mb_substr((string)$broken[0]['last_error'], 0, 140)),
                $okCount)
            : sprintf('%s last failed: %s. Check the key on <a href="setup.php">Setup</a>.',
                e($broken[0]['name']), e(mb_substr((string)$broken[0]['last_error'], 0, 200)));
        notice('<strong>' . $msg . '</strong>', $okCount > 0 ? 'info' : 'bad');
    }

    if (!$audit) {
        notice('<strong>' . count($live) . ' engine(s) ready:</strong> ' . e($names)
            . '. Run the first audit from the button above.', 'info');
    }
}

/** How a company was spoken of, as a pill. */
function stancePill(string $stance): string
{
    return match ($stance) {
        'RECOMMENDED' => '<span class="pill pill--pos">Recommended</span>',
        'WARNED'      => '<span class="pill pill--neg">Warned against</span>',
        default       => '<span class="pill">Just listed</span>',
    };
}
