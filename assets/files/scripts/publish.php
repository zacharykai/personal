#!/usr/bin/env php
<?php
/**
 * publish.php
 * Publishes a Markdown draft from the Obsidian vault as a note on zacharykai.net:
 * renders notes/<slug>.html, records its sitemap.xml entry, runs the site build,
 * commits, then ships: pushes to every remote and deploys the changed files
 * over SFTP (see ship.php).
 *
 * Usage:
 *   php assets/files/scripts/publish.php path/to/draft.md
 *
 * Options:
 *   --dry-run      Check the draft and show what would happen; change nothing.
 *   --no-preview   Skip the local preview before the publish prompt.
 *   --no-deploy    Commit and push, but don't upload to the server.
 *   -m "message"   Use this commit message instead of the generated one.
 *
 * Draft frontmatter (vault style; list or plain values both work):
 *   Note Title        required
 *   Note Slug         required, e.g. "tend" -> /notes/tend
 *   Note Description  required, one sentence
 *   Note Section      required, a sitemap section (reflections, trades, ...)
 *   Note Group        optional, a sitemap sub-group within the section
 *                     (indieweb_carnival, bear_blog_carnival, ...). Groups
 *                     listed in COLLECTION_GROUPS also get an entry on their
 *                     collection page.
 *   Note Category     required, the site tags (comma-separated is fine)
 *   Note Blurb        optional sitemap line (defaults to the description)
 *   Note Published    optional, to backdate a new note
 * Written back after publishing: Note Status, Note Type, Note Published,
 * Note Updated, Note URL, Note Issue.
 *
 * Issue: a new note (other than list-* or newsletter-*) takes the next number
 * from the counter file next-issue.txt, which is then incremented; the number
 * goes on the sitemap entry as <zk:issue> and the page's kicker, meta tag and
 * metadata line are rendered from it. Republishing a note keeps the number on
 * its sitemap entry and never touches the counter. See issue-lib.php.
 *
 * Images: ![[photo.jpg|alt text]] embeds are found in the vault, sorted by type
 * into assets/imgs/<ext>/ (.jpeg becomes .jpg), resized to at most 900px wide
 * (never upscaled, metadata such as GPS EXIF stripped) with ffmpeg, and given a
 * matching 900px assets/imgs/webp/<name>.webp from cwebp. They render as
 * <picture> (webp source + jpg/png img, class="scaledimg", lazy). gif, svg and
 * webp sources are copied unchanged into assets/imgs/<ext>/ as a plain <img>.
 * A destination that exists and isn't used by this note's published page is
 * an error, never overwritten (the folders are shared site-wide).
 *
 * Only the changes this publish makes are committed. A file that already had
 * uncommitted edits gets just this publish's changes staged on top of what's
 * in the index; the earlier edits stay uncommitted. Those files can't be
 * deployed until the rest is committed, so the ship then skips the deploy.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/footer-lib.php';
require_once __DIR__ . '/issue-lib.php';
require_once __DIR__ . '/time-lib.php';

// "Today" below is the machine's local date, not PHP's default UTC.
use_local_timezone();

const SITE_URL = 'https://zacharykai.net';
const WORDS_PER_MINUTE = 238;
const SNAPSHOT_EXTENSIONS = ['html', 'xml'];
const SKIP_DIRS = ['.git', 'vendor', 'node_modules'];
const IMAGE_WIDTH = 900;

// Sitemap groups whose notes are also listed on a collection page, under an
// <h3> with this id and heading inside the page's Entries section.
const COLLECTION_GROUPS = [
    'indieweb_carnival' => ['collections/iwc.html', 'indieweb-carnival', 'IndieWeb Carnival'],
    'indieweb_fiction_carnival' => ['collections/iwc.html', 'indieweb-fiction-carnival', 'IndieWeb Fiction Carnival'],
    'bear_blog_carnival' => ['collections/iwc.html', 'bear-blog-carnival', 'Bear Blog Carnival'],
];

$siteDir = dirname(__DIR__, 3);
$errors = [];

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

function ask(string $question): bool {
    if (!stream_isatty(STDIN)) {
        return false;
    }
    $answer = readline($question . ' [y/N] ');
    return is_string($answer) && in_array(strtolower(trim($answer)), ['y', 'yes'], true);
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

function esc_attr(string $s): string {
    return htmlspecialchars($s, ENT_COMPAT | ENT_HTML5, 'UTF-8', false);
}

function human_date(string $ymd): string {
    return date('j M Y', strtotime($ymd));
}

// ---------------------------------------------------------------------------
// Arguments
// ---------------------------------------------------------------------------

$opts = ['dry-run' => false, 'no-preview' => false, 'no-deploy' => false, 'message' => null];
$draftArg = null;
for ($i = 1; $i < count($argv); $i++) {
    $arg = $argv[$i];
    if ($arg === '-m') {
        $opts['message'] = $argv[++$i] ?? fail('-m needs a message.');
    } elseif (in_array(ltrim($arg, '-'), ['dry-run', 'no-preview', 'no-deploy'], true) && str_starts_with($arg, '--')) {
        $opts[ltrim($arg, '-')] = true;
    } elseif (str_starts_with($arg, '-')) {
        fail("Unknown option: $arg");
    } else {
        $draftArg = $arg;
    }
}
if ($draftArg === null) {
    fail('No draft given. Usage: publish path/to/draft.md [--dry-run] [--no-preview] [--no-deploy] [-m "message"]');
}

// ---------------------------------------------------------------------------
// Walled-off folders: refuse before reading anything
// ---------------------------------------------------------------------------

$draftPath = realpath($draftArg);
if ($draftPath === false || !is_file($draftPath)) {
    fail("Draft not found: $draftArg");
}
if (preg_match('#/(back-room|side-door)(/|$)#i', $draftPath)) {
    fail('That draft is inside a walled-off vault folder. Publish never reads or publishes from there.');
}
if (strtolower(pathinfo($draftPath, PATHINFO_EXTENSION)) !== 'md') {
    fail('The draft must be a Markdown (.md) file.');
}

function find_vault_root(string $dir): ?string {
    while ($dir !== '/' && $dir !== '' && $dir !== '.') {
        if (is_dir($dir . '/.obsidian')) {
            return $dir;
        }
        $dir = dirname($dir);
    }
    return null;
}

$vaultRoot = find_vault_root(dirname($draftPath));

// ---------------------------------------------------------------------------
// Frontmatter
// ---------------------------------------------------------------------------

/** Splits a draft into [frontmatter lines, body]. */
function split_draft(string $text): array {
    $text = str_replace("\r\n", "\n", $text);
    if (!preg_match('/\A---\n(.*?)\n---\n?(.*)\z/s', $text, $m)) {
        return [[], $text];
    }
    return [explode("\n", $m[1]), $m[2]];
}

