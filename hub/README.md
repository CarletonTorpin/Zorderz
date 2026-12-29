# Zorderz Charts hub

The reference Charts hub: a small private service that holds a business's sales history as de-identified tables
and answers the Charts app's questions about it. The website never sends a question in plaintext and the hub
never listens on an open port: every request and reply is sealed (libsodium `crypto_box`) between the website's
key and the hub's key, and the hub only listens on loopback or a private overlay-network address that a tunnel or
reverse proxy the business runs forwards to.

A business can run this hub, or point the Charts app at its own service that speaks the same contract (the
envelope in `zorderz_hub/envelope.py` and the ops in `zorderz_hub/ops.py`). Without a hub the Charts app runs in
local mode and says so.

## What it needs

* A computer that stays on (a small server or desktop), Python 3.11 or newer, and the packages in
  `requirements.txt`.
* Optional: a local model server with an OpenAI-style API on `127.0.0.1` (for questions the rules can't read
  alone, and for captions). Set the model names in the config (`lmstudio.spec_model`, `caption_model`,
  `backup_model`); with none set, the question reader and the template captions do all the work.
* Optional: ffmpeg and a Whisper build, for the route planner's recorded survey drives. Choose the speech model in
  the config (`survey.whisper_model`); with none set, recordings are refused with "no speech model chosen".

## Install

