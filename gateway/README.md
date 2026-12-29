# Zorderz gateways

Two small services that let a business keep some of its records in its own cloud storage instead of on the web host, and a
program that keeps a copy of the large ones on a computer it owns. All three are optional. Zorderz works without them, and
nothing here is ever loaded by WordPress.

| Folder | What it is | Who uses it |
| --- | --- | --- |
| `docs-gate/` | **The documents gateway.** The only way into a store of estimates, invoices and payments: a list in a database (Cloudflare D1) and one file per version of a document in a bucket (Cloudflare R2). With a second database it also keeps **the history**: a sealed copy of your billing system's own estimates and invoices. | The Document desk in Estimates |
| `media-gate/` | **The media gateway.** Takes large originals (3D photos and videos, scans) in parts, straight from the phone, seals each one under its own key and keeps it whole in a bucket (R2). | 3D files in Media and Camera |
| `media-mirror/` | **The mirror.** Pulls a copy of everything the media gateway stores onto a computer the business controls, and opens sealed copies with the master key alone. | You |
| `make-keys/` | Makes the secrets, on your own computer. | You |

Each gateway is one file of JavaScript that runs as a Cloudflare Worker in **the business's own Cloudflare account**. Nobody
else's service is involved.

## Do you need them?

- **The documents gateway**: when the team should be able to make, send and track estimates and invoices on the business's own
  store, with or without a billing system, and keep working while the billing system is down.
- **The history**, a part of the documents gateway: when you use a billing system, and want a second copy of what is in it, outside
  this website and outside that system, that only you can read.
- **The media gateway**: when people add files that are too large for the web host. A 3D video takes roughly 130 MB a minute,
  and a scan can take gigabytes.
- **The mirror**: when a second copy, outside the cloud, matters to you.

## Who can read what

| | Holds readable | Holds sealed | Never has |
| --- | --- | --- | --- |
| The documents store | temporary numbers, totals, dates, states, user ids, how a payment was made, the billing system's ids and numbers, short notes about the hand-over to it | names, addresses, email addresses, phone numbers, lines, notes, the customer's page link | the sealing key (`ZDZ_DOCS_KEY`): it stays on the website |
| The history | the billing system's ids, dates, states and amounts, and your salespeople's codes | everything else, the documents' numbers too | the sealing key |
| The media store | file sizes, kinds, dates, user ids | every file | |
| The media gateway | the files, for the moment they pass through | | who the customer is |
| The website | everything it shows | | the media master key, and the original files |

Every request to a gateway is signed. The documents gateway takes each request once and only from the website, and refuses a
customer detail that is not sealed. The media gateway takes an upload only with a ticket the website signed for that one file,
and shows a file only for a grant the website signed, which ends after a while.

## What to think about first

- **A Cloudflare account that belongs to the business**, with a payment method (R2 asks for one even while it costs nothing), and
  two-step sign-in. Whoever controls this account controls the stores.
- **What it costs.** A small business's documents gateway normally stays within the free allowances. The media gateway needs the
  Workers Paid plan, because sealing a part takes more processor time than the free plan gives one request; after that, what
  grows is storage. R2 charges for what is stored and for operations, not for what is downloaded. Look at Cloudflare's price
  page, reckon with a year of files, and decide who looks at the bill and who deletes what nobody needs.
- **Where the data lives.** If your customers' data has to stay in a certain region, choose it when you create the database and
  the buckets: it cannot be changed afterwards.
- **Time Travel.** D1 can go back in time by itself: 30 days on Workers Paid, 7 on the free plan. Read "The one rule" below
  before you ever use it.
- **Two keys that must never be lost** (`ZDZ_DOCS_KEY` and `MEDIA_KEK`). Decide now where they are kept: a password manager that
  more than one person can open, and paper in a safe place.
- **Tools.** Either [Wrangler](https://developers.cloudflare.com/workers/wrangler/), Cloudflare's command-line tool (it needs
  Node.js), or only a browser: each gateway is one file you can paste into the dashboard. Python 3.9 or newer for the keys and the
  mirror.

Unpack `zorderz-gateway-<version>.zip` somewhere on your own computer, or use the `gateway/` folder of the repository.

## 1. Make the keys

```sh
python3 gateway/make-keys/make_keys.py docs      # for the documents gateway
python3 gateway/make-keys/make_keys.py media     # for the media gateway
```

Each makes a folder in your home folder with the values for the Worker, the lines for the website, and the one key to keep. The
screen shows fingerprints only. **Put `KEEP-THIS.txt` into the password manager and onto paper now**, and note the fingerprint
beside it. Without Python, make each value yourself: `openssl rand -hex 32` for every secret and for `MEDIA_KEK`, and
`openssl rand -base64 32` for `ZDZ_DOCS_KEY`.

The two gateways never share a secret.

## 2. The documents gateway

