# Anwar Social Listening — System Documentation

**Made by the Digital Transformation Team, Anwar Group of Industries.**
Last updated: 27 December 2026 · Covers the system as deployed at commit `3aab0b8`+.

This is the complete record of what the portal is, what it is built from, what it
collects and how, what every module does, what business requirements it fulfils,
and — in keeping with the portal's own standing rule — its weaknesses and open
gaps, stated as plainly as its strengths.

---

## 1. What this system is

A self-hosted **social listening + competitive intelligence + AI-search-visibility
portal** for four Anwar Group business units — A1 Polymer, Anwar Cement, Anwar
Ispat, Anwar Cement Sheet — covering 11 own brands and 41+ competitors across
19 markets. It was built in-house as the working alternative to a commercial
proposal (Markopolo/DeepDive) priced at BDT 1,125,000/month; the running cost of
this system is one cloud server plus optional API keys (a few thousand BDT/month
at full strength).

**The founding rule, enforced everywhere:** *nothing stays unclarified.* Every
figure carries how it was obtained (Measured / Public / Estimated / By hand /
Demo), every row links to the live post it came from where one exists, every
Advisor finding prints the method that derived it, and every projection carries
its fit quality. A number whose origin is not written next to it is treated as a
bug.

---

## 2. Technology stack

