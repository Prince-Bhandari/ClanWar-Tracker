<?php
// Automatic checks. Run from the project folder:  php tests/run.php
// Uses a temporary database and a fake game API, so it needs no token and touches no real data.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/warstats-test-' . bin2hex(random_bytes(4));
mkdir("$tmp/data", 0700, true);

function free_port(): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
    fclose($s);
    return $port;
}

$servers = array();
function serve(array $args, array $env): string {
    global $servers, $tmp, $root;
    $port = free_port();
    $log = array('file', "$tmp/server-$port.log", 'a');
    $cmd = array_merge(array(PHP_BINARY, '-S', "127.0.0.1:$port"), $args);
    $servers[] = proc_open($cmd, array(1 => $log, 2 => $log), $pipes, $root, $env + getenv());
    for ($i = 0; $i < 100; $i++) {
        if ($c = @fsockopen('127.0.0.1', $port)) {
            fclose($c);
            return "http://127.0.0.1:$port";
        }
        usleep(50000);
    }
    exit("Could not start a test server.\n");
}

register_shutdown_function(function () use ($tmp) {
    global $servers;
    foreach ($servers as $p) {
        proc_terminate($p);
        proc_close($p);
    }
    foreach (array_merge(glob("$tmp/*/*/*"), glob("$tmp/*/*"), glob("$tmp/*")) as $f) {
        is_dir($f) ? @rmdir($f) : @unlink($f);
    }
    @rmdir($tmp);
});

$env = array(
    'WARSTATS_CONFIG' => __DIR__ . '/config.php',
    'WARSTATS_DATA_DIR' => "$tmp/data",
    'FAKE_API_STATE' => "$tmp/api.json",
    'FAKE_API_LOG' => "$tmp/api.log",
);
foreach ($env as $k => $v) {
    putenv("$k=$v");
}
function api_state(array $state): void {
    file_put_contents(getenv('FAKE_API_STATE'), json_encode($state));
}
function api_calls(): int {
    return count(@file(getenv('FAKE_API_LOG')) ?: array());
}
api_state(array());

$env['FAKE_API_BASE'] = serve(array("$root/tests/fake_api.php"), $env) . '/v1';
putenv('FAKE_API_BASE=' . $env['FAKE_API_BASE']);
$app = serve(array('-t', $root), $env + array('PHP_CLI_SERVER_WORKERS' => '8'));

require "$root/warstats/lib.php";

$failures = 0;
$total = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $failures, $total;
    $total++;
    if (!$ok) {
        $failures++;
        echo "FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
    }
}

// A tiny browser: keeps cookies, does not follow redirects.
class Browser {
    private $base;
    private $cookie = '';
    public function __construct(string $base) {
        $this->base = $base;
    }
    public function handle(string $path, ?array $post = null) {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
                                     CURLOPT_TIMEOUT => 20, CURLOPT_COOKIE => $this->cookie));
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        return $ch;
    }
    public function request(string $path, ?array $post = null): array {
        $ch = $this->handle($path, $post);
        $raw = (string)curl_exec($ch);
        $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $size);
        if (preg_match_all('/^Set-Cookie: (PHPSESSID=[^;]+)/mi', $head, $m)) {
            $this->cookie = end($m[1]);
        }
        preg_match('/^Location: (.+)$/mi', $head, $loc);
        return array('status' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'head' => $head,
                     'location' => trim($loc[1] ?? ''), 'body' => substr($raw, $size));
    }
    public function sessionId(): string {
        return substr($this->cookie, strlen('PHPSESSID='));
    }
    public function csrf(string $path): string {
        preg_match('/name="csrf" value="([^"]+)"/', $this->request($path)['body'], $m);
        return $m[1] ?? '';
    }
    public function post(string $path, array $data): array {
        return $this->request($path, $data + array('csrf' => $this->csrf($path)));
    }
    public function signIn(string $tag, string $password): array {
        return $this->post('/index.php', array('clan' => $tag, 'password' => $password));
    }
}

// Any PHP message in a page means something was not handled.
function clean(string $body): bool {
    return !preg_match('~(Warning|Notice|Fatal error|Deprecated|Parse error)(</b>)?: |Stack trace|SQLSTATE~', $body);
}
function has_notice(string $body): bool {
    return strpos($body, 'fan-content-policy') !== false;
}
function has_viewport(string $body): bool {
    return strpos($body, 'name="viewport"') !== false;
}

