# Anwar Social Listening

A competitive social-intelligence portal for Anwar Group — our own reach and
engagement against the 41 competitor brands in the group's brand register, across
Facebook, YouTube, Instagram and TikTok.

**The full system documentation** — every module, data source, model, stack
choice, fulfilled requirement, strength and known weakness — lives at
[`docs/SYSTEM-DOCUMENTATION.md`](docs/SYSTEM-DOCUMENTATION.md).

It is a separate application from the marketing portal at `mkt.a1polymer.net`, with its
own database. It reads that one (never writes to it) for two things: the staff logins,
so nobody gets a second password, and the five Anwar Facebook Pages' real reach, which
that app already collects hourly.

---

## Read this first: what is actually obtainable

The brief was "how much social media has seen our Anwar Group page, and what is our
competitors' reach". Half of that question has an honest answer and half does not, and
the whole design follows from the difference.

**Reach is not public.** Facebook, Instagram, TikTok and LinkedIn report reach and
impressions *only* to whoever holds an access token for the account. There is no API,
no partner tier, and no paid product that returns a competitor's reach. The expensive
listening suites — Markopolo, Brandwatch, Meltwater, Sprinklr — all **model** it from
public engagement. They are usually quiet about that; this portal is not.

So every figure here carries a badge:

| Badge | Meaning |
|---|---|
| **Measured** | From the account's own insights. Anwar channels only. A true figure. |
| **Public** | From the platform's public API. Engagement, followers, views — real, for anyone. |
| **Estimated** | Modelled from public engagement. Every competitor's reach. Never a platform's own number. |
| **By hand** | Typed in monthly, because no API will report it. |

A screen that mixes measured and estimated without saying which is which is lying, so
`reach` and `est_reach` are separate columns in the database and are never added up
without a label.

### Per platform, as of December 2026

| Platform | Our own reach | Competitor data | Notes |
|---|---|---|---|
| **YouTube** | Yes | **Complete** | Data API v3 returns subscribers, lifetime views, and per-video views/likes/comments for *any* public channel. Free API key, no approval, no business verification, and no account of ours needs to own anything. **This is the one platform where "their reach vs our reach" is a measured comparison** — a view count *is* reach. Start here. |
| **Facebook** | Yes | **Partial, gated** | Our Pages: full insights including true reach, already flowing from the marketing app. Competitor Pages need *Page Public Content Access* — App Review **plus** Business Verification, assessed by a human over weeks, with a real chance of rejection. It yields followers and per-post reactions/comments/shares. Never reach. |
| **Instagram** | Yes | **Partial** | `business_discovery` lets one Instagram Business account we own query any other public Business/Creator account: followers, media count, per-post likes and comments. Exact username only — there is no search. No reach, no demographics, ~200 calls/hour. |
| **TikTok** | No | **None** | No commercial route exists. The Research API is restricted to academic and non-profit researchers and answers "No" to commercial users outright; the Commercial Content API covers EU ads; the business APIs return only your own account. Competitor TikTok is entered by hand. |
| **LinkedIn** | Yes | **None** | Own Page analytics via the Marketing API. Nothing for other companies' pages. |
| **X / Twitter** | No | **None** | Public read access is paid and metered. Off by default. |

Two things that look like answers and are not:

- **Meta Ad Library API** shows competitor *ads*, but `ads_archive` only returns
  commercial ads delivered in the **EU/UK**. For a Bangladesh-only advertiser it returns
  nothing. Not wired up, deliberately.
- **CrowdTangle is gone** (shut down August 2024). Its replacement, the Meta Content
  Library, is restricted to approved academic and non-profit researchers. So
  "everyone talking about Anwar anywhere on Facebook" is not purchasable at any price
  through sanctioned channels.

### On scraping

Follower counts and post engagement on a public profile *can* be read by a script. On
every one of these platforms that breaches the terms of service the company has
accepted, and the accounts doing it get blocked. For a listed group's own marketing
department that is a poor trade against half an hour a month of manual entry, so no
scraper is included. If the business later decides it wants that data badly enough to
buy it, a licensed data vendor drops in as one more `Collector` — the schema already
carries a `source` column for exactly that.

