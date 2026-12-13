<?php
// Shared by the web pages: sessions, form protection, passwords and navigation.
require __DIR__ . '/lib.php';

ini_set('display_errors', '0');   // details go to the server log, not to visitors
ini_set('log_errors', '1');
set_exception_handler(function (Throwable $e) {
    error_log('war tracker: ' . $e);
    http_response_code(500);
    exit('Something went wrong. The site owner can find the details in the server log.');
});

session_set_cookie_params(array(
    'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']),
));
session_start();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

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
        http_response_code(400);
        exit('This form has expired. Go back, reload the page and try again.');
    }
}

// Allows $max attempts of one kind from one address in $seconds.
function too_many(PDO $db, string $kind, int $max, int $seconds): bool {
    $st = $db->prepare('SELECT COUNT(*) FROM attempts WHERE ip = ? AND kind = ? AND ts > ?');
    $st->execute(array($_SERVER['REMOTE_ADDR'] ?? '', $kind, time() - $seconds));
    return (int)$st->fetchColumn() >= $max;
}

function record_attempt(PDO $db, string $kind): void {
    $db->prepare('DELETE FROM attempts WHERE ts < ?')->execute(array(time() - 86400));
    $db->prepare('INSERT INTO attempts (ip, kind, ts) VALUES (?, ?, ?)')
       ->execute(array($_SERVER['REMOTE_ADDR'] ?? '', $kind, time()));
}

function is_admin(PDO $db): bool {
    $hash = meta_get($db, 'admin_hash');
    return $hash && ($_SESSION['admin'] ?? '') === hash('sha256', $hash);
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
    session_write_close();   // do not hold the session while calling the API
    return $clan;
}

function nav(array $clan, string $root, string $current): string {
    $q = '?clan=' . rawurlencode($clan['tag']);
    $links = array(
        'board' => array('warstats/index.php', 'Leaderboard'),
        'war'   => array('war.php', 'Current war'),
        'clan'  => array('clan.php', 'Clan'),
    );
    $out = '<nav style="margin:0 0 15px;font-family:Arial,Helvetica,sans-serif">';
    foreach ($links as $key => list($path, $label)) {
        $style = $key === $current ? 'font-weight:bold' : '';
        $out .= '<a style="margin-right:15px;' . $style . '" href="' . h($root . $path . $q) . '">' . $label . '</a>';
    }
    return $out . '<a href="' . h($root . 'index.php') . '">Switch clan</a></nav>';
}

const POLICY_NOTICE = '<p style="color:#777;font-size:0.8em;margin-top:30px">This material is unofficial and is not endorsed by Supercell. For more information see <a href="https://supercell.com/en/fan-content-policy/">Supercell\'s Fan Content Policy</a>.</p>';

function page_start(string $title): void {
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h($title) . '</title><style>'
       . 'body{font-family:Arial,Helvetica,sans-serif;margin:15px;color:#222;max-width:800px}'
       . 'label{display:block;margin:10px 0}input,select,button{padding:6px;font-size:1em}'
       . 'table{border-collapse:collapse;width:100%}th,td{text-align:left;padding:7px;border-bottom:1px solid #ddd;vertical-align:top}'
       . 'td form{display:inline-block;margin:0 6px 6px 0}'
       . '.error{background:#fdd;border:1px solid #c00;color:#800;padding:10px}.ok{background:#dfd;border:1px solid #1a7f1a;padding:10px}'
       . '</style></head><body><h1>' . h($title) . '</h1>';
}

function page_end(): void {
    echo POLICY_NOTICE . '</body></html>';
}