/* ---------- Core rules ---------- */

check('tag is normalised', normalize_tag(' #2pp ') === '#2PP');
foreach (array('', '#', '#ABC', "#2PP' OR 1=1", str_repeat('2', 13), "#2PP\nX") as $bad) {
    check('bad tag is refused', normalize_tag($bad) === null, json_encode($bad));
}
check('more stars wins', war_result(10, 50.0, 9, 90.0) === 'win');
check('equal stars, less destruction loses', war_result(10, 50.0, 10, 51.0) === 'loss');
check('equal on both is a tie', war_result(10, 50.0, 10, 50.0) === 'tie');

$db = db();
$late = array('state' => 'inWar', 'preparationStartTime' => '20200101T000000.000Z',
              'endTime' => '20200103T000000.000Z', 'teamSize' => 1,
              'clan' => array('stars' => 3, 'destructionPercentage' => 100,
                              'members' => array(array('tag' => '#P2', 'name' => 'a'))),
              'opponent' => array('stars' => 1, 'destructionPercentage' => 40));
ingest_war($db, '#888', 'Asia/Kolkata', $late);
finalize_due($db);
ingest_war($db, '#888', 'Asia/Kolkata', $late);   // the API can still say "inWar" for a moment after the end
$row = $db->query("SELECT finalized, result FROM wars WHERE clan_tag = '#888'")->fetch();
check('a finished war keeps its result', $row['finalized'] == 1 && $row['result'] === 'win', json_encode($row));
$late['clan']['members'] = array();
ingest_war($db, '#888', 'Asia/Kolkata', $late);
check('an incomplete API reply does not erase player stats',
      (int)$db->query('SELECT COUNT(*) FROM war_players')->fetchColumn() === 1);
$db->exec('DELETE FROM war_players');
$db->exec('DELETE FROM wars');

/* ---------- Set up two clans, one of them in Clan War League ---------- */

api_state(array('cwl' => array('#2PP')));
meta_set($db, 'admin_hash', password_hash('owner-password', PASSWORD_DEFAULT));
foreach (array('#2PP' => 'alpha-password', '#8QQ' => 'bravo-password') as $tag => $password) {
    $db->prepare("INSERT INTO clans (tag, timezone, status, password_hash, created_at) VALUES (?, 'Asia/Kolkata', 'approved', ?, ?)")
       ->execute(array($tag, password_hash($password, PASSWORD_DEFAULT), time()));
}
$results = collect_all($db);
check('both clans are collected', $results['#2PP'][0] === 'ok' && $results['#8QQ'][0] === 'ok', json_encode($results));
$cwl = $db->query("SELECT attacks_per_member, opponent_name FROM wars WHERE clan_tag = '#2PP' AND war_type = 'cwl'")->fetch();
check('league war is stored with one attack each and sides the right way round',
      $cwl && $cwl['attacks_per_member'] == 1 && $cwl['opponent_name'] === 'League Rival', json_encode($cwl));

/* ---------- Pages ---------- */

$visitor = new Browser($app);
foreach (array('/index.php', '/request.php', '/admin.php') as $p) {
    $r = $visitor->request($p);
    check("$p loads", $r['status'] === 200 && clean($r['body']), (string)$r['status']);
    check("$p fits phones", has_viewport($r['body']));
    check("$p shows the policy notice", has_notice($r['body']));
}
foreach (array('/war.php', '/clan.php', '/warstats/index.php') as $p) {
    $r = $visitor->request("$p?clan=%232PP");
    check("$p needs a password", $r['status'] === 302 && $r['body'] === '', (string)$r['status']);
}

$member = new Browser($app);
$r = $member->signIn('#2pp', 'alpha-password');
check('right password signs in', $r['status'] === 302 && strpos($r['location'], 'warstats/') === 0);
$r = $member->request('/war.php?clan=%238QQ');
check("one clan cannot see another's pages", $r['status'] === 302);

$before = api_calls();
foreach (array('/war.php', '/clan.php', '/warstats/index.php', '/warstats/index.php?type=cwl') as $p) {
    $r = $member->request($p . (strpos($p, '?') ? '&' : '?') . 'clan=%232PP');
    check("$p loads for a member", $r['status'] === 200 && clean($r['body']), (string)$r['status']);
    check("$p fits phones", has_viewport($r['body']));
    check("$p shows the policy notice", has_notice($r['body']));
    check("$p escapes player names", strpos($r['body'], '<script>alert') === false);
}
check('page views never call the game API', api_calls() === $before);

