<?php
// Shared by the web pages: sessions, form protection, passwords and navigation.
ini_set('display_errors', '0');   // set first: details go to the server log, not to visitors
ini_set('log_errors', '1');
require __DIR__ . '/lib.php';
set_exception_handler(function (Throwable $e) {
    error_log('war tracker: ' . $e);
    stop_page(500, 'Something went wrong', 'The site owner can find the details in the server log.');
});

const CLAN_SESSION_SECONDS = 30 * 86400;   // clan members: 30 days from their last visit
const ADMIN_SESSION_SECONDS = 1800;        // site owner: 30 minutes from the last use of the owner page

ini_set('session.use_strict_mode', '1');
$cookie = array('httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']));
session_set_cookie_params($cookie);
// Our own session folder: Ubuntu's cleaner empties PHP's default folder after about half an hour.
$sessionDir = data_dir() . '/sessions';
if (!is_dir($sessionDir)) {
    @mkdir($sessionDir, 0700);
}
if (is_dir($sessionDir)) {
    ini_set('session.save_path', $sessionDir);
    ini_set('session.gc_maxlifetime', (string)CLAN_SESSION_SECONDS);
    ini_set('session.gc_probability', '1');   // Ubuntu turns PHP's own clean-up off
    ini_set('session.gc_divisor', '100');
}
session_start();

// The server enforces the 30 days itself. The cookie date only tells the browser to keep it.
if (!empty($_SESSION['clans'])) {
    if (time() - ($_SESSION['seen'] ?? time()) > CLAN_SESSION_SECONDS) {
        unset($_SESSION['clans'], $_SESSION['seen']);
    } else {
        $_SESSION['seen'] = time();
        setcookie(session_name(), session_id(), $cookie + array('expires' => time() + CLAN_SESSION_SECONDS, 'path' => '/'));
    }
}
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' https:; style-src 'self' 'unsafe-inline'; "
     . "script-src 'self' 'unsafe-inline'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
header('Cache-Control: private, no-store');

// A request parameter as a string (arrays such as ?clan[]=x are ignored).
function param(array $source, string $key): string {
    return isset($source[$key]) && is_string($source[$key]) ? $source[$key] : '';
}

function csrf_field(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

function require_csrf(): void {
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], param($_POST, 'csrf'))) {
        stop_page(400, 'This form has expired', 'Go back, reload the page and try again.');
    }
}

// An error page that still fits a phone and carries the policy notice.
function stop_page(int $status, string $title, string $message): void {
    if (!headers_sent()) {
        http_response_code($status);
    }
    page_start($title);
    echo '<p class="error">' . h($message) . '</p>';
    page_end();
    exit;
}

// Call after a successful sign-in: new session ID and new form token.
function start_signed_in_session(): void {
    session_regenerate_id(true);
    unset($_SESSION['csrf']);
}

// Visitors get a plain message. The full API error is shown only on the site owner page.
function public_error(string $error): string {
    if (strpos($error, 'war log must be public') !== false) {
        return 'The war log is private. A leader needs to make it public in the game.';
    }
    return 'Game data could not be updated. The site owner can see the reason.';
}

// Pages only read stored data, so say so if cron has stopped updating it.
function stale_notice(array $clan): string {
    if (time() - (int)$clan['checked_at'] < 900) {
        return '';
    }
    return '<p style="background:#fff3cd;border:1px solid #d4a017;padding:10px">Updates are delayed, so this data may be out of date.</p>';
}

// Shown above stored data when the latest check failed.
function old_data_notice(string $error, $since, string $timezone): string {
    $when = (new DateTimeImmutable('@' . (int)$since))->setTimezone(new DateTimeZone($timezone))->format('d M Y, H:i');
    return '<p class="warn">' . h(public_error($error) . ' Showing the last data fetched, from ' . $when . '.') . '</p>';
}

// Allows $max attempts of one kind from one address in $seconds.
function too_many(PDO $db, string $kind, int $max, int $seconds): bool {
    $st = $db->prepare('SELECT COUNT(*) FROM attempts WHERE ip = ? AND kind = ? AND ts > ?');
    $st->execute(array($_SERVER['REMOTE_ADDR'] ?? '', $kind, time() - $seconds));
    return (int)$st->fetchColumn() >= $max;
}

function record_attempt(PDO $db, string $kind): int {
    $db->prepare('DELETE FROM attempts WHERE ts < ?')->execute(array(time() - 86400));
    $db->prepare('INSERT INTO attempts (ip, kind, ts) VALUES (?, ?, ?)')
       ->execute(array($_SERVER['REMOTE_ADDR'] ?? '', $kind, time()));
    return (int)$db->lastInsertId();
}

// Counts a password try before it is checked, so that many requests sent at once cannot
// all slip under the limit. Returns null when the limit is reached.
function take_attempt(PDO $db, string $kind, int $max, int $seconds): ?int {
    $db->exec('BEGIN IMMEDIATE');
    $id = too_many($db, $kind, $max, $seconds) ? null : record_attempt($db, $kind);
    $db->exec('COMMIT');
    return $id;
}

