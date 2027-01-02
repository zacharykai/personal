<?php
/**
 * The Outbox: a private page for sending a draft to the site from any device.
 * Paste a whole note or pick its .md file, check the preview, then publish or
 * schedule it. Nothing here changes the site: a confirmed note goes into an inbox
 * outside the web root, and outbox-run.php (see assets/files/scripts/) does the rest.
 *
 * outbox/config.php (not in git) returns ['base' => <release.php's folder>].
 * The password is the site's own login, from auth/config.php.
 */

declare(strict_types=1);

const LOGIN_DAYS = 30;
const LOGIN_TRIES = 10; // wrong passwords allowed in each LOGIN_WINDOW, from everyone
const LOGIN_WINDOW = 900;
const COOKIE = '__Host-outbox';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin'); // no-referrer would make browsers send these forms with no Origin
header('X-Content-Type-Options: nosniff');
// Drafts can hold raw HTML, so no scripts run here, in the page or its preview. The
// preview's sandbox is same-origin only so that it can load the site's stylesheet.
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; font-src 'self'; img-src 'self' https: data:; "
    . "frame-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$base = is_file(__DIR__ . '/config.php') ? rtrim((require __DIR__ . '/config.php')['base'] ?? '', '/') : '';
$web = dirname(__DIR__);
if ($base === '' || !is_file("$base/build/assets/files/scripts/outbox-lib.php") || !is_dir("$base/outbox/inbox")) {
    http_response_code(503);
    exit('The Outbox isn\'t set up.');
}
require_once "$base/build/assets/files/scripts/outbox-lib.php";
date_default_timezone_set(OUTBOX_ZONE);
umask(0007);

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

function post(string $key): string {
    return is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
}

function nice_date(string $ymd): string {
    return date('l j F Y', strtotime($ymd));
}