### What this means in practice

With a free YouTube key and nothing else, you get a complete, defensible competitive
picture on YouTube and true measured figures for our five Facebook Pages. Everything
else is a judgement about how much the business wants to spend — weeks of Meta app
review, or thirty minutes a month of someone's time.

---

## How the estimated reach is built

We are in the unusual position of being able to calibrate rather than guess. On our own
Facebook Pages both numbers are visible for the same post, so their relationship is
fitted over our recent posts and that multiplier is what gets applied to a competitor's
public engagement:

```
est_reach ≈ k_engagement × engagement + k_follower × followers
```

Fitted by ordinary least squares on our own posts. The sample size and R² are stored
**with** the model and shown next to every estimate, so an estimate built on four posts
is labelled provisional rather than quietly presented as fact. Refit with
`php bin/sync.php --calibrate`.

Caveats stated plainly:

- It assumes a competitor's audience behaves like ours. For brands of similar size and
  sector — most of this set — that is fair. For a national FMCG page like RFL's it is
  weaker.
- Ranking is always more trustworthy than the absolute number.
- YouTube is exempt. It publishes real view counts, so there is nothing to model.

---

## Evidence, not assertions

Every mention carries the URL of the real post it came from, and a row with no working
permalink is marked UNVERIFIED. **Evidence mode** — on by default once any real data
exists — excludes those, so a report can be made entirely of things a sceptic could open
in a browser. Alarms only ever read verified rows, which is also why demo data can never
fire one.

Three ungated sources fill it, none of which is scraping:

| Source | Call | Gives | Cost |
|---|---|---|---|
| **YouTube search** | `search?q=<brand>&type=video` | every public video naming a brand, anywhere | 100 quota units/term |
| **YouTube comments** | `commentThreads?videoId=` | public comments under any video, ours or a rival's | 1 unit/page |
| **Google News RSS** | `news.google.com/rss/search` | press coverage with a live article link | free, no key |

Each returns a documented endpoint's own response, within a published quota, with no
pretending to be a browser — so nothing can be blocked for looking like a bot.

`php bin/sweep.php` runs all three. The news sweep works with no credentials at all;
verified live, it pulls ~250 real stories across the competitor set.

### Precision is enforced, not hoped for

A brand name in a headline is not enough. `NewsCollector::isRelevant()` requires a
whole-word match (hyphens count as part of the word), rejects sport and listings, and
demands industry, business or country context. Brands whose names are ordinary English
words — Smart, Crown, Fresh, Aman, Tiger, Scan, Premier, Diamond — need an industry term
specifically. Those rules exist because the naive version filed a **cricket prediction**
and a **Kenyan climate-finance story** as competitor coverage.

## The second half: AI Recall

A growing share of "which cement should I buy" never reaches a search results page. ChatGPT,
Gemini, Copilot and Perplexity answer it directly, name two or three brands, and the buyer
never sees a tenth link. **If Anwar is not one of those brands, we are invisible in a channel
that appears in no existing report.** The sidebar is divided accordingly: Social on top, AI
Recall below.

An audit asks every tracked question to every connected engine, stores the answer **in full**,
and extracts three things:

| | |
|---|---|
| **Brands** | which tracked companies were named, and in what order |
| **Stance** | recommended · just listed · warned against |
| **Citations** | which URLs the engine read before answering |

**Stance is the measure that matters.** Appearing in a table of eleven suppliers is not the
same as being the brand the engine tells somebody to buy; a portal that counts both as
"visibility" flatters itself.

Screens: **Visibility · Competitors · Questions · Answers · Citations · Actions · Audits.**

Nothing is scraped — each engine is asked through its own documented API with our own key.
The prompts never mention Anwar, because the moment a question names us it measures the
prompt rather than the engine's opinion. 35 starter questions ship in
`database/006_ai_questions.sql`, in English, Bangla and Banglish, because a Dhaka contractor
types *"chad dhalai er jonno kon cement bhalo"* and the engines answer that differently.

