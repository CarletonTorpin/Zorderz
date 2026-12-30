# Installing the Charts hub: a guide for an Ai agent

The Charts app draws charts of a business's own sales. The figures come from a **hub**: a small program on a computer the business owns, which reads the exports of its billing system. The website asks, the hub answers, and everything between them is sealed with two pairs of keys. Names, email addresses, phone numbers, and streets are used on the hub's computer for matching only and are never stored.

**It is optional.** Zorderz works without it, and Charts then says that it is in local mode. Set Zorderz up first ([`INSTALL-FOR-AI.md`](INSTALL-FOR-AI.md)), and come here when the person wants charts. Everything the hub can do is in [`hub/README.md`](../hub/README.md); this guide is the road from nothing to the first chart.

As in the install guide, every step has an action and a check. Do not go on until the check is right.

## Before you start

| What | Needed |
|---|---|
| A computer | A Mac or a Linux machine that stays on and awake. When it sleeps, Charts says that the hub may be asleep. |
| Python | 3.11 or newer. The one a Mac brings along is older: install one with Homebrew (`brew install python@3.12`) or from python.org. |
| A shell on that computer | You need one, or the person pastes the commands for you. A browser alone cannot do this. |
| A way in | The hub never opens a port to the internet. A tunnel the person runs brings the website's requests to it (step 5). |
| The website | Signed in as an administrator, and **the staging guard off**. The guard holds every request to the hub, on purpose, so that a copy of a site never asks the real one. On a test site, turning it off is the person's decision: outgoing email goes out again too. |

**What the person does:** choose the computer, sign in to the website, keep the copies of the two key files (step 2), and say yes to the tunnel, since it makes the hub reachable from outside.

## 1. Install

Put `VER` to the version of the site's own theme and apps: the hub is released with them.

```bash
VER=0.0.0                                  # the version Appearance -> Themes shows for Zorderz Core
PY="$(command -v python3.14 || command -v python3.13 || command -v python3.12 || command -v python3.11 || echo python3)"
"$PY" -c 'import sys; v = sys.version.split()[0]; sys.exit("Python " + v + " is too old: install 3.12 first") if sys.version_info < (3, 11) else print("Python", v, "is new enough")'

mkdir -p ~/zorderz-hub-app && cd ~/zorderz-hub-app
curl -fsSLO "https://github.com/CarletonTorpin/Zorderz/releases/download/v${VER}/zorderz-hub-${VER}.zip"
curl -fsSLO "https://github.com/CarletonTorpin/Zorderz/releases/download/v${VER}/zorderz-${VER}-checksums.txt"
shasum -a 256 -c --ignore-missing "zorderz-${VER}-checksums.txt"      # -> zorderz-hub-VER.zip: OK
unzip -oq "zorderz-hub-${VER}.zip"                                    # makes the folder hub
"$PY" -m venv venv
venv/bin/pip install -q -r hub/requirements.txt
```

Every command of the hub is run from its folder. This makes a short name for them, in this shell:

```bash
hub() { ( cd ~/zorderz-hub-app/hub && ../venv/bin/python -m zorderz_hub "$@" ); }
hub init                                   # -> Config: .../.config/zorderz-hub/hub.json
```

**On a server** where other people sign in, give the hub a user of its own first ([`hub/README.md`](../hub/README.md), "Install") and do all of this as that user.

**Another program already uses port 8787?** Change `port` in `~/.config/zorderz-hub/hub.json`, and use that number below. **A second hub on one computer?** Set `ZORDERZ_HUB_CONFIG_DIR` and `ZORDERZ_HUB_HOME` to folders of its own before `hub init`, in every shell and in the service of step 6.

## 2. Make the hub's keys

```bash
hub keys hub                               # -> The hub's public key, for the website's Charts settings: ...
hub keys init                              # -> Analytics key made (...)
hub keys status                            # -> analytics_key: ok, hub secret: ok
```

**Write the public key down now;** the website needs it in step 4. It is no secret. To see it again: `hub keys hub-public`.

**The person saves copies** of `~/.config/zorderz-hub/hub.secret` and `~/.config/zorderz-hub/analytics_key` somewhere safe. Do not read them out, print them, or send them anywhere. The analytics key cannot be made again: with another one every customer gets a new code name, and the hub refuses to import.

## 3. Give it something to count

The hub reads CSV files from `~/zorderz-hub/import`: the billing system's export of invoice lines, one row for each line. It knows the usual names of the columns (invoice number, date, status, client name, city, zip code, description, quantity, line total).