// A correct password does not use up a try.
function return_attempt(PDO $db, int $id): void {
    $db->prepare('DELETE FROM attempts WHERE rowid = ?')->execute(array($id));
}

function is_admin(PDO $db): bool {
    $hash = meta_get($db, 'admin_hash');
    return $hash && ($_SESSION['admin'] ?? '') === hash('sha256', $hash)
        && time() - ($_SESSION['admin_at'] ?? 0) < ADMIN_SESSION_SECONDS;
}

// Changing a password signs out everyone who used the old one.
function can_view(PDO $db, array $clan): bool {
    return is_admin($db) || ($_SESSION['clans'][$clan['tag']] ?? '') === hash('sha256', $clan['password_hash']);
}

// The clan named in ?clan=, if this visitor may see it. Otherwise sends them to the sign-in page.
function require_clan(PDO $db, string $root): array {
    $tag = normalize_tag(param($_GET, 'clan'));
    $clan = $tag ? clan_get($db, $tag) : null;
    if (!$clan || $clan['status'] !== 'approved' || !can_view($db, $clan)) {
        header('Location: ' . $root . 'index.php' . ($tag ? '?clan=' . rawurlencode($tag) : ''));
        exit;
    }
    csrf_field();            // create the sign-out token while the session is still open
    session_write_close();   // let this visitor's other tabs load
    return $clan;
}

function nav(array $clan, string $root, string $current): string {
    $q = '?clan=' . rawurlencode($clan['tag']);
    $links = array(
        'board' => array('warstats/index.php', 'Leaderboard'),
        'war'   => array('war.php', 'Current war'),
        'clan'  => array('clan.php', 'Clan'),
    );
    $out = '<nav>';
    foreach ($links as $key => list($path, $label)) {
        $class = $key === $current ? ' class="current" aria-current="page"' : '';
        $out .= '<a' . $class . ' href="' . h($root . $path . $q) . '">' . $label . '</a>';
    }
    return $out . '<a href="' . h($root . 'index.php') . '">Switch clan</a>'
         . '<form method="post" action="' . h($root . 'index.php') . '">' . csrf_field()
         . '<button name="action" value="logout">Sign out</button></form></nav>';
}

// Phone rules shared by every page. Echo it last inside <style> so it wins over page rules.
// Form text of 16px stops iPhones zooming in; 44px gives a comfortable tap target.
const PHONE_CSS = '
*,*::before,*::after{box-sizing:border-box}
body{-webkit-text-size-adjust:100%;overflow-wrap:break-word}
input,select,button{font-size:16px;min-height:44px;max-width:100%}
input[type=checkbox]{min-height:0;width:20px;height:20px;margin:0 8px 0 0;vertical-align:middle}
nav{display:flex;flex-wrap:wrap;align-items:center;column-gap:16px;margin:0 0 15px;font-family:Arial,Helvetica,sans-serif}
nav a,a.tap{display:inline-flex;align-items:center;min-height:44px;min-width:44px}
nav a.current{font-weight:bold}
.warn{background:#fff3cd;border:1px solid #d4a017;padding:10px}
@media (max-width:600px){body{margin:12px}h1{font-size:1.5em}h2{font-size:1.2em}}
';

const POLICY_NOTICE = '<p style="color:#777;font-size:0.8em;margin-top:30px">This material is unofficial and is not endorsed by Supercell. For more information see <a href="https://supercell.com/en/fan-content-policy/">Supercell\'s Fan Content Policy</a>.</p>';

function page_start(string $title): void {
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h($title) . '</title><style>'
       . 'body{font-family:Arial,Helvetica,sans-serif;margin:15px;color:#222;max-width:800px}'
       . 'label{display:block;margin:10px 0}input,select,button{padding:6px;font-size:1em}'
       . 'table{border-collapse:collapse;width:100%}th,td{text-align:left;padding:7px;border-bottom:1px solid #ddd;vertical-align:top}'
       . 'td form{display:inline-block;margin:0 6px 6px 0}'
       . '.error{background:#fdd;border:1px solid #c00;color:#800;padding:10px}.ok{background:#dfd;border:1px solid #1a7f1a;padding:10px}'
       . PHONE_CSS
       . '@media (max-width:600px){label input:not([type=checkbox]),label select{display:block;width:100%}'
       . '.stack,.stack tbody,.stack tr,.stack td{display:block}.stack tr:first-child{display:none}'
       . '.stack td{border:0}.stack tr{border-bottom:1px solid #ddd;padding:8px 0}'
       . '.stack td form{display:flex;flex-wrap:wrap;gap:8px;margin:8px 0 0}}'
       . '</style></head><body><h1>' . h($title) . '</h1>';
}

function page_end(): void {
    echo POLICY_NOTICE . '</body></html>';
}
