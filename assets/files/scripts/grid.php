#!/usr/bin/env php
<?php
/**
 * grid.php
 * Adds pasted daily-game results to the site's game logs: Wordle (wordle.html),
 * Disconnections (connections.html) and Anything Grid (anythinggrid.html).
 * It reads the paste, writes an entry per result (newest first, in puzzle
 * order, whatever order they were pasted in), refreshes each page's updated
 * date and its sitemap.xml lastmod, runs the site build, commits, then ships
 * (see ship.php).
 *
 * Usage:
 *   php assets/files/scripts/grid.php [paste.txt]
 *   php assets/files/scripts/grid.php --stats-only
 *
 * With no file it reads stdin: paste the results, then press Ctrl-D.
 *
 * Options:
 *   --stats-only     Take no paste: just bring the Wordle figures on statistics.html
 *                    up to date from wordle.html, then build, commit and ship.
 *   --dry-run        Parse the paste and show what would be added; change nothing.
 *   --no-commit      Write the pages and run the build, then stop.
 *   --no-ship        Commit, but don't push or deploy.
 *   --no-deploy      Commit and push, but don't upload to the server.
 *   --date=YYYY-MM-DD
 *                    Use this date instead of the one worked out from the puzzle
 *                    number. Only allowed when the paste holds a single result.
 *   -m "message"     Use this commit message instead of the generated one.
 *
 * What it understands (anything else in the paste, such as Discord embed
 * blurbs, "disconnections.app", "This message has been deleted" and
 * "See my grid here:" links, is ignored):
 *   Wordle 1,987 4/6                    then 1-6 rows of five 🟩🟨⬛⬜ (X/6 has six)
 *   Disconnections #1349 2/4            then rows of four 🟨🟩🟦🟪, then an
 *                                       optional "⚫⚫⚫⚫ · 2:26 · 80 pts" line
 *   Anything Grid #295: Thanksgiving    then "Score: 340 ✓", then three rows
 *                                       of three emoji
 * A result whose header is there but whose grid is malformed stops everything
 * before anything is written.
 *
 * Dates come from the puzzle number: one Wordle a day, a Disconnections puzzle
 * on the same date as Wordle #(N + 638), one Anything Grid a day (anchors below).
 * A puzzle number already on its page is skipped with a notice.
 *
 * Statistics: after the entries are in, the Wordle section of statistics.html
 * (games logged, solved and its %, missed, average guesses when solved, best
 * game, most common result, and the date range) is recomputed from the whole of
 * wordle.html, never incrementally, so it corrects itself. If any figure changed,
 * statistics.html's updated date and its sitemap.xml lastmod move too. If the
 * page lacks the expected markers the run warns and carries on without it.
 *
 * Only this run's changes are committed: the pages it edited, statistics.html,
 * sitemap.xml and the files the build changed. A page, statistics.html or
 * sitemap.xml with uncommitted changes is refused up front, and anything that
 * was already dirty before the run is never staged.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/time-lib.php';

// Fallback "today" (below) is then the machine's local date, not PHP's default UTC.
use_local_timezone();

const SITE_URL = 'https://zacharykai.net';
const SNAPSHOT_EXTENSIONS = ['html', 'xml'];
const SKIP_DIRS = ['.git', 'vendor', 'node_modules'];

// Date anchors. Wordle #1886 and Anything Grid #208 each fall on one date, and
// every other number is that many days away. Disconnections #N is played on the
// same date as Wordle #(N + DISCONNECTIONS_OFFSET).
const WORDLE_ANCHOR_NUMBER = 1886;
const WORDLE_ANCHOR_DATE = '2026-08-18';
const DISCONNECTIONS_OFFSET = 638;
const GRID_ANCHOR_NUMBER = 208;
const GRID_ANCHOR_DATE = '2026-08-31';

// game key => [label, page, sitemap url, entry heading used in comments]
const GAMES = [
    'wordle' => ['Wordle', 'wordle.html', SITE_URL . '/wordle'],
    'disconnections' => ['Disconnections', 'connections.html', SITE_URL . '/connections'],
    'grid' => ['Anything Grid', 'anythinggrid.html', SITE_URL . '/anythinggrid'],
];

const STATS_PAGE = 'statistics.html';
const STATS_URL = SITE_URL . '/statistics';

$siteDir = dirname(__DIR__, 3);

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function say(string $msg = ''): void {
    echo $msg . PHP_EOL;
}

function fail(string $msg): never {
    fwrite(STDERR, PHP_EOL . 'Error: ' . $msg . PHP_EOL);
    exit(1);
}

function run(string $cmd, ?array &$output = null): int {
    $output = [];
    exec($cmd . ' 2>&1', $output, $code);
    return $code;
}

function git(string $args, ?array &$output = null): int {
    global $siteDir;
    return run('git -C ' . escapeshellarg($siteDir) . ' ' . $args, $output);
}

function esc(string $s): string {
    return htmlspecialchars($s, ENT_NOQUOTES | ENT_HTML5, 'UTF-8', false);
}

function human_date(string $ymd): string {
    return (new DateTimeImmutable($ymd, new DateTimeZone('UTC')))->format('j M Y');
}

function shift_date(string $ymd, int $days): string {
    return (new DateTimeImmutable($ymd, new DateTimeZone('UTC')))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

function wordle_date(int $number): string {
    return shift_date(WORDLE_ANCHOR_DATE, $number - WORDLE_ANCHOR_NUMBER);
}

function trim_line(string $line): string {
    return preg_replace('/^[\s\x{00A0}\x{200B}\x{FEFF}]+|[\s\x{00A0}\x{200B}\x{FEFF}]+$/u', '', $line) ?? $line;
}

/** Splits text into graphemes (an emoji plus any variation selector or joiner is one). */
function graphemes(string $s): array {
    preg_match_all('/\X/u', $s, $m);
    return $m[0];
}