**With Wrangler**, in `gateway/docs-gate`:

```sh
npx wrangler login
npx wrangler d1 create zdz-docs                  # prints the database id
npx wrangler r2 bucket create zdz-docs
cp wrangler.example.toml wrangler.toml           # then put the id in
npx wrangler deploy                              # prints the gateway's address
npx wrangler secret bulk ~/zorderz-docs-gateway-keys-.../worker-secrets.json
```

**In the dashboard:**

1. Storage & databases, D1: create a database `zdz-docs`. R2: create a bucket `zdz-docs`, and leave public access off.
2. Workers & Pages, Create, Start with Hello World, name `zdz-docs-gate`, Deploy. Then Edit code: select all, delete, paste the
   whole of `zdz-docs-gate.js`, Deploy.
3. Settings, Bindings: add the D1 database with the variable name `DB`, and the R2 bucket with the variable name `DOCS`.
4. Settings, Variables and Secrets: add `GATE_SECRET` with the type **Secret**.

The tables are made by the Worker on its first signed request. There is nothing to run in the database's console.

### The history of your billing system (optional)

A sealed copy of every estimate and invoice your billing system holds. The website fills it from the copies it has already, reads
the lines of the other estimates from the billing system once, and then keeps it in step: a change follows within an hour or two,
and everything is compared once a day. It never writes to the billing system. It lives in **a database of its own**, so nothing in
it can ever be taken for a document that still has to be sent there.

1. Make the second database, and leave it empty: `npx wrangler d1 create zdz-history`, or D1 in the dashboard.
2. Bind it to the documents gateway under the name `HISTORY`. With Wrangler: the lines for it stand in `wrangler.example.toml`. In
   the dashboard: the Worker, Settings, Bindings, **Add**, D1 database, variable name `HISTORY`. Add a row; never change `DB` or
   `DOCS`. Then open the desk's list at once: it must show what it showed before. An empty list means that `DB` was changed: point it
   back to `zdz-docs` before anybody makes anything.
3. Deploy `zdz-docs-gate.js` 1.1.0 or newer. `/health` then says `"history":true`. An older gateway goes on working for the desk; the
   website then says that the history waits for the gateway's update.
4. Check your copies of `ZDZ_DOCS_KEY`. What the history holds can be read with that key alone, so a history whose key is lost is
   worth nothing, and nobody would notice until the day it is needed. Take each copy you keep, the one in the password manager and
   the one on paper, and type it here:

   ```sh
   python3 gateway/make-keys/make_keys.py check-code
   ```

   The codes must be the same. A copy that is right gives the right code; no file and no screen holds it for you. Without Python:
   `read -rs K; printf 'zdz-docs-key-check|%s' "$K" | openssl dgst -sha256 | grep -oE '[0-9a-f]{64}' | cut -c1-12; unset K`.
5. On the Document desk, Admin, "History of your billing system": **On**, and type the code. Another code turns nothing on.

The first copy takes hours, because the billing system is asked gently. The invoices come from Commission's own copy of them
(Settings → Commission → Invoice copy: "Keep it, compare only" is enough), and the hourly read of the assistant's ledger
brings what changed. The panel says what is copied, what waits, and why.

**Off** stops everything of the history at once and deletes nothing. **Paused** goes on noting what changes and sends nothing. It
pauses by itself when the site has another sealing key or another address than the one it was turned on with, so that a copy of
the website never writes into the live history; only a person turns it on again.

## 3. The media gateway

**With Wrangler**, in `gateway/media-gate`:

```sh
npx wrangler r2 bucket create zdz-media
cp wrangler.example.toml wrangler.toml           # then put the website's address in ALLOW_ORIGINS
npx wrangler deploy
npx wrangler secret bulk ~/zorderz-media-gateway-keys-.../worker-secrets.json
```

**In the dashboard**, the same steps as above: a bucket `zdz-media` without public access, a Worker `zdz-media-gate` with the
whole of `zdz-media-gate.js`, the bucket bound as `MEDIA`, and then in Variables and Secrets the three secrets `GATE_SECRET`,
`MIRROR_SECRET` and `MEDIA_KEK` (type Secret) and the plain variable `ALLOW_ORIGINS` with the website's address, such as
`https://app.example.com` (several with commas between). In Settings, raise the CPU time limit to 300000 ms: opening the largest
file (4 GB) takes some 20 seconds of processor time, and the ordinary limit is 30. It is a ceiling, not a cost. Leave Workers Logs
off for this one: they keep the addresses people open, and a viewing address works for an hour.

Leave the bucket's own clean-up rule as it is: R2 drops the parts of an upload that was never finished after seven days.

## 4. Tell the website

Put the lines of `website.txt` into `wp-config.php`, with the addresses Cloudflare gave you, or enter the same values on Zorderz'
Credentials page:

