<?php
require __DIR__ . '/web.php';

$fatal = null;
$months = array();
$rows = array();
$wars = array();
$members = array();
$membersAt = null;
$membersError = null;
$idle = 0;

$markLeft = !empty($_GET['mark']);
$hideLeft = !empty($_GET['hide']);

$db = db();
$clan = require_clan($db, '../');
$clanTag = $clan['tag'];
$tz = new DateTimeZone($clan['timezone']);
$thisMonth = (new DateTimeImmutable('now', $tz))->format('Y-m');

$sorts = array(
    'stars'    => 'Stars',
    'pct'      => 'Total %',
    'avgpct'   => 'Avg % / attack',
    'avgstars' => 'Avg stars / attack',
    'wars'     => 'Wars',
    'attacks'  => 'Attacks used',
);
$types = array('all' => 'All wars', 'regular' => 'Regular wars', 'cwl' => 'Clan War League');
$type = param($_GET, 'type');
if (!isset($types[$type])) {
    $type = 'all';
}

$sort = param($_GET, 'sort') ?: 'stars';
if (!isset($sorts[$sort])) {
    $sort = 'stars';
}

try {

    $st = $db->prepare('SELECT DISTINCT month FROM wars WHERE clan_tag = ? AND finalized = 1 ORDER BY month DESC');
    $st->execute(array($clanTag));
    $months = $st->fetchAll(PDO::FETCH_COLUMN);
    $members = current_members($clan);
    $membersAt = $clan['members_at'];
    $membersError = $clan['clan_error'];

    $month = param($_GET, 'month');
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])\z/', $month)) {
        // The current month is worth showing even before its first war ends, as it lists every member.
        $month = in_array($thisMonth, $months, true) || !$months || $members ? $thisMonth : $months[0];
    }
    foreach (array($thisMonth, $month) as $m) {
        if (!in_array($m, $months, true)) {
            $months[] = $m;
        }
    }
    rsort($months);

    $st = $db->prepare('SELECT wp.player_tag, wp.name, wp.attacks_used, wp.stars, wp.destruction,
                               w.attacks_per_member, w.end_ts
                        FROM war_players wp JOIN wars w ON w.id = wp.war_id
                        WHERE w.clan_tag = ? AND w.finalized = 1 AND w.month = ? AND ? IN (\'all\', w.war_type)
                        ORDER BY w.end_ts ASC');
    $st->execute(array($clanTag, $month, $type));
    $players = array();
    foreach ($st->fetchAll() as $r) {
        $t = $r['player_tag'];
        if (!isset($players[$t])) {
            $players[$t] = array('name' => $r['name'], 'wars' => 0, 'attacks' => 0,
                                 'possible' => 0, 'stars' => 0, 'pct' => 0.0);
        }
        $p = &$players[$t];
        $p['name'] = $r['name'];            // latest name wins (rows are oldest first)
        $p['wars'] += 1;
        $p['attacks'] += (int)$r['attacks_used'];
        $p['possible'] += (int)$r['attacks_per_member'];
        $p['stars'] += (int)$r['stars'];
        $p['pct'] += (float)$r['destruction'];
        unset($p);
    }
    $inWarNow = array();
    if ($month === $thisMonth) {
        // Add current members who have no finished war this month.
        foreach ($members as $tag => $name) {
            if (!isset($players[$tag])) {
                $players[$tag] = array('name' => $name, 'wars' => 0, 'attacks' => 0,
                                       'possible' => 0, 'stars' => 0, 'pct' => 0.0);
            }
        }
        $st = $db->prepare('SELECT wp.player_tag FROM war_players wp
            JOIN wars w ON w.id = wp.war_id WHERE w.clan_tag = ? AND w.finalized = 0 AND ? IN (\'all\', w.war_type)');
        $st->execute(array($clanTag, $type));
        $inWarNow = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
    }
    foreach ($players as $tag => $p) {
        $p['tag'] = $tag;
        // Without a member list nobody can be said to have left.
        $p['left'] = $members && !isset($members[$tag]);
        if ($hideLeft && $p['left']) {
            continue;
        }
        $p['in_war'] = isset($inWarNow[$tag]);
        if ($p['wars'] === 0) {
            $idle++;
        }
        $p['avgpct'] = $p['attacks'] > 0 ? $p['pct'] / $p['attacks'] : 0;
        $p['avgstars'] = $p['attacks'] > 0 ? $p['stars'] / $p['attacks'] : 0;
        $rows[] = $p;
    }
    usort($rows, function ($a, $b) use ($sort) {
        // Members with no wars always go to the bottom.
        $c = ($a['wars'] === 0) <=> ($b['wars'] === 0);
        if ($c !== 0) {
            return $c;
        }
        $c = $b[$sort] <=> $a[$sort];
        if ($c !== 0) {
            return $c;
        }
        $c = $b['stars'] <=> $a['stars'];
        if ($c !== 0) {
            return $c;
        }
        $c = $b['pct'] <=> $a['pct'];
        return $c !== 0 ? $c : strcasecmp($a['name'], $b['name']);
    });

    $st = $db->prepare('SELECT * FROM wars WHERE clan_tag = ? AND finalized = 1 AND month = ? AND ? IN (\'all\', war_type) ORDER BY end_ts DESC');
    $st->execute(array($clanTag, $month, $type));
    $wars = $st->fetchAll();
} catch (Throwable $e) {
    error_log('war tracker: ' . $e);
    $fatal = 'Could not load the leaderboard. The details are in the server log.';
    $month = $thisMonth;
}

$stateLabels = array(
    'notInWar' => 'not in a war', 'preparation' => 'in preparation day',
    'inWar' => 'on battle day (tracked live, saved when it ends)', 'warEnded' => 'war just ended (saved)',
);
function month_label(string $m): string {
    $d = DateTimeImmutable::createFromFormat('Y-m-d', $m . '-01');
    return $d ? $d->format('F Y') : $m;
}
?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>War stats leaderboard</title>
  <style>
    body { font-family: Arial, Helvetica, sans-serif; margin: 15px; color: #222; }
    h1 { margin: 0 0 5px; }
    h2 { margin: 25px 0 8px; }
    .error { background: #fdd; border: 1px solid #c00; color: #800; padding: 10px; margin: 10px 0; white-space: pre-wrap; }
    .status { color: #555; margin: 5px 0 15px; font-size: 0.95em; }
    form { margin: 10px 0; }
    select { padding: 4px; }
    .toggles { margin-top: 10px; }
    .toggles label { display: inline-block; margin-right: 18px; }
    table { border-collapse: collapse; width: 100%; }
    th, td { padding: 7px 9px; text-align: right; border-bottom: 1px solid #ddd; white-space: nowrap; }
    th:nth-child(1), td:nth-child(1), th:nth-child(2), td:nth-child(2) { text-align: left; }
    thead th { background: #aaa; color: #fff; text-shadow: 1px 1px 0 #000; }
    thead th a { color: #fff; text-decoration: none; }
    thead th.active { background: #777; }
    tbody tr:nth-child(even) { background: #f2f2f2; }
    tbody tr:hover { background: #f5f5f5; }
    .star { color: #e6a800; }
    .grey { color: grey; }
    .win { color: #1a7f1a; font-weight: bold; }
    .loss { color: #b00; font-weight: bold; }
    .tie { color: #666; font-weight: bold; }
    tbody tr.left td { background: #fdd; }
    tbody tr.left b, .left-tag { color: #b00; }
    .left-tag, .war-tag { font-size: 0.85em; }
    .war-tag { color: #1a7f1a; }
    .empty { background: #eee; border-radius: 10px; padding: 20px; text-align: center; }
    .scroll { overflow-x: auto; }
    .filters { display: flex; flex-wrap: wrap; gap: 10px 16px; }
    .filters > label { display: flex; flex-direction: column; gap: 3px; font-size: 14px; color: #555; }
    .toggles label { min-height: 44px; line-height: 44px; }
    @media (max-width: 600px) {
      .filters > label { flex: 1 1 140px; }
      .toggles label { display: block; }
      .board th, .board td { padding: 8px 5px; font-size: 14px; }
      .board thead th { white-space: normal; vertical-align: bottom; }
      /* Rank and player stay in view while the other columns scroll */
      .board th:nth-child(-n+2), .board td:nth-child(-n+2) { position: sticky; left: 0; }
      .board th:nth-child(1), .board td:nth-child(1) { width: 28px; min-width: 28px; }
      .board th:nth-child(2), .board td:nth-child(2) { left: 28px; }
      .board td:nth-child(2) { white-space: normal; min-width: 108px; max-width: 128px; }
      .board td:nth-child(2) .grey { display: block; font-size: 12px; }
      .board tbody td:nth-child(-n+2) { background: #fff; }
      .board tbody tr:nth-child(even) td:nth-child(-n+2) { background: #f2f2f2; }
      .board tbody tr.left td:nth-child(-n+2) { background: #fdd; }
    }
    <?php echo PHONE_CSS; ?>
  </style>
</head>
<body>
  <?php echo nav($clan, '../', 'board'); ?>
  <?php echo stale_notice($clan); ?>
  <h1>War stats leaderboard</h1>
<?php if ($fatal !== null): ?>
  <div class="error"><?php echo h($fatal); ?></div>
<?php else: ?>
  <div class="status">
    <?php echo h($clan['name'] ?: $clan['tag']); ?> is currently <?php
      $state = json_decode($clan['war_json'] ?? '', true)['state'] ?? '';
      echo h($stateLabels[$state] ?? ($state ?: 'unknown')); ?>.
    Last war check: <?php echo $clan['war_at'] ? h((new DateTimeImmutable('@' . $clan['war_at']))->setTimezone($tz)->format('d M Y, H:i')) : 'never'; ?>
    (<?php echo h($clan['timezone']); ?>).
  </div>
<?php if ($clan['war_error']): ?>
  <div class="error"><?php echo h(public_error($clan['war_error'])); ?></div>
<?php endif; ?>
<?php if ($clan['cwl_error']): ?>
  <div class="error"><?php echo h(public_error($clan['cwl_error'])); ?></div>
<?php endif; ?>

  <form method="get">
    <input type="hidden" name="clan" value="<?php echo h($clan['tag']); ?>">
    <div class="filters">
    <label>Month
    <select name="month" onchange="this.form.submit()">
<?php foreach ($months as $m): ?>
      <option value="<?php echo h($m); ?>"<?php echo $m === $month ? ' selected' : ''; ?>><?php echo h(month_label($m)); ?></option>
<?php endforeach; ?>
    </select></label>
    <label>War type
    <select name="type" onchange="this.form.submit()">
<?php foreach ($types as $k => $label): ?>
      <option value="<?php echo h($k); ?>"<?php echo $k === $type ? ' selected' : ''; ?>><?php echo h($label); ?></option>
<?php endforeach; ?>
    </select></label>
    <label>Rank by
    <select name="sort" onchange="this.form.submit()">
<?php foreach ($sorts as $k => $label): ?>
      <option value="<?php echo h($k); ?>"<?php echo $k === $sort ? ' selected' : ''; ?>><?php echo h($label); ?></option>
<?php endforeach; ?>
    </select></label>
    </div>
    <div class="toggles">
      <label><input type="checkbox" name="mark" value="1" onchange="this.form.submit()"<?php echo $markLeft ? ' checked' : ''; ?>> Mark players not in clan red</label>
      <label><input type="checkbox" name="hide" value="1" onchange="this.form.submit()"<?php echo $hideLeft ? ' checked' : ''; ?>> Hide players not in clan</label>
    </div>
    <noscript><button type="submit">Go</button></noscript>
  </form>

<?php if ($membersError): ?>
  <div class="error">Could not refresh the member list. <?php echo h(public_error($membersError)); ?><?php
    echo $membersAt ? h(' (using the list from ' . (new DateTimeImmutable('@' . $membersAt))->setTimezone($tz)->format('d M Y, H:i') . ')') : ''; ?></div>
<?php endif; ?>
<?php if (!$members && ($markLeft || $hideLeft)): ?>
  <div class="error">The member list has not been fetched yet, so no player can be marked or hidden.</div>
<?php endif; ?>

  <h2>Leaderboard &ndash; <?php echo h(month_label($month)); ?></h2>
<?php if (!$rows): ?>
  <div class="empty">No finished wars recorded for this month yet.</div>
<?php else: ?>
<?php if ($month === $thisMonth && $members): ?>
  <div class="status">Members with no finished war this month: <b><?php echo h($idle); ?></b> (listed at the bottom).</div>
<?php endif; ?>
  <div class="scroll">
  <table class="board">
    <thead>
      <tr>
        <th>#</th><th>Player</th>
<?php
$cols = array('wars' => 'Wars', 'attacks' => 'Attacks used', 'stars' => 'Stars', 'pct' => 'Total %',
              'avgpct' => 'Avg % / attack', 'avgstars' => 'Avg stars / attack');
foreach ($cols as $k => $label):
    $q = http_build_query(array('clan' => $clan['tag'], 'month' => $month, 'type' => $type, 'sort' => $k)
                          + ($markLeft ? array('mark' => 1) : array())
                          + ($hideLeft ? array('hide' => 1) : array()));
?>
        <th class="<?php echo $k === $sort ? 'active' : ''; ?>"><a href="?<?php echo h($q); ?>"><?php echo h($label); ?></a></th>
<?php endforeach; ?>
        <th>Missed attacks</th>
      </tr>
    </thead>
    <tbody>
<?php foreach ($rows as $i => $p): ?>
      <tr<?php echo $markLeft && $p['left'] ? ' class="left"' : ''; ?>>
        <td><?php echo $p['wars'] > 0 ? $i + 1 : '&ndash;'; ?></td>
        <td><b><?php echo h($p['name']); ?></b> <span class="grey"><?php echo h($p['tag']); ?></span>
<?php if ($markLeft && $p['left']): ?>
          <span class="left-tag">not in clan</span>
<?php endif; ?>
<?php if ($p['wars'] === 0 && $p['in_war']): ?>
          <span class="war-tag">in current war</span>
<?php endif; ?>
        </td>
        <td><?php echo h($p['wars']); ?></td>
        <td><?php echo h($p['attacks']); ?>/<?php echo h($p['possible']); ?></td>
        <td><span class="star">&#9733;</span> <?php echo h($p['stars']); ?></td>
        <td><?php echo h(number_format($p['pct'], 0)); ?>%</td>
        <td><?php echo h(number_format($p['avgpct'], 1)); ?>%</td>
        <td><?php echo h(number_format($p['avgstars'], 2)); ?></td>
        <td><?php echo h($p['possible'] - $p['attacks']); ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
  </div>
<?php endif; ?>

  <h2>Wars counted</h2>
<?php if (!$wars): ?>
  <div class="empty">Nothing yet.</div>
<?php else: ?>
  <div class="scroll">
  <table>
    <thead><tr><th>Ended</th><th>Type</th><th>Opponent</th><th>Size</th><th>Result</th><th>Our stars</th><th>Their stars</th><th>Our %</th><th>Their %</th></tr></thead>
    <tbody>
<?php foreach ($wars as $w): ?>
      <tr>
        <td><?php echo h((new DateTimeImmutable('@' . $w['end_ts']))->setTimezone($tz)->format('d M Y, H:i')); ?></td>
        <td><?php echo $w['war_type'] === 'cwl' ? 'CWL' : 'Regular'; ?></td>
        <td><?php echo h($w['opponent_name']); ?></td>
        <td><?php echo h($w['team_size']); ?></td>
        <td class="<?php echo h($w['result']); ?>"><?php echo h(strtoupper((string)$w['result'])); ?></td>
        <td><?php echo h($w['clan_stars']); ?></td>
        <td><?php echo h($w['opp_stars']); ?></td>
        <td><?php echo h(number_format((float)$w['clan_destruction'], 2)); ?>%</td>
        <td><?php echo h(number_format((float)$w['opp_destruction'], 2)); ?>%</td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
  </div>
<?php endif; ?>
<?php endif; ?>
<?php echo POLICY_NOTICE; ?>
</body>
</html>