/** Strips one pair of matching YAML quotes, unescaping as YAML does. */
function unquote(string $v): string {
    $v = trim($v);
    if (strlen($v) >= 2 && $v[0] === '"' && str_ends_with($v, '"')) {
        return stripcslashes(substr($v, 1, -1));
    }
    if (strlen($v) >= 2 && $v[0] === "'" && str_ends_with($v, "'")) {
        return str_replace("''", "'", substr($v, 1, -1));
    }
    return $v;
}

/** Parses the simple YAML Obsidian writes: scalars, inline [lists] and "- item" lists. */
function parse_frontmatter(array $lines): array {
    $fields = [];
    $key = null;
    foreach ($lines as $line) {
        if (preg_match('/^\s+-\s*(.*)$/', $line, $m) && $key !== null) {
            $fields[$key][] = unquote($m[1]);
        } elseif (preg_match('/^([^\s:#][^:]*):\s*(.*)$/', $line, $m)) {
            $key = trim($m[1]);
            $value = trim($m[2]);
            if ($value === '') {
                $fields[$key] = [];
            } elseif (str_starts_with($value, '[') && str_ends_with($value, ']')) {
                $fields[$key] = array_values(array_filter(array_map(
                    fn($v) => unquote($v), explode(',', substr($value, 1, -1))
                ), 'strlen'));
            } else {
                $fields[$key] = [unquote($value)];
            }
        }
    }
    return $fields;
}

function field(array $fields, string $key): string {
    return trim($fields[$key][0] ?? '');
}

/** Replaces (or appends) a frontmatter key, written in the vault's list style. */
function set_frontmatter(array $lines, string $key, string $value, bool $asList = true): array {
    $new = $asList ? ["$key:", "  - $value"] : ["$key: $value"];
    $out = [];
    $placed = false;
    $skipping = false;
    foreach ($lines as $line) {
        if ($skipping && preg_match('/^\s+-/', $line)) {
            continue;
        }
        $skipping = false;
        if (preg_match('/^' . preg_quote($key, '/') . ':/', $line)) {
            array_push($out, ...$new);
            $placed = true;
            $skipping = true;
            continue;
        }
        $out[] = $line;
    }
    if (!$placed) {
        array_push($out, ...$new);
    }
    return $out;
}

$draftText = file_get_contents($draftPath);
[$fmLines, $body] = split_draft($draftText);
$fm = parse_frontmatter($fmLines);

// A leading "# Title" line is the title, not part of the body.
$h1 = null;
if (preg_match('/\A\s*#\s+(.+?)\s*\n/', $body, $m)) {
    $h1 = $m[1];
    $body = substr($body, strlen($m[0]));
}

$title = field($fm, 'Note Title') ?: ($h1 ?? '');
$slug = strtolower(field($fm, 'Note Slug'));
$description = field($fm, 'Note Description');
$blurb = field($fm, 'Note Blurb') ?: lcfirst($description);
$section = strtolower(field($fm, 'Note Section'));
$group = strtolower(field($fm, 'Note Group'));
$tags = [];
foreach ($fm['Note Category'] ?? [] as $item) {
    foreach (explode(',', $item) as $tag) {
        $tag = strtolower(trim($tag));
        if ($tag !== '') {
            $tags[$tag] = true;
        }
    }
}
$tags = array_keys($tags);
sort($tags);

foreach (['Note Title' => $title, 'Note Slug' => $slug, 'Note Description' => $description,
          'Note Section' => $section] as $key => $value) {
    if ($value === '') {
        $errors[] = "Missing frontmatter: $key";
    }
}
if (!$tags) {
    $errors[] = 'Missing frontmatter: Note Category (the site tags)';
}
if ($group !== '' && !preg_match('/^[a-z0-9]+(_[a-z0-9]+)*$/', $group)) {
    $errors[] = "Note Group must be lowercase words joined by underscores: '$group'";
}
if ($slug !== '' && !preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug)) {
    $errors[] = "Note Slug must be lowercase letters, numbers and hyphens: '$slug'";
}

// ---------------------------------------------------------------------------
// Sitemap
// ---------------------------------------------------------------------------

$sitemapPath = $siteDir . '/sitemap.xml';
$sitemap = file_get_contents($sitemapPath);
$noteUrl = SITE_URL . '/notes/' . $slug;

preg_match_all('#<zk:category>notes</zk:category>\s*<zk:subcategory>([^<]+)</zk:subcategory>#', $sitemap, $m);
$knownSections = array_values(array_diff(array_unique($m[1]), ['interviews']));
sort($knownSections);
preg_match_all('#<zk:tags>([^<]*)</zk:tags>#', $sitemap, $m);
$knownTags = array_unique(array_filter(array_map('trim', explode(',', implode(',', $m[1])))));

if ($section !== '' && !in_array($section, $knownSections, true)) {
    $errors[] = "Unknown Note Section '$section'. Pick one of: " . implode(', ', $knownSections);
}
$newTags = array_values(array_diff($tags, $knownTags));

preg_match_all('#<zk:subcategory>' . preg_quote($section, '#') . '</zk:subcategory>\s*<zk:subsubcategory>([^<]+)</zk:subsubcategory>#', $sitemap, $m);
$knownGroups = array_unique($m[1]);
$newGroup = $group !== '' && $section !== '' && !in_array($group, $knownGroups, true);

/** Returns [start, length] of the <url> block for $url in the sitemap, or null. */
function find_entry(string $xml, string $url): ?array {
    $loc = strpos($xml, '<loc>' . $url . '</loc>');
    if ($loc === false) {
        return null;
    }
    $start = strrpos(substr($xml, 0, $loc), '    <url>');
    $end = strpos($xml, "    </url>\n", $loc);
    if ($start === false || $end === false) {
        return null;
    }
    return [$start, $end + strlen("    </url>\n") - $start];
}

