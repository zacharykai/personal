#!/usr/bin/env php
<?php
/**
 * release.php
 * Runs on the server, from cron. Publishes the oldest scheduled note that's
 * due, from 9am in the time zone it was scheduled in. Each run publishes one,
 * so notes sharing a date go out an hour apart.
 * schedule.php sends the bundles here and installs this script.
 *
 * It holds no keys and uses no git. The site is rebuilt in a scratch copy
 * beside the queue, and only files the new note changed are put live, so a
 * failed build leaves the site alone. The commit and pushes happen on the next
 * ship from the computer that scheduled the note (schedule.php --sync).
 *
 * Usage:
 *   php release.php --web=<web root> [--now=YYYY-MM-DD] [--dry-run]
 *   php release.php --web=<web root> --only=<date>-<slug>
 *   php release.php --web=<web root> --check [--tz=<time zone>]
 *
 * Options:
 *   --now      Pretend it's 9am on this date, to test.
 *   --only     Publish this one note now, at any hour (see outbox-run.php).
 *   --dry-run  Build in the scratch copy and list the files; put nothing live.
 *   --check    Rebuild with no new note, and fail unless the pages match the live site.
 *
 * Layout: <base>/queue/<date>-<slug>/ waiting, <base>/done/ released,
 * <base>/build/ the scratch copy, which this script runs from,
 * <base>/stale.txt pages the server has that the repo no longer does.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/release-lib.php';

const FIRST_HOUR = 9;
const NOT_COPIED = ['*.jpg', '*.jpeg', '*.png', '*.webp', '*.gif', '*.mp3', '*.mp4', '*.pdf', '*.epub', '*.zip',
    '/vendor/', '/auth/', '/micropub/', '.env*', '/assets/files/scripts/'];

function out(string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
}

function fail(string $msg): never {
    out('ERROR ' . $msg);
    exit(1);
}

/**
 * Text files under $root as path => hash. A feed's build time doesn't count as a
 * change. For --check, nor do dates that only say when a file was last written.
 */
function hashes(string $root, bool $ignoreWritten = false): array {
    $ignore = ['#<lastBuildDate>.*?</lastBuildDate>#'];
    if ($ignoreWritten) {
        array_push($ignore, '#<pubDate>.*?</pubDate>#', '#<meta name="last-modified"[^>]*>#', '#<time class="dt-modified".*?</time>#');
    }
    $hashes = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
        $rel = substr($f->getPathname(), strlen($root) + 1);
        if (!str_starts_with($rel, 'assets/files/scripts/') && in_array($f->getExtension(), ['html', 'xml', 'json', 'opml'], true)) {
            $hashes[$rel] = md5(preg_replace($ignore, '', file_get_contents($f->getPathname())));
        }
    }
    return $hashes;
}

function build(): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/sitebuild.php') . ' --offline 2>&1', $lines, $code);
    if ($code !== 0 || preg_grep('/\bFAIL\b|Fatal error|Uncaught/', $lines)) {
        echo implode(PHP_EOL, $lines) . PHP_EOL;
        fail('The site build failed. The live site is unchanged.');
    }
}

function copy_from_live(string $web, string $build): void {
    $cmd = 'rsync -a --delete';
    foreach (NOT_COPIED as $pattern) {
        $cmd .= ' --exclude=' . escapeshellarg($pattern);
    }
    exec($cmd . ' ' . escapeshellarg("$web/") . ' ' . escapeshellarg("$build/") . ' 2>&1', $lines, $code);
    if ($code !== 0) {
        fail("Couldn't copy the live site: " . implode(' ', $lines));
    }
}

/**
 * Drops pages from the scratch copy that are only still on the server because
 * deploys never delete: the build lists whatever files it finds.
 */