/* ---------- Bad input ---------- */

$hostile = array('clan[]=x', 'month=2026-99', 'month=2026-12%0A', 'month[]=1', 'sort=%27%3B--', 'sort[]=1',
                 'type=%3Cscript%3E', 'mark[]=1', 'hide=%00', 'month=' . str_repeat('9', 3000));
foreach ($hostile as $q) {
    foreach (array('/war.php', '/clan.php', '/warstats/index.php') as $p) {
        $r = $member->request("$p?clan=%232PP&$q");
        check("$p copes with " . substr($q, 0, 30),
              in_array($r['status'], array(200, 302), true) && clean($r['body'])
              && strpos($r['body'], '<script>alert') === false && strpos($r['body'], "';--") === false,
              (string)$r['status']);
    }
}
$r = $member->request('/warstats/index.php?clan=%232PP&month=2026-99');
check('an impossible month is ignored', strpos($r['body'], 'value="2026-99"') === false);

$r = $visitor->request('/index.php', array('clan' => '#2PP', 'password' => 'alpha-password'));
check('a form without its token is refused', $r['status'] === 400);
check('the expired-form page fits phones and shows the notice', has_viewport($r['body']) && has_notice($r['body']));
$r = $visitor->post('/index.php', array('clan' => array('x'), 'password' => array('y')));
check('list values in the sign-in form are handled', $r['status'] === 200 && clean($r['body']), (string)$r['status']);
$r = $visitor->post('/index.php', array('clan' => '"><script>alert(1)</script>', 'password' => "a\0b"));
check('hostile sign-in input is handled',
      $r['status'] === 200 && clean($r['body']) && strpos($r['body'], '<script>alert') === false, (string)$r['status']);

$bad = array(
    'bad tag' => array('clan' => 'hello', 'password' => 'long-enough', 'timezone' => 'Asia/Kolkata'),
    'short password' => array('clan' => '#9YY', 'password' => 'short', 'timezone' => 'Asia/Kolkata'),
    'very long password' => array('clan' => '#9YY', 'password' => str_repeat('a', 5000), 'timezone' => 'Asia/Kolkata'),
    'password with a null byte' => array('clan' => '#9YY', 'password' => "abcd\0efgh", 'timezone' => 'Asia/Kolkata'),
    'unknown time zone' => array('clan' => '#9YY', 'password' => 'long-enough', 'timezone' => 'Mars/Base'),
);
foreach ($bad as $name => $data) {
    $r = $visitor->post('/request.php', $data);
    check("join request with $name is handled", $r['status'] === 200 && clean($r['body']), (string)$r['status']);
    check("join request with $name is refused", clan_get($db, '#9YY') === null);
}

/* ---------- Limits, including many requests sent at the same moment ---------- */

$db->exec('DELETE FROM attempts');
$multi = curl_multi_init();
$handles = array();
foreach (array('#9Y0', '#9Y2', '#9Y8', '#9Y9', '#9YP', '#9YL', '#9YQ', '#9YG', '#9YR', '#9YJ', '#9YC', '#9YU') as $tag) {
    $b = new Browser($app);
    $token = $b->csrf('/request.php');
    $handles[] = $h = $b->handle('/request.php', array('csrf' => $token, 'clan' => $tag,
                                  'password' => 'long-enough', 'timezone' => 'Asia/Kolkata'));
    curl_multi_add_handle($multi, $h);
}
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi);
} while ($running);
$pending = (int)$db->query("SELECT COUNT(*) FROM clans WHERE status = 'pending'")->fetchColumn();
check('at most 3 join requests an hour, even sent together', $pending >= 1 && $pending <= 3, "$pending accepted");

$db->exec('DELETE FROM attempts');
$guesser = new Browser($app);
for ($i = 0; $i < 10; $i++) {
    $guesser->signIn('#2PP', "wrong-guess-$i");
}
$r = $guesser->signIn('#2PP', 'alpha-password');
check('sign-in locks after 10 wrong tries', strpos($r['body'], 'Too many') !== false);
$db->exec('DELETE FROM attempts');

/* ---------- Staying signed in ---------- */