function sitemap_entry(string $title, string $url, string $lastmod, string $blurb, string $section, string $group, array $tags, ?int $issue = null): string {
    $x = fn($s) => htmlspecialchars($s, ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
    $comment = str_replace('--', '–', $title);
    return "    <url>\n"
        . "        <!-- $comment -->\n"
        . "        <zk:title>{$x($title)}</zk:title>\n"
        . ($issue !== null ? "        <zk:issue>$issue</zk:issue>\n" : '')
        . "        <loc>$url</loc>\n"
        . "        <lastmod>$lastmod</lastmod>\n"
        . "        <zk:content>{$x($blurb)}</zk:content>\n"
        . "        <zk:category>notes</zk:category>\n"
        . "        <zk:subcategory>$section</zk:subcategory>\n"
        . ($group !== '' ? "        <zk:subsubcategory>$group</zk:subsubcategory>\n" : '')
        . "        <zk:tags>" . implode(',', $tags) . "</zk:tags>\n"
        . "    </url>\n";
}

/**
 * Lists the note on a collection page: inside the Entries section, under the
 * group's <h3> (added at the end if it's missing), newest first. An existing
 * entry for the note is replaced where it stands. Returns null if the page has
 * no Entries section.
 */
function collection_with_entry(string $html, string $headingId, string $heading, string $href, string $li): ?string {
    $open = strpos($html, '<!-- Entries -->');
    $close = $open === false ? false : strpos($html, '</section>', $open);
    if ($close === false) {
        return null;
    }
    $entries = substr($html, $open, $close - $open);
    $pad = str_repeat(' ', 20);
    $existing = '#^ *<li><a href="' . preg_quote($href, '#') . '">.*</li>$#m';
    if (preg_match($existing, $entries)) {
        $entries = preg_replace($existing, "$pad    $li", $entries, 1);
    } elseif (preg_match('#<h3 id="' . preg_quote($headingId, '#') . '">[^\n]*\n\s*<ul>\n#', $entries, $m, PREG_OFFSET_CAPTURE)) {
        $at = $m[0][1] + strlen($m[0][0]);
        $entries = substr_replace($entries, "$pad    $li\n", $at, 0);
    } else {
        $entries = rtrim($entries, " \n") . "\n"
            . "$pad<h3 id=\"$headingId\">" . esc($heading) . "</h3>\n"
            . "$pad<ul>\n$pad    $li\n$pad</ul>\n"
            . str_repeat(' ', 16);
    }
    return substr_replace($html, $entries, $open, $close - $open);
}

// ---------------------------------------------------------------------------
// New note or update?
// ---------------------------------------------------------------------------

$notePath = $siteDir . "/notes/$slug.html";
$isUpdate = false;
$today = date('Y-m-d');
$published = $today;

if ($slug !== '' && is_file($notePath)) {
    if (rtrim(field($fm, 'Note URL'), '/') !== $noteUrl) {
        $errors[] = "notes/$slug.html already exists, and this draft isn't linked to it. Pick another Note Slug, "
            . "or, if this draft really is that note, add `Note URL: $noteUrl` to its frontmatter.";
    } else {
        $isUpdate = true;
        if (preg_match('/class="dt-published" datetime="(\d{4}-\d{2}-\d{2})"/', file_get_contents($notePath), $m)) {
            $published = $m[1];
        }
    }
} elseif (field($fm, 'Note Published') !== '') {
    $ts = strtotime(field($fm, 'Note Published'));
    if ($ts === false) {
        $errors[] = "Can't read Note Published as a date: '" . field($fm, 'Note Published') . "'";
    } else {
        $published = date('Y-m-d', $ts);
    }
}
$updated = $isUpdate ? $today : $published;

// ---------------------------------------------------------------------------
// Issue number
// ---------------------------------------------------------------------------

// A note keeps the Issue already on its sitemap entry, so a republish never
// consumes the counter. Only a new, eligible note takes the next number.
$issue = null;
$issueFromCounter = false;
$existingEntry = $slug !== '' ? find_entry($sitemap, $noteUrl) : null;
if ($existingEntry) {
    $issue = issue_from_entry(substr($sitemap, $existingEntry[0], $existingEntry[1]));
}
if ($issue === null && $slug !== '' && issue_eligible($slug) && !$isUpdate) {
    $issue = issue_counter_read();
    if ($issue === null) {
        $errors[] = 'The Issue counter ' . basename(ISSUE_COUNTER_FILE) . " is missing or isn't a whole number. "
            . 'Run issue-backfill.php first, or restore the file.';
    } else {
        $issueFromCounter = true;
    }
}

// ---------------------------------------------------------------------------
// Markdown -> HTML
// ---------------------------------------------------------------------------

$images = []; // destination (site-relative) => ['op' => resize|webp|copy, 'source' => path to read, 'from' => vault original]

function resolve_image(string $name): ?string {
    global $draftPath, $vaultRoot;
    $candidates = [dirname($draftPath) . '/' . $name];
    if ($vaultRoot) {
        $candidates[] = $vaultRoot . '/' . $name;
        $candidates[] = $vaultRoot . '/admin/files/' . $name;
        $candidates[] = $vaultRoot . '/Admin/Files/' . $name;
    }
    foreach ($candidates as $c) {
        if (is_file($c)) {
            return realpath($c);
        }
    }
    if ($vaultRoot) {
        $base = basename($name);
        $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($vaultRoot, FilesystemIterator::SKIP_DOTS),
            fn($f) => !($f->isDir() && in_array($f->getFilename(), ['.obsidian', '.trash', 'back-room', 'side-door'], true))
        ));
        foreach ($it as $f) {
            if ($f->getFilename() === $base) {
                return $f->getPathname();
            }
        }
    }
    return null;
}

