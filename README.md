# Boxing Canada Committees

A WordPress plugin for Boxing Canada's committees: members, meetings, bilingual agendas, motions under a simplified Robert's Rules of Order, secure online voting, and minutes — each committee with its own public page.

## How it is organised

- **Committees** have **members** (each with a role: Chair, Secretary, Member, Non-voting member) and **terms of reference**.
- Committees hold **meetings**. A meeting's **attendees** are the committee's members plus any invited **guests**.
- Meetings have **agenda items**: Motion, Election, Question, Discussion, Report, or Approval of minutes.

## Open and closed committees

| | Open committee | Closed committee |
| --- | --- | --- |
| Terms of reference | Public | Public |
| Members list | Public | Members only |
| Agendas, documents, results | Public once published | Members and invited guests, once published |
| Minutes | Public (draft, then approved) | Public **only after approval at a later meeting** |

## Committee pages

Put `[bc_committee id="3"]` (or `slug="audit-committee"`) on the committee's page. It shows the terms of reference, members, upcoming and past meetings, agendas, live voting and results, and minutes downloads in English or French — according to the committee's access and who is signed in.

## Signing in

- **Chairs and secretaries** sign in with **email and password** (a WordPress account is created when they are given that role, and they receive an email to set their password). They manage their own committees' meetings, agenda items, attendance and documents — and nothing else.
- **Other members** can sign in with a **private email link** from the committee page (no password), or be given a password account too.
- **Guests** receive a private link to one meeting: they can see its agenda and documents but cannot vote.
- For open committees, **Email agenda link** sends the public agenda link to everyone on a meeting's list.

## Voting

Only voting members can vote; when a meeting requires presence (the default), only those marked present. Members who sign in while the meeting is in progress are marked present automatically; the secretary can mark attendance by hand. Votes can be equal (one per member) or weighted by Member class (Branch block votes).

## Minutes

A meeting's minutes (English or French PDF) list attendance, every item with mover, seconder, amendments, outcome and vote totals, and the secretary's notes. Add an **Approval of minutes** item to a later meeting; when it carries — by vote or by unanimous consent — the earlier minutes are frozen and published.

## Updates

Sites running the plugin update themselves from this repository's GitHub releases, through the normal WordPress update system (checked roughly twice a day, or immediately with **Dashboard → Updates → Check again**). Automatic installation uses WordPress's normal **Enable/Disable auto-updates** link on the Plugins screen. It is switched on when the plugin is first installed, and you can turn it off there at any time. Automatic updates **never install while a ballot is open**; the Plugins screen shows "Paused while a ballot is open" and the update runs at the next check after voting closes. **Update now** still works manually at any time.

To publish an update:

1. Change `Version:` and `FV_VERSION` in `formal-voting.php` to the same new number (e.g. `1.2.0`).
2. Commit and push to `main`.
3. The **Release** GitHub Action checks the two numbers match, builds `formal-voting.zip`, and publishes release `v1.2.0`. Sites pick it up on their next check. (Pushes that don't change the version do nothing.)

Optional `wp-config.php` settings:

```php
define( 'FV_DISABLE_AUTO_UPDATE', true );   // lock auto-updates off (hides the toggle)
define( 'FV_GITHUB_TOKEN', 'github_pat_…' ); // only if this repository is made private
```

## Requirements and recommendations

- WordPress 6.0+, PHP 7.4+, MySQL/MariaDB (InnoDB).
- An SMTP plugin (e.g. WP Mail SMTP) so voting links don't land in spam.
- HTTPS, and the voting page excluded from page caching.
- On Nginx, deny public access to `wp-content/uploads/formal-voting-records/` (Apache is covered by an included `.htaccess`). This folder holds the PDF records and uploaded agenda documents.

See [`readme.txt`](readme.txt) for full details on weighting, safeguards and pre-meeting checks.

## Code layout

| File | Purpose |
| --- | --- |
| `formal-voting.php` | Plugin bootstrap |
| `includes/class-fv-install.php` | Database tables, records folder, cron |
| `includes/class-fv-auth.php` | Email magic links and voting sessions |
| `includes/class-fv-weights.php` | Equal / provincial weight calculation |
| `includes/class-fv-voting.php` | Casting, tallying, open/close/finalize, secret-ballot destruction |
| `includes/class-fv-i18n.php` | English/French strings and language toggle |
| `includes/class-fv-results.php` | Outcome rules, formal declarations, results chart, live-update signature |
| `includes/class-fv-items.php` | Agenda items, motion states and the Robert's Rules checks |
| `includes/class-fv-admin-agenda.php` | Agenda table, item editor, chair's item screen |
| `includes/class-fv-minutes.php` | Minutes PDF |
| `includes/class-fv-committees.php` | Committees, members, attendance, minutes publication, permissions |
| `includes/class-fv-committee-page.php` | The `[bc_committee]` page |
| `includes/class-fv-admin-committees.php` | Committee and meeting admin screens |
| `includes/class-fv-attachments.php` | Links and private documents on agenda items |
| `includes/class-fv-records.php` | Official PDF record content |
| `includes/class-fv-pdf.php` | Dependency-free PDF writer |
| `includes/class-fv-frontend.php` | Voter page shortcode |
| `includes/class-fv-admin.php` | Admin screens and actions |
| `includes/class-fv-updater.php` | Updates from GitHub releases |
| `.github/workflows/release.yml` | Builds and publishes release zips |

The plugin's internal identifier stays `formal-voting` (folder, database tables) so existing sites keep updating. The older `[formal_voting meeting="…"]` shortcode still works for a single meeting.

Uninstalling keeps all voting data unless `define( 'FV_REMOVE_ALL_DATA', true );` is set in `wp-config.php`.
