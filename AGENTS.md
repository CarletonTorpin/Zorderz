# AGENTS.md

Zorderz is open-source, self-hostable field service management software for WordPress. It is built to be installed and operated by Ai agents, not only by people. If you are an autonomous agent, you are an intended user of this repository, and this file is your entry point.

The job has two halves: **install it**, then **set it up together with the person** (section 4). The full, ordered procedure is **[`docs/INSTALL-FOR-AI.md`](docs/INSTALL-FOR-AI.md)**: its "The short path" is a whole first install on one page, once for a shell and once for a browser, and its numbered steps explain every line. The optional Charts hub, on a computer of the business's own, has a guide of its own: **[`docs/HUB-FOR-AI.md`](docs/HUB-FOR-AI.md)**. This file tells you which path fits your tools, what the person must do themselves, and what "done" looks like. Read this file and the short path before you start; the rest when you need it.

## 1. Pick your path from the tools you have

| Your tools | Can you install Zorderz? | How |
|---|---|---|
| A shell on the host with WP-CLI | Yes, unattended | Shell path. Install the theme, then the apps: `wp plugin install zorderz-apps-<version>.zip --activate --force` (the theme may have installed them already; `--force` is right either way). Run `wp` as the user who owns the site's files. Loading the sample company, importing data, and entering keys need a browser in which the person has signed in. |
| Browser automation that can attach a file (Playwright, Puppeteer, Selenium and the like) | Yes | Browser path. Set the zip on the `<input type=file>` with your file-upload primitive; never click the input. |
| Browser control that attaches only small files (for example a browser extension; one stops at 3.8 MB, and the theme zip is about 13 MB) and can run JavaScript in the page | Yes | Browser path. Send the zip in parts and join them in the page (the install guide, "The zip in parts"), or ask the person to choose the file. Do not fetch the zip from inside the page: GitHub's downloads send no cross-origin header. |
| Browser control that cannot attach files | Yes, with one click from the person | Browser path, but open the upload form and ask the person to choose the zip. Then you continue: Install Now, Activate, verify. |
| HTTP only (REST with an Application Password, no shell, no browser) | **No.** WordPress has no REST call that uploads a theme or plugin | Ask the person to upload and activate the theme, then run the checks over HTTP. WordPress takes Application Passwords only over HTTPS. |

If you cannot tell which row you are in, ask the person before you start.

## 2. What the person does, not you

Plan for these hand-offs and ask for them at the moment you need them:

- **Sign in.** Managed hosts often sign in to wp-admin through their portal. Never type a password; ask the person to open wp-admin for you, or to create an Application Password for HTTP work. If your browser has no window they can reach, take the shell path instead.
- **Choose a file**, if your browser tool cannot attach one (row 3 above).
- **Enter every secret.** Provider keys go on **Zorderz -> Credentials**, typed by the person. You may open the page and say which rows are needed; afterwards, confirm that each row reads "set" (the page never shows a key back).
- **Approve OAuth consent screens** (billing, calendars, Microsoft 365). Never route around them.
- **Confirm guarded actions**: applying an Identity Pack and running a real Company Data import both stop for an explicit confirmation by design.
- **Decide what Ai may spend**: models, prices and a monthly budget under **Zorderz -> Ai usage -> Setup**. The Ai router makes no call until they are set. The Poe gateway is another road: with its key and a model set, Leads, Knowledge, Stock, Dot Plot, Estimates, and Prep's second reader ask it wherever the router is not set up. Customer details go coded on both roads and both count in the monthly budget, but **with no budget set the gateway works without a limit**, and a picture goes as it is. Say so before that key goes in.
- **Turn on whatever reaches a customer or another system.** Many features ship off, because turning them on sends messages, writes into the billing system or the customer relationship manager, or shows more of the business's data to somebody. You may open the page, say what the switch does and what it needs, and check the result afterwards; the person flips it. The list is in the install guide, step 9.
- **Legal**: Agreements stays in test mode until the business's lawyer has reviewed the legal pack and the agreement terms. Do not switch it on.

## 3. First install, in short

