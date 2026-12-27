<?php
// Data layer: config, database, API calls and war statistics. Shared by the web pages and cron.
require getenv('WARSTATS_CONFIG') ?: '/var/www/coc-config.php';   // defines API_TOKEN; kept outside the web folder

const DEFAULT_TZ = 'Asia/Kolkata';
const DEFAULT_DATA_DIR = '/var/www/warstats-data';   // outside the web folder
const POLL_THROTTLE = 120;   // seconds before an unforced check of the same clan runs again

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function data_dir(): string {
    $env = getenv('WARSTATS_DATA_DIR');
    return $env !== false && $env !== '' ? $env : DEFAULT_DATA_DIR;
}

// bcrypt reads at most 72 bytes and cannot take a null byte.
function valid_password(string $p): bool {
    return strlen($p) >= 8 && strlen($p) <= 72 && strpos($p, "\0") === false;
}

// "#abc 123" or "abc123" -> "#ABC123". Returns null if it cannot be a clan tag.
function normalize_tag(string $tag): ?string {
    $t = ltrim(strtoupper(trim($tag)), '#');
    return preg_match('/^[0289PYLQGRJCUV]{3,12}$/', $t) ? '#' . $t : null;
}

function api_get(string $path): array {
    $base = defined('API_BASE') ? API_BASE : 'https://cocproxy.royaleapi.dev/v1';
    $ch = curl_init($base . $path);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' . API_TOKEN,
    ));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    $res = curl_exec($ch);
    if ($res === false) {
        return array(null, 'cURL error: ' . curl_error($ch));
    }
    $data = json_decode($res, true);
    if (!is_array($data)) {
        return array(null, 'Could not decode API response');
    }
    if (isset($data['reason'])) {
        $msg = 'API error: ' . $data['reason'];
        if ($data['reason'] === 'accessDenied') {
            $msg .= ' (the clan war log must be public in the game)';
        } elseif (isset($data['message'])) {
            $msg .= ' - ' . $data['message'];
        }
        return array(null, $msg);
    }
    return array($data, null);
}