function drop_stale(string $base, string $build): void {
    if (!is_file("$base/stale.txt")) {
        fail('stale.txt is missing. Run schedule.php --install-server again.');
    }
    foreach (file("$base/stale.txt", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $rel) {
        if (!str_contains($rel, '..') && is_file("$build/$rel")) {
            unlink("$build/$rel");
        }
    }
}

/** Puts one file live in a single step, so nobody is served half of it. */
function put_live(string $from, string $to): void {
    $dir = dirname($to);
    $tmp = "$dir/.release-" . basename($to);
    if ((!is_dir($dir) && !mkdir($dir, 0775, true)) || !copy($from, $tmp) || !chmod($tmp, 0664) || !rename($tmp, $to)) {
        fail("Couldn't write $to. Some files may already be live; it tries again on the next run.");
    }
}

$opts = getopt('', ['web:', 'now:', 'only:', 'dry-run', 'check', 'tz:']);
$web = rtrim((string) ($opts['web'] ?? ''), '/');
$build = dirname(__DIR__, 3);
$base = dirname($build);
if (!is_file("$web/sitemap.xml") || basename($build) !== 'build' || !is_dir("$base/queue")) {
    fail('Run the copy schedule.php installed, with --web=<web root>.');
}

$lock = fopen("$base/lock", 'c');
flock($lock, LOCK_EX);

if (isset($opts['check'])) {
    if (isset($opts['tz'])) {
        putenv('TZ=' . $opts['tz']);
        date_default_timezone_set($opts['tz']);
    }
    copy_from_live($web, $build);
    drop_stale($base, $build);
    $live = hashes($build, true);
    build();
    $after = hashes($build, true);
    $different = array_keys(array_diff_assoc($after, $live));
    // Feeds hold whole pages, so small markup differences between PHP builds show
    // there. A release only replaces the feeds its note is in. Pages must match.
    $feeds = array_filter($different, fn($rel) => str_starts_with($rel, 'assets/'));
    if ($pages = array_diff($different, $feeds)) {
        fail("A rebuild here doesn't match the live site:\n  " . implode("\n  ", array_slice($pages, 0, 40)));
    }
    if ($feeds) {
        out("Feeds that differ from the live ones:\n  " . implode("\n  ", $feeds));
    }
    out('Every page rebuilt here matches the live site.');
    exit(0);
}

// ---------------------------------------------------------------------------
// What's due
// ---------------------------------------------------------------------------

$next = null;
foreach (glob("$base/queue/[0-9]*", GLOB_ONLYDIR) ?: [] as $dir) { // sorted, so oldest first
    if (isset($opts['only']) && basename($dir) !== $opts['only']) {
        continue;
    }
    $meta = json_decode((string) @file_get_contents("$dir/meta.json"), true);
    if (!is_array($meta) || !preg_match('/^(\d{4}-\d{2}-\d{2})-(.+)$/', basename($dir), $m) || $m[2] !== ($meta['slug'] ?? '')) {
        out('ERROR Skipped ' . basename($dir) . ': not a bundle.');
        continue;
    }
    putenv('TZ=' . $meta['timezone']); // for the site build
    date_default_timezone_set($meta['timezone']);
    $today = $opts['now'] ?? date('Y-m-d');
    if ($m[1] <= $today && (isset($opts['now']) || isset($opts['only']) || (int) date('G') >= FIRST_HOUR)) {
        $next = $dir;
        break;
    }
}
if ($next === null) {
    if (isset($opts['only'])) {
        fail("{$opts['only']} isn't waiting, or isn't due.");
    }
    exit(0);
}
$slug = $meta['slug'];
$url = SITE_URL . "/notes/$slug";
$live = file_get_contents("$web/sitemap.xml");
if (find_entry($live, $url)) {
    if (is_file("$next/released.json")) { // stopped just before filing it away
        rename($next, "$base/done/" . basename($next));
        out("$slug is already live; filed it as done.");
        exit(0);
    }
    fail("$slug is already on the site. Cancel it, or remove " . basename($next) . ' from the queue.');
}

// ---------------------------------------------------------------------------
// Build without it, then with it: the difference is what goes live
// ---------------------------------------------------------------------------

copy_from_live($web, $build);
drop_stale($base, $build);
@unlink("$build/notes/$slug.html"); // left by a run that stopped partway
build();
$before = hashes($build);

$issue = issue_eligible($slug)
    ? max((int) $meta['next_issue'], ...array_map(fn($n) => $n + 1, array_values(issue_map_from_sitemap($live)) ?: [0]))
    : null;
$sitemap = sitemap_with_entry(file_get_contents("$build/sitemap.xml"), $url,
    sitemap_entry($meta['title'], $url, $today, $meta['blurb'], $meta['section'], $meta['group'], $meta['tags'], $issue));
if ($sitemap === null) {
    fail("Couldn't find where notes end in sitemap.xml.");
}
file_put_contents("$build/sitemap.xml", $sitemap);
file_put_contents("$build/notes/$slug.html", stamp_note(file_get_contents("$next/note.html"), $today, $today, $issue));
if (isset(COLLECTION_GROUPS[$meta['group']])) {
    [$page, $headingId, $heading] = COLLECTION_GROUPS[$meta['group']];
    $html = collection_with_entry(file_get_contents("$build/$page"), $headingId, $heading, "/notes/$slug",
        collection_line($slug, $meta['title'], $today, $meta['blurb']));
    if ($html === null) {
        fail("Couldn't find the Entries section in $page.");
    }
    file_put_contents("$build/$page", $html);
}
build();

$changed = array_keys(array_diff_assoc(hashes($build), $before));
if (!str_contains(file_get_contents("$build/notes/index.html"), "/notes/$slug\"")) {
    fail('The build finished, but the note isn\'t in notes/index.html. The live site is unchanged.');
}

$images = [];
if (is_dir("$next/files")) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$next/files", FilesystemIterator::SKIP_DOTS)) as $f) {
        $rel = substr($f->getPathname(), strlen("$next/files/"));
        if (!str_starts_with($rel, 'assets/imgs/')) {
            fail("Not an image folder: $rel");
        }
        $images[$rel] = $f->getPathname();
    }
}

if (isset($opts['dry-run'])) {
    out("Would release $slug as Issue No. " . ($issue ?? 'none') . ', changing ' . (count($changed) + count($images)) . ' files:');
    echo '  ' . implode("\n  ", array_merge(array_keys($images), $changed)) . PHP_EOL;
    exit(0);
}

// Images and the note first, the pages that link to them next, and the
// sitemap last: it's what marks the note as released.
foreach ($images as $rel => $from) {
    put_live($from, "$web/$rel");
}
usort($changed, fn($a, $b) => [$a === 'sitemap.xml', $a !== "notes/$slug.html"] <=> [$b === 'sitemap.xml', $b !== "notes/$slug.html"]);
file_put_contents("$next/released.json", json_encode(['slug' => $slug, 'date' => $today, 'issue' => $issue]) . "\n");
foreach ($changed as $rel) {
    put_live("$build/$rel", "$web/$rel");
}
rename($next, "$base/done/" . basename($next));
out("Released $url" . ($issue !== null ? " as Issue No. $issue" : '') . ' (' . (count($changed) + count($images)) . ' files)');
