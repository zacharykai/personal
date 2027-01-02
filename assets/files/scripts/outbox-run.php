#!/usr/bin/env php
<?php
/**
 * outbox-run.php
 * Runs on the server, from cron, every five minutes. Carries out what was
 * confirmed on the Outbox page: publishes a note now, or schedules, moves or
 * cancels one in release.php's queue. The page itself only leaves requests.
 *
 * Each draft is checked and rendered again here. A note that can't go live is
 * emailed and shown on the page. It also emails when a scheduled note is late.
 *
 * Usage:
 *   php outbox-run.php --web=<web root> [--email=<address>]
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/outbox-lib.php';

date_default_timezone_set(OUTBOX_ZONE);

const RESULTS_KEPT = 10;
const GRACE_HOURS = 2; // after a scheduled note's own hourly turn

$opts = getopt('', ['web:', 'email:']);
$web = rtrim((string) ($opts['web'] ?? ''), '/');
$base = dirname(__DIR__, 4);
$box = "$base/outbox";
if (!is_file("$web/sitemap.xml") || !is_dir("$base/queue") || !is_dir("$box/inbox")) {
    fwrite(STDERR, "Run the copy schedule.php installed, with --web=<web root>.\n");
    exit(1);
}

$turn = fopen("$box/lock", 'c');
if (!flock($turn, LOCK_EX | LOCK_NB)) {
    exit(0); // the last run is still going
}

$state = json_decode((string) @file_get_contents("$box/state.json"), true) ?: [];
$results = $state['results'] ?? [];
$told = $state['told'] ?? [];

function out(string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
}

function email(string $subject, string $body): void {
    global $opts;
    $to = (string) ($opts['email'] ?? '');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return;
    }
    $mail = popen('msmtp ' . escapeshellarg($to) . ' 2>&1', 'w');
    fwrite($mail, "To: $to\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\nMIME-Version: 1.0\n"
        . "Content-Type: text/plain; charset=utf-8\n\n$body\n");
    if (pclose($mail) !== 0) {
        out("ERROR Couldn't email: $subject");
    }
}

function result(string $slug, bool $ok, string $msg): void {
    global $results;
    array_unshift($results, ['slug' => $slug, 'ok' => $ok, 'msg' => $msg, 'at' => date('Y-m-d H:i')]);
    $results = array_slice($results, 0, RESULTS_KEPT);
    out(($ok ? '' : 'ERROR ') . "$slug: $msg");
    if (!$ok) {
        email("Outbox: $slug didn't go through", "$msg\n\nhttps://zacharykai.net/outbox/");
    }
}

/** The queue folders for a slug. The date in front is always ten characters, so nothing else matches. */
function waiting(string $slug): array {
    global $base;
    return glob("$base/queue/????-??-??-$slug", GLOB_ONLYDIR) ?: [];
}

/** Runs $do while release.php and the computer are kept out of the queue. */
function with_queue(callable $do): mixed {
    global $base;
    $lock = fopen("$base/lock", 'c');
    flock($lock, LOCK_EX);
    try {
        return $do();
    } finally {
        fclose($lock);
    }
}

