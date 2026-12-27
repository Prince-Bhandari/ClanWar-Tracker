<?php
// Stand-in for the Clash of Clans API, used only by tests/run.php through PHP's built-in server.
// FAKE_API_STATE is a JSON file: {"fail": ["#TAG"], "cwl": ["#TAG"]}. FAKE_API_LOG records each request.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(403);
    exit;
}

$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
file_put_contents(getenv('FAKE_API_LOG'), $path . "\n", FILE_APPEND | LOCK_EX);
$state = json_decode((string)@file_get_contents(getenv('FAKE_API_STATE')), true) ?: array();
header('Content-Type: application/json');

function reply(array $data): void {
    echo json_encode($data);
    exit;
}

function api_time(int $ts): string {
    return gmdate('Ymd\THis', $ts) . '.000Z';
}

const HOSTILE_NAME = '<script>alert("x")</script>';

function side(string $tag, string $name, int $attacks): array {
    $members = array();
    foreach (array(array('#P2', HOSTILE_NAME), array('#P8', 'A Very Long Player Name')) as $i => list($p, $n)) {
        $list = array();
        for ($a = 0; $a < $attacks; $a++) {
            $list[] = array('stars' => 3, 'destructionPercentage' => 100);
        }
        $members[] = array('tag' => $p, 'name' => $n, 'mapPosition' => $i + 1, 'townhallLevel' => 16,
                           'attacks' => $list);
    }
    return array('tag' => $tag, 'name' => $name, 'stars' => 6, 'destructionPercentage' => 100,
                 'attacks' => 2 * $attacks, 'badgeUrls' => array('medium' => ''), 'members' => $members);
}

function war(array $clan, array $opponent, int $attacksPerMember): array {
    $end = time() - 3600;
    return array('state' => 'warEnded', 'teamSize' => 2, 'attacksPerMember' => $attacksPerMember,
                 'preparationStartTime' => api_time($end - 169200), 'startTime' => api_time($end - 86400),
                 'endTime' => api_time($end), 'clan' => $clan, 'opponent' => $opponent);
}

if (preg_match('~^/v1/clanwarleagues/wars/(#[A-Z0-9]+)$~', $path, $m)) {
    // Our clan is listed as the opponent on purpose: the tracker has to swap the sides.
    $ours = '#' . substr($m[1], 2);
    $war = war(side('#YYY', 'League Rival', 1), side($ours, 'Test Clan', 1), 1);
    $war['preparationStartTime'] = api_time(time() - 500000);   // a different war from the regular one
    unset($war['attacksPerMember']);
    reply($war);
}

if (!preg_match('~^/v1/clans/(#[A-Z0-9]+)(/currentwar(/leaguegroup)?)?$~', $path, $m)) {
    reply(array('reason' => 'notFound'));
}
$tag = $m[1];
if (in_array($tag, $state['fail'] ?? array(), true)) {
    reply(array('reason' => 'inMaintenance', 'message' => 'SECRET-UPSTREAM-DETAIL'));
}
if (!empty($m[3])) {
    if (!in_array($tag, $state['cwl'] ?? array(), true)) {
        reply(array('reason' => 'notFound'));
    }
    reply(array('rounds' => array(array('warTags' => array('#C' . substr($tag, 1))))));
}
if (!empty($m[2])) {
    reply(war(side($tag, 'Test Clan', 2), side('#UUU', 'Rival ' . substr($tag, 1), 2), 2));
}
$members = array();
foreach (array(array('#P2', HOSTILE_NAME, 'leader'), array('#P8', 'A Very Long Player Name', 'coLeader'),
               array('#P9', 'Newcomer', 'admin')) as $i => list($p, $n, $role)) {
    $members[] = array('tag' => $p, 'name' => $n, 'role' => $role, 'clanRank' => $i + 1, 'expLevel' => 180,
                       'trophies' => 5200, 'donations' => 1200, 'donationsReceived' => 900);
}
reply(array('tag' => $tag, 'name' => 'Test Clan', 'description' => 'A friendly clan that wars twice a week.',
            'clanPoints' => 42000, 'warWins' => 310, 'warWinStreak' => 4, 'members' => 3, 'type' => 'inviteOnly',
            'requiredTrophies' => 2000, 'warFrequency' => 'always', 'location' => array('name' => 'India'),
            'memberList' => $members));
