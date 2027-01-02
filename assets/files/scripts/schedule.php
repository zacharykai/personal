#!/usr/bin/env php
<?php
/**
 * schedule.php
 * Hands a finished draft to the server, which publishes it on a later date. The
 * date lives in the draft's own frontmatter (Note Scheduled: YYYY-MM-DD, Note
 * Status: Scheduled). The server's queue is the one list of what's waiting: it
 * also takes notes sent from the Outbox page (/outbox), so this script keeps the
 * drafts, and the copies in .git/scheduled/, matching it.
 *
 * Usage:
 *   php assets/files/scripts/schedule.php                        list what's queued
 *   php assets/files/scripts/schedule.php draft.md 2027-01-08    queue, or move the date
 *   php assets/files/scripts/schedule.php --cancel draft.md      back to Drafting
 *   php assets/files/scripts/schedule.php --run [--dry-run]      match the server, record what it published, and ship
 *   php assets/files/scripts/schedule.php --sync [--no-ship]     the same, by hand
 *   php assets/files/scripts/schedule.php --install-server       set up or update the server's copy
 *
 * The note is rendered now and sent to the server, where release.php puts it live
 * on the day even if this machine is off. The text is fixed at that point: after
 * editing the draft, run the same command again. A date can hold any number of
 * notes; they go out an hour apart, from 9am.
 *
 * The server has no git and no keys, so the commit and pushes wait for the next
 * --sync. A timer runs `--run` through the day, and publish.php and ship.php sync
 * first. Problems in a timed run show as a desktop notification, once a day for
 * each, and it tries again next time.
 *
 * Needs, in the site's .env: RELEASE_BASE (a folder on the server outside the web
 * root), deploy.php's DEPLOY_* settings, and DRAFTS_DIR, the folder of drafts,
 * searched without its subfolders. Only drafts in it can be scheduled.
 *
 * Exit codes: 0 done or nothing to do, 1 a problem.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/draft-lib.php';

putenv('SCHEDULE_RUN=1'); // tells publish.php that this script does the syncing

// The site's time zone, wherever this machine is.
putenv('TZ=Australia/Melbourne');
date_default_timezone_set('Australia/Melbourne');

const LIVE_REF = 'refs/deploy/live';
const LOGIN_WAIT = 120; // seconds to wait for a login, including any approval

$siteDir = dirname(__DIR__, 3);
$today = date('Y-m-d');

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function say(string $msg = ''): void {
    echo $msg . PHP_EOL;
}

function fail(string $msg): never {
    fwrite(STDERR, 'Error: ' . $msg . PHP_EOL);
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

function publish(string $path, string $option, ?array &$output = null): int {
    return run(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/publish.php')
        . " $option " . escapeshellarg($path) . ' </dev/null', $output);
}

function setting(string $key): string {
    global $siteDir;
    $value = getenv($key) ?: '';
    if ($value === '' && is_file("$siteDir/.env")
        && preg_match('/^\s*' . $key . '[ \t]*=[ \t]*(\S.*?)[ \t]*$/m', file_get_contents("$siteDir/.env"), $m)) {
        $value = trim($m[1], "\"'");
    }
    return $value;
}

function drafts_dir(): string {
    $dir = setting('DRAFTS_DIR');
    $real = $dir === '' ? false : realpath($dir);
    if ($real === false || !is_dir($real)) {
        fail('Set DRAFTS_DIR in the site\'s .env to the folder your drafts are in.');
    }
    return $real;
}

function is_date(string $ymd): bool {
    $d = DateTime::createFromFormat('!Y-m-d', $ymd);
    return $d !== false && $d->format('Y-m-d') === $ymd;
}

/** Every draft with a Note Scheduled date that isn't published yet, soonest first. */
function queue(): array {
    $queue = [];
    foreach (glob(addcslashes(drafts_dir(), '*?[]{}\\') . '/*.md') as $path) {
        $fm = parse_frontmatter(split_draft(file_get_contents($path))[0]);
        $date = field($fm, 'Note Scheduled');
        if ($date !== '' && strcasecmp(field($fm, 'Note Status'), 'Published') !== 0) {
            $queue[] = ['path' => $path, 'date' => $date, 'title' => field($fm, 'Note Title') ?: basename($path, '.md')];
        }
    }
    usort($queue, fn($a, $b) => [$a['date'], $a['path']] <=> [$b['date'], $b['path']]);
    return $queue;
}