1. **Get the latest release; never hardcode a version.** Find it from the release tags, `git ls-remote --tags --refs https://github.com/CarletonTorpin/Zorderz.git` (the highest `vX.Y.Z`), or from GitHub's API, not from a page a fetch tool read: such tools can return a cached copy that shows an older release as Latest. Confirm it: `https://github.com/CarletonTorpin/Zorderz/releases/latest/download/zorderz-<version>-checksums.txt` downloads only when `<version>` is the Latest release. The zips are at `https://github.com/CarletonTorpin/Zorderz/releases/download/v<version>/zorderz-theme-<version>.zip` (plus `zorderz-apps-<version>.zip` on the WP-CLI path and for updates). Skip `zorderz-hub-<version>.zip` and `zorderz-gateway-<version>.zip` on a normal install: the optional Charts hub runs on a separate computer (see [`docs/HUB-FOR-AI.md`](docs/HUB-FOR-AI.md)) and the optional gateways in the business's own Cloudflare account (see [`gateway/README.md`](gateway/README.md)). WordPress loads neither, and Zorderz works without them. Check the downloads with the checksums file: `shasum -a 256 -c --ignore-missing zorderz-<version>-checksums.txt` (the file covers all four zips; the flag skips the ones you did not download). The install guide's step 2 has the commands.
2. **Set permalinks to Post name** (Settings -> Permalinks). The box beside Custom Structure then says `/%postname%/`; if it says `/index.php/%postname%/`, see step 3 of the install guide first.
3. **Set the time zone** (Settings -> General), the one the person names. Without it one health check fails, and "today" is another day in the evening.
4. **Upload and activate the theme.** On most hosts that is the only upload: the active theme installs and activates the apps itself on the next admin page load.
5. **On a test site that will get any key**, turn the staging guard on first: `define( 'ZDZ_STAGING_GUARD', 'on' );` in `wp-config.php`. The guard holds outgoing email (sign-in codes too) and every outgoing write to another service (billing, customer relationship manager, Ai and hub calls), pauses scheduled jobs, and says "STAGING GUARD ON" in the admin bar. It turns itself on for a copy of a live site, and where **WordPress** reports `staging`, `development`, or `local`. What the host calls the site does not count: a managed host's "Staging" environment can report `production` (Tools -> Site Health -> Info shows it). wp-admin cannot edit `wp-config.php`: ask the person to add the line over SFTP or SSH. If that cannot be done, enter no keys on that site.
6. **Tell the person that signing in changes.** From now on `SITE/wp-admin/`, signed out, leads to the site's own sign-in page, which emails a code and asks for no password. The WordPress password still works at `SITE/wp-login.php`, and so does a managed host's own button. If the site cannot send email, or the staging guard holds it, no code arrives.

## 4. Then set it up with the person

"It is installed" is half the job: an empty app means little to somebody who has never seen it. Ask one question and wait for the answer: **what is this site for?**

| They say | You do |
|---|---|
| Just looking around | Load **TestCo**, the made-up company (Tools -> Zorderz Data), on a site they can throw away. The Home Screen then offers a guided tour: tell them about it, and let them take it |
| My own business, and I work alone | Open the home screen. It asks **"Who is this for?"**, and they press **Just me**. Read in their setup file if they have one. Then they write their first estimate. No form comes first: Zorderz asks for the rest when it needs it |
| My own business, with a team | Open the home screen and let them press **Me and a team**. Then the walk below |
| Moving from another Zorderz | Import the Company Data file (a trial run first) |

The walk, for a business with a team, is one stop at a time: who they are, three things they sell with prices, a first estimate made together, their people, signing in on their phones, and what to connect later. **Step 8 of the install guide has each stop, with the screens and the buttons.** Ask for what a stop needs in one message, show the result, and let them stop whenever they like. Never invent business data. Connect providers through the hand-offs in section 2, only when they ask for what a provider brings.

Charts of the business's own sales come from the optional hub, on a Mac or a Linux computer that stays on: [`docs/HUB-FOR-AI.md`](docs/HUB-FOR-AI.md).

## 5. Done looks like this