**Step by step, on a Mac or on Linux, from nothing to the first chart: [`docs/HUB-FOR-AI.md`](https://github.com/CarletonTorpin/Zorderz/blob/main/docs/HUB-FOR-AI.md).** What follows is the reference.

Run the hub as its own user, so its keys and store are readable by nobody else.

```sh
sudo useradd --system --create-home --home-dir /srv/zorderz-hub zorderz-hub      # Linux; any dedicated user works
sudo -u zorderz-hub -H bash
cd ~ && unzip /path/to/zorderz-hub-<version>.zip -d app
python3 -m venv venv && venv/bin/pip install -r app/hub/requirements.txt
cd app/hub
../../venv/bin/python -m zorderz_hub init          # ~/.config/zorderz-hub/hub.json (0600)
```

Folders (each can be moved with an environment variable):

| What | Default | Variable |
| --- | --- | --- |
| config, keys (0700) | `~/.config/zorderz-hub` | `ZORDERZ_HUB_CONFIG_DIR` |
| store, logs, downloads | `~/zorderz-hub` | `ZORDERZ_HUB_HOME` |
| import folder | `~/zorderz-hub/import` | config `import_dir` |
| identity pack | `hub/packs/example` | config `pack_dir` |
| region pack | `hub/regions/example` | config `region_dir` |

## Keys

Three keys, each made once and never by the running hub:

```sh
python -m zorderz_hub keys hub            # the hub's key pair; prints the public key for the website
python -m zorderz_hub keys hub-public     # shows that public key again
python -m zorderz_hub keys init           # the analytics key customer code names are made with
python -m zorderz_hub keys site -- <KEY>  # the website's public key (Charts settings, "Make a new key pair")
python -m zorderz_hub keys status         # states and fingerprints only, never a key
```

Save a copy of `~/.config/zorderz-hub/hub.secret` and `analytics_key` somewhere safe. A new analytics key gives
every customer a new code name, so the hub refuses to import with a changed key; restore the saved one instead.

On the website (Charts settings, or `wp-config.php`): the hub's address (`ZCH_HUB_URL`), the hub's public key
(`ZCH_HUB_PUBLIC`), the site's secret key (`ZCH_SITE_SECRET`) and the hosts that may call the hub
(`ZCH_LIVE_HOSTS`). A staging copy of the site never calls the hub.

## The business's data

* **Identity pack** (`pack_dir`): the business's own words. Copy `packs/example/` and replace every value:
  `profile.yml` (name, description), `catalog.yml` (products and the phrases that name them on an invoice line,
  product families, work types, detail tags), `parties.yml` (salespeople by initials), `territories.yml` (towns,
  regions, ZIP names), `mappings.yml`, `rules.yml` (counting rules, prospecting), `terms.yml`,
  `document-conventions.yml` (how an invoice says where a job was), `lead_sources.yml` and `line_options.json`.
  `terms.yml` holds the other words people use for the pack's names, and which words beside one decide what it means:
  "services" can be everything the business sells or one kind of its work. The keys for that (`next`, `prev`,
  `not_next`, `not_prev`, `alone`, `otherwise` and the rest) are described at the top of the example's `terms.yml`. A
  value the hub can't use skips the entry and is never guessed; the hub names such entries in its log when it starts,
  and so does `python -m zorderz_hub selfcheck`. Keys that are easy to miss, all optional:

  | File | Key under `charts` | What it says |
  | --- | --- | --- |
  | `lead_sources.yml` (at the top level) | `existing_customers` | the group of people who bought before (without it: Existing Customer) |
  | | `referred_by_a_person` | the group a label like "referred by Alex" belongs to, in place of the group whose name starts with "Referral" (without such a group the label is read by its words) |
  | `terms.yml` | `not_in_charts` | what people ask and Charts can't count: `words`, what to `say`, and a `fallback` chart |
  | | `holidays` | days a note may name |
  | `mappings.yml` | `service_install` | the two kinds of work people set side by side, and the `words` for that |
  | | `lead_source_words` | what the local model is told about the groups' words (without it: the `sources` of `terms.yml`) |
  | `rules.yml` | `closed_days` | days nothing is billed, for the nightly check |
  | `document-conventions.yml` | `site_lines`, `code_words` | "Which street a code belongs to", below |

* **Region pack** (`region_dir`): where the business works. Copy `regions/example/` and point each layer of
  `region.json` at the public layers of a town, county or state (`"kind": "arcgis"` with a `url`) or at files in the
  folder (`"kind": "file"`), mapping the hub's canonical field names onto the layer's own (a field the layer does not have is mapped to `""`). A layer that isn't
  listed is simply not offered. `python -m zorderz_hub region check` says what the pack offers, and names a layer the
  hub doesn't know. The top of `zorderz_hub/region.py` describes every key; the ones a region is known by:

  | Key of `region.json` | What it says |
  | --- | --- |
  | `layers.hazard` | zones with a class (airport noise, high water, a heritage area), with the class values of up to two groups, `top` and `second`, under `classes` |
  | `layers.past_events`, `layers.recent_events` | outlines with a date: what happened where, and when (streets closed for works, storms). And a second source for the years the first does not have yet. Any map layer with a date will do; a name and a size are read where the layer has them |
  | `layers.sightings` | something counted by place and day (birds at a lake, potholes, a plant): each ZIP shows in how many of the last eight quarters there was one |
  | `layers.communities`, `layers.districts` | places with a name to split, filter and rate sales by: neighborhood associations or villages as points, park districts or wards as areas. `files.community_outlines` says which homes belong to a community (`zorderz_hub/areas.py`) |
  | `labels` | what these are called on the screen: `hazard_top`, `hazard_second`, `hazard`, `event`, `events`, `sightings`, `sighting_area`, `community`, `district` |
  | `words` | what people call them in a question, by the thing's name: `hazard`, `hazard_top`, `past_event`, `sightings`, `coast`, `community`, `district`, or a prospecting ingredient (`near_coast`, `far_from_coast`) |
  | `seasons` | seasons people name: `{"fair season": [9, 10]}`, the first and the last month |
  | `coast_side_miles`, `coast_bands`, `coast_names` | how wide the coast is ("coastal" or "inland"; without it there is no such split), where the bands of miles end, and place names that hold the word coast or inland and are no side of the coastline |
  | `weather.hot_day`, `weather.bands` | how hot a hot day is, and where the day-by-day bands lie |
  | `generic_street_words`, `zip_prefixes` | street words that start whole families of streets; how the region's ZIP codes begin |

  Without them the hub uses neutral words, reads no season of the region's own, and offers no split, fact or prospecting
  ingredient of a layer that isn't listed.
* **Import folder**: the billing system's export of invoice lines as CSV (one row per line; the column names
  the adapter reads are listed in `zorderz_hub/adapters/billing_csv.py`). The hub notices a changed folder within
  a minute and rebuilds the store; `python -m zorderz_hub import` rebuilds it at once. Names, email addresses,
  phone numbers and streets are used on the hub computer for matching only and are never stored.
* **The website's live feed** (optional): with a billing connector the website sends new and changed invoices every hour,
  and the hub keeps them beside the exports. `python -m zorderz_hub feed-check` compares the two; when they agree on
  every invoice that hasn't changed since the export, `feed-mode live` lets the feed count, and `feed-mode shadow` takes
  it out again. The feed carries a customer's name and no contact details: those come from the exports.
* **How the exports write amounts and dates** (`billing_csv` in the config): decided once for each file, from the file
  itself. An amount like `12,50` or `1.234,50` shows a decimal comma, and a date with a day above 12 (`13/04/2026`) shows
  that the day comes first. Where a file is written two ways, the way most of it is written counts, and the log says so.
  For a file that does not show it, set `"billing_csv": {"decimal": ",", "day_first": true}`; without the setting the hub
  goes by the other files in the folder, then reads a decimal point and the month first (the day first where dates are
  written with points or amounts with a decimal comma), and says so. `(50.00)`, `50.00-` and `50.00 CR` are credits. Anything the
  hub cannot read is left out and counted, never read as another number. What was guessed and what could not be read is
  printed by `python -m zorderz_hub import`, written in the hub's log after each rebuild and listed under `import_log` in
  the data status.