/** Rewrites a draft's frontmatter through $edit, leaving the body alone. */
function edit_draft(string $path, callable $edit): void {
    [$lines, $body] = split_draft(file_get_contents($path));
    if (file_put_contents($path, "---\n" . implode("\n", $edit($lines)) . "\n---\n" . $body) === false) {
        fail("Couldn't write $path");
    }
}

function find_draft(string $arg): string {
    $path = realpath($arg);
    if ($path === false) {
        $path = realpath(drafts_dir() . '/' . $arg);
    }
    if ($path === false || !is_file($path)) {
        fail("Draft not found: $arg");
    }
    if (dirname($path) !== drafts_dir()) {
        fail('Only drafts directly inside ' . drafts_dir() . ' can be scheduled.');
    }
    return $path;
}

function state_file(): string {
    git('rev-parse --absolute-git-dir', $out);
    return $out[0] . '/schedule-state.json';
}

function state(): array {
    return is_file(state_file()) ? (json_decode(file_get_contents(state_file()), true) ?: []) : [];
}

function set_state(array $changes): void {
    file_put_contents(state_file(), json_encode(array_merge(state(), $changes), JSON_PRETTY_PRINT) . "\n");
}

function notify(string $title, string $msg): void {
    run('notify-send --app-name=Schedule ' . escapeshellarg($title) . ' ' . escapeshellarg($msg));
}

/** Reports a problem in the log, and on the desktop the first time it's seen each day. */
function hold(string $title, string $msg): never {
    global $today;
    $notice = "$today $title: $msg";
    if ((state()['notice'] ?? '') !== $notice) {
        notify($title, $msg);
        set_state(['notice' => $notice]);
    }
    fail("$title: $msg");
}

// ---------------------------------------------------------------------------
// The server
// ---------------------------------------------------------------------------

// What release.php needs there. Sent with every bundle, so it never builds
// with older code than this machine does.
const SERVER_FILES = ['release.php', 'release-lib.php', 'issue-lib.php', 'sitebuild.php', 'footer-lib.php', 'time-lib.php', 'templates/footer.html',
    'outbox-run.php', 'outbox-lib.php', 'publish.php', 'draft-lib.php', 'templates/note.html'];
const SSH_OPTIONS = '-o BatchMode=yes -o ConnectTimeout=15';

function server_base(): string {
    $base = rtrim(setting('RELEASE_BASE'), '/');
    $web = rtrim(setting('DEPLOY_REMOTE_BASE'), '/');
    if ($base === '' || $web === '' || setting('DEPLOY_HOST') === '' || setting('DEPLOY_USER') === '') {
        fail('Set RELEASE_BASE and the DEPLOY_ settings in the site\'s .env first.');
    }
    if (str_starts_with("$base/", "$web/")) {
        fail('RELEASE_BASE is inside the web root, which would make scheduled notes public.');
    }
    return $base;
}

function server_name(): string {
    return setting('DEPLOY_USER') . '@' . setting('DEPLOY_HOST');
}

/** Runs a shell command on the server. 255 or 124 means it couldn't be reached. */
function server(string $cmd, ?array &$output = null): int {
    return run('timeout ' . LOGIN_WAIT . ' ssh ' . SSH_OPTIONS . ' -p ' . (int) (setting('DEPLOY_PORT') ?: 22) . ' '
        . escapeshellarg(server_name()) . ' ' . escapeshellarg($cmd) . ' </dev/null', $output);
}

function send(string $options, string $from, string $to, ?array &$output = null): int {
    return run('timeout ' . (LOGIN_WAIT * 2) . ' rsync -rt ' . $options . ' -e '
        . escapeshellarg('ssh ' . SSH_OPTIONS . ' -p ' . (int) (setting('DEPLOY_PORT') ?: 22)) . ' '
        . escapeshellarg($from) . ' ' . escapeshellarg(server_name() . ":$to"), $output);
}

