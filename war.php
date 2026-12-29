<?php
// The current war: the score, then one team's players.
require __DIR__ . '/warstats/web.php';
$db = db();
$clanRow = require_clan($db, '');
$timezone = $clanRow['timezone'];

$team = param($_GET, 'team') === 'them' ? 'them' : 'us';
$only = param($_GET, 'left') === '1';   // only players who still have, or missed, an attack

// "20261228T043000.000Z" as "28 Dec, 10:00" in the clan's time zone.
function war_time($value, string $timezone): string {
    $d = DateTimeImmutable::createFromFormat('Ymd\THis.v\Z', (string)$value, new DateTimeZone('UTC'));
    return $d ? $d->setTimezone(new DateTimeZone($timezone))->format('j M, H:i') : 'time unknown';
}

// One team's card in the score box.
function side_html(array $side, int $possible): string {
    return '<div class="side">' . badge_html($side)
         . '<span class="name">' . h($side['name'] ?? '') . '</span>'
         . '<span class="big">' . (int)($side['stars'] ?? 0) . ' <span class="star">' . icon('star') . '</span><span class="sr">stars</span></span>'
         . '<span>' . h(round((float)($side['destructionPercentage'] ?? 0), 2)) . '%</span>'
         . meter((float)($side['destructionPercentage'] ?? 0))
         . '<span class="muted">' . (int)($side['attacks'] ?? 0) . ' of ' . $possible . ' attacks</span></div>';
}

$war = json_decode($clanRow['war_json'] ?? '', true);
$war = is_array($war) ? $war : null;
$state = $war['state'] ?? '';

page_start('Current war', 60, true);
echo clan_header($clanRow, 'Current war · ' . updated_label($clanRow['war_at']));
echo stale_notice($clanRow);

// One failed check must not blank the page: keep showing the last war, with a notice.
if ($war === null) {
    $error = $clanRow['war_error'] ? public_error($clanRow['war_error'])
                                   : 'War data has not been fetched yet. Reload in a few minutes.';
    echo '<p class="error" role="alert">' . h($error) . '</p>';
    page_end(clan_tabs($clanRow, 'war'));
    exit;
}
if ($clanRow['war_error']) {
    echo old_data_notice($clanRow['war_error'], $clanRow['war_at'], $timezone);
}
if ($state === 'notInWar') {
    echo '<div class="card center"><b>The clan is not in a war right now</b>'
       . '<span class="muted">Past wars and ranks are on the Ranks tab.</span>'
       . '<a class="textlink" href="' . h('warstats/index.php?clan=' . rawurlencode($clanRow['tag'])) . '">See ranks</a></div>';
    page_end(clan_tabs($clanRow, 'war'));
    exit;
}

$labels = array('preparation' => 'Preparation day', 'inWar' => 'Battle day', 'warEnded' => 'War ended');
$label = (empty($war['isCwl']) ? '' : 'CWL · ') . ($labels[$state] ?? $state);
if ($state === 'preparation') {
    $when = 'battle starts ' . war_time($war['startTime'] ?? '', $timezone);
} else {
    $when = ($state === 'inWar' ? 'ends ' : 'ended ') . war_time($war['endTime'] ?? '', $timezone);
}
$perMember = (int)($war['attacksPerMember'] ?? 2);
$teamSize = (int)($war['teamSize'] ?? 0);
$sides = array('us' => $war['clan'] ?? array(), 'them' => $war['opponent'] ?? array());

$members = $sides[$team]['members'] ?? array();
usort($members, function ($a, $b) {
    return ($a['mapPosition'] ?? 0) <=> ($b['mapPosition'] ?? 0);
});
// Attacks not used yet, or missed once the war is over. Nobody can attack on preparation day.
$fighting = $state !== 'preparation';
$unused = function (array $m) use ($perMember): int {
    return max(0, $perMember - count($m['attacks'] ?? array()));
};
$waiting = count(array_filter($members, function ($m) use ($unused) { return $unused($m) > 0; }));
if (!$fighting) {
    $only = false;
}
if ($only) {
    $members = array_filter($members, function ($m) use ($unused) { return $unused($m) > 0; });
}
$ended = $state === 'warEnded';
?>
<section class="card score" aria-label="Score">
  <div class="split"><span class="state"><?php echo h($label); ?></span><span class="muted"><?php echo $teamSize; ?> v <?php echo $teamSize; ?> · <?php echo h($when); ?></span></div>
  <div class="pair"><?php echo side_html($sides['us'], $teamSize * $perMember), side_html($sides['them'], $teamSize * $perMember); ?></div>
</section>

<nav class="segments" aria-label="Team">
<?php foreach (array('us' => 'Our team', 'them' => 'Enemy team') as $key => $name): ?>
  <a href="<?php echo h('?' . http_build_query(array('clan' => $clanRow['tag'], 'team' => $key) + ($only ? array('left' => 1) : array()))); ?>"<?php echo $key === $team ? ' aria-current="true"' : ''; ?>><?php echo h($name); ?></a>
<?php endforeach; ?>
</nav>

<?php if ($fighting): ?>
<form method="get">
  <input type="hidden" name="clan" value="<?php echo h($clanRow['tag']); ?>">
  <input type="hidden" name="team" value="<?php echo h($team); ?>">
  <label class="check"><input type="checkbox" name="left" value="1" data-autosubmit<?php echo $only ? ' checked' : ''; ?>>
    <span>Only players with <?php echo $ended ? 'missed attacks' : 'attacks left'; ?> <b>(<?php echo $waiting; ?>)</b></span></label>
  <noscript><button class="button">Apply</button></noscript>
</form>
<?php endif; ?>

<?php if ($only && !$members): ?>
<div class="card center"><b><?php echo $ended ? 'Nobody in this team missed an attack' : 'Everyone in this team has attacked'; ?></b></div>
<?php elseif ($members): ?>
<ol class="list war">
<?php foreach ($members as $m):
    $open = $unused($m);
    $best = $m['bestOpponentAttack'] ?? null; ?>
  <li class="row">
    <span class="pos"><?php echo h($m['mapPosition'] ?? ''); ?></span>
    <span class="grow">
      <span class="name"><?php echo h($m['name'] ?? ''); ?></span>
      <span class="small muted">TH<?php echo h($m['townhallLevel'] ?? '?'); ?><?php
          if ($best) {
              echo ' · <span class="nowrap">defence ' . stars_html($best['stars'] ?? 0) . ' ' . h(round((float)($best['destructionPercentage'] ?? 0))) . '%</span>';
          } elseif ($fighting) {
              echo ' · <span class="nowrap">not attacked</span>';
          }
      ?></span>
    </span>
    <span class="end attacks">
<?php foreach ($m['attacks'] ?? array() as $a): ?>
      <span><?php echo stars_html($a['stars'] ?? 0); ?> <b><?php echo h(round((float)($a['destructionPercentage'] ?? 0))); ?>%</b></span>
<?php endforeach; ?>
<?php if ($fighting && $open > 0): ?>
      <span class="chip <?php echo $ended ? 'bad' : 'left'; ?>"><?php echo $open . ($open === 1 ? ' attack ' : ' attacks ') . ($ended ? 'missed' : 'left'); ?></span>
<?php endif; ?>
    </span>
  </li>
<?php endforeach; ?>
</ol>
<?php endif; ?>
<p class="small muted">Times use <?php echo h($timezone); ?>. This page refreshes every minute.</p>
<?php page_end(clan_tabs($clanRow, 'war'));