To try it without the business's numbers, make this small file. Its products are those of the example pack the hub starts with:

```bash
mkdir -p ~/zorderz-hub/import
cat > ~/zorderz-hub/import/made-up-invoices.csv <<'CSV'
Invoice #,Date Issued,Status,Client Name,Email,Address,City,Zip Code,Description,Quantity,Rate,Line Total
1001,2026-07-06,paid,Customer A,a@example.test,101 Example Street,Northtown,00011,Garden lamp,4,89.00,356.00
1002,2026-08-11,paid,Customer B,b@example.test,102 Example Street,Southport,00012,"Bench, oak finish",1,349.00,349.00
1003,2026-09-02,paid,Customer C,c@example.test,103 Example Street,Midvale,00015,Garden lamp,2,89.00,178.00
1004,2026-10-20,sent,Customer D,d@example.test,104 Example Street,Eastvale,00013,Wood planter,3,85.00,255.00
1005,2026-11-13,paid,Customer E,e@example.test,105 Example Street,Southport,00012,Garden lamp,6,89.00,534.00
CSV
hub import                                 # -> Store rebuilt: ... 'invoices_clean': 5 ...
hub selfcheck --accept                     # -> Self-check OK (...)
```

**Do not leave the last line out.** The hub checks itself three minutes after it starts and every night: past years must not change. `--accept` writes down the numbers it compares with (`~/zorderz-hub/golden_numbers.json`). Without that file nobody notices when the total of a past year changes, and sooner or later the website tells the administrator "The accepted numbers file (golden_numbers.json) wasn't found", although Charts works. Look at the totals with the person before you accept them.

For the real thing the person exports their invoices and puts the files there. Take the made-up file out first, delete `~/zorderz-hub/golden_numbers.json`, and run the last two lines again: the accepted numbers were those of the made-up invoices. The hub notices a changed folder within a minute. The names of their own products go into a copy of the example pack: `hub/README.md`, "The business's data".

## 4. Introduce the website and the hub to each other

1. On the website: **Charts -> Settings** in wp-admin, **Make a new key pair for this site**. The page then shows "This site's public key". The secret half stays sealed on the site; nobody sees it.
2. On the hub's computer, with that public key:

   ```bash
   hub keys site -- THE_SITES_PUBLIC_KEY    # -> The hub now accepts 1 website key(s); restart the hub service.
   hub serve                                # -> Charts hub VER on 127.0.0.1:8787 (sealed only)
   ```

   Leave it running. Without a website's key the hub refuses to start. (Keep the two dashes before the key: a key may begin with a dash itself.)

## 5. The way in: a tunnel

The hub listens on `127.0.0.1` only. A tunnel program on the same computer brings the website's requests to it. Any will do that ends at an `https://` address; this is Cloudflare's.

**To try it**, in a second shell, with no account:

```bash
brew install cloudflared                   # on Linux: Cloudflare's own package
cloudflared tunnel --url http://127.0.0.1:8787
```

It prints an address like `https://some-random-words.trycloudflare.com`. Such an address is for testing only: it changes each time the command starts, and it ends when that window is closed. A new one can take about five minutes until the website finds it. It does not work while `~/.cloudflared/config.yml` exists, which is there when the computer already has a tunnel of its own.

**For daily use** the person makes a named tunnel in their own Cloudflare account, with a name of their own domain, and points it at `http://127.0.0.1:8787`. They do that step: it needs their account.

**Check**, from anywhere: `curl -s -o /dev/null -w '%{http_code}\n' https://THE-ADDRESS/` says 404. That is right: the hub answers nothing but sealed requests.

Then on the website, **Charts -> Settings**:

| Field | What goes in |
|---|---|
| Hub address | `https://THE-ADDRESS/v1/rpc` (with `/v1/rpc` at the end) |
| Hub's public key | from step 2 |
| This site's secret key | leave it alone: it is set |
| Live site | leave it blank the first time: it becomes this site |

**Save hub connection.** The page says **"Connected ... It answers, and runs version VER."** Then open the Charts app and ask "garden lamps by month": a line chart comes up. The hub is installed.

**Was it only a test?** Then end it on the website too, before you close the windows: **Charts -> Settings**, empty **Hub address**, **Save hub connection**. Otherwise the website goes on asking a hub that is gone, and tells the person so by email. The keys stay, so a later test needs only the new address.

