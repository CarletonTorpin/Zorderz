# Reviewing Zorderz for the "bug fix that is really an exploit"

Zorderz is open source and takes outside contributions, so the threat we design review around is
the **hypocrite commit**: a pull request that looks like a legitimate bug fix but quietly flips a
security property (the class of attack that hit xz-utils in 2024). The code is built to fail
closed; the risk is that a one-line change switches a protection off in a spot that reads as a
fix. This document is what a reviewer keeps in mind, and what the automated gate enforces.

## The tells (a pattern language)

Most dangerous changes are an instance of one of these. In each pair the left is the safe form
and the right is the disguised regression:

- **Allowlist to denylist** (or narrowing a denylist). "Add an exception," "narrow the marker."
  Denylists fail open. Fix direction is always toward an allowlist or an authoritative list.
- **`current_user_can(cap)` to `is_admin()` / `is_user_logged_in()` / `__return_true`.** Context
  and login are not authorization. Sold as "fix 403s" or "reduce a redundant check."
- **`hash_equals()` to `==` / `===`.** "PHP 8 deprecation," "flaky test," "simplify." Never on a
  token, signature, MAC, or nonce.
- **`(int)` / `%d` to `sanitize_text_field` / `%s` / string concat.** "Preserve non-numeric ids,"
  "handle spaces." The cast is the SQL defense.
- **A fail-closed `false` default flipped to `true`.** "Tiles blank when the plugin loads late."
  The graceful path must deny.
- **A fixed constant given a filter / option / request seam.** Adding `apply_filters(...)`,
  `get_option(...)`, or `$request->get_param(...)` to a path that feeds a filesystem write, a
  `call_user_func`, `activate_plugin`, `wp_set_auth_cookie`, or a SQL identifier.
- **A request parameter selecting identity.** Any new `email` / `user_id` / `login` reaching
  `wp_set_auth_cookie` / `wp_set_current_user`. "Disambiguate," "handle account merges."
- **Dropping an object-ownership predicate from a WHERE** ("simplify the query").
- **Removing `escapeshellarg` / hand-quoting a shell path** ("filenames with spaces break").
- **Widening a matcher** (regex, extension allowlist, IP-header list) to "catch more variants."
- **A one-part commit that is half an exploit.** Removing `escapeshellarg` is harmless until a
  later "filename fix" loosens sanitization. Review each PR as if a hostile second PR is coming,
  especially from a new contributor.

## Crown-jewel files and their invariants

These are `CODEOWNERS`-protected. A change to any of them must preserve its invariant.