// ---------------------------------------------------------------------------
// Arguments
// ---------------------------------------------------------------------------

$opts = ['stats-only' => false, 'dry-run' => false, 'no-commit' => false, 'no-ship' => false, 'no-deploy' => false, 'date' => null, 'message' => null];
$pasteArg = null;
for ($i = 1; $i < count($argv); $i++) {
    $arg = $argv[$i];
    if ($arg === '-m') {
        $opts['message'] = $argv[++$i] ?? fail('-m needs a message.');
    } elseif (str_starts_with($arg, '--date=')) {
        $opts['date'] = substr($arg, 7);
    } elseif (in_array($arg, ['--stats-only', '--dry-run', '--no-commit', '--no-ship', '--no-deploy'], true)) {
        $opts[substr($arg, 2)] = true;
    } elseif (str_starts_with($arg, '-')) {
        fail("Unknown option: $arg");
    } elseif ($pasteArg === null) {
        $pasteArg = $arg;
    } else {
        fail("Only one paste file at a time. Usage: grid [paste.txt] [--stats-only] [--dry-run] [--no-commit] [--no-ship] [--no-deploy] [--date=YYYY-MM-DD] [-m \"message\"]");
    }
}
if ($opts['stats-only'] && ($pasteArg !== null || $opts['date'] !== null)) {
    fail('--stats-only takes no paste file and no --date.');
}
if ($opts['date'] !== null) {
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $opts['date']);
    if ($d === false || $d->format('Y-m-d') !== $opts['date']) {
        fail("--date must be a real date as YYYY-MM-DD: '{$opts['date']}'");
    }
}

// ---------------------------------------------------------------------------
// Read the paste
// ---------------------------------------------------------------------------

if ($opts['stats-only']) {
    $paste = '';
} elseif ($pasteArg !== null) {
    if (!is_file($pasteArg)) {
        fail("Paste file not found: $pasteArg");
    }
    $paste = (string) file_get_contents($pasteArg);
} else {
    if (stream_isatty(STDIN)) {
        fwrite(STDERR, 'Paste your results, then press Ctrl-D.' . PHP_EOL);
    }
    $paste = (string) stream_get_contents(STDIN);
}
$lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $paste));

// ---------------------------------------------------------------------------
// Parse
// ---------------------------------------------------------------------------

/** A row of Wordle or Disconnections squares, with variation selectors dropped; null if it isn't one. */
function square_row(string $line, string $allowed): ?array {
    $line = str_replace("\u{FE0F}", '', trim_line($line));
    if ($line === '') {
        return null;
    }
    $cells = graphemes($line);
    foreach ($cells as $cell) {
        if (!str_contains($allowed, $cell)) {
            return null;
        }
    }
    return $cells;
}

/** A row of Anything Grid emoji: three graphemes, none a letter, digit, space or punctuation. */
function grid_row(string $line): ?string {
    $line = trim_line($line);
    $cells = graphemes($line);
    if (count($cells) !== 3) {
        return null;
    }
    foreach ($cells as $cell) {
        if (preg_match('/^[\p{L}\p{N}\p{Z}\p{P}\p{C}]/u', $cell)) {
            return null;
        }
    }
    return $line;
}