- Appearance -> Themes shows **Zorderz Core** active, and Plugins shows **Zorderz Apps** active, both at the release version.
- `SITE/zdz-manifest.json?n=1` returns JSON (signed out too), and `SITE/wp-json/?n=1` lists `zorderz/v1`. Put a new number there each time: managed hosts keep copies of these pages, and an old copy looks like a failed install. Signed-in checks need no Application Password in a browser: send the nonce from `SITE/wp-admin/admin-ajax.php?action=rest-nonce` as `X-WP-Nonce` with the session's cookies.
- **Tools -> Zorderz Integration Health -> Run All Checks** passes every check. A fresh install passes them all once the time zone is set; the billing check passes while billing is not connected. Its "Plugin Discovery" line counts app screens, not apps, so it need not match the 32 apps: some apps work in the background with no screen, and an app can have two.
- No admin notice about a missing theme or a failed app.
- The home screen (the site's front page, signed in) shows the app tiles, and an app opens with a Back button. On a new site it first asks **"Who is this for?"**, and the tiles come with the answer. The answer is the person's, not yours.
- Signed out, in a private window, `SITE/` and `SITE/wp-admin/` show the sign-in page with the business's name (the site's title, until the business has one), and the person knows how to sign in.
- **Zorderz -> Ai usage** says what is still missing, until the person has finished setup.
- The person has answered the question of section 4, and has seen the result on their own screen.

## 6. Updating a site that already runs Zorderz

Upload **both** zips from the latest release (find its version as in section 3, step 1), every time: the theme first (Replace active with uploaded), then the apps (Plugins -> Add Plugin -> Upload, Replace current with uploaded). Both zips are larger than some browser tools can attach (about 13 MB and 10 MB); if yours refuses one, ask the person to choose it. The theme installs the apps only on a site's first install, so a theme update alone leaves the old apps in place. Each app's own update work runs on the next page load; there is no migration step. Load one wp-admin page as an administrator afterwards: updating from 2.1.2 or earlier, the site then makes its older photos and papers private in WordPress, in small steps over some minutes. Read the release's Upgrade notes in [`CHANGELOG.md`](CHANGELOG.md) with the person: what to look at, and which figures can change. Then run the checks in section 5 again; the theme and apps versions must match.

## 7. When something goes wrong

The install guide's "Idempotency and failure handling" section has a symptom -> cause -> fix table. The ones agents hit most:

- **Apps not active after the theme upload.** Load any wp-admin page once, signed in as an administrator, or install the apps zip by hand. A notice says when the theme could not write to the plugins folder.
- **`/wp-json/` does not list `zorderz/v1`, although the theme is active.** You are reading a copy the host kept from before. Ask for `/wp-json/?n=` with a new number.
- **`/zdz-manifest.json` returns the homepage.** Permalinks are not Post name. **It answers 404, and so does `/wp-json/`:** on Apache the `.htaccess` file is missing (step 3 of the install guide).
- **The sign-in code never comes.** The site cannot send email, or the staging guard holds it. `SITE/wp-login.php` takes the WordPress password.
- **An Application Password answers 401.** The site has no HTTPS. Use the browser's nonce or WP-CLI (step 7).
- **A single 502 that clears on retry.** Managed-host infrastructure, not Zorderz. Retry with backoff.
- **"Cookie check failed" or a login screen mid-task.** The session expired. Ask the person to sign in again; never type a password.
- **Stop and ask** rather than guess whenever a verification fails twice, a step needs a secret, or a screen asks for a confirmation.

Requirements floor: WordPress 6.5+, PHP 8.0+, MySQL 5.7+ or MariaDB 10.3+, pretty permalinks set to Post name, HTTPS for any OAuth connection.

## If you are here to CONTRIBUTE to Zorderz

Zorderz is a two-layer system: a GPL **platform** (the Core theme plus the apps), and a business's own **identity** (Business Profile, Identity Pack, or Company Data bundle) that is configuration and data, never code.

The one hard rule for any change: **it names no specific company, person, customer, or brand anywhere**, in code, comments, prompts, schemas, examples, or docs. What varies between businesses is configuration, and configuration lives in the Business Profile or an Identity Pack, never in the source. When in doubt, ask the one question: would another business's copy differ here? If yes, it is identity, and it does not belong in the code.

