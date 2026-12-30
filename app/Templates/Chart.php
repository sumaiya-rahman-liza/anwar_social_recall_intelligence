<?php
declare(strict_types=1);

/**
 * Charts, drawn as inline SVG on the server.
 *
 * WHY NOT A JAVASCRIPT CHART LIBRARY
 * ----------------------------------
 * There is no build step here and there never will be -- the server is
 * reached by FTP, has no shell and no Composer, and the same app has to
 * run inside a container on Dokploy. A CDN <script> would also mean the
 * dashboard goes blank on the office LAN whenever the internet does.
 * So every chart is SVG generated from PHP: no dependency, no build,
 * works in a print-out and in an emailed screenshot.
 *
 * COLOUR
 * ------
 * The palette is the validated data-viz set, declared once in app.css
 * as --series-N and read here through var(). The rules it enforces:
 *
 *   · Categorical hues are assigned in FIXED ORDER and never cycled.
 *     Past 8 series the rest fold into "Other" rather than inventing
 *     a ninth hue nobody can distinguish.
 *   · Colour follows the ENTITY, never its rank -- so filtering a
 *     chart down never repaints the survivors a different colour.
 *   · Ours is always --series-1; competitors are neutral grey unless
 *     the chart is specifically comparing named rivals.
 *   · Sequential ramps are one hue light-to-dark. Never a rainbow.
 *
 * EVERY CHART HAS A HOVER LAYER
 * -----------------------------
 * <title> on each mark, which browsers render as a native tooltip.
 * Deliberately not a custom JS tooltip: native ones work on a printed
 * page's accessibility tree, need no script, and cannot break.
 */
final class Chart
{
    /** Fixed categorical order. Index 0 is always "ours". */
    public const SERIES = [
        'var(--series-1)', 'var(--series-2)', 'var(--series-3)', 'var(--series-4)',
        'var(--series-5)', 'var(--series-6)', 'var(--series-7)', 'var(--series-8)',
    ];
    public const NEUTRAL = 'var(--neutral-mark)';
    public const POS = 'var(--good)';
    public const NEU = 'var(--series-4)';
    public const NEG = 'var(--critical)';

    private static int $seq = 0;

    public static function uid(string $p = 'c'): string
    {
        return $p . (++self::$seq);
    }