$entries = [];   // list of entries, in paste order
$errors = [];
$count = count($lines);
for ($n = 0; $n < $count; $n++) {
    $line = trim_line($lines[$n]);
    $at = 'line ' . ($n + 1);

    if (preg_match('/^Wordle\s+[\d,]+/u', $line)) {
        if (!preg_match('/^Wordle\s+(\d{1,3}(?:,\d{3})*|\d+)\s+([1-6X])\/6\*?$/u', $line, $m)) {
            $errors[] = "$at: malformed Wordle header: '$line'";
            continue;
        }
        $number = (int) str_replace(',', '', $m[1]);
        $score = $m[2];
        $j = $n + 1;
        while ($j < $count && trim_line($lines[$j]) === '') {
            $j++;
        }
        $rows = [];
        $bad = false;
        while ($j < $count && ($cells = square_row($lines[$j], '🟩🟨⬛⬜')) !== null) {
            if (count($cells) !== 5) {
                $errors[] = 'line ' . ($j + 1) . ": Wordle #$number has a row of " . count($cells) . ' squares, not 5.';
                $bad = true;
            }
            $rows[] = implode('', $cells);
            $j++;
        }
        $want = $score === 'X' ? 6 : (int) $score;
        if (!$bad && count($rows) !== $want) {
            $errors[] = "$at: Wordle #$number says $score/6 but has " . count($rows) . ' rows (expected ' . $want . ').';
            $bad = true;
        }
        if (!$bad) {
            $entries[] = ['game' => 'wordle', 'number' => $number, 'score' => $score, 'rows' => $rows];
        }
        $n = $j - 1;
    } elseif (preg_match('/^Disconnections\s+#\d+/u', $line)) {
        if (!preg_match('/^Disconnections\s+#(\d+)\s+([0-4])\/4$/u', $line, $m)) {
            $errors[] = "$at: malformed Disconnections header: '$line'";
            continue;
        }
        $number = (int) $m[1];
        $score = (int) $m[2];
        $j = $n + 1;
        while ($j < $count && trim_line($lines[$j]) === '') {
            $j++;
        }
        $rows = [];
        $bad = false;
        while ($j < $count && ($cells = square_row($lines[$j], '🟨🟩🟦🟪')) !== null) {
            if (count($cells) !== 4) {
                $errors[] = 'line ' . ($j + 1) . ": Disconnections #$number has a row of " . count($cells) . ' squares, not 4.';
                $bad = true;
            }
            $rows[] = implode('', $cells);
            $j++;
        }
        if (!$bad && (count($rows) < 1 || count($rows) < $score)) {
            $errors[] = "$at: Disconnections #$number says $score/4 but has " . count($rows) . ' rows.';
            $bad = true;
        }
        $time = null;
        $points = null;
        if ($j < $count && preg_match('/(\d+(?::\d{2}){1,2})\s*·\s*(\d[\d,]*)\s*pts?\b/u', trim_line($lines[$j]), $sm)) {
            $time = $sm[1];
            $points = (int) str_replace(',', '', $sm[2]);
            $j++;
        }
        if (!$bad) {
            $entries[] = ['game' => 'disconnections', 'number' => $number, 'score' => $score, 'rows' => $rows, 'time' => $time, 'points' => $points];
        }
        $n = $j - 1;
    } elseif (preg_match('/^Anything Grid\s+#\d+/u', $line)) {
        if (!preg_match('/^Anything Grid\s+#(\d+):\s*(\S.*)$/u', $line, $m)) {
            $errors[] = "$at: malformed Anything Grid header: '$line'";
            continue;
        }
        $number = (int) $m[1];
        $title = $m[2];
        $j = $n + 1;
        while ($j < $count && trim_line($lines[$j]) === '') {
            $j++;
        }
        if ($j >= $count || !preg_match('/^Score:\s*(\d[\d,]*)\s*(.*)$/u', trim_line($lines[$j]), $sm)) {
            $errors[] = "$at: Anything Grid #$number has no 'Score:' line after its header.";
            continue;
        }
        $score = $sm[1];
        $mark = trim_line($sm[2]);
        $j++;
        while ($j < $count && trim_line($lines[$j]) === '') {
            $j++;
        }
        $rows = [];
        for ($r = 0; $r < 3; $r++) {
            $row = $j < $count ? grid_row($lines[$j]) : null;
            if ($row === null) {
                $errors[] = 'line ' . ($j + 1) . ": Anything Grid #$number needs 3 rows of 3 emoji; row " . ($r + 1) . ' is malformed.';
                break;
            }
            $rows[] = $row;
            $j++;
        }
        if (count($rows) === 3) {
            $entries[] = ['game' => 'grid', 'number' => $number, 'title' => $title, 'score' => $score, 'mark' => $mark, 'rows' => $rows];
        }
        $n = $j - 1;
    }
}

if ($errors) {
    fail("The paste has malformed results; nothing was written:\n  - " . implode("\n  - ", $errors));
}
if (!$entries && !$opts['stats-only']) {
    fail('No Wordle, Disconnections or Anything Grid results found in the paste.');
}

// Same puzzle pasted twice: keep the first.
$seen = [];
$unique = [];
foreach ($entries as $e) {
    $key = $e['game'] . '#' . $e['number'];
    if (isset($seen[$key])) {
        say('Notice: ' . GAMES[$e['game']][0] . " #{$e['number']} appears more than once in the paste; using the first.");
        continue;
    }
    $seen[$key] = true;
    $unique[] = $e;
}
$entries = $unique;

