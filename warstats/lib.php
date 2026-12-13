<?php
// Shared helpers for the war stats tracker.

const CLAN_TAG = '#P92CGLQ2';
require '/var/www/coc-config.php';   // defines API_TOKEN; kept outside the web folder
const DISPLAY_TZ = 'Asia/Kolkata';
const DEFAULT_DATA_DIR = '/var/www/html/COC/warstats-data';
const POLL_THROTTLE = 120;   // seconds between API calls when triggered from the web page
const VERIFY_SSL = true;

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function data_dir(): string {
    $env = getenv('WARSTATS_DATA_DIR');
    return $env !== false && $env !== '' ? $env : DEFAULT_DATA_DIR;
}

function api_get(string $path): array {
    $ch = curl_init('https://cocproxy.royaleapi.dev/v1' . $path);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array(
        'Accept: application/json',
        'Authorization: Bearer ' . API_TOKEN,
    ));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    if (!VERIFY_SSL) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    }
    $res = curl_exec($ch);
    if ($res === false) {
        return array(null, 'cURL error: ' . curl_error($ch));
    }
    $data = json_decode($res, true);
    if (!is_array($data)) {
        return array(null, 'Could not decode API response: ' . substr($res, 0, 300));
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
        throw new RuntimeException("Data directory $dir does not exist. Create it and make it writable (see setup steps).");
    }
    if (!is_writable($dir)) {
        throw new RuntimeException("Data directory $dir is not writable by this user (" . get_current_user() . ").");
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
    return $pdo;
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
function ingest_war(PDO $db, array $war): ?int {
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
    $month = $end->setTimezone(new DateTimeZone(DISPLAY_TZ))->format('Y-m');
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
             clan_stars, clan_destruction, opp_stars, opp_destruction, result, finalized, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(clan_tag, prep_time) DO UPDATE SET
              end_ts = excluded.end_ts, month = excluded.month,
              opponent_name = excluded.opponent_name, opponent_tag = excluded.opponent_tag,
              team_size = excluded.team_size, attacks_per_member = excluded.attacks_per_member,
              clan_stars = excluded.clan_stars, clan_destruction = excluded.clan_destruction,
              opp_stars = excluded.opp_stars, opp_destruction = excluded.opp_destruction,
              result = excluded.result,
              finalized = MAX(wars.finalized, excluded.finalized),
              updated_at = excluded.updated_at');
        $st->execute(array(
            CLAN_TAG, $prep, $end->getTimestamp(), $month,
            $opp['name'] ?? null, $opp['tag'] ?? null,
            (int)($war['teamSize'] ?? 0), (int)($war['attacksPerMember'] ?? 2),
            $myStars, $myPct, $oppStars, $oppPct,
            $result, $ended ? 1 : 0, time(),
        ));

        $q = $db->prepare('SELECT id FROM wars WHERE clan_tag = ? AND prep_time = ?');
        $q->execute(array(CLAN_TAG, $prep));
        $warId = (int)$q->fetchColumn();

        $db->prepare('DELETE FROM war_players WHERE war_id = ?')->execute(array($warId));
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

// Remember who is in the clan right now (tag => name). The old list is kept if the API call fails.
function sync_members(PDO $db, bool $force = false): void {
    if (!$force && time() - (int)meta_get($db, 'members_at') < POLL_THROTTLE) {
        return;
    }
    list($clan, $err) = api_get('/clans/' . rawurlencode(CLAN_TAG));
    if ($err === null && empty($clan['memberList'])) {
        $err = 'API returned no member list';
    }
    if ($err !== null) {
        meta_set($db, 'members_error', $err);
        return;
    }
    $members = array();
    foreach ($clan['memberList'] as $m) {
        $members[$m['tag']] = $m['name'] ?? '';
    }
    meta_set($db, 'members', json_encode($members));
    meta_set($db, 'members_at', (string)time());
    meta_set($db, 'members_error', '');
}

// Current members as tag => name. Empty until the first successful sync.
function current_members(PDO $db): array {
    $m = json_decode(meta_get($db, 'members') ?? '', true);
    return is_array($m) ? $m : array();
}

// Poll the API and store whatever there is to store.
function collect(PDO $db, bool $force = false): array {
    sync_members($db, $force);
    $last = (int)meta_get($db, 'last_poll');
    if (!$force && time() - $last < POLL_THROTTLE) {
        return array('skipped', meta_get($db, 'last_state') ?? '');
    }
    list($war, $err) = api_get('/clans/' . rawurlencode(CLAN_TAG) . '/currentwar');
    if ($err !== null) {
        meta_set($db, 'last_error', $err);
        finalize_due($db);
        return array('error', $err);
    }
    meta_set($db, 'last_poll', (string)time());
    meta_set($db, 'last_error', '');
    $state = $war['state'] ?? 'unknown';
    meta_set($db, 'last_state', $state);
    ingest_war($db, $war);
    finalize_due($db);
    return array('ok', $state);
}