| Setting | For |
| --- | --- |
| `ZDZ_DOCS_GATE_URL`, `ZDZ_DOCS_GATE_SECRET`, `ZDZ_DOCS_KEY` | the documents gateway |
| `ZDZ_MEDIA_GATE_URL`, `ZDZ_MEDIA_GATE_SECRET` | the media gateway |

Then turn the feature on in WordPress: "Document desk" under Zorderz → Settings, "3D uploads" under Zorderz → 3D uploads. Both ship off, and
cannot be used until their gateway answers. A staging copy of the website should have its own gateways, or none: with the live
values it would work on the live documents.

## 5. Check

Open `https://<your gateway>/health` in a browser. It says which version runs and what is set, never a value:

```json
{"ok":true,"service":"zdz-docs-gate","version":"1.1.0","ready":{"database":true,"bucket":true,"gate_secret":true},"history":false}
{"ok":true,"service":"zdz-media-gate","version":"1.0.0","ready":{"bucket":true,"gate_secret":true,"mirror_secret":true,"kek":true,"origins":true}}
```

A `false` under `ready` names the step to look at again (`kek` is the master key, `origins` is `ALLOW_ORIGINS`). `history` says whether the
optional second database is bound. Any other address opened in a
browser answers `not_found`, `unauthorized` or `not_configured`. If the website says that the gateway did not accept it, the two
copies of the secret differ, or a clock is more than five minutes wrong.

Then try each one: make an estimate for yourself on the Document desk, open it and void it; add a 3D file, open it and delete it.
Delete the folders with the keys once everything answers.

A gateway can also answer on a name of the business's own domain (the Worker's Settings, Domains & Routes). Then make sure that no
bot check, sign-in page or cache rule of that domain stands in front of it: it is the website's server that calls, not a person.

## 6. The mirror

On a computer that is on most of the time, with room for the files and its disk encrypted (macOS or Linux; on Windows, inside
the Windows Subsystem for Linux):

```sh
python3 gateway/media-mirror/media_mirror.py init      # asks for the gateway's address and MIRROR_SECRET
python3 gateway/media-mirror/media_mirror.py run       # one pass
python3 gateway/media-mirror/media_mirror.py status
```

Files go to `~/zorderz-media-mirror/files/`. By default they are the files themselves (`"mode": "open"`). With `"mode": "sealed"` in
`~/.config/zorderz-media-mirror/config.json` they stay sealed, and only the master key opens them. `min_free_gb` (40) and
`keep_deleted_days` (30) are there too. A change of mode counts for files fetched from then on.

Then let it run every ten minutes, one of these ways (use the full path of your own folder):

**cron** (Linux, macOS): `crontab -e`, and add

```
*/10 * * * * /usr/bin/python3 /home/you/gateway/media-mirror/media_mirror.py run
```

**systemd** (Linux): two files in `~/.config/systemd/user/`, then
`systemctl --user enable --now zorderz-media-mirror.timer` and `loginctl enable-linger`, so that it also runs while nobody is
signed in.

```ini
# zorderz-media-mirror.service
[Unit]
Description=Zorderz media mirror, one pass

[Service]
Type=oneshot
ExecStart=/usr/bin/python3 %h/gateway/media-mirror/media_mirror.py run
Nice=10
IOSchedulingClass=idle
```

```ini
# zorderz-media-mirror.timer
[Unit]
Description=Zorderz media mirror, every ten minutes

[Timer]
OnBootSec=2min
OnUnitInactiveSec=10min

[Install]
WantedBy=timers.target
```

**launchd** (macOS): `~/Library/LaunchAgents/zorderz.media-mirror.plist`, then
`launchctl bootstrap gui/$(id -u) ~/Library/LaunchAgents/zorderz.media-mirror.plist`. To stop it:
`launchctl bootout gui/$(id -u)/zorderz.media-mirror`.

```xml
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key><string>zorderz.media-mirror</string>
  <key>ProgramArguments</key>
  <array>
    <string>/usr/bin/python3</string>
    <string>/Users/you/gateway/media-mirror/media_mirror.py</string>
    <string>run</string>
  </array>
  <key>StartInterval</key><integer>600</integer>
  <key>RunAtLoad</key><true/>
  <key>ProcessType</key><string>Background</string>
  <key>LowPriorityIO</key><true/>
  <key>Nice</key><integer>10</integer>
</dict>
</plist>
```

Two runs never overlap. `status` ends with 1 when somebody should look, so any monitor can watch it.

**Packages.** The mirror needs none, unless `check` says that the gateway is not answering while a browser reaches it: then this
Python has no list of certificates, and wants `certifi`. Opening a sealed copy wants `cryptography`. Give both a Python of their own,
since many systems refuse packages for the shared one, and use it in place of `python3`, in the schedule too:

