# Meta App Review — the two approvals this portal is waiting for

App: **Marketing** (App ID `2589930184801546`) — the same app whose Page tokens
already power the reply agent.

Two features to request, one dashboard trip:

| Feature | What it unlocks in this portal | Review weight |
|---|---|---|
| **oEmbed Read** | FB watchlist auto-fills Page names, pictures, sizes | Light — usually days |
| **Page Public Content Access (PPCA)** | Rival Pages' posts + engagement flow into Competitor posts automatically (`FacebookPublicCollector` is already built; flip `FB_PPCA_APPROVED=true` on approval) | Heavy — App Review **and** Business Verification, typically 2–6 weeks |

---

## Step 0 — Business Verification (PPCA requires it; do this first)

developers.facebook.com → the **Marketing** app → **Settings → Basic →
Verification**, or Business Manager → **Security Centre → Start Verification**.

Meta will ask for, in the legal entity's name (Anwar Group / the entity that
owns the Pages):

- Legal business name and address — must match the documents exactly
- A registration document: certificate of incorporation / trade licence
- A utility bill or bank statement showing name + address
- A business phone number or email on the company domain (they verify it)

Only someone with the company's papers can do this part. Everything else below
is paste-ready.

---

## Step 1 — App Review requests

developers.facebook.com → Marketing app → **App Review → Permissions and
Features** → search each feature → **Request Advanced Access**.

### 1a. oEmbed Read — paste this as the usage description

> Our company (Anwar Group of Industries, Bangladesh — building materials:
> cement, steel, polymer, roofing) operates an internal social-listening portal
> used only by our own marketing employees. The portal keeps a watchlist of
> Facebook Pages relevant to our market. We use oEmbed Read for exactly one
> purpose: when an employee adds a Page URL to the watchlist, we call the
> oEmbed endpoint to display that Page's correct public name and thumbnail
> inside our internal dashboard, so the watchlist is readable. No end-user
> data is involved, nothing is republished outside our internal tool, and the
> endpoint is called at most once per watched Page per hour.

### 1b. Page Public Content Access — paste this as the usage description

> Anwar Group of Industries (Bangladesh) manufactures building materials —
> cement, steel, polymer pipes and fittings, and roofing sheets — under brands
> including Anwar Cement, Anwar Ispat, A1 Polymer and Anwar Cement Sheet. We
> operate five official Facebook Pages through this app today (reading our own
> Pages' insights and replying to our own Pages' comments).
>
> We request Page Public Content Access for **competitive benchmarking**: our
> internal marketing-analytics portal tracks roughly 48 competitor brands in
> the Bangladeshi building-materials market (for example Shah Cement, BSRM,
> and comparable manufacturers). We already benchmark their public YouTube
> channels and press coverage; PPCA would let us include their **public
> Facebook Page posts and public engagement counts** in the same internal
> dashboards: share of voice, posting frequency, campaign timing, and
> engagement benchmarks against our own measured Page performance.
>
> Specifically, the portal would call `GET /{page-id}/posts` (public posts of
> identified competitor Pages on our configured list) and read public fields:
> message, permalink, created time, and public reaction/comment/share counts.
>
> Data handling: results are stored in our own MySQL database on our own
> server, displayed only inside an internal, password-protected portal used by
> our marketing employees (fewer than 20 people). We do not collect data about
> individual people — Page-level public content only. We do not sell, license,
> resell or share the data with any third party, do not use it for
> surveillance, and do not republish it. Rows are deleted when a competitor is
> removed from our tracked list, and on any valid request from Meta.

### The screencast (Meta requires one for PPCA)

Record 2–4 minutes, no sound needed, showing the portal at
`https://listening.a1polymer.net` (or the IP portal):

1. Sign in — shows it is a closed internal tool.
2. **Competitors** screen — the tracked rival brand list.
3. **Competitor posts** screen — show rival YouTube posts flowing today, and
   say (in a caption) that approved Facebook Page posts would appear here
   identically.
4. **Channels** screen — show a competitor's Facebook channel row sitting
   `UNRESOLVED`/waiting.
5. **FB watchlist** — paste a rival Page URL, show it joins the tracking list.

Upload it in the App Review request where Meta asks "show us how your app
uses this feature".

### Data-handling questionnaire — short answers that match the code

- *Who accesses the data?* Internal marketing employees of Anwar Group only;
  the portal requires login and runs on our own server.
- *Where is it stored?* Our own MySQL database (DigitalOcean droplet we
  control), daily backups on the same volume, never a third party.
