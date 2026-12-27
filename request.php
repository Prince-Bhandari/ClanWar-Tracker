<?php
// Anyone can ask for a clan to be added. Nothing is tracked until the site owner approves it.
require __DIR__ . '/warstats/web.php';
const MAX_PENDING = 20;
$db = db();
$error = '';
$done = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $tag = normalize_tag(param($_POST, 'clan'));
    $password = param($_POST, 'password');
    $timezone = param($_POST, 'timezone');
    if (!$tag) {
        $error = 'That does not look like a clan tag. Copy it from the clan page in the game.';
    } elseif (!valid_password($password)) {
        $error = 'Choose a password of 8 to 72 characters.';
    } elseif (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
        $error = 'Choose a time zone from the list.';
    } elseif (take_attempt($db, 'request', 3, 3600) === null) {
        // Counted before anything else happens, so requests sent together cannot all get through.
        $error = 'Too many requests. Try again later.';
    } elseif (clan_get($db, $tag)) {
        $error = 'That clan has already been added or requested. Ask the site owner for help.';
    } else {
        // One statement, so the cap on waiting requests also holds when several arrive at once.
        $st = $db->prepare("INSERT OR IGNORE INTO clans (tag, timezone, password_hash, created_at)
            SELECT ?, ?, ?, ? WHERE (SELECT COUNT(*) FROM clans WHERE status = 'pending') < ?");
        $st->execute(array($tag, $timezone, password_hash($password, PASSWORD_DEFAULT), time(), MAX_PENDING));
        $done = $st->rowCount() === 1;
        if (!$done) {
            $error = 'Too many requests are waiting. Try again later.';
        }
    }
}

page_start('Add your clan');
if ($done) {
    echo '<p class="ok">Request sent. You can sign in once the site owner approves it.</p><p><a class="tap" href="index.php">Back</a></p>';
    page_end();
    exit;
}
if ($error) {
    echo '<p class="error">' . h($error) . '</p>';
}
$selected = param($_POST, 'timezone') ?: DEFAULT_TZ;
?>
<p>Your clan's war log must be set to public in the game. War history starts from the day the clan is approved.</p>
<form method="post">
  <?php echo csrf_field(); ?>
  <label>Clan tag<br><input name="clan" required placeholder="#ABC123" autocomplete="off" autocapitalize="characters" spellcheck="false" value="<?php echo h(param($_POST, 'clan')); ?>"></label>
  <label>Password for your clanmates (8 characters or more)<br><input type="password" name="password" autocomplete="new-password" minlength="8" maxlength="72" required></label>
  <label>Time zone (decides which month a war counts in)<br>
    <select name="timezone">
<?php foreach (DateTimeZone::listIdentifiers() as $z): ?>
      <option<?php echo $z === $selected ? ' selected' : ''; ?>><?php echo h($z); ?></option>
<?php endforeach; ?>
    </select></label>
  <button>Send request</button>
</form>
<p><a class="tap" href="index.php">Back</a></p>
<?php page_end();
