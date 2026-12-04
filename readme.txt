=== Boxing Canada Committees ===
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 4.32.0
License: GPLv2 or later

Online voting for annual general meetings, board meetings and committee meetings.

== Committees ==

Committees have members (Chair, Secretary, Member, Non-voting member), terms of reference, and
meetings. A meeting's attendees are the committee's members plus invited guests. Committees are
open (agendas, documents, results, members and minutes public) or closed (the public sees only
the terms of reference and minutes approved at a later meeting).

Committee page shortcode:  [bc_committee id="3"]   (or slug="audit-committee")

Chairs and secretaries sign in with email and password and manage only their own committees.
Other members sign in with a private email link from the committee page (or a password account).
Guests get a private link to one meeting and cannot vote. Only voting members vote; when presence
is required (default), only those marked present. Members who sign in while the meeting is in
progress are marked present automatically.

Approval of minutes: add an "Approval of minutes" item to a later meeting. When it carries (by
vote, or by unanimous consent recorded by the chair) the earlier meeting's minutes are frozen as
PDFs in English and French and published on the committee page.

Membership cards: chairs and secretaries can scan a Boxing Canada membership card (Boxing
Canada Portal 0.5 or later) to fill in a new member's name, email and Branch, and to check people
in at a meeting ("Check in by membership card" marks them present and keeps scanning, one person
after another). Works with no setting when the portal plugin is on the same website; otherwise
enter the portal address and a connected-app key under Boxing Canada Committees › Membership cards.

Upgrading: meetings created before committees were introduced are placed in a closed committee
called "Members' Meetings", with their voters as its members.

== Quick start ==

1. Upload the plugin folder (or the zip, under Plugins > Add New > Upload) and activate it.
2. Create a page (for example "Vote") and leave it empty for now.
3. Boxing Canada Committees > Add meeting. Choose the page you created as the "Voting page".
4. Put the shortcode shown on the meeting screen on that page, for example:
       [formal_voting meeting="1"]
   Add  show_results="no"  to keep result charts off the voter page.
5. Enter each Branch's paid registered Registrants (only needed for weighted ballots).
6. Import the voter roll as CSV:  email, name, province
7. Add ballots, then "Send links" to email every voter a private voting link.
8. During the meeting: Open voting, watch the Turnout screen, Close, then Finalize.

== Agenda and motions ==

Agenda item types: Motion, Election, Question, Discussion, Report. Each has a title and text in
English and French. Motion items always carry a motion; Reports, Discussions and Questions may
(e.g. "That the report be received"); Elections never do. Items without a motion or vote are
simply presented and marked done.

Minutes on the meeting page: each item shows its saved minutes (the secretary's notes plus approved
contributions), marked Draft until approved. Members, non-voting members and guests on the meeting's
attendance list can suggest additions to the minutes for any item, or a general note; the chair or
secretary reviews them under "Contributions to the minutes" on the meeting screen, and can edit,
approve, decline or delete them before or after approval. Approved contributions also appear in the
minutes PDF.

Elections can be saved with no candidates or a single candidate, and candidates can be added up to
and during the meeting. With more candidates than seats the chair opens a vote; with at least one
candidate and no more candidates than seats the chair declares them elected by acclamation (any
leftover seats are recorded as unfilled); with none the chair records the position as unfilled.
Declarations can be undone and appear on voter screens and in the minutes in both languages.
If a save fails, the editor comes back with everything you typed still filled in.

Motions follow a simplified Robert's Rules of Order:
* A motion records its mover and seconder (pick from the voter list or type a name). The
  seconder must be a different person. The vote cannot open until the motion is seconded.
* Without a seconder the chair records that the motion died. The chair can also record that it
  was withdrawn, tabled (and later taken from the table), referred to committee, postponed to a
  definite time, or postponed indefinitely (each decided by the meeting; recorded here).
* Amendments and substitute motions need a seconder, pass by majority, and are decided one at a
  time before the main motion. A carried amendment replaces the motion's wording; the original
  is kept and appears in the minutes. "The motion, as amended, is CARRIED."
* After a vote is finalized the motion is recorded as carried or defeated.

The chair marks the item under consideration (Make current / Next item); it is highlighted on
every voter's screen. Finished items fold down to one line with their outcome.

Attachments: on an item's Manage screen, add links (web addresses) or upload documents (PDF,
Word, Excel, PowerPoint, OpenDocument, text, CSV, JPG, PNG), with English/French titles and an
optional language tag. Items that carry a motion have two lists: item attachments (shown with the
item text) and motion attachments (shown inside the motion, e.g. the document the motion asks the
meeting to approve). Voters see them on the agenda. Uploaded documents are stored privately in
uploads/formal-voting-records/documents/ and open only for voters signed in to that meeting and
for administrators. Attachments are listed in the minutes.

Duplicate: copy an agenda item into the same meeting (placed right after it) or into another
meeting of the same committee — handy for recurring items such as reports or approval of minutes.
The copy keeps the title, text, type, motion wording (as amended), vote settings and attachments,
and starts as a fresh draft without mover, seconder, amendments, votes, outcome or notes.