| Layer | Choice | Why |
|---|---|---|
| Language | **PHP 8.2**, vanilla, no framework, no Composer | The production constraint is an FTP-only mindset inherited from the marketing app; every dependency is a file `require`d in `app/bootstrap.php` |
| Database | **MySQL 8** (utf8mb4, server timezone +06:00 Dhaka) | Half the content is Bangla; the clock must agree with the business day |
| Web server | Apache 2.4 + mod_php inside the app container | |
| Frontend | Server-rendered PHP templates, **inline SVG charts** (`app/Templates/Chart.php`), one vanilla-JS block, one stylesheet | No build step, no JS framework; charts are self-contained SVG with hover titles |
| Containers | **Docker Compose** — `app` (PHP/Apache) + `db` (MySQL 8) | `docker/entrypoint.sh` is the installer: waits for MySQL, applies migrations idempotently, seeds logins/demo |
| Hosting | DigitalOcean droplet, managed by **Dokploy** (Traefik reverse proxy, Let's Encrypt) | Deploys are: push to GitHub → Deploy button in Dokploy |
| Repo | GitHub `sumaiya-rahman-liza/anwar_social_recall_intelligence`, branch `main` | |
| Scheduling | **Dokploy Schedules** (cron in the containers) | No cron inside the image; see §8 |
| Email | Hand-rolled minimal **SMTP client** (`app/Core/Mailer.php`: EHLO/STARTTLS/AUTH LOGIN) | No Composer, no MTA in the container; any relay (Gmail app password) works |
| Secrets | AES-256-GCM sealing (`app/Core/Crypto.php`) under `SL_KEY`; env-first precedence | `SL_KEY` persists on the storage volume so redeploys cannot orphan sealed keys |

**Database migrations** (all idempotent, applied by the entrypoint):
`001` core schema · `002` brand/market/channel seed (from the business's Excel) ·
`003` listening (mentions, communities, influencers, opportunities…) · `004`
evidence + alerts · `005` AI Recall schema · `006`+`009` AI question sets · `007`
integrity keys · `008` news dedup · `010` unit-scoped AI visibility · `011`
Google AI Overviews engine · `012` search demand · `013` website watch · `014`
site A-to-Z profiles · `015` conglomerate arm names · `016` Advisor findings
ledger · `017` site→unit pin · `018` channel→unit pin · `019` remarks.

---

## 3. Data sources: APIs, methods, and what is deliberately NOT done

### 3.1 Collectors (social and web)

| Source | Method | Status | Notes |
|---|---|---|---|
| **YouTube (full)** | YouTube Data API v3, key or OAuth (`YouTubeCollector`) | LIVE | Complete competitor coverage: channels, uploads (≤200 videos/channel/run), per-video stats. Quota-metered (`YOUTUBE_QUOTA_BUDGET`, default 8,000 units) |
| **YouTube (keyless)** | Public Atom feed `youtube.com/feeds/videos.xml` (`YouTubeFeedCollector`) | LIVE, automatic fallback | Latest ~15 videos/channel, no key, no quota. Also powers channel resolution and the office relay |
| **YouTube (search sweep)** | Data API search by brand keyword (`YouTubeListenCollector`) | LIVE via `bin/sweep.php` | Finds videos *about* brands, not just *by* them |
| **Facebook (our pages)** | HTTP bridge to the marketing app mkt.a1polymer.net (`MktBridgeCollector`), per-unit staff logins | LIVE — the only **measured reach** in the system | Copies posts (reach, reactions, shares, clicks) and already-classified audience comments. Direct-DB variant (`FacebookOwnCollector`) exists for the office LAN |
| **Facebook (competitors)** | Graph API, gated on Meta's **Page Public Content Access** (`FacebookPublicCollector`) | **OFF — Meta's rule, not ours** | Verified live: the API refuses without PPCA Advanced Access (App Review + Business Verification). Flips on with `FB_PPCA_APPROVED=true` the day Meta approves |
| **Instagram** | Graph `business_discovery` (`InstagramCollector`) | Ready, waiting for one connected IG Business account token | Legally reads competitor IG accounts once connected; permissions already held |
| **TikTok / LinkedIn** | **Manual only** (`ManualCollector`, Spot-check screen) | LIVE | No commercial API exists for either. Monthly hand counts + per-post spot checks, stamped MANUAL |
| **News / press** | Google News RSS per brand (`NewsCollector`) | LIVE, daily | Free, deduplicated (`008`) |
| **Websites** | `SiteWatch`: plain HTTP fetch (exactly what AI crawlers see) + optional **Firecrawl** render (`FIRECRAWL_API_KEY`) | LIVE, weekly + on demand | See §4 Website Watch |
| **Office relay** | `tools/hourly_relay.bat` on an office PC → `bin/yt-feed.php --pull` → `public/import.php` (token via `ANWAR_RELAY_TOKEN` env, never committed) | LIVE | YouTube permits office IPs where it throttles the cloud IP |

### 3.2 AI answer engines (AI Recall)

One adapter (`app/Listen/AiEngine.php`) speaks four dialects: OpenAI
chat-completions (ChatGPT, DeepSeek, Grok, Perplexity), Gemini, Anthropic,
Cloudflare Workers AI — plus a **SERPAPI** kind for Google.

| Engine | Model (default) | Browses? | Status |
|---|---|---|---|
| Google AI Overviews | via SerpApi, `gl=bd`, Bangla queries in Bangla | yes (it IS Google) | Built & seeded; **waiting on `SERPAPI_KEY`** |
| DeepSeek | `deepseek-chat` | no | LIVE (paid, cheap) |
| Gemini | `gemini-2.5-flash` (env-overridable `AI_MODEL_GEMINI`) | no | LIVE (free tier, daily cap) |
| ChatGPT | `gpt-4o-mini` | no | key present, **out of credit** |
| Llama (Cloudflare) | `@cf/meta/llama-4-scout-17b-16e-instruct` | no | LIVE (free daily allowance) |
| Claude / Grok / Perplexity | `claude-sonnet-4-5` / `grok-2-latest` / `sonar` | Perplexity yes | **no keys yet** |

Design decisions that matter:
- **The prompt never names Anwar.** Questions are asked exactly as a buyer types
  them (English/Bangla/Banglish); naming ourselves would measure the prompt.
- **Temperature 0.3, thinking off** — we measure what an ordinary buyer gets.
- Quota exhaustion drops an engine for the rest of a run (never marks a good key
  broken); every error is classified quota-vs-fault before being shown.
- Brand matching is word-boundary, longest-alias-first with span blanking
  ("Anwar Cement" can never match inside "Anwar Cement Sheet"), ambiguous
  aliases are dropped, and `reclassify()` re-attributes every stored answer on
  each boot so register changes never corrupt history.

### 3.3 What we deliberately do NOT do ("scraping model")

There is **no scraping model and no ToS-violating scraper**. The extraction
pipeline is:

1. **Deterministic fetching** of public pages (one polite request per site per
   week) — titles, headings, text volume, JSON-LD presence, tech-stack
   fingerprints, social links, contacts, sitemap counts. No login, no bot
   evasion, nothing a feed reader doesn't do.
2. **AI reads, never invents.** For the website A-to-Z profiles, whichever
   engine is awake (DeepSeek → Gemini → … fallback order) receives the site's
   own text with the instruction *"use ONLY what the text supports; an empty
   array is the correct answer"* and returns strict JSON (products, customers,
   strengths, strategy, certifications, projects). The reading engine is named
   on every profile.
3. **Humans for the walled gardens.** Competitor Facebook/TikTok/LinkedIn
   numbers come from a person reading a public page and typing what it shows
   (Spot-check) — which is lawful everywhere — never from automation that
   violates platform terms and endangers our own tokens.

---

## 4. The modules, one by one

### Home
- **Overview** (`index.php`) — per-unit KPIs (mentions, share of voice, modelled
  reach, negativity), NPS line, audience-awake heatmap, SoV donut, every-brand
  table. Smart empty-states diagnose *why* a view is empty.
- **Advisor** (`advisor.php` + `app/Listen/Advisor.php`, table `sl_insight`) —
  the self-critique engine. Deterministic rules sweep the whole database and
  write every exception as a finding graded **Do now / Watch / Note**, each with
  its derivation printed ("How this was derived: …"). Plus **projections**:
  least-squares trend through recent weeks (our engagement, rivals' pace, AI
  visibility) extended one step, with point-count and R² shown; too few points →
  it refuses to forecast. Findings dedupe in place; Done/Dismissed persist.
- **Weekly report** (`weekly.php`) — the week as the unit of truth (Sunday→
  Saturday, named for its scrape night): KPIs with vs-last-week chips, 12-week
  lines (engagement, posts, AI visibility), and the collection calendar showing
  every week's runs, items, quota, audits — and the next scheduled scrape.
- **Custom reports** (`reports.php`) — saved widget selections.
- **Quick search** (`search.php`) — searches the collected corpus (mentions AND
  posts/videos), up to 10 terms, Bangla/English; search history is kept because
  a zero-hit search is itself a finding. (Honest note on-page: live Facebook
  keyword search does not exist for anyone since CrowdTangle died.)
- **Remarks** (`remarks.php`, table `sl_remark`) — the reader talks back: every
  remark stored with author and originating screen, Open/Seen/Done lifecycle.
  Linked from every footer next to the team credit.

### Social · Monitor
- **Content performance / Our posts / Competitor posts** — the publishing
  ledgers. Competitor reach is **modelled** (`ReachModel`: calibrated on our own
  measured Facebook reach each sync, r² shown) and labelled Estimated; views,
  likes, engagement are measured for everyone. Competitor posts adds the
  **posting rhythm & format mix** card (posts/week, video/reel/photo split).
- **Spot-check** (`spot-check.php`) — 30-second manual entry: paste a rival
  post's URL + the visible counts; the row joins every chart stamped MANUAL,
  gets a modelled reach immediately, and re-entering a URL updates rather than
  duplicates. Also monthly follower hand-counts with staleness tracking.
- **Mentions / Influencers / Media** — classified audience comments (sentiment,
  intent, topic, NPS inputs — classification inherited from the marketing app's
  AI pass so both systems tell one story), creator rankings, and press coverage
  from the daily news sweep.

### Social · Intelligence
- **Brand health** — own-brand sentiment/NPS only (competitors deliberately
  excluded from "our health").
- **Community / Competitors / Trends / Share of voice** — market-wide reads;
  Competitors joins social SoV to AI visibility in one standing table.
- **Website watch** (`sites.php`, `site-profile.php`; tables `sl_site`,
  `sl_site_snapshot`, `sl_site_profile`) — every brand site read weekly the way
  an AI crawler reads it: **machine-readable characters** (the lever the audit
  proved: engines named Anwar in 98% of answers when they could read our site,
  12% when not), JSON-LD presence, change-diff vs last week ("their webmaster,
  working for us"), and the **A-to-Z profile**: detected tech stack
  (WordPress/WooCommerce/Next.js/server/analytics fingerprints), three 0–100
  scores (organised / resourceful / buyer-questions-covered) from checkable
  facts, logo, social presences, contacts, and the AI-extracted narrative —
  with a print-clean **Download PDF** view. Paste a URL → brand auto-detected
  from domain/title → profiled instantly. First sweep independently reproduced
  the Markopolo audit's readability numbers (Cement Sheet 12,129 chars vs their
  12,182; A1 Polymer 45 vs 45).

### AI Recall
- **AI visibility** (`ai.php`) — the headline is strictly **this unit's own
  brands** (`visibility_unit`), with the any-Anwar family figure beside it; zero
  shows as *"none, not hidden"*. (This fixed the original fault where A1
  Polymer wore Anwar Ispat's number.)
- **AI competitors** — every company named, with you / Anwar Group / rival
  pills (a sister brand is never mislabelled a competitor).
- **AI gaps** (`ai-gaps.php`) — every question bucketed costliest-first: *Rival
  picked / Not named / Open ground / We are the pick* — a work queue, not a
  score — plus the **search-demand table** (Semrush figures, source-attributed,
  hand-updatable) saying what each gap is worth in monthly searches.
- **Questions / Answers / Citations / Actions / Audits** — the question bank
  (en/bn/banglish per unit), verbatim stored answers (the evidence layer),
  which domains engines read, derived to-do list, and the audit history with
  the two-line visibility trend.

### Action
- **Alarms** (`AlertEngine`) — spikes and negative surges, rule-based.
- **Opportunities** — leads/rumours/trends kanban with ownership.
- **Reply agent** — queue of comments needing a human; drafts only, **this
  portal never posts to any platform**.
- **Briefs / Channels / Setup / References** — content briefs; the channel
  register (with per-channel "Counts into" unit pin and YouTube auto-resolve);
  key management and collector health; source documentation.

### Cross-cutting correctness systems
- **Unit scoping everywhere**, via `sl_brand_market` (a competitor belongs to
  every unit whose market it fights in).
- **Conglomerate arms** (`015`): "Akij" renders as **Akij Plastics / Akij
  Cement / Akij Ispat** per unit on every one of ~20 screens; ACI, Gazi, Aramit
  likewise.
- **Site and channel unit-pins** (`017`,`018`): a conglomerate's cement website
  or channel never appears in — or counts into — the Ispat view.
- **Provenance badges + evidence links**: Measured/Public/Estimated/Manual/Demo
  on every figure; rows without a live permalink say "no link" and are excluded
  from evidence views.

---

## 5. Operations

### Schedules (Dokploy, cron in UTC; Dhaka = UTC+6)
| When (Dhaka) | Job | Command |
|---|---|---|
| Daily 10:00 | News sweep | `bin/sweep.php --only=news --no-alerts` |
| Daily 03:15 | **DB backup** (7-day weekday rotation, on the persistent volume) | `mysqldump --all-databases … anwar-backup-day$(date +%u).sql.gz` |
| Sat 20:00 | Weekly social sync (all channels, force) | `bin/sync.php --force --days=30` |
| Sat 20:15 | Website watch (read + re-profile changed sites) | `bin/site-watch.php` |
| Sat 20:30 | AI audit, all four units, 20 questions each | `bin/ai-audit.php --max=20` |
| Sat 21:00 | Advisor findings re-derive | `bin/advisor.php` |
| Sun 09:30 | Weekly email to leadership (needs SMTP) | `bin/weekly-email.php` |

Page-load syncing is **off** (`SYNC_ON_PAGELOAD=false`): quota is spent once a
week, predictably. The Advisor also re-derives on view when >6h stale.

### CLI toolbox (`bin/`)
`sync.php` (with `--health`, `--dry-run`), `sweep.php`, `yt-feed.php` (pull /
find / resolve, keyless), `ai-audit.php` (`--dry-run` prints cost first,
`--reclassify`, `--reparse`), `site-watch.php`, `advisor.php`,
`weekly-email.php`, `passwd.php` (login rotation; refuses <12 chars without
`--force`), `mkt-bridge.php`, `verify.php`.

### Security posture (honest)
- Strict **CSP** on every response; session cookies HttpOnly/SameSite; CSRF
  token on every form AND on state-changing GET links; secrets sealed or
  env-only; API/import share one rotated `API_TOKEN` (the one once committed to
  git is rotated and dead).
- **Owner's standing decisions, recorded:** credentials are never rotated
  without explicit instruction; the owner chose a deliberately short memorable
  password for their own account knowing the risk; the Dokploy panel password
  is the owner's to change.
- **Known environment quirk:** Kaspersky on office machines injects into pages
  served from the bare-IP URL and can eat button clicks. Mitigations shipped:
  critical actions are token-guarded **links** (Read now, Analyze, Done/Dismiss),
  all form buttons lock and show "Working…". The real cure is the prepared
  domain **listening.a1polymer.net** (configured in Dokploy with auto-TLS) —
  waiting only on one DNS A-record → `174.138.29.159`.

---

## 6. Business requirements fulfilled (vs the commercial proposals)

From the DeepDive social-listening scope: ✔ per-unit workspaces (slider, strict
scoping) · ✔ brand/product monitoring with sentiment + NPS in Bangla/English/
Banglish (via the marketing app's classification) · ✔ competitor share of voice,
posting frequency, format mix · ✔ purchase-intent and topic tagging on mentions ·
✔ influencer ranking · ✔ media monitoring · ✔ opportunities board + reply queue
(draft-only, with approval) · ✔ alerts · ✔ weekly/monthly reporting rhythm with
leadership email · ➕ beyond their scope: Website watch with A-to-Z profiles and
change tracking, the Advisor, the Remarks channel, full data ownership.

From the DeepDive Recall (AI visibility) scope: ✔ per-source visibility
tracking with per-unit accuracy · ✔ competitor benchmarking with stance
(recommended/listed/warned) · ✔ citations (which pages engines read) · ✔ the
named-but-rival-picked / not-named / open-ground gap analysis with ranked
actions · ✔ month-over-month trend (append-only audits) · ✔ search-demand
context · ◐ Google AI Overviews: built, awaiting the SerpApi key · ◐ engine
breadth: 2 engines live today vs their 7–9 (keys/credit, not code).

**Cost comparison:** their group plan BDT 1,125,000/month + Recall from BDT
120,000/month. This system: server ~USD 20–40/month; at full strength add
SerpApi (~$75), Firecrawl (free tier), DeepSeek/OpenAI/Perplexity (~$10–30),
SMTP (free). Still under ~1.5% of the quoted price.

---

## 7. Good points and bad points — both said plainly

### Strengths
1. **Auditability no vendor matches**: every number traces to a live post, a
   named method, or a labelled model. The portal can be cross-examined.
2. **Unit-accurate attribution** end-to-end (visibility, arms, pins) — the
   original "A1 Polymer wearing Ispat's number" class of error is structurally
   closed.
3. **Costs are a rounding error** vs the commercial alternative, with full data
   and code ownership and no lock-in.
4. **Honest empty states and refusal to fake**: no competitor Facebook numbers
   invented, no forecasts without enough points, "no audit" ≠ 0%.
5. **Self-aware**: the Advisor finds the system's own gaps and the Remarks
   channel gives users a stored, lifecycle-tracked complaint path.
6. Engineering hygiene: idempotent migrations, append-only measurement history,
   nightly backups, quota accounting, graceful engine failure.

### Weaknesses and open gaps (the honest list)
1. **The mention stream is an echo chamber**: dominated by our own pages'
   comments + YouTube. No Facebook groups (Meta killed that API in 2024), no
   competitor-page audiences, TikTok/LinkedIn manual. Social SoV describes our
   reachable sample, not the whole market — labelled, but still a limit.
2. **AI sample is thin**: ~20 questions/unit/week on 2 live engines is noisy
   (the Advisor's R² says so). Needs the key shopping list (§8) to be a strong
   signal, above all Google AI Overviews.
3. **Manual layers depend on discipline**: spot-checks and hand counts go stale
   without a weekly habit (the Advisor nags, but a nag is not a person).
4. **Mentions do not yet honour the channel pin** (posts/metrics do): if a
   conglomerate's per-division channels ever produce mentions, that edge needs
   closing — known, documented, not yet triggered by real data.
5. **Single-server**: backups are on the same droplet's volume (weekday
   rotation); off-site copies are a manual download away but not automated.
6. **Bare-IP URL** until the DNS record lands: triggers endpoint-security
   interference on office machines and looks unprofessional in links.
7. Bangla NLP is inherited, not owned: sentiment quality is whatever the
   marketing app's classifier gives for our own comments; no in-house model.

---

## 8. Pending — the shopping list that unlocks the rest

| Item | Unlocks | Where it goes |
|---|---|---|
| DNS A-record `listening` → 174.138.29.159 on a1polymer.net | Proper domain, kills the antivirus click issue, respectable links | DNS panel (same as mkt.) |
| `SERPAPI_KEY` (serpapi.com) | Google AI Overviews — the most important AI source | Dokploy env → Deploy |
| OpenAI credit (~$10) + `AI_KEY_` for Perplexity/Claude/Grok | Full-strength audits; Perplexity also fills Citations | Dokploy env / Setup screen |
| `SMTP_*` + `REPORT_TO` | The Sunday leadership email | Dokploy env |
| `FIRECRAWL_API_KEY` (free tier) | Rendered reads of JS-heavy rival sites | Dokploy env |
| One IG Business account connected | Automatic competitor Instagram | Setup screen |
| Meta PPCA Advanced Access (App Review + Business Verification) | Competitor Facebook pages, automatically | developers.facebook.com → then `FB_PPCA_APPROVED=true` |

---

*This document lives at `docs/SYSTEM-DOCUMENTATION.md` and should be updated
when modules, sources or decisions change — by the same rule as everything
else here: if it isn't written down with its reasoning, it didn't happen.*