function image_html(string $src, string $alt, int $lineNo): string {
    global $images, $errors, $siteDir, $notePath;
    if (trim($alt) === '') {
        $errors[] = "Line $lineNo: image '$src' has no alt text. Write it as ![[$src|description]] or ![description]($src).";
    }
    if (preg_match('#^(https?:)?//|^/#', $src)) {
        return '<img src="' . esc_attr($src) . '" alt="' . esc_attr($alt) . '" loading="lazy">';
    }
    $source = resolve_image(rawurldecode($src));
    if ($source === null) {
        $errors[] = "Line $lineNo: can't find image '$src' next to the draft or in the vault.";
    } elseif (preg_match('#/(back-room|side-door)/#i', $source)) {
        $errors[] = "Line $lineNo: image '$src' is inside a walled-off vault folder.";
    } else {
        $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;
        $stem = trim(strtolower(preg_replace('/[^A-Za-z0-9._-]+/', '-', pathinfo($source, PATHINFO_FILENAME))), '-.');
        if (!in_array($ext, ['jpg', 'png', 'gif', 'svg', 'webp'], true) || $stem === '') {
            $errors[] = "Line $lineNo: image '$src' isn't a supported type (jpg, png, gif, svg, webp).";
            return '';
        }
        $raster = in_array($ext, ['jpg', 'png'], true);
        $plan = ["assets/imgs/$ext/$stem.$ext" => ['op' => $raster ? 'resize' : 'copy', 'source' => $source, 'from' => $source]];
        if ($raster) {
            $plan["assets/imgs/webp/$stem.webp"] = ['op' => 'webp', 'source' => "assets/imgs/$ext/$stem.$ext", 'from' => $source];
        }
        $published = is_file($notePath) ? file_get_contents($notePath) : '';
        foreach ($plan as $dest => $job) {
            if (isset($images[$dest])) {
                if ($images[$dest]['from'] !== $source) {
                    $errors[] = "Line $lineNo: image '$src' and another image in this draft would both be written to $dest. Rename one.";
                }
            } elseif (is_file("$siteDir/$dest") && !str_contains($published, "/$dest")) {
                $errors[] = "Line $lineNo: $dest already exists on the site and isn't used by this note. Rename '$src' in the vault so it doesn't overwrite it.";
            }
            $images[$dest] ??= $job;
        }
        $alt = esc_attr($alt);
        if (!$raster) {
            return '<img src="/assets/imgs/' . $ext . '/' . $stem . '.' . $ext . '" alt="' . $alt . '" loading="lazy">';
        }
        return "<picture>\n"
            . '    <source srcset="/assets/imgs/webp/' . $stem . '.webp" type="image/webp" class="scaledimg">' . "\n"
            . '    <img loading="lazy" src="/assets/imgs/' . $ext . '/' . $stem . '.' . $ext . '" class="scaledimg" alt="' . $alt . "\">\n"
            . '</picture>';
    }
    return '';
}

/** Fails clearly if ffmpeg or cwebp is missing. */
function require_image_tools(): void {
    foreach (['ffmpeg', 'cwebp'] as $tool) {
        if (run('command -v ' . escapeshellarg($tool)) !== 0) {
            fail("Images need $tool, but it isn't installed or isn't on the PATH.");
        }
    }
}

/**
 * Makes one image file. 'resize' shrinks a jpg/png to at most IMAGE_WIDTH wide
 * (no upscaling, metadata stripped); 'webp' converts an already-resized file;
 * 'copy' copies as is. Returns an error message, or null on success.
 */
function make_image(string $op, string $in, string $out): ?string {
    if ($op === 'copy') {
        return copy($in, $out) ? null : "couldn't copy $in to $out";
    }
    if ($op === 'resize') {
        $cmd = 'ffmpeg -nostdin -v error -y -i ' . escapeshellarg($in)
            . ' -vf ' . escapeshellarg('scale=w=min(' . IMAGE_WIDTH . '\\,iw):h=-2')
            . ' -map_metadata -1 -frames:v 1'
            . (str_ends_with($out, '.jpg') ? ' -q:v 3' : '')
            . ' ' . escapeshellarg($out);
    } else {
        $cmd = 'cwebp -quiet -q 80 -metadata none ' . escapeshellarg($in) . ' -o ' . escapeshellarg($out);
    }
    $code = run($cmd, $log);
    if ($code !== 0 || !is_file($out) || filesize($out) === 0) {
        @unlink($out);
        return ($op === 'resize' ? 'ffmpeg' : 'cwebp') . " failed on $in (exit $code): " . trim(implode(' ', $log));
    }
    return null;
}

function link_html(string $url, string $textHtml): string {
    $external = preg_match('#^https?://#', $url) && !preg_match('#^https?://(www\.)?zacharykai\.net#', $url);
    return '<a href="' . esc_attr($url) . '"' . ($external ? ' rel="noopener"' : '') . '>' . $textHtml . '</a>';
}

/** A link address as group 2. Brackets inside it must be paired, as in Carcass_(band), or escaped with a backslash. */
const LINK_TARGET = '((?:\\\\[()]|[^()\s>]|\((?2)?\))++)';

function unescape_brackets(string $url): string {
    return str_replace(['\\(', '\\)'], ['(', ')'], $url);
}

function inline(string $s, int $lineNo): string {
    global $errors;
    $ph = [];
    $keep = function (string $html) use (&$ph): string {
        $key = "\x01" . count($ph) . "\x02";
        $ph[$key] = $html;
        return $key;
    };

    $s = preg_replace_callback('/(`+)(.+?)\1/', fn($m) => $keep('<code>' . esc(trim($m[2])) . '</code>'), $s);
    $s = preg_replace_callback('/<(https?:\/\/[^>\s]+)>/', fn($m) => $keep(link_html($m[1], esc($m[1]))), $s);
    $s = preg_replace_callback('/<\/?[A-Za-z][A-Za-z0-9-]*(?:\s[^<>]*)?\/?>/', fn($m) => $keep($m[0]), $s);
    $s = preg_replace_callback('/!\[\[([^\]|]+)(?:\|([^\]]*))?\]\]/', function ($m) use ($keep, $lineNo) {
        $alt = isset($m[2]) && !preg_match('/^\d+(x\d+)?$/', $m[2]) ? $m[2] : '';
        return $keep(image_html(trim($m[1]), $alt, $lineNo));
    }, $s);
    $s = preg_replace_callback('/!\[([^\]]*)\]\(\s*<?' . LINK_TARGET . '>?(?:\s+"[^"]*")?\s*\)/',
        fn($m) => $keep(image_html(unescape_brackets($m[2]), $m[1], $lineNo)), $s);
    $s = preg_replace_callback('/\[([^\]]+)\]\(\s*<?' . LINK_TARGET . '>?(?:\s+"[^"]*")?\s*\)/',
        fn($m) => $keep(link_html(unescape_brackets($m[2]), inline($m[1], $lineNo))), $s);

    if (preg_match('/\[\[([^\]]+)\]\]/', $s, $m)) {
        $errors[] = "Line $lineNo: Obsidian link [[{$m[1]}]] won't work on the site. Use [text](url) instead.";
    }
    if (str_contains($s, '[^')) {
        $errors[] = "Line $lineNo: footnotes aren't supported yet.";
    }

    $s = esc($s);
    $s = preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '<strong>$1</strong>', $s);
    $s = preg_replace('/(?<!\w)__(?=\S)(.+?)(?<=\S)__(?!\w)/u', '<strong>$1</strong>', $s);
    $s = preg_replace('/(?<![*\w])\*(?=\S)(.+?)(?<=\S)\*(?![*\w])/u', '<em>$1</em>', $s);
    $s = preg_replace('/(?<!\w)_(?=\S)(.+?)(?<=\S)_(?!\w)/u', '<em>$1</em>', $s);
    $s = preg_replace('/~~(?=\S)(.+?)(?<=\S)~~/u', '<del>$1</del>', $s);
    $s = preg_replace('/==(?=\S)(.+?)(?<=\S)==/u', '<mark>$1</mark>', $s);

    for ($i = 0; $i < 5 && str_contains($s, "\x01"); $i++) {
        $s = strtr($s, $ph);
    }
    return $s;
}

