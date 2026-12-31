#!/usr/bin/env php
<?php
/**
 * schedule.php
 * Queues a finished draft to publish on a later date. The date lives in the
 * draft's own frontmatter (Note Scheduled: YYYY-MM-DD, Note Status: Scheduled);
 * there is no separate queue. A timer runs `--run` through the day, which hands
 * a due draft to publish.php --yes.
 *
 * Usage:
 *   php assets/files/scripts/schedule.php                        list what's queued
 *   php assets/files/scripts/schedule.php draft.md 2027-01-08    queue, or move the date
 *   php assets/files/scripts/schedule.php draft.md 2027-01-08 --server
 *                                                                have the server publish it
 *   php assets/files/scripts/schedule.php --cancel draft.md      back to Drafting
 *   php assets/files/scripts/schedule.php --run [--dry-run]      publish what's due
 *   php assets/files/scripts/schedule.php --sync [--no-ship]     record what the server published
 *   php assets/files/scripts/schedule.php --install-server       set up or update the server's copy
 *
 * A date can hold any number of drafts, and --run publishes everything that's
 * due, oldest date first and then by filename. If the machine was off on the
 * day, the notes go out on the next run, dated the day they really went live.
 * If one can't publish, the run stops there and the rest wait for the next.
 *
 * --run changes nothing and tries again next time when it can't log in to
 * origin or the server (offline, or the SSH agent is locked or its prompt went
 * unanswered), or when commits that haven't been
 * deployed are waiting, since publishing would send those out too. Problems
 * show as a desktop notification, once a day for each.
 *
 * With --server the note is rendered now and sent to the server, where
 * release.php puts it live on the day even if this machine is off. The text is
 * fixed at that point: after editing the draft, run the same command again. The
 * server has no git and no keys, so the commit and pushes wait for the next
 * --sync, which --run and publish.php do first. A copy of each bundle stays in
 * .git/scheduled/ until then, and that copy is what marks a draft as the server's.
 *
 * --server needs RELEASE_BASE in .env (a folder on the server outside the web
 * root) as well as deploy.php's DEPLOY_* settings.
 *
 * Needs DRAFTS_DIR in the site's .env: the folder of drafts, searched
 * without its subfolders. Only drafts in it can be scheduled.
 *
 * Exit codes: 0 done or nothing to do, 1 a problem, 2 live but a push failed.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/draft-lib.php';
require_once __DIR__ . '/time-lib.php';

use_local_timezone();
putenv('SCHEDULE_RUN=1'); // tells publish.php that this script does the syncing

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
const SERVER_FILES = ['release.php', 'release-lib.php', 'issue-lib.php', 'sitebuild.php', 'footer-lib.php', 'time-lib.php', 'templates/footer.html'];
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

function send_scripts(string $base): void {
    if (server('mkdir -p ' . escapeshellarg("$base/build/assets/files/scripts") . ' ' . escapeshellarg("$base/queue") . ' '
            . escapeshellarg("$base/done") . ' ' . escapeshellarg("$base/incoming"), $out) !== 0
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
    if (server('cd ' . escapeshellarg($web) . ' && find . -type f \\( -name "*.html" -o -name "*.md" \\) -not -path "./vendor/*" -not -path "./auth/*" -not -path "./micropub/*"', $files) !== 0) {
        throw new RuntimeException("Couldn't list the server's pages:\n" . implode("\n", $files));
    }
    $pending = array_map(fn($b) => 'notes/' . substr($b['name'], 11) . '.html', bundles());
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
        $bundles[trim(file_get_contents("$dir/draft-path.txt"))]
            = ['name' => basename($dir), 'date' => substr(basename($dir), 0, 10), 'dir' => $dir];
    }
    return $bundles;
}

function delete_bundle(string $dir): void {
    if (dirname($dir) === bundles_dir() && is_dir($dir)) {
        run('rm -rf -- ' . escapeshellarg($dir));
    }
}

/** Commits every note the server has published since the last time, then ships. */
function sync(bool $ship): void {
    global $siteDir, $today;
    $due = array_filter(bundles(), fn($b) => $b['date'] <= $today);
    if (!$due) {
        return;
    }
    $base = server_base();
    $cmd = 'cd ' . escapeshellarg($base) . ' || exit 1';
    foreach ($due as $b) {
        $n = escapeshellarg($b['name']);
        $cmd .= "; echo $n \"$(cat done/$n/released.json 2>/dev/null || { [ -d queue/$n ] && echo waiting; } || echo missing)\"";
    }
    if (server($cmd, $out) !== 0) {
        hold('Can\'t reach the server', 'It may have published a scheduled note. Check you\'re online and your SSH agent is unlocked; the note is recorded on the next run.');
    }
    $answers = [];
    foreach ($out as $line) {
        [$name, $answer] = explode(' ', $line, 2) + [1 => ''];
        $answers[$name] = $answer;
    }
    $released = [];
    foreach ($due as $path => $b) {
        $answer = $answers[$b['name']] ?? 'missing';
        $r = json_decode($answer, true);
        if (is_array($r)) {
            $released[] = [$path, $b, $r];
        } elseif ($answer === 'missing') {
            hold('Scheduled note missing', "{$b['name']} is neither waiting nor published on the server. Schedule it again, or cancel it.");
        } elseif ($b['date'] < $today) {
            // The server releases one note per hourly run, so a short wait can be a queue. Longer is a fault.
            say("The server hasn't published {$b['name']} yet.");
            if ($b['date'] < date('Y-m-d', strtotime("$today -2 days"))) {
                hold('Scheduled note is late', "The server hasn't published {$b['name']}. Its release.log says why.");
            }
        }
    }
    if (!$released) {
        return;
    }
    if ($ship && run('GIT_SSH_COMMAND=' . escapeshellarg('ssh ' . SSH_OPTIONS) . ' timeout ' . LOGIN_WAIT
            . ' git -C ' . escapeshellarg($siteDir) . ' ls-remote origin HEAD', $out) !== 0) {
        hold('Published, not committed yet', 'Can\'t log in to the git remote. It tries again on the next run.');
    }
    $clean = nothing_unshipped();
    usort($released, fn($a, $b) => [$a[2]['date'], (int) $a[2]['issue']] <=> [$b[2]['date'], (int) $b[2]['issue']]);
    foreach ($released as [$path, $b, $r]) {
        $gone = !is_file($path);
        $options = '--released=' . escapeshellarg($b['dir']) . ' --date=' . escapeshellarg($r['date'])
            . ($r['issue'] !== null ? ' --issue=' . (int) $r['issue'] : '');
        if (publish($gone ? "{$b['dir']}/draft.md" : $path, $options, $out) !== 0) {
            say(implode("\n", $out));
            $why = preg_grep('/^Error: /', $out);
            hold("Live, but not committed: {$r['slug']}", $why ? substr(end($why), 7) : 'See the log for why.');
        }
        if ($gone) {
            say("The draft has moved from $path, so its frontmatter wasn't updated.");
        }
        delete_bundle($b['dir']);
        say("Recorded {$r['slug']}, published by the server on {$r['date']}.");
        notify('Published by the server', "https://zacharykai.net/notes/{$r['slug']}");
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
        'if [ -d "done/$1" ]; then exit 9; fi; rm -rf -- "queue/$1"') . ' sh ' . escapeshellarg($bundle['name']), $out);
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
        || server('cd ' . escapeshellarg($base) . ' && flock lock sh -c ' . escapeshellarg('mv -T "incoming/$1" "queue/$1"')
            . ' sh ' . escapeshellarg($name), $out) !== 0) {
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
$usage = 'Usage: schedule [draft.md YYYY-MM-DD [--server] | --cancel draft.md | --run [--dry-run] | --sync [--no-ship] | --install-server]';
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
            $note .= '  (on the server' . (file_get_contents($q['path']) !== file_get_contents("{$b['dir']}/draft.md")
                ? ', but the draft has changed since: schedule it again to send the new text' : '') . ')';
        }
        say("  {$q['date']}  {$q['title']}$note");
        say('              ' . basename($q['path']));
    }
    exit(0);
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
    edit_draft($path, function (array $lines) use ($fm): array {
        $lines = remove_frontmatter($lines, 'Note Scheduled');
        return strcasecmp(field($fm, 'Note Status'), 'Scheduled') === 0
            ? set_frontmatter($lines, 'Note Status', 'Drafting') : $lines;
    });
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
    $toServer = $flags === ['--server'];
    if ($toServer) {
        server_base();
    }
    if ($b = bundles()[$path] ?? null) {
        withdraw($b);
    }
    $original = file_get_contents($path);
    edit_draft($path, fn(array $lines) => set_frontmatter(
        set_frontmatter($lines, 'Note Status', 'Scheduled'), 'Note Scheduled', $date, false));
    if ($toServer) {
        try {
            hand_over($path, $date);
        } catch (RuntimeException $e) {
            delete_bundle(bundles_dir() . '/new');
            file_put_contents($path, $b ? preg_replace(['/^Note Scheduled:.*\n/m', '/^(Note Status:\s*(?:\n\s*-\s*)?)Scheduled\s*$/m'], ['', '$1Drafting'], $original) : $original);
            fail($e->getMessage() . ($b ? "\nThe server's earlier copy was withdrawn, so the note isn't scheduled now." : ''));
        }
    }
    say('Scheduled for ' . date('l j F Y', strtotime($date)) . ': ' . (field($fm, 'Note Title') ?: basename($path)));
    say($toServer ? 'The server publishes this text, with this machine on or off. If you edit the draft, schedule it again.'
        : 'It publishes as the draft reads on the day, so you can keep editing it.');
    exit(0);
}

