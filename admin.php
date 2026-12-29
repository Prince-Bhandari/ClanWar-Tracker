<?php
// Site owner: approve or remove clans and reset their passwords.
require __DIR__ . '/warstats/web.php';
$db = db();
$error = '';
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = param($_POST, 'action');
    if ($action === 'login') {
        $hash = meta_get($db, 'admin_hash');
        $attempt = take_attempt($db, 'admin', 5, 900);
        if ($attempt === null) {
            $error = 'Too many wrong attempts. Try again in 15 minutes.';
        } elseif ($hash && password_verify(param($_POST, 'password'), $hash)) {
            return_attempt($db, $attempt);
            start_signed_in_session();
            $_SESSION['admin'] = hash('sha256', $hash);
            $_SESSION['admin_at'] = time();
        } else {
            $error = 'Wrong password.';
        }
    } elseif ($action === 'logout') {
        $_SESSION = array();
        session_regenerate_id(true);
    } elseif (is_admin($db) && ($clan = clan_get($db, param($_POST, 'clan')))) {
        $tag = $clan['tag'];
        if ($action === 'approve' && $clan['status'] !== 'approved') {
            list($data, $err) = api_get('/clans/' . rawurlencode($tag));
            if ($err !== null) {
                $error = "Not approved. $err";
            } else {
                clan_update($db, $tag, array('status' => 'approved', 'name' => $data['name'] ?? '', 'checked_at' => 0));
                refresh_clan($db, $tag);
                $message = "Approved $tag.";
            }
        } elseif ($action === 'disable' && $clan['status'] === 'approved') {
            clan_update($db, $tag, array('status' => 'disabled'));
            $message = "Disabled $tag. Its war history is kept.";
        } elseif ($action === 'reject' && $clan['status'] === 'pending') {
            $db->prepare('DELETE FROM clans WHERE tag = ?')->execute(array($tag));
            $message = "Rejected $tag.";
        } elseif ($action === 'password') {
            $password = param($_POST, 'password');
            if (!valid_password($password)) {
                $error = 'A password needs 8 to 72 characters.';
            } else {
                clan_update($db, $tag, array('password_hash' => password_hash($password, PASSWORD_DEFAULT)));
                $message = "Password changed for $tag.";
            }
        }
    }
}

// A one-button form that does $action to one clan.
function button(string $tag, string $action, string $label, string $class = ''): string {
    return '<form method="post">' . csrf_field() . '<input type="hidden" name="clan" value="' . h($tag) . '">'
         . '<button class="button wide' . ($class !== '' ? ' ' . $class : '') . '" name="action" value="' . h($action) . '">' . h($label) . '</button></form>';
}

$owner = is_admin($db);
page_start('Site owner');
?>
<header class="heading">
  <h1>Site owner</h1>
<?php if ($owner): ?>
  <form method="post"><?php echo csrf_field(); ?><button class="button" name="action" value="logout">Sign out</button></form>
<?php endif; ?>
</header>
<?php if ($error): ?>
<p class="error" role="alert"><?php echo h($error); ?></p>
<?php endif; ?>
<?php if ($message): ?>
<p class="ok" role="status"><?php echo h($message); ?></p>
<?php endif; ?>
<?php if (!$owner): ?>
<form method="post" class="card stack">
  <?php echo csrf_field(); ?>
  <div class="field">
    <label for="password">Password</label>
    <input id="password" type="password" name="password" autocomplete="current-password" required>
  </div>
  <button class="button primary wide" name="action" value="login">Sign in</button>
</form>
<a class="textlink center" href="index.php">Back</a>
<?php else:
    // Only this page extends the owner sign-in, so a self-refreshing war page cannot keep it open.
    $_SESSION['admin_at'] = time();
    $clans = $db->query("SELECT * FROM clans ORDER BY status = 'pending' DESC, tag")->fetchAll();
    $statuses = array('pending' => array('Waiting', 'waiting'), 'approved' => array('Approved', 'good'), 'disabled' => array('Disabled', 'muted')); ?>
<?php if (!$clans): ?>
<div class="card center"><b>No clans yet</b><span class="muted">Requests to add a clan appear here.</span></div>
<?php endif; ?>
<ul class="cards">
<?php foreach ($clans as $c):
    $tag = $c['tag'];
    list($word, $class) = $statuses[$c['status']] ?? array($c['status'], 'muted'); ?>
  <li class="card stack<?php echo $c['status'] === 'pending' ? ' highlight' : ''; ?>">
    <div class="split">
      <div><h2 class="clan-name"><?php echo h($c['name'] ?: $tag); ?></h2><p class="small muted"><?php echo $c['name'] ? h($tag) : 'Name shows after approval'; ?></p></div>
      <b class="small <?php echo $class; ?>"><?php echo h($word); ?></b>
    </div>
<?php foreach (array_unique(array_filter(array($c['clan_error'], $c['war_error'], $c['cwl_error']))) as $e): ?>
    <p class="small bad"><?php echo h($e); ?></p>
<?php endforeach; ?>
<?php if ($c['status'] === 'pending'): ?>
    <div class="pair"><?php echo button($tag, 'approve', 'Approve', 'primary'), button($tag, 'reject', 'Reject'); ?></div>
<?php elseif ($c['status'] === 'approved'): ?>
    <div class="pair"><a class="button wide" href="<?php echo h('warstats/index.php?clan=' . rawurlencode($tag)); ?>">View</a><?php echo button($tag, 'disable', 'Disable'); ?></div>
<?php else: ?>
    <?php echo button($tag, 'approve', 'Approve again'); ?>
<?php endif; ?>
    <details class="disclosure">
      <summary class="button wide">Change password</summary>
      <form method="post">
        <?php echo csrf_field(); ?><input type="hidden" name="clan" value="<?php echo h($tag); ?>">
        <input type="password" name="password" placeholder="New password" aria-label="New password for <?php echo h($tag); ?>" autocomplete="new-password" minlength="8" maxlength="72" required>
        <button class="button primary" name="action" value="password">Save</button>
      </form>
    </details>
  </li>
<?php endforeach; ?>
</ul>
<?php endif;
page_end();
