<?php
// One-time setup (command line only): sets the owner password and brings an existing clan across.
// Safe to run again, for example to reset the owner password.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}
require __DIR__ . '/lib.php';

function ask(string $question, bool $hidden = false): string {
    echo $question;
    $tty = $hidden && function_exists('stream_isatty') && stream_isatty(STDIN);
    if ($tty) {
        shell_exec('stty -echo');
    }
    $answer = fgets(STDIN);
    if ($tty) {
        shell_exec('stty echo');
        echo "\n";
    }
    if ($answer === false) {
        exit("\nSetup stopped.\n");
    }
    return rtrim($answer, "\r\n");
}

function ask_password(string $label): string {
    while (true) {
        $p = ask("$label (8 characters or more): ", true);
        if (strlen($p) >= 8 && strlen($p) <= 72) {
            return $p;
        }
        echo "Use 8 to 72 characters.\n";
    }
}

$db = db();
meta_set($db, 'admin_hash', password_hash(ask_password('Choose the site owner password'), PASSWORD_DEFAULT));

// Clans that already have war history but are not in the clans table yet.
$tags = $db->query('SELECT DISTINCT clan_tag FROM wars WHERE clan_tag NOT IN (SELECT tag FROM clans)')
           ->fetchAll(PDO::FETCH_COLUMN);
if (!$tags && !$db->query('SELECT COUNT(*) FROM clans')->fetchColumn()) {
    $tag = normalize_tag(ask('Your clan tag: '));
    if (!$tag) {
        exit("That is not a clan tag. Run setup again.\n");
    }
    $tags = array($tag);
}
foreach ($tags as $tag) {
    $password = ask_password("Choose the password your clanmates will use for $tag");
    $db->prepare("INSERT INTO clans (tag, timezone, status, password_hash, created_at) VALUES (?, ?, 'approved', ?, ?)")
       ->execute(array($tag, DEFAULT_TZ, password_hash($password, PASSWORD_DEFAULT), time()));
    list($status, $info) = refresh_clan($db, $tag, true);
    echo "$tag added. First check: $status: $info\n";
}
echo "Setup finished.\n";