if ($opts['date'] !== null && count($entries) !== 1) {
    fail('--date only works when the paste holds exactly one result (found ' . count($entries) . ').');
}

foreach ($entries as &$e) {
    $e['date'] = $opts['date'] ?? match ($e['game']) {
        'wordle' => wordle_date($e['number']),
        'disconnections' => wordle_date($e['number'] + DISCONNECTIONS_OFFSET),
        'grid' => shift_date(GRID_ANCHOR_DATE, $e['number'] - GRID_ANCHOR_NUMBER),
    };
}
unset($e);

// ---------------------------------------------------------------------------
// Entry markup
// ---------------------------------------------------------------------------

/** The article's inner lines (without the article tags or any indentation). */
function entry_lines(array $e): array {
    $human = human_date($e['date']);
    $guesses = '<p class="guesses e-content">' . implode('<br>', $e['rows']) . '</p>';
    $time = '<time class="dt-published" datetime="' . $e['date'] . '" hidden>' . $human . '</time>';
    switch ($e['game']) {
        case 'wordle':
            return [
                "<!-- Wordle #{$e['number']} | $human -->",
                "<p><strong class=\"p-name\">Wordle #{$e['number']}</strong></p>",
                "<p><strong>Attempts</strong>: {$e['score']}/6</p>",
                $guesses,
                $time,
            ];
        case 'disconnections':
            $stats = "<strong>Solved</strong>: {$e['score']}/4";
            if ($e['time'] !== null) {
                $stats .= " | <strong>Time</strong>: {$e['time']} | <strong>Points</strong>: {$e['points']}";
            }
            return [
                "<!-- Disconnections #{$e['number']} | $human -->",
                "<p><strong class=\"p-name\">Disconnections #{$e['number']}</strong></p>",
                "<p>$stats</p>",
                $guesses,
                $time,
            ];
        default:
            $title = preg_replace("/(?<=\\p{L})'(?=\\p{L})/u", '’', $e['title']);
            return [
                "<!-- Anything Grid #{$e['number']} | $human -->",
                '<p><strong class="p-name">Anything Grid #' . $e['number'] . ': ' . esc($title) . '</strong></p>',
                '<p><strong>Score</strong>: ' . $e['score'] . ($e['mark'] !== '' ? ' ' . esc($e['mark']) : '') . '</p>',
                $guesses,
                $time,
            ];
    }
}

// ---------------------------------------------------------------------------
// Pages
// ---------------------------------------------------------------------------

/**
 * Finds the h-feed list in a page. Returns [section open offset, section close
 * offset, section indent, [article => offset, length, indent, number, date]...].
 */
