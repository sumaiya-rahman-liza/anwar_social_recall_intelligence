<?php
declare(strict_types=1);

/**
 * Compatibility shim.
 *
 * The first screens (Channels, Setup, Share of voice, Brand) were
 * written against a simpler top-bar layout. The sidebar shell replaced
 * it. Rather than rewrite four working pages — and risk breaking the
 * Channels screen, which is the one that actually gets used — this maps
 * the old helper names onto the new ones.
 *
 * `require_once` in both files, so a page that includes layout.php and
 * one that includes shell.php can live side by side without a
 * redeclare. e(), num(), pct(), ago() and notice() come from shell.php
 * and are NOT redefined here.
 *
 * New screens should include shell.php directly.
 */

require_once __DIR__ . '/shell.php';

function layout_head(string $title, string $active = ''): void
{
    $crumbs = [];
    foreach (SL_NAV as $group => $items) {
        foreach ($items as [$href, , ]) {
            if ($href === $active && $group !== '') { $crumbs = [$group]; break 2; }
        }
    }
    shell_head($title, $active, $crumbs);
}

function layout_foot(): void { shell_foot(); }

/** Old tile() -> new kpi(). Tone becomes a chip the reader can see. */
function tile(string $label, string $value, string $note = '', string $tone = ''): void
{
    $chip = match ($tone) {
        'good'    => '<span class="chip chip--up">ok</span>',
        'warning' => '<span class="chip chip--flat">check</span>',
        'bad'     => '<span class="chip chip--down">action</span>',
        default   => '',
    };
    kpi($label, $value, $chip, $note);
}

/** Old barchart() -> Chart::rankBars(). */
function barchart(array $rows, string $valueFormat = 'num', string $empty = 'Nothing to show yet.'): void
{
    echo Chart::rankBars(array_map(static fn($r) => [
        'label'  => $r['name'] ?? '',
        'value'  => $r['value'] ?? null,
        'is_own' => !empty($r['is_own']),
        'sub'    => $r['sub'] ?? '',
        'href'   => $r['href'] ?? '',
    ], $rows), ['format' => $valueFormat, 'empty' => $empty]);
}

/** Where a figure came from. */
function sourceBadge(string $source): string
{
    return provenance(match ($source) {
        'OWN_INSIGHTS' => 'MEASURED',
        'API'          => 'PUBLIC',
        'MANUAL', 'IMPORT' => 'MANUAL',
        'MODELLED'     => 'ESTIMATED',
        default        => $source,
    });
}

/** How well we can see a channel. */
function accessBadge(string $access): string
{
    [$cls, $label, $why] = match ($access) {
        'OWNED'      => ['pos',  'Ours',        'We hold a token. Full figures including true reach.'],
        'PUBLIC_API' => ['neu',  'Public API',  'An official API answers about this account without its owner\'s permission.'],
        'MANUAL'     => ['warn', 'By hand',     'No API will report on this account. Figures are entered monthly.'],
        'UNRESOLVED' => ['',     'Not tracked', 'No account on file yet. Nothing is being collected.'],
        default      => ['',     $access,       ''],
    };
    return '<span class="pill pill--' . $cls . '" title="' . e($why) . '">' . e($label) . '</span>';
}
