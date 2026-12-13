<?php
// TODO 1: Development error reporting. Disable display_errors in production.
ini_set('display_errors', 1);
error_reporting(E_ALL);

// Configuration
$clantag = "#P92CGLQ2";
require '/var/www/coc-config.php';   // defines API_TOKEN; kept outside the web folder
$token = defined("API_TOKEN") ? API_TOKEN : "";

if ($token === false || $token === "") {
    die("API token is not configured.");
}

// Escape values before inserting them into HTML.
function h($value) {
    return htmlspecialchars(
        (string)($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}

// Initialize API response state.
$error = null;
$data = null;
$members = [];

// Fetch clan data from the API.
$url = "https://cocproxy.royaleapi.dev/v1/clans/"
     . rawurlencode($clantag);

$ch = curl_init($url);

curl_setopt_array($ch, [
    CURLOPT_HTTPHEADER => [
        "Accept: application/json",
        "Authorization: Bearer " . $token
    ],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 20
]);

$res = curl_exec($ch);

if ($res === false) {
    $error = "cURL error: " . curl_error($ch);
} else {
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($status < 200 || $status >= 300) {
        $error = "API returned HTTP status: " . $status;
    }
}

// Validate and process the API response.
if ($error === null) {
    $data = json_decode($res, true);

    if (!is_array($data)) {
        $error = "Failed to decode API response.";
    } elseif (isset($data["reason"])) {
        $error = "API error: " . $data["reason"];

        if (isset($data["message"])) {
            $error .= " - " . $data["message"];
        }
    } elseif (!isset($data["memberList"])
        || !is_array($data["memberList"])) {
        $error = "Unexpected API response structure.";
    } else {
        $members = $data["memberList"];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">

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
    </style>
</head>

<body>
<?php if ($error !== null): ?>

    <div class="error">
        <?php echo h($error); ?>
    </div>

<?php else: ?>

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
</body>
</html>