// How many days ahead the last session cookie in a reply expires. 0 means it ends with the browser.
function cookie_days(array $r): int {
    preg_match_all('/^Set-Cookie: PHPSESSID=[^\r\n]*/mi', $r['head'], $m);
    if (!$m[0] || !preg_match('/expires=([^;\r\n]+)/i', end($m[0]), $e)) {
        return 0;
    }
    return (int)round((strtotime($e[1]) - time()) / 86400);
}
// Pretend that time has passed by moving a stored timestamp back.
function age_session(Browser $b, string $key, int $seconds): void {
    $file = getenv('WARSTATS_DATA_DIR') . '/sessions/sess_' . $b->sessionId();
    $data = preg_replace('/(^|[;}])' . $key . '\|i:\d+;/', '${1}' . $key . '|i:' . (time() - $seconds) . ';',
                         (string)@file_get_contents($file), -1, $count);
    check("test can age '$key'", $count === 1);
    @file_put_contents($file, $data);
}
$board = '/warstats/index.php?clan=%232PP';

$db->exec('DELETE FROM attempts');
$phone = new Browser($app);
$phone->signIn('#2PP', 'alpha-password');
$r = $phone->request($board);
check('a member stays signed in for 30 days', $r['status'] === 200 && cookie_days($r) === 30, (string)cookie_days($r));
check('the sign-in cookie is hidden from scripts', (bool)preg_match('/^Set-Cookie: PHPSESSID=.*HttpOnly/mi', $r['head']));
check('sign-ins are kept in the data folder', is_file("$tmp/data/sessions/sess_" . $phone->sessionId()));
age_session($phone, 'seen', 29 * 86400);
check('29 days away is still signed in', $phone->request($board)['status'] === 200);
age_session($phone, 'seen', 31 * 86400);
check('31 days away means signing in again', $phone->request($board)['status'] === 302);

$phone->signIn('#2PP', 'alpha-password');
$kept = $phone->sessionId();
$r = $phone->post('/index.php', array('action' => 'logout'));
check('signing out replaces the session', $phone->sessionId() !== $kept && cookie_days($r) === 0
      && !is_file("$tmp/data/sessions/sess_$kept") && $phone->request($board)['status'] === 302);

$phone->signIn('#2PP', 'alpha-password');
$phone->request($board);
$original = clan_get($db, '#2PP')['password_hash'];
clan_update($db, '#2PP', array('password_hash' => password_hash('changed-password', PASSWORD_DEFAULT)));
check('changing the clan password signs out old devices', $phone->request($board)['status'] === 302);
clan_update($db, '#2PP', array('password_hash' => $original));

$owner = new Browser($app);
$r = $owner->post('/admin.php', array('action' => 'login', 'password' => 'owner-password'));
check('the owner can sign in', strpos($r['body'], 'Change password') !== false);
check('the owner cookie is not kept after the browser closes', cookie_days($r) === 0);
age_session($owner, 'admin_at', 1700);
check('a clan page works for a signed-in owner', $owner->request($board)['status'] === 200);
age_session($owner, 'admin_at', 1900);
check('viewing clan pages does not extend the owner sign-in', $owner->request($board)['status'] === 302);
check('the owner sign-in ends after 30 minutes',
      strpos($owner->request('/admin.php')['body'], 'Change password') === false);

/* ---------- When the game API fails ---------- */

api_state(array('fail' => array('#2PP')));
$results = collect_all($db);
check('one failing clan does not stop the others',
      $results['#2PP'][0] === 'error' && $results['#8QQ'][0] === 'ok', json_encode($results));
$r = $member->request('/war.php?clan=%232PP');
check('war page still shows the last good war', strpos($r['body'], 'Rival 2PP') !== false
      || strpos($r['body'], 'League Rival') !== false);
check('war page says the data is old', stripos($r['body'], 'last data') !== false);
check('visitors never see upstream error details', strpos($r['body'], 'SECRET-UPSTREAM') === false);
$r = $member->request('/clan.php?clan=%232PP');
check('clan page says the data is old', stripos($r['body'], 'last data') !== false);

/* ---------- Server faults ---------- */

$broken = serve(array('-t', $root), array('WARSTATS_DATA_DIR' => "$tmp/missing") + $env);
$r = (new Browser($broken))->request('/index.php');
check('a server fault returns 500', $r['status'] === 500, (string)$r['status']);
check('a server fault reveals no paths', strpos($r['body'], $tmp) === false && clean($r['body']));
check('the fault page fits phones and shows the notice', has_viewport($r['body']) && has_notice($r['body']));

echo ($failures ? "$failures of $total checks FAILED" : "All $total checks passed") . "\n";
exit($failures ? 1 : 0);
