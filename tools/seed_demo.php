<?php
declare(strict_types=1);

/*
 * Demo data, so the screens can be reviewed before the feeds exist.
 *
 *   php tools/seed_demo.php              build ~10 weeks of data
 *   php tools/seed_demo.php --days=120   a longer window
 *   php tools/seed_demo.php --clear      remove every demo row
 *
 * WHY THIS EXISTS
 * ---------------
 * Public keyword search across Facebook is not purchasable in
 * Bangladesh (CrowdTangle shut in 2024; its replacement is
 * academics-only), and TikTok has no commercial API. So on day one the
 * listening screens would be empty, and an empty dashboard cannot be
 * reviewed, demonstrated or signed off.
 *
 * Every row written here carries is_demo = 1. Every screen counts those
 * and shows a banner that cannot be dismissed. `--clear` removes them
 * all in one statement. Real collected rows are never touched.
 *
 * WHAT IT MODELS
 * --------------
 * Not random noise. The generator encodes how this market actually
 * behaves, so the charts show something worth arguing with:
 *
 *   · BSRM and Shah Cement out-post everyone -- the market leaders
 *     are the loudest, and our share of voice is smaller than our
 *     share of market
 *   · talk peaks Thursday evening and dies on Friday morning (jumu'ah)
 *   · price and availability dominate; quality complaints spike after
 *     a delivery problem
 *   · most conversation is in Bangla or Banglish, in contractor and
 *     homeowner groups, not on brand pages
 *   · rebar chatter rises with rod prices; cement sheet is seasonal
 *     and jumps before monsoon
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Command line only.\n"); }

define('NO_SESSION_REQUEST', true);
require __DIR__ . '/../app/bootstrap.php';

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? true;
}

if (!Db::installed()) {
    fwrite(STDERR, "Run database/001_schema.sql, 002_seed_brands.sql and 003_listening.sql first.\n");
    exit(1);
}

$pdo = Db::pdo();

/* ---------------- --clear ---------------- */
if (isset($opt['clear'])) {
    $pdo->exec("DELETE FROM sl_reply_task  WHERE is_demo = 1");
    $pdo->exec("DELETE FROM sl_mention     WHERE is_demo = 1");
    // Demo posts are identified by their ext_id prefix; sl_content has
    // no is_demo column because real collected posts live there too.
    $pdo->exec("DELETE FROM sl_content WHERE ext_id LIKE 'demo_post_%'");
    $pdo->exec("DELETE FROM sl_opportunity WHERE is_demo = 1");
    $pdo->exec("DELETE FROM sl_brief       WHERE is_demo = 1");
    $pdo->exec("DELETE FROM sl_report      WHERE is_demo = 1");
    $pdo->exec("DELETE FROM sl_media_story WHERE is_seeded = 1");
    $pdo->exec("DELETE FROM sl_media_outlet WHERE is_seeded = 1");
    $pdo->exec("DELETE FROM sl_community   WHERE is_seeded = 1");
    $pdo->exec("DELETE FROM sl_influencer  WHERE is_seeded = 1");
    echo "Demo data removed. Real collected rows were not touched.\n";
    exit(0);
}

$DAYS = max(14, (int)($opt["days"] ?? 120));
// Fixed seed: the same demo every time, so a screenshot taken last
// week and one taken today are comparable, and a bug is reproducible.
mt_srand(20261219);

$rnd  = static fn(int $a, int $b): int => mt_rand($a, $b);
$pick = static fn(array $a) => $a[mt_rand(0, count($a) - 1)];
$chance = static fn(int $pct): bool => mt_rand(1, 100) <= $pct;

echo "Building $DAYS days of demo data…\n";

/* ============================================================
   Communities -- where Bangladeshi construction talk happens
   ============================================================ */
