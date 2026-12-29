# Engineering standards

Every change follows a professional, reliable and scalable system design approach, designed for phones first because most users are on phones.

## Phones first

- Design at 360 px wide, then widen.
- No sideways page scrolling. Wide tables scroll inside their own box.
- Form text is at least 16 px and tap targets at least 44 px. The [WCAG 2.2 AA minimum](https://www.w3.org/WAI/WCAG22/understanding/target-size-minimum.html) is 24 px.
- Aim for [LCP 2.5 s, INP 200 ms and CLS 0.1 or better](https://web.dev/articles/defining-core-web-vitals-thresholds) for 75% of page views.

## Interface

- Styles go in `warstats/app.css` and scripts in `warstats/app.js`. No inline styles, `<style>`, inline
  scripts or `on...=` attributes: the security header blocks them.
- Check both themes. Every page must work without JavaScript.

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
2. Run `php tests/run.php`. Add a check for any bug you fix.
3. Look at changed pages at 360 px wide.
4. Merge only when the GitHub checks pass.
