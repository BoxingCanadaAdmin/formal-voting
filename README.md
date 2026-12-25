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

## Membership cards

Chairs and secretaries can scan **Boxing Canada membership cards** (from the Boxing Canada Portal, version 0.5 or later).

- **Add a member:** **Scan membership card** fills in the name, email and Branch. The membership status is shown: current, expired or pending.
- **Attendance:** **Check in by membership card** marks each person present and keeps the camera open for the next person. People who aren't on the meeting's list are reported, so they can be added as guests.
- **Without a camera:** paste the card link, or use a USB QR scanner.

**Setting up:**
- If the portal plugin is on the same website, nothing is needed.
- Otherwise, in the portal go to **Tools › Boxing Canada Portal › Membership cards › Connected apps**. Create a key with the identity and contact details. Then enter the portal address and the key under **Boxing Canada Committees › Membership cards**.

## Voting

Only voting members can vote; when a meeting requires presence (the default), only those marked present. Members who sign in while the meeting is in progress are marked present automatically; the secretary can mark attendance by hand. Votes can be equal (one per member) or weighted by Member class (Branch block votes).

### Elections

An election can be saved with any number of candidates — none or one is fine — so nominations can be added up to and during the meeting (edit the item). On the item screen the chair then sees:

- **Open vote** when there are more candidates than seats;
- **Declare elected by acclamation** when there is at least one candidate and no more candidates than seats (any seats left over are recorded as unfilled);
- **Record position(s) unfilled** when there are no candidates.

A declaration can be undone, and changing the candidates or seats clears it. The result appears on voters' screens and in the minutes, in English and French.

If a save fails (for example a question with only one option), the editor comes back with everything you typed still filled in.

## Minutes

A meeting's minutes (English or French PDF) list attendance, every item with mover, seconder, amendments, outcome and vote totals, and the secretary's notes. Add an **Approval of minutes** item to a later meeting; when it carries — by vote or by unanimous consent — the earlier minutes are frozen and published.

### Links, bullet points and bold in item text

Item text, motions, amendments, minutes notes, minutes contributions and agenda suggestions understand a few simple marks, with a toolbar above each box (🔗 Link, **B**, • List, 1. List, ? for help):

- `[link text](https://example.org)` — a link (also `mailto:`); a web address typed on its own becomes a link automatically;
- `**bold**`;
- lines starting with `- ` make a bulleted list, lines starting with `1. ` a numbered list;
- a blank line starts a new paragraph.

Pages show real links and lists; the minutes and vote-record PDFs show "•" bullets and links as "text (address)". Text is cleaned for safety when shown (no scripts or unsafe links).

### Attachments while creating an item

The new/edit item form has an **Attachments** section above **Save item**: add up to five links or documents (each with English/French titles, the language of the content and, for items with a motion, whether it goes with the item or the motion); **+ Add another attachment** shows more rows. They are attached when the item is saved. When editing, existing attachments are listed with a **Remove** tickbox; their order is changed on the item's screen.

### Agenda suggestions from members

