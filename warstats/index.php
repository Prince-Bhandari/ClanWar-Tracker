<?php
require __DIR__ . '/web.php';

$fatal = null;
$months = array();
$rows = array();
$wars = array();
$members = array();
$membersAt = null;
$membersError = null;

$view = param($_GET, 'view') === 'wars' ? 'wars' : 'ranks';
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

// "2026-12" as "December 2026", or in another date format.
function month_label(string $m, string $format = 'F Y'): string {
    $d = DateTimeImmutable::createFromFormat('Y-m-d', $m . '-01');
    return $d ? $d->format($format) : $m;
}

// A link to this page with the current choices, changing only what is given.
function board_url(array $current, array $change): string {
    return '?' . http_build_query(array_filter($change + $current, function ($v) { return $v !== null; }));
}
$choices = array('clan' => $clan['tag'], 'month' => $month, 'type' => $type, 'sort' => $sort,
                 'hide' => $hideLeft ? 1 : null, 'view' => $view === 'wars' ? 'wars' : null);

// The large number on the right of a row follows "Rank by". Returns array(value, unit, shows a star).
function shown_value(array $p, string $sort): array {
    switch ($sort) {
        case 'pct':      return array(number_format($p['pct'], 0) . '%', 'total', false);
        case 'avgpct':   return array(number_format($p['avgpct'], 1) . '%', 'per attack', false);
        case 'avgstars': return array(number_format($p['avgstars'], 2), 'per attack', true);
        case 'wars':     return array((string)$p['wars'], $p['wars'] === 1 ? 'war' : 'wars', false);
        case 'attacks':  return array((string)$p['attacks'], $p['attacks'] === 1 ? 'attack' : 'attacks', false);
        default:         return array((string)$p['stars'], '', true);
    }
}

$won = $lost = $tied = 0;
foreach ($wars as $w) {
    $won += $w['result'] === 'win' ? 1 : 0;
    $lost += $w['result'] === 'loss' ? 1 : 0;
    $tied += $w['result'] === 'tie' ? 1 : 0;
}

page_start('War ranks', 0, true);
echo clan_header($clan, $clan['tag'] . ' · ' . updated_label($clan['war_at']));
echo stale_notice($clan);

if ($fatal !== null) {
    echo '<p class="error" role="alert">' . h($fatal) . '</p>';
    page_end(clan_tabs($clan, 'board'));
    exit;
}
foreach (array_unique(array_filter(array($clan['war_error'], $clan['cwl_error']))) as $e) {
    echo warn_box(public_error($e));
}
if ($membersError) {
    echo warn_box('Could not refresh the member list. ' . public_error($membersError)
        . ($membersAt ? ' Using the list from ' . (new DateTimeImmutable('@' . $membersAt))->setTimezone($tz)->format('d M Y, H:i') . '.' : ''));
}
if (!$members && $hideLeft) {
    echo warn_box('The member list has not been fetched yet, so no player can be hidden.');
}
?>
<form method="get" id="filters" class="pair filters">
  <input type="hidden" name="clan" value="<?php echo h($clan['tag']); ?>">
  <input type="hidden" name="type" value="<?php echo h($type); ?>">
<?php if ($view === 'wars'): ?>
  <input type="hidden" name="view" value="wars">
<?php endif; ?>
  <select name="month" aria-label="Month" data-autosubmit>
<?php foreach ($months as $m): ?>
    <option value="<?php echo h($m); ?>"<?php echo $m === $month ? ' selected' : ''; ?>><?php echo h(month_label($m, 'M Y')); ?></option>
<?php endforeach; ?>
  </select>
  <select name="sort" aria-label="Rank by" data-autosubmit>
<?php foreach ($sorts as $k => $label): ?>
    <option value="<?php echo h($k); ?>"<?php echo $k === $sort ? ' selected' : ''; ?>><?php echo h($label); ?></option>
<?php endforeach; ?>
  </select>
  <noscript><button class="button">Apply</button></noscript>
</form>

<nav class="segments" aria-label="War type">
<?php foreach (array('all' => 'All wars', 'regular' => 'Regular', 'cwl' => 'CWL') as $k => $label): ?>
  <a href="<?php echo h(board_url($choices, array('type' => $k))); ?>"<?php echo $k === $type ? ' aria-current="true"' : ''; ?>><?php echo h($label); ?></a>
<?php endforeach; ?>
</nav>

<?php if ($view === 'wars'): ?>
<a class="button textlink start" href="<?php echo h(board_url($choices, array('view' => null))); ?>">&#8249; Back to ranks</a>
<h2>Wars counted</h2>
<?php endif; ?>
<?php if (!$wars): ?>
<div class="card center">
  <b><?php echo h($month === $thisMonth ? 'No finished wars yet this month' : 'No finished wars in ' . month_label($month)); ?></b>
  <span class="muted">Stars and ranks appear after a war ends.</span>
  <a class="textlink" href="<?php echo h('../war.php?clan=' . rawurlencode($clan['tag'])); ?>">See the current war</a>
</div>
<?php endif; ?>

