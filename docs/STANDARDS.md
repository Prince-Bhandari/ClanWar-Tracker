# Engineering standards

Every change follows a professional, reliable and scalable system design approach, designed for phones first because most users are on phones.

## Security

- Checklist: [OWASP ASVS 5.0](https://asvs.owasp.org/), Level 1.
- Treat all input as hostile, including replies from the game API. Escape output with `h()` and use prepared statements.
- Every form carries a CSRF token. Limited actions use `take_attempt()`, which holds when requests arrive together.
- Secrets and the database stay outside the web folder and out of Git.
- Clan members stay signed in for 30 days from their last visit. This is longer than [OWASP advises](https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html), accepted for convenience: clan pages only show game statistics, and changing the clan password signs everyone out. The site owner is signed out after 30 minutes.
- Visitors see plain messages. Details go to the server log.

## Reliability

- Pages read stored data and never call the game API.
- One clan's failure never stops the others.
- When a check fails, show the last good data with a notice.
- Database changes upgrade existing data safely (see `add_column()`).
- Online: daily backups with a tested restore, and an alert when war checks stop.

## Scale

One server with SQLite is enough for now ([when to use SQLite](https://sqlite.org/whentouse.html)). Revisit the design if `collect.php` reports a run over 60 seconds, or a second web server is needed.

## Making a change

1. One branch and pull request per feature.
2. Run `php tests/run.php`. Add a check for any bug that is fixed.
4. Merge only when the GitHub checks pass.