Minutes: download a minutes PDF in English or French from the meeting screen. It lists
attendance, each item with mover, seconder, amendments, outcome and vote totals, the
secretary's notes for each item, and signature lines for the chair and secretary.

== Ballot settings ==

Weighting
* Equal: one vote per voter.
* Weighted by Member class (per the by-laws): each Provincial/Territorial Branch is classed
  from its paid registered Registrants as of December 31 of the preceding year:
    Class A  1,500 or more Registrants   5 votes
    Class B  300 to 1,499                3 votes
    Class C  fewer than 300              1 vote
  A Branch's votes are cast as one block. Any registered delegate of the Branch may cast it;
  the first to submit casts all of the Branch's votes and the Branch's other delegates can no
  longer vote on that ballot. Voters with no Branch can vote only on equal ballots.
  Only Branches with at least one registered delegate count toward the total available votes.
  The class table can be changed in code with the 'fv_member_classes' filter.

Record keeping
* Recorded vote: each vote is stored with the voter's identity. Finalizing produces a PDF
  record listing results and every individual vote.
* Secret ballot (elections): votes are stored with a random id, no voter link and no time
  stamp. Finalizing tallies the results, permanently deletes every individual ballot, and
  produces a PDF of the totals plus the list of who participated (never how).

Results are not visible to anyone, administrators included, until every eligible vote has been
received or the ballot is closed. Then a chart and a formal declaration appear on every voter's
screen (within about 2 seconds) and on the admin Results screen, in English and French.

Ballot types
* Motion: In favour / Opposed / Abstain. Carried by a majority of the votes cast (ordinary
  resolution) or at least two-thirds of the votes cast (special resolution). Abstentions are not
  votes cast; a tie is defeated.
* Election: up to N seats; the candidates with the most votes are elected; voters may abstain;
  a tie for the last seat is flagged for resolution under the by-laws.
* Question: one of several options; the option with the most votes wins.

Live updates: voter pages and the admin Results/Turnout screens check for changes every 2 seconds
(paused while the browser tab is hidden). A voter who is part-way through choosing is not
interrupted; they see a notice and the page updates after they submit.

English / French: the voting page has an English | Français toggle (remembered per browser).
Fill in the French title, motion text and options on each ballot; blank French fields fall back
to English.

== How voters are verified ==

A voter enters their email on the voting page (or clicks an emailed invitation). If the email
is on that meeting's roll, they get a private sign-in link (30 minutes for self-requested
links, 72 hours for invitations). The link creates a 4-hour voting session. The page gives
the same reply whether or not an email is on the roll, and requests are rate-limited.

== Safeguards ==

* One vote per voter per ballot, enforced by a database key (no double voting, even with
  two tabs or a replayed form).
* The voter roll and membership numbers lock while any ballot is open.
* Votes are refused after a ballot's closing time even before it is formally closed.
* PDF records are stored in wp-content/uploads/formal-voting-records/ with random file names
  and a deny-all .htaccess, are served only to administrators, and their SHA-256 fingerprint
  is shown on the results screen.
* Admin actions are logged in the wp_fv_audit table.
* Uninstalling the plugin keeps all data unless  define( 'FV_REMOVE_ALL_DATA', true );
  is added to wp-config.php first.

== Updates ==

The plugin updates itself from GitHub releases of BoxingCanadaAdmin/formal-voting. Automatic
updates are always on ("Auto-updates enabled" on the Plugins screen) but never install while a
ballot is open; they install at the next run after voting closes. "Check for updates now" (under
the plugin's name on the Plugins screen) checks GitHub immediately. Automatic updates rely on
WP-Cron; if your host disables it, set up a server cron job for wp-cron.php. To turn automatic
updates off, add  define( 'FV_DISABLE_AUTO_UPDATE', true );  to wp-config.php.

== Voting page ==

* Ballots appear in the order set on the meeting screen (drag the handle or use the arrows).
  Open ballots are highlighted; finalized ballots fold down to one line with their outcome
  (voters can expand them for the full result). Voter pages pick up a new order within seconds.
* The voting page's heading and browser title show the meeting title in the voter's language.
* Voting pages are kept out of site menus, page lists and search engines. A developer can turn
  the menu hiding off with  add_filter( 'fv_hide_vote_pages_from_menus', '__return_false' );

== Before a real meeting ==

* Install an SMTP plugin (WP Mail SMTP, Post SMTP, or similar) so invitation emails arrive.
  Default PHP mail from many hosts lands in spam.
* Use HTTPS.
* Exclude the voting page from any caching plugin or CDN (the plugin sends no-cache headers
  and DONOTCACHEPAGE, but some hosts' server caches ignore those).
* On Nginx hosts the .htaccess rule does not apply; add a rule denying
  /wp-content/uploads/formal-voting-records/ (file names are random, so they are hard to guess
  either way).
* Secret ballots that use Member-class weighting: with only a handful of Branches holding
  different numbers of votes, the weighted totals can show how an individual Branch voted
  (for example, a candidate receiving exactly 5 votes when only one Branch has 5). This is a
  limit of block voting, not of the software.
* Database backups taken while a secret ballot is open will contain its anonymous ballot
  rows; schedule backups accordingly if that matters to your bylaws.
* Run a trial meeting with a few test voters first.