<?php if ($view === 'wars'): ?>
<ul class="cards">
<?php $results = array('win' => array('Won', 'good'), 'loss' => array('Lost', 'bad'), 'tie' => array('Tied', 'muted'));
foreach ($wars as $w): list($word, $class) = $results[$w['result']] ?? array('-', 'muted'); ?>
  <li class="card">
    <div class="split"><b>vs <?php echo h($w['opponent_name']); ?></b><b class="<?php echo $class; ?>"><?php echo $word; ?></b></div>
    <div class="split">
      <span><span class="star" aria-hidden="true">&#9733;</span><span class="sr">Stars</span> <?php echo h($w['clan_stars']); ?> &#8211; <?php echo h($w['opp_stars']); ?></span>
      <span><?php echo h(number_format((float)$w['clan_destruction'], 2)); ?>% &#8211; <?php echo h(number_format((float)$w['opp_destruction'], 2)); ?>%</span>
    </div>
    <div class="small muted"><?php echo h((new DateTimeImmutable('@' . $w['end_ts']))->setTimezone($tz)->format('j M, H:i')); ?>
      &middot; <?php echo $w['war_type'] === 'cwl' ? 'CWL' : 'Regular'; ?>
      &middot; <?php echo h($w['team_size']); ?> v <?php echo h($w['team_size']); ?></div>
  </li>
<?php endforeach; ?>
</ul>
<?php else: ?>
<?php if ($wars): ?>
<?php $total = count($wars);
    $wonPct = round(100 * $won / $total, 2);
    $lostPct = round(100 * $lost / $total, 2); ?>
<a class="record" href="<?php echo h(board_url($choices, array('view' => 'wars'))); ?>">
  <span class="record-head"><b><?php echo $total === 1 ? '1 war' : $total . ' wars'; ?></b><span class="more">View <?php echo icon('chevron-right'); ?></span></span>
  <span class="record-tiles">
    <span><b class="good"><?php echo (int)$won; ?></b> won</span>
    <span><b class="bad"><?php echo (int)$lost; ?></b> lost</span>
    <span><b><?php echo (int)$tied; ?></b> tied</span>
  </span>
  <svg class="bar" aria-hidden="true" width="100%" height="8">
    <rect class="tie" width="100%" height="8"/>
    <rect class="win" width="<?php echo $wonPct; ?>%" height="8"/>
    <rect class="loss" x="<?php echo $wonPct; ?>%" width="<?php echo $lostPct; ?>%" height="8"/>
  </svg>
</a>
<?php endif; ?>
<?php if ($rows || $hideLeft): ?>
<label class="check"><input type="checkbox" name="hide" value="1" form="filters" data-autosubmit<?php echo $hideLeft ? ' checked' : ''; ?>> Hide players who left</label>
<?php endif; ?>
<?php if ($rows): ?>
<ol class="list">
<?php foreach ($rows as $i => $p):
    $played = $p['wars'] > 0;
    $missed = $p['possible'] - $p['attacks'];
    list($value, $unit, $star) = shown_value($p, $sort); ?>
  <li><details class="player"<?php echo $i === 0 && $played ? ' open' : ''; ?>>
    <summary>
      <span class="pos<?php echo $played && $i < 3 ? ' top' . ($i + 1) : ''; ?>"><?php echo $played ? $i + 1 : '&#8211;'; ?></span>
      <span class="grow">
        <span><span class="name"><?php echo h($p['name']); ?></span><?php if ($p['left']) { echo ' <span class="tag bad">Left clan</span>'; } ?></span>
        <span class="note"><?php
            if ($played) {
                echo h($p['attacks']) . ' of ' . h($p['possible']) . ' attacks';
                if ($missed > 0) {
                    echo ' <b class="bad">&middot; ' . (int)$missed . ' missed</b>';
                }
            } else {
                echo $p['in_war'] ? 'In the current war' : ($month === $thisMonth ? 'No war this month' : 'No finished war');
            }
        ?></span>
<?php if ($played && $p['possible'] > 0): ?>
        <svg class="meter<?php echo $missed > 0 ? ' short' : ''; ?>" aria-hidden="true" width="100%" height="4"><rect class="track" width="100%" height="4" rx="2"/><rect class="fill" width="<?php echo (int)min(100, round(100 * $p['attacks'] / $p['possible'])); ?>%" height="4" rx="2"/></svg>
<?php endif; ?>
      </span>
      <span class="end">
        <span class="value"><?php echo $played ? h($value) : '&#8211;'; ?><?php if ($played && $star) { echo ' <span class="star">' . icon('star') . '</span><span class="sr">stars</span>'; } ?></span>
<?php if ($played && $unit !== ''): ?>
        <span class="unit"><?php echo h($unit); ?></span>
<?php endif; ?>
      </span>
    </summary>
    <dl class="stats">
      <div><dt>Total</dt><dd><?php echo h(number_format($p['pct'], 0)); ?>%</dd></div>
      <div><dt>Avg %</dt><dd><?php echo h(number_format($p['avgpct'], 1)); ?>%</dd></div>
      <div><dt>Avg stars</dt><dd><?php echo h(number_format($p['avgstars'], 2)); ?></dd></div>
      <div><dt>Wars</dt><dd><?php echo h($p['wars']); ?></dd></div>
    </dl>
    <p class="tagline">Player tag <?php echo h($p['tag']); ?></p>
  </details></li>
<?php endforeach; ?>
</ol>
<p class="small muted">Ranks count finished wars only. Times use <?php echo h($clan['timezone']); ?>.</p>
<?php endif; ?>
<?php endif; ?>
<?php page_end(clan_tabs($clan, 'board'));