/** Renders list items ([lineNo, indent, ordered, text]) as nested <ul>/<ol> lines. */
function render_list(array $items, int $depth = 0): array {
    $pad = str_repeat('    ', $depth);
    $tag = $items[0][2] ? 'ol' : 'ul';
    $base = $items[0][1];
    $out = ["$pad<$tag>"];
    $count = count($items);
    for ($i = 0; $i < $count; $i++) {
        [$no, , , $text] = $items[$i];
        $children = [];
        while ($i + 1 < $count && $items[$i + 1][1] > $base) {
            $children[] = $items[++$i];
        }
        $li = "$pad    <li>" . inline(preg_replace('/^\[[ xX]\]\s+/', '', $text), $no);
        if ($children) {
            $out[] = $li;
            array_push($out, ...render_list($children, $depth + 2));
            $out[] = "$pad    </li>";
        } else {
            $out[] = $li . '</li>';
        }
    }
    $out[] = "$pad</$tag>";
    return $out;
}

/** Turns Markdown lines into a list of blocks: ['type' => h2|html|pre, 'html' => ..., 'text' => ...]. */
function render_blocks(array $lines): array {
    global $errors;
    $blocks = [];
    $n = count($lines);
    $i = 0;
    $isBlockStart = fn(string $l) => preg_match('/^(#{1,6}\s|```|~~~|>|(\*\*\*|---|___)\s*$|\s*([-*+]|\d+[.)])\s+)/', $l);

    while ($i < $n) {
        [$no, $line] = $lines[$i];

        if (trim($line) === '') {
            $i++;
            continue;
        }

        if (preg_match('/^(```|~~~)/', $line, $fence)) {
            $code = [];
            for ($i++; $i < $n && !str_starts_with($lines[$i][1], $fence[1]); $i++) {
                $code[] = $lines[$i][1];
            }
            $i++;
            $blocks[] = ['type' => 'pre', 'html' => '<pre><code>' . esc(implode("\n", $code)) . '</code></pre>'];
            continue;
        }

        if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $m)) {
            $level = strlen($m[1]);
            if ($level === 1) {
                $errors[] = "Line $no: use ## for headings. The page title comes from Note Title.";
            }
            $level = max(2, $level);
            $html = inline($m[2], $no);
            $blocks[] = ['type' => $level === 2 ? 'h2' : 'html', 'html' => "<h$level>$html</h$level>",
                         'text' => html_entity_decode(strip_tags($html))];
            $i++;
            continue;
        }

        if (preg_match('/^(\*\*\*|---|___)\s*$/', $line)) {
            $blocks[] = ['type' => 'html', 'html' => '<hr>'];
            $i++;
            continue;
        }

        if (str_starts_with($line, '>')) {
            $inner = [];
            for (; $i < $n && str_starts_with($lines[$i][1], '>'); $i++) {
                $inner[] = [$lines[$i][0], preg_replace('/^>\s?/', '', $lines[$i][1])];
            }
            if (preg_match('/^\[!\w+\]/', $inner[0][1])) {
                $errors[] = "Line $no: Obsidian callouts (> [!note]) won't work on the site.";
                continue;
            }
            $innerHtml = array_map(fn($b) => $b['html'], render_blocks($inner));
            $blocks[] = ['type' => 'html', 'html' => "<blockquote>\n    " . implode("\n    ", $innerHtml) . "\n</blockquote>"];
            continue;
        }

        if (preg_match('/^\s*([-*+]|\d+[.)])\s+/', $line)) {
            $items = [];
            for (; $i < $n; $i++) {
                [$lno, $l] = $lines[$i];
                if (preg_match('/^(\s*)([-*+]|\d+[.)])\s+(.*)$/', $l, $m)) {
                    $indent = strlen(str_replace("\t", '    ', $m[1]));
                    $items[] = [$lno, $indent, ctype_digit(rtrim($m[2], '.)')), $m[3]];
                } elseif (trim($l) !== '' && preg_match('/^\s+\S/', $l) && $items) {
                    $items[count($items) - 1][3] .= ' ' . trim($l);
                } else {
                    break;
                }
            }
            $blocks[] = ['type' => 'html', 'html' => implode("\n", render_list($items))];
            continue;
        }

        if (preg_match('/^<\/?[A-Za-z]/', $line)) {
            $raw = [];
            for (; $i < $n && trim($lines[$i][1]) !== ''; $i++) {
                $raw[] = $lines[$i][1];
            }
            $blocks[] = ['type' => 'html', 'html' => implode("\n", $raw)];
            continue;
        }

        // Paragraph: single newlines are line breaks, as in Obsidian.
        $para = [];
        for (; $i < $n && trim($lines[$i][1]) !== '' && !($para && $isBlockStart($lines[$i][1])); $i++) {
            $para[] = inline(rtrim(preg_replace('/(\s{2,}|\\\\)$/', '', $lines[$i][1])), $lines[$i][0]);
        }
        if (count($para) === 1 && preg_match('#^<picture>.*</picture>$#s', $para[0])) {
            $blocks[] = ['type' => 'html', 'html' => $para[0]];
            continue;
        }
        $blocks[] = ['type' => 'p', 'html' => '<p>' . implode('<br>', $para) . '</p>'];
    }
    return $blocks;
}

