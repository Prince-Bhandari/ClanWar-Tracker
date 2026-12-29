<?php
// The clan: its details and its members.
require __DIR__ . '/warstats/web.php';
$db = db();
$clan = require_clan($db, '');

$data = json_decode($clan['clan_json'] ?? '', true);
$data = is_array($data) ? $data : null;

function amount($value): string {
    return is_numeric($value) ? number_format((float)$value) : '-';
}

// The game's codes, in words.
function role_label($role): string {
    $labels = array('leader' => 'Leader', 'coLeader' => 'Co-leader', 'admin' => 'Elder', 'member' => 'Member');
    return $labels[$role] ?? ucfirst((string)$role);
}

page_start('Clan', 0, true);
echo clan_header($clan, implode(' · ', array_filter(array($clan['tag'], $data['location']['name'] ?? ''))));
echo stale_notice($clan);

if ($data === null) {
    $error = $clan['clan_error'] ? public_error($clan['clan_error']) : 'Clan data has not been fetched yet. Reload in a few minutes.';
    echo '<p class="error" role="alert">' . h($error) . '</p>';
    page_end(clan_tabs($clan, 'clan'));
    exit;
}
if ($clan['clan_error']) {
    echo old_data_notice($clan['clan_error'], $clan['members_at'], $clan['timezone']);
}

$types = array('open' => 'Open', 'inviteOnly' => 'Invite only', 'closed' => 'Closed');
$frequencies = array('always' => 'Always', 'moreThanOncePerWeek' => 'More than once a week', 'oncePerWeek' => 'Once a week',
                     'lessThanOncePerWeek' => 'Less than once a week', 'never' => 'Never', 'unknown' => 'Not set');
$facts = array(
    'Total points'      => amount($data['clanPoints'] ?? null),
    'Wars won'          => amount($data['warWins'] ?? null),
    'War win streak'    => amount($data['warWinStreak'] ?? null),
    'Members'           => amount($data['members'] ?? null) . ' / 50',
    'Type'              => $types[$data['type'] ?? ''] ?? '-',
    'Required trophies' => amount($data['requiredTrophies'] ?? null),
    'War frequency'     => $frequencies[$data['warFrequency'] ?? ''] ?? '-',
    'Location'          => $data['location']['name'] ?? '-',
);
?>
<section class="card stack" aria-label="Clan details">
  <div class="about"><?php echo badge_html($data); ?><p><?php echo h($data['description'] ?? ''); ?></p></div>
  <dl class="facts">
<?php foreach ($facts as $label => $value): ?>
    <div><dt><?php echo h($label); ?></dt><dd><?php echo h($value); ?></dd></div>
<?php endforeach; ?>
  </dl>
</section>

<h2>Members</h2>
<ol class="list members">
<?php foreach ($data['memberList'] ?? array() as $member):
    $icon = $member['leagueTier']['iconUrls']['small'] ?? ''; ?>
  <li class="row">
    <span class="pos"><?php echo h($member['clanRank'] ?? ''); ?></span>
    <span class="xp" role="img" aria-label="Experience level <?php echo h($member['expLevel'] ?? 'unknown'); ?>"><?php echo h($member['expLevel'] ?? '?'); ?></span>
    <span class="grow">
      <span class="name"><?php echo h($member['name'] ?? ''); ?></span>
      <span class="small muted"><?php echo h(role_label($member['role'] ?? '')); ?></span>
    </span>
    <span class="end">
      <span class="trophies">
<?php if ($icon !== ''): ?>
        <img src="<?php echo h($icon); ?>" alt="<?php echo h($member['leagueTier']['name'] ?? 'League'); ?>" width="20" height="20" loading="lazy">
<?php else: ?>
        <svg role="img" aria-label="Trophies" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6z"/></svg>
<?php endif; ?>
        <?php echo h(amount($member['trophies'] ?? null)); ?>
      </span>
      <span class="unit"><span class="nowrap">gave <?php echo h(amount($member['donations'] ?? null)); ?></span> <span class="nowrap">· got <?php echo h(amount($member['donationsReceived'] ?? null)); ?></span></span>
    </span>
  </li>
<?php endforeach; ?>
</ol>
<?php page_end(clan_tabs($clan, 'clan'));