**To switch it on:** add one API key on Setup. DeepSeek and Gemini are the cheapest — a full
34-question audit costs a few US cents. **Perplexity is the one that cites its sources**,
which is what makes the Citations screen work; the others name brands without telling you
where they read about them.

Stated plainly: these models are non-deterministic and personalised. An audit measures what
the engines said **to us, from one place, with no chat history, at one moment**. It is a
sample, not a census — which is why every figure carries its answer count and why the Audits
screen plots the trend across runs.

## Clickable proof, with no API key

Every post links to the live item. The route that needs no credential at all:

```
https://www.youtube.com/feeds/videos.xml?channel_id=UC...
```

A published Atom feed YouTube serves for any public channel — no key, no quota, no approval,
the same kind of source as the Google News feed. Per video it carries the id, title,
published time, description, thumbnail, **view count and like count**, which is enough to
fill Content performance with rows that open the real video.

```bash
php bin/yt-feed.php --link=anwar-cement-sheet=UClFktTqhS5-YlvRwUfkpudw
php bin/yt-feed.php --link=anwar-ispat=@anwarispatltd     # handles resolve too
php bin/yt-feed.php --pull                                 # refresh everything linked
php bin/yt-feed.php --list                                 # what is linked, what is not
```

Pasting a channel URL on the **Channels** screen does the same thing and pulls immediately.
A handle is resolved by reading the channel id the page publishes about itself, then
confirmed by fetching the feed and reading the channel name back.

Verified end to end: linking Anwar Cement Sheet pulled 15 videos and Anwar Ispat 1 (107,002
views, 1,800 likes); the links return HTTP 200, the thumbnails load, and clicking a title in
the portal lands on the real video with its Bangla title intact.

Limits, stated: the feed gives the latest 15 videos per channel and no comment counts. It is
breadth today; the Data API key adds history, comments and search on top of the same tables.

## Content performance

A table of every post in the window, most reach first — thumbnail, title that opens the real
post, format, published date and time, reach, engagement broken into reactions / comments /
shares, video views and engagement rate. Modelled on the Digital Marketing table in the
marketing portal, because that is the view the team already reads.

Two differences, both about honesty: reach is marked *measured* on our own posts and
*estimated* on a competitor's, and a post with no permalink says **No public link** rather
than being dressed up as one that has. Demo posts deliberately carry no link — a
plausible-looking `facebook.com/...` URL that 404s is worse than an honest blank.

## One login, four units

**Staff ID and password. Nothing else.** The marketing app asks which unit you are before it
lets you in; this does not. One person, one login, and the slider in the header moves between
A1 Polymer, Anwar Cement, Anwar Ispat and Anwar Cement Sheet (← → also work). Cement shows cement: its own brands plus the
competitors in *its* markets. Verified — Ispat's loudest rival is BSRM, Cement's is Shah
Cement, and neither sees the other's.

A competitor can belong to more than one unit, and that is correct: Akij sells pipe, cement
and steel. Selection is separate from permission — `unit.php` refuses any unit outside the
signer's scope, so editing the URL reaches nothing.

## Alarms

Seven rule kinds — negative spike, complaint volume, unanswered buyers, competitor surge,
share drop, watched phrase, and a channel going quiet. Each alert stores the mention ids
behind it, so **"show me" is one click** and resolves to a list of openable posts.
Cooldowns are load-bearing: without them the same spike alarms every sync for three days
and everyone learns to ignore alarms.

## Run it

### Docker (one command)

```bash
docker compose up -d        # then open http://localhost:8080
```

With no APP_PORT set, Docker picks a random host port (so nothing on a
shared box can collide); `docker compose port app 80` says which. For
the fixed local port above, run `APP_PORT=8080 docker compose up -d`.

The container bootstraps itself: waits for MySQL, applies all three migrations, creates the
four unit logins, and seeds demo data so every screen has something in it. All of it is
idempotent, so a redeploy keeps the database and changes nothing.