/** Wraps blocks in the site's section layout: intro, one <section> per ## heading, closing flourish. */
function render_body(string $markdown, int $lineOffset): array {
    // Obsidian %%comments%% are private and never published (newlines kept, so line numbers stay right).
    $markdown = preg_replace_callback('/%%.*?%%/s', fn($m) => str_repeat("\n", substr_count($m[0], "\n")), $markdown);
    $lines = [];
    foreach (explode("\n", rtrim($markdown)) as $k => $l) {
        $lines[] = [$k + 1 + $lineOffset, $l];
    }
    $blocks = render_blocks($lines);

    $sections = [['comment' => 'Introduction', 'blocks' => []]];
    foreach ($blocks as $b) {
        if ($b['type'] === 'h2') {
            $sections[] = ['comment' => $b['text'], 'blocks' => [$b]];
        } else {
            $sections[count($sections) - 1]['blocks'][] = $b;
        }
    }
    if (!$sections[0]['blocks']) {
        array_shift($sections);
    }

    // The first paragraph is the summary and the "Skip/Return To Top" target.
    $topPlaced = false;
    foreach ($sections as &$s) {
        foreach ($s['blocks'] as &$b) {
            if (!$topPlaced && $b['type'] === 'p') {
                $b['html'] = '<p id="top" class="p-summary">' . substr($b['html'], 3);
                $topPlaced = true;
            }
        }
    }
    unset($s, $b);
    if (!$topPlaced && $sections) {
        $first = &$sections[0]['blocks'][0];
        $first['html'] = preg_replace('/^<(\w+)/', '<$1 id="top"', $first['html'], 1);
        unset($first);
    }

    $pad = str_repeat(' ', 20);
    $out = [];
    foreach ($sections as $s) {
        $out[] = str_repeat(' ', 16) . '<section>';
        $out[] = $pad . '<!-- ' . str_replace('--', '–', $s['comment']) . ' -->';
        foreach ($s['blocks'] as $b) {
            $out[] = $b['type'] === 'pre'
                ? $pad . $b['html']
                : $pad . str_replace("\n", "\n" . $pad, $b['html']);
        }
        $out[] = str_repeat(' ', 16) . '</section>';
        $out[] = '';
    }
    $out[] = str_repeat(' ', 16) . '<!-- Closing -->';
    $out[] = str_repeat(' ', 16) . '<p>•--♡--•</p>';
    $html = implode("\n", $out);

    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return [$html, preg_match_all("/[\p{L}\p{N}]+(?:['’][\p{L}]+)*/u", $text)];
}

$normalized = str_replace("\r\n", "\n", $draftText);
[$bodyHtml, $wordCount] = render_body($body, substr_count($normalized, "\n") - substr_count($body, "\n"));
$readingMinutes = max(1, (int) ceil($wordCount / WORDS_PER_MINUTE));

if ($errors) {
    fail("The draft needs fixing first:\n  - " . implode("\n  - ", array_unique($errors)));
}

$tagLinks = implode(' · ', array_map(fn($t) => '<a href="/tags/' . $t . '">' . $t . '</a>', $tags));
// Commit this build is made from (HEAD, i.e. the parent of the commit about to be made).
// Exported as env vars so the sitebuild.php child inherits them; invalid values are dropped.
$commitCount = '';
$commitHash = '';
if (git('rev-list --count HEAD', $cOut) === 0 && isset($cOut[0]) && preg_match('/^[0-9]+$/', trim($cOut[0]))) {
    $commitCount = trim($cOut[0]);
}
if (git('rev-parse HEAD', $hOut) === 0 && isset($hOut[0]) && preg_match('/^[0-9a-f]{40}$/', trim($hOut[0]))) {
    $commitHash = trim($hOut[0]);
}
if ($commitCount !== '' && $commitHash !== '') {
    putenv('SITE_COMMIT_COUNT=' . $commitCount);
    putenv('SITE_COMMIT_HASH=' . $commitHash);
} else {
    putenv('SITE_COMMIT_COUNT');
    putenv('SITE_COMMIT_HASH');
}

$noteHtml = strtr(issue_fill(file_get_contents(__DIR__ . '/templates/note.html'), $issue), [
    '{{SLUG}}' => $slug,
    '{{TITLE}}' => esc($title),
    '{{DESCRIPTION}}' => esc_attr($description),
    '{{PUBLISHED}}' => $published,
    '{{UPDATED}}' => $updated,
    '{{PUBLISHED_HUMAN}}' => human_date($published),
    '{{UPDATED_HUMAN}}' => human_date($updated),
    '{{READING_MINUTES}}' => (string) $readingMinutes,
    '{{WORD_COUNT}}' => (string) $wordCount,
    '{{TAG_LINKS}}' => $tagLinks,
    '{{BODY}}' => $bodyHtml,
    '{{FOOTER}}' => render_footer(commit_footer_html()), // footer-lib.php; the commit line comes from the env vars above
]);

$entry = sitemap_entry($title, $noteUrl, $updated, $blurb, $section, $group, $tags, $issue);

$plainTitle = strtolower($title);
$message = $opts['message'] ?? ($isUpdate
    ? "edit: revised '$title'."
    : 'post: ' . $plainTitle . (preg_match('/[.!?]$/', $plainTitle) ? '' : '.'));

say(($isUpdate ? 'Updating' : 'Publishing') . ": $title");
say("  URL:       $noteUrl");
if ($issue !== null) {
    say("  Issue:     No. $issue" . ($issueFromCounter ? '  (next from the counter)' : '  (kept)'));
} elseif ($isUpdate && $slug !== '' && issue_eligible($slug)) {
    say('  Issue:     none on its sitemap entry yet (run issue-backfill.php to number it)');
}
say("  Section:   $section" . ($group !== '' ? " / $group" . ($newGroup ? '  (new group)' : '') : ''));
if (isset(COLLECTION_GROUPS[$group])) {
    say('  Listed on: ' . COLLECTION_GROUPS[$group][0] . ' (' . COLLECTION_GROUPS[$group][2] . ')');
}
say('  Tags:      ' . implode(', ', $tags) . ($newTags ? '  (new: ' . implode(', ', $newTags) . ')' : ''));
say("  Published: " . human_date($published) . ($isUpdate ? '  |  Updated: ' . human_date($updated) : ''));
say("  Words:     $wordCount (~$readingMinutes min)");
if ($images) {
    require_image_tools();
    say('  Images:    ' . implode(', ', array_keys($images)));
}
say("  Commit:    $message");

// ---------------------------------------------------------------------------
// Dry run stops here
// ---------------------------------------------------------------------------

if ($opts['dry-run']) {
    $preview = sys_get_temp_dir() . "/publish-preview-$slug.html";
    file_put_contents($preview, $noteHtml);
    say();
    say('Sitemap entry:');
    echo $entry;
    say();
    say("Dry run: nothing changed. The rendered note is at $preview");
    exit(0);
}

