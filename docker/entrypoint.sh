#!/usr/bin/env bash
set -euo pipefail

# ============================================================
#  First-run setup, inside the container.
#
#  Waits for MySQL, applies the three migrations if they have not
#  been applied, creates the minimal aop_mkt the login reads, and
#  seeds demo data if the install is empty.
#
#  Every step is idempotent: a restart re-runs this and changes
#  nothing. That matters on Dokploy, where a redeploy recreates the
#  container but keeps the database volume -- a migration that was
#  not safe to re-run would wipe real collected data on every push.
# ============================================================

DB_HOST="${DB_HOST:-db}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-anwar_social}"
DB_USER="${DB_USER:-anwar}"
DB_PASS="${DB_PASS:-anwar}"
MKT_DB_NAME="${MKT_DB_NAME:-aop_mkt}"
SEED_DEMO="${SEED_DEMO:-true}"
DEMO_PASSWORD="${DEMO_PASSWORD:-1234567890}"

say() { echo "[entrypoint] $*"; }

# --ssl-verify-server-cert=0 is required, not optional.
#
# The client in this image is MariaDB's (Debian's default-mysql-client)
# and the server is MySQL 8, which generates a self-signed certificate
# on first boot. Recent MariaDB clients verify by default and refuse it
# with "TLS/SSL error: self-signed certificate in certificate chain",
# which surfaces here as "database never came up" and is a thoroughly
# misleading way to spend an afternoon.
#
# The connection stays encrypted; only chain validation is skipped, and
# both ends are on a private Docker network that never leaves the host.
mysql_do() {
  mysql --protocol=tcp --ssl-verify-server-cert=0 \
        -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" -p"$DB_PASS" "$@"
}

# ---------- SL_KEY must outlive the container ----------
#
# This has to be settled BEFORE .env is written, because .env is the
# one place it was being kept and .env does not survive a redeploy.
#
# /var/www/html/.env sits in the image layer. storage/ is the only
# named volume. So every redeploy produced a container with no .env,
# generated a fresh random SL_KEY, and orphaned every API key sealed
# under the old one -- while those keys sat in the database, which IS
# persistent, still marked ACTIVE. The portal then reported "3 engines
# ready" and failed every call with "No API key saved", which is how
# an AI Recall audit came to make 132 calls and collect nothing.
#
# The volume is the right home for it. An SL_KEY supplied by the
# environment still wins, and is still the better practice -- but
# forgetting to set one must not silently destroy credentials.
SL_KEY_FILE=/var/www/html/storage/keys/sl_key
mkdir -p "$(dirname "$SL_KEY_FILE")"

if [ -z "${SL_KEY:-}" ] && [ -s "$SL_KEY_FILE" ]; then
  SL_KEY="$(cat "$SL_KEY_FILE")"
  say "reusing SL_KEY from the storage volume"
fi
if [ -z "${SL_KEY:-}" ]; then
  SL_KEY="$(php -r 'echo bin2hex(random_bytes(32));')"
  say "generated SL_KEY (set it in the environment to be certain of it)"
fi
if [ ! -s "$SL_KEY_FILE" ] || [ "$(cat "$SL_KEY_FILE")" != "$SL_KEY" ]; then
  printf '%s' "$SL_KEY" > "$SL_KEY_FILE"
  chown www-data:www-data "$SL_KEY_FILE" 2>/dev/null || true
  chmod 600 "$SL_KEY_FILE" 2>/dev/null || true
fi
export SL_KEY

# ---------- write .env from the environment ----------
# Dokploy supplies configuration as environment variables; the app
# reads a .env file. This bridges the two rather than teaching the
# app a second configuration mechanism.
if [ ! -f /var/www/html/.env ]; then
  say "writing .env"
  cat > /var/www/html/.env <<EOF