With **Agenda suggestions** ticked in the committee's settings (on by default), every committee member — voting or non-voting — signed in on a meeting's page can **Suggest an agenda item** until the meeting is adjourned: a title, what it is about, the kind of item (discussion, motion with proposed wording, report) and an optional link. Chairs and secretaries are emailed. The suggestions appear under **Suggested agenda items** on the meeting screen (with a count on the committee's meeting list), where they can be edited in English and French and **added to the agenda** as a draft item (above the standing items, with the link attached and "Suggested by …" in its notes), or **declined** with an optional reply. Members see whether their suggestion is awaiting review, added, or not added (with the reply). Guests cannot suggest items.

### Recurring items and items for the next meeting

Every item has a **Next meeting** setting (in the item form, and as a drop-down under the title on the item's screen):

- **Only this meeting** (default);
- **Add to the next meeting** — copied onto the next meeting's agenda once; the copy is not marked, so it does not continue after that;
- **Recurring** — copied onto every following meeting (the copy stays recurring).

The copying happens when the committee's next meeting is created, either with **Schedule next meeting** or with the meeting form (it then takes the items from the committee's most recent earlier meeting). Copies are fresh items — no mover, seconder, votes or notes — with their attachments. A carried **Approval of minutes** item approves the minutes of the meeting it came from. Marked items show ↻ Recurring or → Add to next meeting in the agenda table and the agenda column.

### Standing items: next meeting and adjournment

Every meeting ends with two standing items, added automatically (also to existing meetings that have not been adjourned). They always stay last, cannot be deleted or duplicated, and other items are added above them.

- **Schedule next meeting** (second to last): on its screen the chair enters the title, date and time, end time and location, and clicks **Create the next meeting**. The new meeting is created in the same committee with the same settings (type, presence rule, Events Calendar), the members as attendees, the Branch table, an **Approval of the minutes of the previous meeting** item, and its own standing items. This item then shows "Next meeting: …" (always the next meeting's current details) on the meeting page and in the minutes. **Date to be determined later** records that instead. In test mode the next meeting is recorded but not created.
- **Adjournment** (last): the motion "THAT the meeting be adjourned." When it carries — by vote or by unanimous consent — the meeting is adjourned automatically (unless another vote is still open).

### Running the agenda

Each agenda item has one page: the agenda in a column on the left; on the right the item's details and meeting controls (votes, outcomes without a vote, amendments, elections, minutes notes, attachments, duplicate, delete). **Edit item** opens the full editing form in place at the top of the page (title, text, motion, mover and seconder, vote settings, attachments, next-meeting setting); **Save** or **Cancel** closes it. New items and new amendments open in the same layout. Older "edit" links open the item's page with the form already open.

During a meeting, work from an item's screen (**Run meeting** on the meeting screen opens the current item). The whole agenda is listed in a column on the left — the current item, the item you are viewing, items done (✓) and votes in progress are marked — and the selected item's details and controls are on the right. Click any item in the list to open it.

**‹ Previous item** and **Next item ›** (on the meeting screen and on every item's screen) move the item under consideration one step back or forward in agenda order; the meeting page follows within a couple of seconds. On an item's screen the step is from that item, and you land on the new item's screen. Pressing **Mark as done** on an item takes the chair straight to the next agenda item still to be dealt with. If the item was the one under consideration, the next item becomes current, and the meeting page updates within a couple of seconds. On the meeting page, completed items collapse; **Show details** / **Hide details** opens and closes them, and an opened item stays open through the automatic refresh.

A vote that has been opened but not yet finalized can be cancelled with **Cancel vote (back to before voting)**, while open or after closing. Every vote received so far is discarded (the number is shown in the confirmation and kept in the audit log), and the item returns to its state before voting: editable, and ready to be opened again. Finalized votes cannot be cancelled.

### Test mode

**Turn on test mode** (meeting screen) to rehearse a meeting. A snapshot of the whole meeting is taken at that moment. While it is on, the meeting page shows a TEST MODE banner (English/French) and PDFs are marked "not an official record". Afterwards:

- **Reset meeting to before the test** puts everything back exactly as it was at the snapshot: meeting status and current item, every agenda item (text, mover/seconder, outcomes, amendments, notes, done marks), attachments, attendance and guests, contributions to the minutes, and votes. Items, amendments, guests, PDF records and documents added during the test are deleted, and documents removed during the test come back. Test mode stays on, so you can rehearse again.
- **Reset and end test mode** does the same and turns test mode off: the meeting is ready to run for real.
- **End test mode and keep what happened** turns test mode off and keeps everything as the real record.

In test mode an "Approval of minutes" item never really approves another meeting's minutes. Emails already sent (sign-in links, agenda links) cannot be recalled, and the audit log keeps a record of the test and the reset.

### Contributions to the minutes

Everyone on a meeting's attendance list — voting and non-voting members and invited guests — can suggest additions to the minutes from the meeting page. Each agenda item has an **Add to the minutes for this item** button (on collapsed, completed items it sits in the item's title row as **Add to minutes**); the box at the bottom of the page asks which agenda item the addition belongs to, with "General" as the last choice. Suggestions appear under **Contributions to the minutes** on the meeting's admin screen, grouped by agenda item, and on each item's screen; the agenda table, the agenda column on item screens and the committee's meeting list show how many are awaiting review. The chair or secretary can edit a contribution (English and French, or move it to another item), approve it, decline it, withdraw an approval or delete it, at any time. Approved contributions appear with the item's minutes notes on the meeting page and in the minutes PDF. Contributors see their own suggestions marked "awaiting approval". Suggestions close once the minutes are approved; administrators can still edit.

On the meeting page the saved minutes (item notes and approved contributions) are shown under each item, marked "Draft" until approved: to the public for open committees once the agenda is published, to the meeting's members and guests for closed committees, and to everyone once approved.

## Member accounts and sign-in status

The committee's members table has an **Account and sign-in** column:

- **No account (email-link sign-in only)**, with **Create account**;
- **Has not set a password yet** (with the date the link was sent), or **link expired** after 24 hours — WordPress keeps a pending set-password link on the account until it is used;
- **Password set**;
- **Last signed in …** with their password (recorded from version 4.21), and **Last used an email sign-in link …** for members who sign in with emailed links.

**Send password reset** (or **Send a new set-password link** when the password was never set) emails that member a fresh link, valid for 24 hours. It is available to administrators and to the committee's chair and secretary, in the backend and on the website's Manage tab.

## Managing committees on the website

Chairs and secretaries do all their committee work on the website, on their committee's page: when signed in they see two tabs, **Committee page** and **Manage this committee**. The Manage tab shows the same screens as the WordPress backend — meetings, agenda editor and item screens (with the agenda column), votes and results, attendance and guests, calendar invitations, minutes notes and contributions, agenda suggestions, attachments, members and committee settings — using the full width of the screen. Forms return to the website after saving.

Chairs and secretaries who are not site editors are kept out of the WordPress backend: signing in takes them to their committee's Manage tab, the dashboard redirects there, and the admin bar is hidden. (This needs the committee to have its page set — Committee settings › Committee page — with the `[bc_committee]` shortcode; without one they keep using the backend.) Site-wide settings — creating committees, automatic translation, the Events Calendar connection and test mode — stay in the backend for administrators.

## Calendar invitations (.ics)

In a meeting's **Attendance** section, **Send calendar invitation** emails everyone on the attendance list (one email each, English and French) with an `.ics` invitation attached, which Outlook, Gmail, Apple Calendar and others offer to add. Afterwards you can send it to **people not yet invited** (e.g. guests added later) or to everyone again. If the date, time, place or title changes after invitations were sent, the meeting screen says so and offers **Send updated invitation**, which moves the existing event in people's calendars (same calendar ID, higher sequence number) rather than adding a second one. Deleting a meeting whose invitations were sent offers to **email a cancellation** that removes it from their calendars. **Download .ics** (admin) and **Add to my calendar (.ics)** on the meeting page give the file to anyone who can see the agenda.

## Boxing Canada Calendar

When the Boxing Canada Calendar plugin is active on the same website, committee meetings show on it by themselves and **Calendar** opens it. A committee always sees its own meetings there. The public sees an open committee's meetings once the agenda is published, and any meeting with **Show this meeting to everyone on the Boxing Canada Calendar** ticked (name, date and time only for a closed committee). The connection below is only for a website that still uses The Events Calendar.

## Events Calendar

**Committees › Events Calendar** (administrators) puts scheduled meetings on The Events Calendar:

- **Another website** (e.g. the main website): enter its address (https://…), a username there that can publish events, and an **Application Password** created on that site under *Users › Profile › Application Passwords*. **Test the connection** checks both.
- **This website**: if The Events Calendar is installed on the same site.

Each meeting then has a **Show on the Events Calendar** tickbox (ticked by default for open committees; configurable) and an optional end time. Saving the meeting creates or updates its event: English/French title, date and time in the site's time zone, location, and a link to the meeting page. Unticking it or deleting the meeting removes the event. The meeting screen shows the event link and an **Update now** button; **Send all upcoming meetings now** catches up existing meetings. An optional category ID and "publish as draft" are available.

## Automatic translation

**Committees › Set up automatic translation** (administrators). Choose a service and paste its key:

- **Microsoft Translator (Azure)**, recommended: translates into Canadian French; free tier of 2 million characters a month. In the Azure portal, create a *Translator* resource on the *Free F0* tier, then copy **KEY 1** and the **Location/Region** (e.g. `canadacentral`) from *Keys and Endpoint*.
- **DeepL**: free tier of 500,000 characters a month.
- **MyMemory**: no key; small daily allowance, for trying it out.

"Translate to French →" and "← Translate to English" buttons then appear between every English/French pair of fields (agenda items, motions, amendments, notes, minutes contributions, committees, meetings, attachments). Text is sent from the website, so the key is never exposed to browsers. Translations are marked "Machine translation — please review" until edited. Candidate names are never translated.

## Updates

On the Plugins screen the line under the description shows **Check for updates | Auto-update: on**, like the other Boxing Canada plugins.

Sites running the plugin update themselves from this repository's GitHub releases. Automatic updates are **always on** (the Plugins screen shows "Auto-updates enabled"), except that they **never install while a ballot is open** — the update waits and installs at the next run after voting closes. WordPress checks about twice a day; use **Check for updates now** under the plugin's name on the Plugins screen to check immediately, and **Update now** to install immediately.

Automatic updates run on WordPress's scheduler (WP-Cron), which is triggered by site visits. If your host has disabled WP-Cron (`DISABLE_WP_CRON`), make sure a server cron job calls `wp-cron.php`.

To publish an update:

1. Change `Version:` and `FV_VERSION` in `formal-voting.php` to the same new number (e.g. `1.2.0`).
2. Commit and push to `main`.
3. The **Release** GitHub Action checks the two numbers match, builds `formal-voting.zip`, and publishes release `v1.2.0`. Sites pick it up on their next check. (Pushes that don't change the version do nothing.)

Optional `wp-config.php` settings:

```php
define( 'FV_DISABLE_AUTO_UPDATE', true );   // turn automatic updates off (updates are still offered)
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