// ---------------------------------------------------------------------------
// Run: publish every draft that's due, oldest first
// ---------------------------------------------------------------------------

$dryRun = in_array('--dry-run', $flags, true);

if (!$dryRun) {
    sync(true);
}

$due = array_values(array_filter(array_filter(queue(), fn($q) => !isset(bundles()[$q['path']])),
    fn($q) => is_date($q['date']) && $q['date'] <= $today));
if (!$due) {
    say('Nothing is due.');
    exit(0);
}
foreach ($due as $q) {
    say("Due: {$q['title']} ({$q['date']})");
}
$titles = implode(', ', array_column($due, 'title'));

// Scripts never deploy, so waiting commits that only touch them don't matter.
if (!nothing_unshipped()) {
    hold("On hold: $titles", 'The site has commits that aren\'t deployed yet. Ship them, and this publishes on the next run.');
}
if ($dryRun) {
    foreach ($due as $q) {
        publish($q['path'], '--dry-run', $out);
        say(implode("\n", $out));
    }
    exit(0);
}

// Try both logins before publish commits anything. An SSH agent may ask the
// user to approve each use of a key, so say what the prompt is for, and wait.
if ((state()['asked'] ?? '') !== $today) {
    notify("Publishing soon: $titles", 'If your SSH agent asks, approve it so this can go out.');
    set_state(['asked' => $today]);
}
$hint = 'Check you\'re online and your SSH agent is unlocked, and approve it if it asks. It tries again on the next run.';
if (run('GIT_SSH_COMMAND=' . escapeshellarg('ssh -o BatchMode=yes -o ConnectTimeout=15')
    . ' timeout ' . LOGIN_WAIT . ' git -C ' . escapeshellarg($siteDir) . ' ls-remote origin HEAD', $out) !== 0) {
    hold("On hold: $titles", "Can't log in to the git remote. $hint");
}
if (run('timeout ' . LOGIN_WAIT . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$siteDir/deploy.php") . ' --check', $out) !== 0) {
    hold("On hold: $titles", "Can't log in to the server. $hint");
}

$exit = 0;
foreach ($due as $q) {
    // A deploy that stopped partway, or a commit made meanwhile, holds the rest back.
    if (!nothing_unshipped()) {
        hold("On hold: {$q['title']}", 'The site has commits that aren\'t deployed yet. Ship them, and this publishes on the next run.');
    }
    $code = publish($q['path'], '--yes', $out);
    say(implode("\n", $out));

    $fm = parse_frontmatter(split_draft(file_get_contents($q['path']))[0]);
    if (strcasecmp(field($fm, 'Note Status'), 'Published') !== 0) {
        $why = preg_grep('/^Error: /', $out);
        hold("Couldn't publish: {$q['title']}", $why ? substr(end($why), 7) : 'See the log for why.');
    }
    if ($code === 1) {
        hold("Not live yet: {$q['title']}", 'It\'s committed, but the deploy failed. Run ship.php to finish.');
    }
    notify("Published: {$q['title']}", field($fm, 'Note URL') . ($code === 2 ? ' (a push failed; the next ship retries it)' : ''));
    $exit = max($exit, $code);
}
exit($exit);