if ($newGroup && !ask("New sitemap group '$group' in '$section' — create it?")) {
    fail("Stopped: '$group' isn't an existing group. Fix Note Group, or say yes to create it.");
}
foreach ($newTags as $tag) {
    if (!ask("New tag '$tag' — create it?")) {
        fail("Stopped: '$tag' isn't an existing tag. Fix Note Category, or say yes to create it.");
    }
}

// ---------------------------------------------------------------------------
// Git preflight
// ---------------------------------------------------------------------------

git('rev-parse --abbrev-ref HEAD', $out);
if (trim($out[0] ?? '') !== 'main') {
    fail('The site repo is not on main. Switch to main before publishing.');
}
git('status --porcelain', $dirtyBefore);
git('diff --cached --name-only', $stagedBefore);

// ---------------------------------------------------------------------------
// Snapshot, so a "no" (or a failed build) puts every file back
// ---------------------------------------------------------------------------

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

$before = snapshot($siteDir);
$copiedImages = []; // site-relative path => previous contents (null if new)

function rollback(): void {
    global $siteDir, $before, $copiedImages;
    foreach (snapshot($siteDir) as $rel => $content) {
        if (!array_key_exists($rel, $before)) {
            unlink("$siteDir/$rel");
        } elseif ($before[$rel] !== $content) {
            file_put_contents("$siteDir/$rel", $before[$rel]);
        }
    }
    foreach ($copiedImages as $rel => $old) {
        $old === null ? @unlink("$siteDir/$rel") : file_put_contents("$siteDir/$rel", $old);
        @rmdir(dirname("$siteDir/$rel"));
    }
    say('Rolled back: the site is exactly as it was.');
}

// ---------------------------------------------------------------------------
// Write the note, its images and its sitemap entry, then build
// ---------------------------------------------------------------------------

foreach ($images as $dest => $job) {
    $abs = "$siteDir/$dest";
    $copiedImages[$dest] = is_file($abs) ? file_get_contents($abs) : null;
    @mkdir(dirname($abs), 0755, true);
    $in = $job['op'] === 'webp' ? "$siteDir/{$job['source']}" : $job['source'];
    if (($imageError = make_image($job['op'], $in, $abs)) !== null) {
        rollback();
        fail("Image $dest: $imageError");
    }
}

file_put_contents($notePath, $noteHtml);

// The counter moves on with the note, and a rollback puts it back like any other file.
$counterRel = substr(ISSUE_COUNTER_FILE, strlen($siteDir) + 1);
if ($issueFromCounter) {
    $copiedImages[$counterRel] = file_get_contents(ISSUE_COUNTER_FILE);
    if (!issue_counter_write($issue + 1)) {
        rollback();
        fail("Couldn't update " . basename(ISSUE_COUNTER_FILE) . '.');
    }
}

$found = find_entry($sitemap, $noteUrl);
if ($found) {
    $sitemap = substr_replace($sitemap, $entry, $found[0], $found[1]);
} else {
    $marker = "    <!-- OFFERINGS -->";
    if (!str_contains($sitemap, $marker)) {
        rollback();
        fail("Couldn't find where notes end in sitemap.xml (looked for '<!-- OFFERINGS -->').");
    }
    $sitemap = str_replace($marker, $entry . "\n" . $marker, $sitemap);
}
file_put_contents($sitemapPath, $sitemap);

if (isset(COLLECTION_GROUPS[$group])) {
    [$collectionRel, $headingId, $heading] = COLLECTION_GROUPS[$group];
    $li = '<li><a href="/notes/' . $slug . '">' . esc($title) . '</a> (<time datetime="' . $published . '">'
        . human_date($published) . '</time>) — ' . esc($blurb) . '</li>';
    $collection = collection_with_entry(file_get_contents("$siteDir/$collectionRel"), $headingId, $heading, "/notes/$slug", $li);
    if ($collection === null) {
        rollback();
        fail("Couldn't find the Entries section in $collectionRel (looked for '<!-- Entries -->').");
    }
    file_put_contents("$siteDir/$collectionRel", $collection);
}

say();
say('Building the site...');
$code = run(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/sitebuild.php') . ' --offline', $buildOutput);
$buildFailed = $code !== 0 || preg_grep('/\bFAIL\b|Fatal error|Uncaught/', $buildOutput);
if ($buildFailed) {
    say(implode(PHP_EOL, $buildOutput));
    rollback();
    fail('The site build failed (output above).');
}

$after = snapshot($siteDir);
$changed = array_keys(array_filter($after, fn($c, $rel) => ($before[$rel] ?? null) !== $c, ARRAY_FILTER_USE_BOTH));
$changed = array_merge($changed, array_keys($images), $issueFromCounter ? [$counterRel] : []);
sort($changed);

// Stamp the changed static pages with the "Page last built from commit N" footer line
// (footer-sync.php reads the SITE_COMMIT_* env vars exported above). Only pages this
// publish already changed are touched, so the commit and the deploy stay small. This
// runs before staging, so the stamped footers are part of the commit.
$changedHtml = array_values(array_filter($changed, fn($rel) => str_ends_with($rel, '.html')));
if ($changedHtml) {
    $syncCode = run(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/footer-sync.php') . ' '
        . implode(' ', array_map(fn($rel) => escapeshellarg("$siteDir/$rel"), $changedHtml)), $syncOutput);
    if ($syncCode === 1) {
        say(implode(PHP_EOL, $syncOutput));
        rollback();
        fail('The footer sync failed (output above).');
    }
    if ($syncCode !== 0) {
        // 2: some pages have a footer it won't guess at; they're just left unstamped.
        say();
        say('Footer sync (those pages keep their own footer):');
        say(implode(PHP_EOL, $syncOutput));
    }
}

say();
say('Changed files (' . count($changed) . '):');
foreach ($changed as $rel) {
    say('  ' . (array_key_exists($rel, $before) || isset($copiedImages[$rel]) ? 'M ' : 'A ') . $rel);
}

// ---------------------------------------------------------------------------
// Preview, then confirm
// ---------------------------------------------------------------------------

$server = null;
if (!$opts['no-preview']) {
    for ($port = 8000; $port < 8020; $port++) {
        $sock = @fsockopen('127.0.0.1', $port);
        if (!$sock) {
            break;
        }
        fclose($sock);
    }
    $server = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $siteDir, __DIR__ . '/preview-router.php'],
        [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
        $pipes
    );
    usleep(300000);
    $previewUrl = "http://127.0.0.1:$port/notes/$slug";
    say();
    say("Preview: $previewUrl");
    run('xdg-open ' . escapeshellarg($previewUrl) . ' >/dev/null 2>&1 &');
}