* **What counts as sold**: an invoice that was sent, paid or not. Drafts are in no figure except the split by payment,
  where they stand as their own group. Units are the line's quantity times a "(4)" in its text, with what came back taken
  off, options left at quantity 0 left out and fractions kept: the website's own rule, so both give one number. An invoice
  collected from a saved card (`autopaid`, `auto-paid`) is paid.
* **Numbers in a line's words**: on a line of quantity 1, "6 x garden lamps", "Total of 9 lamps" and "Set of 3
  lamps" are read as the website reads them, a line that lists several products ("2 garden lamps, 3 benches")
  counts each (its money stays on the line's own product), and a heading at no price that says how many is counted
  once with the priced lines below it. "7 lamps, installed" is a sale of 7. A line that can be read two ways, or
  that may not sell the pieces it names, counts none until a person looks: a part of the bill (a deposit, a balance,
  "1/2 now", "final bill", "stage 2"), work that leads the line without its supply ("Install 7 lamps"), work on
  lamps that were there already ("7 lamps repaired"), and, beside a line that sells the lamps, one that is called
  after the work ("Lamp installation", whatever its quantity); the import log says how many and on which invoices,
  and a chart of units says how many it holds. Three optional keys of a product in `catalog.yml` say what the
  website's catalog knows of an item: `unit` (what several pieces are called: `crates`), `service: true` (it is
  work, and may name what it is done to) and `priced_elsewhere: true` (its own lines carry no price and count all
  the same). A fourth, `on_job: [{says: [words], is: item}]`, makes a line another item when the
  invoice says one of the words. `sold_new`, `only_with`, and `on_line` of a product, and `goods` beside the products,
  read a priced line with care from a month on (new goods, or work on goods that are there; a pair, or one; a finish
  that costs more): set them as on the website, under Commission, Goods on invoices. The example pack shows them.
  Words of your own go under `counting`: `number_words: {vier: 4}`, `describing_words: [bunte]`, `months:
  [März]`, and `work_again: [rekey]`, work done again that you sell: "Rekey 3 locks" then counts as it is billed, and does
  not wait for a person. Set them as on the website (its filters `zcc_number_words` and `zcc_describing_words`, and
  Commission's page "Reading invoices"): the website does not send them. A pack without `work_again` counts the usual
  words of the trades (rekey, repipe, retile, rewire, and the like); `work_again: []` counts none. After a change in the pack run `python -m zorderz_hub import`.
* **Money and numbers** (`currency_sign`, `number_format` in the config): how the hub's own sentences write them. The
  defaults are `"$"` and `"1,234.56"`; set both to what the website has (Business Profile → Locale → Currency sign and
  Number format), for example `"€"` and `"1.234,56"`. The sign stands right before the figure as you type it, so a sign of
  letters may end in a space (`"CHF "`). `number_format` is one of `"1,234.56"`, `"1.234,56"`, `"1 234,56"` and
  `"1'234.56"`. Titles, captions, chips and notes follow them, a caption a model wrote is shown only when its figures are
  written that way, and a question may be typed that way ("jobs over €5.000"). Restart the hub after a change. A value it
  can't use is named in the hub's log when it starts. The website doesn't send its own, so nothing changes until you set
  them. The Census's figures about a ZIP code stay in US dollars.
* **Named accounts** (optional): `python -m zorderz_hub accounts` writes a starting list of business customers
  that owners and admins may see by name (`~/.config/zorderz-hub/charts-accounts.yml`, 0600). Edit it, then
  import again.

## Public data

Downloaded at night, politely (off-peak hours, one request at a time, a request budget per run; set a contact
with `"downloads": {"contact": "you@example.com"}`):

* the region pack's layers (`places update`, `areas update`),
* Census ACS and Gazetteer facts by ZIP, and the region's zones (`zipfacts update`),
* NOAA daily weather by ZIP (`weather update`).

Each can be run by hand. `python -m zorderz_hub region shapes zips.json` writes the ZIP outlines the website's
map draws (upload the file and set its address in the Charts settings).

## Run it as a service

systemd (Linux):

```ini
# /etc/systemd/system/zorderz-hub.service
[Unit]
Description=Zorderz Charts hub
After=network-online.target

[Service]
User=zorderz-hub
WorkingDirectory=/srv/zorderz-hub/app/hub
ExecStart=/srv/zorderz-hub/venv/bin/python -m zorderz_hub serve
Restart=on-failure
NoNewPrivileges=true
ProtectSystem=strict
ReadWritePaths=/srv/zorderz-hub

[Install]
WantedBy=multi-user.target
```

```sh
sudo systemctl enable --now zorderz-hub
```

On macOS, a LaunchAgent for the hub user with the same `ProgramArguments` and `KeepAlive` works the same way.
The hub listens on `127.0.0.1:8787` by default (`listen`, `port`); run the business's tunnel or reverse proxy to
it. If the tunnel's service file names a token file, set `ZORDERZ_HUB_TUNNEL_SERVICE_FILE` so `keys status`
checks it.

`python -m zorderz_hub selfcheck` runs the nightly self-check by hand; after the first import,
`python -m zorderz_hub selfcheck --accept` records the accepted numbers it compares against.

## Tests

```sh
cd hub && python -m unittest discover -s tests -t tests
```

The tests use invented data in a scratch folder and never touch a real key folder. The cross-language test makes
throwaway key pairs, seals with the website's PHP class and opens with the hub, and back again (skipped when PHP
with the sodium extension isn't installed).

## The assistant engine (the website's Ai Workspace)

`zorderz_hub/assistant/` answers the website's Ai Workspace app. It is off until the hub config turns it on:

```json
"assistant": {"mode": "on", "site": "https://app.example.com", "month_cap_usd": null, "instructions_file": ""}
```

* `site` is the website's own address: a turn's body is pulled only from there, once, over https, with no redirects.
* `month_cap_usd` is an optional monthly line of the engine's own, on top of the website's Ai budget (null: none; the
  website books every turn's most before it is sent and holds the engine to it).
* `instructions_file` is an optional plain text file with the business's own instructions for the assistant. The
  engine adds them after its core rules (how the website's codes and tools work). Nothing else is said about the
  business: no persona ships.

Only the caller `app:ai-workspace` gets the three assistant ops (`assistant_turn`, `assistant_status`,
`assistant_cancel`), and nothing of the store's. The hub server only writes and reads the job folder; the runner does
the work, as its own service beside the hub's:

```sh
python -m zorderz_hub assistant serve     # the runner
python -m zorderz_hub assistant status    # mode, runner, the engine's month, turns in flight
```

Each turn brings what it may use from the website, sealed: the coded message, the site tools the person may use, the
models with their prices, the region, the workspace the provider's answers must come from, and the provider key (held
in memory for that turn only). Conversations and progress are sealed at rest with a key in the hub's config folder
(`assistant-store.key`, 0600); the engine's ledger (`logs/assistant.jsonl`) holds numbers and code words only.

## Totals only

On the website an administrator can let an account see real totals from Charts and nothing else, for example an
account an assistant uses. The hub answers such an account through a part of its own (`zorderz_hub/agg.py`, the caller
`app:zch-agg`), and only when this hub's own settings say so as well:

```json
"agg": {"mode": "on", "min_customers": 5, "start": "2000-01"}
```

* `mode`: `off` in a new install. Only the word `on` turns the level on; anything else, a typo included, leaves it off.
* `min_customers`: the smallest group that ever has a figure. It can be raised, never lowered below 5. A value the hub
  can't read turns the level off.
* `start`: the first month counted (`YYYY-MM`). It is fixed on purpose: a start taken from the oldest invoice would put
  that invoice's month into every answer.

What it answers: jobs, distinct customers, units, revenue and average job, for one period of whole months, with one
grouping (town, ZIP code, product or a tag group), by year or by month, narrowed by place, product, kind of work, tag,
paid or unpaid, and job size in fixed steps. A question in words is read by the rules alone and answered as it was
typed or not at all.

What it never gives: a name, an address, an invoice, a customer's code name, a list of records, a median or a largest
job, or a figure about fewer than `min_customers` customers. A group that small is absent from the answer in every form,
so "nobody" and "a few" read the same. Every refusal is one sentence, every answer takes the same time, and the reason
for a refusal is only in this hub's own audit log.

One thing it can't prevent: two answers taken from each other can show a small group's figure (a town's total, then its
ZIP codes). A business that doesn't accept that leaves the level off, or raises `min_customers`.

## Parts

Charts is the hub's own work. Anything else the hub does for the website is a *part*: a module in `zorderz_hub/`
that declares one object, `PART`, and gets a narrow door of its own on the sealed channel (one caller, one block, its
own operations, nothing of the store's rights). `zorderz_hub/parts.py` reads the declarations; a hub without a part's
module works as before.

```python
from .parts import OpError, Part

def op_echo_read(hub, body, audit):
    if not hub.allow("echo", body.get("user"), 30):          # a rate limit of its own
        raise OpError("rate_limited")
    return {"echo": str(body.get("text", ""))[:200]}

PART = Part(name="echo", caller="app:echo", flag="echo_only", ops={"echo_read": op_echo_read},
            health=lambda hub: {"echo": {"mode": "on"}})
```

Add the module's name to `MODULES` in `parts.py`. The website asks with
`{"caller": "app:echo", "echo_only": true, "ops": ["health", "echo_read"], "kiosk": false}`; the same operation in any
other block is refused. A part can also declare its settings section, its error sentences, larger requests (a photo),
commands (`python -m zorderz_hub <name>`), something that runs beside the server, and counts it makes of the
customers' points during an import. The fields are described in `parts.Part`.

## Reading notes, photos and free text

Four parts of the hub read for the website's apps, with the local model on this computer and nothing outside it:

| Settings section | Operation | What it does | For |
|---|---|---|---|
| `notes` | `note_read` | says when a note should come up: a day it names, the job's install day, the next visit, or not at all | Notes |
| `photos` | `photo_read` | copies the counts and sizes from a photo of handwritten measurements | Prep |
| `pv_scrub` | `pv_scrub` | says where names, streets, phone numbers and codes stand in a text, so the website can hide them | Privacy View |
| `see` | `see_read` | says what a photo shows: a yard sign, a trailer, paperwork, or one of the business's products | Media |

Each is off until the hub config turns it on. The website's apps ask the hub only for what it says it has turned on:

```json
"notes":    {"mode": "on"},
"photos":   {"mode": "on"},
"pv_scrub": {"mode": "on"},
"see":      {"mode": "on", "helper": "", "trailer_match": "reference", "match": "on", "warm_minutes": 10}
```

* `model` in any of them names the model to ask; without it the hub asks `lmstudio.caption_model`. `photos` and `see` need a
  model that sees pictures.
* `notes.day_first`: `true` reads 4/12 in a note as 4 December. Without it, it is April 12.
* The other settings are limits (seconds, requests a minute, sizes); the defaults are at the top of each module. A value the
  hub can't read is its default.

A question typed in Charts goes first in the model, and the photo reader has the model to itself while it reads. Nothing that
was read is kept: no picture, text or answer is written to disk, and the audit log holds sizes, counts and times.

### The photo reader

Two readers share the work. A **text reader** reads the words printed on a sign or a trailer: it alone says whether it is
the business's own. The **model** says what the photo shows, on a short form with fixed answers.

On macOS the text reader is Apple's Vision, through a small helper that this computer builds itself (it needs Apple's Command
Line Tools):

```sh
python -m zorderz_hub see build      # make the text reader's helper
python -m zorderz_hub see check      # read five made-up pictures, twice each; also looks at what the model server's log keeps
python -m zorderz_hub see status     # what is on, what is ready, which pictures are in place
```

`check` works before the reader is turned on. If it says that the model server's log keeps pictures, turn request logging off
there first.

On any other system name a program of your own in `see.helper`: a path, or a list with the program and its first arguments.
It is started anew each time, gets the picture on its standard input and answers one line of JSON:

    <helper> read 512 [languages]   {"ok": true, "lines": ["the text it read", ...], "small": "<JPEG, base64>"}
    <helper> shrink 768             {"ok": true, "small": "<JPEG, base64>"}
    this picture can't be read      {"ok": false, "why": "picture"}
    the reader itself failed        {"ok": false, "why": "reader"}

`small` is the picture drawn again upright, no larger than the number of pixels asked for, with no metadata. `languages` come
from `see.languages` (`["en-US"]`) when that is set.

A word makes a sign the business's own when its letters and digits stand in the text that was read, in order, also inside a
longer word ("Example Co" is found in "Example Company"). Words of fewer than five letters and digits are never matched for
that reason: for a short name use the web address or phone number as it is printed.

**What the business looks like** is in the pack, `catalog.yml` under `photo_look` (the example pack shows all of it, and the
website's identity pack holds the same block). It is read again when the file changes, and `see status` names every entry that
could not be used.

* `trailers`: the trailers the reader can tell apart. With `trailer_match: reference` (the default) it compares a photo with
  one picture of each, and says "not sure" until every trailer has one. With `form` it goes by the pack's words alone.
* `kinds` and `questions`: the product look, a second form for photos that show no sign, trailer or paper. Without `kinds`
  there is none. "A second opinion from your own photos", below, makes it better.
* `none_look`: what photos without any of your products show ("only a car, a person, or a page"). A model that is told names a
  product on such a photo less often.
* `examples`: photos shown before the one to read, each with what is true of it. They are used when all of them are in place,
  together with a question's sharper words (`with_examples`).

```sh
python -m zorderz_hub see picture box ~/Pictures/our-trailer.jpg      # a trailer's picture, by its key
python -m zorderz_hub see picture small-bench ~/Pictures/bench.jpg    # an example photo, by its name
python -m zorderz_hub see try ~/Pictures/sorted                       # how often is it right on photos of yours?
```

A picture is drawn again without its metadata before it is put in place (`see/reference/` and `see/look/` in the hub's
folder), and one that is there is kept unless you add `--replace`. `try` reads photos you have sorted into folders named for
what they show (`yard_sign`, `paperwork`, `none_of_these`, `trailer-<key>`, `trailer-neither`, `kind-<key>`), tells trailers
apart both ways, and prints and keeps counts only.

macOS lets its text recognition go cold after hours without use, and the first read then takes far too long. The hub's
server uses it every `warm_minutes` minutes when no photo does (10; 0 turns that off). `see status` says how it is.

#### A second opinion from your own photos

A model knows your products only from a line of words each. With photos of your own that you have sorted by kind, the hub can
compare a new photo with them, and the product look gets more of them right. It is off until you make it:

```sh
python -m zorderz_hub see learn ~/Pictures/by-kind                     # one folder for each kind, by its key or its label
python -m zorderz_hub see learn ~/uploads --list names.csv             # or the list you have for the Media app
python -m zorderz_hub see learn --help                                 # how many photos, what else the list may say
python -m zorderz_hub see learn --forget                               # throws it away
```

A kind needs 8 photos and does better with 30 or more, of many places. Give it photos of none of your products too, in a folder
called `none`. The command learns from them, tries itself on photos whose place it leaves out, with the model and without the
match, and says both counts. Only when at least as many are right with it is it used, from the next photo on. It learns from 3,000
photos at most, and says how many are left out. A folder may be a link to one elsewhere.

* **What it does with a photo.** It sees which way up the photo stands and turns it if need be. It compares it with yours. The model
  is asked as before; where the two name different kinds it is shown up to three of your photos of each, and chooses between
  the two. Then the two are weighed. It takes a few seconds more, and only the seconds the website gives.
* **What is kept.** Numbers and labels, and small copies of your photos for the model on this computer, in `see/match/` in the
  hub's folder, for the hub's user only. No file name, folder, address or date of a photo. Nothing of it leaves this computer.
  A run that is stopped keeps nothing. What one leaves behind that was killed is named by `see status` and thrown away when the
  hub starts, or by the next `see` command.
* **What it needs.** Apple's picture reading, in macOS 14 or later; `see learn` builds the small tool for it. On any other system it is
  not available, unless `see.match_helper` names a program of your own (the top of `zorderz_hub/see_prints.swift` says what it has
  to answer). `"match": "off"` leaves it unused.
* **All or nothing.** Without it, for whatever reason, a photo is read exactly as described above. `see status` says whether it is
  in use, or what is missing. After a change of the kinds in the pack, make it again.

Three optional keys of a kind help it: `looks_like` (another kind's key: too few photos to be told apart from it, so it is
compared as that one), `catch_all: true` (a kind that means "anything else", which a model says too lightly), and `sizes` (below).

#### Sizes, by counting

Pickets, shelf boards and rungs stand a fixed distance apart, so their number says the size. When the pack says how, the hub
counts them in the photo and suggests the size. It needs the second opinion, and is off without this:

```yaml
photo_look:
  size_unit: cm                    # in, cm, or mm: what a number without a unit is in (without it: inches)
  kinds:
    - {key: bookcase, look: open shelves that stand on the floor, sizes: [60x90, 60x120, 60x180]}
  measure:
    parts: shelf boards            # what the evenly spaced parts are
    look: a bookcase               # what they are part of
    run: down                      # down: one above the other; across: side by side
    spacing: 15                    # from one to the next
    kinds: [bookcase]              # the kinds that have them
```

A size is width x height, written the ways the Media app takes it: `60x90`, `60 x 90 cm`, `600 mm x 900 mm`, `12 1/2" x 24"`,
`60w x 90h`. A round one (`60 round`) is for the website; it is not measured. The hub divides the height (with `run: across`, the
width) by the `spacing`. Where that is not the number of spaces, a size says it, and it may say how often you have it beside the
others: `{size: 60x90, spaces: 7, often: 5}`. From 3 to 40 spaces can be counted.

The model says where the thing is and never counts. Where the count falls between two sizes, nothing is said. When your list for
`see learn` has a column `size`, the command says how often it was right, and leaves sizes out when too many were wrong; it also
says how many of the list's sizes it could not use, and why. A size is a suggestion for a person who measures.

### Days and words of the business

* `profile.yml`, `charts.caption_description`: the business in a few words, for the model's instructions.
* `terms.yml`, `charts.holidays`: days a note may name besides Christmas and New Year, as `{Harvest Day: 2nd saturday of
  october}` or `{Founders Day: 6-15}`.
* `python -m zorderz_hub notes-eval` reads made-up notes with the model you set and says how many it got right.

## Private streets, gate codes and what a street is like to walk

Two parts for the canvassing and route apps, each off until the hub's settings turn it on (then restart the hub):

```json
"gates":     {"mode": "on"},
"walkfacts": {"mode": "on"}
```

Both read the streets of the region pack. The example region has all of these layers, so everything below can be tried
on it; `zorderz_hub/region.py` describes every field.

| Layer of `region.json` | What it gives | Without it |
| --- | --- | --- |
| `roads` | road centrelines: the segment's id, its class, whether it is on the ground | neither part has anything to say |
| `roads.classes.private` | the class values of a private road | no private streets, no gate-code scan |
| `land_use`, or `schools`, `worship`, `shopping` | what is near a street | not known, and never said |
| `sidewalks` | the sides of a street with a sidewalk; `complete_for` says where "none" may be said | not known, and never said |
| `elevation` | hills: `{"kind": "usgs_3dep"}` in the United States, any ArcGIS image service, or a file | not known, and never said |

A segment's id has to be the one the `points` layer carries (`SEGMENT`) and the one the canvassing app's own road layer
uses: it is how the hub, the address points and the website mean the same street.

### Private streets and gate codes (`gates`)

```sh
python -m zorderz_hub places update       # the region's address points, once
python -m zorderz_hub gates roads         # the ids of the region's private road segments
python -m zorderz_hub import              # counts the customers on them
python -m zorderz_hub gates scan --dry    # what a scan would find: counts only, nothing written
python -m zorderz_hub gates scan          # the passages, sealed for the website
python -m zorderz_hub gates status
```

* **Customers on a private street.** The website asks about up to 30 streets, each with its ZIP, and gets a number from
  five on, "few" under five, and 0 for none. No customer, address or date is in the answer.
* **Gate codes in the business's own invoices.** `gates scan` looks through the invoices in the import folder for passages
  near a code word ("gate code", "lockbox", "press # ...") on private streets, and seals them to the website's public key.
  The hub cannot open them again. They wait 14 days for an administrator to bring them in on the website, whose own
  reader decides which are codes. The commands print counts, never a passage, a customer or an address.
  An invoice the business voided or deleted is not read for codes.
* **Which street a code belongs to** is read carefully: a rental's code filed under the landlord's own street would hand the
  wrong code to whoever walks it. A line such as "Job site: Northtown (AM)" counts as the customer's home only when every
  word of it is understood; an address must be found where its words say; anything else is left out, and a customer with a
  job elsewhere keeps only the codes of job sites that were found. The words are the business's own:
  `document-conventions.yml` of the identity pack (`charts.site_lines`: `labels`, `elsewhere_labels`, `short_names`,
  `too_wide`, `harmless_words`, `elsewhere_words`, and `charts.code_words`), beside the areas, salespeople and products it
  already names. Core knows general English words only: list the short forms and the other languages of your notes there,
  and a region's own first words of streets under `generic_street_words`.

The reference adapter finds the notes and job-site columns listed under `SCAN_COLUMNS` in
`zorderz_hub/adapters/billing_csv.py`. Another adapter takes part by offering `gate_sources()` (its shape is in
`zorderz_hub/gates.py`); without it the scan says so and stops.

### What a street is like to walk (`walkfacts`)

```sh
python -m zorderz_hub walkfacts check                  # one small question to the elevation service
python -m zorderz_hub walkfacts build --keep-going     # the region's layers, then the hills
python -m zorderz_hub walkfacts status
```

For each road segment: the climb and how much slower it is to walk, each way; the steepest stretch; the ground on either
side; schools within 400 m, places of worship within 150 m, shopping frontage within 30 m; and the sides with a sidewalk.
The website gets these facts for the segments it asks about (up to 1,500 at a time) and its walk planner decides what
they mean.

* **It takes a while, and can be stopped at any time.** A large region has tens of thousands of streets and the hills are
  asked for politely: one request at a time, a second apart, one area at a time. Every answer is kept as it comes. Streets
  with homes come first, nearest the places of the identity pack, so the useful part is done early. `--hours 3` stops after
  three hours; the next run goes on from there.
* **A busy service is left alone.** The build waits, asks for less at a time, and when that does not help it stops with exit
  code 75 and a time before which no run asks again. `--keep-going` waits and goes on by itself.
* **Layers are read again after 90 days** or with `--refresh`. A layer that comes back more than 10 % smaller is refused, in
  case the read ended early; `--accept-fewer` takes it. Changing a layer in the region pack reads it again.
* **What leaves this computer:** questions for whole public layers, and points on public roads and beside them. Never a
  house, a customer or an address.

## The mail archive

One person's mailbox, kept, indexed and read on the hub computer (`zorderz_hub/mail/`): search over years of mail and
the text inside its attachments, counts, and answers in plain words that point at the emails they rest on. It is off in
a new install and holds nothing until a mailbox is imported. Only import a mailbox whose owner knows and agrees: it is
their words, and those of everyone who wrote to them.

```sh
python -m zorderz_hub mail on                                      # `mail off`: it answers nobody; the files stay
python -m zorderz_hub mail import "/path/to/mailbox.mbox" --move   # stop it any time (Ctrl-C) and run it again
python -m zorderz_hub mail status
python -m zorderz_hub mail chat                                    # ask questions in this window
python -m zorderz_hub mail readers add wp_12                       # who may ask from the website
```

* **The file.** An `.mbox` export of the mailbox. Google Takeout writes one ("Mail" only, then unzip it), and so do most
  mail programs. `--move` puts it in the archive's folder, `--copy` keeps the original too, `--leave` reads it where it
  is. A folder of single messages (`.eml`) works too: they are written into one mailbox file first and stay as they are;
  leave spam and trash folders out of it. The import needs about 15% of the file's size for the index, says so first,
  and never changes the file. The same message in a second export is skipped.
* **Where it is.** `~/zorderz-hub/store/mail/`, a folder only the hub's user can open: `source/` holds the file as it
  came, `mail.sqlite` is the index, `exports/` is where `mail export` writes a message or an attachment. Attachments
  are not copied out: the index remembers where each one is in the file, so keep the file where it is.
  `mail check` reads a sample back and compares.
* **Attachments.** The text of Word, Excel, PowerPoint, OpenDocument, RTF, web and text files is read by the hub itself;
  PDF files need `pypdf` (`pip install pypdf`, before the import). Each attachment is read in a process of its own,
  with limits on its time and size. Pictures and scans are listed by name only.
* **Who may read it.** Nobody, until you add them on this computer with their website user id (the number after
  `user_id=` when their profile is open in the website's admin): `mail readers add wp_<id>`. The website must also say
  that the person may ask (a `mail_only` block on the sealed channel). Either one missing is refused, for an
  administrator too, and the refusal doesn't say whether there is mail. Taking somebody off the list, or `mail off`,
  works at once.
* **Whose mailbox.** Worked out from the messages labeled Sent in a Google Takeout file. For a file from another mail
  program, say it: `mail owner "Alex Sample" alex@example.com`. Labels in such a file are not believed: anybody can write
  that header.
* **Who is who.** `mail link-customers` marks everyone whose address is in the billing export (or in the CSV named as
  `customer_list` in the settings) as a customer; `mail party set @supplier.example vendor "Their name"` marks a vendor
  by address or whole domain. People at the business's own domain are `internal`. Then `kind:customer` narrows a search,
  and the counts split by it.
* **Questions.** "How many", "who most", "when first / last" and "what phrases do I use" are counted by rule. For anything
  else the closest emails are found, and the local model words an answer from those emails only, with [1], [2] pointing
  at them. A citation of an email it wasn't shown is taken out, and an amount or a long number that isn't in the emails is
  listed under the answer. With no model (or a busy one) you still get the emails.
* **What is logged.** The operation, counts and times. Never a question, a name or a word of mail. A local model server may
  keep a log of its own, with the emails it was shown in it: turn that off there.

Settings (the `mail` section of the settings file; an empty value means the hub works it out):

| Key | Default | What |
| --- | --- | --- |
| `mode` | `off` | only the word `on` turns the archive on |
| `readers` | `[]` | website user ids that may ask (`mail readers add`) |
| `dir` | | another folder for the archive |
| `owner_name`, `owner_addresses` | | whose mailbox it is (`mail owner`) |
| `company_domains` | | the business's mail domains; empty: the owner's own, unless it is a public mail service |
| `public_domains` | `[]` | more mail services anyone can have an address at, such as a local internet provider |
| `label_names` | `{}` | what an account in another language calls its folders: `{"sent": ["Gesendet"], "junk": ["Papierkorb"], "draft": ["Entwürfe"]}`; set it before the import |
| `answer_model` | | the local model that words answers; empty: `lmstudio.spec_model`, then its backup |
| `answer_seconds`, `sources`, `per_minute` | 120, 8, 30 | the model's time, the emails it is shown (12 at most), questions a person may ask in a minute |

The operations for the website (`mail_status`, `mail_search`, `mail_ask` and seven more) are described in
`zorderz_hub/mail/__init__.py`. This version of the website has no screen for them yet: the archive is used with the
commands above. It holds one mailbox; a second person's needs a hub of its own.
