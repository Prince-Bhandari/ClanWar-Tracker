<?php
// Shared by the web pages: sessions, form protection, passwords and page layout.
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
header("Content-Security-Policy: default-src 'self'; img-src 'self' https:; style-src 'self'; script-src 'self'; "
     . "object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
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
    echo '<div class="heading"><h1>' . h($title) . '</h1></div><p class="error" role="alert">' . h($message) . '</p>'
       . '<a class="textlink start" href="' . h(root_prefix() . 'index.php') . '">Back to sign in</a>';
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
    return warn_box('Updates are delayed, so this data may be out of date.');
}

// Shown above stored data when the latest check failed.
function old_data_notice(string $error, $since, string $timezone): string {
    $when = (new DateTimeImmutable('@' . (int)$since))->setTimezone(new DateTimeZone($timezone))->format('d M Y, H:i');
    return warn_box(public_error($error) . ' Showing the last data fetched, from ' . $when . '.');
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

// ---------- Page layout. Styles are in app.css and the small scripts in app.js. ----------

const POLICY_NOTICE = '<p class="policy">Unofficial. Not endorsed by Supercell. See <a href="https://supercell.com/en/fan-content-policy/">Fan Content Policy</a>.</p>';

// Dark unless this visitor has chosen light.
function theme(): string {
    return param($_COOKIE, 'theme') === 'light' ? 'light' : 'dark';
}

// The way from the current page back to the site's main folder.
function root_prefix(): string {
    return realpath(dirname($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__DIR__) ? '../' : '';
}

// Address of a style or script file. The ?v= part changes with the file, so phones never keep an old copy.
function asset(string $file): string {
    return root_prefix() . 'warstats/' . $file . '?v=' . (int)@filemtime(__DIR__ . '/' . $file);
}

// The new look is on the Ranks page only until it is approved.
function restyled(): bool {
    return root_prefix() === '../' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'index.php';
}

// A decorative icon from the self-hosted sprite, icons.svg.
function icon(string $name): string {
    return '<svg class="icon icon-' . $name . '" aria-hidden="true" width="22" height="22"><use href="'
         . h(asset('icons.svg')) . '#' . $name . '"></use></svg>';
}

// Opens a page. $refresh reloads it after that many seconds; $withTabs leaves room for the bottom tabs.
function page_start(string $title, int $refresh = 0, bool $withTabs = false): void {
    $theme = theme();
    echo '<!DOCTYPE html><html lang="en" data-theme="' . $theme . '"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
       . '<meta name="theme-color" content="' . ($theme === 'light' ? '#f4f6f9' : '#0f1420') . '">'
       . ($refresh ? '<meta http-equiv="refresh" content="' . $refresh . '">' : '')
       . '<title>' . h($title) . '</title>'
       . '<link rel="stylesheet" href="' . h(asset('app.css')) . '">'
       . '<script src="' . h(asset('app.js')) . '" defer></script>'
       . '</head><body class="' . trim(($withTabs ? 'with-tabs' : '') . (restyled() ? ' glass' : '')) . '"><div class="page"><main>';
}

function page_end(string $tabs = ''): void {
    echo POLICY_NOTICE . '</main></div>' . $tabs . '</body></html>';
}

function warn_box(string $text): string {
    return '<p class="warn" role="status">' . h($text) . '</p>';
}

// How long ago stored data was fetched.
function updated_label($since): string {
    $since = (int)$since;
    if (!$since) {
        return 'not updated yet';
    }
    $seconds = max(0, time() - $since);
    if ($seconds < 90) {
        return 'updated just now';
    }
    if ($seconds < 3600) {
        return 'updated ' . intdiv($seconds, 60) . ' min ago';
    }
    if ($seconds < 86400) {
        return 'updated ' . intdiv($seconds, 3600) . ' h ago';
    }
    return 'updated ' . intdiv($seconds, 86400) . ' days ago';
}

// The clan's name, one line under it, and the menu.
function clan_header(array $clan, string $sub): string {
    $home = h(root_prefix() . 'index.php');
    return '<header class="top"><div class="title"><h1>' . h($clan['name'] ?: $clan['tag']) . '</h1>'
         . '<p class="sub">' . h($sub) . '</p></div>'
         . '<details class="menu"><summary aria-label="Menu">' . (restyled() ? icon('ellipsis') : '<svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="currentColor">'
         . '<circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg>') . '</summary>'
         . '<div class="menu-panel"><button type="button" data-theme-toggle hidden>Switch theme</button>'
         . '<a href="' . $home . '">Switch clan</a>'
         . '<form method="post" action="' . $home . '">' . csrf_field()
         . '<button class="bad" name="action" value="logout">Sign out</button></form></div></details></header>';
}

// The bottom tabs on every clan page.
function clan_tabs(array $clan, string $current): string {
    $query = '?clan=' . rawurlencode($clan['tag']);
    $tabs = array(
        'board' => array('warstats/index.php', 'Ranks', '<path d="M5 21V10M12 21V3M19 21v-7"/>'),
        'war'   => array('war.php', 'War', '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/>'),
        'clan'  => array('clan.php', 'Clan', '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-4 3-6 6.5-6s6.5 2 6.5 6M16 5a3.5 3.5 0 010 6.5M18 14.5c2.3.8 3.5 2.7 3.5 5.5"/>'),
    );
    $new = array('board' => 'chart-column', 'war' => 'swords', 'clan' => 'users');
    $out = '<nav class="tabs" aria-label="Main"><ul>';
    foreach ($tabs as $key => list($path, $label, $icon)) {
        $out .= '<li><a href="' . h(root_prefix() . $path . $query) . '"' . ($key === $current ? ' aria-current="page"' : '') . '>'
              . (restyled() ? icon($new[$key]) : '<svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">'
              . $icon . '</svg>') . $label . '</a></li>';
    }
    return $out . '</ul></nav>';
}

// Stars earned out of three, readable by screen readers.
function stars_html($count): string {
    $count = max(0, min(3, (int)$count));
    return '<span class="stars" role="img" aria-label="' . $count . ' of 3 stars"><span class="on">' . str_repeat('&#9733;', $count)
         . '</span><span class="off">' . str_repeat('&#9734;', 3 - $count) . '</span></span>';
}

// A clan badge from the game, or the clan's initials when there is none.
function badge_html(array $clan): string {
    $url = $clan['badgeUrls']['medium'] ?? '';
    if ($url !== '') {
        return '<img class="badge" src="' . h($url) . '" alt="">';
    }
    $name = trim((string)($clan['name'] ?? ''));
    preg_match_all('/(?:^|\s)(\X)/u', $name, $m);
    return '<span class="initials" aria-hidden="true">' . h(implode('', array_slice($m[1], 0, 2))) . '</span>';
}