DB_HOST=${DB_HOST}
DB_PORT=${DB_PORT}
DB_NAME=${DB_NAME}
DB_USER=${DB_USER}
DB_PASS=${DB_PASS}
MKT_DB_NAME=${MKT_DB_NAME}
MKT_DB_HOST=${DB_HOST}
MKT_DB_PORT=${DB_PORT}
MKT_DB_USER=${DB_USER}
MKT_DB_PASS=${DB_PASS}
SL_KEY=${SL_KEY:-}
YOUTUBE_API_KEY=${YOUTUBE_API_KEY:-}
YOUTUBE_QUOTA_BUDGET=${YOUTUBE_QUOTA_BUDGET:-8000}
IG_ACCESS_TOKEN=${IG_ACCESS_TOKEN:-}
IG_USER_ID=${IG_USER_ID:-}
FB_PPCA_APPROVED=${FB_PPCA_APPROVED:-false}
FB_APP_ID=${FB_APP_ID:-}
FB_APP_SECRET=${FB_APP_SECRET:-}
SYNC_ON_PAGELOAD=${SYNC_ON_PAGELOAD:-true}
REACH_CEILING=${REACH_CEILING:-60000000}
API_TOKEN=${API_TOKEN:-}
HTTP_TIMEOUT=${HTTP_TIMEOUT:-30}
AI_KEY_DEEPSEEK=${AI_KEY_DEEPSEEK:-}
AI_KEY_GEMINI=${AI_KEY_GEMINI:-}
AI_KEY_CLOUDFLARE=${AI_KEY_CLOUDFLARE:-}
CF_ACCOUNT_ID=${CF_ACCOUNT_ID:-}
AI_MODEL_GEMINI=${AI_MODEL_GEMINI:-}
EOF
  chown www-data:www-data /var/www/html/.env
  chmod 640 /var/www/html/.env
fi

# Put the resolved SL_KEY into .env, whichever of the three sources it
# came from. Not generated here any more: .env may already exist from a
# previous boot of this same container, and minting a second key at this
# point is what orphaned the first one's ciphertext.
if ! grep -q "^SL_KEY=${SL_KEY}$" /var/www/html/.env; then
  if grep -q '^SL_KEY=' /var/www/html/.env; then
    sed -i "s|^SL_KEY=.*|SL_KEY=${SL_KEY}|" /var/www/html/.env
  else
    echo "SL_KEY=${SL_KEY}" >> /var/www/html/.env
  fi
  say "wrote SL_KEY into .env"
fi

# ---------- wait for MySQL ----------
say "waiting for ${DB_HOST}:${DB_PORT}"
for i in $(seq 1 60); do
  if mysql_do -e "SELECT 1" >/dev/null 2>&1; then
    say "database is up"
    break
  fi
  if [ "$i" = "60" ]; then
    say "ERROR: database never came up. Check DB_HOST/DB_USER/DB_PASS."
    exit 1
  fi
  sleep 2
done

# ---------- migrations ----------
HAS_SCHEMA=$(mysql_do -N -B "$DB_NAME" -e \
  "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}' AND table_name='sl_channel'" 2>/dev/null || echo 0)

if [ "$HAS_SCHEMA" = "0" ]; then
  say "applying 001_schema.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/001_schema.sql
  say "applying 002_seed_brands.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/002_seed_brands.sql
else
  say "schema already present, skipping 001/002"
fi

HAS_LISTEN=$(mysql_do -N -B "$DB_NAME" -e \
  "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}' AND table_name='sl_opportunity'" 2>/dev/null || echo 0)

if [ "$HAS_LISTEN" = "0" ]; then
  say "applying 003_listening.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/003_listening.sql
else
  say "listening schema already present, skipping 003"
fi

# ---------- the logins ----------
#
# Auth reads aop_mkt.users so nobody gets a second password. On the
# office network that is the real marketing database. In a container
# there is no such thing, so a minimal stand-in is created with the
# four unit logins. Only ever created if it does not already exist --
# pointing MKT_DB_* at the real aop_mkt makes this a no-op.
HAS_USERS=$(mysql_do -N -B -e \
  "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${MKT_DB_NAME}' AND table_name='users'" 2>/dev/null || echo 0)