```sh
python3 -m venv ~/zorderz-python
~/zorderz-python/bin/pip install certifi cryptography      # then ~/zorderz-python/bin/python .../media_mirror.py run
```

**When it says "held":** the store suddenly lists far fewer files than the mirror has. That is usually a wrong bucket or a fault, so
the mirror moves nothing. If the files were really deleted, run `media_mirror.py release` and the next run goes on.

## Looking after them

### The one rule for the documents database

**Never put the documents database back to an earlier time while the catch-up to the billing system is on.** Everything that
reached the billing system after that moment would be waiting again, and would be made there a second time. `docs-gate/RESTORE.md`
says how to do it safely, step by step. The history's database is another matter: it can be put back, or replaced by an empty one,
without that care, and without touching the desk's (the last part of that page). If only the Worker misbehaves, roll back the Worker instead (Deployments, or
`npx wrangler rollback`): no data moves.

### Backing up the keys, and trying the backup

| Key | Lost means | Can it be changed? |
| --- | --- | --- |
| `ZDZ_DOCS_KEY` | No stored document can be read again, the history neither, and every customer's page link ends. Numbers, totals and states remain. | Not while documents are stored. |
| `MEDIA_KEK` | No stored original opens again. Openable copies on the mirror still do. | Not while files are stored: never set another one. |
| `GATE_SECRET` (each gateway), `MIRROR_SECRET` | Nothing: make a new one. | Any time. |

A key on paper is only a backup once you have tried it. `python3 gateway/make-keys/make_keys.py fingerprint` asks for the key, does not
show it, and says its fingerprint: it must be the one you noted. (The history asks for another code, `check-code`, which is noted
nowhere on purpose: it proves that the whole key was in your hands.) For the master key, go one step further: let the mirror fetch a
file in sealed mode and open it from paper with `python3 gateway/media-mirror/zdz3d_open.py <file>.sealed <out>`. That needs neither
Cloudflare nor the website, only the Python package `cryptography`.

### Changing a secret

Do it when somebody who knew one leaves, or when one may have been seen. Make a new value (`openssl rand -hex 32`), set it on the
Worker, then on the website or the mirror (`media_mirror.py init`). In the minutes between the two, requests are refused and
nothing is lost; uploads that are under way start again, and viewing links that are open end.

### Updating

Read the release notes, then `npx wrangler deploy` with the new file, or paste it over the old one and Deploy. Bindings and secrets
stay. The documents gateway adds any column its tables lack on the first request. `/health` shows the version that runs.
Update a gateway before the website when the release notes say so.

### Stopping one at once

Delete `GATE_SECRET` on the Worker. Every request then answers `not_configured`, and everything stored stays. Set the same value again
to go on.

### Your own copy of the documents store

The mirror copies media only. For the documents, `npx wrangler d1 export zdz-docs --remote --output=zdz-docs.sql` writes the list to a
file, and any S3 tool can copy the bucket. Both are useless without `ZDZ_DOCS_KEY`, so keep that too. The Worker keeps every
version of every document and never deletes one. The history is copied the same way: `npx wrangler d1 export zdz-history --remote
--output=zdz-history.sql`.

## For developers

In the documents gateway, `fb` in a name (`fb.queue`, `fb_state`, `from_fb`) always means **the billing system**, whichever one the
business uses. The gateway itself never talks to it: the website's catch-up does, and records here what happened.

The history's four operations (`hist.put`, `hist.get`, `hist.find`, `hist.stats`) are the last part of the file. `histDb()` is the only
place that opens `HISTORY`, and it hands on nothing else; a test reads the file for that. Which of two versions of a document wins
is decided inside the statement that writes it. A new operation goes there too, through `histOp()`.

Each Worker's own header describes its doors, how a request is signed and what it guarantees. `contract-vectors.json` holds signatures
worked out with a made-up secret: the tests of both Workers, of the mirror and of the website's PHP check themselves against that one
file. The error codes are fixed words (`not_found`, `changed`, `sent_to_billing`); the website has its own sentences for them.

The tests use invented data, and need no network and no packages (Node.js 22.13 or newer, Python 3.9 or newer; the opener's tests
also need `cryptography`, and are skipped without it):

```sh
node gateway/docs-gate/test-docs-gate.mjs
node gateway/docs-gate/test-history.mjs
node gateway/docs-gate/test-restore.mjs
node gateway/media-gate/test-media-gate.mjs
(cd gateway/media-mirror && python3 -m unittest test_media_mirror)
(cd gateway/make-keys && python3 -m unittest test_make_keys)
```

`node gateway/docs-gate/serve-local.mjs` and `node gateway/media-gate/serve-local.mjs` run the real gateways on this computer, in
memory, for trying the website's side without a Cloudflare account. The mirror's tests use the second one to check the whole
chain: the gateway seals, the mirror fetches, and the opener opens with the key alone.