/** Copies a folder from the server. */
function fetch(string $from, string $to): int {
    return run('timeout ' . (LOGIN_WAIT * 2) . ' rsync -rt -e '
        . escapeshellarg('ssh ' . SSH_OPTIONS . ' -p ' . (int) (setting('DEPLOY_PORT') ?: 22)) . ' '
        . escapeshellarg(server_name() . ":$from") . ' ' . escapeshellarg($to));
}

function send_scripts(string $base): void {
    if (server('mkdir -p ' . escapeshellarg("$base/build/assets/files/scripts") . ' ' . escapeshellarg("$base/queue") . ' '
            . escapeshellarg("$base/done") . ' ' . escapeshellarg("$base/incoming")
            // The page writes requests and logins here as the web server's user, so those are shared with its group.
            . ' && cd ' . escapeshellarg($base) . ' && mkdir -p outbox/inbox outbox/logins outbox/cancelled'
            . ' && chgrp www-data outbox outbox/inbox outbox/logins && chmod 2750 outbox && chmod 2770 outbox/inbox outbox/logins && chmod 700 outbox/cancelled', $out) !== 0
        || send('--relative' . implode('', array_map(fn($f) => ' ' . escapeshellarg(__DIR__ . "/./$f"), array_slice(SERVER_FILES, 1))),
            __DIR__ . '/./' . SERVER_FILES[0], "$base/build/assets/files/scripts/", $out) !== 0) {
        throw new RuntimeException("Couldn't send the scripts to the server:\n" . implode("\n", $out));
    }
}

/**
 * Tells the server which of its pages this repo no longer has. Notes it has
 * published that aren't recorded here yet are missing too, but aren't stale.
 */
function send_stale_list(string $base): void {
    global $siteDir;
    $web = rtrim(setting('DEPLOY_REMOTE_BASE'), '/');
    if (server('cd ' . escapeshellarg($web) . ' && find . -type f \\( -name "*.html" -o -name "*.md" \\) -not -path "./vendor/*" -not -path "./auth/*" -not -path "./micropub/*"; cd ' . escapeshellarg($base)
            . ' && ls -d done/????-??-??-* 2>/dev/null; true', $files) !== 0) {
        throw new RuntimeException("Couldn't list the server's pages:\n" . implode("\n", $files));
    }
    // Asked for last, so a note released meanwhile is in both lists or neither.
    $released = preg_grep('#^done/#', $files);
    $files = array_diff($files, $released);
    $pending = array_map(fn($name) => 'notes/' . substr($name, 11) . '.html',
        array_merge(array_column(bundles(), 'name'), array_map('basename', $released)));
    $stale = array_filter(array_map(fn($f) => substr($f, 2), $files),
        fn($rel) => !is_file("$siteDir/$rel") && !in_array($rel, $pending, true));
    sort($stale);
    $tmp = tempnam(sys_get_temp_dir(), 'schedule-');
    file_put_contents($tmp, implode("\n", $stale) . "\n");
    $code = send('', $tmp, "$base/stale.txt", $out);
    unlink($tmp);
    if ($code !== 0) {
        throw new RuntimeException("Couldn't send the list of old pages:\n" . implode("\n", $out));
    }
}

function release_command(string $base): string {
    return 'php ' . escapeshellarg("$base/build/assets/files/scripts/release.php") . ' --web=' . escapeshellarg(rtrim(setting('DEPLOY_REMOTE_BASE'), '/'));
}

function bundles_dir(): string {
    git('rev-parse --absolute-git-dir', $out);
    return $out[0] . '/scheduled';
}

/** Notes handed to the server and not recorded here yet: draft path => [name, date, dir], soonest first. */
function bundles(): array {
    $bundles = [];
    foreach (glob(bundles_dir() . '/[0-9]*', GLOB_ONLYDIR) ?: [] as $dir) {
        $path = trim((string) @file_get_contents("$dir/draft-path.txt"));
        $bundles[$path !== '' ? $path : $dir] = ['name' => basename($dir), 'date' => substr(basename($dir), 0, 10), 'dir' => $dir];
    }
    return $bundles;
}

