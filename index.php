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
if ($error) {
    echo '<p class="error">' . h($error) . '</p>';
}
?>
<form method="post">
  <?php echo csrf_field(); ?>
  <label>Clan tag<br><input name="clan" required placeholder="#ABC123" autocomplete="username" autocapitalize="characters" spellcheck="false" value="<?php echo h(param($_POST, 'clan') ?: param($_GET, 'clan')); ?>"></label>
  <label>Clan password<br><input type="password" name="password" autocomplete="current-password" required></label>
  <button>Open</button>
</form>
<p><a class="tap" href="request.php">Add your clan</a> &middot; <a class="tap" href="admin.php">Site owner</a></p>
<?php page_end();