function handle(array $r): void {
    global $base, $box, $web;
    $action = $r['action'] ?? '';
    $date = (string) ($r['date'] ?? '');
    $slug = (string) ($r['slug'] ?? '');
    $today = date('Y-m-d');
    if (!preg_match(SLUG_PATTERN, $slug) || !in_array($action, ['publish', 'schedule', 'move', 'cancel'], true)) {
        result('unknown', false, 'A request made no sense, so it was dropped.');
        return;
    }
    if (in_array($action, ['schedule', 'move'], true) && (!outbox_date($date) || $date < $today)) {
        result($slug, false, "The date $date isn't in the future, so nothing changed.");
        return;
    }

    if ($action === 'cancel' || $action === 'move') {
        $done = with_queue(function () use ($action, $slug, $date, $base, $box): bool {
            $dirs = waiting($slug);
            if (!$dirs) {
                return false;
            }
            if ($action === 'move') {
                return $dirs[0] === "$base/queue/$date-$slug" || rename($dirs[0], "$base/queue/$date-$slug");
            }
            touch("$box/cancelled/$slug");
            array_map(remove_dir(...), $dirs);
            return true;
        });
        result($slug, $done, $done
            ? ($action === 'move' ? "Moved to $date." : 'Cancelled.')
            : 'It isn\'t waiting any more, so nothing changed. It may already be live.');
        return;
    }

    $name = ($action === 'publish' ? $today : $date) . "-$slug";
    $tmp = "$base/incoming/outbox-" . bin2hex(random_bytes(4));
    $errors = make_bundle((string) ($r['text'] ?? ''), $web, $tmp);
    if (!$errors && json_decode(file_get_contents("$tmp/meta.json"), true)['slug'] !== $slug) {
        $errors = ['The Slug in the text isn\'t the one that was confirmed.'];
    }
    if ($errors) {
        remove_dir($tmp);
        result($slug, false, "It wasn't " . ($action === 'publish' ? 'published' : 'scheduled') . ":\n- " . implode("\n- ", $errors));
        return;
    }
    @unlink("$tmp/draft-path.txt"); // only means something on the computer
    @rmdir("$tmp/originals");
    $moved = with_queue(function () use ($slug, $name, $tmp, $base, $box): bool {
        if (is_dir("$base/done/$name")) {
            return false;
        }
        array_map(remove_dir(...), waiting($slug));
        @unlink("$box/cancelled/$slug");
        return rename($tmp, "$base/queue/$name");
    });
    if (!$moved) {
        remove_dir($tmp);
        result($slug, false, 'It couldn\'t join the queue. It may already be live.');
        return;
    }
    if ($action === 'schedule') {
        result($slug, true, "Scheduled for $date.");
        return;
    }

    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/release.php') . ' --web=' . escapeshellarg($web)
        . ' --only=' . escapeshellarg($name) . ' 2>&1', $log, $code);
    echo implode("\n", $log) . PHP_EOL;
    if (is_dir("$base/done/$name")) { // this run's release, or the hourly one got there first
        result($slug, true, 'Published.');
        return;
    }
    $why = preg_match('/ERROR (.+)/', implode("\n", $log), $m) ? $m[1] : "The release stopped (code $code).";
    // Once files have started going live, leave it: the hourly run finishes it.
    if (is_file("$base/queue/$name/released.json")) {
        result($slug, false, "It's partly live, and the server tries again each hour from 9am. $why");
        return;
    }
    with_queue(fn() => array_map(remove_dir(...), waiting($slug)));
    result($slug, false, "It wasn't published, and the site is unchanged. Send it again once this is fixed: $why");
}

foreach (glob("$box/inbox/*.json") ?: [] as $file) { // named by time, so oldest first
    $request = json_decode((string) file_get_contents($file), true);
    unlink($file); // first, so a request that crashes this can't be run twice
    try {
        handle(is_array($request) ? $request : []);
    } catch (Throwable $e) {
        result((string) ($request['slug'] ?? 'unknown'), false, 'Something broke: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// What's waiting now, and whether any of it is late
// ---------------------------------------------------------------------------

$list = [];
$dueToday = 0;
foreach (glob("$base/queue/????-??-??-*", GLOB_ONLYDIR) ?: [] as $dir) {
    $name = basename($dir);
    $meta = json_decode((string) @file_get_contents("$dir/meta.json"), true) ?: [];
    $date = substr($name, 0, 10);
    $list[] = ['slug' => substr($name, 11), 'date' => $date, 'title' => $meta['title'] ?? $name];
    if ($date > date('Y-m-d')) {
        continue;
    }
    $dueToday++;
    $late = $date < date('Y-m-d') ? (int) date('G') >= 9 + GRACE_HOURS : (int) date('G') >= 9 + $dueToday + GRACE_HOURS;
    if ($late && !in_array($name, $told, true)) {
        $told[] = $name;
        result(substr($name, 11), false, "It was due on $date and isn't live yet. The server's release.log says why.");
    }
}
$told = array_values(array_filter($told, fn($name) => is_dir("$base/queue/$name")));

$json = json_encode(['updated' => time(), 'waiting' => $list, 'results' => $results, 'told' => $told],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
file_put_contents("$box/state.json.tmp", $json . "\n");
chmod("$box/state.json.tmp", 0640);
rename("$box/state.json.tmp", "$box/state.json");
