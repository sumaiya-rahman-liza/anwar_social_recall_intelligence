<?php
declare(strict_types=1);

/*
 * The privacy policy, served without a login.
 *
 * Meta requires a public privacy policy URL before an app may go
 * Live, and honesty requires the policy to describe what this portal
 * actually does -- which it can, because the portal does little:
 * it reads our own Pages, answers our own commenters, and keeps the
 * records on our own server.
 */

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';
header('Content-Type: text/html; charset=utf-8');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Privacy Policy · Anwar Social Listening</title>
<style>
  body { font: 15px/1.65 -apple-system, "Segoe UI", Roboto, sans-serif; color: #1c1e21;
         max-width: 720px; margin: 40px auto; padding: 0 20px; }
  h1 { font-size: 26px; } h2 { font-size: 18px; margin-top: 28px; }
  .muted { color: #65676b; font-size: 13px; }
</style>
</head>
<body>
<h1>Privacy Policy</h1>
<p class="muted">Anwar Social Listening — an internal tool of Anwar Group of Industries,
Dhaka, Bangladesh. Last updated: 29 December 2026.</p>

<h2>What this application is</h2>
<p>Anwar Social Listening is an internal marketing tool operated by Anwar Group of
Industries ("we"). It is used only by our own employees. It connects to Meta's APIs on
behalf of the Facebook Pages we ourselves operate (A1 Polymer, Anwar Cement, Anwar Ispat,
Anwar Cement Sheet, Anwar Dura Roof).</p>

<h2>What data we process</h2>
<ul>
  <li><strong>Our own Pages' data:</strong> posts, insights, and public comments made on our
      Pages' posts, including posts in which our Pages are tagged.</li>
  <li><strong>Public page information</strong> of businesses in our market, where Meta's
      APIs permit it.</li>
</ul>
<p>We do not collect private messages beyond what a user sends to our Pages, we do not
track individuals, and we do not process special categories of personal data.</p>

<h2>How we use it</h2>
<p>To respond to people who comment on or tag our Pages, and to produce internal marketing
analytics. Replies posted by this tool are clearly posted as our Pages.</p>

<h2>Storage, sharing, and retention</h2>
<p>Data is stored on servers we control. We do not sell, license, or share it with any
third party. It is retained while relevant to our marketing operations and deleted when a
tracked item is removed.</p>

<h2>Data deletion</h2>
<p>To request deletion of data this tool holds about your public comment or page, contact
us and we will delete it within 30 days.</p>

<h2>Contact</h2>
<p>Digital Transformation Team, Anwar Group of Industries —
<a href="mailto:hossainwaeez@gmail.com">hossainwaeez@gmail.com</a></p>
</body>
</html>