// Work out what to stage. Each changed file gets this publish's changes
// applied on top of its index version (a three-way merge with the pre-publish
// working copy as the base), so any edits it already had stay uncommitted.
// This happens before asking, so a clash can still roll everything back.

/** Runs git, feeding/capturing raw bytes through temp files. Returns the exit code. */
function git_raw(string $args, ?string &$stdout = null): int {
    global $siteDir;
    $tmp = tempnam(sys_get_temp_dir(), 'publish-git-');
    exec('git -C ' . escapeshellarg($siteDir) . " $args > " . escapeshellarg($tmp) . ' 2>/dev/null', $_, $code);
    $stdout = file_get_contents($tmp);
    unlink($tmp);
    return $code;
}

function temp_with(string $content): string {
    $tmp = tempnam(sys_get_temp_dir(), 'publish-');
    file_put_contents($tmp, $content);
    return $tmp;
}

$tracked = array_values(array_filter($changed, fn($rel) => git('check-ignore -q ' . escapeshellarg($rel)) !== 0));
$stage = [];      // rel => [mode, content to stage]
$partly = [];     // files whose earlier uncommitted edits stay uncommitted
$skippedNew = []; // untracked before publishing; left out of the commit
$clashes = [];
foreach ($tracked as $rel) {
    $now = file_get_contents("$siteDir/$rel");
    $was = array_key_exists($rel, $before) ? $before[$rel] : ($copiedImages[$rel] ?? null);
    git('ls-files -s -- ' . escapeshellarg($rel), $ls);
    if (!$ls) {
        if ($was === null) {
            $stage[$rel] = ['100644', $now];
        } else {
            $skippedNew[] = $rel;
        }
        continue;
    }
    [$mode, $sha] = explode(' ', $ls[0]);
    git_raw('cat-file blob ' . escapeshellarg($sha), $indexed);
    if ($was === null || $was === $indexed) {
        $stage[$rel] = [$mode, $now];
        continue;
    }
    $files = [temp_with($indexed), temp_with($was), temp_with($now)];
    $code = git_raw('merge-file -p ' . implode(' ', array_map('escapeshellarg', $files)), $merged);
    array_map('unlink', $files);
    if ($code !== 0) {
        $clashes[] = $rel;
    } else {
        $stage[$rel] = [$mode, $merged];
        $partly[] = $rel;
    }
}

$untouched = [];
foreach ($dirtyBefore as $line) {
    $path = trim(substr($line, 3), '"');
    if (!in_array($path, $changed, true)) {
        $untouched[] = $path;
    }
}
if ($untouched) {
    say();
    say('Left alone (' . count($untouched) . ' files uncommitted before publishing, not part of this publish).');
}
if ($partly) {
    say();
    say('These files already had uncommitted edits. Only this publish\'s changes to them get committed;');
    say('your other edits stay uncommitted:');
    foreach ($partly as $p) {
        say("  $p");
    }
}
if ($skippedNew) {
    say();
    say('Untracked before publishing, so left out of the commit:');
    foreach ($skippedNew as $p) {
        say("  $p");
    }
}
if ($stagedBefore) {
    say();
    say('Already staged, so committed along with this note:');
    foreach ($stagedBefore as $p) {
        say("  $p");
    }
}
if ($clashes) {
    if ($server) {
        proc_terminate($server);
        proc_close($server);
    }
    rollback();
    fail("This publish's changes overlap your uncommitted edits in these files, so they can't be committed apart:\n  "
        . implode("\n  ", $clashes) . "\nCommit or stash those edits, then publish again.");
}

say();
$go = ask('Publish?');
if ($server) {
    proc_terminate($server);
    proc_close($server);
}
if (!$go) {
    rollback();
    exit(1);
}

// ---------------------------------------------------------------------------
// Commit only what this publish wrote
// ---------------------------------------------------------------------------

foreach ($stage as $rel => [$mode, $content]) {
    $tmp = temp_with($content);
    git('hash-object -w --path=' . escapeshellarg($rel) . ' ' . escapeshellarg($tmp), $out);
    unlink($tmp);
    if (git('update-index --add --cacheinfo ' . escapeshellarg("$mode," . trim($out[0] ?? '') . ",$rel"), $out) !== 0) {
        say(implode(PHP_EOL, $out));
        fail("Couldn't stage $rel (output above). The files are written but not committed.");
    }
}
if (git('commit -m ' . escapeshellarg($message), $out) !== 0) {
    say(implode(PHP_EOL, $out));
    fail('git commit failed (output above). The files are written but not committed.');
}
say();
say("Committed: $message");

// ---------------------------------------------------------------------------
// Record the publish in the draft
// ---------------------------------------------------------------------------

$fmLines = set_frontmatter($fmLines, 'Note Status', 'Published');
if (!isset($fm['Note Type'])) {
    $fmLines = set_frontmatter($fmLines, 'Note Type', 'Note');
}
$fmLines = set_frontmatter($fmLines, 'Note Published', $published, false);
if ($isUpdate) {
    $fmLines = set_frontmatter($fmLines, 'Note Updated', $updated, false);
}
$fmLines = set_frontmatter($fmLines, 'Note URL', $noteUrl, false);
if ($issue !== null) {
    $fmLines = set_frontmatter($fmLines, 'Note Issue', (string) $issue, false);
}
[, $originalBody] = split_draft($draftText);
file_put_contents($draftPath, "---\n" . implode("\n", $fmLines) . "\n---\n" . $originalBody);
say('Draft updated with Note Status, Note Published' . ($isUpdate ? ', Note Updated' : '') . ($issue !== null ? ', Note URL and Note Issue.' : ' and Note URL.'));

// ---------------------------------------------------------------------------
// Ship: push to every remote, then deploy
// ---------------------------------------------------------------------------

// Ship finds the tracked files from git; the gitignored ones (feeds, images)
// it can't see, so name them.
$ignored = array_values(array_diff($changed, $tracked));

// Deploys upload the working copy, so a committed file that still has other
// uncommitted edits can't go up yet: push only, and say what's holding it.
git('diff --name-only HEAD -- ' . implode(' ', array_map('escapeshellarg', $tracked)), $stillDirty);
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

say();
if ($shipCode !== 1 && !$opts['no-deploy'] && !$holdDeploy) {
    say("Live at: $noteUrl");
} else {
    say("Not live yet: $noteUrl goes live once a ship deploys it.");
}
exit($shipCode);