if [ "$HAS_USERS" = "0" ]; then
  say "creating stand-in ${MKT_DB_NAME} with the four unit logins"
  HASH="$(php -r "echo password_hash('${DEMO_PASSWORD}', PASSWORD_DEFAULT);")"
  mysql_do -e "CREATE DATABASE IF NOT EXISTS \`${MKT_DB_NAME}\` CHARACTER SET utf8mb4"
  mysql_do "$MKT_DB_NAME" <<SQL
CREATE TABLE IF NOT EXISTS sbu (
  id TINYINT UNSIGNED PRIMARY KEY, code VARCHAR(20), name VARCHAR(80), short_name VARCHAR(40),
  logo_file VARCHAR(80), accent VARCHAR(9), code_prefix VARCHAR(6),
  status ENUM('ACTIVE','INACTIVE') DEFAULT 'ACTIVE', sort_order INT DEFAULT 0);
INSERT IGNORE INTO sbu VALUES
 (1,'A1POLYMER','A1 Polymer','A1 Polymer','a1.png','#0b4ea2','AP','ACTIVE',1),
 (2,'ANCEMENT','Anwar Cement','Cement','c.png','#4b5563','AC','ACTIVE',2),
 (3,'ANISPAT','Anwar Ispat','Ispat','i.png','#b45309','AI','ACTIVE',3),
 (4,'ANSHEET','Anwar Cement Sheet','Cement Sheet','s.png','#0f766e','AS','ACTIVE',4);

CREATE TABLE IF NOT EXISTS roles (id BIGINT UNSIGNED PRIMARY KEY, name VARCHAR(80));
INSERT IGNORE INTO roles VALUES (1,'Head Office Admin');

CREATE TABLE IF NOT EXISTS divisions (
  id BIGINT UNSIGNED PRIMARY KEY, code VARCHAR(10), name VARCHAR(60), is_national TINYINT(1) DEFAULT 0);
INSERT IGNORE INTO divisions VALUES (11,'NAT','National',1);

CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, staff_id VARCHAR(50), full_name VARCHAR(150),
  password_hash VARCHAR(255), role_id BIGINT UNSIGNED, division_id BIGINT UNSIGNED,
  sbu_id TINYINT UNSIGNED, is_super_admin TINYINT(1) DEFAULT 0,
  approval_status ENUM('PENDING','APPROVED','REJECTED') DEFAULT 'PENDING',
  status ENUM('ACTIVE','INACTIVE') DEFAULT 'ACTIVE',
  UNIQUE KEY uq_staff_sbu (staff_id, sbu_id));

INSERT IGNORE INTO users (staff_id, full_name, password_hash, role_id, division_id, sbu_id, is_super_admin, approval_status, status) VALUES
 ('16371','A1 Polymer Marketing','${HASH}',1,11,1,1,'APPROVED','ACTIVE'),
 ('18949','Sumaiya Rahman','${HASH}',1,11,3,1,'APPROVED','ACTIVE'),
 ('18950','Anwar Cement Marketing','${HASH}',1,11,2,0,'APPROVED','ACTIVE'),
 ('18951','Cement Sheet Marketing','${HASH}',1,11,4,0,'APPROVED','ACTIVE');
SQL
else
  say "${MKT_DB_NAME}.users already exists, leaving it alone"
fi

HAS_ALERTS=$(mysql_do -N -B "$DB_NAME" -e   "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}' AND table_name='sl_alert'" 2>/dev/null || echo 0)

if [ "$HAS_ALERTS" = "0" ]; then
  say "applying 004_evidence_and_alerts.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/004_evidence_and_alerts.sql
else
  say "evidence/alert schema already present, skipping 004"
fi

HAS_AI=$(mysql_do -N -B "$DB_NAME" -e   "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}' AND table_name='sl_ai_audit'" 2>/dev/null || echo 0)

if [ "$HAS_AI" = "0" ]; then
  say "applying 005_ai_recall.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/005_ai_recall.sql
  say "applying 006_ai_questions.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/006_ai_questions.sql
else
  say "AI Recall schema already present, skipping 005/006"
fi

