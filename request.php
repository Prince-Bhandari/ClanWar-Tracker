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
?>
<a class="textlink start" href="index.php"><?php echo icon('chevron-left'); ?> Back</a>
<h1>Add your clan</h1>
<?php if ($done): ?>
<p class="ok" role="status">Request sent. You can sign in once the site owner approves it.</p>
<?php page_end();
    exit;
endif;
$selected = param($_POST, 'timezone') ?: DEFAULT_TZ; ?>
<p class="muted">Your clan's war log must be set to public in the game. War history starts from the day the clan is approved.</p>
<?php if ($error): ?>
<p class="error" role="alert"><?php echo h($error); ?></p>
<?php endif; ?>
<form method="post" class="card stack">
  <?php echo csrf_field(); ?>
  <div class="field">
    <label for="clan">Clan tag</label>
    <input id="clan" name="clan" required placeholder="#ABC123" autocomplete="off" autocapitalize="characters" spellcheck="false" aria-describedby="clan-hint" value="<?php echo h(param($_POST, 'clan')); ?>">
    <span class="small muted" id="clan-hint">Copy it from the clan page in the game.</span>
  </div>
  <div class="field">
    <label for="password">Password for your clanmates</label>
    <input id="password" type="password" name="password" autocomplete="new-password" minlength="8" maxlength="72" required aria-describedby="password-hint">
    <span class="small muted" id="password-hint">At least 8 characters.</span>
  </div>
  <div class="field">
    <label for="timezone">Time zone</label>
    <select id="timezone" name="timezone" aria-describedby="timezone-hint">
<?php foreach (DateTimeZone::listIdentifiers() as $z): ?>
      <option<?php echo $z === $selected ? ' selected' : ''; ?>><?php echo h($z); ?></option>
<?php endforeach; ?>
    </select>
    <span class="small muted" id="timezone-hint">Decides which month a war counts in.</span>
  </div>
  <button class="button primary wide">Send request</button>
</form>
<?php page_end();