function parse_api_time(?string $s): ?DateTimeImmutable {
    if (!$s) {
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('Ymd\THis.v\Z', $s, new DateTimeZone('UTC'));
    return $d ?: null;
}

function db(): PDO {
    $dir = data_dir();
    if (!is_dir($dir)) {
        throw new RuntimeException("Data directory $dir does not exist. Create it and make it writable (see README).");
    }
    if (!is_writable($dir)) {
        throw new RuntimeException("Data directory $dir is not writable by the current user.");
    }
    $pdo = new PDO('sqlite:' . $dir . '/warstats.sqlite');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('CREATE TABLE IF NOT EXISTS wars (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        clan_tag TEXT NOT NULL,
        prep_time TEXT NOT NULL,
        end_ts INTEGER NOT NULL,
        month TEXT NOT NULL,
        opponent_name TEXT,
        opponent_tag TEXT,
        team_size INTEGER,
        attacks_per_member INTEGER,
        clan_stars INTEGER,
        clan_destruction REAL,
        opp_stars INTEGER,
        opp_destruction REAL,
        result TEXT,
        finalized INTEGER NOT NULL DEFAULT 0,
        updated_at INTEGER,
        UNIQUE (clan_tag, prep_time)
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS war_players (
        war_id INTEGER NOT NULL,
        player_tag TEXT NOT NULL,
        name TEXT,
        map_position INTEGER,
        townhall INTEGER,
        attacks_used INTEGER NOT NULL DEFAULT 0,
        stars INTEGER NOT NULL DEFAULT 0,
        destruction REAL NOT NULL DEFAULT 0,
        PRIMARY KEY (war_id, player_tag),
        FOREIGN KEY (war_id) REFERENCES wars(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT)');
    $pdo->exec("CREATE TABLE IF NOT EXISTS clans (
        tag TEXT PRIMARY KEY,
        name TEXT NOT NULL DEFAULT '',
        timezone TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'pending',
        password_hash TEXT NOT NULL,
        created_at INTEGER NOT NULL,
        checked_at INTEGER NOT NULL DEFAULT 0,
        members_json TEXT,
        members_at INTEGER,
        clan_json TEXT,
        clan_error TEXT,
        war_json TEXT,
        war_at INTEGER,
        war_error TEXT
    )");
    $pdo->exec('CREATE TABLE IF NOT EXISTS attempts (ip TEXT NOT NULL, kind TEXT NOT NULL, ts INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS cwl_wars (
        clan_tag TEXT NOT NULL,
        war_tag TEXT NOT NULL,
        ours INTEGER NOT NULL,
        done INTEGER NOT NULL,
        PRIMARY KEY (clan_tag, war_tag)
    )');
    add_column($pdo, 'wars', 'war_type', "TEXT NOT NULL DEFAULT 'regular'");
    add_column($pdo, 'clans', 'cwl_error', 'TEXT');
    return $pdo;
}

// Upgrades a database made by an earlier version. Names come only from this code.
function add_column(PDO $db, string $table, string $column, string $definition): void {
    $has = function () use ($db, $table, $column) {
        return in_array($column, array_column($db->query("PRAGMA table_info($table)")->fetchAll(), 'name'), true);
    };
    if ($has()) {
        return;
    }
    try {
        $db->exec("ALTER TABLE $table ADD COLUMN $column $definition");
    } catch (PDOException $e) {
        if (!$has()) {   // otherwise cron and a page load added it at the same moment
            throw $e;
        }
    }
}

function meta_get(PDO $db, string $k): ?string {
    $st = $db->prepare('SELECT v FROM meta WHERE k = ?');
    $st->execute(array($k));
    $v = $st->fetchColumn();
    return $v === false ? null : $v;
}

function meta_set(PDO $db, string $k, string $v): void {
    $st = $db->prepare('INSERT INTO meta (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v');
    $st->execute(array($k, $v));
}

function clan_get(PDO $db, string $tag): ?array {
    $st = $db->prepare('SELECT * FROM clans WHERE tag = ?');
    $st->execute(array($tag));
    $row = $st->fetch();
    return $row ?: null;
}

function clan_update(PDO $db, string $tag, array $values): void {
    // Column names come only from this code, never from user input.
    $set = implode(', ', array_map(function ($c) { return "$c = ?"; }, array_keys($values)));
    $st = $db->prepare("UPDATE clans SET $set WHERE tag = ?");
    $st->execute(array_merge(array_values($values), array($tag)));
}

// Current members as tag => name. Empty until the first successful check.
function current_members(array $clan): array {
    $m = json_decode($clan['members_json'] ?? '', true);
    return is_array($m) ? $m : array();
}

function war_result(?int $myStars, ?float $myPct, ?int $oppStars, ?float $oppPct): string {
    if ($myStars !== $oppStars) {
        return $myStars > $oppStars ? 'win' : 'loss';
    }
    if (abs($myPct - $oppPct) < 0.0001) {
        return 'tie';
    }
    return $myPct > $oppPct ? 'win' : 'loss';
}

// Save (or update) a war snapshot. Called while the war is running and once it has ended.
function ingest_war(PDO $db, string $clanTag, string $timezone, array $war, string $type = 'regular'): ?int {
    $state = $war['state'] ?? '';
    if ($state !== 'inWar' && $state !== 'warEnded') {
        return null;
    }
    $prep = $war['preparationStartTime'] ?? null;
    $end = parse_api_time($war['endTime'] ?? null);
    if (!$prep || !$end) {
        return null;
    }
    $clan = $war['clan'] ?? array();
    $opp = $war['opponent'] ?? array();
    $month = $end->setTimezone(new DateTimeZone($timezone))->format('Y-m');
    $ended = ($state === 'warEnded');

    $myStars = (int)($clan['stars'] ?? 0);
    $myPct = (float)($clan['destructionPercentage'] ?? 0);
    $oppStars = (int)($opp['stars'] ?? 0);
    $oppPct = (float)($opp['destructionPercentage'] ?? 0);
    $result = $ended ? war_result($myStars, $myPct, $oppStars, $oppPct) : null;

    $db->beginTransaction();
    try {
        $st = $db->prepare('INSERT INTO wars
            (clan_tag, prep_time, end_ts, month, opponent_name, opponent_tag, team_size, attacks_per_member,
             clan_stars, clan_destruction, opp_stars, opp_destruction, result, finalized, updated_at, war_type)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(clan_tag, prep_time) DO UPDATE SET
              end_ts = excluded.end_ts, month = excluded.month,
              opponent_name = excluded.opponent_name, opponent_tag = excluded.opponent_tag,
              team_size = excluded.team_size, attacks_per_member = excluded.attacks_per_member,
              clan_stars = excluded.clan_stars, clan_destruction = excluded.clan_destruction,
              opp_stars = excluded.opp_stars, opp_destruction = excluded.opp_destruction,
              result = COALESCE(excluded.result, wars.result),
              finalized = MAX(wars.finalized, excluded.finalized),
              updated_at = excluded.updated_at');
        $st->execute(array(
            $clanTag, $prep, $end->getTimestamp(), $month,
            $opp['name'] ?? null, $opp['tag'] ?? null,
            (int)($war['teamSize'] ?? 0), (int)($war['attacksPerMember'] ?? 2),
            $myStars, $myPct, $oppStars, $oppPct,
            $result, $ended ? 1 : 0, time(), $type,
        ));

        $q = $db->prepare('SELECT id FROM wars WHERE clan_tag = ? AND prep_time = ?');
        $q->execute(array($clanTag, $prep));
        $warId = (int)$q->fetchColumn();

        // A reply without members is incomplete: keep the player stats already stored.
        if (!empty($clan['members'])) {
            $db->prepare('DELETE FROM war_players WHERE war_id = ?')->execute(array($warId));
        }
        $ins = $db->prepare('INSERT INTO war_players
            (war_id, player_tag, name, map_position, townhall, attacks_used, stars, destruction)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach (($clan['members'] ?? array()) as $m) {
            $stars = 0;
            $pct = 0.0;
            $atks = $m['attacks'] ?? array();
            foreach ($atks as $a) {
                $stars += (int)($a['stars'] ?? 0);
                $pct += (float)($a['destructionPercentage'] ?? 0);
            }
            $ins->execute(array(
                $warId, $m['tag'] ?? '', $m['name'] ?? '',
                (int)($m['mapPosition'] ?? 0), (int)($m['townhallLevel'] ?? 0),
                count($atks), $stars, $pct,
            ));
        }
        $db->commit();
        return $warId;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

// A war whose end time has passed counts as finished, even if we only caught it mid-battle.
function finalize_due(PDO $db): int {
    $st = $db->prepare('SELECT id, clan_stars, clan_destruction, opp_stars, opp_destruction
                        FROM wars WHERE finalized = 0 AND end_ts <= ?');
    $st->execute(array(time()));
    $rows = $st->fetchAll();
    $up = $db->prepare('UPDATE wars SET finalized = 1, result = ? WHERE id = ?');
    foreach ($rows as $r) {
        $res = war_result((int)$r['clan_stars'], (float)$r['clan_destruction'],
                          (int)$r['opp_stars'], (float)$r['opp_destruction']);
        $up->execute(array($res, $r['id']));
    }
    return count($rows);
}

// Store this clan's Clan War League wars. Returns array(war being played now or null, error or null).
// The API lists every war in the group, so wars already known to be finished or another clan's are skipped.
function sync_cwl(PDO $db, string $tag, string $timezone): array {
    list($group, $err) = api_get('/clans/' . rawurlencode($tag) . '/currentwar/leaguegroup');
    if ($err !== null) {
        // "notFound" only means the clan is not in a league right now.
        return array(null, strpos($err, 'notFound') !== false ? null : $err);
    }
    $find = $db->prepare('SELECT ours, done FROM cwl_wars WHERE clan_tag = ? AND war_tag = ?');
    $save = $db->prepare('INSERT INTO cwl_wars (clan_tag, war_tag, ours, done) VALUES (?, ?, ?, ?)
                          ON CONFLICT(clan_tag, war_tag) DO UPDATE SET ours = excluded.ours, done = excluded.done');
    $battle = null;
    $preparation = null;
    $error = null;
    foreach (($group['rounds'] ?? array()) as $round) {
        $warTags = array_diff($round['warTags'] ?? array(), array('#0'));   // "#0" = not drawn yet
        $known = array();
        foreach ($warTags as $warTag) {
            $find->execute(array($tag, $warTag));
            $known[$warTag] = $find->fetch() ?: null;
        }
        // Each round has one war of ours. Once it is known, ignore the others.
        foreach ($known as $warTag => $row) {
            if ($row && $row['ours']) {
                $warTags = array($warTag);
            }
        }
        foreach ($warTags as $warTag) {
            $row = $known[$warTag];
            if ($row && ($row['done'] || !$row['ours'])) {
                continue;
            }
            list($war, $err) = api_get('/clanwarleagues/wars/' . rawurlencode($warTag));
            if ($err !== null) {
                $error = $err;
                continue;
            }
            if (($war['opponent']['tag'] ?? '') === $tag) {   // our clan can be listed on either side
                list($war['clan'], $war['opponent']) = array($war['opponent'], $war['clan']);
            } elseif (($war['clan']['tag'] ?? '') !== $tag) {
                $save->execute(array($tag, $warTag, 0, 1));
                continue;
            }
            $war['attacksPerMember'] = 1;
            $war['isCwl'] = true;
            ingest_war($db, $tag, $timezone, $war, 'cwl');
            $state = $war['state'] ?? '';
            $save->execute(array($tag, $warTag, 1, $state === 'warEnded' ? 1 : 0));
            if ($state === 'inWar') {
                $battle = $war;
            } elseif ($state === 'preparation') {
                $preparation = $war;
            }
            break;
        }
    }
    return array($battle ?? $preparation, $error);
}

// Fetch one clan and its current war and store both. Pages only ever show this stored copy.
// Called by cron, setup and clan approval, never by ordinary page visits.
// A failed request keeps the previous data and records the error.
function refresh_clan(PDO $db, string $tag, bool $force = false): array {
    $row = clan_get($db, $tag);
    if (!$row || $row['status'] !== 'approved') {
        return array('skipped', 'not an approved clan');
    }
    if (!$force && time() - (int)$row['checked_at'] < POLL_THROTTLE) {
        finalize_due($db);
        return array('skipped', 'checked recently');
    }
    clan_update($db, $tag, array('checked_at' => time()));
    $errors = array();

    list($clan, $err) = api_get('/clans/' . rawurlencode($tag));
    if ($err === null && empty($clan['memberList'])) {
        $err = 'API returned no member list';
    }
    if ($err !== null) {
        $errors[] = $err;
        clan_update($db, $tag, array('clan_error' => $err));
    } else {
        $members = array();
        foreach ($clan['memberList'] as $m) {
            $members[$m['tag']] = $m['name'] ?? '';
        }
        clan_update($db, $tag, array(
            'name' => $clan['name'] ?? '', 'clan_json' => json_encode($clan),
            'members_json' => json_encode($members), 'members_at' => time(), 'clan_error' => null,
        ));
    }

    list($war, $err) = api_get('/clans/' . rawurlencode($tag) . '/currentwar');
    if ($err === null && !isset($war['state'])) {
        $err = 'Unexpected API response for the current war';
    }
    if ($err === null) {
        ingest_war($db, $tag, $row['timezone'], $war);
    }

    list($cwlWar, $cwlErr) = sync_cwl($db, $tag, $row['timezone']);
    clan_update($db, $tag, array('cwl_error' => $cwlErr));
    if ($cwlErr !== null) {
        $errors[] = $cwlErr;
    }
    // During CWL the regular endpoint has no war to show, so show the league war instead.
    if ($cwlWar && ($err !== null || !in_array($war['state'], array('preparation', 'inWar'), true))) {
        $war = $cwlWar;
        $err = null;
    }

    if ($err !== null) {
        $errors[] = $err;
        clan_update($db, $tag, array('war_error' => $err));
    } else {
        clan_update($db, $tag, array('war_json' => json_encode($war), 'war_at' => time(), 'war_error' => null));
    }
    finalize_due($db);
    return $errors ? array('error', implode('; ', array_unique($errors)))
                   : array('ok', $war['state'] . (empty($war['isCwl']) ? '' : ' (CWL)'));
}

// Check every approved clan. One clan failing does not stop the others.
function collect_all(PDO $db): array {
    $results = array();
    $tags = $db->query("SELECT tag FROM clans WHERE status = 'approved' ORDER BY tag")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tags as $tag) {
        try {
            $results[$tag] = refresh_clan($db, $tag, true);
        } catch (Throwable $e) {
            $results[$tag] = array('error', $e->getMessage());
        }
    }
    return $results;
}