Sign in with one of the four unit staff IDs and the password set in `DEMO_PASSWORD`.
The IDs and password are deployment configuration, not documentation — they live in the
environment, and the defaults must be changed before the site is reachable by anyone else.

### On Dokploy

Create a **Compose** service pointing at this repo, branch `main`, compose file
`docker-compose.yml`. Add your domain to the `app` service on port **80**. Set at minimum:

| Variable | Why |
|---|---|
| `DB_PASS`, `DB_ROOT_PASS` | Do not ship the defaults. |
| `DEMO_PASSWORD` | The four logins above. |
| `SL_KEY` | Seals every saved API key. Set it. See below. |
| `YOUTUBE_API_KEY` | The one key that unlocks real competitor data. |
| `SEED_DEMO=false` | Once real collection is running. |
| `AI_KEY_DEEPSEEK`, `AI_KEY_GEMINI`, `AI_KEY_CLOUDFLARE` | AI Recall. One is enough. |
| `CF_ACCOUNT_ID` | Required *in addition to* the key for Cloudflare — Workers AI takes the account id in the URL. Without it every call fails with a routing error that looks like a bad model name. |

#### The weekly schedule

Collection is a weekly batch, Saturday 20:00 Dhaka time, so quota and AI
credit are spent once, predictably, instead of dripping away on page
loads. Two Dokploy Schedules on the `app` service (cron is in UTC;
Dhaka is UTC+6, so Saturday 20:00 Dhaka = `0 14 * * 6`):

| Cron (UTC) | Command |
|---|---|
| `0 14 * * 6`  | `php /var/www/html/bin/sync.php --force --days=30` |
| `30 14 * * 6` | `php /var/www/html/bin/ai-audit.php` |

Set `SYNC_ON_PAGELOAD=false` in the environment so the dashboard stops
topping up between batches. The Weekly report screen (`weekly.php`)
reads this rhythm back: one column per week, the next run always shown.

#### Why `SL_KEY` matters more than it looks

`.env` is written by the entrypoint and lives in the image layer. `storage/` is
the only named volume. So a redeploy used to produce a container with no
`.env`, mint a fresh random `SL_KEY`, and leave every key sealed under the old
one as unreadable ciphertext — still sitting in the database, which *is*
persistent, still marked `ACTIVE`. The portal then reported "3 engines ready"
and failed every call with "No API key saved", which reads as a missing key
and sends you hunting for one that is already there.

The entrypoint now keeps a generated key in `storage/keys/sl_key` on the
volume, so credentials survive a redeploy even if you forget. Setting `SL_KEY`
explicitly is still better: it is the difference between a key you chose and a
key you are trusting a volume to remember.

If it has already happened, nothing is recoverable — re-enter the keys on
Setup. The symptom to recognise is an engine marked INACTIVE saying *the saved
key cannot be decrypted*.

#### A note on the free tiers

Gemini's free tier caps **generate_content at 20 requests a day**, which a
single four-unit audit passes before it finishes the first unit. An engine
that reports a spent quota is dropped for the rest of that run and noted on
the Audits screen, so the others finish; it answers normally again after the
reset (midnight Pacific, 14:00 Dhaka). DeepSeek and Cloudflare carry the run
in the meantime.

### Nothing stops the run

Every collector talks to a third-party endpoint that will eventually time
out, rate-limit or go down, so no single failure is allowed to end a job:

- **A spent engine is skipped, not fatal.** The audit drops it for that run
  and asks the others. Rate limits are per engine.
- **A throttled channel is retried, not abandoned.** A 503 on the YouTube
  feed doubles the wait rather than ending the sweep, and the channels still
  refused get another pass — the block is per IP and usually lifts within the
  sweep itself. A dead channel id is reported once and not retried, because
  waiting cannot fix it.
- **A failing unit does not take the others.** Each unit's press, search,
  comments, alarms and audit are isolated; one throw is recorded and the next
  job starts.