function delete_bundle(string $dir): void {
    if (dirname($dir) === bundles_dir() && is_dir($dir)) {
        run('rm -rf -- ' . escapeshellarg($dir));
    }
}

/** The draft in the vault with this slug, or null if there isn't exactly one. */
function draft_by_slug(string $slug): ?string {
    $found = [];
    foreach (glob(addcslashes(drafts_dir(), '*?[]{}\\') . '/*.md') as $path) {
        if (strtolower(field(parse_frontmatter(split_draft(file_get_contents($path))[0]), 'Note Slug')) === $slug) {
            $found[] = $path;
        }
    }
    return count($found) === 1 ? $found[0] : null;
}

/** A draft's text without what scheduling itself changes, to tell if it was edited after it was sent. */
function draft_content(string $text): string {
    [$lines, $body] = split_draft(ltrim($text, "\u{FEFF}\n "));
    foreach (['Note Status', 'Note Scheduled', 'Note Published', 'Note Type'] as $key) {
        $lines = remove_frontmatter($lines, $key);
    }
    return trim(implode("\n", $lines)) . "\n" . trim($body);
}

/** Marks a draft as scheduled for $date, if it doesn't already say so. */
function mark_scheduled(string $path, string $date): void {
    $fm = parse_frontmatter(split_draft(file_get_contents($path))[0]);
    if (field($fm, 'Note Scheduled') !== $date || strcasecmp(field($fm, 'Note Status'), 'Scheduled') !== 0) {
        edit_draft($path, fn(array $lines) => set_frontmatter(
            set_frontmatter($lines, 'Note Status', 'Scheduled'), 'Note Scheduled', $date, false));
    }
}

function mark_drafting(string $path): void {
    $fm = parse_frontmatter(split_draft(file_get_contents($path))[0]);
    edit_draft($path, function (array $lines) use ($fm): array {
        $lines = remove_frontmatter($lines, 'Note Scheduled');
        return strcasecmp(field($fm, 'Note Status'), 'Scheduled') === 0
            ? set_frontmatter($lines, 'Note Status', 'Drafting') : $lines;
    });
}

/**
 * Matches the copies here, and the drafts' dates, to the server's queue: notes sent,
 * moved or cancelled from the Outbox page. Returns the notes the server has published
 * that aren't recorded here yet, as [draft path, bundle, released.json]. Null if the
 * server can't be reached.
 */
