<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/Templates/shell.php';

if (isset($_GET['logout'])) {
    Auth::logout();
    header('Location: login.php');
    exit;
}
if (Auth::check()) {
    header('Location: index.php');
    exit;
}

$error = '';
$staffId = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::checkToken($_POST['_t'] ?? null)) {
        $error = 'That form had gone stale. Try again.';
    } else {
        $staffId = trim((string)($_POST['staff_id'] ?? ''));
        $r = Auth::login($staffId, (string)($_POST['password'] ?? ''));
        if ($r['ok']) {
            $next = (string)($_GET['next'] ?? 'index.php');
            // Only ever redirect within this portal -- an open redirect
            // on a login page is how a phishing link gets its polish.
            if (!preg_match('~^[a-z0-9_.-]+\.php(\?.*)?$~i', $next)) $next = 'index.php';
            header('Location: ' . $next);
            exit;
        }
        $error = $r['error'];
    }
}

?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in · Anwar Social Recall</title>
<link rel="icon" type="image/png" href="assets/anwar-logo.png">
<link rel="stylesheet" href="assets/app.css?v=9">
<script>(function(){ try { var s = localStorage.getItem('sl-theme'); if (s) document.documentElement.setAttribute('data-theme', s); } catch(e){} })();</script>
</head>
<body class="auth-body">
<div class="auth">

  <section class="auth__brand">
    <div class="auth__brandtop">
      <img class="auth__logo" src="assets/anwar-logo.png" alt="Anwar Group">
      <span class="auth__kicker">Anwar Group</span>
    </div>

    <div class="auth__hero">
      <h1 class="auth__title">Anwar Social Recall</h1>
      <p class="auth__sub">Every brand beside its rivals on one screen — followers, posts and
        engagement across Facebook, YouTube and the answer engines, remembered and ranked for
        all four business units.</p>
    </div>

    <div class="auth__slider" aria-hidden="true">
      <div class="auth__slide auth__slide--1">
        <article class="auth__pcard">
          <span>Share of engagement — Anwar Ispat</span>
          <div class="auth__ring" style="--p:97"><b>97%</b></div>
        </article>
      </div>
      <div class="auth__slide auth__slide--2">
        <article class="auth__pcard">
          <span>Posts by profile, this week</span>
          <div class="auth__pbars">
            <i style="height:100%"></i><i style="height:40%"></i><i style="height:16%"></i>
            <i style="height:62%"></i><i style="height:26%"></i>
          </div>
        </article>
      </div>
      <div class="auth__slide auth__slide--3">
        <article class="auth__pcard">
          <span>Rivals this week</span>
          <div class="auth__feed">
            <p><b>BSRM</b><span>20 posts · 4.3K eng</span></p>
            <p><b>AKS</b><span>3 posts</span></p>
            <p><b>KSRM</b><span>1 post</span></p>
          </div>
        </article>
      </div>
    </div>
    <div class="auth__dots" aria-hidden="true"><i></i><i></i><i></i></div>
  </section>

  <section class="auth__panel">
    <div class="auth__form">
      <h2>Sign in</h2>
      <p class="auth__formsub">Welcome back. Use your marketing-portal staff ID and password.</p>

      <?php if ($error !== ''): ?><?php notice(e($error), 'bad'); ?><?php endif; ?>
      <?php if (Db::mkt() === null): ?>
        <?php notice('<strong>The login records are not reachable.</strong> ' . e(Db::mktReason()), 'bad'); ?>
      <?php endif; ?>

      <form method="post" autocomplete="on">
        <input type="hidden" name="_t" value="<?= e(Auth::token()) ?>">
        <div class="field">
          <label for="staff_id">Staff ID</label>
          <input type="text" id="staff_id" name="staff_id" value="<?= e($staffId) ?>"
                 inputmode="numeric" autocomplete="username" required autofocus>
        </div>
        <div class="field">
          <label for="password">Password</label>
          <input type="password" id="password" name="password" autocomplete="current-password" required>
        </div>
        <button class="auth__btn" type="submit">Sign in</button>
      </form>

      <p class="auth__foot">
        Same account as the marketing portal — not a new one. One sign-in reaches all four
        business units; slide between them once you are in. Passwords are checked against the
        marketing app, never stored here, and cannot be changed from this portal.<br>
        Made by the <strong>Digital Transformation Team</strong>.
      </p>
    </div>
  </section>

</div>
</body>
</html>