- *Do you share/sell data?* No, to both.
- *Do you serve ads with it?* No.
- *Deletion policy.* Removing a competitor from the register deletes its rows;
  we honour deletion requests from Meta within 30 days.
- *AI usage.* Public post text may be summarised by AI models to produce
  internal competitive summaries; no model training on the data.

---

## Step 2 — the day each approval lands

- **oEmbed Read:** nothing to configure — the watchlist's hourly sweep starts
  succeeding on its own (`FbWatch` falls back from HTML to whatever answers).
- **PPCA:** Dokploy → Environment → set `FB_PPCA_APPROVED=true` → Deploy.
  Then on the Channels screen link each rival's Facebook channel (or run
  `php bin/resolve-channels.php`), and the Saturday sync starts pulling their
  posts into Competitor posts, Share of voice and Brand health.

If Meta rejects the first attempt (common), the rejection names the missing
piece — usually a clearer screencast. Resubmit with that piece; second
attempts routinely pass.

---

## Reality check from inside the dashboard (29 Dec 2026)

Walked the actual Marketing-app dashboard and Meta's current docs. Three
corrections to the plan above:

1. **This app uses Meta's NEW use-case dashboard, and PPCA is not offered in
   any available use case** — not under "Manage everything on your Page", not
   in the add-use-case catalogue. PPCA still exists platform-wide (docs
   confirm: App Review + Business Verification, "possibly extra contracts"),
   but on new-style apps Meta does not let you self-serve the request until
   the business side is in order. The route is therefore:
   a. Complete **Business Verification** first (Settings → Basic).
   b. Set the app **Live** (it currently says Unpublished).
   c. Re-check the Pages use case; if PPCA still is not offered, open a
      **Meta Direct Support** ticket (available to verified businesses) and
      request the Page Public Content Access feature for app 2589930184801546
      — paste the PPCA usage text from this document as the justification.

2. **oEmbed was gutted in Nov 2025**: Meta deprecated the Facebook page-post
   oEmbed endpoint and removed author_name / author_url / thumbnail from
   oEmbed responses. It is no longer worth an application for watchlist
   names. The watchlist's name box and the hourly og-sweep remain the
   working answer.

3. **The submission queue holds ~40 unsubmitted permission requests** (left
   from token setup). Do NOT submit that pile as-is — a kitchen-sink
   submission with no usage notes invites blanket rejection, and the own-Page
   tokens already work without Advanced Access. Before any submission, use
   "remove" to trim the queue down to exactly what is being requested.

---

## State as of 29 Dec 2026, evening — one human step remains

Done today, from inside the dashboards:

- **Privacy policy is live and registered.** Public page at
  https://sumaiya-rahman-liza.github.io/anwar_social_recall_intelligence/privacy.html
  (GitHub Pages; Meta's validator rejects nip.io/IP-style hosts), saved into the
  app's Basic settings as both Privacy Policy URL and Data Deletion URL.
  A copy also serves from the portal at /privacy.php.
- **The Publish page confirms the whole chain hangs on ONE gate**: Business
  verification. Everything else for going Live is in place.
- **The app has no business portfolio connected**, and the connect dialog offers
  the developer account (Liza) only "Create new account" — meaning that login
  is not a full-control admin of any existing portfolio (AGI BM Account,
  Anwar Cement Sheet, Anwar Ispat Ltd, AnwarCement). Security Centre on AGI BM
  also refuses her role.

**The one human step** (an admin of the business portfolio that owns the five
Pages — likely AGI BM Account):

1. Business settings → Users → People → make the developer account a full-control
   **admin** of the portfolio (or do steps 2–3 themselves).
2. developers.facebook.com → Marketing app → **Verification → Business
   portfolio** → connect the portfolio.
3. Security Centre → **Start verification** → upload trade licence + utility
   bill matching the legal name.

After approval: Publish → Live becomes clickable, and PPCA becomes requestable
(use the texts in this document).

**Free rival-page intelligence running meanwhile** — Fanpage Karma (Shah, Crown,
AKS, BSRM, KSRM), Metricool (GPH Ispat, RFL Pipe and Fittings, Seven Rings,
Madina Polymer + 1 free slot), weekly CSV import into the portal, and Meta
Business Suite's own **Insights → Benchmarking → Businesses to watch** where the
team can add the same pages for Meta-native tracking (verified official pages:
shahcementbd, crowncementbangladesh, Steel.AKS, bsrmbangladesh, ksrmbangladesh,
SevenRingsCement, gphispat.com.bd, madinapolymer.bd, RFLPIPEnFITTINGS).
