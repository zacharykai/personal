#!/usr/bin/env php
<?php
/**
 * touch-dates.php
 * Sets today's date on every page you've edited but not committed: the page's
 * own "Updated" date, and its <lastmod> in sitemap.xml.
 *
 * It works on whichever site you run it from, so it does The Personal and
 * Road Less Read alike. Run it before the site build, then commit and ship.
 *
 * Usage:
 *   php assets/files/scripts/touch-dates.php [page.html ...]
 *
 * Options:
 *   --dry-run   Show what would change; change nothing.
 *   --all       Allow more than 20 pages at once (see below).
 *
 * With no pages named, it asks git. It leaves alone new pages (their dates are
 * already set), pages whose only edits are dates or build-written lists, and
 * the pages the build rewrites (GENERATED). Name a page to date it anyway.
 *
 * More than 20 pages usually means a template or footer change, which isn't an
 * update to each page, so that stops unless you pass --all.
 *
 * "Published" dates are never touched.
 */

declare(strict_types=1);

require __DIR__ . '/time-lib.php';
use_local_timezone();

const MAX_PAGES = 20;
const GENERATED = ['index.html', 'sitemap.html'];
const UPDATED_TAG = '~(<time\b[^>]*\bclass="dt-(?:updated|modified)"[^>]*\bdatetime=")([^"]*)("[^>]*>)([^<]*)(</time>)~';

function fail(string $message): never {
    fwrite(STDERR, "touch-dates: $message\n");
    exit(1);
}

/** Runs git in $root and returns its raw output, or null if it fails. */
function git(string $root, string ...$args): ?string {
    $proc = proc_open(['git', '-C', $root, ...$args], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($proc)) {
        return null;
    }
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return proc_close($proc) === 0 ? (string) $out : null;
}

/** The page without its updated date or build-written lists, to spot real edits. */
function essence(string $html): string {
    $html = preg_replace(UPDATED_TAG, '', $html);
    $html = preg_replace('~<!-- ([\w-]+)-START -->.*?<!-- \1-END -->~s', '', $html);
    return preg_replace('~<!-- (sitebuild:[\w-]+):start -->.*?<!-- \1:end -->~s', '', $html);
}

/** The sitemap address of a page: notes/x.html is /notes/x, jots/index.html is /jots/. */
function page_path(string $file): string {
    return '/' . preg_replace(['~(^|/)index\.html$~', '~\.html$~'], ['$1', ''], $file);
}

$dryRun = $all = false;
$named = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif ($arg === '--all') {
        $all = true;
    } elseif (str_starts_with($arg, '-')) {
        fail("unknown option $arg");
    } else {
        $named[] = $arg;
    }
}

$root = rtrim((string) git((string) getcwd(), 'rev-parse', '--show-toplevel'), "\n");
if ($root === '' || !is_file("$root/sitemap.xml")) {
    fail('run this from inside a site folder that has a sitemap.xml.');
}

$pages = [];
if ($named) {
    foreach ($named as $name) {
        $real = realpath($name);
        if ($real === false || !str_starts_with($real, "$root/") || !str_ends_with($real, '.html')) {
            fail("$name isn't an .html page in $root.");
        }
        $pages[] = substr($real, strlen($root) + 1);
    }
    $pages = array_values(array_unique($pages));
} else {
    $changed = git($root, 'diff', '--name-only', '--no-renames', '--diff-filter=M', '-z', 'HEAD', '--', '*.html');
    if ($changed === null) {
        fail("git couldn't list the changed pages.");
    }
    foreach (array_filter(explode("\0", $changed)) as $file) {
        if (in_array($file, GENERATED, true)) {
            continue;
        }
        if (essence((string) git($root, 'show', "HEAD:$file")) !== essence((string) file_get_contents("$root/$file"))) {
            $pages[] = $file;
        }
    }
}

if (!$pages) {
    echo "No edited pages to date.\n";
    exit(0);
}
if (count($pages) > MAX_PAGES && !$all) {
    fail(count($pages) . ' pages changed, which looks like a template edit. Name the pages you updated, or pass --all.');
}

$iso = date('Y-m-d');
$human = date('j M Y');
$sitemap = (string) file_get_contents("$root/sitemap.xml");
$newSitemap = $sitemap;
$writes = [];

foreach ($pages as $file) {
    $html = (string) file_get_contents("$root/$file");
    $notes = [];

    if (!preg_match(UPDATED_TAG, $html, $m)) {
        $notes[] = 'no Updated date on the page';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}/', $m[2])) {
        $notes[] = "Updated date is a placeholder ({$m[2]}), left alone";
    } elseif (str_starts_with($m[2], $iso)) {
        $notes[] = 'page already says today';
    } else {
        $writes["$root/$file"] = preg_replace_callback(
            UPDATED_TAG,
            static fn(array $t): string => $t[1] . $iso . $t[3] . $human . $t[5],
            $html,
            1
        );
        $notes[] = "page {$m[2]} -> $iso";
    }

    $found = false;
    $newSitemap = preg_replace_callback('~<url>.*?</url>~s', static function (array $u) use ($file, $iso, &$found, &$notes): string {
        if ($found || !preg_match('~<loc>\s*https?://[^/<\s]+([^<\s]*)\s*</loc>~', $u[0], $loc)
            || ($loc[1] === '' ? '/' : $loc[1]) !== page_path($file)) {
            return $u[0];
        }
        $found = true;
        if (!preg_match('~<lastmod>\s*([^<]*?)\s*</lastmod>~', $u[0], $l)) {
            $notes[] = 'sitemap entry has no lastmod';
            return $u[0];
        }
        $notes[] = str_starts_with($l[1], $iso) ? 'sitemap already says today' : "sitemap {$l[1]} -> $iso";
        return preg_replace('~<lastmod>[^<]*</lastmod>~', "<lastmod>$iso</lastmod>", $u[0], 1);
    }, $newSitemap);
    if (!$found) {
        $notes[] = 'not in sitemap.xml';
    }
    echo "  $file: " . implode('; ', $notes) . "\n";
}

if ($newSitemap !== $sitemap) {
    $writes["$root/sitemap.xml"] = $newSitemap;
}
if ($dryRun) {
    echo "Dry run: nothing changed.\n";
    exit(0);
}
foreach ($writes as $path => $content) {
    if ($content === null || file_put_contents($path, $content) === false) {
        fail("couldn't write $path.");
    }
}
echo $writes ? 'Changed ' . count($writes) . " file(s). Run the site build next.\n" : "Everything was already up to date.\n";