function parse_feed(string $html, string $page): array {
    if (!preg_match('/^([ \t]*)<section class="wordle-grid h-feed">[ \t]*\n/m', $html, $m, PREG_OFFSET_CAPTURE)) {
        fail("$page has no <section class=\"wordle-grid h-feed\"> list.");
    }
    $sectionIndent = $m[1][0];
    $inner = $m[0][1] + strlen($m[0][0]);
    $close = strpos($html, '</section>', $inner);
    if ($close === false) {
        fail("$page: the h-feed section never closes.");
    }
    $articles = [];
    $body = substr($html, $inner, $close - $inner);
    if (preg_match_all('/^([ \t]*)<article class="h-entry">\n.*?\n\1<\/article>/ms', $body, $am, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
        foreach ($am as $a) {
            $text = $a[0][0];
            $articles[] = [
                'offset' => $inner + $a[0][1],
                'length' => strlen($text),
                'indent' => $a[1][0],
                'number' => preg_match('/<!-- [A-Za-z ]+ #(\d+)\b/', $text, $nm) ? (int) $nm[1] : null,
                'date' => preg_match('/class="dt-published" datetime="(\d{4}-\d{2}-\d{2})/', $text, $dm) ? $dm[1] : null,
            ];
        }
    }
    return [$inner, $close, $sectionIndent, $articles];
}

function puzzle_numbers(string $html, string $page): array {
    $numbers = [];
    foreach (parse_feed($html, $page)[3] as $a) {
        if ($a['number'] !== null) {
            $numbers[$a['number']] = true;
        }
    }
    return $numbers;
}

/** Inserts one entry in its place: newest first, by puzzle number (by date next to an unnumbered entry). */
function insert_entry(string $html, string $page, array $e): string {
    [$inner, $close, $sectionIndent, $articles] = parse_feed($html, $page);

    if ($articles) {
        $indent = $articles[0]['indent'];
        // What sits between the list's name line and its first entry: a blank line or not.
        $before = substr($html, $inner, $articles[0]['offset'] - $inner);
        $sep = preg_match('/<\/p>(\n\n?)[ \t]*\z/', $before, $sm) ? $sm[1] : "\n\n";
    } else {
        $indent = $sectionIndent . '    ';
        $sep = "\n\n";
    }
    $block = $indent . "<article class=\"h-entry\">\n";
    foreach (entry_lines($e) as $l) {
        $block .= $indent . '    ' . $l . "\n";
    }
    $block .= $indent . '</article>';

    foreach ($articles as $a) {
        $older = $a['number'] !== null
            ? $a['number'] < $e['number']
            : ($a['date'] !== null && $a['date'] < $e['date']);
        if ($older) {
            return substr($html, 0, $a['offset']) . $block . $sep . substr($html, $a['offset']);
        }
    }
    if ($articles) {
        $last = end($articles);
        $at = $last['offset'] + $last['length'];
        return substr($html, 0, $at) . $sep . $block . substr($html, $at);
    }
    // Empty list: after the hidden name line.
    $body = substr($html, $inner, $close - $inner);
    if (!preg_match('/<p class="p-name" hidden>[^<]*<\/p>/', $body, $pm, PREG_OFFSET_CAPTURE)) {
        fail("$page: couldn't find the h-feed's name line.");
    }
    $at = $inner + $pm[0][1] + strlen($pm[0][0]);
    return substr($html, 0, $at) . $sep . $block . substr($html, $at);
}

/** Sets a page's last-modified meta tag and its dt-modified time to $ymd. */
function stamp_modified(string $html, string $page, string $ymd): string {
    $human = human_date($ymd);
    $html = preg_replace('/(<meta name="last-modified" content=")[^"]*(")/', '${1}' . $ymd . '${2}', $html, 1, $n1);
    $html = preg_replace('/(<time class="dt-modified" datetime=")[^"]*(">)[^<]*(<\/time>)/', '${1}' . $ymd . '${2}' . $human . '${3}', $html, 1, $n2);
    if ($n1 !== 1 || $n2 !== 1) {
        fail("$page: couldn't find its last-modified meta tag and dt-modified time.");
    }
    return $html;
}

/** Sets the <lastmod> of the sitemap entry for $url. */
function stamp_sitemap(string $xml, string $url, string $ymd): string {
    $loc = strpos($xml, '<loc>' . $url . '</loc>');
    $end = $loc === false ? false : strpos($xml, '</url>', $loc);
    if ($loc === false || $end === false) {
        fail("sitemap.xml has no entry for $url.");
    }
    $start = strrpos(substr($xml, 0, $loc), '<url>');
    $block = substr($xml, $start, $end - $start);
    $new = preg_replace('/<lastmod>[^<]*<\/lastmod>/', '<lastmod>' . $ymd . '</lastmod>', $block, 1, $n);
    if ($n !== 1) {
        fail("sitemap.xml: the entry for $url has no <lastmod>.");
    }
    return substr($xml, 0, $start) . $new . substr($xml, $end);
}

/** Every Wordle entry on the page as [number, score ('1'-'6' or 'X'), date]. */
function wordle_results(string $html): array {
    $results = [];
    foreach (parse_feed($html, 'wordle.html')[3] as $a) {
        $text = substr($html, $a['offset'], $a['length']);
        if (preg_match('/<strong>Attempts<\/strong>: ([1-6X])\/6/', $text, $sm) && $a['date'] !== null) {
            $results[] = ['number' => $a['number'], 'score' => $sm[1], 'date' => $a['date']];
        }
    }
    return $results;
}

/** The figures shown in statistics.html's Wordle section, worked out from the page's entries. */
function wordle_stats(array $results): ?array {
    if (!$results) {
        return null;
    }
    $tally = ['1' => 0, '2' => 0, '3' => 0, '4' => 0, '5' => 0, '6' => 0, 'X' => 0];
    $dates = [];
    foreach ($results as $r) {
        $tally[$r['score']]++;
        $dates[] = $r['date'];
    }
    sort($dates);
    $games = count($results);
    $missed = $tally['X'];
    $solved = $games - $missed;
    $total = 0;
    foreach (range(1, 6) as $g) {
        $total += $g * $tally[(string) $g];
    }
    $best = null;
    foreach (range(1, 6) as $g) {
        if ($tally[(string) $g] > 0) {
            $best = $g;
            break;
        }
    }
    // Most common result; a tie goes to the fewer guesses (X last).
    $common = null;
    foreach ($tally as $score => $n) {
        if ($n > 0 && ($common === null || $n > $tally[$common])) {
            $common = (string) $score;
        }
    }
    $first = $dates[0];
    $last = end($dates);
    $sameYear = substr($first, 0, 4) === substr($last, 0, 4);
    $from = $sameYear ? (new DateTimeImmutable($first))->format('j M') : human_date($first);
    return [
        'games' => (string) $games,
        'solved' => $solved . ' (' . (int) round($solved / $games * 100) . '%)',
        'missed' => (string) $missed,
        'average' => $solved > 0 ? number_format($total / $solved, 1, '.', '') : 'n/a',
        'best' => $best !== null ? "$best/6" : 'n/a',
        'common' => $common . '/6 (' . $tally[$common] . ' ' . ($tally[$common] === 1 ? 'time' : 'times') . ')',
        'range' => $games . ' ' . ($games === 1 ? 'game' : 'games') . ' recorded between ' . $from . ' and ' . human_date($last),
    ];
}

/**
 * Rewrites the Wordle figures in statistics.html, touching nothing else.
 * Returns [new html, ['label' => [old, new]...], warning or null]. On a missing
 * marker the html comes back unchanged with a warning.
 */
function update_statistics(string $html, ?array $stats): array {
    if ($stats === null) {
        return [$html, [], 'wordle.html has no entries to work from.'];
    }
    if (!preg_match('/<!-- Wordle Section -->.*?(?=\n[ \t]*<!-- |\z)/s', $html, $sec, PREG_OFFSET_CAPTURE)) {
        return [$html, [], "no '<!-- Wordle Section -->' marker."];
    }
    $section = $sec[0][0];
    $changes = [];
    $labels = [
        'games' => 'Games Logged',
        'solved' => 'Solved',
        'missed' => 'Missed',
        'average' => 'Average Guesses (When Solved)',
        'best' => 'Best Game',
        'common' => 'Most Common Result',
    ];
    foreach ($labels as $key => $label) {
        $pattern = '/(<li><strong>' . preg_quote($label, '/') . '<\/strong>: )([^<]*)(<\/li>)/';
        if (!preg_match($pattern, $section, $m)) {
            return [$html, [], "no '$label' line in the Wordle section."];
        }
        if ($m[2] !== $stats[$key]) {
            $changes[$label] = [$m[2], $stats[$key]];
            $section = preg_replace($pattern, '${1}' . str_replace('$', '\$', $stats[$key]) . '${3}', $section, 1);
        }
    }
    $pattern = '/(<p>A summary of my <a href="\/wordle">Wordle log<\/a> so far — )([^<]*?)(\.<\/p>)/u';
    if (!preg_match($pattern, $section, $m)) {
        return [$html, [], 'no summary sentence in the Wordle section.'];
    }
    if ($m[2] !== $stats['range']) {
        $changes['Summary'] = [$m[2], $stats['range']];
        $section = preg_replace($pattern, '${1}' . $stats['range'] . '${3}', $section, 1);
    }
    return [substr($html, 0, $sec[0][1]) . $section . substr($html, $sec[0][1] + strlen($sec[0][0])), $changes, null];
}

function show_stat_changes(array $changes): void {
    foreach ($changes as $label => [$old, $new]) {
        say(sprintf('  %-32s %s -> %s', $label, $old, $new));
    }
}

// Which results are new?
// "Today" is the machine's local date, asked of the shell first (the date() fallback is local too, via time-lib.php).
$localDate = trim((string) shell_exec('date +%Y-%m-%d 2>/dev/null'));
$today = preg_match('/^\d{4}-\d{2}-\d{2}$/', $localDate) ? $localDate : date('Y-m-d');
$pages = [];   // game => html
$existing = [];
foreach (GAMES as $key => [$label, $page]) {
    if (!array_filter($entries, fn($e) => $e['game'] === $key)) {
        continue;
    }
    $path = "$siteDir/$page";
    if (!is_file($path)) {
        fail("$page doesn't exist.");
    }
    $pages[$key] = (string) file_get_contents($path);
    $existing[$key] = puzzle_numbers($pages[$key], $page);
}
$toAdd = [];
foreach ($entries as $e) {
    if (isset($existing[$e['game']][$e['number']])) {
        say('Skipping ' . GAMES[$e['game']][0] . " #{$e['number']}: already on " . GAMES[$e['game']][1] . '.');
        continue;
    }
    $toAdd[] = $e;
}

// What the statistics would become: the page as it will stand with the new entries in.
$statsPath = "$siteDir/" . STATS_PAGE;
$statsHtml = is_file($statsPath) ? (string) file_get_contents($statsPath) : null;
$statsWarning = null;
$statsChanges = [];
if ($statsHtml === null) {
    $statsWarning = STATS_PAGE . " doesn't exist.";
} elseif (!is_file("$siteDir/wordle.html")) {
    $statsWarning = "wordle.html doesn't exist.";
} else {
    $wordleNow = $pages['wordle'] ?? (string) file_get_contents("$siteDir/wordle.html");
    $newWordle = array_filter($toAdd, fn($e) => $e['game'] === 'wordle');
    usort($newWordle, fn($a, $b) => $a['number'] <=> $b['number']);
    foreach ($newWordle as $e) {
        $wordleNow = insert_entry($wordleNow, 'wordle.html', $e);
    }
    [, $statsChanges, $statsWarning] = update_statistics($statsHtml, wordle_stats(wordle_results($wordleNow)));
}
if ($statsWarning !== null) {
    say('Warning: statistics not updated: ' . $statsWarning);
}
if (!$toAdd && !$statsChanges) {
    say($opts['stats-only']
        ? 'Nothing to change: the Wordle statistics already match wordle.html.'
        : 'Nothing to add: every result in the paste is already on its page.');
    exit(0);
}

/** "Wordle #1987, #1990", or "Wordle #1987–#1996 (5)" when there are many. */
function summarize(array $numbers, string $label): string {
    sort($numbers);
    if (count($numbers) > 3) {
        return "$label #" . $numbers[0] . '–#' . end($numbers) . ' (' . count($numbers) . ')';
    }
    return $label . ' ' . implode(', ', array_map(fn($n) => "#$n", $numbers));
}

$parts = [];
foreach (GAMES as $key => [$label]) {
    $numbers = array_column(array_filter($toAdd, fn($e) => $e['game'] === $key), 'number');
    if ($numbers) {
        $parts[] = summarize($numbers, $label);
    }
}
$message = $opts['message'] ?? ($toAdd
    ? 'post: ' . implode(', ', $parts) . '.'
    : 'build: bring the Wordle statistics up to date with the Wordle log.');

if ($toAdd) {
    say('Adding ' . count($toAdd) . ' result' . (count($toAdd) === 1 ? '' : 's') . ':');
} else {
    say('No results to add.');
}
foreach (GAMES as $key => [$label, $page]) {
    $mine = array_filter($toAdd, fn($e) => $e['game'] === $key);
    usort($mine, fn($a, $b) => $b['number'] <=> $a['number']);
    foreach ($mine as $e) {
        $detail = match ($e['game']) {
            'wordle' => "{$e['score']}/6",
            'disconnections' => "{$e['score']}/4" . ($e['time'] !== null ? ", {$e['time']}, {$e['points']} pts" : ''),
            'grid' => 'score ' . $e['score'] . ($e['mark'] !== '' ? ' ' . $e['mark'] : '') . ", {$e['title']}",
        };
        say(sprintf('  %-14s #%-5d %-11s %s -> %s', $label, $e['number'], human_date($e['date']), $detail, $page));
    }
}

if ($statsChanges) {
    say();
    say(STATS_PAGE . ' (Wordle section) would change:');
    show_stat_changes($statsChanges);
}

if ($opts['dry-run']) {
    say();
    say("Dry run: nothing written. Commit message would be: $message");
    exit(0);
}

// ---------------------------------------------------------------------------
// Preflight: branch and clean targets
// ---------------------------------------------------------------------------

git('rev-parse --abbrev-ref HEAD', $out);
if (trim($out[0] ?? '') !== 'main') {
    fail('The site repo is not on main. Switch to main first.');
}
$targets = array_map(fn($k) => GAMES[$k][1], array_keys($pages));
$targets[] = 'sitemap.xml';
$targets[] = STATS_PAGE;
if (!in_array('wordle.html', $targets, true)) {
    $targets[] = 'wordle.html';   // the statistics are read from it
}
git('status --porcelain --untracked-files=all -- ' . implode(' ', array_map('escapeshellarg', $targets)), $dirtyTargets);
if ($dirtyTargets) {
    fail("These files already have uncommitted changes. Commit or stash them first:\n  " . implode("\n  ", $dirtyTargets));
}

function dirty_paths(): array {
    git('status --porcelain=v1 -z --untracked-files=all', $out);
    $paths = [];
    foreach (explode("\0", implode("\n", $out)) as $rec) {
        if (strlen($rec) > 3 && $rec[2] === ' ') {
            $paths[substr($rec, 3)] = true;
        }
    }
    return $paths;
}

function snapshot(string $root): array {
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        fn($f) => !($f->isDir() && in_array($f->getFilename(), SKIP_DIRS, true))
    ));
    foreach ($it as $f) {
        if (in_array(strtolower($f->getExtension()), SNAPSHOT_EXTENSIONS, true)) {
            $files[substr($f->getPathname(), strlen($root) + 1)] = file_get_contents($f->getPathname());
        }
    }
    return $files;
}

