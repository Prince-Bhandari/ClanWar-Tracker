<?php
// Home: sign in to a clan with its tag and password.
require __DIR__ . '/warstats/web.php';
$db = db();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $tag = normalize_tag(param($_POST, 'clan'));
    $clan = $tag ? clan_get($db, $tag) : null;
    if (too_many($db, 'login', 10, 900)) {
        $error = 'Too many wrong attempts. Try again in 15 minutes.';
    } elseif ($clan && $clan['status'] === 'approved'
              && password_verify(param($_POST, 'password'), $clan['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['clans'][$tag] = hash('sha256', $clan['password_hash']);
        header('Location: warstats/index.php?clan=' . rawurlencode($tag));
        exit;
    } else {
        record_attempt($db, 'login');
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
  <label>Clan tag<br><input name="clan" required placeholder="#ABC123" value="<?php echo h(param($_POST, 'clan') ?: param($_GET, 'clan')); ?>"></label>
  <label>Clan password<br><input type="password" name="password" required></label>
  <button>Open</button>
</form>
<p><a href="request.php">Add your clan</a> &middot; <a href="admin.php">Site owner</a></p>
<?php page_end();
