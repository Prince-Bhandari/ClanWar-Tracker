# Clash of Clans war tracker

PHP pages for a clan overview, the current war and a monthly war leaderboard.

## Layout

| Path | Purpose |
| --- | --- |
| `clan.php` | Clan overview and members |
| `war.php` | Current war |
| `warstats/index.php` | Monthly leaderboard |
| `warstats/collect.php` | Cron script that stores war data |
| `warstats/lib.php` | Shared code |
| `config/coc-config.example.php` | Template for the API token |

## Setup (Ubuntu, Apache)

Needs PHP with the curl and SQLite extensions. The paths below assume the site is in `/var/www/html/COC`.

1. Create a token at https://developer.clashofclans.com with allowed IP `45.79.218.79` (RoyaleAPI proxy).
2. Copy `clan.php`, `war.php` and `warstats/` into `/var/www/html/COC/`.
3. Install the config, then add your token:

       sudo install -o root -g www-data -m 640 config/coc-config.example.php /var/www/coc-config.php
       sudo nano /var/www/coc-config.php

4. Create the data folder:

       sudo install -d -o www-data -g www-data -m 750 /var/www/html/COC/warstats-data

5. Add the cron job with `sudo crontab -u www-data -e`:

       */3 * * * * /usr/bin/php /var/www/html/COC/warstats/collect.php >> /var/www/html/COC/warstats-data/cron.log 2>&1

The clan tag is set in `clan.php`, `war.php` and `warstats/lib.php`. The clan war log must be public.

## Known limits

- Clan War League wars are not counted yet.
- The data folder is inside the web folder. Block web access to it or move it before going public.

## Notice

This material is unofficial and is not endorsed by Supercell. For more information see Supercell's Fan Content Policy: https://supercell.com/en/fan-content-policy/