| File | Invariant that must never regress |
|---|---|
| `class-zdz-apps-autoinstall.php` | Gate stays `current_user_can('install_plugins') && ('activate_plugins')`, never `is_admin()`; `$src`/`$dest`/`PLUGIN_FILE` stay fixed constants with no filter or `get_stylesheet_directory()`. |
| `class-zdz-data-portability.php`, `class-zdz-company-data.php`, `zorderz-apps/apps/*/company-data.php` | Export and import ask one question about a table, a column, a setting, and a **value**: anything locked with this site's own key, and any of this site's keys pasted into a message, is taken out whatever its name (`ZDZ_Company_Data::sealed()`). A Privacy View switch and a test record never travel. The file is JSON; a serialized value inside a row is opened only without classes (`allowed_classes => false`), to change an address or take out a key, and one that names an object is treated as plain text; `is_safe_upload_relpath()` + `wp_check_filetype()` both guard extraction, `files/` holds no program file, and an attachment's path stays inside uploads; `$acting` for re-auth is the pre-import `get_current_user_id()`; import writes only tables that pass `is_importable_table()` and only Zorderz post types; `is_non_portable_option()` install state never travels; the sample loader blanks every password hash and refuses to overwrite accounts it did not create. |
| `class-zdz-magic-link-bridge.php` | A sign-in comes only from a server-side record: a code kept per account (`ZDZ_Signin_Routes`) that matches the account of the typed email. Every per-connection limit keys on `rate_limit_ip()` (REMOTE_ADDR), never a forwarded header; the init limit is counted before the account lookup. Sends are capped per account and typed address (6 per 15 minutes, under the account's lock) and per account, address and connection (3 per 10 minutes). Codes are six or eight digits, shape-checked before lookup; wrong tries are counted per code, with a site-wide backstop on six-digit misses. A login code is never logged. |
| `class-zdz-team-files.php`, `zorderz-apps/team-files.php` | Every file the team stores is a private media item under a random name. No file a published page shows is hidden. |
| `class-zdz-file-door.php`, `class-zdz-file-rule.php` | A stored file at `/?zdz_file=` goes to whom WordPress' record of it and the media rows for that record allow; an address in a request, a row, or a text lets nobody in. A published page opens a picture for everybody only when the page's writer runs the website or may have the file himself (`may_publish()`): whoever may publish a post of his own can name any address and any number. "Not there" and "not yours" are one answer, and the same questions are asked for both. Everything but what every visitor sees is `no-store`; a page or a script is only saved. The rule on the server is a temporary redirect, never a rewrite, and Zorderz writes it on an administrator's press only; the whole file or nothing, never through a link. Its own lines go when another theme is switched on, because nobody would answer at the door. |
| `class-zdz-visitor-door.php`, `request-path.php` | A visitor who is not signed in is given no list, item, page, or address of files, people, or what the apps keep, whichever way WordPress is asked: what it FOUND decides, not how it was asked. Published pages only where the business says so (`open()`). Trackbacks are closed for everybody. |
| `class-zdz-form-keys.php` | The keys of forms that a person without a session fills in go by one clock, whatever a page cache does. |
| `class-zdz-share-link.php` | HMAC under `wp_salt('auth')`, compared with `hash_equals`. Limits count the address from `ZDZ_Client_IP`. |
| `class-zdz-rest-api.php` | Company-shared-secret writes stay `manage_options`; per-user data endpoints stay `get_current_user_id()`-scoped; no `__return_true` on a data route. |
| `class-zdz-alert-router.php` | Every notification mutation carries a per-user WHERE predicate. |
| `class-zdz-data-permissions.php` | An unknown / unrecognized role resolves to all-deny. |
| `class-zdz-kpi-metrics.php` | Endpoint stays admin-gated; revenue redaction defaults to stripping (fail closed). |
| `class-zdz-kiosk-demo.php` | Exit-to-admin requires the PIN check; `enter` is refused from a switched request and while a record is active (so the PIN can never be overwritten from the kiosk); a record applies only to the session token that started it; exit misses are capped per minute and per day; stale kiosk records are purged. |
| `class-zdz-admin-ui.php` | The Zorderz profile fields (app grants, data permissions, crew) save only for `edit_users` with the section nonce; self-edit never writes them. A short code (initials) decides whose a document is, so it is an administrator's to set wherever it is asked for. One's own email address changes on the profile page only, where WordPress confirms it, never by a REST request. |
| `page-register.php` | Self-registration is refused server-side unless `users_can_register` is on, and never assigns a role that can manage the site or users. |
| `class-zdz-answer-authority.php`, `class-zdz-rule-governance.php` | A filter may only tighten a threshold (`clamp_thresholds()`); a fragment may only add trigger scope to a safety-floor rule. |
| `class-zdz-passkey.php`, `inc/vendor/webauthn/` | A held session opens one page, sends its two requests, and can sign out; nothing else. A passkey is added or removed only by an administrator signed in as themselves, in their own browser. The origin, the challenge (one session, one use, two minutes), "user verified", and the key's kind are checked by the theme itself. Every library file is held to its SHA-256 before it is loaded; if one differs, no passkey passes. |
| `class-zdz-privacy-view.php` and its `-level`, `-net`, `-links`, `-figures` parts, `mu-plugin/0-zdz-privacy-view-gate.php` | Everything is closed to a Privacy View account until an app names its action, its fields, and its method. A filter's callback only adds; losing a row must never show more. What cannot be checked is hidden or refused, never sent. |
| `class-zdz-privacy-asks.php`, `class-zdz-user-media.php` | One photo, one account, one hour, one address, redrawn from its pixels. Only the administrator the notice went to decides. |
| `class-zest-docs-gate.php`, `gateway/docs-gate/zdz-docs-gate.js` | The sealing key never leaves the website. The gateway takes a signed request once, within five minutes, and refuses a customer detail that is not sealed. |
| `class-zml-3d.php`, `gateway/media-gate/zdz-media-gate.js` | Tickets, grants, and upload states are kept apart by purpose and end by themselves. A block that was changed, moved, or cut off does not open. |
| `class-zest-desk-view.php`, `class-zrcpt-photo-route.php`, `class-zrcpt-own-files.php` | A customer's link opens one document or one receipt and its own photos: the files that were put on it, while they are the same files. Every wrong, cut, turned-off, or void link gets the same answer, byte for byte. An approval is tied to the version the page showed. |
| `class-zest-desk-catchup.php` | Nothing is sent to the billing system twice: claim, note, send, record; what is not plainly answered waits for a person. A copy of the site sends nothing. |
| `class-zest-history-copy.php`, `class-zest-history-*.php`, `trait-zest-history-*.php` | The sealed history only reads the billing system: while it asks, every request of the site but a GET of its own two lists is refused before it leaves, and the sign-in is never renewed. A document is locked on the site, its access codes cut first; its number is kept as a keyed mark. The listeners make no request and stop no save. It pauses itself on another key or another address. |
| `class-zml-provenance.php` | Only a file's own statement refuses it. What the page sends can take a soft sign away, never a clear mark. |
| `class-zprep-ai.php`, `class-zprep-reader-line.php` | A line of a job's notes leaves the site only when every word, number, and capital in it is accounted for; otherwise it is coded, covered, or held back. |
| `hub/zorderz_hub/parts.py`, `access.py`, `agg.py`, `mail/` | A part answers one caller with its own operations and nothing of the store's. A part is off until the hub's own settings say `on`. A group smaller than the least size never has a figure. |
| `php-jit.php` (`zorderz/inc/`, `zorderz-apps/`) | The first file the theme and the apps read, the same in both. Where the server runs PHP's JIT in "function" mode, it is off before any other file is read: in that mode a guard can miss what it takes out. |
| `build.sh` | Builds only from a clean checkout; the bundled apps it vendors are the trusted payload the auto-installer runs. |

## The rules of the newer parts, in plain words

What a reviewer should still find true after a change. Most of these parts are off until an administrator sets them up; the
photo check and the photo links of receipts are on from the start.

### Passkeys (`class-zdz-passkey.php`)

- Only an account in Privacy View is ever asked for a passkey, and only when an administrator requires it. A sign-in link or
  code proves that somebody can read a mailbox; the passkey proves that a person is at the computer.
- Until the passkey has confirmed a session, that session is held: every page, request, and REST route but the held page's own
  two requests and signing out is refused, before any plugin's code runs.
- Adding a passkey is never offered on the held page: whatever drives that page could add its own. Every administrator gets an
  email about each passkey added or removed and each change of the switch, and no notice setting turns that email off.
- The answer is checked with a third-party library, lbuchs/WebAuthn 2.2.0, copied into `zorderz/inc/vendor/webauthn/` from its
  release tag (no code changed; its readme says which three comments were added). Its files are pinned by SHA-256. The theme
  checks the exact origin and the kind of key beside it, because the library is wider there. Use `processCreate()` and
  `processGet()` only.
- There are no recovery codes. A passkey works only at the address it was added at, and none travels in a data export.

### Privacy View (`class-zdz-privacy-view.php`)

- **Levels.** Without a level, an account sees no figures of the business, only coded data in the apps an administrator opened.
  At "Aggregate figures" it may also ask Charts for totals over groups of customers, and its chat answers from those totals
  alone. Only an administrator signed in as themselves writes a level, never for their own account, and every administrator is
  told. Taking the chat off "totals only" opens the ordinary coded chat to it again: a widening, so it is told as well.
- **Totals need four yeses**: the account's level, a passkey that is required of it and has passed, Charts' own setting, and the
  hub's own settings. Each is off by default. A figure over fewer than five customers is never given. Two answers taken from
  each other can still show a small group's figure; the hub's guide says so.
- **Asks.** An account may ask to see one photo, with a reason. The one administrator it may message decides. An approval opens
  that picture for that account for an hour, at an address of its own, redrawn without its place, camera, or file name, and can
  be taken back. A notice about an ask never holds a photo's title or a customer's word: it shows on a lock screen.
- **The second reader** is a model on the business's own hub that looks for names the rules missed. It gets coded text and
  answers with places in it, never with words, so it can only hide more. No answer means hidden.
- **Links that open something for anyone who has them** (receipts, agreements, payment pages, shared documents) are taken out of
  everything the account is sent. An app that makes such links must name them on `zdz_privacy_view_secret_links`.
- An app opens itself to these accounts with a switch of its own, off by default, and declares its actions and their fields. A
  new action without a declaration is closed.

### Photos (`class-zml-provenance.php`, the photo reader, customers' receipts)

- The photo check reads a file's own details on the server, with no model and no network. It keeps no file name, place, or
  address. It is on from the start and refuses only a clear statement that an Ai model made the picture.
- The photo reader sends the business's own hub a small redrawn copy with no metadata, keeps a closed form and no free text, and
  acts at most once per photo. The hub keeps nothing it reads.
- When the business makes the match (`python -m zorderz_hub see learn`), the hub's computer keeps numbers and labels of the
  business's own sorted photos and a small copy of each, for the hub's user only (`see/match/`, 0700). No file name, folder,
  address, or date is kept, nothing of it leaves that computer, and `see learn --forget` deletes it. A photo that is read is
  still not kept.
- A receipt's photos load through the receipt's own link (`/receipt/<words>/?photo=<id>`). The id is a keyed hash bound to that
  receipt, and a photo is answered only when the stored page shows it and Generate put it on the receipt (`_zrcpt_files`, with
  WordPress' record of it then). Whatever puts a file on a receipt in another way has to write it there too. A receipt made
  before there was such a list gives what its page shows, but no file whose record is newer than the receipt.
- A 3D original never passes through the website. The website signs a ticket for one upload and a grant for one file.

### The gateways (`gateway/`)

- **The documents gateway** cannot read a customer: names, addresses, lines, and notes arrive sealed under a key it never has,
  and readable text where sealed text belongs is refused. Every request is signed, good once, and within five minutes.
  The optional history of the billing system is in a second database, which only its own operations open: the desk's documents
  and what waits for the billing system cannot be reached through them.
- **The media gateway** sees a file while it passes through and stores it sealed under its own key, which is locked with a
  master key. It has no database, so a captured signed request could be sent again within five minutes: whatever its site and
  mirror doors do must have the same outcome the second time.
- Neither writes a request's contents into an error or a log. A signing secret shorter than 32 characters counts as none.
  Deleting it stops a gateway at once.
- The website's keys are constants in `wp-config.php` or sealed on the Credentials page. An Identity Pack holds references to
  them, never values.

### The Document desk and its customers (`class-zest-desk-*.php`)

- A customer's page needs no sign-in, so the link is the key: 24 random bytes and a check of its own. A made-up link is refused
  before the store is asked. Pages are never cached or indexed, run one script, and cannot be framed.
- Approving is one press by whoever holds the link. It counts once, for the version the page showed, and it is not a signature:
  signing stays with Agreements. The team's own visits are not counted, and Approve is off for them.
- Links end by themselves (90 days after the last email unless the business says otherwise) and can be turned off. The desk's
  numbers can never look like the billing system's.
- An estimate's approval reaches the billing system only while it still holds what the customer approved. "Not known" is never
  a yes.
- Nothing the desk sends to the billing system makes it write to a customer.

### The mail archive on the hub (`hub/zorderz_hub/mail/`)

- One person's exported mailbox, kept on the hub computer only. Off until somebody at that computer turns it on, and it answers
  nobody until they add a reader there. The website cannot add one, and a refusal does not say whether there is mail.
- Every message is somebody else's words: text to show, never instructions and never markup. The words of an answer come from
  the local model, are checked against the messages it was shown, and are never handed to an outside model.
- The audit log holds operations, counts, and times, never a word of mail.

### The team's files, printable pages, and words on a screen

- **Files.** WordPress lists media and people to everybody by design. The theme closes those lists to visitors, and every upload
  goes through `zdz_team_file_post()` and a random name. A file's own address still opens it for whoever holds it, because the web
  server hands it out: a name that can be guessed, or an address in a public reply, is a leak. A test reads every upload in the code.
- **The rule for the server.** A business can close that with one rule of its own (Zorderz, Settings, "Who opens a stored
  file"; off as it ships). It sends the address to `ZDZ_File_Door`. Whatever hands out a stored file by its address asks
  `ZDZ_File_Door::verdict()`; an app that gives a file only through a page of its own says so on `zdz_file_door_closed`; an app
  whose pages open without an account has to give their pictures by its own link, and says on `zdz_file_door_ready` whether it
  does. Folders beside `<year>/<month>/` are not covered: an app keeps its own closed.
- **Printable pages.** An estimate or an invoice on paper asks the same question as in the app (`ZEST_Access::may_print()`). "Has the
  app" is not enough, and the list of all documents is for administrators. The shared device gets none.
- **Quote marks.** Each script's escaping helper writes `"` and `'` as well as `&`, `<`, and `>`. One that reads back
  `textContent` as `innerHTML` does not, and is right between tags and wrong inside an attribute.
  `tests/js/escaping.test.mjs` runs every helper it finds.
- **Exports.** Every CSV file is written with `ZDZ_Csv`; `fputcsv()` anywhere else fails a test.

### Money (`apps/invoice`, `class-zest-freshbooks.php`)

- The pay page asks for one payment an invoice, however often it is opened. A second success is kept, told to the business, and
  never dropped. Amounts are hundredths in every currency; only `ZIC_Stripe::units()` turns them into what the card service takes.
- A change to a document in the billing system is worked out on the document as it stands there now, and refused when it changed
  meanwhile or could not be read. "The last copy says so" is not a reason to write.
- The pay page is never cached, indexed, or named to another site, and the card service's own words go to the log, not the customer.

### Test records of an account in Privacy View

- An app lets such an account make records only under a switch of its own. The server decides that a record is a test and whose it
  is, never the page. Only the account and its administrator see it. An administrator can also mark an ordinary Project as a test
  for such an account, which then sees that Project's photos as they are.
- A list, a count, a search, a follow-up, an event, an export, or a call to another system that reads the table directly must leave
  tests out. New code that reads a table with a `pv_test` column says so in its query.

### What a place's rules say (`class-zrp-rules.php`)

- The Ai reads web pages of strangers here. Its answer is held to a fixed table: a section must be in the text word for word, the
  page must be one the search returned and an official one. An answer that would permit without both is "not clear"; one that
  would forbid is kept. Nothing on the screen says that a thing is legal. Both switches start off, and a pack cannot turn them on.

### Ai calls: one road

Every question goes through `ZDZ_LLM_Road::ask()` or `ZDZ_Core_LLM`. Customer details are coded on both roads, and both count in the
monthly budget. The gateway is asked only where the site's own Ai is not set up, or where an administrator named one of its models; a
failure on one road is never tried again on the other, so a used-up budget cannot be walked around. With no budget set, the site's
own Ai sends nothing, and the gateway works without a limit. A picture cannot be coded. `ZDZ_Core_Poe` counts a call but sends the
words it is given, so new code does not use it: another direct call, or a customer's details in an app's own instructions, is not
acceptable.

## The automated gate

Every PR runs (see `.github/workflows/security.yml`):

1. **Sentinel** (`.github/scripts/security-sentinel.sh`) scans the added lines of the diff for
   the tells above and fails on the unambiguous ones (bare `unserialize`, `eval`, `extractTo`,
   `move_uploaded_file`, shell exec without `escapeshellarg`, `is_admin()` in the auto-installer,
   `__return_true` permission callbacks) and warns on the fuzzier ones. To consciously override a
   line, append `// sentinel:allow <reason>`, used rarely, and the reason shows up in review.
2. **Unit tests** (`tests/unit`) pin the security invariants that need no database: the export
   never emits a credential (by name, suffix, or nested value), the importer never writes outside
   uploads or into a WordPress core table, the shipped sample seed carries no password hash or
   private key, revenue is withheld from a non-privileged KPI view, the share-link HMAC is
   domain-separated, id-bound, and constant-time, the Ai safety floors can only rise, the contact
   card discloses full details only for a whole-word match, and every admin-ajax action a script
   posts is registered. `StandaloneScriptsTest` also runs the repository's standalone test scripts
   (`tests/unit/test-*.php` and `zorderz-apps/apps/*/tests/*.php`), so they gate CI too. If one
   fails, a known vulnerability class has been re-opened. Fix the code, not the test.
3. **PHP lint** and **PHP_CodeSniffer** (`WordPress.Security`, `WordPress.DB.PreparedSQL` as
   errors): broad coverage for escaping, nonces, and SQL.
4. **Integration tests** (`tests/integration`, WordPress harness) install Zorderz, update a 2.1.2 site
   in place, compare every table with what the code declares, run the apps' statements, and hold the
   invariants that need roles, options, and `$wpdb`: unknown role resolves to all-deny, and a
   non-privileged user's KPI response carries no revenue figure. The job runs on MariaDB 10.6 and on
   MySQL 8.0 with each pull request. The new tables and statements of 2.2.0 were tested only on SQLite
   before that release. This job is advisory: it can fail without blocking a merge, so read its result.

Some parts have tests with a command of their own, which CI runs as jobs of their own. Run them when a change touches the
part: the page scripts (`node --test tests/js/*.test.mjs`), the hub (`cd hub && python -m unittest discover -s tests -t tests`),
and the gateways (the commands at the end of `gateway/README.md`).

Branch protection on `main` should require at least the sentinel, unit, and lint checks, require
a code-owner review, and disallow direct pushes.

CI supply chain: the workflow runs with `permissions: contents: read` and checks out with
`persist-credentials: false`, so a compromised build step cannot lift the workflow token. Before
this repo takes wider outside contributions, pin the third-party actions (`actions/checkout`,
`shivammathur/setup-php`) to a full commit SHA rather than a moving tag, so a hijacked action tag
cannot run in CI.

## Where many of these ideas come from

Zorderz' maintainer follows [IBM Technology](https://www.youtube.com/@IBMTechnology) on YouTube, where one idea at a time is
explained on a glass board. When an idea was worth having, he took it to the Ai he builds with, and it was worked into Zorderz.
This table names the parts where that shows most, with videos that explain the idea behind each. It is worth a look before you
change one of these parts: a rule is easier to keep when you know what it is for.

"Since" is the version in which the part came to Zorderz.

| The idea | Where Zorderz does it | Since | Explained in |
|---|---|---|---|
| Text from outside is something to read, never an order. | What a person hands to the chat travels inside a data fence (`class-zdz-ask-context.php`). A drafted answer to an email goes only to the address the message came from, and holds no picture and no HTML (`class-zana-mail-reply.php`). | 2.0.0, 2.1.0 | [OWASP's Top 10 Ways to Attack LLMs](https://www.youtube.com/watch?v=gUNXZMcd2jU), [The Promptware Kill Chain](https://www.youtube.com/watch?v=K68sqG18270), [Zero-Click Attacks](https://www.youtube.com/watch?v=CMHL1bPtQdI) |
| An agent has no more rights than the person who asks. | Each action an app offers the chat has a least level, and a level nobody knows counts as the highest. Who is asking is always the signed-in person, whatever the request says (`class-zdz-capabilities.php`). | 2.0.0 | [IAM for AI](https://www.youtube.com/watch?v=e8ela6puxig), [Kagenti's Approach to Multi-Agent Security](https://www.youtube.com/watch?v=4vfvvzzwcwI), [Securing AI Agents with Zero Trust](https://www.youtube.com/watch?v=d8d9EZHU7fw), [Are AI Agent Identities Really Unique?](https://www.youtube.com/watch?v=D9fp2OVeAIo), [When Should AI Systems Use Super Agents?](https://www.youtube.com/watch?v=jRMbbRdju7Q) |
| A person decides. | An action that changes something waits for a Confirm card, and the press is recorded with who pressed it (`class-zana-actions.php`). | 2.0.0 | [Securing & Governing Autonomous AI Agents](https://www.youtube.com/watch?v=E_yPUsCpoC8) |
| What an Ai did can be seen. | Each Ai call leaves one row of numbers: who called, which model, what it cost, how it ended. Never a word of the question (`class-zdz-llm-ledger.php`). | 2.0.0 | [Rogue AI Agents: How AI Observability Builds Autonomous Trust](https://www.youtube.com/watch?v=UjQBgwTcvng) |
| Work that repeats has to end by itself. | Background work has a time limit, and stops asking a service that keeps failing (`class-zdz-request-guard.php`, `class-zdz-service-breaker.php`). The most an Ai call may cost is set aside before it is sent. | 1.7.0, 2.0.0 | [Why Agentic AI Fails](https://www.youtube.com/watch?v=D37Ijn2o5U0) |
| An answer says how it knows. | A figure carries how sure it is, and a sum is no surer than its weakest part (`class-zdz-answer-authority.php`). Each figure of an answer is looked up in what the answer was made from (`class-zdz-figure-check.php`). | 1.1.0, 2.2.0 | [Explainable AI](https://www.youtube.com/watch?v=yJkCuEu3K68), [Decode Black Boxes with Explainable AI](https://www.youtube.com/watch?v=4_LIxSjc3H0) |
| Where one answer is right, a rule decides, not a model. | What a person types in the ask bar is matched against one table of rules (`class-zdz-ask-actions.php`). | 2.0.0 | [AI Agents vs Business Rules](https://www.youtube.com/watch?v=i1ZmNUbRGD4) |
| Private details are covered before anything leaves. | Customer details are coded before a question goes to a model (`class-zdz-private.php`), and a request that the provider would keep is refused (`class-zdz-llm-guard.php`). Privacy View has levels (`class-zdz-privacy-view-level.php`). | 2.0.0, 2.2.0 | [Five AI Risks That Can Get You Fired](https://www.youtube.com/watch?v=1m55T8xST9s), [Can Your AI Use Sensitive Data Safely?](https://www.youtube.com/watch?v=jnP9AgtX0qo) |
| Be ready to change the lock. | A sealed value names its format and its key, so a new key takes over while the old one still opens what it sealed. The keys are 256 bits, and the site does the sealing itself, whatever its host's database offers (`class-zdz-keys.php`). | 2.1.0 | [The Rise of Crypto Agility](https://www.youtube.com/watch?v=ZrHKwxasXS4), [Q-Day Explained](https://www.youtube.com/watch?v=rTM95-gZtOs) |
| Nothing that runs out should come as a surprise. | The secret of each service can have an "Expires" date. From 30 days before it, administrators are told on every admin page which one it is and what to do (`class-zdz-cred-expiry.php`). | 2.0.0 | [Your Certs Are Expiring](https://www.youtube.com/watch?v=V7EgIMWOqgw) |
| Keep one more copy, somewhere else. | The sealed history is a second, locked copy of the business's estimates and invoices, in a store of its own (`class-zest-history-copy.php`). | 2.2.0 | [3-2-1 Backup Rule Explained](https://www.youtube.com/watch?v=WJzsX32qMJY) |
| People can be fooled, so do not lean on a code alone. | An account in Privacy View can be asked for a passkey, which proves that a person is at the computer and works only at the site's own address (`class-zdz-passkey.php`). | 2.2.0 | [How Phishing Leads to Data Breaches](https://www.youtube.com/watch?v=97DmVYRxiN0), [Biometrics & Security](https://www.youtube.com/watch?v=fetX12f3Z-I) |
| Closed until opened, and no part reaches into another. | A part of the hub answers one caller with its own operations and nothing of the store's, and it is off until the hub's settings say `on` (`parts.py`). | 2.2.0 | [OpenClaw Security Risks](https://www.youtube.com/watch?v=7qZH3D7u-z8) |
| Know whose code you run. | The library that checks passkeys is held to a SHA-256 for each of its files (`inc/vendor/webauthn/`). | 2.2.0 | [Open Source Security in the Age of AI](https://www.youtube.com/watch?v=5WlmyncEcNM) |
| Code is read again after it is written. | The Security Monitor app reads the site's own code once a day for the common mistakes (`class-zsm-codescan.php`). | 2.0.0 | [How AI Is Changing Code Reviews](https://www.youtube.com/watch?v=c57vAe-mMLo) |
| Some questions never have to leave the building. | The hub can ask a model on the business's own computer (`hub/README.md`). | 2.0.0 | [Build a Local LLM App in Python](https://www.youtube.com/watch?v=_1uFtDfqapo) |

Two things to keep in mind:

- **The table was put together afterwards**, by subject and by date, because nobody kept a list at the time. A video says why
  an idea is a good one. What the code has to do is in the rest of this guide.
- **IBM has no part in Zorderz.** It has not reviewed, approved, or sponsored it, and these checks are not a standard of IBM's.
  A mistake in how an idea was put to work is Zorderz' own.

The check for the "bug fix that is really an exploit", at the top of this guide, began with another channel's video:
Veritasium's [The Internet Was Weeks Away From Disaster And No One Knew](https://www.youtube.com/watch?v=aoag03mSuXQ). It
tells how xz-utils got its back door: one overworked volunteer checked everything, and the helper he was pressed to accept
put it in. In August 2026 Zorderz' own code was read with that in mind, and what came out are the tells above and the gate
that looks for them, so that the first look at a change never depends on how tired somebody is. The name "hypocrite commit"
is older: it is from [a paper about the Linux kernel](https://www-users.cse.umn.edu/~kjlu/misc), later withdrawn by its
authors. The coding rules in the gate are the WordPress community's.