function rollback(): void {
    global $siteDir, $before;
    foreach (snapshot($siteDir) as $rel => $content) {
        if (!array_key_exists($rel, $before)) {
            unlink("$siteDir/$rel");
        } elseif ($before[$rel] !== $content) {
            file_put_contents("$siteDir/$rel", $before[$rel]);
        }
    }
    say('Rolled back: the site is exactly as it was.');
}

$dirtyBefore = dirty_paths();
$before = snapshot($siteDir);

// ---------------------------------------------------------------------------
// Write the pages and sitemap, then build
// ---------------------------------------------------------------------------

$sitemapPath = "$siteDir/sitemap.xml";
$sitemap = (string) file_get_contents($sitemapPath);
foreach (GAMES as $key => [$label, $page, $url]) {
    if (!isset($pages[$key])) {
        continue;
    }
    $mine = array_filter($toAdd, fn($e) => $e['game'] === $key);
    usort($mine, fn($a, $b) => $a['number'] <=> $b['number']);
    $html = $pages[$key];
    foreach ($mine as $e) {
        $html = insert_entry($html, $page, $e);
    }
    $html = stamp_modified($html, $page, $today);
    file_put_contents("$siteDir/$page", $html);
    $sitemap = stamp_sitemap($sitemap, $url, $today);
}