## 6. Let it start by itself

**On a Mac**, a LaunchAgent for the person's own user:

```bash
mkdir -p ~/Library/LaunchAgents
cat > ~/Library/LaunchAgents/org.zorderz.hub.plist <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>Label</key><string>org.zorderz.hub</string>
  <key>ProgramArguments</key><array>
    <string>$HOME/zorderz-hub-app/venv/bin/python</string><string>-m</string><string>zorderz_hub</string><string>serve</string>
  </array>
  <key>WorkingDirectory</key><string>$HOME/zorderz-hub-app/hub</string>
  <key>RunAtLoad</key><true/>
  <key>KeepAlive</key><true/>
  <key>StandardOutPath</key><string>$HOME/zorderz-hub/hub.out.log</string>
  <key>StandardErrorPath</key><string>$HOME/zorderz-hub/hub.err.log</string>
</dict></plist>
PLIST
launchctl bootstrap gui/$(id -u) ~/Library/LaunchAgents/org.zorderz.hub.plist
```

Stop the `hub serve` of step 4 first (Ctrl-C). It starts when the person signs in, so the Mac should sign in by itself after a restart and must not sleep (System Settings -> Energy). After a change to the config or the keys: `launchctl kickstart -k gui/$(id -u)/org.zorderz.hub`. To take it out: `launchctl bootout gui/$(id -u)/org.zorderz.hub`.

**On Linux**, the systemd unit in [`hub/README.md`](../hub/README.md), "Run it as a service", with the folders you used here.

A named tunnel has a service of its own (`cloudflared service install`); the person runs that command with the token from their account.

## When something goes wrong

| What you see | Why | What to do |
|---|---|---|
| "this copy of the site is not the live site, so the hub is not used here" | The staging guard is on, or the site's name is not under **Live site** | Ask the person whether the guard may go off here (`define( 'ZDZ_STAGING_GUARD', 'off' );`); name the site under Live site |
| "No website public key in the hub config" | `hub keys site` was not run | Step 4 |
| An email, "Charts has no answer from its hub" | The website asks its hub every five minutes, and the hub has been away for more than half an hour in business hours. One email for an outage, never two in a day; up to 2.2.1 it was called "Charts hub unavailable" and came each time the hub went away | After a test: nothing to repair, empty **Hub address** and save. A hub that is only switched on now and then: untick **Send an email when the hub needs a look** under Charts -> Settings. Otherwise the next two lines |
| An email, "The Charts hub asks for a look" | The hub's nightly self-check found what the email quotes. Charts works. The same finding comes again after a week | Look for the sentence in this table; most of them name the command to run |
| "It did not answer just now", or "Charts hub unavailable", and `https://THE-ADDRESS/` does not say 404 | The hub or the tunnel is not running, the computer sleeps, or a trial tunnel has got a new address | Start both; put the new address into Charts -> Settings |
| The same, and `https://THE-ADDRESS/` does say 404 | The address in Charts -> Settings lacks `/v1/rpc`, one of the two public keys is not the other side's, or the hub was not restarted after `hub keys site` | Compare the address and both keys, restart the hub |
| "The accepted numbers file (golden_numbers.json) wasn't found" | Nobody has accepted this hub's numbers yet (2.2.0 says so after three minutes, later versions after a week), or the file is gone. Charts works | `hub selfcheck --accept`, beside the running hub; no restart |
| "A past year's totals no longer match the accepted numbers" | The exports of past years changed: a correction, or another set of files | Look at what changed with the person. If it is right, delete `~/zorderz-hub/golden_numbers.json` and run `hub selfcheck --accept` |
| "no analytics key at ...", or the import says that the key is another one | The key file was moved or made anew | Put the saved copy back. Never make a new one on a hub that has data |
| `hub keys hub` "refused: ... already exists" | The hub has its key | That is as it should be. `hub keys hub-public` shows the public half again |
| Charts answers, and shows nothing | The export's words are not the pack's | `hub import` says what it could not read; `hub/README.md`, "The business's data" |

**Updating:** when the site is updated, take the hub's zip of the same version, unzip it over the old folder (`unzip -oq`), run the `pip install` line again, and restart the hub. The keys, the config, and the data are in other folders and stay.

**Never:** open the hub's port on the router, listen on another address than `127.0.0.1` or a private network's, copy a key file into a chat or a repository, or turn the staging guard off without the person's yes.