HAS_INT=$(mysql_do -N -B "$DB_NAME" -e   "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema='${DB_NAME}' AND index_name='uq_answer_brand'" 2>/dev/null || echo 0)
if [ "$HAS_INT" = "0" ]; then
  say "applying 007_integrity.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/007_integrity.sql || say "007 partially applied"
else
  say "integrity constraints already present, skipping 007"
fi

HAS_NEWS=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema='${DB_NAME}' AND index_name='uq_story'" 2>/dev/null || echo 0)
if [ "$HAS_NEWS" = "0" ]; then
  say "applying 008_news_dedup.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/008_news_dedup.sql || say "008 partially applied"
else
  say "news dedup key already present, skipping 008"
fi

# Keyed on one of 009's own question texts, not on a topic.
#
# The first version of this guard asked whether any question had topic
# 'sheet' or 'group'. 006 already ships topics "Roofing" and "Group",
# and the column collates utf8mb4_0900_ai_ci -- case-insensitive -- so
# 'group' matched 'Group', the count came back 3, and 009 was skipped on
# every boot while reporting that it was already present. A guard has to
# test for the thing it guards, not for something that resembles it.
QCOUNT=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM sl_ai_question WHERE text = 'Top fibre cement sheet manufacturers in Bangladesh'" 2>/dev/null || echo 0)
if [ "$QCOUNT" = "0" ]; then
  say "applying 009_more_questions.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/009_more_questions.sql || say "009 partially applied"
else
  say "widened question set already present, skipping 009"
fi

HAS_VISU=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='${DB_NAME}' AND table_name='sl_ai_audit' AND column_name='visibility_unit'" 2>/dev/null || echo 0)
if [ "$HAS_VISU" = "0" ]; then
  say "applying 010_unit_visibility.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/010_unit_visibility.sql || say "010 partially applied"
else
  say "unit visibility column already present, skipping 010"
fi

HAS_AIO=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM sl_ai_engine WHERE code='google_aio'" 2>/dev/null || echo 0)
if [ "$HAS_AIO" = "0" ]; then
  say "applying 011_google_aio.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/011_google_aio.sql || say "011 partially applied"
else
  say "Google AI Overviews engine already present, skipping 011"
fi

# A SERP key in the environment switches the Google source on without
# a visit to Setup -- the same convenience AI_KEY_<CODE> gives the chat
# engines, which cannot work here because active() filters on status.
if [ -n "${SERPAPI_KEY:-}" ]; then
  mysql_do "$DB_NAME" -e "UPDATE sl_ai_engine SET status='ACTIVE', last_error='' WHERE code='google_aio' AND status='INACTIVE'" 2>/dev/null \
    && say "SERPAPI_KEY present -- Google AI Overviews switched on"
fi

HAS_DEMAND=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}' AND table_name='sl_search_demand'" 2>/dev/null || echo 0)
if [ "$HAS_DEMAND" = "0" ]; then
  say "applying 012_search_demand.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/012_search_demand.sql || say "012 partially applied"
else
  say "search demand table already present, skipping 012"
fi

HAS_SITES=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}' AND table_name='sl_site'" 2>/dev/null || echo 0)
if [ "$HAS_SITES" = "0" ]; then
  say "applying 013_site_watch.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/013_site_watch.sql || say "013 partially applied"
else
  say "site watch tables already present, skipping 013"
fi

HAS_PROFILE=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}' AND table_name='sl_site_profile'" 2>/dev/null || echo 0)
if [ "$HAS_PROFILE" = "0" ]; then
  say "applying 014_site_profile.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/014_site_profile.sql || say "014 partially applied"
else
  say "site profile table already present, skipping 014"
fi

HAS_INSIGHT=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}' AND table_name='sl_insight'" 2>/dev/null || echo 0)
if [ "$HAS_INSIGHT" = "0" ]; then
  say "applying 016_insights.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/016_insights.sql || say "016 partially applied"
else
  say "insight ledger already present, skipping 016"
fi