The exit code still reports failure (`2`), so cron and Dokploy health checks
see the problem — the run just collects everything it can first. If a sweep
looks slow, that is the backoff working.

### Demo data

Every demo row carries `is_demo = 1`, every screen counts them and shows a banner that
cannot be dismissed, and `php tools/seed_demo.php --clear` removes them all without touching
anything collected. The generator is not random noise — it encodes how this market behaves
(leaders out-post everyone, talk peaks Thursday evening and dies Friday morning, price and
availability dominate, most of it in Bangla inside contractor groups) so the charts show
something worth arguing with.

## Install without Docker

Needs PHP 8.1+ with PDO/MySQL, cURL and OpenSSL, and MySQL 8 / MariaDB 10.4+.
No Composer — the server is reachable by FTP only, so nothing here needs installing.

```bash
# 1. database
mysql -u root -p -e "CREATE DATABASE anwar_social CHARACTER SET utf8mb4"
mysql -u root -p anwar_social < database/001_schema.sql
mysql -u root -p anwar_social < database/002_seed_brands.sql
# (or paste both into phpMyAdmin, in that order)

# 2. config
cp .env.example .env     # then fill DB_*, and set SL_KEY before saving any API key

# 3. check
php bin/sync.php --health
```

Point the web server's document root at `public/`. Everything else — `app/`, `bin/`,
`database/`, `storage/`, `.env` — sits above it and is unreachable from a browser.

The seed creates **19 markets, 52 brands (11 Anwar + 41 competitors), 144 brand-market
pairings and 208 channel rows**. Almost every channel starts `UNRESOLVED` on purpose:
that is the worklist, and a brand with no account on file is counted as a blind spot,
never as a competitor with no followers.

### First run

```bash
# YouTube key in .env, then find the competitors' channels
php bin/resolve-channels.php              # suggests, changes nothing
php bin/resolve-channels.php --apply      # saves matches, all UNVERIFIED

# then confirm each on the Channels screen before quoting any figure from it —
# a wrong handle produces confident numbers about somebody else's channel

php bin/sync.php --force
```

---

## Operating

```bash
php bin/sync.php                      # everything due
php bin/sync.php --platform=YOUTUBE   # one platform
php bin/sync.php --dry-run            # what would be read
php bin/sync.php --health             # what is on, and why not
php bin/sync.php --calibrate          # refit the reach model
php bin/sync.php --sov=6              # rebuild 6 months of share of voice

php bin/sweep.php --only=news         # press, no credential needed
php bin/yt-feed.php --pull            # every linked channel's uploads
php bin/ai-audit.php --dry-run        # call count before you spend
php bin/ai-audit.php                  # ask every question to every engine
```

**Share of voice is built, not live.** `sl_sov` is a monthly rollup, so the
Share of voice screen reads "No engagement recorded" on a fresh install until
`--sov` has run once. It is not a sign of missing collection.

### What runs on a schedule, and what does not

Only `bin/sync.php` catches up by itself, on page load. The sweep, the feed
pull and the audit do not — nothing in the container calls them, so on Dokploy
they run exactly never unless you schedule them. A weekly cron on the host:

```bash
0 */6 * * *  docker compose exec -T app php bin/yt-feed.php --pull
30 4  * * *  docker compose exec -T app php bin/sweep.php --only=news
0 6   * * 1  docker compose exec -T app php bin/ai-audit.php
```

Audits are weekly on purpose. These models are non-deterministic and
personalised, so a daily run mostly measures their sampling temperature, and
each one costs money per engine per question.

**Scheduling.** There is no reachable scheduler on the marketing box — BT-Panel's
scheduler port is not routable from outside the building and there is no shell. So the
portal watches the clock itself and catches up whenever somebody opens the dashboard,
the same pattern `app/cron/facebook.php` documents in the marketing app. That work is
bounded (25 seconds, 12 channels) and lock-guarded, so two people opening the dashboard
at once cannot both start a sync.

