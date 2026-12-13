<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

$clantag = "#P92CGLQ2";
$token = "PASTE_API_TOKEN_HERE";
$displayTz = "Asia/Kolkata";

function h($v) {
    return htmlspecialchars((string)($v ?? ""), ENT_QUOTES, "UTF-8");
}

function fmt_time($s, $tz) {
    if (!$s) {
        return "-";
    }
    $d = DateTime::createFromFormat('Ymd\THis.v\Z', $s, new DateTimeZone('UTC'));
    if (!$d) {
        return h($s);
    }
    $d->setTimezone(new DateTimeZone($tz));
    return $d->format('d M Y, H:i');
}

function stars($n, $max = 3) {
    $n = (int)$n;
    return str_repeat("&#9733;", $n) . str_repeat("&#9734;", max(0, $max - $n));
}

$error = null;
$war = null;

$url = "https://cocproxy.royaleapi.dev/v1/clans/" . rawurlencode($clantag) . "/currentwar";
$ch = curl_init($url);
curl_setopt($ch, CURLOPT_HTTPHEADER, array(
    "Accept: application/json",
    "Authorization: Bearer " . $token
));
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 20);

$res = curl_exec($ch);
if ($res === false) {
    $error = "cURL error: " . curl_error($ch);
}

if ($error === null) {
    $war = json_decode($res, true);
    if (!is_array($war)) {
        $error = "Failed to decode API response. Raw: " . $res;
    } elseif (isset($war["reason"])) {
        $error = "API error: " . $war["reason"];
        if ($war["reason"] === "accessDenied") {
            $error .= " - the clan's war log is private. Set it to public in the game to view current war data.";
        } elseif (isset($war["message"])) {
            $error .= " - " . $war["message"];
        }
        $war = null;
    } elseif (!isset($war["state"])) {
        $error = "Unexpected API response: " . print_r($war, true);
        $war = null;
    }
}

$stateLabels = array(
    "notInWar" => "Not in war",
    "preparation" => "Preparation day",
    "inWar" => "Battle day",
    "warEnded" => "War ended"
);