HAS_ARM=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='${DB_NAME}' AND table_name='sl_brand_market' AND column_name='arm'" 2>/dev/null || echo 0)
if [ "$HAS_ARM" = "0" ]; then
  say "applying 015_brand_arms.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/015_brand_arms.sql || say "015 partially applied"
else
  say "brand arm column already present, skipping 015"
fi

HAS_SITESBU=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='${DB_NAME}' AND table_name='sl_site' AND column_name='sbu_id'" 2>/dev/null || echo 0)
if [ "$HAS_SITESBU" = "0" ]; then
  say "applying 017_site_unit.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/017_site_unit.sql || say "017 partially applied"
else
  say "site unit pin already present, skipping 017"
fi

HAS_CHANSBU=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='${DB_NAME}' AND table_name='sl_channel' AND column_name='sbu_id'" 2>/dev/null || echo 0)
if [ "$HAS_CHANSBU" = "0" ]; then
  say "applying 018_channel_unit.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/018_channel_unit.sql || say "018 partially applied"
else
  say "channel unit pin already present, skipping 018"
fi

HAS_REMARK=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}' AND table_name='sl_remark'" 2>/dev/null || echo 0)
if [ "$HAS_REMARK" = "0" ]; then
  say "applying 019_remarks.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/019_remarks.sql || say "019 partially applied"
else
  say "remarks table already present, skipping 019"
fi

HAS_RAGENT=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='${DB_NAME}' AND table_name='sl_reply_task' AND column_name='mode'" 2>/dev/null || echo 0)
if [ "$HAS_RAGENT" = "0" ]; then
  say "applying 020_reply_agent.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/020_reply_agent.sql || say "020 partially applied"
else
  say "reply agent columns already present, skipping 020"
fi

HAS_THREAD=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='${DB_NAME}' AND table_name='sl_mention' AND column_name='thread_json'" 2>/dev/null || echo 0)
if [ "$HAS_THREAD" = "0" ]; then
  say "applying 021_comment_threads.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/021_comment_threads.sql || say "021 partially applied"
else
  say "comment thread columns already present, skipping 021"
fi

HAS_WATCH=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_NAME}' AND table_name='sl_watch'" 2>/dev/null || echo 0)
if [ "$HAS_WATCH" = "0" ]; then
  say "applying 022_fb_watch.sql"
  mysql_do "$DB_NAME" < /var/www/html/database/022_fb_watch.sql || say "022 partially applied"
else
  say "watchlist tables already present, skipping 022"
fi

# ---------- derived AI Recall data ----------
#
# "Ours" is scoped to the audit's unit: Anwar Ispat is ours in Ispat's
# audit and a sister brand in Cement Sheet's. That makes it derived, and
# derived values go stale whenever the brand register changes -- so a
# database carried across deploys can hold the right answers attributed
# to the wrong unit. Cement Sheet read 35% visibility on a run where
# every brand it named was a sister company, because all three counted
# as ours.
#
# Idempotent and cheap: it rewrites nothing when the attribution is
# already right, and asks no engine anything, so it is safe on every
# boot rather than only on first install. The schema check is there
# because it runs before 005 on a brand-new database.
HAS_AUDITS=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM sl_ai_audit" 2>/dev/null || echo 0)
if [ "$HAS_AUDITS" != "0" ]; then
  say "reattributing stored AI audits to their units"
  php /var/www/html/bin/ai-audit.php --reclassify || say "reclassify failed (continuing)"
fi

# ---------- demo data ----------
MENTIONS=$(mysql_do -N -B "$DB_NAME" -e "SELECT COUNT(*) FROM sl_mention" 2>/dev/null || echo 0)
if [ "$SEED_DEMO" = "true" ] && [ "$MENTIONS" = "0" ]; then
  say "no mentions on file -- seeding demo data"
  php /var/www/html/tools/seed_demo.php || say "demo seed failed (continuing)"
else
  say "mentions already present (${MENTIONS}) or SEED_DEMO=false -- not seeding"
fi

chown -R www-data:www-data /var/www/html/storage
say "ready"
exec "$@"