A real scheduled task is better. On the Windows box:

```
schtasks /create /tn "AnwarSocialSync" /tr "D:\BtSoft\php\php.exe D:\path\to\bin\sync.php" /sc hourly
```

Then set `SYNC_ON_PAGELOAD=false`.

### YouTube quota

10,000 units a day. A channel read costs **1** unit (50 channels per call); a **search
costs 100**. So searching is confined to `bin/resolve-channels.php`, run deliberately,
and never happens during a sync. A full sync of all 52 brands costs well under 200
units. The collector counts units and stops itself before Google starts returning 403s.

---

## Screens

| | Screen | What it is for |
|---|---|---|
| | **Overview** | Headline figures with period-on-period change, net sentiment, share of voice, when the audience is awake, and what each platform will and will not tell us. |
| | **Custom reports** | A saved selection of widgets from the other screens. Reads live data — a saved question, not a frozen answer. |
| | **Quick search** | Keyword, hashtag or author across everything collected, with history. |
| Monitor | **Mentions** | Every mention, filterable by channel, topic, intent and sentiment. |
| Monitor | **Influencers** | The accounts that move this market, by share of conversation rather than follower count. Advocates and critics called out separately. |
| Monitor | **Media** | Press and online coverage, by outlet and tone. |
| Intelligence | **Brand health** | NPS over time, organic vs seeded, sentiment trend, and which topics carry the most risk by negative *share*. |
| Intelligence | **Community** | Which groups the conversation actually lives in, top voices, and the posting-time heatmap. |
| Intelligence | **Competitors** | Share of voice and share of *positive* conversation, trend over time, and a full competitive standing table. |
| Intelligence | **Trends** | Hashtags, keyword sentiment, engagement spikes, and Bangla/English word clouds. |
| Intelligence | **Share of voice** | Per market — posts, engagement and reach, with market coverage beside every share. |
| Action | **Opportunities** | A three-column board of things worth doing that the listening found. |
| Action | **Reply agent** | The queue of comments waiting on a person, with drafting and guardrails. **It never publishes.** |
| Action | **Briefs** | Turning a finding into instructions somebody can act on. |
| Action | **Channels** | The worklist. Point a brand at a real account; record monthly figures by hand where no API exists. |
| Action | **Setup** | Collector health with the reason for every "off", API keys, the reach model and its sample size, recent syncs. |

Charts are inline SVG generated in PHP — no chart library, no CDN, no build step. They work
on the office LAN with the internet down, in a print-out, and in an emailed screenshot.
Colours are a CVD-validated categorical palette; ours is always the first slot and
competitors are neutral, so filtering a chart never repaints the survivors.

`public/api.php` serves the same data as JSON (`?r=summary|sov|brand|channels|coverage|health`),
authenticated by session or `?token=`. Every response carries a `provenance` block —
a reach figure that arrives in a spreadsheet with no note about how it was obtained
will be read as measured, and that block is what prevents it.

### Coverage is shown with every share

A 40% share in a market where we can see 4 of 16 brands is not a 40% share; it is 40%
of the quarter of the market we happen to watch. `coverage_pct` is stored in the same
row as the share so no screen can show one without the other, and below 50% the warning
is phrased to stop the number being reported as market share of voice at all.

---

## What was corrected in the brand register

`database/002_seed_brands.sql` is generated from
`Anwar_Group_Brand_Profile_and_Competitor final.xlsx` by `tools/build_seed.py`. Edit the
generator, not the SQL, and re-run it when the workbook is revised — it re-reads the
sheet and **fails loudly** if a competitor appears that it does not know how to map.

Three rows were moved from the company the workbook's merged cells attached them to, to
the one that actually owns the product:

- **Water Filter** → A1 Polymer (sat on the Anwar Cement row; the product is tagged `[AOPL]`)
- **PPC / Shaktiman Cement** → Anwar Cement (sat on the Anwar Ispat row)
- **Rebar B420 DWR** → Anwar Ispat (sat on the Anwar Cement Sheet row)