function render_side($side, $attacksPerMember) {
    $members = $side["members"] ?? array();
    usort($members, function ($a, $b) {
        return ($a["mapPosition"] ?? 0) <=> ($b["mapPosition"] ?? 0);
    });
    ?>
    <table class="members">
      <tr><th>#</th><th>TH</th><th>Player</th><th>Attacks</th><th>Defense</th></tr>
<?php foreach ($members as $m): ?>
      <tr>
        <td><?php echo h($m["mapPosition"] ?? ""); ?></td>
        <td><?php echo h($m["townhallLevel"] ?? ""); ?></td>
        <td><b><?php echo h($m["name"] ?? ""); ?></b></td>
        <td>
<?php
        $atks = $m["attacks"] ?? array();
        if (count($atks) === 0) {
            echo "<span class='grey'>0/" . h($attacksPerMember) . "</span>";
        }
        foreach ($atks as $a) {
            echo "<span class='star'>" . stars($a["stars"] ?? 0) . "</span> "
               . h($a["destructionPercentage"] ?? 0) . "%<br/>";
        }
?>
        </td>
        <td>
<?php
        $best = $m["bestOpponentAttack"] ?? null;
        if ($best) {
            echo "<span class='star'>" . stars($best["stars"] ?? 0) . "</span> "
               . h($best["destructionPercentage"] ?? 0) . "%";
        } else {
            echo "<span class='grey'>-</span>";
        }
?>
        </td>
      </tr>
<?php endforeach; ?>
    </table>
    <?php
}
?><!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta http-equiv="refresh" content="60">
  <title>Current war</title>
  <style>
    body { font-family: Arial, Helvetica, sans-serif; margin: 15px; }
    .error { background: #fdd; border: 1px solid #c00; color: #800; padding: 10px; white-space: pre-wrap; }
    .notice { background: #eee; border-radius: 10px; padding: 20px; text-align: center; font-size: 1.2em; }
    .banner { background: #aaa; border-radius: 15px; padding: 15px 20px; display: flex; align-items: center; justify-content: space-between; gap: 20px; color: #fff; text-shadow: 1px 1px 0 #000; }
    .banner .clan { flex: 1; text-align: center; }
    .banner .clan img { height: 80px; }
    .banner .name { font-size: 1.6em; font-weight: bold; }
    .banner .mid { flex: 1; text-align: center; font-weight: bold; }
    .banner .big { font-size: 1.4em; }
    .meta { margin: 10px 0; color: #444; }
    .cols { display: flex; gap: 15px; align-items: flex-start; flex-wrap: wrap; }
    .cols > div { flex: 1; min-width: 320px; }
    h2 { margin: 10px 0 5px; }
    table.members { border-collapse: collapse; width: 100%; }
    table.members th, table.members td { text-align: left; padding: 6px 8px; border-bottom: 1px solid #ddd; vertical-align: top; }
    table.members tr:nth-child(even) { background: #f2f2f2; }
    .star { color: #e6a800; letter-spacing: 1px; }
    .grey { color: grey; }
  </style>
</head>
<body>
<?php if ($error !== null): ?>
  <div class="error"><?php echo h($error); ?></div>
<?php elseif (($war["state"] ?? "") === "notInWar"): ?>
  <div class="notice">The clan is not currently in a war.</div>
<?php else:
    $clan = $war["clan"] ?? array();
    $opp = $war["opponent"] ?? array();
    $apm = $war["attacksPerMember"] ?? 2;
    $teamSize = $war["teamSize"] ?? 0;
    $state = $war["state"] ?? "";
?>
  <div class="banner">
    <div class="clan">
      <img src="<?php echo h($clan["badgeUrls"]["medium"] ?? ""); ?>" alt=""/>
      <div class="name"><?php echo h($clan["name"] ?? ""); ?></div>
      <div class="big">&#9733; <?php echo h($clan["stars"] ?? 0); ?></div>
      <div><?php echo h(round((float)($clan["destructionPercentage"] ?? 0), 2)); ?>%</div>
      <div><?php echo h($clan["attacks"] ?? 0); ?>/<?php echo h($teamSize * $apm); ?> attacks</div>
    </div>
    <div class="mid">
      <div class="big"><?php echo h($stateLabels[$state] ?? $state); ?></div>
      <div><?php echo h($teamSize); ?> vs <?php echo h($teamSize); ?></div>
    </div>
    <div class="clan">
      <img src="<?php echo h($opp["badgeUrls"]["medium"] ?? ""); ?>" alt=""/>
      <div class="name"><?php echo h($opp["name"] ?? ""); ?></div>
      <div class="big">&#9733; <?php echo h($opp["stars"] ?? 0); ?></div>
      <div><?php echo h(round((float)($opp["destructionPercentage"] ?? 0), 2)); ?>%</div>
      <div><?php echo h($opp["attacks"] ?? 0); ?>/<?php echo h($teamSize * $apm); ?> attacks</div>
    </div>
  </div>

  <div class="meta">
<?php if ($state === "preparation"): ?>
    Battle day starts: <b><?php echo fmt_time($war["startTime"] ?? null, $displayTz); ?></b>
<?php elseif ($state === "inWar"): ?>
    War ends: <b><?php echo fmt_time($war["endTime"] ?? null, $displayTz); ?></b>
<?php else: ?>
    War ended: <b><?php echo fmt_time($war["endTime"] ?? null, $displayTz); ?></b>
<?php endif; ?>
    (times in <?php echo h($displayTz); ?>, page refreshes every 60 seconds)
  </div>

  <div class="cols">
    <div>
      <h2><?php echo h($clan["name"] ?? ""); ?></h2>
      <?php render_side($clan, $apm); ?>
    </div>
    <div>
      <h2><?php echo h($opp["name"] ?? ""); ?></h2>
      <?php render_side($opp, $apm); ?>
    </div>
  </div>
<?php endif; ?>
</body>
</html>