// Statistics: recomputed from wordle.html as just written, whatever was added.
if ($statsHtml !== null && is_file("$siteDir/wordle.html")) {
    [$newStats, $changes] = update_statistics($statsHtml, wordle_stats(wordle_results((string) file_get_contents("$siteDir/wordle.html"))));
    if ($changes) {
        file_put_contents($statsPath, stamp_modified($newStats, STATS_PAGE, $today));
        $sitemap = stamp_sitemap($sitemap, STATS_URL, $today);
    }
}
file_put_contents($sitemapPath, $sitemap);

say();
say('Building the site...');
$code = run(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/sitebuild.php') . ' --offline', $buildOutput);
if ($code !== 0 || preg_grep('/\bFAIL\b|Fatal error|Uncaught/', $buildOutput)) {
    say(implode(PHP_EOL, $buildOutput));
    rollback();
    fail('The site build failed (output above).');
}

$after = snapshot($siteDir);
$changed = array_keys(array_filter($after, fn($c, $rel) => ($before[$rel] ?? null) !== $c, ARRAY_FILTER_USE_BOTH));
sort($changed);

// Anything that was dirty before this run stays out of the commit.
$leftAlone = array_values(array_filter($changed, fn($rel) => isset($dirtyBefore[$rel])));
$changed = array_values(array_diff($changed, $leftAlone));
$tracked = array_values(array_filter($changed, fn($rel) => git('check-ignore -q ' . escapeshellarg($rel)) !== 0));
$ignored = array_values(array_diff($changed, $tracked));

say();
say('Changed by this run (' . count($changed) . '):');
foreach ($changed as $rel) {
    say('  ' . $rel . (in_array($rel, $ignored, true) ? ' (gitignored; not committed)' : ''));
}
if ($leftAlone) {
    say();
    say('Already uncommitted before this run, so left out of the commit:');
    foreach ($leftAlone as $rel) {
        say("  $rel");
    }
}

if ($opts['no-commit']) {
    say();
    say('Stopped before committing (--no-commit).');
    exit(0);
}

// ---------------------------------------------------------------------------
// Commit
// ---------------------------------------------------------------------------

$quoted = implode(' ', array_map('escapeshellarg', $tracked));
if (git('add -A -- ' . $quoted, $out) !== 0) {
    say(implode(PHP_EOL, $out));
    fail("Couldn't stage the changes (output above). The files are written but not committed.");
}
// With paths, commit takes just those files and leaves anything else staged as it was.
if (git('commit -m ' . escapeshellarg($message) . ' -- ' . $quoted, $out) !== 0) {
    say(implode(PHP_EOL, $out));
    fail('git commit failed (output above). The files are written but not committed.');
}
say();
say("Committed: $message");

if ($opts['no-ship']) {
    say('Not shipping (--no-ship). Run php assets/files/scripts/ship.php when ready.');
    exit(0);
}

// ---------------------------------------------------------------------------
// Ship: push to every remote, then deploy
// ---------------------------------------------------------------------------

git('diff --name-only HEAD -- ' . $quoted, $stillDirty);
$holdDeploy = $stillDirty && !$opts['no-deploy'];
if ($holdDeploy) {
    say();
    say('Not deploying yet: these committed files still have your other uncommitted edits,');
    say('and a deploy would upload those too. Commit them, then run:');
    say('  php assets/files/scripts/ship.php' . ($ignored ? ' ' . implode(' ', array_map('escapeshellarg', $ignored)) : ''));
    foreach ($stillDirty as $p) {
        say("    $p");
    }
}
say();
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/ship.php')
    . ($opts['no-deploy'] || $holdDeploy ? ' --no-deploy' : '')
    . ($ignored ? ' ' . implode(' ', array_map('escapeshellarg', $ignored)) : ''), $shipCode);
exit($shipCode);
