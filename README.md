# Zorderz

**Open-source, self-hostable field service management software for WordPress.**

Connect the invoicing, CRM, scheduling and Ai your business already uses into one app your team will actually open, running on your own WordPress site, on your own domain, under a license nobody can revoke.

Zorderz is a field service management platform: a mobile-first dashboard, roles and permissions, a shared media store, a product/service catalog, and a set of apps for the day-to-day work of a service business. It ships as two WordPress artifacts, a theme and a plugin, and it starts empty: a business supplies its own identity, people, catalog and rules, through an admin screen or by applying a portable configuration file.

---

## Quick start

The fastest path from a blank WordPress site to a working Zorderz:

1. **Set permalinks and the time zone.** Settings → Permalinks → Post name → Save Changes, then Settings → General → Timezone, a city in your zone. (An import sets both for you, but doing it first avoids a confusing "it's not working" that isn't actually a bug.)
2. **Upload the theme.** Download `zorderz-theme-<version>.zip` from the [latest release](https://github.com/CarletonTorpin/Zorderz/releases/latest). Then Appearance → Themes → Add Theme → Upload Theme → the zip → Install Now → **Activate**. That is the only upload you need: the theme installs and activates the apps for you. (If your host blocks the theme from writing to the plugins folder, a notice tells you to upload `zorderz-apps-<version>.zip`, from the same release, under Plugins → Add Plugin; everything else is the same.) From now on you and your team sign in with an email address and a code. Your WordPress password still works at `/wp-login.php`, which helps if the site can't send email yet.
3. **Get your data in, one of three ways.**
   - *Have a Company Data bundle?* **Tools → Zorderz Data**, and import it. A whole business (catalog, roster, estimates, orders, chats, knowledge base, media, even the site title and timezone) lands ready to use, and you stay logged in through it. Do the trial run first: it writes nothing and shows what would come in.
   - *Starting fresh?* Open your site and answer **"Who is this for?"** If you work alone, press **Just me** and write your first estimate; the app asks for the rest when it needs it. With a team, press **Me and a team**, then name the business under **Zorderz → Business Profile** and fill your catalog under **Item Engine**. Nothing is seeded; you add what is yours.
   - *Just looking?* **Tools → Zorderz Data → Load the sample company** brings in a made-up company (its price list, estimates, invoices, team, and messages), and the Home Screen then offers a **guided tour**: a click-through of the app and one test job, from the estimate to the invoice. Load it on a site for trying Zorderz out, not on the one you will run your business on. Everyone else on the team gets a tour of their own on any site: the apps their role uses and what each one lets them do.
4. **Reconnect your keys.** In wp-admin, open **Zorderz → Credentials**. Connection secrets (Ai, billing, CRM, calendar) are never carried in a bundle, by design, so re-enter them here, and the agreements key under Settings → Agreements; the chat stays off until **Zorderz → Ai usage → Setup** has models, prices and a budget; the dashboard's **Settings → App Authorizations** card shows what is connected. Then the Ai and billing-backed apps light up.

That is the whole thing. The sections below explain what each piece is; [`docs/INSTALL-FOR-AI.md`](docs/INSTALL-FOR-AI.md) is the same procedure written for an autonomous agent.

---

## Integrate, don't replace

Most business software wants to *be* your invoicing, your CRM, your calendar. Zorderz does the opposite. It assumes you already pay for tools that do those jobs well, and its purpose is to put them behind one interface your team actually uses, on infrastructure you own.

- **It connects to what you already run.** Point Zorderz at your billing, CRM, scheduling and Ai providers through one Connections layer; register a provider once and the apps read and write through it. Zorderz is deliberately *not* a full CRM and *not* a comprehensive billing system: WordPress is the wrong place to store that much moving data, duplicating a CRM would only bloat your database and slow the apps, and you already pay for tools that do it well.
- **But you can start with nothing.** No billing system yet? Zorderz ships a basic built-in estimate and invoice generator, documents and payment tracking, so a business whose only tool is Zorderz can run from day one: build an estimate from your catalog, convert it to an invoice, and track payments through to paid. It is a floor, not a billing platform. Connect a real provider later and that becomes the system of record.
- **It models the business you already run.** Designate someone a chief; scope that authority to a service type, a product line, or the person in general. Each level of the hierarchy carries its own rules. If you can describe how your business works, you can configure it.
- **Bring your own intelligence.** The Ai gateway is provider-agnostic and the model slots are configurable, so you choose which model does which job, and you pay your provider directly. Nothing is hardwired to one vendor.
- **Ai-installable by design.** An Ai agent is an intended *user* of this repo, not just a subject of it. The install guide at [`docs/INSTALL-FOR-AI.md`](docs/INSTALL-FOR-AI.md) is written for an autonomous agent to follow start to finish.

---

## How it's built: two artifacts, plus an optional hub and gateways

A release is two files, plus the optional Charts hub, the optional gateways, and a checksums file. The theme carries a copy of the apps, so a **first install is a single upload**: activate the theme and it installs and activates the apps for you. That happens only once, so **an update takes both zips**: upload the theme, then the apps. Their order matters when you install or update them by hand:

| Artifact | Zip | What it is |
|---|---|---|
| **Theme** | `zorderz-theme-<version>.zip` | The platform kernel and all Core services: the dashboard, roles, permissions, the shared media store, and the services below. This is the part that makes a WordPress site *be* an app. |
| **Apps** | `zorderz-apps-<version>.zip` | The 32 apps, bundled as one plugin. Each app lives in its own directory, keeps its own version and assets, and registers itself with the theme. |
| **Charts hub** (optional) | `zorderz-hub-<version>.zip` | A small Python service for a separate computer the business controls. It keeps a de-identified copy of the business's numbers and public region data and answers the Charts app and Ai Workspace over sealed, signed messages. Never inside the theme or apps zips; see `hub/README.md`. |
| **Gateways** (optional) | `zorderz-gateway-<version>.zip` | Two small services a business runs in its own Cloudflare account, and a program that keeps a copy on a computer it owns: one gateway stands in front of the Document desk's store of estimates and invoices, the other takes large 3D photos, videos, and scans. Never inside the theme or apps zips; see `gateway/README.md`. |

The theme is the platform; the plugin is the apps that plug into it. **The theme must be active first**: it defines the roles, the shared media store, the plugin registration API and the `zorderz/v1` REST namespace that every app builds on. Install the plugin first and the apps wait for the theme (a plain admin notice tells you so). They wait in the same way if another theme is switched on later: nothing is lost, and they go on when Zorderz is active again.

---

## Core services (in the theme)

Everything below ships empty. Until you fill it in, Zorderz uses what WordPress already knows (your site title, admin email, host, timezone), so the app works from the first minute.

- **Business Profile**: the one place a business's names, brand, contact details, domains, outgoing mail identities, locale, logo artwork and color palette live. A blank field means *inherit*, and the screen shows you what it's currently inheriting.
- **Identity Packs**: a business as data: a folder of YAML or JSON you can preview, apply, snapshot and revert. Applying one turns a blank install into a specific business's app; exporting turns a running install back into reviewable files. A pack can't create, rename or remove a role; role slugs belong to the platform.
- **Item Engine**: the product/service catalog and the counts contract every app speaks. Two types only (**Product** or **Service**), with user-named subtypes, aliases, attributes, measurement units and reusable pricing schemes (flat, per-unit, per-hour, per-area, per-visit, tiered, formula, quote-only). Every app reads the one catalog. Ships with an empty catalog; an optional, clearly-marked fictional sample set can be applied by hand.
- **Party roster**: the single authoritative answer to "which person?" Any actor: a person, a partner with no account, a shared device, a system. Used by share pickers, assignees, participant lists and mentions, so no app rolls its own roster.
- **Connections (Token Service)**: one provider-agnostic place to register an external system: credentials, OAuth registration, endpoints, account ids, redirect URIs and refresh policy. Register a billing, CRM or Ai provider once instead of copying a credential into every app that needs it.
- **Answer Authority**: the single outbound gate that decides whether a figure may be stated and at what confidence tier (confirmed / derived / inferred). Chat, email, push, digest and stream all pass through it, so the assistant can't quietly state a number it isn't allowed to.
- **Rule Governance**: a business's operating rules as typed, parameterised objects. The assistant's prompt is a *rendering* of the rule set. A business adds and narrows rules but can never override the platform's safety floor.
- **Model Registry**: configurable model slots. You decide which Ai model handles which task, and swap models without touching code.
- **Compensation**: commission structures, piece rates and pay floors, as configuration. Never seeded, sampled or shipped with data.
- **Document Conventions**: how a business writes and numbers its paperwork (reference-code formats, line ordering, notation), applied when a document is written out.
- **Credentials**: one screen for every service key (Ai gateway, Anthropic, CRM, billing, calendars, Microsoft 365, Stripe, Google Business Profile, the Charts hub). One key per service, sealed at rest, never printed back into a page, with undo and expiry dates.
- **Ai router**: the road every app takes to an Ai provider: roles an administrator maps to models, with customer details coded before anything leaves the site. It checks whether the service keeps what it is sent; one that does gets only words known to be harmless. The cost of a call is booked before the call, against a monthly budget, and a list of every call holds numbers only. It sends nothing until models, prices, and a budget are set. Where a site has only the model gateway's key and a model, Leads, Knowledge, Stock, Dot Plot, Estimates, and Prep's second reader ask the gateway instead, with customer details coded in the same way and every call listed and counted in the budget; with no budget set, the gateway works without a limit. A picture or a PDF cannot be coded and goes as it is.
- **Privacy**: a private-detail coder, a sealed vault for gate and door codes, Privacy View accounts that see only what is made safe for them (codes in place of names, and totals in place of records where an administrator allows figures) and can be held at sign-in until a person confirms with a passkey, and usage records that follow each person's consent.
- **Visitors**: somebody without an account sees the sign-in page and nothing else: no list, feed, page, or address of files, people, or records. A business that runs its website in the same WordPress can open its published pages.
- **Staging guard**: a copy of the live site holds email, CRM and billing writes, Ai calls and hub calls, so testing never reaches a customer.
- **Alerts and notifications**: the bell, per-role alert categories, phone notifications through the browser's own push service, and quiet hours.
- **Price book and verbs**: prices on top of the Item Engine (costs for administrators only), and every app action registered as a verb with its permission tier, so the assistant asks before it writes.

---

## The 32 apps

Bundled in `zorderz-apps-<version>.zip`. An app whose dependencies aren't present declines to register rather than failing, so a partial install degrades to fewer tiles, never a broken dashboard.

| App | What it does |
|---|---|
| **Camera** | Capture photos straight into the shared media store, tagged and place-stamped. A photo whose own details say an Ai model made it is refused. |
| **Media** | Browse, search and manage the shared media library: the team's photos by the day they were taken, one-tap filters, notes and drawings on a photo. Large 3D photos, videos, and scans can be kept whole in the business's own store through the optional media gateway. |
| **Sketch Pad** | Freehand sketches and marked-up drawings. |
| **Messaging** | Internal channels and direct messages between team members. |
| **Notes** | Notes and reminders kept with the job they are about, for yourself or for everyone on it. A reminder comes up on a day, on the install day, or the next time you are at the job. |
| **Quick-ID** | A shareable business identity card, built entirely from the Business Profile. |
| **Game** | A small built-in extra. |
| **Invoices** | Send a customer a link to pay by card through a connected card service (for example Stripe), on its own or as one more line on an invoice of the billing system. A link takes one payment, and a refund asks the card service first. For the no-provider path, see Estimates. |
| **Knowledge** | A searchable store of company facts the assistant is allowed to cite. Ships empty. |
| **Scheduler** | Appointments and a week board with a row for each person: book a visit from a job, move it, or cancel it. Each person can connect their own Google or Microsoft calendar, and have their appointments copied into it where an administrator allows that. |
| **Jobs** | Job handoffs and completion tracking, with a photo or recorded-attestation gate. An opened job holds who and where, what was sold, its photos, notes, and history. A Project says its next step and whose move it is, and its Marketing side shows the walks, trailers, and yard signs that are out. |
| **Surveys** | Post-job satisfaction surveys and review routing, with at most one review request a year to an email address. |
| **Stock** | Inventory and stock checks against the Item Engine catalog. (Optional / beta.) |
| **Leads** | Intake and qualification of new leads, routed by service area, and lead groups a salesperson works through with every call and step on record. An email to a past customer is drafted for that one person, and sent only when the salesperson presses Send. |
| **Prep** | A fabrication and preparation queue driven by the Item Engine. It can check each job against its newest invoice or estimate before it is made, and fill in an internal order from a photo of a handwritten page. |
| **Receipts** | Itemized receipts and document output, built on your site from the invoice and your photos. |
| **Estimates** | Build estimates from the catalog and price book. With no billing provider connected, it also generates basic invoices: estimates convert to trackable invoices and payments are recorded through to paid, and you can import an existing business's PDF estimates and invoices. Documents and payment tracking only. An optional Document desk makes, sends, and tracks estimates and invoices on the business's own document store; the customer gets a page where they read the document, approve an estimate, and download a PDF. With it, estimates can go on while the billing system does not answer, and a sealed copy of the billing system's history can be kept. |
| **Commission** | Compensation and commission calculation: a statement for each person, invoice by invoice, what was sold by kind and brand, what each item costs and since when, and locked months. Ships no pay data. |
| **Chat** | The Ai assistant, gated by Answer Authority and grounded in the Business Profile, catalog, roster and rule set. Sales questions a rule can answer come from the site's own copy of the billing system, with no Ai call. What it changes for you waits for a press on a card that shows it, and a customer view hides everything of the company's while somebody looks on. |
| **Dot Plot** | What happened on which day, one dot each: estimates, photos, Projects, invoices, surveys, reviews, leads, hours, and appointments, by person or by Project. Each person sees the marks they may see in the app they come from. A business can register sources of its own. |
| **Mailbox Identity** | Which mailbox and sender each person's mail goes out from. |
| **Agreements** | The customer's online agreement: terms from an approved template, the payment schedule, the right to cancel with its real deadline, signing behind an emailed code, a signed PDF and change orders. Ships two law packs, one national (the default in the USA) and one of a state, California. More can be added: the two are examples of how a national and a state pack are made. Not legal advice, and it starts in test mode. |
| **Team Roles** | Who can sell, install or repair each catalog item, and who may take which company vehicle. |
| **Lessons** | One button that opens a person's own training page. An administrator sets whose page is where. |
| **Territories** | Who gets a new estimate or a won job, by zones and rules that run in shadow before they go live. An empty setup assigns nobody. |
| **Hours** | Clock in and out, breaks, and time-sheet photos read as proposals a person confirms. |
| **Doorhangers** | Plan and record door-hanger walks, as loops from the corner where you park; no-soliciting addresses are always left out. |
| **Route Planner** | Door-hanger routes from one spoken sentence, spots for a sign trailer and for yard signs with what each place's own rules were read to say, zones to focus on or keep out of, and a log of trailers and signs with a photo as proof. |
| **Charts** | Charts of the business's own numbers and its region, answered by the optional Charts hub (local mode without one). |
| **Ai Workspace** | A longer Ai working session for an owner, through the Charts hub, with spend held before each step. |
| **Security Monitor** | Update, version-drift and code checks, plus an optional vulnerability feed. |
| **Email** | An email assistant and in-app mail client: connect your own mailbox (Microsoft 365) and it reads to surface and tag work-related mail. Read-only by default. An administrator can turn on sending and triage, after which a user can compose, reply, forward and file mail, and can have every folder of the mailboxes read, not only Inbox and Sent; every send is the user confirming the composer, never automatic. Off until you connect an account. |

---

## Requirements

- **WordPress 6.5 or newer** (tested up to 7.2)
- **PHP 8.0 or newer**
- **MySQL 5.7+ or MariaDB 10.3+** (WordPress's own database requirement)
- **Pretty permalinks** set to **Post name**, see the install steps below
- HTTPS strongly recommended (OAuth connections require it)

No build step is required to install a release: the zips are ready to upload. `node_modules/`, `/vendor/` and source maps are development-only and are not part of a release artifact.

---

## Install

A first install is a single upload, the theme, which installs the apps for you (see the Quick start above). The steps below are the full manual path plus the configuration that follows. When you do install the two artifacts by hand, the order matters and **is not enforced** by WordPress, so follow it.

### 1. Set pretty permalinks

**Settings → Permalinks → Post name**, and Save Changes. Then **Settings → General → Timezone**: a city in your zone, and Save Changes.

WordPress defaults to plain permalinks, under which `/wp-json/` returns your homepage as HTML instead of the REST API, and the generated app manifest at `/zdz-manifest.json` won't resolve. Nothing is technically broken under plain permalinks, but several things assume pretty ones. Set this first and you avoid a confusing class of "it's not working" that isn't actually a bug.

### 2. Install and activate the theme (first)

**Appearance → Themes → Add Theme → Upload Theme** ("Add New" in older versions of WordPress), choose `zorderz-theme-<version>.zip`, install, and **Activate**.

This is the platform. Activating it registers the roles, the shared media store, the plugin API and the `zorderz/v1` REST namespace that the apps need. Activating it also installs and activates the apps for you (next step), so on most hosts this one upload is all you do.

### 3. The apps plugin (usually automatic)

On most hosts there is nothing to do here: activating the theme in step 2 already installed and activated the apps. Do this by hand only if a notice told you the theme could not write to the plugins folder, in which case: **Plugins → Add Plugin → Upload Plugin**, choose `zorderz-apps-<version>.zip`, install, and **Activate**.

Either way, activation runs each app's first-run work (tables, scheduling) and flushes the rewrite rules. The apps register against the theme, so the theme must be active first, and it is, since it is what installed them. If you ever see a "needs the Zorderz theme" notice, activate the theme.

### 4. Configure the business

Out of the box the install is a coherent, nameless blank slate. Give it an identity one of two ways:

- **By form**: **Zorderz → Business Profile**. Fill in names, contacts, domains, mail senders, locale, logos and the color palette. Blank fields inherit from WordPress and the screen shows you what they're inheriting.
- **By file**: **Zorderz → Identity Pack**. Add a pack from your computer (one .zip, or its files), or put its folder in `wp-content/zorderz-identity/<pack>/` on the server. Then preview the exact before-and-after, type `APPLY`, and it's applied with a snapshot you can revert. An example pack ships inside the theme. Apply it on a throwaway install to watch the whole interface re-skin, then revert.

Then fill the catalog (**Zorderz → Item Engine**), add your people (**Users → Add User**, then their initials and what they may open under **Zorderz → User Management**), and set the rules as you need them. Nothing about your business is seeded for you; you add what's yours.

### 5. Connect your providers

In wp-admin, open **Zorderz → Credentials** and enter the Ai key and the billing and CRM credentials there. Credentials live in one place, sealed at rest, and the apps read them from it. Then set models, prices and a monthly budget under **Zorderz → Ai usage → Setup**; the Ai router sends nothing before that (its entry under Core services says what the model gateway does without it). The dashboard's **Settings → App Authorizations** card shows what is connected, and lets an administrator save the company CRM credentials; per-user calendars connect from the Scheduler, and mailboxes from Email.

### Bring your own intelligence

The model layer is provider-agnostic. The v1 Ai gateway is **Poe** (one key reaches most models), and the **Model Registry** lets you assign a specific model to each task. Cost is your provider's, billed to you directly; Zorderz adds no Ai markup. Additional gateways, and eventually local models via MCP, are on the roadmap. Nothing in the platform is locked to a single model or vendor.

---

## Verify the install

Quick checks, no tooling required:

1. **Appearance → Themes** shows Zorderz active.
2. **Plugins** shows the Zorderz apps active, with no error notice.
3. Visit **`/zdz-manifest.json`**: you should get a small JSON document, not your homepage. If you get HTML, permalinks aren't set to Post name (step 1).
4. Visit **`/wp-json/`**: the `namespaces` list should include **`zorderz/v1`**.

Signed in as an admin, you can also confirm the services are answering:

- `GET /wp-json/zorderz/v1/party/people`: the roster (empty-ish on a fresh install, but a valid response).
- `GET /wp-json/zorderz/v1/item-engine/catalog`: returns `{ "empty": true, "types": ["product","service"], ... }` before you've added anything.

For the full, ordered, machine-followable procedure, including the equivalent WP-CLI and REST commands and their expected output, see [`docs/INSTALL-FOR-AI.md`](docs/INSTALL-FOR-AI.md).

---

## Installing with an Ai

An Ai agent can install a WordPress site end to end, and Zorderz is built so one can install *itself*. [`docs/INSTALL-FOR-AI.md`](docs/INSTALL-FOR-AI.md) is the LLM-facing guide: precise, ordered, unambiguous steps to download and place both artifacts, set permalinks, open the Business Profile, optionally apply an Identity Pack, connect a provider, and verify a working site, with a check the agent can run after every step. It also tells the agent how to set the app up together with you: what the site is for, who you are, what you sell, and your first estimate. [`docs/HUB-FOR-AI.md`](docs/HUB-FOR-AI.md) does the same for the optional Charts hub, on a Mac or a Linux computer of your own.

---

## Documentation

- [`docs/INSTALL-FOR-AI.md`](docs/INSTALL-FOR-AI.md): the autonomous-agent install guide.
- [`docs/HUB-FOR-AI.md`](docs/HUB-FOR-AI.md): the same for the optional Charts hub.
- [`CHANGELOG.md`](CHANGELOG.md): what changed in each release.
- [`zorderz/identity-packs/README.md`](zorderz/identity-packs/README.md): every setting an Identity Pack can carry, file by file.
- [`hub/README.md`](hub/README.md): the optional Charts hub.
- [`gateway/README.md`](gateway/README.md): the optional gateways, step by step.
- [`docs/SECURITY-REVIEW.md`](docs/SECURITY-REVIEW.md): what a reviewer checks, and the rules of each sensitive part.

---

## License

Zorderz is released under the **GNU General Public License v2.0 or later** (GPL-2.0-or-later). See [`LICENSE`](LICENSE). WordPress themes and plugins inherit WordPress's GPL; Zorderz is GPL because it should be, and because software you self-host should be software you can read, change and keep.

---

## Contributing

Zorderz is community-first. Issues, fixes and improvements that help it fit more kinds of business are welcome. One rule for any contribution: it names no real company, person, or customer. What varies between businesses is *configuration*, and configuration lives in the Business Profile or an Identity Pack, never in the code.