Open data-quality questions, all carried into the database as visible notes rather than
silently resolved:

- **"Import"** in GI Fittings is not a company — it describes imported stock as a source
  of supply. Excluded from the competitor set.
- **INSEE and LafargeHolcim are almost certainly the same business** (Siam City Cement
  owns both). The workbook lists them as two competitors in two markets. Needs confirming.
- **Thirteen competitors have no confirmed legal entity** — LIRA, NMD, Smart, Sajan,
  Shilmon, HG, ABM, SCRM, Diamond, 5 Rings, 7 Horse, Tiger, Morium, Shymoli, Woodland.
  Seeded on the sales team's label alone with `company` left blank on purpose. Somebody
  has to confirm these before their Pages can be found.
- **Competitor tier is `UNCLASSIFIED` throughout**, following the workbook's own
  instruction: *"Do not classify until market/management confirms."*
- **Akij competes in pipes, cement and steel**; kept as one brand. Split per market if
  the Pages turn out to be separate.

---

## Layout

```
app/
  Core/        Env, Db (two connections), Auth, Http, Crypto
  Listen/
    BrandRegistry.php   brands, markets, channels, and the gap list
    ReachModel.php      the calibration — read the header comment
    ShareOfVoice.php    per-market shares, with coverage attached
    SyncRunner.php      dispatch, ordering, and the page-load catch-up
    Collectors/         one class per route to data
  Templates/   page chrome and the chart helper
bin/           sync.php, resolve-channels.php
database/      001_schema.sql, 002_seed_brands.sql (generated)
public/        the web root
tools/         build_seed.py
```

Tables are prefixed `sl_` so the whole thing could be folded into `aop_mkt` later
without colliding with `dm_`, `mi_` or the core tables.

### Deploying to the FTP box

Same constraints as the marketing app: FTP port 21 only, no SSH, no shell, no git
checkout. Download → edit locally → re-upload, and **always pull a timestamped backup
of a file before overwriting it** — there is no version control on the server to undo
with, and two people deploy to that box.

---

## Verified

Checked against a throwaway MariaDB instance, not asserted:

- Schema and seed apply cleanly; counts confirmed (19 / 52 / 144 / 208 / 5 owned Pages).
- Reach model recovers a known planted coefficient **exactly** — synthetic posts built
  to `reach = 20 × engagement + 0.05 × followers` fit back to `k_engagement 20.00,
  floor 0.0500, R² 1.000`.
- Share of voice sums to 100% within each market and within each platform.
- Every screen renders with zero PHP notices in both light and dark mode; login,
  CSRF, unit scoping and the JSON API all exercised.

- The Docker image builds and the stack comes up clean; the entrypoint applies all three
  migrations, creates the logins and seeds demo data on an empty volume; all 17 routes
  return 200 with zero PHP notices inside the container.

Nine real bugs were found and fixed this way, each noted in the code where it was:

1. The seed aborted on a cross-database reference to `aop_mkt`, silently skipping
   everything after it.
2. `sl_v_coverage` counted a brand as both tracked and blind, so the columns did not
   add up to the total.
3. The reach model's follower floor could only be fitted from near-zero-engagement
   posts, which a healthy page never has — so the intercept was absorbed into the
   multiplier and overstated it by 46%.
4. A recalibration left every existing estimate untouched, so refitting the model
   improved the multiplier and changed nothing on screen.
5. The dashboard summed `sl_sov` across markets, triple-counting a brand that competes
   in three graded rebar markets.
6. The demo generator's day timestamps were not midnight-aligned, so adding an hour
   offset pushed mentions into the following day — inverting the entire day-of-week
   pattern and making the heatmap recommend posting on the wrong day.
7. A hardcoded caption asserted Thursday was the busiest day while the chart beside it
   said Friday. The caption is now derived from the data.
8. The reply queue never selected `author_followers`, so the author panel always showed
   a dash.
9. The MariaDB client in the image refuses MySQL 8's self-signed internal certificate,
   which surfaced as "database never came up".