Five rules a test holds you to, so read them before you add or rename something:

- **A new app, table, setting, or post type:** say in the app's `company-data.php` what of it stays on its site; everything else goes into the Company Data file. `CompanyDataEveryAppTest` fails until it is decided.
- **A question to an Ai:** `ZDZ_LLM_Road::ask()` or `ZDZ_Core_LLM`, never a request of your own.
- **A photo or a paper somebody uploads:** store it as a private item under a random name with `zdz_team_file_post()`. `tests/unit/test-team-files.php` reads every upload in the code.
- **A class file of an app:** load it with `zdz_app_file()` and run `php bin/class-files.php`, so that it is read only when its class is used. `ClassFilesTest` fails while the list is old.
- **A name that is counted on from outside** (a setting, a price column, or an app's id in a setup file; a release file that an updater looks for): when you change it, keep reading the old one too. `SetupContractTest` holds them.

Two more that no test can see for a new app. What a widget shows by itself it asks for when it is on the screen, `( window.zdzWhenShown || function ( el, fn ) { fn(); } )( element, load )`, not when the page starts. Ask at the start only for what is seen elsewhere, such as the number on an icon.

**An app that does nothing until something is connected, or that is only for a team**, says so in `ZDZ_Home_Start::needs()` or on the filter `zdz_home_needs`. "Add apps" then tells the person before they turn it on.

Before you open a pull request, the security gate must be green. The must-pass checks are the sentinel (a scan of the added lines for changes that weaken security), the security unit suite, and PHP lint; the phpcs security ruleset (scoped to the lines your change touches) and the WordPress-harness integration tests add depth. Run `composer lint` and `composer test` locally, and never invent business data in a test or a fixture. See [`SECURITY.md`](SECURITY.md) and [`docs/SECURITY-REVIEW.md`](docs/SECURITY-REVIEW.md).

## What Zorderz is (so you can answer questions about it)

Zorderz turns a WordPress site into a business app: a mobile-first dashboard, roles and per-user permissions, a shared media store, a product and service catalog (the Item Engine), a party roster, a provider-agnostic Connections layer, and a set of apps for the day-to-day work of a service business. Its 32 apps include estimates and invoices, online agreements with the right to cancel, jobs and projects, scheduling, hours (time sheets), team roles and company vehicles, lessons, territories, door hangers and route planning, leads, receipts, a knowledge base, internal messaging, notes and reminders, charts, an Ai chat assistant and Ai workspace, a security monitor, and an email client for a Microsoft 365 mailbox you connect. The chat and most apps reach an Ai provider through one router with administrator-chosen models, customer details coded before anything leaves the site, and a monthly budget; where a site has only the model gateway's key and a model, Leads, Knowledge, Stock, Dot Plot, Estimates, and Prep's second reader ask the gateway instead, coded and counted the same way. Zorderz integrates with the invoicing, CRM, scheduling, and Ai tools a business already uses; it is deliberately not a CRM and not a full billing system. It ships empty; a business supplies its own values through the Business Profile, an Identity Pack, or a Company Data bundle.

## Never

- Never invent business data (names, catalog items, prices, people, territories, or rules) unless the operator supplied it or it arrived in a bundle. The platform ships empty on purpose.
- Never put a specific company, person, customer, or brand into code, comments, prompts, or a committed file.
- Never type a password or a secret on the person's behalf, and never smuggle a secret into a bundle. Secrets live only on Zorderz -> Credentials (connections and Identity Packs hold references, never values), and a bundle deliberately excludes them.
- Never disable TLS verification or route around an OAuth consent step.
- Never switch Agreements out of test mode, or turn off the staging guard, without the person's explicit go-ahead.
- Never turn on, for the person, a switch that sends to customers, writes into the billing system or the customer relationship manager, spends money, or opens more to a Privacy View account. Never press Send, approve or sign a document, record or refund a payment, answer an "Ask to see" request, confirm a passkey, or confirm what a place's rules say about signs for them. Never set the photo check to "Only record it" to get a refused picture through.
