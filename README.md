# Formal Voting

A WordPress plugin for secure online voting at annual general meetings, board meetings and committee meetings.

- **Email verification** – voters sign in with a private link sent to the email address on the meeting's voter roll.
- **Equal or weighted votes** – each ballot counts one vote per voter, or is weighted by provincial membership (split evenly among a province's delegates, or full weight per delegate). Per-voter weight overrides cover proxy holders.
- **Recorded votes** – finalizing produces an official PDF record with results and every individual vote.
- **Secret ballots** – votes are stored with no link to the voter; finalizing tallies them and permanently destroys every individual ballot, keeping only totals and who participated.
- **Turnout view** – a live voter-by-ballot grid showing who has voted (never how), with CSV export.

## Install

Copy this repository into `wp-content/plugins/formal-voting/` (or zip it and upload under **Plugins → Add New → Upload**), then activate **Formal Voting**.

## Use

1. **Formal Voting → Add meeting**, and choose the page voters will use.
2. Put the shortcode shown on the meeting screen on that page, e.g. `[formal_voting meeting="1"]` (add `show_results="yes"` to show finalized results to voters).
3. Enter provincial membership counts (for weighted ballots) and import the voter roll as CSV: `email, name, province, weight(optional)`.
4. Add ballots, then **Send links** to email every voter.
5. During the meeting: **Open voting** → watch **Turnout** → **Close voting** → **Finalize**.

Results stay hidden from everyone, administrators included, until a ballot is closed.

## Requirements and recommendations

- WordPress 6.0+, PHP 7.4+, MySQL/MariaDB (InnoDB).
- An SMTP plugin (e.g. WP Mail SMTP) so voting links don't land in spam.
- HTTPS, and the voting page excluded from page caching.
- On Nginx, deny public access to `wp-content/uploads/formal-voting-records/` (Apache is covered by an included `.htaccess`).

See [`readme.txt`](readme.txt) for full details on weighting, safeguards and pre-meeting checks.

## Code layout

| File | Purpose |
| --- | --- |
| `formal-voting.php` | Plugin bootstrap |
| `includes/class-fv-install.php` | Database tables, records folder, cron |
| `includes/class-fv-auth.php` | Email magic links and voting sessions |
| `includes/class-fv-weights.php` | Equal / provincial weight calculation |
| `includes/class-fv-voting.php` | Casting, tallying, open/close/finalize, secret-ballot destruction |
| `includes/class-fv-records.php` | Official PDF record content |
| `includes/class-fv-pdf.php` | Dependency-free PDF writer |
| `includes/class-fv-frontend.php` | Voter page shortcode |
| `includes/class-fv-admin.php` | Admin screens and actions |

Uninstalling keeps all voting data unless `define( 'FV_REMOVE_ALL_DATA', true );` is set in `wp-config.php`.