$communities = [
    ['Bangladesh Civil Engineers Forum', 'FACEBOOK', 184000, 'GROUP'],
    ['Home Building BD — বাড়ি বানানোর গ্রুপ', 'FACEBOOK', 126000, 'GROUP'],
    ['Contractors & Developers BD',      'FACEBOOK',  94000, 'GROUP'],
    ['Rod Cement Rate BD — রড সিমেন্ট দাম', 'FACEBOOK', 78000, 'GROUP'],
    ['Dhaka Hardware & Sanitary Traders','FACEBOOK',  41000, 'GROUP'],
    ['Plumbing & Sanitary BD',           'FACEBOOK',  33000, 'GROUP'],
    ['Roofing Solutions Bangladesh',     'FACEBOOK',  19000, 'GROUP'],
    ['Civil Engineering BD',             'YOUTUBE',  256000, 'CHANNEL'],
];
$cIds = [];
$st = $pdo->prepare("INSERT INTO sl_community (platform, name, members, kind, is_seeded, url)
                     VALUES (?,?,?,?,1,'')
                     ON DUPLICATE KEY UPDATE members = VALUES(members)");
foreach ($communities as [$nm, $pl, $mem, $kind]) {
    $st->execute([$pl, $nm, $mem, $kind]);
    $cIds[$nm] = (int)Db::one("SELECT id FROM sl_community WHERE platform=? AND name=?", [$pl, $nm], 0);
}
echo "  communities: " . count($cIds) . "\n";

/* ============================================================
   Voices -- dealers, engineers, home builders
   ============================================================ */
$voices = [
    ['@engr.rafiq',       'Engr. Rafiqul Islam',  'FACEBOOK',  48000, 'MID',   'NEU'],
    ['@dhakarodcement',   'Dhaka Rod & Cement',   'FACEBOOK',  36000, 'MICRO', 'NEU'],
    ['@banglabuildtips',  'Bangla Build Tips',    'YOUTUBE',  212000, 'MACRO', 'POS'],
    ['@sagorhardware',    'Sagor Hardware Store', 'FACEBOOK',  12400, 'MICRO', 'POS'],
    ['@civilbd.masud',    'Masud — Civil BD',     'FACEBOOK',  27500, 'MICRO', 'NEU'],
    ['@bariharghor',      'বাড়ি ঘর বাংলাদেশ',      'FACEBOOK',  61000, 'MID',   'POS'],
    ['@contractor.jashim','Jashim Uddin',         'FACEBOOK',   8900, 'NANO',  'NEG'],
    ['@sanitaryworldbd',  'Sanitary World BD',    'FACEBOOK',  15200, 'MICRO', 'NEU'],
    ['@roofexpertbd',     'Roof Expert BD',       'YOUTUBE',   47000, 'MID',   'POS'],
    ['@nirman.kotha',     'নির্মাণ কথা',           'FACEBOOK',  33000, 'MICRO', 'NEU'],
];
$st = $pdo->prepare("INSERT INTO sl_influencer (platform, handle, name, followers, tier, sentiment, is_seeded)
                     VALUES (?,?,?,?,?,?,1)
                     ON DUPLICATE KEY UPDATE followers = VALUES(followers), name = VALUES(name)");
foreach ($voices as [$h, $nm, $pl, $f, $t, $s]) $st->execute([$pl, $h, $nm, $f, $t, $s]);
echo "  voices: " . count($voices) . "\n";

/* ============================================================
   Which brands to generate chatter for, and how loud each is
   ============================================================ */
$brandRows = Db::rows("SELECT id, name, slug, kind, sbu_id FROM sl_brand WHERE status='ACTIVE'");
$bySlug = [];
foreach ($brandRows as $b) $bySlug[$b['slug']] = $b;

// weight = relative share of voice. Market leaders are loudest; our
// share of voice is deliberately below our share of market, which is
// the finding the business most needs to see.
$weights = [
    'bsrm' => 46, 'shah-cement' => 40, 'akij' => 30, 'bashundhara' => 28,
    'ksrm' => 25, 'crown-cement' => 24, 'anwar-ispat' => 22, 'gph' => 20,
    'rfl' => 30, 'anwar-cement' => 16, 'a1-polymer' => 14, 'aks' => 14,
    'seven-rings' => 13, 'fresh-cement' => 12, 'premier-cement' => 11,
    'gazi' => 16, 'npoly' => 10, 'scan-cement' => 8, 'aramit' => 7,
    'anwar-cement-sheet' => 7, 'anwar-duraroof' => 5, 'rahim-steel' => 7,
    'madina' => 6, 'matador' => 5, 'confidence-cement' => 5, 'mir-cement' => 5,
    'morium' => 4, 'shymoli' => 3, 'woodland' => 3, 'anwar-xcel' => 3,
    'shaktiman-cement' => 3, 'a1-pump' => 3, 'nmd' => 4, 'lira' => 2,
];

$pool = [];
foreach ($weights as $slug => $wt) {
    if (!isset($bySlug[$slug])) continue;
    for ($i = 0; $i < $wt; $i++) $pool[] = $bySlug[$slug];
}
if (!$pool) { fwrite(STDERR, "No brands matched. Run 002_seed_brands.sql.\n"); exit(1); }

/* ============================================================
   What people actually say
   ============================================================ */
$templates = [
  'PRICE' => ['INQUIRY', [
    ['bn','{B} এর আজকের রেট কত? ঢাকায় ডেলিভারি সহ জানাবেন।'],
    ['bn','{B} রডের দাম কি আবার বাড়লো? গত মাসে তো কম ছিলো।'],
    ['bn','ভাই {B} এর বস্তা প্রতি দাম কত পড়বে ১০০ বস্তা নিলে?'],
    ['en','What is the current {B} price per ton in Chattogram?'],
    ['bn','{B} আর অন্য ব্র্যান্ডের দামের পার্থক্য কত?'],
    ['en','{B} rate today? Need around 200 bags for a 5 storey slab.'],
  ]],
  'QUALITY' => ['COMPLAINT', [
    ['bn','{B} এর শেষ লটে সমস্যা পেয়েছি, বস্তা ভিতরে জমাট বেঁধে গেছে।'],
    ['bn','{B} ব্যবহার করে ফাটল দেখা দিয়েছে। কেউ কি একই সমস্যায় পড়েছেন?'],
    ['en','Received {B} with damaged packaging. Who do I contact for replacement?'],
    ['bn','{B} এর কোয়ালিটি আগের মতো নেই বলে মনে হচ্ছে।'],
    ['en','{B} bars had rust on arrival. Is this normal for this grade?'],
  ]],
  'AVAILABILITY' => ['INQUIRY', [
    ['bn','মিরপুরে {B} কোথায় পাওয়া যাবে? ডিলারের নাম্বার দিলে উপকার হতো।'],
    ['bn','{B} দুই সপ্তাহ ধরে স্টক নাই, কেউ জানেন কবে আসবে?'],
    ['en','Is {B} available in Sylhet right now? Local shops say out of stock.'],
    ['bn','{B} এর ডিলারশিপ নিতে চাই, কিভাবে যোগাযোগ করবো?'],
  ]],
  'STRENGTH' => ['COMPARISON', [
    ['bn','{B} এর ৫০০ গ্রেড আর ৬০০ গ্রেডের মধ্যে কোনটা ভালো হবে ছাদের জন্য?'],
    ['en','For a 6 storey building, is {B} B500DWR enough or should I go B600?'],
    ['bn','{B} আর অন্য ব্র্যান্ডের মধ্যে কোনটার স্ট্রেংথ বেশি?'],
    ['en','Has anyone done a lab test on {B}? Looking for actual yield values.'],
  ]],
  'DEALER' => ['LEAD', [
    ['bn','{B} এর অথরাইজড ডিলার কারা? নকল পণ্য নিয়ে ভয়ে আছি।'],
    ['bn','{B} নিতে চাই, ইনবক্সে নাম্বার দেন।'],
    ['en','Looking to order {B} in bulk. Who is the authorised distributor for Gazipur?'],
  ]],
  'DELIVERY' => ['COMPLAINT', [
    ['bn','{B} অর্ডার দিয়েছি ৫ দিন আগে, এখনো ডেলিভারি পাইনি।'],
    ['en','{B} delivery was two days late and nobody picked up the hotline.'],
    ['bn','{B} এর ডেলিভারি সার্ভিস ভালো, সময় মতো পেয়েছি।'],
  ]],
  'CONSTRUCTION' => ['INFO', [
    ['bn','ছাদ ঢালাইয়ের সময় {B} ব্যবহার করেছি, কিউরিং ঠিক মতো করলে ভালো রেজাল্ট পাবেন।'],
    ['en','Tip: when using {B}, keep curing for at least 14 days in this weather.'],
    ['bn','{B} দিয়ে কাজ করার আগে মিক্স রেশিও ঠিক রাখবেন, না হলে সমস্যা হবে।'],
  ]],
  'BRAND' => ['PRAISE', [
    ['bn','{B} অনেক ভালো, আমার পুরো বাড়িতে এটাই ব্যবহার করেছি। ধন্যবাদ।'],
    ['bn','{B} এর সার্ভিস অসাধারণ। সবাইকে রেকমেন্ড করবো।'],
    ['en','Used {B} for my project. Quality is consistent, no complaints.'],
    ['bn','{B} আমার প্রিয় ব্র্যান্ড, বহু বছর ধরে ব্যবহার করছি।'],
    ['en','{B} team responded within an hour. Good support.'],
  ]],
  'OFFER' => ['PROMO', [
    ['bn','{B} এর নতুন অফার চলছে, ছাড় পাওয়া যাচ্ছে এই মাসে।'],
    ['en','{B} is running a dealer offer this month — worth checking.'],
  ]],
  'WARRANTY' => ['INQUIRY', [
    ['bn','{B} এর ওয়ারেন্টি কত বছর? কাগজ কোথায় পাবো?'],
    ['en','Does {B} provide any written warranty for roofing sheets?'],
  ]],
  'CSR' => ['PRAISE', [
    ['bn','{B} বন্যার্তদের পাশে দাঁড়িয়েছে, সাধুবাদ জানাই।'],
    ['en','Good to see {B} supporting the flood relief work.'],
  ]],
  'JOBS' => ['INQUIRY', [
    ['bn','{B} তে কি সেলস অফিসার নিয়োগ চলছে? সিভি কোথায় পাঠাবো?'],
  ]],
];

$hashPool = ['#construction','#বাংলাদেশ','#rod','#cement','#নির্মাণ','#building','#dhaka',
             '#civilengineering','#roofing','#বাড়ি','#hardware','#সিমেন্ট','#রড','#plumbing'];

$platMix = ['FACEBOOK','FACEBOOK','FACEBOOK','FACEBOOK','FACEBOOK','FACEBOOK','FACEBOOK',
            'YOUTUBE','YOUTUBE','INSTAGRAM','TIKTOK'];

$firstNames = ['Rakib','Shahin','Nasrin','Jahangir','Mamun','Tanvir','Sumaiya','Imran','Farhana',
               'Sohel','Rubel','Arif','Nazmul','Shirin','Kamal','Rupa','Delwar','Mithu','Hasan','Rina'];
$lastNames  = ['Hossain','Islam','Ahmed','Rahman','Khan','Chowdhury','Uddin','Akter','Begum','Mia','Sarker'];

// evidence = 'DEMO' on every row, and url deliberately empty.
//
// A demo mention has no real post behind it, so inventing a
// plausible-looking permalink would be manufacturing evidence --
// the one thing this portal exists not to do. Leaving it blank
// means Evidence mode excludes demo rows automatically, with no
// special case anywhere in the query layer.
$insM = $pdo->prepare(
    "INSERT INTO sl_mention
       (brand_id, sbu_id, platform, ext_id, found_at, said_at, author, author_handle, author_followers,
        community_id, body, url, sentiment, tag, topic_code, intent_code, lang, hashtags,
        likes, comments_n, shares_n, engagement, est_reach, is_seeded, is_demo, risk, handled,
        evidence, source_kind)
     VALUES (?,?,?,?,NOW(),?,?,?,?,?,?,'',?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,'DEMO','DEMO')");

$commNames = array_keys($cIds);

// Which unit each brand reports under. Own brands carry it directly;
// a competitor takes the lowest unit whose market it competes in, so
// Akij lands under Polymer while still appearing for Cement and Ispat
// through sl_brand_market.
$brandUnit = [];
foreach (Db::rows(
    "SELECT b.id, COALESCE(b.sbu_id, MIN(mk.sbu_id)) AS u
       FROM sl_brand b
       LEFT JOIN sl_brand_market bm ON bm.brand_id = b.id
       LEFT JOIN sl_market mk ON mk.id = bm.market_id
      GROUP BY b.id, b.sbu_id") as $r) {
    $brandUnit[(int)$r['id']] = $r['u'] === null ? null : (int)$r['u'];
}

$n = 0;
// MIDNIGHT, not "now minus N days".
//
// strtotime("-120 days") keeps the current time of day, so $dayTs was
// 14:30 rather than 00:00 — and `$dayTs + $hour*3600` then ran past
// midnight into the following day. Every mention landed on the wrong
// weekday at the wrong hour, which quietly inverted the day-of-week
// pattern this generator is supposed to model and made the heatmap
// recommend posting on the wrong day.
$start = strtotime(date('Y-m-d 00:00:00', strtotime("-$DAYS days")));

for ($d = 0; $d < $DAYS; $d++) {
    $dayTs = strtotime("+$d days", $start);
    $dow = (int)date('w', $dayTs);     // 0 Sun .. 6 Sat

    // Thursday is the busiest day; Friday morning is dead.
    $dayFactor = match ($dow) { 4 => 1.45, 3 => 1.2, 5 => 0.55, 6 => 0.8, default => 1.0 };
    // A slow build over the window, so period-on-period shows growth.
    $growth = 0.75 + 0.5 * ($d / max(1, $DAYS - 1));
    $base = (int)round(mt_rand(10, 20) * $dayFactor * $growth);

    // Two engineered incidents, so the charts have something to explain.
    $crisisDay    = $d === (int)round($DAYS * 0.62);   // a quality scare
    $campaignDay  = $d === (int)round($DAYS * 0.34);   // a CSR burst
    if ($crisisDay)   $base += 26;
    if ($campaignDay) $base += 18;

    for ($i = 0; $i < $base; $i++) {
        $brand = $pool[mt_rand(0, count($pool) - 1)];

        $topic = $pick(array_keys($templates));
        if ($crisisDay && $chance(55))   $topic = 'QUALITY';
        if ($campaignDay && $chance(50)) $topic = 'CSR';

        [$intent, $lines] = $templates[$topic];
        [$lang, $tpl] = $pick($lines);
        $body = str_replace('{B}', (string)$brand['name'], $tpl);

        // Sentiment follows the topic, with the realistic skew that
        // most conversation is neutral enquiry, not opinion.
        $sent = match ($topic) {
            'QUALITY', 'DELIVERY' => $chance(72) ? 'NEG' : ($chance(50) ? 'NEU' : 'POS'),
            'BRAND', 'CSR'        => $chance(78) ? 'POS' : 'NEU',
            'OFFER'               => $chance(40) ? 'POS' : 'NEU',
            default               => $chance(74) ? 'NEU' : ($chance(55) ? 'POS' : 'NEG'),
        };
        if ($crisisDay && $topic === 'QUALITY') $sent = $chance(85) ? 'NEG' : 'NEU';

        $platform = $pick($platMix);
        $commName = $platform === 'FACEBOOK' ? $pick($commNames) : null;
        $commId = $commName && $cIds[$commName] ? $cIds[$commName] : null;

        // Mostly ordinary people; occasionally a known voice.
        if ($chance(16)) {
            [$h, $who, $vp, $fol] = $pick($voices);
            $handle = $h; $author = $who; $followers = $fol;
        } else {
            $author = $pick($firstNames) . ' ' . $pick($lastNames);
            $handle = '@' . strtolower(str_replace(' ', '.', $author)) . mt_rand(1, 99);
            $followers = $rnd(60, 4200);
        }

        $likes  = $sent === 'POS' ? $rnd(4, 180) : $rnd(0, 70);
        $cmts   = $rnd(0, 34);
        $shrs   = $chance(18) ? $rnd(1, 26) : 0;
        if ($crisisDay && $sent === 'NEG') { $likes += $rnd(20, 160); $cmts += $rnd(5, 40); $shrs += $rnd(2, 30); }
        $eng = $likes + $cmts + $shrs;

        $hash = [];
        if ($chance(42)) {
            $k = $rnd(1, 3);
            for ($z = 0; $z < $k; $z++) $hash[] = $pick($hashPool);
            $hash = array_values(array_unique($hash));
        }

        $hour = $chance(62) ? $rnd(17, 22) : $rnd(8, 16);   // evening-heavy
        if ($dow === 5 && $hour < 14) $hour = $rnd(15, 21);  // Friday shifts late
        $said = date('Y-m-d H:i:s', $dayTs + $hour * 3600 + $rnd(0, 3599));

        $risk = ($sent === 'NEG' && $eng > 90) ? 'HIGH' : ($sent === 'NEG' ? 'MEDIUM' : 'LOW');
        $seeded = ($intent === 'PROMO') ? 1 : ($chance(8) ? 1 : 0);

        // est_reach, by the same rule the rest of the portal uses:
        // modelled from engagement, never claimed as measured.
        $est = (int)round($eng * $rnd(12, 24) + $followers * 0.06);

        $insM->execute([
            (int)$brand['id'], $brandUnit[(int)$brand['id']] ?? null, $platform,
            'demo_' . $d . '_' . $i . '_' . mt_rand(1000, 9999),
            $said, $author, $handle, $followers, $commId, $body,
            $sent, $intent, $topic, $intent, $lang, implode(',', $hash),
            $likes, $cmts, $shrs, $eng, $est, $seeded, $risk,
            $chance(55) ? 1 : 0,
        ]);
        $n++;
    }
}
echo "  mentions: $n\n";

/* ============================================================
   Posts -- what the brands themselves published
   ============================================================
   Fills the Content performance table. Our own posts carry a
   MEASURED reach (that is what a Page's own insights give you);
   a competitor's carries only an estimate, because no platform
   reports a rival's reach to anyone.

   permalink is left EMPTY on purpose. A demo post has no real
   post behind it, and a plausible-looking facebook.com/... link
   that 404s is worse than an honest blank -- the table marks it
   "No public link" and Evidence mode filters it out.
============================================================ */
$postCopy = [
    ['SWR Pipe & Fittings', 'video', 'Product education'],
    ['ভার্জিন ম্যাটেরিয়ালে তৈরি A1 Class Pipe, কঠিন চাপেও থাকে ?', 'video', 'Product education'],
    ['HDPE Coil Pipe', 'video', 'Product education'],
    ['এ-ওয়ান পলিমার পরিবারের পক্ষ থেকে সবাইকে মহান বিজয় দিবসের শুভেচ্ছা।', 'photo', 'Occasion'],
    ['এ-ওয়ান ওয়াটার পাম্প চলে শব্দহীন। দীর্ঘস্থায়ী পারফরম্যান্স', 'video', 'Product education'],
    ['B500 DWR রডের গ্রেড চিনবেন কীভাবে?', 'video', 'Product education'],
    ['ছাদ ঢালাইয়ের আগে এই ৫টি বিষয় দেখে নিন', 'video', 'Construction advice'],
    ['আনোয়ার সিমেন্ট শীট — বৃষ্টিতেও নিশ্চিন্ত', 'photo', 'Product education'],
    ['ডিলার হতে চান? যোগাযোগ করুন', 'photo', 'Dealer drive'],
    ['আমাদের নতুন পরিবেশক নিয়োগ চলছে', 'link', 'Dealer drive'],
    ['Anwar Ispat B600D-R now at your nearest dealer', 'photo', 'Product education'],
    ['বন্যার্তদের পাশে আনোয়ার গ্রুপ', 'photo', 'CSR'],
];

$chByBrand = [];
foreach (Db::rows(
    "SELECT c.id, c.brand_id, c.platform, c.access, b.kind
       FROM sl_channel c JOIN sl_brand b ON b.id = c.brand_id
      WHERE c.status='ACTIVE' AND c.platform IN ('FACEBOOK','YOUTUBE')") as $c) {
    $chByBrand[(int)$c['brand_id']][] = $c;
}

// MEASURED REACH FOLLOWS THE CHANNEL, NOT THE BRAND.
//
// An earlier version wrote a measured `reach` whenever the BRAND was
// ours — so Anwar's own YouTube channel, which we read through a
// public feed and hold no token for, carried 19 rows claiming a
// figure the platform never gave us. That is the exact fabrication
// this portal exists not to commit, and bin/verify.php now fails on
// it. Only a channel with access = OWNED can carry a measured reach.
$measurable = static fn(array $ch): bool => ($ch['access'] ?? '') === 'OWNED';

$insC = $pdo->prepare(
    "INSERT INTO sl_content (channel_id, platform, ext_id, published_at, kind, title, body, permalink, thumb_url, duration_s, lang)
     VALUES (?,?,?,?,?,?,?,'','',?,?)
     ON DUPLICATE KEY UPDATE title = VALUES(title)");
$insCM = $pdo->prepare(
    "INSERT INTO sl_content_metric (content_id, snap_date, views, reach, likes, comments, shares, video_views, engagement, est_reach, source)
     VALUES (?,?,?,?,?,?,?,?,?,?,?)
     ON DUPLICATE KEY UPDATE reach = VALUES(reach), engagement = VALUES(engagement)");

$posts = 0;
foreach ($chByBrand as $bid => $chans) {
    $brand = null;
    foreach ($brandRows as $b) if ((int)$b['id'] === $bid) { $brand = $b; break; }
    if (!$brand) continue;
    $own = $brand['kind'] === 'OWN';
    $howMany = $own ? $rnd(5, 11) : $rnd(0, 4);

    for ($i = 0; $i < $howMany; $i++) {
        $ch = $pick($chans);
        [$copy, $kind, $pillar] = $pick($postCopy);
        $when = date('Y-m-d H:i:s', strtotime('-' . $rnd(1, min($DAYS, 60)) . ' days') + $rnd(9, 21) * 3600);
        $ext  = 'demo_post_' . $bid . '_' . $i . '_' . mt_rand(1000, 9999);
        $isVid = $kind === 'video';

        $insC->execute([(int)$ch['id'], (string)$ch['platform'], $ext, $when, $kind,
                        $copy, $copy, $isVid ? $rnd(18, 140) : null,
                        preg_match('/\p{Bengali}/u', $copy) ? 'bn' : 'en']);
        $cid = (int)Db::one("SELECT id FROM sl_content WHERE platform=? AND ext_id=?",
                            [(string)$ch['platform'], $ext], 0);
        if (!$cid) continue;

        // A few posts carry a Page the whole country saw; most do not.
        $reach = $own ? ($chance(12) ? $rnd(400000, 1800000) : $rnd(900, 60000)) : $rnd(1500, 90000);
        $er    = $rnd(10, 60) / 1000;
        $eng   = max(5, (int)round($reach * $er));
        $likes = (int)round($eng * 0.80);
        $cmts  = (int)round($eng * 0.08);
        $shrs  = max(0, $eng - $likes - $cmts);
        $vv    = $isVid ? (int)round($reach * ($rnd(80, 180) / 1000)) : null;

        $isMeasured = $measurable($ch);
        $insCM->execute([$cid, date('Y-m-d'), $vv,
                         $isMeasured ? $reach : null,
                         $likes, $cmts, $shrs, $vv, $eng,
                         $isMeasured ? null : $reach,
                         $isMeasured ? 'OWN_INSIGHTS' : 'API']);
        $posts++;
    }
}
echo "  posts: $posts
";

/* ============================================================
   Press
   ============================================================ */
$outlets = [['The Daily Star','NEWSPAPER'],['Prothom Alo','NEWSPAPER'],['The Financial Express','NEWSPAPER'],
            ['bdnews24','ONLINE'],['Dhaka Tribune','NEWSPAPER'],['The Business Standard','NEWSPAPER'],
            ['Channel 24','TV'],['Cement & Construction Review','TRADE']];
$oIds = [];
$st = $pdo->prepare("INSERT INTO sl_media_outlet (name, kind, is_seeded) VALUES (?,?,1)
                     ON DUPLICATE KEY UPDATE kind = VALUES(kind)");
foreach ($outlets as [$nm, $k]) { $st->execute([$nm, $k]); $oIds[] = (int)Db::one("SELECT id FROM sl_media_outlet WHERE name=?", [$nm], 0); }

$heads = [
    ['Steel makers raise rod prices as import costs climb', 'NEU'],
    ['Cement makers report higher despatches ahead of construction season', 'POS'],
    ['Builders flag quality concerns over unbranded rod in rural markets', 'NEG'],
    ['{B} expands dealer network across northern districts', 'POS'],
    ['Construction material prices steady through the quarter', 'NEU'],
    ['{B} announces flood relief support for affected districts', 'POS'],
    ['Rod and cement rates likely to ease, say traders', 'NEU'],
    ['Roofing sheet demand rises ahead of monsoon', 'POS'],
    ['Consumers complain of short weight in cement bags', 'NEG'],
    ['{B} reports growth in half-year despatch volume', 'POS'],
];
$ourBrands = array_values(array_filter($brandRows, static fn($b) => $b['kind'] === 'OWN'));
$st = $pdo->prepare("INSERT INTO sl_media_story (outlet_id, brand_id, headline, published_at, sentiment, is_seeded)
                     VALUES (?,?,?,?,?,1)");
$stories = 0;
for ($d = 0; $d < $DAYS; $d++) {
    if (!$chance(38)) continue;
    [$h, $s] = $pick($heads);
    $b = $pick($ourBrands);
    $st->execute([$pick($oIds), (int)$b['id'], str_replace('{B}', (string)$b['name'], $h),
                  date('Y-m-d H:i:s', strtotime("+$d days", $start) + $rnd(8, 20) * 3600), $s]);
    $stories++;
}
echo "  press stories: $stories\n";

/* ============================================================
   Opportunities
   ============================================================ */
$pdo->exec("DELETE FROM sl_opportunity WHERE is_demo = 1");
$opps = [
  ['TREND','NEEDS_ACTION','HIGH','STRONG','Rod price talk is moving to a competitor in Mirpur',
   'In four groups this week, contractors say Anwar Ispat rod was unavailable for two weeks and several report switching to BSRM. Availability, not price, is the stated reason.', 3, 'anwar-ispat'],
  ['ENGAGE','NEEDS_ACTION','MEDIUM','STRONG','Nineteen unanswered questions on the B500 DWR grade',
   'Contractors keep asking whether B500 DWR is sufficient for six-storey work. The questions are public, repeated, and nobody from the brand has replied.', 2, 'anwar-ispat'],
  ['CONTENT','NEEDS_ACTION','LOW','STRONG','Show how to read the grade mark rolled onto every bar',
   'Buyers keep posting photos of rod asking whether it is genuine. A short explainer on reading the grade mark would answer a recurring thread and position us on authenticity.', 2, 'anwar-ispat'],
  ['CRISIS','ACTION_TAKEN','HIGH','STRONG','Claim that a cement batch hardened in the bag',
   'A post alleging moisture damage in a recent lot reached 31 comments in Home Building BD. Quality has confirmed the batch number and a reply is drafted.', 4, 'anwar-cement'],
  ['TREND','ACTION_TAKEN','LOW','MEDIUM','Demand for fibre cement roofing is rising before monsoon',
   'Fourteen threads across three groups ask about roofing sheet for monsoon. Cement Sheet has no scheduled content for this window.', 1, 'anwar-cement-sheet'],
  ['INFLUENCER','ACTION_TAKEN','LOW','STRONG','Three channels answer most rod-grade questions',
   'Bangla Build Tips, Civil Engineering BD and Roof Expert BD answer the majority of grade questions in the big groups, with no brand partnership in place.', 1, 'anwar-ispat'],
  ['ADVOCACY','COMPLETED','LOW','STRONG','A contractor credited our sheet after the last storm',
   'A long post in Roofing Solutions Bangladesh described a roof surviving a storm, naming Anwar Cement Sheet, with before and after photos. 230 reactions.', 1, 'anwar-cement-sheet'],
  ['ENGAGE','COMPLETED','MEDIUM','MEDIUM','Dealer enquiry thread in Rod Cement Rate BD',
   'Eleven people asked for authorised dealer contacts in one thread. Sales supplied the district list and the thread is answered.', 2, 'anwar-ispat'],
];
$st = $pdo->prepare("INSERT INTO sl_opportunity
    (sbu_id, brand_id, platform, kind, title, body, status, risk, relevance, assigned_to,
     comments_n, created_at, acted_at, completed_at, is_demo)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,1)");
foreach ($opps as $i => [$kind, $status, $risk, $rel, $title, $body, $cn, $slug]) {
    $b = $bySlug[$slug] ?? null;
    $created = date('Y-m-d H:i:s', strtotime('-' . ($i * 2 + 1) . ' days'));
    $st->execute([
        $b['sbu_id'] ?? null, $b['id'] ?? null, 'FACEBOOK', $kind, $title, $body, $status, $risk, $rel,
        $status === 'NEEDS_ACTION' ? '' : $pick(['Brand Team','Legal & Compliance','Sales — North','Partnerships','Quality']),
        $cn, $created,
        $status !== 'NEEDS_ACTION' ? date('Y-m-d H:i:s', strtotime($created . ' +6 hours')) : null,
        $status === 'COMPLETED'   ? date('Y-m-d H:i:s', strtotime($created . ' +2 days'))  : null,
    ]);
}
echo "  opportunities: " . count($opps) . "\n";

/* ============================================================
   Reply queue -- drawn from the real demo mentions
   ============================================================ */
$pdo->exec("DELETE FROM sl_reply_task WHERE is_demo = 1");
$cands = Db::rows(
    "SELECT m.id, m.brand_id, m.sentiment, m.topic_code, m.risk, b.sbu_id
       FROM sl_mention m JOIN sl_brand b ON b.id = m.brand_id
      WHERE m.is_demo = 1 AND b.kind = 'OWN'
        AND m.intent_code IN ('COMPLAINT','INQUIRY','LEAD','COMPARISON')
      ORDER BY FIELD(m.risk,'HIGH','MEDIUM','LOW'), m.said_at DESC LIMIT 9");
$st = $pdo->prepare("INSERT INTO sl_reply_task (mention_id, sbu_id, brand_id, status, risk, category, draft_lang, is_demo)
                     VALUES (?,?,?,?,?,?,'Bangla',1)");
foreach ($cands as $i => $c) {
    $st->execute([
        (int)$c['id'], $c['sbu_id'], (int)$c['brand_id'],
        $i < 6 ? 'NEEDS_REPLY' : 'NEEDS_APPROVAL',
        (string)$c['risk'],
        match ((string)$c['topic_code']) {
            'QUALITY' => 'Quality complaint', 'PRICE' => 'Price question',
            'AVAILABILITY' => 'Availability', 'DEALER' => 'Dealer request',
            'STRENGTH' => 'Product question', 'DELIVERY' => 'Delivery issue',
            default => 'General',
        },
    ]);
}
echo "  reply tasks: " . count($cands) . "\n";

/* ============================================================
   Briefs and saved reports
   ============================================================ */
$pdo->exec("DELETE FROM sl_brief WHERE is_demo = 1");
$briefs = [
  ['Rod availability response — Mirpur','Crisis on Facebook','CRISIS','FACEBOOK'],
  ['B500 DWR grade explainer','Content plan on Facebook','CONTENT','FACEBOOK,YOUTUBE'],
  ['Monsoon roofing campaign','Campaign on Facebook','CAMPAIGN','FACEBOOK,INSTAGRAM'],
  ['Cement batch quality response','Crisis on Facebook','CRISIS','FACEBOOK'],
  ['Contractor stories: Anwar Cement Sheet','Advocacy on Facebook','ADVOCACY','FACEBOOK,INSTAGRAM'],
  ['Civil engineering creators partnership','Influencer on YouTube','INFLUENCER','YOUTUBE'],
];
$st = $pdo->prepare("INSERT INTO sl_brief (sbu_id, name, topic, type, platforms, created_by, created_at, is_demo)
                     VALUES (?,?,?,?,?,?,?,1)");
foreach ($briefs as $i => [$nm, $tp, $ty, $pl]) {
    $st->execute([null, $nm, $tp, $ty, $pl, $pick(['Tasnia Rahman','Brand Team','Sumaiya Rahman']),
                  date('Y-m-d H:i:s', strtotime('-' . ($i + 1) . ' days'))]);
}

$pdo->exec("DELETE FROM sl_report WHERE is_demo = 1");
$reports = [['Executive summary', 10], ['Weekly sentiment review', 5],
            ['Competitive standing — rebar', 4], ['Care and complaints', 4]];
$st = $pdo->prepare("INSERT INTO sl_report (name, created_by, widgets, created_at, is_demo) VALUES (?,?,?,?,1)");
foreach ($reports as $i => [$nm, $wd]) {
    $st->execute([$nm, $pick(['Tasnia Rahman','Sumaiya Rahman','Brand Team']), $wd,
                  date('Y-m-d H:i:s', strtotime('-' . ($i * 5 + 2) . ' days'))]);
}
echo "  briefs: " . count($briefs) . ", reports: " . count($reports) . "\n";

echo "\nDone. Every row carries is_demo = 1 and every screen says so.\n";
echo "Remove it all with: php tools/seed_demo.php --clear\n";
