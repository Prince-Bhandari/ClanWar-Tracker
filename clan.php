<?php
require __DIR__ . '/warstats/web.php';
$db = db();
$clan = require_clan($db, '');

$data = json_decode($clan['clan_json'] ?? '', true);
$error = null;
$members = [];
if (!is_array($data)) {
    $error = $clan['clan_error'] ? public_error($clan['clan_error']) : 'Clan data has not been fetched yet. Reload in a few minutes.';
} else {
    $members = $data['memberList'] ?? [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>
        <?php echo $error === null
            ? h($data["name"] ?? "Clan")
            : "Clan error"; ?>
    </title>

    <style>
        /* General page and table styles */
        body {
            font-family: Arial, Helvetica, sans-serif;
        }

        table {
            border-collapse: collapse;
            width: 100%;
            border-color: transparent;
        }

        th,
        td {
            text-align: left;
            padding: 8px;
        }

        /* Error message */
        .error {
            background: #fdd;
            border: 1px solid #c00;
            color: #800;
            padding: 10px;
            white-space: pre-wrap;
        }

        /* Clan overview table */
        table.clantable {
            border-collapse: separate;
            border-spacing: 0;
            width: 100%;
        }

        table.clantable tr td {
            background-color: #aaa;
        }

        table.clantable tr:first-child td:nth-child(3n+1) {
            padding: 10px 20px;
            vertical-align: top;
        }

        table.clantable tr:first-child td:first-child {
            text-align: center;
        }

        table.clantable tr:first-child td:nth-child(2) {
            color: #e3cfb5;
            font-size: 2em;
            font-weight: bold;
            text-shadow:
                1px 1px 0 #000,
                -1px 1px 0 #000,
                1px -1px 0 #000,
                -1px -1px 0 #000;
            padding-top: 5px;
            padding-right: 50px;
            white-space: nowrap;
            text-align: left;
            vertical-align: bottom;
        }

        table.clantable tr:first-child td:nth-child(3) {
            color: #4c4c4c;
            font-size: 1em;
            font-weight: bold;
            padding-top: 5px;
            padding-left: 50px;
            white-space: nowrap;
            text-align: right;
            vertical-align: bottom;
        }

        table.clantable tr:nth-child(n+2) td {
            border-bottom: 1px solid #000;
            color: #fff;
            font-size: 1em;
            font-weight: bold;
            text-shadow: 1px 1px 0 #000;
            padding-top: 5px;
            white-space: nowrap;
        }

        table.clantable tr:nth-child(n+2) td:first-child {
            text-align: left;
            padding-right: 50px;
        }

        table.clantable tr:nth-child(n+2) td:last-child {
            text-align: right;
            padding-left: 50px;
        }

        table.clantable tr:first-child > td:first-child {
            border-top-left-radius: 15px;
            border-bottom-left-radius: 15px;
        }

        table.clantable tr:first-child > td:last-child {
            border-top-right-radius: 15px;
            border-bottom-right-radius: 15px;
        }

        /* Member table */
        table.memberstable td {
            border-radius: 5px;
            border-color: transparent;
        }

        table.memberstable tr:nth-child(even) {
            background-color: #f2f2f2;
        }

        table.memberstable tr:hover {
            background-color: #e5e5e5;
        }

        /* XP icon with level number overlay */
        .xp-icon {
            position: relative;
            display: inline-block;
            width: 40px;
            height: 40px;
            vertical-align: middle;
        }

        .xp-icon img {
            display: block;
            width: 100%;
            height: 100%;
            object-fit: contain;
        }

        .xp-icon span {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            color: white;
            font-size: 19px;
            font-weight: 900;
            line-height: 1;
            -webkit-text-stroke: 1px black;
            text-shadow: 0.5px 0.5px 0 black;
            white-space: nowrap;
        }
        .trophy-icon {
            width: 25px;
            height: 25px;
            object-fit: contain;
            vertical-align: middle;
        }

        /* Phones: the overview becomes one card and each member a two-line row */
        @media (max-width: 600px) {
            table.clantable, table.clantable tbody { display: block; }
            table.clantable { background: #aaa; border-radius: 15px; padding: 8px 0; }
            table.clantable tr { display: flex; justify-content: space-between; }
            table.clantable tr:first-child { flex-direction: column; align-items: center; }
            table.clantable tr td {
                display: block; background: transparent !important;
                white-space: normal !important; padding: 5px 12px !important; text-align: center !important;
            }
            table.clantable tr:nth-child(n+2) td { flex: 1; }
            table.clantable tr:nth-child(n+2) td:first-child { text-align: left !important; }
            table.clantable tr:nth-child(n+2) td:last-child { text-align: right !important; }

            table.memberstable, table.memberstable tbody { display: block; border: 0; }
            table.memberstable tr {
                display: grid; grid-template-columns: 24px 50px minmax(0, 1fr) auto;
                grid-template-areas: "rank league name trophies" "rank xp given got";
                gap: 4px 8px; align-items: center; padding: 8px 2px; border-bottom: 1px solid #ddd;
            }
            table.memberstable td { display: block; border: 0; padding: 0; width: auto !important; }
            table.memberstable td:nth-child(1) { grid-area: rank; }
            table.memberstable td:nth-child(2) { grid-area: xp; justify-self: center; }
            table.memberstable td:nth-child(3) { grid-area: league; overflow: hidden; }
            table.memberstable td:nth-child(4) { grid-area: trophies; justify-self: end; }
            table.memberstable td:nth-child(5) { grid-area: name; }
            table.memberstable td:nth-child(6) { grid-area: given; }
            table.memberstable td:nth-child(7) { grid-area: got; justify-self: end; }
            table.memberstable td:nth-child(n+6) br { display: none; }
        }
        <?php echo PHONE_CSS; ?>
    </style>
</head>

<body>
<?php echo nav($clan, '', 'clan'); ?>
<?php echo stale_notice($clan); ?>
<?php if ($error !== null): ?>

    <div class="error">
        <?php echo h($error); ?>
    </div>

<?php else: ?>
<?php if ($clan['clan_error']) { echo old_data_notice($clan['clan_error'], $clan['members_at'], $clan['timezone']); } ?>

    <!-- Clan overview -->
    <table class="clantable">
        <tr>
            <td rowspan="9">
                <br>
                <img
                    src="<?php echo h($data["badgeUrls"]["medium"] ?? ""); ?>"
                    alt="Clan badge"
                >
            </td>

            <td><?php echo h($data["name"] ?? ""); ?></td>
            <td><?php echo h($data["tag"] ?? ""); ?></td>

            <td rowspan="9" style="text-align: center; vertical-align: middle;">
                <?php echo h($data["description"] ?? ""); ?>
            </td>
        </tr>

        <tr>
            <td>Total points</td>
            <td><?php echo h($data["clanPoints"] ?? ""); ?></td>
        </tr>

        <tr>
            <td>Wars won</td>
            <td><?php echo h($data["warWins"] ?? ""); ?></td>
        </tr>

        <tr>
            <td>War win streak</td>
            <td><?php echo h($data["warWinStreak"] ?? ""); ?></td>
        </tr>

        <tr>
            <td>Members</td>
            <td><?php echo h($data["members"] ?? ""); ?>/50</td>
        </tr>

        <tr>
            <td>Type</td>
            <td><?php echo h($data["type"] ?? ""); ?></td>
        </tr>

        <tr>
            <td>Required trophies</td>
            <td><?php echo h($data["requiredTrophies"] ?? ""); ?></td>
        </tr>

        <tr>
            <td>War frequency</td>
            <td><?php echo h($data["warFrequency"] ?? ""); ?></td>
        </tr>

        <tr>
            <td>Clan location</td>
            <td><?php echo h($data["location"]["name"] ?? ""); ?></td>
        </tr>
    </table>

    <!-- Clan member list -->
    <table class="memberstable" border="1">
        <?php foreach ($members as $member): ?>

            <?php
            // Correct the outdated role value for display.
            $role = $member["role"] ?? "";
            $role = ($role === "admin") ? "elder" : $role;
            $role = ucfirst($role);
            ?>

            <tr>
                <td style="width: 1cm;">
                    <?php echo h($member["clanRank"] ?? ""); ?>
                </td>

                <td>
                    <div class="xp-icon">
                        <img
                            src="https://raw.githubusercontent.com/ClashKingInc/ClashKingAssets/main/assets/icons/Icon_HV_XP.png"
                            alt="XP level"
                        >
                        <span>
                            <?php echo h($member["expLevel"] ?? ""); ?>
                        </span>
                    </div>
                </td>

                <td style="width: 1cm;">
                    <img
                        src="<?php echo h($member["leagueTier"]["iconUrls"]["small"] ?? ""); ?>"
                        alt="<?php echo h($member["leagueTier"]["name"] ?? ""); ?>"
                        style="width: 50px; height: 50px; object-fit: contain;"
                    >
                </td>

                <td>
                    <?php echo h($member["trophies"] ?? ""); ?>
                    <img class="trophy-icon"
                        src="https://raw.githubusercontent.com/ClashKingInc/ClashKingAssets/b8f42a707fe92d5293d46088bf536450ae422e7b/assets/icons/Icon_HV_Trophy.png"
                        alt="Trophies"
                    >
                </td>

                <td>
                    <b><?php echo h($member["name"] ?? ""); ?></b><br>
                    <span style="color: grey;">
                        <?php echo h($role); ?>
                    </span>
                </td>

                <td style="color: grey;">
                    <span style="color: black;">Donated:</span><br>
                    <?php echo h($member["donations"] ?? ""); ?>
                </td>

                <td style="color: grey;">
                    <span style="color: black;">Received:</span><br>
                    <?php echo h($member["donationsReceived"] ?? ""); ?>
                </td>
            </tr>

        <?php endforeach; ?>
    </table>

<?php endif; ?>
<?php echo POLICY_NOTICE; ?>
</body>
</html>