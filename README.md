# Boxing Canada Meetings

A WordPress plugin for running annual general meetings, board meetings and committee meetings: a bilingual agenda, motions handled under a simplified Robert's Rules of Order, secure online voting, and minutes.

- **Agenda** – items of five types: Motion, Election, Question, Discussion, Report. Each has an English and French title and text. The chair marks the item under consideration and it is highlighted live on every voter's screen.
- **Motions (simplified Robert's Rules)** – Motion items always carry a motion; Reports, Discussions and Questions can. A motion records its mover and seconder (from the voter list, or a typed name) and its vote cannot open until it is seconded. The chair can record that it was withdrawn, died for lack of a seconder, tabled (and taken from the table), referred to committee, or postponed. Amendments and substitute motions have their own mover, seconder and majority vote, one at a time, decided before the main motion; a carried amendment re-words the motion and the original is kept.
- **Attachments** – add links or documents to any agenda item, with English/French titles and an optional language tag. Uploaded documents are stored privately and open only for voters signed in to that meeting and for administrators.
- **Minutes** – a minutes PDF in English or French generated from the agenda: movers, seconders, amendments, outcomes, vote totals and the secretary's notes, with signature lines.
- **English / French** – voters switch language with one click; every ballot has English and French title, motion text and options, and emails, results and PDF declarations are bilingual.
- **Live results** – voter pages check for changes every 2 seconds. As soon as every eligible vote is in, or voting closes, a results chart and a formal declaration (motion CARRIED / DEFEATED, candidates ELECTED, ties flagged) appear on every voter's screen and in the admin.
- **Email verification** – voters sign in with a private link sent to the email address on the meeting's voter roll.
- **Equal or weighted votes** – each ballot counts one vote per voter, or uses Member-class block votes: each Provincial/Territorial Branch gets 5 votes (Class A, 1,500+ Registrants), 3 votes (Class B, 300–1,499) or 1 vote (Class C, under 300), cast as one block by the first of its delegates to vote.
- **Recorded votes** – finalizing produces an official PDF record with results and every individual vote.
- **Secret ballots** – votes are stored with no link to the voter; finalizing tallies them and permanently destroys every individual ballot, keeping only totals and who participated.
- **Voter management** – edit a voter's name, email or Branch, resend their voting link, remove them from the roll, or export the roll as CSV.
- **Turnout view** – a live voter-by-ballot grid showing who has voted (never how), with CSV export.

## Install

Copy this repository into `wp-content/plugins/formal-voting/` (or zip it and upload under **Plugins → Add New → Upload**), then activate **Boxing Canada Meetings**.

## Use

1. **Boxing Canada Meetings → Add meeting**, and choose the page voters will use.
2. Put the shortcode shown on the meeting screen on that page, e.g. `[formal_voting meeting="1"]` (add `show_results="no"` to keep results off the voter page).
3. Enter each Branch's paid registered Registrants as of December 31 of the preceding year (the class and votes are worked out automatically), and import the voter roll as CSV: `email, name, province` — the province code makes that person a delegate of the Branch; leave it blank for people who only vote on equal ballots.
4. Build the agenda (**Add agenda item**), then **Send links** to email every voter.
5. During the meeting, for each item: **Make current** (or **Next item**) → on the item's **Manage** screen record the mover and seconder → handle any amendment → **Open vote** → watch **Turnout** → **Close voting** → **Finalize and declare**. Discussions and reports without a motion are marked **done**.
6. Download the **Minutes (PDF)** in English or French from the meeting screen.

Results stay hidden from everyone, administrators included, until every eligible vote has been received or the ballot is closed.

Vote types: **Motion** (In favour / Opposed / Abstain; carried by a majority of votes cast, or two-thirds for a special resolution; abstentions are not votes cast), **Election** (up to N seats; most votes elected; voters may abstain; ties for the last seat are flagged), **Question** (one of several options; most votes wins).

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
| `includes/class-fv-attachments.php` | Links and private documents on agenda items |
| `includes/class-fv-records.php` | Official PDF record content |
| `includes/class-fv-pdf.php` | Dependency-free PDF writer |
| `includes/class-fv-frontend.php` | Voter page shortcode |
| `includes/class-fv-admin.php` | Admin screens and actions |
| `includes/class-fv-updater.php` | Updates from GitHub releases |
| `.github/workflows/release.yml` | Builds and publishes release zips |

The plugin's internal identifier stays `formal-voting` (folder, shortcode `[formal_voting]`, database tables) so existing sites keep updating.

Uninstalling keeps all voting data unless `define( 'FV_REMOVE_ALL_DATA', true );` is set in `wp-config.php`.