function match_server(): ?array {
    global $siteDir;
    $base = server_base();
    $cmd = 'cd ' . escapeshellarg($base) . ' || exit 1; exec 9>lock; flock 9; '
        . 'for d in queue/????-??-??-* done/????-??-??-*; do [ -d "$d" ] || continue; '
        . 'sum=-; [ -f "$d/draft.md" ] && sum=$(sha1sum < "$d/draft.md" | cut -c1-40); '
        . 'echo "$d $sum $(cat "$d/released.json" 2>/dev/null)"; done; '
        . 'for f in outbox/cancelled/*; do [ -f "$f" ] && echo "$f"; done; echo end';
    if (server($cmd, $out) !== 0 || end($out) !== 'end') {
        return null;
    }
    $sitemap = file_get_contents("$siteDir/sitemap.xml");
    $remote = [];
    $cancelled = [];
    foreach ($out as $line) {
        if (preg_match('#^(queue|done)/((\d{4}-\d{2}-\d{2})-([a-z0-9-]+)) (-|[0-9a-f]{40})(?: (.*))?$#', $line, $m)) {
            // Anything already in this repo's sitemap has been recorded.
            if ($m[1] === 'queue' || !str_contains($sitemap, "<loc>https://zacharykai.net/notes/$m[4]</loc>")) {
                $remote[$m[4]] = ['done' => $m[1] === 'done', 'name' => $m[2], 'date' => $m[3], 'sum' => $m[5], 'released' => json_decode($m[6] ?? '', true)];
            }
        } elseif (preg_match('#^outbox/cancelled/([a-z0-9-]+)$#', $line, $m)) {
            $cancelled[] = $m[1];
        }
    }

    $local = [];
    foreach (bundles() as $path => $b) {
        $local[substr($b['name'], 11)] = $b + ['path' => $path];
    }
    $released = [];
    foreach ($remote as $slug => $r) {
        $dir = bundles_dir() . '/' . $r['name'];
        $b = $local[$slug] ?? null;
        // The server keeps the text only of notes sent from the page. If that isn't the text here, it's newer.
        if ($r['sum'] !== '-' && (!$b || sha1_file("{$b['dir']}/draft.md") !== $r['sum'])) {
            $tmp = bundles_dir() . '/new';
            delete_bundle($tmp);
            @mkdir($tmp, 0700, true);
            if (fetch("$base/" . ($r['done'] ? 'done' : 'queue') . "/{$r['name']}/", "$tmp/") !== 0
                || !is_file("$tmp/draft.md") || sha1_file("$tmp/draft.md") !== $r['sum']) {
                delete_bundle($tmp);
                return null; // cut off, or it changed meanwhile; the next run gets it
            }
            file_put_contents("$tmp/draft-path.txt", draft_by_slug($slug) . "\n");
            if ($b) {
                delete_bundle($b['dir']);
            }
            rename($tmp, $dir);
            say("From the Outbox: {$r['name']}");
        } elseif (!$b && !$r['done']) {
            say("The server has {$r['name']}, but there's no copy of its text here.");
            continue;
        } elseif (!$b) {
            hold('Note not recorded', "The server has {$r['name']}, but its text isn't there or here. Record it by hand.");
        } elseif ($b['dir'] !== $dir) {
            rename($b['dir'], $dir);
            say("Moved to {$r['date']}: $slug");
        }
        $path = trim(file_get_contents("$dir/draft-path.txt"));
        if (!is_file($path)) {
            $path = (string) draft_by_slug($slug); // renamed, or it hadn't synced from the phone yet
            file_put_contents("$dir/draft-path.txt", "$path\n");
        }
        if ($r['done']) {
            $released[] = [$path, ['name' => $r['name'], 'date' => $r['date'], 'dir' => $dir], $r['released'] ?? []];
        } elseif ($path !== '') {
            mark_scheduled($path, $r['date']);
        }
    }

    foreach (array_diff_key($local, $remote) as $slug => $b) {
        if (str_contains($sitemap, "<loc>https://zacharykai.net/notes/$slug</loc>")) {
            delete_bundle($b['dir']);
        } elseif (in_array((string) $slug, $cancelled, true)) {
            if (is_file($b['path'])) {
                mark_drafting($b['path']);
            }
            delete_bundle($b['dir']);
            say("Cancelled from the Outbox: $slug");
        } else {
            hold('Scheduled note missing', "{$b['name']} is neither waiting nor published on the server. Schedule it again, or cancel it.");
        }
    }
    if ($cancelled) {
        server('cd ' . escapeshellarg("$base/outbox/cancelled") . ' && rm -f -- ' . implode(' ', array_map('escapeshellarg', $cancelled)));
    }
    return $released;
}

