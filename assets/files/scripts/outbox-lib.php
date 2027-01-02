<?php
/**
 * outbox-lib.php
 * What the Outbox page (/outbox) and its server job (outbox-run.php) share:
 * checking and rendering a draft's text, and the folder they pass requests through.
 *
 * Layout, beside release.php's queue and outside the web root:
 *   <base>/outbox/inbox/      requests from the page, one JSON file each
 *   <base>/outbox/state.json  what's waiting and what happened, for the page to show
 *   <base>/outbox/logins/     remembered logins
 *   <base>/outbox/cancelled/  slugs cancelled since the computer last asked
 */

declare(strict_types=1);

require_once __DIR__ . '/draft-lib.php';

const OUTBOX_ZONE = 'Australia/Melbourne';
const OUTBOX_MAX_BYTES = 200000;
const SLUG_PATTERN = '/\A[a-z0-9]+(-[a-z0-9]+)*\z/';

function outbox_date(string $ymd): bool {
    $d = DateTime::createFromFormat('!Y-m-d', $ymd);
    return $d !== false && $d->format('Y-m-d') === $ymd;
}

function remove_dir(string $dir): void {
    if (!is_dir($dir) || is_link($dir)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}

/**
 * Renders a draft's text into a bundle at $dir, with the same publish.php the
 * computer uses. Returns the problems found, or [] when the bundle is ready.
 */
function make_bundle(string $text, string $web, string $dir): array {
    if (strlen($text) > OUTBOX_MAX_BYTES) {
        return ['That\'s too long to be a note.'];
    }
    if (!mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
        return ['That isn\'t plain text.'];
    }
    $text = ltrim(str_replace("\r\n", "\n", $text), "\u{FEFF}\n ");
    [$lines] = split_draft($text);
    if (!$lines) {
        return ['The properties are missing. In Obsidian, switch the note to Source mode before you copy it, or pick the .md file instead.'];
    }
    $fm = parse_frontmatter($lines);
    if (field($fm, 'Note Published') !== '' || field($fm, 'Note URL') !== '') {
        return ['This draft has a Note Published date or a Note URL, so it looks published already. Only new notes can be sent.'];
    }
    @mkdir($dir, 0700, true);
    file_put_contents("$dir/sent.md", $text);
    exec('TZ=' . OUTBOX_ZONE . ' ' . escapeshellarg(PHP_BINDIR . '/php') . ' ' . escapeshellarg(__DIR__ . '/publish.php')
        . ' --text-only --site=' . escapeshellarg($web) . ' --bundle=' . escapeshellarg($dir)
        . ' ' . escapeshellarg("$dir/sent.md") . ' 2>&1 </dev/null', $out, $code);
    unlink("$dir/sent.md");
    if ($code === 0 && is_file("$dir/meta.json") && is_file("$dir/note.html")) {
        return [];
    }
    $out = implode("\n", $out);
    if (preg_match_all('/^  - (.+)$/m', $out, $m)) {
        return $m[1];
    }
    return [preg_match('/^Error: (.+)$/m', $out, $m) ? $m[1] : 'The note couldn\'t be rendered.'];
}

/** The note as it will look today, from a bundle. */
function bundle_preview(string $dir): string {
    require_once __DIR__ . '/release-lib.php';
    $meta = json_decode(file_get_contents("$dir/meta.json"), true);
    $today = (new DateTime('now', new DateTimeZone(OUTBOX_ZONE)))->format('Y-m-d');
    return stamp_note(file_get_contents("$dir/note.html"), $today, $today, $meta['next_issue']);
}

/** Leaves a request for the job. It appears whole or not at all. */
function put_request(string $base, array $request): bool {
    $name = sprintf('%.6F-%s', microtime(true), bin2hex(random_bytes(4)));
    $tmp = "$base/outbox/inbox/.$name";
    $json = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $json !== false && @file_put_contents($tmp, $json) === strlen($json)
        && chmod($tmp, 0660) && rename($tmp, "$base/outbox/inbox/$name.json");
}
