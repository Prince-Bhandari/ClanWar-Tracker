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

page_start('Site owner');
if ($error) {
    echo '<p class="error">' . h($error) . '</p>';
}
if ($message) {
    echo '<p class="ok">' . h($message) . '</p>';
}

function button(string $tag, string $action, string $label): string {
    return '<form method="post">' . csrf_field() . '<input type="hidden" name="clan" value="' . h($tag) . '">'
         . '<button name="action" value="' . h($action) . '">' . h($label) . '</button></form>';
}

if (!is_admin($db)): ?>
<form method="post">
  <?php echo csrf_field(); ?>
  <label>Password<br><input type="password" name="password" autocomplete="current-password" required></label>
  <button name="action" value="login">Sign in</button>
</form>
<p><a class="tap" href="index.php">Back</a></p>
<?php else:
    // Only this page extends the owner sign-in, so a self-refreshing war page cannot keep it open.
    $_SESSION['admin_at'] = time();
    $clans = $db->query("SELECT * FROM clans ORDER BY status = 'pending' DESC, tag")->fetchAll(); ?>
<table class="stack">
  <tr><th>Clan</th><th>Status</th><th>Actions</th></tr>
<?php foreach ($clans as $c): $tag = $c['tag']; ?>
  <tr>
    <td><?php echo h($c['name'] ?: '(name shown after approval)'); ?><br><?php echo h($tag); ?></td>
    <td><?php echo h($c['status']); ?>
      <?php foreach (array_unique(array_filter(array($c['clan_error'], $c['war_error'], $c['cwl_error']))) as $e) { echo '<br><small>' . h($e) . '</small>'; } ?></td>
    <td>
<?php
    if ($c['status'] === 'approved') {
        echo '<a class="tap" href="warstats/index.php?clan=' . rawurlencode($tag) . '">View</a> ' . button($tag, 'disable', 'Disable');
    } else {
        echo button($tag, 'approve', 'Approve');
        if ($c['status'] === 'pending') {
            echo button($tag, 'reject', 'Reject');
        }
    }
?>
      <form method="post"><?php echo csrf_field(); ?><input type="hidden" name="clan" value="<?php echo h($tag); ?>">
        <input type="password" name="password" placeholder="New password" aria-label="New password" autocomplete="new-password" minlength="8" maxlength="72" required>
        <button name="action" value="password">Change password</button></form>
    </td>
  </tr>
<?php endforeach; ?>
</table>
<form method="post"><?php echo csrf_field(); ?><p><button name="action" value="logout">Sign out</button></p></form>
<?php endif;
page_end();