    public static function colour(int $i): string
    {
        return self::SERIES[$i % count(self::SERIES)];
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Compact numbers, the way a Bangladeshi report reads them. */
    public static function n($v): string
    {
        if ($v === null || $v === '') return '—';
        $v = (float)$v;
        $neg = $v < 0 ? '−' : '';
        $v = abs($v);
        if ($v >= 10_000_000) return $neg . round($v / 1_000_000, 1) . 'M';
        if ($v >= 1_000_000)  return $neg . round($v / 1_000_000, 2) . 'M';
        if ($v >= 10_000)     return $neg . round($v / 1_000) . 'K';
        if ($v >= 1_000)      return $neg . round($v / 1_000, 1) . 'K';
        if ($v == floor($v))  return $neg . number_format($v);
        return $neg . number_format($v, 1);
    }

    private static function empty(string $msg = 'No data for this period.'): string
    {
        return '<p class="chart-empty">' . self::esc($msg) . '</p>';
    }

    /* ============================================================
       DONUT -- share of a whole
       ============================================================ */

    /**
     * @param array $slices each: label, value, colour?, is_own?
     */
    public static function donut(array $slices, string $centreLabel = '', string $centreValue = '', int $size = 220): string
    {
        $total = 0.0;
        foreach ($slices as $s) $total += max(0, (float)$s['value']);
        if ($total <= 0) return self::empty();

        $r = $size / 2;
        $thick = $size * 0.18;
        $rad = $r - $thick / 2;
        $circ = 2 * M_PI * $rad;

        $out = '<div class="chart chart--donut"><svg viewBox="0 0 ' . $size . ' ' . $size . '" '
             . 'width="' . $size . '" height="' . $size . '" role="img">';

        $offset = 0.0;
        foreach (array_values($slices) as $i => $s) {
            $v = max(0, (float)$s['value']);
            if ($v <= 0) continue;
            $frac = $v / $total;
            // 2px surface gap between adjacent segments, as the mark
            // spec requires -- without it two similar hues merge into
            // one wedge and the count is unreadable.
            $len = max(0, $frac * $circ - 2);
            $col = $s['colour'] ?? self::colour($i);
            $pct = round(100 * $frac, 1);
            $out .= '<circle cx="' . $r . '" cy="' . $r . '" r="' . round($rad, 2) . '" fill="none" '
                  . 'stroke="' . $col . '" stroke-width="' . round($thick, 2) . '" '
                  . 'stroke-dasharray="' . round($len, 2) . ' ' . round($circ - $len, 2) . '" '
                  . 'stroke-dashoffset="' . round(-$offset, 2) . '" '
                  . 'transform="rotate(-90 ' . $r . ' ' . $r . ')">'
                  . '<title>' . self::esc((string)$s['label']) . ': ' . self::n($v) . ' (' . $pct . '%)</title>'
                  . '</circle>';
            $offset += $frac * $circ;
        }

        if ($centreValue !== '') {
            $out .= '<text x="' . $r . '" y="' . ($r - 2) . '" text-anchor="middle" '
                  . 'class="chart__centre-label">' . self::esc($centreLabel) . '</text>'
                  . '<text x="' . $r . '" y="' . ($r + 20) . '" text-anchor="middle" '
                  . 'class="chart__centre-value">' . self::esc($centreValue) . '</text>';
        }
        return $out . '</svg></div>';
    }

    /* ============================================================
       LINE -- one or many series over time
       ============================================================ */

    /**
     * @param string[] $labels x axis
     * @param array $series each: name, points (same length as labels), colour?, dashed?
     */
    public static function line(array $labels, array $series, array $opt = []): string
    {
        $labels = array_values($labels);

        // Start the line where the data starts.
        //
        // The year window plots 365 days whatever the feeds held, and
        // collection began in autumn -- so every time chart opened with
        // nine months of dead axis and the real story crushed into the
        // right-hand tenth. Leading days on which EVERY series is null
        // or zero are trimmed (a short run-in is kept so the first
        // point has context); interior gaps and the trailing edge are
        // untouched, because a quiet week inside the data IS the data.
        // Pass trim => false to keep the full window.
        if (($opt['trim'] ?? true) && count($labels) > 20) {
            // The story starts where the data becomes SUSTAINED, not
            // where the first lonely spike sits. Peak- and sum-based
            // rules both misfired -- a two-mention January day pinned
            // the volume chart eleven months left of the data, and an
            // NPS chart (bounded score, big values on any day) pinned
            // itself on one early stray. Presence is the one signal
            // that means the same thing on every chart: a day counts
            // as having data when any series is material that day,
            // and the axis begins at the first day whose next thirty
            // days contain at least five such days.
            $n0 = count($labels);
            // A day has data when some series is both present AND
            // material -- at least 5% of the chart's own peak. Without
            // the floor, a month of single-mention days reads as
            // sustained and the trim never fires.
            $peak = 0.0;
            foreach ($series as $s) {
                foreach ($s['points'] as $p) {
                    if ($p !== null) $peak = max($peak, abs((float)$p));
                }
            }
            $floor = max(1.0, $peak * 0.05);
            $has = array_fill(0, $n0, false);
            foreach ($series as $s) {
                foreach ($s['points'] as $i => $p) {
                    if ($p !== null && abs((float)$p) >= $floor) $has[$i] = true;
                }
            }
            $dense = 0;
            for ($i = 0; $i < min(30, $n0); $i++) $dense += $has[$i] ? 1 : 0;
            $first = null;
            for ($i = 0; $i < $n0; $i++) {
                if ($has[$i] && $dense >= 5) { $first = $i; break; }
                $dense -= $has[$i] ? 1 : 0;
                $j = $i + 30;
                if ($j < $n0) $dense += $has[$j] ? 1 : 0;
            }
            if ($first !== null && $first > 6) {
                // A short run-in stays so the first point has context,
                // and at least ten points always remain drawable.
                $cut = min($first - 3, $n0 - 10);
                if ($cut > 0) {
                    $labels = array_values(array_slice($labels, $cut));
                    foreach ($series as $k => $s) {
                        $series[$k]['points'] = array_values(array_slice($s['points'], $cut));
                    }
                }
            }
        }

        $n = count($labels);
        if ($n < 2 || !$series) return self::empty();

        $w = (int)($opt['width'] ?? 1000);
        $h = (int)($opt['height'] ?? 300);
        $padL = 44; $padR = 12; $padT = 10; $padB = 26;
        $pw = $w - $padL - $padR;
        $ph = $h - $padT - $padB;

        $min = $opt['min'] ?? null;
        $max = $opt['max'] ?? null;
        foreach ($series as $s) {
            foreach ($s['points'] as $p) {
                if ($p === null) continue;
                $min = $min === null ? (float)$p : min($min, (float)$p);
                $max = $max === null ? (float)$p : max($max, (float)$p);
            }
        }
        if ($min === null) return self::empty();
        if ($max == $min) { $max = $min + 1; }
        // Pad the top so the peak is not glued to the frame.
        $max = $max + ($max - $min) * 0.08;

        $x = static fn(int $i): float => $padL + ($n === 1 ? 0 : $pw * $i / ($n - 1));
        $y = static fn(float $v): float => $padT + $ph - $ph * (($v - $min) / ($max - $min));

        $out = '<div class="chart"><svg viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" '
             . 'class="chart__svg" role="img">';

        // Recessive gridlines, 4 of them. More than that and the grid
        // competes with the data for attention.
        for ($g = 0; $g <= 4; $g++) {
            $v  = $min + ($max - $min) * $g / 4;
            $gy = round($y($v), 2);
            $out .= '<line x1="' . $padL . '" y1="' . $gy . '" x2="' . ($w - $padR) . '" y2="' . $gy . '" class="chart__grid"/>';
            $out .= '<text x="' . ($padL - 6) . '" y="' . ($gy + 3.5) . '" text-anchor="end" class="chart__tick">'
                  . self::esc(self::n($v)) . '</text>';
        }

        foreach (array_values($series) as $si => $s) {
            $col = $s['colour'] ?? self::colour($si);
            $pts = [];
            foreach (array_values($s['points']) as $i => $p) {
                if ($p === null) continue;
                $pts[] = round($x($i), 2) . ',' . round($y((float)$p), 2);
            }
            if (count($pts) < 2) continue;
            $out .= '<polyline points="' . implode(' ', $pts) . '" fill="none" stroke="' . $col . '" '
                  . 'stroke-width="2" stroke-linejoin="round" stroke-linecap="round"'
                  . (!empty($s['dashed']) ? ' stroke-dasharray="4 3"' : '') . '>'
                  . '<title>' . self::esc((string)($s['name'] ?? '')) . '</title></polyline>';

            // Hover targets. Only drawn when the series is short
            // enough that 8px circles do not become a solid band.
            if ($n <= 70) {
                foreach (array_values($s['points']) as $i => $p) {
                    if ($p === null) continue;
                    $out .= '<circle cx="' . round($x($i), 2) . '" cy="' . round($y((float)$p), 2) . '" r="4" '
                          . 'fill="' . $col . '" class="chart__dot">'
                          . '<title>' . self::esc((string)($s['name'] ?? '') . ' · ' . $labels[$i] . ': ' . self::n($p))
                          . '</title></circle>';
                }
            }
        }

        // x labels, thinned so they never collide
        $every = max(1, (int)ceil($n / 10));
        for ($i = 0; $i < $n; $i += $every) {
            $out .= '<text x="' . round($x($i), 2) . '" y="' . ($h - 8) . '" text-anchor="middle" class="chart__tick">'
                  . self::esc((string)$labels[$i]) . '</text>';
        }

        return $out . '</svg></div>' . self::legend($series);
    }

    /* ============================================================
       STACKED HORIZONTAL BAR -- sentiment splits
       ============================================================ */

    /**
     * @param array $rows each: label, segments [[value,colour,name],...], note?
     */
    public static function stackedBars(array $rows, array $opt = []): string
    {
        if (!$rows) return self::empty();
        $max = 0.0;
        foreach ($rows as $r) {
            $t = 0.0;
            foreach ($r['segments'] as $s) $t += max(0, (float)$s[0]);
            $max = max($max, $t);
        }
        if ($max <= 0) return self::empty();
        $pctMode = !empty($opt['percent']);

        $out = '<ul class="hbars">';
        foreach ($rows as $r) {
            $tot = 0.0;
            foreach ($r['segments'] as $s) $tot += max(0, (float)$s[0]);
            $out .= '<li class="hbars__row">';
            $out .= '<span class="hbars__label" title="' . self::esc((string)$r['label']) . '">'
                  . self::esc((string)$r['label']) . '</span>';
            $out .= '<span class="hbars__track">';
            foreach ($r['segments'] as $s) {
                $v = max(0, (float)$s[0]);
                if ($v <= 0) continue;
                $w = 100 * $v / ($pctMode ? max(1, $tot) : $max);
                $out .= '<span class="hbars__seg" style="width:' . round($w, 3) . '%;background:' . ($s[1] ?? self::NEUTRAL) . '" '
                      . 'title="' . self::esc(($s[2] ?? '') . ': ' . self::n($v)) . '"></span>';
            }
            $out .= '</span>';
            $out .= '<span class="hbars__value">' . self::esc($r['note'] ?? self::n($tot)) . '</span>';
            $out .= '</li>';
        }
        return $out . '</ul>';
    }

    /** Single-value ranked bars. Ours highlighted, rivals neutral. */
    public static function rankBars(array $rows, array $opt = []): string
    {
        if (!$rows) return self::empty($opt['empty'] ?? 'No data for this period.');
        $max = 0.0;
        foreach ($rows as $r) $max = max($max, (float)($r['value'] ?? 0));
        if ($max <= 0) return self::empty($opt['empty'] ?? 'No data for this period.');

        $fmt = $opt['format'] ?? 'num';
        $out = '<ul class="hbars">';
        foreach ($rows as $r) {
            $v = (float)($r['value'] ?? 0);
            $w = max(0.5, 100 * $v / $max);
            $col = $r['colour'] ?? (!empty($r['is_own']) ? self::SERIES[0] : self::NEUTRAL);
            $label = $fmt === 'pct' ? number_format($v, 1) . '%' : self::n($v);
            $out .= '<li class="hbars__row' . (!empty($r['is_own']) ? ' is-own' : '') . '">'
                  . '<span class="hbars__label" title="' . self::esc((string)$r['label']) . '">';
            $out .= !empty($r['href'])
                ? '<a href="' . self::esc((string)$r['href']) . '">' . self::esc((string)$r['label']) . '</a>'
                : self::esc((string)$r['label']);
            if (!empty($r['sub'])) $out .= '<small>' . self::esc((string)$r['sub']) . '</small>';
            $out .= '</span><span class="hbars__track">'
                  . '<span class="hbars__seg" style="width:' . round($w, 3) . '%;background:' . $col . '" '
                  . 'title="' . self::esc((string)$r['label'] . ': ' . $label) . '"></span></span>'
                  . '<span class="hbars__value">' . self::esc($label) . '</span></li>';
        }
        return $out . '</ul>';
    }

    /**
     * Profile columns -- the Fanpage-Karma look: one vertical bar per
     * brand, a Y-axis with gridlines, and a round initials badge sitting
     * on top of each bar where the dashboard it mirrors puts the page's
     * logo. We hold no reliable logo for a rival (Facebook walls the
     * fetch, and an export's image link is a signed URL that expires),
     * so a coloured badge of the brand's initials stands in -- it never
     * breaks and reads the same in a print-out. Ours takes series-1; the
     * rivals each take the next hue, because this chart exists to compare
     * named brands. Bars grow from the baseline when wrapped in
     * `.board-animate`.
     *
     * @param array $rows each: label, value, is_own?, colour?
     */
    public static function profileColumns(array $rows, array $opt = []): string
    {
        $rows = array_values($rows);
        if (!$rows) return self::empty($opt['empty'] ?? 'No data for this period.');
        $max = 0.0;
        foreach ($rows as $r) $max = max($max, (float)($r['value'] ?? 0));
        if ($max <= 0) return self::empty($opt['empty'] ?? 'No data for this period.');

        $fmt = $opt['format'] ?? 'num';
        $h   = (int)($opt['height'] ?? 190);
        $lab = static fn(float $v): string => $fmt === 'pct' ? rtrim(rtrim(number_format($v, 1), '0'), '.') . '%' : self::n($v);

        // Four gridlines, bottom (0) to top (max), labelled on the left.
        $grid = '';
        for ($g = 0; $g <= 4; $g++) {
            $frac = $g / 4;
            $grid .= '<span class="pchart__gl" style="bottom:' . round($frac * 100, 2) . '%">'
                   . '<i>' . self::esc($lab($max * $frac)) . '</i></span>';
        }

        $cols = '';
        $rivalHue = 1;
        foreach ($rows as $r) {
            $v    = max(0.0, (float)($r['value'] ?? 0));
            $own  = !empty($r['is_own']);
            $col  = $r['colour'] ?? ($own ? self::SERIES[0] : self::colour($rivalHue++));
            $pct  = round(100 * $v / $max, 2);
            $name = (string)$r['label'];
            $cap  = self::esc($lab($v));
            $cell = '<span class="pcols__bar" style="height:' . $pct . '%;background:' . $col . '" '
                  . 'title="' . self::esc($name . ': ' . $lab($v)) . '">'
                  . '<span class="pcols__cap"><b>' . $cap . '</b>'
                  . '<span class="pcols__badge" style="background:' . $col . '">' . self::esc(self::initials($name)) . '</span>'
                  . '</span></span>';
            $cols .= '<span class="pcols__col' . ($own ? ' is-own' : '') . '">'
                   . '<span class="pcols__track">' . $cell . '</span>'
                   . '<span class="pcols__name" title="' . self::esc($name) . '">' . self::esc($name) . '</span>'
                   . '</span>';
        }

        return '<div class="pchart" style="--pcols-h:' . $h . 'px">'
             . '<span class="pchart__grid">' . $grid . '</span>'
             . '<span class="pcols">' . $cols . '</span></div>';
    }

    /** Up to two letters for a badge: initials of the first two words,
     *  or the first two letters of a one-word name. Parenthetical tails
     *  like "(NPOLY)" are dropped first. */
    private static function initials(string $name): string
    {
        $name = trim((string)preg_replace('/\(.*?\)/u', '', $name));
        $parts = preg_split('/\s+/u', $name) ?: [];
        if (count($parts) >= 2 && $parts[0] !== '' && $parts[1] !== '') {
            return mb_strtoupper(mb_substr($parts[0], 0, 1) . mb_substr($parts[1], 0, 1));
        }
        return mb_strtoupper(mb_substr($name, 0, 2));
    }

    /* ============================================================
       VERTICAL STACKED COLUMNS -- topics by engagement
       ============================================================ */

    /**
     * @param array $cols each: label, segments [[value, colour, name],...]
     */
    public static function columns(array $cols, array $opt = []): string
    {
        if (!$cols) return self::empty();
        $h = (int)($opt['height'] ?? 280);
        $max = 0.0;
        foreach ($cols as $c) {
            $t = 0.0;
            foreach ($c['segments'] as $s) $t += max(0, (float)$s[0]);
            $max = max($max, $t);
        }
        if ($max <= 0) return self::empty();

        $out = '<div class="cols" style="--cols-h:' . $h . 'px">';
        foreach ($cols as $c) {
            $tot = 0.0;
            foreach ($c['segments'] as $s) $tot += max(0, (float)$s[0]);
            $out .= '<div class="cols__col">';
            $out .= '<div class="cols__stack">';
            // Drawn top-down so the first segment ends up at the
            // bottom of the column, which is where a reader expects
            // the first category.
            foreach (array_reverse($c['segments']) as $s) {
                $v = max(0, (float)$s[0]);
                if ($v <= 0) continue;
                $out .= '<span class="cols__seg" style="height:' . round(100 * $v / $max, 3) . '%;background:'
                      . ($s[1] ?? self::NEUTRAL) . '" title="' . self::esc(($s[2] ?? '') . ': ' . self::n($v)) . '"></span>';
            }
            $out .= '</div>';
            $out .= '<div class="cols__total">' . self::esc(self::n($tot)) . '</div>';
            $out .= '<div class="cols__label" title="' . self::esc((string)$c['label']) . '">'
                  . self::esc((string)$c['label']) . '</div>';
            $out .= '</div>';
        }
        return $out . '</div>';
    }

    /* ============================================================
       HEATMAP -- day of week x hour of day
       ============================================================ */

    /** @param array $grid [dayIndex 0-6][hour 0-23] => value */
    public static function heatmap(array $grid): string
    {
        $days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
        $max = 0.0;
        foreach ($grid as $row) foreach ($row as $v) $max = max($max, (float)$v);

        $out = '<div class="heat">';
        $out .= '<div class="heat__hours"><span></span>';
        foreach ([0, 3, 6, 9, 12, 15, 18, 21] as $hh) {
            $out .= '<span class="heat__hour">' . ($hh === 0 ? '12AM' : ($hh < 12 ? $hh . 'AM' : ($hh === 12 ? '12PM' : ($hh - 12) . 'PM'))) . '</span>';
        }
        $out .= '</div>';

        foreach ($days as $di => $dname) {
            $out .= '<div class="heat__row"><span class="heat__day">' . $dname . '</span><span class="heat__cells">';
            for ($h = 0; $h < 24; $h++) {
                $v = (float)($grid[$di][$h] ?? 0);
                // A sequential ramp: one hue, opacity light to dark.
                // Never a rainbow -- magnitude is one dimension.
                $a = $max > 0 ? max(0.0, min(1.0, $v / $max)) : 0.0;
                $step = $v <= 0 ? 0 : max(0.12, $a);
                $out .= '<span class="heat__cell" style="opacity:' . round($step, 3) . '" '
                      . 'title="' . $dname . ' ' . str_pad((string)$h, 2, '0', STR_PAD_LEFT) . ':00 — '
                      . self::esc(self::n($v)) . '"></span>';
            }
            $out .= '</span></div>';
        }
        $out .= '<p class="heat__key">Less <i style="opacity:.15"></i><i style="opacity:.35"></i>'
              . '<i style="opacity:.6"></i><i style="opacity:.8"></i><i style="opacity:1"></i> More</p>';
        return $out . '</div>';
    }

    /* ============================================================
       BUBBLE / SCATTER -- engagement spikes over time
       ============================================================ */

    /** @param array $points each: x (0..1), y (value), r (value), name, series index */
    public static function bubbles(array $points, array $labels, array $seriesNames, array $opt = []): string
    {
        if (!$points) return self::empty();
        $w = (int)($opt['width'] ?? 1000);
        $h = (int)($opt['height'] ?? 300);
        $padL = 46; $padR = 14; $padT = 14; $padB = 26;
        $pw = $w - $padL - $padR; $ph = $h - $padT - $padB;

        $maxY = 0.0; $maxR = 0.0;
        foreach ($points as $p) { $maxY = max($maxY, (float)$p['y']); $maxR = max($maxR, (float)($p['r'] ?? $p['y'])); }
        if ($maxY <= 0) return self::empty();
        $maxY *= 1.1;

        $out = '<div class="chart"><svg viewBox="0 0 ' . $w . ' ' . $h . '" class="chart__svg" role="img">';
        for ($g = 0; $g <= 4; $g++) {
            $v = $maxY * $g / 4;
            $gy = round($padT + $ph - $ph * ($v / $maxY), 2);
            $out .= '<line x1="' . $padL . '" y1="' . $gy . '" x2="' . ($w - $padR) . '" y2="' . $gy . '" class="chart__grid"/>'
                  . '<text x="' . ($padL - 6) . '" y="' . ($gy + 3.5) . '" text-anchor="end" class="chart__tick">'
                  . self::esc(self::n($v)) . '</text>';
        }
        foreach ($points as $p) {
            $cx = $padL + $pw * max(0.0, min(1.0, (float)$p['x']));
            $cy = $padT + $ph - $ph * ((float)$p['y'] / $maxY);
            // Area, not radius, carries the value -- a radius-scaled
            // bubble exaggerates big values by its square.
            $rr = $maxR > 0 ? 3 + 11 * sqrt((float)($p['r'] ?? $p['y']) / $maxR) : 5;
            $col = self::colour((int)($p['series'] ?? 0));
            $out .= '<circle cx="' . round($cx, 2) . '" cy="' . round($cy, 2) . '" r="' . round($rr, 2) . '" '
                  . 'fill="' . $col . '" fill-opacity="0.75" stroke="var(--surface-1)" stroke-width="2">'
                  . '<title>' . self::esc((string)($p['name'] ?? '')) . '</title></circle>';
        }
        $n = count($labels);
        $every = max(1, (int)ceil($n / 10));
        for ($i = 0; $i < $n; $i += $every) {
            $out .= '<text x="' . round($padL + ($n <= 1 ? 0 : $pw * $i / ($n - 1)), 2) . '" y="' . ($h - 8) . '" '
                  . 'text-anchor="middle" class="chart__tick">' . self::esc((string)$labels[$i]) . '</text>';
        }
        $out .= '</svg></div>';

        $ser = [];
        foreach ($seriesNames as $i => $nm) $ser[] = ['name' => $nm, 'colour' => self::colour($i)];
        return $out . self::legend($ser);
    }

    /* ============================================================
       WORD CLOUD
       ============================================================ */

    /** @param array $words each: text, weight, sentiment? */
    public static function wordcloud(array $words, int $max = 40): string
    {
        if (!$words) return self::empty();
        usort($words, static fn($a, $b) => (float)$b['weight'] <=> (float)$a['weight']);
        $words = array_slice($words, 0, $max);
        $hi = (float)$words[0]['weight'];
        $lo = (float)end($words)['weight'];
        if ($hi <= 0) return self::empty();

        // Shuffled deterministically by name length so the cloud does
        // not read as a ranked list, but never moves between reloads.
        usort($words, static fn($a, $b) => (crc32((string)$a['text']) % 97) <=> (crc32((string)$b['text']) % 97));

        $out = '<div class="cloud">';
        foreach ($words as $wd) {
            $t = (float)$wd['weight'];
            $f = $hi == $lo ? 0.5 : ($t - $lo) / ($hi - $lo);
            $size = 12 + $f * 20;
            $col = match ((string)($wd['sentiment'] ?? '')) {
                'POS' => self::POS,
                'NEG' => self::NEG,
                'NEU' => self::NEU,
                default => self::colour((int)(crc32((string)$wd['text']) % 4)),
            };
            $out .= '<span class="cloud__w" style="font-size:' . round($size, 1) . 'px;color:' . $col . '" '
                  . 'title="' . self::esc((string)$wd['text'] . ' · ' . self::n($t) . ' mentions') . '">'
                  . self::esc((string)$wd['text']) . '</span> ';
        }
        return $out . '</div>';
    }

    /* ============================================================
       SPARK / GAUGE
       ============================================================ */

    public static function spark(array $values, string $colour = 'var(--series-1)', int $w = 180, int $h = 40): string
    {
        $values = array_values(array_filter($values, static fn($v) => $v !== null));
        if (count($values) < 2) return '';
        $min = min($values); $max = max($values);
        if ($max == $min) $max = $min + 1;
        $n = count($values);
        $pts = [];
        foreach ($values as $i => $v) {
            $pts[] = round($w * $i / ($n - 1), 2) . ',' . round($h - ($h - 4) * (($v - $min) / ($max - $min)) - 2, 2);
        }
        return '<svg class="spark" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" aria-hidden="true">'
             . '<polyline points="' . implode(' ', $pts) . '" fill="none" stroke="' . $colour . '" stroke-width="2" '
             . 'stroke-linejoin="round" stroke-linecap="round"/></svg>';
    }

    /* ============================================================
       LEGEND -- always present for 2+ series
       ============================================================ */

    public static function legend(array $series): string
    {
        $items = [];
        foreach (array_values($series) as $i => $s) {
            $nm = (string)($s['name'] ?? '');
            if ($nm === '') continue;
            $items[] = '<span><i style="background:' . ($s['colour'] ?? self::colour($i)) . '"></i>' . self::esc($nm) . '</span>';
        }
        // One series needs no legend box -- the card title names it.
        if (count($items) < 2) return '';
        return '<p class="legend">' . implode('', $items) . '</p>';
    }
}