/** Matches the server, commits every note it has published since the last time, then ships. */
function sync(bool $ship): void {
    global $siteDir;
    $base = server_base();
    $released = match_server();
    if ($released === null) {
        if ($ship && !array_filter(bundles(), fn($b) => $b['date'] <= $GLOBALS['today'])) {
            say('Can\'t reach the server. Nothing is known to be due, so this waits for the next run.');
            exit(0);
        }
        hold('Can\'t reach the server', 'It may have published a note. Check you\'re online and your SSH agent is unlocked; it\'s recorded on the next run.');
    }
    if (!$released) {
        return;
    }
    if ($ship && run('GIT_SSH_COMMAND=' . escapeshellarg('ssh ' . SSH_OPTIONS) . ' timeout ' . LOGIN_WAIT
            . ' git -C ' . escapeshellarg($siteDir) . ' ls-remote origin HEAD', $out) !== 0) {
        hold('Published, not committed yet', 'Can\'t log in to the git remote. It tries again on the next run.');
    }
    $clean = nothing_unshipped();
    usort($released, fn($a, $b) => [$a[2]['date'] ?? '', (int) ($a[2]['issue'] ?? 0)] <=> [$b[2]['date'] ?? '', (int) ($b[2]['issue'] ?? 0)]);
    foreach ($released as [$path, $b, $r]) {
        if (!isset($r['slug'], $r['date'])) {
            hold('Note not recorded', "The server's record of {$b['name']} can't be read.");
        }
        $gone = !is_file($path);
        $edited = !$gone && draft_content(file_get_contents($path)) !== draft_content(file_get_contents("{$b['dir']}/draft.md"));
        $options = '--released=' . escapeshellarg($b['dir']) . ' --date=' . escapeshellarg($r['date'])
            . ($r['issue'] !== null ? ' --issue=' . (int) $r['issue'] : '');
        if (publish($gone ? "{$b['dir']}/draft.md" : $path, $options, $out) !== 0) {
            say(implode("\n", $out));
            $why = preg_grep('/^Error: /', $out);
            hold("Live, but not committed: {$r['slug']}", $why ? substr(end($why), 7) : 'See the log for why.');
        }
        if ($gone) {
            say("No single draft in the drafts folder has the slug {$r['slug']}, so its frontmatter wasn't updated.");
        }
        delete_bundle($b['dir']);
        // The server only kept the text so it could be recorded.
        server('rm -f -- ' . escapeshellarg("$base/done/{$b['name']}/draft.md"));
        say("Recorded {$r['slug']}, published by the server on {$r['date']}." . ($edited ? ' The draft has been edited since it was sent; what went live is the older text.' : ''));
        notify('Published by the server', "https://zacharykai.net/notes/{$r['slug']}" . ($edited ? "\nYour draft has newer edits that aren't live." : ''));
    }
    if (!$ship) {
        return;
    }
    if (!$clean) {
        hold('Recorded, not pushed', 'Other commits were already waiting to ship. Ship them when they\'re ready.');
    }
    $code = run(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/ship.php'), $out);
    say(implode("\n", $out));
    if ($code === 1) {
        hold('Recorded, not shipped', 'The note is live and committed, but the ship failed. Run ship.php to finish.');
    }
}

/** Takes a note back from the server, unless it has gone out already. */
function withdraw(array $bundle): void {
    $base = server_base();
    $code = server('cd ' . escapeshellarg($base) . ' && flock lock sh -c ' . escapeshellarg(
        'for d in done/????-??-??-"$1"; do if [ -d "$d" ]; then exit 9; fi; done; rm -rf -- queue/????-??-??-"$1"') . ' sh ' . escapeshellarg(substr($bundle['name'], 11)), $out);
    if ($code === 9) {
        fail('The server has already published that note. Run schedule --sync to record it.');
    }
    if ($code !== 0) {
        fail("Couldn't take it back from the server, so nothing has changed:\n" . implode("\n", $out));
    }
    delete_bundle($bundle['dir']);
}

/** Renders the draft and puts it in the server's queue. */
function hand_over(string $path, string $date): void {
    $base = server_base();
    $tmp = bundles_dir() . '/new';
    delete_bundle($tmp);
    @mkdir($tmp, 0700, true);
    if (publish($path, '--bundle=' . escapeshellarg($tmp), $out) !== 0) {
        throw new RuntimeException(implode("\n", $out));
    }
    $name = $date . '-' . json_decode(file_get_contents("$tmp/meta.json"), true)['slug'];
    send_scripts($base);
    send_stale_list($base);
    // It arrives beside the queue and moves in whole, so a cut-off upload is never published.
    if (send('--delete --exclude=/draft.md --exclude=/draft-path.txt --exclude=/originals', "$tmp/", "$base/incoming/$name/", $out) !== 0
        || server('cd ' . escapeshellarg($base) . ' && flock lock sh -c ' . escapeshellarg('rm -rf -- queue/????-??-??-"$2"; rm -f -- "outbox/cancelled/$2"; mv -T "incoming/$1" "queue/$1"')
            . ' sh ' . escapeshellarg($name) . ' ' . escapeshellarg(substr($name, 11)), $out) !== 0) {
        throw new RuntimeException("Couldn't send it to the server:\n" . implode("\n", $out));
    }
    rename($tmp, bundles_dir() . "/$name");
}

/** True if the only commits since the last deploy touch scripts, which never deploy. */
function nothing_unshipped(): bool {
    return git('diff --quiet ' . LIVE_REF . ' HEAD -- . ' . escapeshellarg(':(exclude)assets/files/scripts')) === 0;
}

/** One run at a time. Held until the script ends. */
function lock(): bool {
    static $lock;
    $lock = fopen(state_file() . '.lock', 'c');
    return $lock && flock($lock, LOCK_EX | LOCK_NB);
}

// ---------------------------------------------------------------------------
// Arguments
// ---------------------------------------------------------------------------

$flags = [];
$args = [];
foreach (array_slice($argv, 1) as $arg) {
    if (!str_starts_with($arg, '-')) {
        $args[] = $arg;
    } elseif (in_array($arg, ['--run', '--dry-run', '--cancel', '--server', '--sync', '--no-ship', '--install-server'], true)) {
        $flags[] = $arg;
    } else {
        fail("Unknown option: $arg");
    }
}
$usage = 'Usage: schedule [draft.md YYYY-MM-DD | --cancel draft.md | --run [--dry-run] | --sync [--no-ship] | --install-server]';
$mode = match (true) {
    !$flags && !$args => 'list',
    in_array($flags, [[], ['--server']], true) && count($args) === 2 => 'add',
    $flags === ['--install-server'] && !$args => 'install',
    in_array($flags, [['--sync'], ['--sync', '--no-ship']], true) && !$args => 'sync',
    $flags === ['--cancel'] && count($args) === 1 => 'cancel',
    in_array($flags, [['--run'], ['--run', '--dry-run'], ['--dry-run', '--run']], true) && !$args => 'run',
    default => fail($usage),
};

// ---------------------------------------------------------------------------
// List, add, cancel
// ---------------------------------------------------------------------------

if ($mode !== 'list' && !lock()) {
    // The timer comes round again; anything typed by hand should say it didn't happen.
    say('Another run is still going. Try again in a minute.');
    exit($mode === 'run' ? 0 : 1);
}

if ($mode === 'install') {
    $base = server_base();
    try {
        send_scripts($base);
        send_stale_list($base);
    } catch (RuntimeException $e) {
        fail($e->getMessage());
    }
    say('The server has the current scripts. Checking it builds the same site as this one...');
    $code = server(release_command($base) . ' --check --tz=' . escapeshellarg(date_default_timezone_get()), $out);
    say(implode("\n", $out));
    if (server('crontab -l | grep -F ' . escapeshellarg("$base/build/") . ' | grep -v "^ *#"', $out) !== 0) {
        say("\nIt won't publish anything until this line is in the server's crontab (crontab -e):\n");
        say('17 * * * * ' . release_command($base) . ' >> ' . escapeshellarg("$base/release.log") . ' 2>&1');
    }
    if (server('crontab -l | grep -F outbox-run.php | grep -v "^ *#"', $out) !== 0) {
        say("\nThe Outbox page won't do anything until this line is there too, with the address to email when a note can't go live:\n");
        say('*/5 * * * * ' . str_replace('release.php', 'outbox-run.php', release_command($base)) . ' --email=<address> >> '
            . escapeshellarg("$base/outbox.log") . ' 2>&1');
    }
    exit($code === 0 ? 0 : 1);
}

if ($mode === 'sync') {
    sync(!in_array('--no-ship', $flags, true));
    exit(0);
}

if ($mode === 'list') {
    $bundles = bundles();
    $queue = queue();
    say($queue ? 'Scheduled:' : 'Nothing is scheduled.');
    foreach ($queue as $q) {
        $note = !is_date($q['date']) ? '  (not a YYYY-MM-DD date, so it will never publish)'
            : ($q['date'] <= $today ? '  (due)' : '');
        if ($b = $bundles[$q['path']] ?? null) {
            $note .= '  (on the server' . (draft_content(file_get_contents($q['path'])) !== draft_content(file_get_contents("{$b['dir']}/draft.md"))
                ? ', but the draft has changed since: schedule it again to send the new text' : '') . ')';
        }
        say("  {$q['date']}  {$q['title']}$note");
        say('              ' . basename($q['path']));
    }
    exit(0);
}

if ($mode === 'cancel' || $mode === 'add') {
    // The Outbox page may have moved, replaced or cancelled it since the last run.
    if (match_server() === null) {
        fail('Can\'t reach the server, so nothing has changed. Check you\'re online and your SSH agent is unlocked.');
    }
}

if ($mode === 'cancel') {
    $path = find_draft($args[0]);
    $fm = parse_frontmatter(split_draft(file_get_contents($path))[0]);
    if (field($fm, 'Note Scheduled') === '') {
        fail('That draft isn\'t scheduled.');
    }
    if ($b = bundles()[$path] ?? null) {
        withdraw($b);
    }
    mark_drafting($path);
    say('Cancelled: ' . basename($path) . ' is back to a draft.');
    exit(0);
}

if ($mode === 'add') {
    $path = find_draft($args[0]);
    $date = $args[1];
    if (!is_date($date)) {
        fail("Not a YYYY-MM-DD date: $date");
    }
    if ($date <= $today) {
        fail("$date isn't in the future. To publish now, use publish.php.");
    }
    $fm = parse_frontmatter(split_draft(file_get_contents($path))[0]);
    if (field($fm, 'Note URL') !== '' && field($fm, 'Note Published') !== '') {
        fail('That note is already published. Only new notes can be scheduled.');
    }
    if (field($fm, 'Note Published') !== '') {
        fail('Clear Note Published first: it would backdate the note.');
    }
    if (publish($path, '--dry-run', $out) !== 0) {
        fail("The draft isn't ready to publish:\n" . implode("\n", $out));
    }
    if (preg_grep('/^\s+(Section|Tags):.*\(new(:| group)/', $out)) {
        fail("The draft uses a new tag or group, which publish has to ask you about. Use an existing one:\n"
            . implode("\n", preg_grep('/^\s+(Section|Tags):/', $out)));
    }
    if (preg_grep('/^Updating:/', $out)) {
        fail('That note already exists on the site. Only new notes can be scheduled.');
    }
    if ($b = bundles()[$path] ?? null) {
        withdraw($b);
    }
    $original = file_get_contents($path);
    mark_scheduled($path, $date);
    try {
        hand_over($path, $date);
    } catch (RuntimeException $e) {
        delete_bundle(bundles_dir() . '/new');
        file_put_contents($path, $original);
        if ($b) {
            mark_drafting($path);
        }
        fail($e->getMessage() . ($b ? "\nThe server's earlier copy was withdrawn, so the note isn't scheduled now." : ''));
    }
    say('Scheduled for ' . date('l j F Y', strtotime($date)) . ': ' . (field($fm, 'Note Title') ?: basename($path)));
    say('The server publishes this text, with this machine on or off. If you edit the draft, schedule it again.');
    exit(0);
}

// ---------------------------------------------------------------------------
// Run: what the timer does
// ---------------------------------------------------------------------------

if (in_array('--dry-run', $flags, true)) {
    $due = array_filter(bundles(), fn($b) => $b['date'] <= $today);
    say($due ? 'Would ask the server about: ' . implode(', ', array_column($due, 'name')) : 'Nothing is due.');
    exit(0);
}
sync(true);

// A date typed into a draft by hand does nothing until the draft is handed over.
$handedOver = bundles();
foreach (queue() as $q) {
    if (!isset($handedOver[$q['path']]) && is_date($q['date']) && $q['date'] <= $today) {
        hold("Not scheduled: {$q['title']}", "It says {$q['date']}, but the server doesn't have it. Run schedule on it, or send it from the Outbox.");
    }
}
say('Up to date with the server.');
