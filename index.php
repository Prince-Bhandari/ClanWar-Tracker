<?php
// Home: sign in to a clan with its tag and password.
require __DIR__ . '/warstats/web.php';
$db = db();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (param($_POST, 'action') === 'logout') {
        $_SESSION = array();
        session_regenerate_id(true);
        header('Location: index.php');
        exit;
    }
    $tag = normalize_tag(param($_POST, 'clan'));
    $clan = $tag ? clan_get($db, $tag) : null;
    $attempt = take_attempt($db, 'login', 10, 900);
    if ($attempt === null) {
        $error = 'Too many wrong attempts. Try again in 15 minutes.';
    } elseif ($clan && $clan['status'] === 'approved'
              && password_verify(param($_POST, 'password'), $clan['password_hash'])) {
        return_attempt($db, $attempt);
        start_signed_in_session();
        $_SESSION['clans'][$tag] = hash('sha256', $clan['password_hash']);
        header('Location: warstats/index.php?clan=' . rawurlencode($tag));
        exit;
    } else {
        $error = 'Wrong clan tag or password, or the clan has not been approved yet.';
    }
}

page_start('Clan war tracker');
?>
<div class="hero">
  <span class="mark"><?php echo icon('swords'); ?></span>
  <h1>Clan war tracker</h1>
  <p class="muted">Sign in with your clan's tag and password.</p>
</div>
<?php if ($error): ?>
<p class="error" role="alert"><?php echo h($error); ?></p>
<?php endif; ?>
<form method="post" class="card stack">
  <?php echo csrf_field(); ?>
  <div class="field">
    <label for="clan">Clan tag</label>
    <input id="clan" name="clan" required placeholder="#ABC123" autocomplete="username" autocapitalize="characters" spellcheck="false" value="<?php echo h(param($_POST, 'clan') ?: param($_GET, 'clan')); ?>">
  </div>
  <div class="field">
    <label for="password">Clan password</label>
    <input id="password" type="password" name="password" autocomplete="current-password" required>
  </div>
  <button class="button primary wide">Open</button>
  <!-- <p class="small muted center">This device stays signed in for 30 days.</p> -->
</form>
<a class="textlink center" href="request.php">Add your clan</a>
<div class="spacer"></div>
<a class="textlink center quiet" href="admin.php">Site owner</a>
<?php page_end();