function page(string $title, string $body): never {
    echo '<!DOCTYPE html>
<html lang="en-US">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <link rel="shortcut icon" href="/assets/icon.ico" type="image/x-icon">
        <link rel="stylesheet" href="/assets/style.css">
        <title>' . h($title) . ' | Outbox</title>
        <style>
            .outbox { max-width: 44rem; margin: 0 auto; padding: 1rem; }
            .outbox textarea { width: 100%; box-sizing: border-box; min-height: 14rem; }
            .outbox :is(input, button) { max-width: 100%; font-size: 1rem; }
            .outbox :is(button, input[type="date"], input[type="password"], summary) { min-height: 2.75rem; }
            .outbox input:is([type="date"], [type="password"]) { display: block; margin: 0.25rem 0 1rem; }
            .outbox form { max-width: none; }
            .outbox iframe { width: 100%; height: 70vh; border: 1px solid; background: #fff; }
            .outbox .notice { border-left: 0.3rem solid; padding-left: 0.8rem; white-space: pre-line; overflow-wrap: anywhere; }
        </style>
    </head>
    <body>
        <main class="outbox">
            <h1>' . h($title) . '</h1>
' . $body . '
        </main>
    </body>
</html>
';
    exit;
}

function notice(string $msg): string {
    return '<p class="notice" role="status">' . h($msg) . "</p>\n";
}

// ---------------------------------------------------------------------------
// Login
// ---------------------------------------------------------------------------

/** The site login's password hash. auth/config.php keeps it in a plain variable. */
function password_hash_for_site(): string {
    global $web;
    require "$web/auth/config.php";
    return (string) ($passwordHash ?? '');
}

/** The remembered login's file, or null if this device isn't logged in. */
function login_file(string $token): ?string {
    global $base;
    return preg_match('/\A[0-9a-f]{64}\z/', $token) ? "$base/outbox/logins/" . hash('sha256', $token) : null;
}

/** Counts wrong passwords in the last LOGIN_WINDOW, adding one if $add. */
function failures(bool $add): int {
    global $base;
    $f = fopen("$base/outbox/logins/failures", 'c+');
    flock($f, LOCK_EX);
    $times = array_filter(explode("\n", (string) stream_get_contents($f)), fn($t) => (int) $t > time() - LOGIN_WINDOW);
    if ($add) {
        $times[] = (string) time();
    }
    ftruncate($f, 0);
    rewind($f);
    fwrite($f, implode("\n", $times));
    fclose($f);
    return count($times);
}

function set_login_cookie(string $value, int $expires): void {
    setcookie(COOKIE, $value, ['expires' => $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
}

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($isPost && $origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . $_SERVER['HTTP_HOST'], PHP_URL_HOST)) {
    http_response_code(403);
    page('Not Allowed', notice('That came from another site.'));
}

$hash = password_hash_for_site();
$token = is_string($_COOKIE[COOKIE] ?? null) ? $_COOKIE[COOKIE] : '';
$file = login_file($token);
$login = $file !== null && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
// Changing the password logs every device out.
if (!is_array($login) || $login['expires'] < time() || !hash_equals(hash('sha256', $hash), $login['for'])) {
    $msg = '';
    if ($isPost && post('do') === 'login') {
        if (failures(false) >= LOGIN_TRIES) {
            http_response_code(429);
            $msg = notice('Too many wrong passwords. Try again in 15 minutes.');
        } elseif ($hash !== '' && password_verify(post('password'), $hash)) {
            foreach (glob("$base/outbox/logins/*") ?: [] as $old) {
                if (filemtime($old) < time() - LOGIN_DAYS * 86400) {
                    unlink($old);
                }
            }
            $token = bin2hex(random_bytes(32));
            $expires = time() + LOGIN_DAYS * 86400;
            file_put_contents(login_file($token), json_encode(['expires' => $expires, 'for' => hash('sha256', $hash)]));
            set_login_cookie($token, $expires);
            header('Location: /outbox/', true, 303);
            exit;
        } else {
            failures(true);
            http_response_code(403);
            $msg = notice('That password isn\'t right.');
        }
    } elseif ($isPost) {
        $msg = notice('You were logged out, so nothing was sent. Go back to copy your text before you log in.');
    }
    page('Log In', $msg . '
            <form method="post" action="/outbox/">
                <label>Site password <input type="password" name="password" autocomplete="current-password" required></label>
                <button name="do" value="login">Log in</button>
            </form>');
}

/** Ties a form to this login and to exactly these values. */
function seal(string ...$values): string {
    global $token;
    return hash_hmac('sha256', json_encode($values), $token);
}

function hidden(array $fields): string {
    $html = '';
    foreach ($fields as $name => $value) {
        $html .= '<input type="hidden" name="' . $name . '" value="' . h($value) . '">';
    }
    return $html;
}

// ---------------------------------------------------------------------------
// What's waiting
// ---------------------------------------------------------------------------

$state = json_decode((string) @file_get_contents("$base/outbox/state.json"), true) ?: [];
$waiting = array_column($state['waiting'] ?? [], null, 'slug');
$today = date('Y-m-d');
$tomorrow = date('Y-m-d', strtotime('tomorrow'));

function request(array $request, string $said): never {
    global $base;
    if (!put_request($base, $request)) {
        http_response_code(500);
        page('Not Sent', notice('The server couldn\'t save that, so nothing was sent.') . '<p><a href="/outbox/">Back to the Outbox</a></p>');
    }
    header('Location: /outbox/?sent=' . $said, true, 303);
    exit;
}

$msg = '';
$kept = '';
if ($isPost) {
    $do = post('do');
    if ($do === 'confirm') {
        // Only what was previewed can be confirmed, by this login.
        // Browsers send line breaks as \r\n, so the seal is over \n.
        $text = str_replace("\r\n", "\n", post('text'));
        if (!hash_equals(seal('confirm', $text, post('when'), post('date'), post('slug')), post('seal'))) {
            http_response_code(403);
            page('Not Sent', notice('That didn\'t match its preview, so nothing was sent.') . '<p><a href="/outbox/">Back to the Outbox</a></p>');
        }
        request(['action' => post('when'), 'slug' => post('slug'), 'date' => post('date'), 'text' => $text], post('when'));
    }
    if (!hash_equals(seal('form'), post('seal'))) {
        http_response_code(403);
        page('Not Allowed', notice('That form was out of date, so nothing changed.') . '<p><a href="/outbox/">Back to the Outbox</a></p>');
    }
    if ($do === 'logout') {
        unlink($file);
        set_login_cookie('', 1);
        header('Location: /outbox/', true, 303);
        exit;
    }
    if (($do === 'move' || $do === 'cancel') && isset($waiting[post('slug')])) {
        if ($do === 'cancel') {
            request(['action' => 'cancel', 'slug' => post('slug')], 'cancel');
        }
        if (outbox_date(post('date')) && post('date') > $today) {
            request(['action' => 'move', 'slug' => post('slug'), 'date' => post('date')], 'move');
        }
        $msg = notice('Pick a date from tomorrow on.');
    }
    if ($do === 'check') {
        $upload = $_FILES['file'] ?? null;
        $picked = is_array($upload) && is_string($upload['tmp_name']) && $upload['error'] === UPLOAD_ERR_OK && $upload['size'] <= OUTBOX_MAX_BYTES;
        $text = str_replace("\r\n", "\n", $picked ? (string) file_get_contents($upload['tmp_name']) : post('text'));
        $text = ltrim($text, "\u{FEFF}\n "); // as make_bundle() does
        $kept = mb_check_encoding($text, 'UTF-8') ? $text : '';
        $when = post('when') === 'schedule' ? 'schedule' : 'publish';
        $date = $when === 'schedule' ? post('date') : '';
        $errors = [];
        if (is_array($upload) && !$picked && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
            $errors[] = 'That file didn\'t arrive, or is too big to be a note.';
        } elseif (trim($text) === '') {
            $errors[] = 'Paste a note or pick its file first.';
        } elseif ($when === 'schedule' && (!outbox_date($date) || $date <= $today)) {
            $errors[] = 'Pick a date from tomorrow on, or publish it now.';
        }
        $tmp = sys_get_temp_dir() . '/outbox-' . bin2hex(random_bytes(8));
        $errors = $errors ?: make_bundle($text, $web, $tmp);
        if (!$errors) {
            $meta = json_decode(file_get_contents("$tmp/meta.json"), true);
            $preview = bundle_preview($tmp);
        }
        remove_dir($tmp);
        if (!$errors) {
            $slug = $meta['slug'];
            $already = isset($waiting[$slug])
                ? notice("This replaces the version of “{$slug}” that's waiting for " . nice_date($waiting[$slug]['date']) . '.') : '';
            page('Preview', $already . '
            <p><strong>' . h($meta['title']) . '</strong><br>zacharykai.net/notes/' . h($slug) . '<br>' . h(ucfirst($meta['section']) . ' · ' . implode(', ', $meta['tags'])) . '</p>
            <iframe sandbox="allow-same-origin" title="Preview of the note" srcdoc="' . h($preview) . '"></iframe>
            <form method="post" action="/outbox/">
                <textarea name="text" hidden>' . "\n" . h($text) . '</textarea>
                ' . hidden(['when' => $when, 'date' => $date, 'slug' => $slug, 'seal' => seal('confirm', $text, $when, $date, $slug)]) . '
                <p><button name="do" value="confirm">' . ($when === 'publish' ? 'Publish it now' : 'Schedule it for ' . nice_date($date)) . '</button></p>
            </form>
            <p>Need to change something? Fix it in Obsidian, then <a href="/outbox/">send it again</a>.</p>');
        }
        $msg = notice("It isn't ready yet:\n• " . implode("\n• ", $errors));
    }
}

// ---------------------------------------------------------------------------
// The Outbox itself
// ---------------------------------------------------------------------------

$said = ['publish' => 'Confirmed. It goes live within about five minutes.', 'schedule' => 'Confirmed. It joins the list within about five minutes.',
    'move' => 'The new date shows within about five minutes.', 'cancel' => 'It leaves the list within about five minutes.'];
if (!$isPost && is_string($_GET['sent'] ?? null) && isset($said[$_GET['sent']])) {
    $msg = notice($said[$_GET['sent']]);
}
if (($state['updated'] ?? 0) < time() - 1200) {
    $msg .= notice('The server job hasn\'t run for over 20 minutes, so nothing sent from here is going out.');
}
$form = '<form method="post" action="/outbox/" ';
$seal = hidden(['seal' => seal('form')]);

$body = $msg . '
            ' . $form . 'enctype="multipart/form-data">
                <label for="text">The whole note, properties included</label>
                <textarea name="text" id="text" spellcheck="false">' . "\n" . h($kept) . '</textarea>
                <p><label>Or pick its .md file <input type="file" name="file" accept=".md,.markdown,text/markdown,text/plain,application/octet-stream"></label></p>
                <p><label><input type="radio" name="when" value="publish"' . (post('when') !== 'schedule' ? ' checked' : '') . '> Publish now</label><br>
                <label><input type="radio" name="when" value="schedule"' . (post('when') === 'schedule' ? ' checked' : '') . '> Schedule, from 9am Melbourne time on</label></p>
                <label>Date, if scheduling <input type="date" name="date" min="' . $tomorrow . '" value="' . h(outbox_date(post('date')) ? post('date') : '') . '"></label>
                ' . $seal . '
                <button name="do" value="check">Check and preview</button>
            </form>
            <h2>Waiting</h2>
';
$pending = glob("$base/outbox/inbox/*.json") ?: [];
foreach ($pending as $p) {
    $r = json_decode((string) @file_get_contents($p), true);
    if (is_array($r)) {
        $body .= '<p>Being handled: ' . h($r['action'] . ' ' . $r['slug']) . "</p>\n";
    }
}
foreach ($waiting as $w) {
    $body .= '<details><summary>' . h(nice_date($w['date']) . ': ' . $w['title']) . '</summary>
                ' . $form . '>' . $seal . hidden(['slug' => $w['slug']]) . '
                    <label>New date <input type="date" name="date" min="' . $tomorrow . '" value="' . h($w['date']) . '"></label>
                    <button name="do" value="move">Move it</button>
                    <button name="do" value="cancel">Cancel it</button>
                </form></details>
';
}
if (!$waiting && !$pending) {
    $body .= '<p>Nothing is waiting.</p>';
}
if ($state['results'] ?? []) {
    $body .= "<h2>Lately</h2>\n<ul>\n";
    foreach ($state['results'] as $r) {
        $body .= '<li class="notice">' . h(($r['ok'] ? '' : 'Problem: ') . "{$r['slug']}, {$r['at']}\n{$r['msg']}") . "</li>\n";
    }
    $body .= '</ul>';
}
page('Outbox', $body . $form . '>' . $seal . '<p><button name="do" value="logout">Log out</button></p></form>');
