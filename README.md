# Clash of Clans war tracker

PHP pages for a clan overview, the current war and a monthly war leaderboard. Several clans can share one site. Each clan has its own password, and the site owner approves new clans.

## Layout

| Path | Purpose |
| --- | --- |
| `index.php` | Clan sign-in |
| `request.php` | Request to add a clan |
| `admin.php` | Site owner: approve clans, reset passwords |
| `clan.php` | Clan overview and members |
| `war.php` | Current war |
| `warstats/index.php` | Monthly leaderboard |
| `warstats/collect.php` | Cron script that stores war data |
| `warstats/lib.php` | Database, API and statistics |
| `warstats/web.php` | Sessions, passwords and page layout |
| `warstats/app.css` | All styles, dark (default) and light |
| `warstats/app.js` | Theme switch and small touches; pages work without it |
| `warstats/setup.php` | One-time command-line setup |
| `config/coc-config.example.php` | Template for the API token |
| `tests/` | Automatic checks |
| `docs/STANDARDS.md` | Standards every change follows |

## Setup (Ubuntu, Apache)

Needs PHP with the curl and SQLite extensions. The paths below assume the site is in `/var/www/html/COC`.

1. Create a token at https://developer.clashofclans.com with allowed IP `45.79.218.79` (RoyaleAPI proxy).
2. Copy `index.php`, `request.php`, `admin.php`, `clan.php`, `war.php` and `warstats/` into `/var/www/html/COC/`.
3. Install the config, then add your token:

       sudo install -o root -g www-data -m 640 config/coc-config.example.php /var/www/coc-config.php
       sudo nano /var/www/coc-config.php

4. Create the data folder:

       sudo install -d -o www-data -g www-data -m 750 /var/www/warstats-data

5. Set the owner password and your clan password:

       sudo -u www-data php /var/www/html/COC/warstats/setup.php

6. Add the cron job with `sudo crontab -u www-data -e`:

       */3 * * * * /usr/bin/php /var/www/html/COC/warstats/collect.php >> /var/www/warstats-data/cron.log 2>&1

Each clan's war log must be public.

Clan members stay signed in for 30 days from their last visit, and the site owner for 30 minutes. Sign-ins are stored in the data folder.

## Web server protection

    sudo cp deploy/apache-warstats.conf /etc/apache2/conf-available/warstats.conf
    sudo a2enconf warstats
    sudo apache2ctl configtest && sudo systemctl reload apache2

This turns off folder listings and blocks web access to the internal PHP files.

## Checks

Needs PHP with the curl and SQLite extensions, but no token and no web server:

    php tests/run.php

GitHub runs the same checks on every pull request. Do not copy `tests/` or `docs/` to the web folder.

## Known limits

- Clan War League totals were checked in November 2026 on an earlier version. Check them again against a live league.
- Use HTTPS before putting the site on the internet, or passwords travel unprotected.

## Notice

This material is unofficial and is not endorsed by Supercell. For more information see Supercell's Fan Content Policy: https://supercell.com/en/fan-content-policy/
