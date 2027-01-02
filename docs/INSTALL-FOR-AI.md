# Installing Zorderz: a guide for an Ai agent

This document is written for an autonomous Ai agent installing Zorderz onto a WordPress site start to finish. It is deliberately precise and ordered. Every step has an **action** and a **verification**; do not advance until the current step's verification passes. The procedure is idempotent where possible, so a re-run after a partial failure is safe.

Zorderz is an integration platform, not a replacement for a business's tools. Installing it means: getting the platform onto the site, confirming the REST surface answers, and then giving the install its data, either by importing a Company Data bundle or by configuring it by hand. It does **not** mean inventing any business data; nothing about a real business is seeded, and you must not fabricate any.

[`AGENTS.md`](../AGENTS.md) comes first: it says which path fits your tools and what the person does instead of you. This guide has the steps. Throughout, `SITE` is the site's base URL without a slash at the end (for example `https://example.test`). Replace it.

**A plain first install needs little of this guide.** "The short path" below is the whole of it on one page, once for a shell and once for a browser. Go to the numbered step a line names when it does not come out as written, and to step 8 to set the site up with the person. "Worked example: a managed host" near the end shows one real install, screen by screen. The rest is for imports, updates, and trouble.

---

## The shape of an install (read this first)

There are two independent choices. Make both before you start.

**How the platform gets on the site:**
- **One upload (default).** Upload and activate the theme only. The active theme installs and activates the apps bundle for you (it ships a copy inside itself). This is the fewest steps and the recommended path.
- **Two artifacts.** With WP-CLI, or on a host where the theme cannot write to `wp-content/plugins`, install the theme and then the apps plugin as two separate zips. A notice in wp-admin says when the theme could not write; nothing is lost.

**How the install gets its data:**
- **Import a Company Data bundle (fast, complete).** If you have a bundle exported from another Zorderz install, import it. It restores the entire business (settings, catalog, roster, estimates, orders, receipts, chats, knowledge base, internal messaging, media files) and the WordPress site settings in one step. This is the fastest way to a populated, ready-to-use install. See step 8A.
- **Configure by hand (fresh business).** No bundle? Give the install an identity through the Business Profile or an Identity Pack, then fill the catalog and roster yourself. See step 8B. Somebody who works alone needs none of that first: see step 8.
- **Load the bundled sample company (to explore only).** Just evaluating? A build that ships the seed exposes a one-click loader for a *fictional* demo company, so you can look around before entering any real data. This is for evaluation, not production. See step 8C.
- **Read in a setup file (a business of one).** A small `.json` that a person filled in on a page: business details, prices, and kinds of work, with no people and no records. See step 8D.

Either way, connection **secrets are never carried** and must be reconnected on the new install (step 9).

---

## The short path

### With a shell and WP-CLI

Run `wp` in the site's folder and as the user who owns the site's files (for example `sudo -u www-data wp ...`). As root or another user it leaves files the site cannot update later, and the theme cannot install the apps.

```bash
SITE=https://example.test            # the site's address, no slash at the end
ADMIN_USER=admin_login               # an administrator's login name
ZONE=America/New_York                # the business's time zone: ask the person
FILES=/tmp/zorderz-release           # any folder outside the site

# 1. The latest release, checked (step 2)
REPO=https://github.com/CarletonTorpin/Zorderz
VER="$(git ls-remote --tags --refs "$REPO.git" 'v*' | sed 's#.*refs/tags/v##' \
  | grep -E '^[0-9]+\.[0-9]+\.[0-9]+$' | sort -t. -k1,1n -k2,2n -k3,3n | tail -1)"
mkdir -p "$FILES"
curl -fsSL -o "$FILES/zorderz-${VER}-checksums.txt" "$REPO/releases/latest/download/zorderz-${VER}-checksums.txt"
curl -fsSL -o "$FILES/zorderz-theme-${VER}.zip" "$REPO/releases/download/v${VER}/zorderz-theme-${VER}.zip"
curl -fsSL -o "$FILES/zorderz-apps-${VER}.zip" "$REPO/releases/download/v${VER}/zorderz-apps-${VER}.zip"
( cd "$FILES" && sha256sum -c --ignore-missing "zorderz-${VER}-checksums.txt" )       # -> both zips: OK

# 2. Permalinks and the time zone (step 3)
wp rewrite structure '/%postname%/' --hard
wp option update timezone_string "$ZONE"

# 3. On a test site only: hold email and everything sent to other services (step 4)
wp config set ZDZ_STAGING_GUARD on --type=constant

# 4. The theme, then the apps (steps 4 and 6)
wp theme install "$FILES/zorderz-theme-${VER}.zip" --activate
wp plugin install "$FILES/zorderz-apps-${VER}.zip" --activate --force
wp rewrite flush --hard

# 5. Look at the result (steps 7 and 10)
wp theme get zorderz --field=version                                       # -> $VER
wp plugin get zorderz-apps --field=version                                 # -> $VER
wp plugin is-active zorderz-apps && echo "apps active"                     # -> apps active
curl -fsS "$SITE/wp-json/?n=$(date +%s)" | grep -oE '"zorderz\\?/v1"' | head -1    # -> "zorderz\/v1"
curl -fsS "$SITE/zdz-manifest.json?n=$(date +%s)"                          # -> JSON, not a web page
wp --user="$ADMIN_USER" eval '
$r = rest_do_request( new WP_REST_Request( "GET", "/zorderz/v1/integration-health" ) );
foreach ( $r->get_data()["checks"] as $c ) { echo $c["pass"] ? "PASS " : "FAIL ", $c["name"], ": ", $c["detail"], "\n"; }'
                                                                           # -> every line begins with PASS
```

Lines that begin with `[zdz-staging-guard]`, or say on the first run that an app has set itself up, are normal; `2>/dev/null` after a command hides them. If `/wp-json/` answers 404, see step 3 (Apache).

What a shell cannot do here: import a Company Data bundle, load the sample company, or enter keys. Those are pages in wp-admin, for a browser in which the person has signed in.

### With a browser

Ask the person to sign in to wp-admin in the browser you drive. If it has no window they can reach, use the shell path, or ask them to do these steps.

1. Download the zips of the latest release and check them (step 2). The theme zip is enough for a first install.
2. **Settings -> Permalinks -> Post name -> Save Changes.** Then read the box beside **Custom Structure**: it says `/%postname%/`. If it says `/index.php/%postname%/`, see step 3 before you go on.
3. **Settings -> General -> Timezone**: a city in the business's zone, then **Save Changes**. Ask the person which.
4. On a test site: ask the person for the staging guard line now (end of step 4).
5. **Appearance -> Themes -> Add Theme -> Upload Theme**, the theme zip, **Install Now**, **Activate**. A green notice says "Zorderz Apps were installed and activated automatically."
6. **Appearance -> Themes** (click Zorderz Core) and **Plugins** (the Zorderz Apps row) show the same version, the release's.
7. `SITE/zdz-manifest.json?n=3` opens as JSON, and `SITE/wp-json/?n=3` lists `zorderz/v1`. (The number keeps you from reading a copy the host made earlier; take a new one each time.)
8. **Zorderz -> Business Profile**: at least the business's name, main phone, city, and country, as the person gave them, then **Save Business Profile** (step 8B). Leave this out for somebody who works alone: Zorderz asks for the name before their first email goes (step 8).
9. **Tools -> Zorderz Integration Health -> Run All Checks**: every check passes.
10. In a private window, `SITE/` and `SITE/wp-admin/` both show the sign-in page with the business's name (the site's title, until the business has one). Tell the person how sign-in works from now on (end of step 4).

Then set it up with them: step 8.

### The zip in parts

For a browser tool that attaches files, only not such large ones, and that can run JavaScript in the page. It has been done this way on a managed host.

1. Split the checked zip into parts your tool takes: `split -b 3500000 -d zorderz-theme-VER.zip part-`.
2. On the upload page, add a file input of your own: `const i = document.createElement('input'); i.type = 'file'; i.id = 'parts'; document.querySelector('form.wp-upload-form').before(i); window.parts = {};`
3. Attach one part to it, then keep it: `for (const f of document.getElementById('parts').files) parts[f.name] = f;`. Repeat for each part.
4. Join them, compare the checksum with the release's, and only then put the file into WordPress's own form (`themezip` for the theme, `pluginzip` for the apps):

   ```js
   const zip = new File(Object.keys(parts).sort().map(k => parts[k]), 'zorderz-theme-VER.zip', { type: 'application/zip' });
   const sum = [...new Uint8Array(await crypto.subtle.digest('SHA-256', await zip.arrayBuffer()))].map(b => b.toString(16).padStart(2, '0')).join('');
   if (sum === 'THE SUM FROM THE CHECKSUMS FILE') {
     const d = new DataTransfer(); d.items.add(zip);
     const box = document.querySelector('input[name=themezip]');
     box.files = d.files; box.dispatchEvent(new Event('change', { bubbles: true }));
   }
   ```

5. Press **Install Now**.

---

## 0. Conventions

- **Three execution paths are given where they differ: WP-CLI, REST/HTTP, and browser (wp-admin).** Use WP-CLI if you have shell access to the host; it is the most reliable. Use REST/HTTP if you only have network access plus an administrator account: it can check a site, but **it cannot install Zorderz**, because WordPress has no REST call that uploads a theme or plugin; ask the operator to upload and activate the theme (step 4), then go on with the checks over HTTP. Use the browser path if you are a browser-driving agent; the wp-admin UI locations are named. **The Company Data export/import (step 8A) are wp-admin features and have no WP-CLI command; drive them in the browser or through a logged-in session that carries their nonces.**
- **Authenticated REST calls** use an [Application Password](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/): `curl -u "ADMIN_USER:APP_PASSWORD" ...`. Create one under **Users -> Profile -> Application Passwords**, or with `wp user application-password create ADMIN_USER zorderz-setup --porcelain`. **WordPress takes Application Passwords only over HTTPS.** On a plain `http://` site every such call answers 401 even with the right password (WP-CLI makes one there without a warning, and the profile page says that HTTPS is needed). On a test site without HTTPS, take the browser's nonce or WP-CLI (both in step 7), or set `WP_ENVIRONMENT_TYPE` to `local` in `wp-config.php` and wait a few seconds (that turns the staging guard on as well, step 4). When you are done, delete the password you made: `wp user application-password list ADMIN_USER --fields=uuid,name`, then `wp user application-password delete ADMIN_USER UUID`.
- **Browser-driving agents, four things that will bite you if you do not know them:**
  1. **Do not click a file input.** It opens a native OS file picker you cannot see or drive. Set the file on the `<input type=file>` element directly (your framework's file-upload primitive), then submit. **If your tool cannot attach a file** (many browser extensions cannot), open the upload form and ask the operator to choose the zip, then continue with Install and Activate yourself. **Mind the size too:** the theme zip is about 13 MB, and some tools that do attach files stop at a few MB (one browser extension's limit is 3.8 MB). If yours refuses the file, ask the operator to choose it rather than looking for a way round: fetching the zip from GitHub inside the wp-admin page fails (GitHub's downloads send no cross-origin header), and the operating system's file picker belongs to the browser. **There is one way that works, if your tool attaches small files and also runs JavaScript in the page:** send the zip in parts and join them there ("The zip in parts", below the short path).
  2. **If a submit button click seems to miss, submit the form programmatically** (`inputElement.form.submit()`). WordPress upload forms (theme, plugin, and the import form) are ordinary forms; this is reliable.
  3. **After an upload installs, follow the result screen's "Activate" / "Activate Plugin" link** rather than hunting for a button.
  4. **Managed hosts often log in to wp-admin by SSO** (no password to type), and may return **transient 502s that clear on retry**. A 502 on one request while others succeed, and that recovers on its own, is host infrastructure, not a Zorderz fault. Wrap requests in a bounded retry; do not treat a self-clearing 502 as a code failure.
- **Never disable TLS verification** and never route around an OAuth step. Guarded actions (applying an Identity Pack, running a real import) require a human-style confirmation or a nonce by design.
- **Fail loudly.** If a verification fails, stop and diagnose using the Failure Handling section; do not proceed and hope.

---

## 1. Preconditions

**Action:** Confirm the target environment meets the floor.

| Requirement | Minimum |
|---|---|
| WordPress | 6.5 |
| PHP | 8.0 |
| Database | MySQL 5.7+ or MariaDB 10.3+ |
| Access | shell + WP-CLI, **or** an admin account in a browser (an Application Password alone can check a site, not install) |

**Verify:**

```bash
wp core version                                # -> 6.5 or higher
wp eval 'echo PHP_VERSION, "\n";'              # -> 8.0 or higher
wp db query 'SELECT VERSION()' --skip-column-names    # -> MySQL 5.7+ or MariaDB 10.3+
```

The shell's PHP can be another version than the website's. **Tools -> Site Health -> Info** shows the website's own.

REST-only equivalent (WordPress does not expose its version unauthenticated by default, so confirm reachability and that the site is a REST-enabled WordPress):

```bash
curl -fsS "SITE/?rest_route=/" | sed -n 1p | cut -c1-200      # -> JSON, not HTML
```

(This form works on any permalink setting. `SITE/wp-json/` returns the homepage on a fresh site, whose permalinks are still Plain, until step 3.) Browser path: **Tools -> Site Health -> Info** lists the WordPress, PHP and database versions.

If any check fails, stop: this environment cannot run Zorderz yet.

---

## 2. Obtain the artifact(s)

**Do not hardcode a version.** This guide deliberately names no release number, and neither should your installer. The single source of truth is the **latest published release**: the version is authored once in the theme's `style.css`, and `build.sh` carries it into the two zip filenames and the release tag, so the release itself is the manifest. Read the current version and the asset filenames from that release, then use them for the rest of this guide. (Copying a version out of any document, including this one, is how installs drift out of date.)

**Action:** Resolve the latest release, then set `VER` to its version.

```bash
# The approved manifest is the latest release. The theme and apps zips upgrade
# together in lockstep, so they always share one version.
REPO=https://github.com/CarletonTorpin/Zorderz

# From the release tags: works wherever git can reach GitHub, including sandboxes
# whose network proxy refuses GitHub's API and web pages.
VER="$(git ls-remote --tags --refs "$REPO.git" 'v*' | sed 's#.*refs/tags/v##' \
  | grep -E '^[0-9]+\.[0-9]+\.[0-9]+$' | sort -t. -k1,1n -k2,2n -k3,3n | tail -1)"

# Or from GitHub's API, where it answers:
# VER="$(curl -fsSL https://api.github.com/repos/CarletonTorpin/Zorderz/releases/latest \
#   | grep -oE '"tag_name": *"v?[0-9]+\.[0-9]+\.[0-9]+"' | grep -oE '[0-9]+\.[0-9]+\.[0-9]+')"

echo "$VER"     # three numbers: the latest release's version

# Confirm it is the release GitHub marks Latest. This address answers only with the
# Latest release's own files, so it fails (404) for any other version.
curl -fsSLO "$REPO/releases/latest/download/zorderz-${VER}-checksums.txt"
```

**Do not take the version from a page you read with a fetch or page-reading tool.** Such tools can hand back a cached copy, and a cached release page can show an older release as Latest well after a newer one is out. Use the tags or the API above, and the check after them. A browser you drive shows the live page, so `https://github.com/CarletonTorpin/Zorderz/releases/latest` opened in it is fine.

**Action:** Download the theme and apps zips from that release. Their addresses follow from `VER`, so you never need the release page's asset list (it loads late, and some page readers never show it):

```bash
curl -fsSLO "$REPO/releases/download/v${VER}/zorderz-theme-${VER}.zip"
curl -fsSLO "$REPO/releases/download/v${VER}/zorderz-apps-${VER}.zip"    # for the fallback and for updates
shasum -a 256 -c --ignore-missing "zorderz-${VER}-checksums.txt"        # both: OK
```

Browser path: open those addresses (with the real version in place of `${VER}`), or the release page in the browser itself. The release also carries two optional zips; skip both on a normal install. `zorderz-hub-${VER}.zip` is the Charts hub, which runs on a separate computer the business controls (see `docs/HUB-FOR-AI.md`); the Charts app works in local mode without it. `zorderz-gateway-${VER}.zip` holds the gateways, which run in the business's own Cloudflare account (see `gateway/README.md`); only the Document desk and 3D uploads use them, and both ship off. Neither is ever uploaded to WordPress. The checksums file, `zorderz-${VER}-checksums.txt`, covers all four: `shasum -a 256 -c --ignore-missing zorderz-${VER}-checksums.txt` checks the zips you downloaded (`--ignore-missing` skips the ones you left out; `sha256sum -c --ignore-missing` works the same way).

- `zorderz-theme-${VER}.zip`: the theme (platform kernel + Core services). **On the default one-upload path this is the only file you need**, because the theme carries the apps bundle inside it.
- `zorderz-apps-${VER}.zip`: the apps bundle (32 apps) on its own. You need this for the two-artifact fallback (step 6) and for **every update of an existing site** (see "Idempotency and failure handling").

**Verify** each zip you have is intact with the expected top-level folder:

```bash
unzip -Z1 "zorderz-theme-${VER}.zip" | head -1                     # -> zorderz/
unzip -Z1 "zorderz-theme-${VER}.zip" | grep -m1 'zorderz/style.css'
unzip -Z1 "zorderz-theme-${VER}.zip" | grep -m1 'zorderz/bundled/zorderz-apps/zorderz-apps.php'   # the vendored apps
unzip -Z1 "zorderz-apps-${VER}.zip"  | grep -m1 'zorderz-apps/zorderz-apps.php'                   # only if using the fallback
```

Theme slug is `zorderz`; plugin slug is `zorderz-apps`.

> Building from source instead of a release? Run `./build.sh`. It reads the version from `style.css` and produces both zips (named `zorderz-theme-<version>.zip` and `zorderz-apps-<version>.zip`), vendoring the apps into the theme. A raw source checkout has no vendored apps, so on a raw checkout the auto-installer will fall back to the two-artifact path (step 6); a built release zip will not.

---

## 3. Set pretty permalinks to Post name, and the time zone

Do the permalinks **before** verifying any route. Under WordPress's default plain permalinks, `/wp-json/` returns the homepage as HTML and `/zdz-manifest.json` will not resolve. (An import in step 8A will also set this for you, but set it first so your verifications work.)

**Action (WP-CLI):**

```bash
wp rewrite structure '/%postname%/' --hard
wp rewrite flush --hard
```

**Action (wp-admin):** Settings -> Permalinks -> **Post name** -> **Save Changes**.

**Verify**, both: the setting, and that the server follows it.

```bash
wp option get permalink_structure                                    # -> /%postname%/
curl -s -o /dev/null -w '%{http_code}\n' "SITE/wp-json/?n=1"         # -> 200
```

In a browser, read the box beside **Custom Structure** on the same page, then open `SITE/wp-json/?n=1`: it shows JSON.

**Put `?n=` and a new number behind every address you check signed out.** Managed hosts keep copies of pages for visitors, `/wp-json/` too. One keeps it for ten minutes: ask before the install and again after it, and the second answer is the old one, without `zorderz/v1`, although everything is fine.

- **WP-CLI warns "Regenerating a .htaccess file requires special configuration", and `/wp-json/` answers 404.** On Apache and LiteSpeed the addresses need the `.htaccess` file, and WP-CLI writes it only when it has been told that the server rewrites addresses. Put these two lines into `~/.wp-cli/config.yml` and run the commands above again, or have a signed-in administrator press Save Changes on the Permalinks page. On nginx the warning means nothing.

  ```yaml
  apache_modules:
    - mod_rewrite
  ```

- **The box says `/index.php/%postname%/`.** WordPress takes this server for one that cannot rewrite addresses. Do not go on like this: with the theme active, `SITE/wp-admin/` would then send a signed-out person round in circles ("too many redirects"). Choose **Custom Structure**, type `/%postname%/`, save, and open `SITE/wp-json/?n=2`. JSON: go on. Anything else: the server needs its rewrite rule for WordPress first; ask the host.

**The time zone.** A new WordPress goes by UTC until somebody chooses a zone, and then hours, visits, and "today" are hours away from the business's day. Use the zone the operator named; if none was named, ask, and do not guess it from the server. (A Company Data import in step 8A brings the business's own. While no zone is set, Home offers an administrator the zone of the device they hold.)

**Action (WP-CLI):** `wp option update timezone_string 'America/New_York'` (the operator's own zone in place of this example)

**Action (wp-admin):** Settings -> General -> **Timezone**, a city in the business's zone -> **Save Changes**.

**Verify:** `wp option get timezone_string` answers with the zone. Without one, the health check "One clock" of step 10 fails.

---

## 4. Install and activate the theme: FIRST (this also brings the apps)

The theme is the platform. It must be active before the plugin, because it defines the roles, the shared media store, the plugin-registration API and the `zorderz/v1` REST namespace the apps depend on. **This ordering is not enforced by WordPress.** On the one-upload path the ordering takes care of itself: the theme is active first (by definition) and then installs the apps.

**Action (WP-CLI):**

```bash
wp theme install /path/to/zorderz-theme-${VER}.zip --activate
```

**Action (wp-admin / browser):** Appearance -> Themes -> **Add Theme** ("Add New" in older versions of WordPress) -> Upload Theme -> choose the theme zip -> **Install Now** -> **Activate**.

On the next admin page load as an administrator, the theme's `ZDZ_Apps_AutoInstall` copies the vendored apps into `wp-content/plugins/zorderz-apps` and activates them. It acts **once**, never overwrites an apps copy that is already present, and never re-activates apps you later deactivate. An admin notice reports what happened; the good one begins "Zorderz Apps were installed and activated automatically."

**Verify** the theme is active and the REST namespace exists:

```bash
wp theme list --status=active --field=name        # -> includes zorderz
wp theme get zorderz --field=version              # -> equals $VER (from step 2)
curl -fsS "SITE/wp-json/?n=$(date +%s)" | grep -oE '"zorderz\\?/v1"' | head -1   # -> "zorderz\/v1" (WordPress writes the slash as \/)
```

If `zorderz/v1` is absent although the number was new, the theme is not active; do not continue.

**Then verify the apps came up automatically:**

```bash
wp plugin list --status=active --field=name       # -> includes zorderz-apps
wp plugin get zorderz-apps --field=version        # -> equals $VER; matches the theme (they ship in lockstep)
```

In a browser: **Appearance -> Themes**, click Zorderz Core, and **Plugins**, the Zorderz Apps row. Both show the release's version.

- If `zorderz-apps` is active, **skip steps 5 and 6** and go to step 7.
- If it is not, do step 5, and if that does not help either, step 6.

**Sign-in is different from now on. Tell the person before they sign out.** Everybody who is signed out, at `SITE/wp-admin/` too, now sees the site's own sign-in page. It asks for an email address and sends a code; it has no box for a password. The WordPress password still works at `SITE/wp-login.php`, and so does a managed host's own button to wp-admin. So the site has to be able to send email: have the person ask for a code in a private window while they are still signed in elsewhere. While the staging guard is on, email is held: the page says to look for a code that never comes, and `SITE/wp-login.php` is the way in.

**On a test site: turn the staging guard on now, before any key is entered.** The guard holds outgoing email (sign-in codes too) and every outgoing write to another service (billing, CRM, Ai and hub calls), and pauses scheduled jobs. It turns itself on for a copy of a live site, and where WordPress itself reports the environment type `staging`, `development`, or `local`. **What the host calls the site does not count.** A managed host's "Staging" environment can report `production` all the same, and then the guard stays off: look at **Tools -> Site Health -> Info -> WordPress -> Environment type**. There, and on any fresh site of its own (it records itself as the live site on the first admin visit), you turn it on:

```bash
wp config set ZDZ_STAGING_GUARD on --type=constant
```

Without a shell, the line `define( 'ZDZ_STAGING_GUARD', 'on' );` goes into `wp-config.php` above "That's all, stop editing!". wp-admin cannot edit that file, so a browser-only agent cannot do this itself. Ask the operator to add the line over SFTP or SSH, or with the host's file manager. If that cannot be done, enter no credentials on that site. The admin bar shows "STAGING GUARD ON" when it is active.

---

## 5. If the apps are not active yet

The auto-installer runs when an administrator loads a page of wp-admin. Load one, **signed in** (a signed-out visit only shows the sign-in page), then repeat step 4's check of the apps. Current versions of WP-CLI run `wp plugin` and `wp theme` commands like such a page, so the next `wp plugin list` often has the apps already; it does not when `wp` runs as another user than the owner of the site's files. If they are active now, skip step 6.

---

## 6. Install and activate the apps plugin by hand

With WP-CLI you can always do this, right after the theme. `--force` makes it safe when the theme has installed them in the meantime; without it, WP-CLI then stops with "No plugins installed", and the apps that are there stay as they are.

**Action (WP-CLI):**

```bash
wp plugin install /path/to/zorderz-apps-${VER}.zip --activate --force
```

**Action (wp-admin / browser)**, only if the apps are still not active: Plugins -> **Add Plugin** ("Add New" in older versions of WordPress) -> Upload Plugin -> choose the apps zip -> **Install Now** -> **Activate Plugin**.

Activation runs each app's first-run work (table creation, scheduling) and flushes rewrite rules. Each app registers with the theme on `after_setup_theme`; an app whose dependencies are missing declines to register rather than failing. There must be **no** admin notice reading "Zorderz Apps needs the Zorderz theme to be active"; if you see it, the theme is not active (step 4).

---

## 7. Flush rewrite rules and verify the platform is answering

```bash
wp rewrite flush --hard
```

Browser path: Settings -> Permalinks -> **Save Changes**, without changing anything.

Run all of these; they are the core acceptance checks.

**Public (no auth):**

```bash
# 1. The generated web app manifest resolves as JSON (proves permalinks + theme).
curl -fsS -H 'Accept: application/manifest+json' "SITE/zdz-manifest.json?n=$(date +%s)" | sed -n 1p | cut -c1-200
#    Expect a JSON object, signed in or not (browsers fetch it without cookies).
#    If you get HTML, permalinks are wrong (step 3).

# 2. The REST index lists the Zorderz namespace.
curl -fsS "SITE/wp-json/?n=$(date +%s)" | grep -oE '"zorderz\\?/v1"' | head -1   # -> "zorderz\/v1" (WordPress writes the slash as \/)
```

**Authenticated (admin Application Password over HTTPS, WP-CLI, or a signed-in browser):**

```bash
# 3. The Party roster service answers.
curl -fsS -u "ADMIN_USER:APP_PASSWORD" "SITE/wp-json/zorderz/v1/party/people"
#    Expect a JSON object whose "people" array lists the roster (on a fresh install,
#    just the administrator). 200, not 404/401.

# 4. The Item Engine publishes its (empty) catalog and the fixed two-type model.
curl -fsS -u "ADMIN_USER:APP_PASSWORD" "SITE/wp-json/zorderz/v1/item-engine/catalog"
#    Expect {"version":...,"empty":true,"types":["product","service"],"subtypes":[...],"items":[]}
```

**Browser agents need no Application Password for checks 3 and 4.** From any page of the signed-in site, get WordPress's REST nonce and send it with the session's cookies:

```js
const nonce = await (await fetch('/wp-admin/admin-ajax.php?action=rest-nonce', { credentials: 'same-origin' })).text();
const people = await (await fetch('/wp-json/zorderz/v1/party/people', { credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce } })).json();
```

**Nor does an agent with WP-CLI:** the same questions, asked inside WordPress as an administrator.

```bash
wp --user=ADMIN_USER eval '$r = rest_do_request( new WP_REST_Request( "GET", "/zorderz/v1/party/people" ) ); echo $r->get_status(), " ", wp_json_encode( $r->get_data() ), "\n";'
```

Either way no new credential is created on the person's site.

If checks 1-4 pass, Zorderz is installed and running. Now set it up with the person: step 8.

---

## 8. Set it up with the person

The install is the smaller half. An empty Zorderz means little to somebody who has never seen it, so do not stop at "it is installed". Ask one question, and wait for the answer:

> What is this site for? (1) Just looking around. (2) My own business, and I work alone. (3) My own business, with a team. (4) Moving from another Zorderz.

| Answer | What you do | Step |
|---|---|---|
| 1. Looking around | Load TestCo, the made-up company, and show them the guided tour. **Only on a site they can throw away:** nothing takes it out again, so the real business starts on a fresh site | 8C |
| 2. Alone | Open the home screen first. It asks **"Who is this for?"**, and they press **Just me** (see below). Then read in their setup file if they have one (8D; one they saved out of a practice copy goes in right there, under **I have a Zorderz file**). Without one they can write their first estimate at once | 8D or below |
| 3. A team | Open the home screen first and let them press **Me and a team**. Then the walk below | 8B |
| 4. Moving | Import the Company Data file | 8A |

**"Who is this for?"** A new site asks this once, on the home screen, and only its administrator, while there is one person and no work on it. So let them answer before the walk makes the first estimate. **Just me** keeps seven apps on home (Estimates, Jobs, Schedule, Hours, Camera, Media, and Notes), puts their day at the top, leaves out every step that needs a second person, and lets a strong password open the app when email is down. The other apps are put away, not turned off: search still opens them, and **Add apps** at the end of the tiles brings them back. **Me and a team** keeps every app on home and puts the day at the top of them, with **New estimate** as the first step. Either answer takes the clock of the device it was pressed on while the site has none. Neither is final: somebody who hires later presses **I have a team now** under Add apps. If the question does not come, there is already work or a second person on the site. Then **Choose the apps on home**, under Settings on the home screen, sets the apps and the day, and wp-admin -> Settings -> Zorderz Jobs has **Single-operator mode**.

**After "Just me" nothing has to be filled in first.** Do not walk somebody who works alone through forms. Let them press **New estimate** and type it any way they like ("fix fence 200, Mike, 701 555 0133"), or paste what a customer wrote: what is missing, like a price, is asked for beside its line. **Save and send it** goes on to the email, or to a text from their own phone when there is only a phone number. Zorderz sends no text itself: their Messages app opens with the words, and they say whether it went. **Remember these prices for next time** puts those prices into their list, what they do most and the customers they wrote to come up by themselves on the next estimate, the business's name is asked for before the first one goes, the job asks for the address, how customers pay and when an invoice is due are asked before the first invoice, and the clock came from their device. The rest waits under **Fill it all in** on home and **Your business** under **Settings**, the last button at the bottom: name and phone, address, logo, prices, ways to pay, and clock, one short screen each, and every one can be passed by. If they would rather have you do it, open the same screens and use only what they tell you.

**Their first working day, if they want to see it.** Each step leads to the next, and only what a step needs is asked for. A customer calls: **Book a visit** on home, a name or the customer's pasted message, a day and a time, **Book it**, and a text with the day and the time is ready to send; **Change** on the visit moves it, and that can be told too. At the door: **Start** on home (the first time it asks whether their hours should be kept by it), photos in Camera go to that job, **Finish**. Then **What comes next?** offers **Write the estimate**, **Make the invoice**, and **Book another visit**. If the phone rings in the middle of any of it, home says what was begun (*You began an estimate for Riley Reed*) and opens it where they left it. An estimate the customer agreed to: **They said yes**, and the day; else **They said no**. Home then names whoever has not answered for three days or has not paid in time, with the words for a reminder. An invoice follows its estimate until it is paid, so a line that was forgotten is added there (**Edit lines**). Try it with made-up people only on a site they can throw away: on their own site the first visit should be a real one.

**The walk, for a real business.** One stop at a time. Ask for what a stop needs in one message, use only what they tell you, and show them the result before you go on. They can stop after any of these and come back another day.

1. **Who they are.** The business's name, phone, email, city, state, and country, and a logo if they have one: **Your business**, under Settings on the home screen. Everything else about the business is on **Zorderz -> Business Profile** (8B).
2. **Three things they sell, with prices.** For one price each, **Your prices** on the same screens is all it takes. For prices by the hour, by size, or in steps: **Zorderz -> Item Engine**, two forms on one page. First **Add a pricing scheme**: an id (`window-each`), a name, a method ("For each unit", "For each hour", "One price"), the price, **Add scheme**. Then **Add an item**: an id, the display name, product or service, the words people use for it under Aliases, its unit nouns ("window", "windows"), **Counted**, and the pricing scheme. More can wait.
3. **Their first estimate, together.** Estimates -> New estimate, type it as they would say it ("10 windows"), **Read it**. The line and the total come from the price list, without any Ai. If the item is not found, add the word they used to its aliases. On a site where nothing real is wanted yet, press **Put it aside**.
4. **Their people**, when there is a team. WordPress adds them: **Users -> Add User**, with a name, an email address, and a role: Owner, Administrator, Salesperson, Operator, Production Lead, or Field Staff. WordPress writes to each new person unless "Send User Notification" is cleared, so ask first. Then **Zorderz -> User Management**: their initials, and what they may open.
5. **Signing in and phones.** Each person opens `SITE` on their phone, types their email address, and enters the code they are sent. "Install the app" on the Home Screen puts it beside their other apps (on an iPhone: Share, then Add to Home Screen). If no code comes, the site cannot send email yet (step 4).
6. **What to connect, later.** Nothing has to be. When they ask for more: billing, Ai, calendars, and email in step 9; the list of everything that ships turned off, with a link to each switch, under **Zorderz -> Turned off as it ships**; colors under Business Profile; charts of their sales in [`docs/HUB-FOR-AI.md`](HUB-FOR-AI.md).

---

## 8A. Fast path: restore a Company Data bundle (migration / populate)

If you have a file made on another Zorderz install (`zorderz-data-*.zip`, or `.json`; called a bundle below), this one step lands the entire business, and the WordPress site settings, onto the fresh install. It is the fastest way to a working, populated site.

**Where:** wp-admin -> **Tools -> Zorderz Data** (`SITE/wp-admin/tools.php?page=zdz-data-portability`). This is a wp-admin feature; there is no WP-CLI command. The form posts to `admin-post.php` (`action=zdz_data_import`) with the file field `zdz_bundle`, a `dry_run` checkbox, and the `zdz_data_import` nonce.

**Action, in order:**

1. **Trial run first.** Under "Read a file in", attach the bundle, leave **Trial run (nothing is written)** checked, and press **Read the file in**. The page says "This was a trial run. Nothing was written." and shows a table: one row for each app and shared part, with its records, settings, and files. Confirm with the person that it is what they expect. A trial run that errors means the bundle is unreadable on this server; stop and diagnose before writing anything.
2. **Real import.** Attach the bundle again (the file input clears on reload), **uncheck** Trial run, and press the button again. Wait for "The data is in." and the same table. Read the lines under it: they name what this site has no table for, what was refused, and what to do next.

**Five things that are true of an import and will confuse you if you do not expect them:**

- **You stay logged in even though the import replaces the admin account.** When the file brings people: a bundle restores its own users with their original ids, so the account you were using is replaced by the imported owner. Zorderz keeps your session alive across this (it re-issues your auth cookie as the acting user), so you do **not** get logged out. If you are driving a managed host by SSO and somehow do land on a login screen, just SSO back in; the import already finished.
- **WordPress site settings and media files apply automatically.** The site title, tagline, timezone, and permalink structure come across and are applied (rewrite rules are flushed), and the media files (originals and every thumbnail size) are extracted into `wp-content/uploads` so images resolve. You do not repeat step 3, and you do not copy media by hand.
- **Some things stay behind, by design.** The page lists them before the file is made: keys, app passwords, and passkeys (people keep the password they sign in with); codes locked with the old site's own key (gate codes); connections to calendars, mailboxes, billing, and the hub; the copy of people's own mail; notes a person kept for themselves; the minute-by-minute trail of where people were; copies Zorderz fetches again; work that was under way; test records. Every integration reads as not connected until it is reconnected (step 9). This is the security promise, not a bug.
- **Some switches are off on the new site whatever they were on the old one:** the Document desk, the sealed history of the billing system, and what each app opens to an account in Privacy View. The person turns them on again.
- **`.zip` vs `.json`.** A `.zip` holds `zorderz-data.json`, the rows as `tables/*.jsonl`, the media as `uploads/`, and the apps' own papers as `files/`. A server without ZipArchive makes one plain `.json`. The import accepts either, and also files made by 2.1.2; those lack the jobs, the newer apps' records, and the receipts' links, so if the old site still runs, update it and make a new file.

**After the import, the person types in** (never you): the agreements key (wp-admin -> Settings -> Agreements), without which signed agreements stay locked and no new one can be signed; the recovery code for Knowledge's Private documents; and the keys of step 9. Links customers hold (a receipt, a pay page, an agreement) go on working once the new site has the old address, or the old address leads to it. Identity Packs and agreement templates that were added on the old site or copied onto its server are not in the file: copy `wp-content/zorderz-identity` and `wp-content/zorderz-agreements`.

**Browser-driving note:** set the bundle on the `zdz_bundle` file input directly (do not click it), toggle the Trial run checkbox (`dry_run`) by setting its `checked` property, and submit with `input.form.submit()` if a button click misses. Managed-host 502s during the import are transient; retry.

**Verify the import (counts should match the source):**

```bash
# The catalog is now populated (empty:false, real item count).
curl -fsS -u "ADMIN_USER:APP_PASSWORD" "SITE/wp-json/zorderz/v1/item-engine/catalog" | sed -n 1p | cut -c1-200
# The roster now returns the imported people.
curl -fsS -u "ADMIN_USER:APP_PASSWORD" "SITE/wp-json/zorderz/v1/party/people" | sed -n 1p | cut -c1-200
```

The table the page shows is the authoritative count for each area; it should match what the old site listed after making the file. A spot check that an imported image loads (`SITE/wp-content/uploads/<year>/<month>/<file>` returns 200 `image/*`) confirms media rehydrated. Then go to step 9; an imported install is not finished until its secrets are reconnected.

---

## 8B. Configure by hand (fresh business, no bundle)

A fresh install is empty: until a business fills in its own values, Zorderz uses what WordPress knows (site title, admin email, host, timezone). **Do not fabricate business data**: use values the operator supplied, or leave fields blank to inherit.

### Option A: Business Profile (by form)

**wp-admin:** Zorderz -> Business Profile. Enter at least the business's name, main phone, city, and country, as the operator gave them, then press **Save Business Profile**. The page also takes the other names, contact details, domains, mail senders, locale, logo artwork, and the color palette. A blank field means *inherit*; the screen shows what it is inheriting. WordPress's own title (Settings -> General -> Site Title) stays as it is and still stands in the browser's tab: set it to the business's name too, if the operator agrees. For a business outside the United States, set Contact -> Country first: currency, date order, clock, number grouping, units and the words for postal code and region then follow it, and each can still be set under Locale.

### Option B: Identity Pack (by file): preferred for reproducible setup

An Identity Pack is a business as data: a folder of YAML or JSON. A full pack is fifteen files; this version reads all fifteen, each in part (`identity-packs/README.md` lists every key it reads). The preview names every key it does not know, and every value it refuses with the reason.

1. Add the pack on **Zorderz -> Identity Pack** ("Add a pack from your computer": one .zip, or the files), or place it on the server where it survives updates:

   ```
   wp-content/zorderz-identity/<pack-name>/profile.yml
   wp-content/zorderz-identity/<pack-name>/org.yml        # optional
   ```

   A pack of one file (`profile.yml`) is valid. Copy the shipped `identity-packs/example-business/` inside the theme as a template.

2. Apply it: **Zorderz -> Identity Pack** -> select the pack -> review the previewed before-and-after of every value that would change -> type **`APPLY`**.

   Applying takes a snapshot first, so **Revert** restores exactly what was there. **This confirmation is intentionally not scriptable through a silent API**: an agent applies a pack by driving this screen, which keeps a human-auditable trail.

**What a pack may not do, and what happens if it does:**
- Carry a secret. **The whole pack is refused** and nothing is applied. `connections.yml` holds `secret://` references, never credential values. Enter credentials on Zorderz -> Credentials.
- Create, rename, or remove a role; role slugs belong to the platform. **That role is skipped** and named in the preview; the rest of the pack is applied.
- Loosen a safety limit. **That value is refused** by its setting's own check, with the reason; the rest is applied.
- Turn a rule live. **The rule is taken, but starts in shadow** (Territories); a person turns it live.
- Name a person the site does not have. People are named by their initials on the site. **That person is skipped** and reported.
- Carry customer records or employees' personal contact details. **No check looks for these: leave them out yourself.** A pack is a file that gets emailed and copied.

Then fill the catalog (Zorderz -> Item Engine) and add the people (Users -> Add User, then Zorderz -> User Management), as in the walk of step 8. **Verify** the identity took:

```bash
curl -fsS "SITE/zdz-manifest.json?n=$(date +%s)"       # name/short_name now reflect the applied profile
```

---

## 8C. Load the bundled sample company (to explore, not for production)

Use this **only** when you are evaluating Zorderz and want something to look at before you enter your own data. A build that ships the seed exposes a one-click loader for **TestCo**, a complete **fictional** demo company. It is clearly-marked sample data, not fabricated real-business data, so loading it does not violate the "never invent business data" rule below. Do **not** load it onto an install you intend to run a real business on: nothing takes it out again. When the evaluation is over, the real business starts on a fresh site.

**Where:** wp-admin -> **Tools -> Zorderz Data**, the **"Sample company"** card. The button is **"Load the sample company"**, with a checkbox **"Only show me what it would bring (nothing is written)"**. It is a wp-admin feature with no WP-CLI command; drive it in the browser or a logged-in session that carries the form's fields (`action=zdz_load_sample` and its `_wpnonce`). If the build ships no seed, this card is absent, so use 8A or 8B.

**Action:** the checkbox is checked by default; submit once to read the counts, then uncheck it and submit again to load. It imports the demo company (catalog, price list, estimates and invoices with their payments, a team roster, messages, chat history, and a knowledge document), **keeps you as the owner**, and does **not** change your WordPress site settings. It **does** replace what was typed in the Business Profile, so the app calls itself TestCo. The other apps start empty (jobs, the schedule, leads, receipts, stock, surveys, and more): the guided tour makes the first job. Its estimates and invoices are some months old, so Home's figures for this month say $0; look under Estimates -> Invoices and Estimates -> History. It uses fixed record ids, so loading again refreshes the sample rather than duplicating it.

**Demo accounts.** The sample adds 13 demo staff accounts. Each one gets its own random password on this install, so none of them can sign in until an administrator resets a password; the seed carries no password hash. If an account id the sample uses is already taken by a real account, the loader refuses and names the conflict instead of overwriting it. On a fresh install this never happens.

**Browser-driving note:** set the checkbox by its `checked` property and submit with `input.form.submit()` if a button click misses, exactly as in step 8A.

**Verify** the sample landed:

```bash
curl -fsS -u "ADMIN_USER:APP_PASSWORD" "SITE/wp-json/zorderz/v1/item-engine/catalog" | sed -n 1p | cut -c1-200
#    empty:false now, with a real item count.
```

**Guided tour.** Once the sample is loaded, the success notice links to **"Next: take the guided tour on your Home Screen"** (`SITE/?zdz_tour=start`), and the Home Screen offers the tour to every signed-in person until they finish or hide it. It walks through the app and one test job: an estimate from the sample catalog, a job for one of TestCo's people, a time on the schedule, then the receipt and the invoice. Nothing in it reaches a real person, because TestCo's people are made up. A person picks it up again from **Settings -> Guided tour** or by typing "guided tour" in the Ask bar. (The app's **Settings** open from the business's logo or initials in the bar of the Home Screen.) If you are handing the site to its owner, tell them about it rather than finishing it for them; their place in the tour is kept per person.

**Tours for the team.** The sample tour is the administrators'. Everyone else is offered a tour of their own on any site, sample or not: the apps their role uses, what that role lets them do (whose jobs and estimates they see, whether they send work as jobs, what money they see) and that the business settings belong to an administrator. It never asks anyone to save anything. To check what a role will see, open **Settings -> Guided tour** as an administrator and pick the role under "See the tour a role gets" (a View As preview; **Exit Preview** at the top ends it, and nothing is saved). The switch in the same place stops offering the team tours.

```bash
curl -fsS -u "ADMIN_USER:APP_PASSWORD" "SITE/wp-json/zorderz/v1/tour/state"
#    {"step":"","status":"new","at":0} until that person starts the tour; 403 when the tour is not offered to them.
```

---

## 8D. A business of one: read in a setup file

A setup file is a small `.json` that a person filled in on a page: business details, prices, and kinds of work, with no people and no records.

**One that they saved out of Zorderz itself** (**Take it with you**, its name ends in "Zorderz setup.json") goes in on the front, by the person, and needs none of the steps below: on a new site press **I have a Zorderz file** under "Who is this for?"; on one that began already, Settings -> **Bring in a setup file**. What is in it is shown first, and nothing changes before **Use it**. It sets the business's name, phone, address, logo, prices, ways to pay, tax, and the clock while there is none, and answers the first question with "Just me". What the site has and the file does not name stays as it is. Anything that could not be taken is named.

For a file that was filled in on a page:

1. Look inside the file. It holds `options`, `wp_settings`, `tables`, and `taxonomies`. It holds no users and nothing like a key; if it does, stop and ask.
2. Do the trial run and the real import as in step 8A. The administrator account stays as it is, because the file brings no people. Read the trial run's numbers to the person and wait for their yes.
3. Do it once, on a new install. Reading it in again puts prices and business details back to the file's.
4. Open the home screen. If it still asks **"Who is this for?"** (step 8), let the person answer. A setup file may bring that answer along; then nothing is asked.
5. No provider is needed. Without a billing system, Estimates keeps estimates, invoices, and payments on this site and can email an estimate. Step 9 is optional here.
6. **Verify:** the Item Engine's catalog answers `empty:false`, and the person can give a job to "Me".

---

## 9. Connect providers and the Ai gateway (required after an import of another site's data)

**On a test site**, the staging guard comes before any key: see the end of step 4. If it cannot be turned on, enter no credentials on that site.

**Who enters them:** the operator. Do not type a secret on their behalf: open **Zorderz -> Credentials**, tell them which rows are needed, and verify afterwards that each row reads as set (the page never prints a key back). The same goes for OAuth consent screens and the Ai budget below.

**Where credentials are entered:** wp-admin -> **Zorderz -> Credentials** (`admin.php?page=zdz-core-credentials`). This is the one credential store: one key per service, sealed at rest, never printed back into the page; apps read their keys from it. **After a bundle import this step is mandatory**, because the bundle carried no secrets, so every integration starts blank exactly as on a fresh install.

- **Ai:** enter the provider key on **Credentials** (the row "Ai gateway (Poe)", or an Anthropic key with its zero-retention workspace id). Then open **Zorderz -> Ai usage -> Setup** and set the primary, quick, and fallback models, their prices (the rows for them come once the models are saved), and a monthly budget. **The Ai router sends nothing until models, prices and a budget are set**; the Ai usage page says what is missing. Model names are never hardwired. Every app asks through the site's Ai as soon as it is set up. Where it is not, Leads, Knowledge, Stock, Dot Plot, Estimates, and Prep's second reader ask the model gateway, once its key and a model are set ("The site's Ai only", on Prep's settings page, keeps Prep off it). Customer details are coded on both roads, and both count in the monthly budget. Two things to tell the operator before the gateway key goes in: a picture or a PDF cannot be coded and goes as it is, and **with no budget set, the gateway works without a limit** (the site's own Ai then sends nothing).
- **Billing (FreshBooks):** enter the Client ID and Client Secret on **Credentials**, then connect the account from the app that holds the sign-in (the button on Credentials says where). OAuth providers require completing the provider's consent flow in a browser; do not attempt to bypass it.
- **CRM (Nutshell):** enter the company login email and API key on **Credentials**, or from the dashboard's **Settings -> App Authorizations** card; both write the same store.
- **Mailbox (the Email app):** wp-admin -> **Settings -> Zorderz Inbox**. An administrator turns on **Email app**, so that people can connect their mailboxes, and **Indexing**, so that they are read. Then it only reads. Compose, reply, forward and triage appear only when an administrator turns on **Sending & triage** and each user reconnects to grant `Mail.Send` and `Mail.ReadWrite`.
- **Charts hub (optional, not part of a normal install):** a small program on a computer the business owns, which answers the Charts app from the business's own invoice export. Install and connect it with [`docs/HUB-FOR-AI.md`](HUB-FOR-AI.md).
- **Gateways (optional, not part of a normal install):** a business that wants the Document desk or 3D uploads sets up the documents or the media gateway in its own Cloudflare account, with `gateway/README.md`, and types its address and keys into the rows "Document desk storage" and "Media gateway" on **Credentials**. The person keeps the keys: a lost sealing key means the stored documents can never be read again. The documents gateway can also keep a sealed history of the billing system, in a second database of its own; without that database the desk works all the same, and its Admin tab says what is missing.

**Verify:** the app's **Settings -> App Authorizations** card (Settings open from the business's logo or initials in the bar of the Home Screen) shows each configured provider as **Connected**:

```bash
curl -fsS -u "ADMIN_USER:APP_PASSWORD" "SITE/wp-json/zorderz/v1/app-authorizations"
#    {"success":true,"data":{"freshbooks":{"connected":true,...},"nutshell":{"connected":true,...},"poe":{"connected":true}}}
```

Connections are optional for a first boot. Estimates works without any: it keeps its estimates, invoices, and payments on this site. The Chat assistant needs an Ai provider, Receipts needs the billing system, and card payments need a payment account.

### What stays off until the person turns it on

These switches start off, or on test customers only. You may open the page, say what a switch does and what it needs, and check the result afterwards. **The person flips it**: each one sends something, writes into another system, costs money, or shows more of the business's data to somebody. The site keeps the complete list itself, with what is on and a link to each switch: **Zorderz -> Turned off as it ships**. These are the ones to know about:

| Where | Switch | Once it is on |
|---|---|---|
| Zorderz -> Settings | Document desk | The team makes, emails, and tracks estimates and invoices on the documents gateway, and customers get a page of their own for each. Sending them on to the billing system is a second switch, in the desk's Admin tab. |
| The Document desk's Admin tab | History of your billing system | A sealed copy of every estimate and invoice is kept in a store of its own. Turning it on takes the check code of the person's own copy of the sealing key, which only they work out (`gateway/README.md`): never ask for the key, or for the code. A second button there decides whether estimates made in the billing system itself may be sent again from the desk. |
| Zorderz -> Settings | Where open estimates stand | Each open estimate says where it stands, with an email, a text, or a call a person can send or make from it |
| Zorderz -> Settings | Estimate changes on the CRM lead; Those changes on the CRM lead; Estimates' leads in the CRM (one box for the Document desk's estimates, one for the app's own) | Notes and leads are written into the customer relationship manager |
| Zorderz -> Settings | Payment schedule in estimate notes; Follow-up line on billing estimates | Text is written into the notes of estimates in the billing system (both start on "Test customers only") |
| Zorderz -> Settings | Changes made in the billing system itself | The billing system is read every 15 minutes in working hours; nothing is written |
| Zorderz -> Settings | Read notes to set reminders | The business's own Charts hub reads each note |
| Zorderz -> Settings (Prep's is there too), Zorderz -> Team Roles, Zorderz -> Route Planner, Settings -> Zorderz Jobs, and the settings of Receipts and Charts | "... in Privacy View", "Accounts in Privacy View", "Read only, as counts", "Privacy View account: totals"; Test estimates in Privacy View | That app opens to a Privacy View account, in codes, counts, or totals, or for test records of its own |
| Zorderz -> Route Planner | The Ai may read places' rules; the same for yard signs | The Ai searches the web for each place's rules. Each reading costs money, and an administrator still confirms it |
| Settings -> Zorderz Jobs | Ask whether the work is finished | People are asked once, after a photo at a customer's house |
| Zorderz -> Privacy View | Aggregate figures; A second reader; Passkey sign-in; Early gate | A Privacy View account may see totals from Charts, has its text checked once more, or waits for a passkey |
| Zorderz -> Settings | Who opens a stored file | One rule on the business's own server (Apache, LiteSpeed, nginx, or the host's panel): a stored file's address then opens it only for the people who may see it. Ask first, press "Check the rule" before and after, always a temporary redirect (302), then empty the host's and a CDN's cache. A picture used in newsletters or on another website has to stand on the list there. **Take the rule out before you switch to another theme or remove Zorderz:** without the theme nobody answers these addresses, and every stored picture of the website is missing. Lines written by the page's own button go by themselves when another theme is switched on; a rule in nginx or in a host's panel does not, and neither do the lines when the theme's folder is deleted by hand (they stand between two marks in `wp-content/uploads/.htaccess`) |
| Zorderz -> Photo reader, Zorderz -> 3D uploads | Each use of the reader; who may add 3D files | The hub looks at a small copy of new photos; large files go to the media gateway |
| Zorderz -> Deep research, Zorderz -> Ai usage -> Setup | Deep research; models, prices, and a budget | Money can be spent on Ai |
| Settings -> Zorderz Inbox, Settings -> Agreements | Email app; Indexing; Sending & triage; live agreements | People connect their mailboxes; those are read; mail leaves from them; customers sign for real |
| Settings -> Commission -> Invoice copy | Keep it | A copy of every invoice is kept on the site, with access codes taken out |
| Prep (its settings page in wp-admin) | Check each job against billing; Orders from the shop | Jobs that do not match their invoice or estimate wait for the office; the people named there can send the shop orders |
| Stock (its settings page in wp-admin) | Auto-deduct from billed jobs | Paid invoices take things off the shelf, from the start day on |

Two things are on from the start. Leads asks the customer relationship manager whether a contact has the tag "Do Not Email" before it writes or sends an email. And Camera and Media refuse a picture whose own details say an Ai model made it (**Zorderz -> Photo check**).

---

## 10. Final acceptance checklist

The install is **done** when all of the following hold:

- [ ] `wp theme get zorderz --field=version` equals `$VER` (the version resolved in step 2), and the theme is active.
- [ ] `wp plugin get zorderz-apps --field=version` equals `$VER` too (theme and apps ship in lockstep), and the plugin is active (auto-installed, or by step 6).
- [ ] No admin notice about a missing theme or a failed app load.
- [ ] The home screen shows the app tiles. On a new site it first asks **"Who is this for?"** (step 8): the person answers, and the tiles come with the answer.
- [ ] `SITE/zdz-manifest.json` returns JSON (not HTML).
- [ ] `SITE/wp-json/` lists `zorderz/v1`.
- [ ] `GET zorderz/v1/party/people` returns 200.
- [ ] `GET zorderz/v1/item-engine/catalog` returns 200 with `types: ["product","service"]`.
- [ ] Data supplied: a bundle was imported (step 8A) with matching counts, an identity was configured (step 8B), a setup file was read in (step 8D), or, on a site for trying Zorderz, the sample company was loaded (step 8C). For somebody who works alone and brings no file, "Just me" is enough: their first estimates bring the rest (step 8).
- [ ] Providers reconnected (step 9), if the operator supplied credentials, especially after an import.
- [ ] Tools -> **Zorderz Integration Health** -> **Run All Checks** reports every check passed (a fresh install passes them all once the time zone of step 3 is set; a billing check passes while billing is not connected). Its "Plugin Discovery" line counts **app screens**, not apps, so it need not match the bundle's app count: apps that work in the background have no screen, and an app can have two. Without a browser, `GET zorderz/v1/integration-health` answers the same checks except the last one, "Pages customers open", which only a browser can see (the command is in "The short path").
- [ ] Signed out (a private window), `SITE/` and `SITE/wp-admin/` both show the sign-in page with the business's name (the site's title, until the business has one).
- [ ] The person knows how to sign in from now on (step 4), and a sign-in code reached them by email, or they know that the staging guard holds it.
- [ ] An Application Password made for the setup is deleted again.

When every box is checked, stop. The site is a working Zorderz install.

---

## Idempotency and failure handling

**Re-running is safe.** Updating in place takes **both** zips, every time:

```bash
wp theme install /path/to/zorderz-theme-${VER}.zip --force
wp plugin install /path/to/zorderz-apps-${VER}.zip --force
wp rewrite flush --hard
```

Browser path: Appearance -> Themes -> Add Theme -> Upload the theme zip -> **Replace active with uploaded**, then Plugins -> Add Plugin -> Upload the apps zip -> **Replace current with uploaded**.

Uploading a newer bundle over an existing one does not fire WordPress's activation hook, so the code re-runs each app's first-run work on the next load when its stored version differs; no manual migration step is needed. The apps auto-installer runs only on a site's first install and records that it has acted: a theme update does **not** update the apps (upload the apps zip as well), and it will not fight an operator who deactivated them. Both versions must match afterwards (step 10).

**After every update, load any wp-admin page once as an administrator.** Coming from 2.1.2 or earlier, the site then makes the photos and papers it stored before private in WordPress: up to 100 at a time, by WordPress's own schedule and while an administrator uses wp-admin. It is through when `done` in the option `zdz_team_files_state` is not 0 any more (`wp option get zdz_team_files_state --format=json`). Check the result signed out: `SITE/wp-json/wp/v2/media` answers 401. If the same WordPress is also the business's public website, choose "Your published pages and posts" under **Zorderz -> Business Profile -> Web -> Pages for visitors**; until then a visitor sees the sign-in page at every address, and feeds and the sitemap are empty. A site that publishes a gallery or a blog with authors opens files and people on the filter `zdz_visitors_may_see`. Then read the release's Upgrade notes in `CHANGELOG.md` with the person. If **Zorderz -> Privacy View** says that the early gate is installed, the page load is required for a second reason: the gate reads a list that the new version writes on that page load, and until then an account in Privacy View is refused what the update opened to it.

**Symptom -> cause -> fix:**

| Symptom | Cause | Fix |
|---|---|---|
| A single request returns 502 while others succeed and it clears on retry | Transient origin hiccup on a managed host (not Zorderz) | Retry with backoff; do not treat as a code failure |
| Theme active but apps not installed, no notice | The auto-installer has not run yet, or `wp` runs as another user than the owner of the site's files | Load a wp-admin page signed in as an administrator (step 5), or do step 6 |
| `wp plugin install` ends with "Destination folder already exists" and "No plugins installed" | The theme has installed the apps already | Nothing is broken; `wp plugin list` shows them. `--force` installs over them (step 6) |
| Admin notice: theme could not write to the plugins folder | Locked filesystem / restrictive host | Do the two-artifact fallback (step 6); everything else is identical |
| `/zdz-manifest.json` returns your homepage as HTML | Permalinks not set to Post name | Step 3, then `wp rewrite flush --hard` (browser: Settings -> Permalinks -> Save Changes) |
| `/wp-json/` and `/zdz-manifest.json` answer 404 although the permalinks are Post name | The server does not follow them: on Apache there is no `.htaccess` yet | Step 3, "Regenerating a .htaccess file" |
| Signed out, `/wp-admin/` ends in "too many redirects" | The permalinks begin with `/index.php/` | Sign in at `SITE/wp-login.php`, then step 3 |
| Nobody can sign in: the code never comes | The site cannot send email, or the staging guard holds it | Sign in with the WordPress password at `SITE/wp-login.php`; then set up email on the host, or take the guard off a site that is live |
| A release page you read shows an older version than the tags or the API | The page came from a cache | Trust the tags or the API (step 2); confirm with the `releases/latest/download/` check |
| Your tool refuses to attach the theme zip (too large) | Upload limit of the tool, not of WordPress | Ask the operator to choose the file (Conventions, note 1) |
| WordPress answers "The link you followed has expired" when a zip is sent | The zip is larger than the server accepts (PHP's `upload_max_filesize` and `post_max_size`; the theme zip is about 13 MB) | Ask the operator to raise both on the host, or install with WP-CLI |
| Every `zorderz/v1` call returns 404, but `/wp-json/` lists the namespace | Rewrite rules stale | `wp rewrite flush --hard` (browser: Settings -> Permalinks -> Save Changes) |
| `/wp-json/` does **not** list `zorderz/v1` | The host shows visitors a copy from before the install, or the theme is not active | Ask again with a new number, `/wp-json/?n=123`. Still absent: step 4; the theme registers the namespace |
| None of the apps opens; "needs the Zorderz theme" notice | Plugin active before/without the theme: the apps wait, and nothing is lost | Activate the theme (step 4) |
| The trial run errors before any write | Bundle unreadable on this server (no ZipArchive for a `.zip`, or corrupt file) | Fix the server (enable the PHP zip extension) or re-export; never proceed to a real import |
| Bounced to a login screen right after an import | Session edge case on a managed host after the owner swap | Log back in (SSO if available); the import already completed, verify with step 8A checks |
| Authenticated REST call returns 401 | The site has no HTTPS, so WordPress takes no Application Password; or the password is wrong or missing | Without HTTPS: the browser's nonce or WP-CLI (step 7). With HTTPS: make a new one; use `-u "USER:APP_PASSWORD"` |
| One app shows an error notice on load | That single app failed to load | It is isolated by design; the others keep working; read the notice, fix that app |
| Camera or Media refuses a picture and says an Ai model made it | The photo check found that in the file's own details | It is meant to: use a real photo. Whether to refuse or only record is the person's choice (Zorderz -> Photo check) |
| The Document desk will not turn on | Its gateway's address or keys are missing, the gateway does not answer, or the sealing key is not the one the stored documents were locked with | Press **Check the gateway** on Zorderz -> Settings and read the sentence; the person corrects the row on Credentials |

Never turn off TLS verification to get past an error. Say what failed instead.

---

## Worked example: a managed host

One real first install, on WP Engine, with a browser and no shell. Other hosts differ in the places marked **host**; the rest is WordPress and Zorderz, and is the same everywhere.

1. **host** The person makes an environment in the host's portal (there: the site's page, Staging or Development) and waits until it is built, some minutes. A new one starts empty: WordPress, no Zorderz.
2. **host** They open wp-admin with the portal's own button (**WP Admin**), which signs them in without a password. You work in that browser.
3. Tools -> Site Health -> Info: WordPress 7.2, PHP 8.4, MySQL 8.4, nginx, uploads up to 50 MB. All above the floor. **Environment type: production**, although the portal says Staging. So the staging guard is off here.
4. Settings -> Permalinks: they were Plain. **Post name**, **Save Changes**. `/wp-json/?n=1` answers with JSON at once, because nginx needs no `.htaccess`.
5. Settings -> General -> Timezone: it was UTC+0. The person's own city, **Save Changes**.
6. **host** No keys are planned, so no guard line. For a site that gets keys, the person adds it to `wp-config.php` over SFTP (the portal makes an SFTP user), or over the host's SSH gateway, which has WP-CLI; with that, the whole shell path works too.
7. Appearance -> Themes -> Add Theme -> Upload Theme. The browser tool's limit was 3.8 MB, so the zip went in four parts, joined in the page, with its checksum compared. **Install Now**, "Theme installed successfully.", **Activate**.
8. The Themes page shows "Zorderz Apps were installed and activated automatically." and Active: Zorderz Core. Plugins shows Zorderz Apps with the same version.
9. **host** `/wp-json/` without a number still showed the answer from step 4 for ten minutes, without `zorderz/v1`. `/wp-json/?n=2` showed it at once.
10. Tools -> Zorderz Integration Health -> Run All Checks: after about 15 seconds, 14/14 checks passed (a later version may count more).
11. Signed out: `SITE/` and `SITE/wp-admin/` show the sign-in page. The portal's button goes on signing the person in.

**What changes on other hosts**

| Host | Signing in | `wp-config.php` | Watch for |
|---|---|---|---|
| Another managed host | Its portal's button, or the WordPress password | SFTP, SSH, or its panel | Copies kept for visitors; what WordPress says of the environment type |
| Shared hosting with a control panel (Apache or LiteSpeed) | The WordPress password, or the panel's button | The panel's file manager | A low upload limit: "The link you followed has expired" means that the zip was larger than the server takes. Raise `upload_max_filesize` and `post_max_size` in the panel to 64 MB |
| Your own server | A shell: take the shell path | `wp config set` | Run `wp` as the user who owns the files; `.htaccess` on Apache (step 3); a page cache in front of PHP |
| WordPress on one computer (a local app, or `wp server`) | The WordPress password | An editor | No HTTPS, so no Application Passwords; permalinks that begin with `/index.php/` (step 3); the guard is on where the type is `local`; phones cannot open it. Good for a look, not for a team |

No WordPress yet? For a business it has to be on the web with HTTPS, because the team opens it on their phones. Any host that offers WordPress 6.5 and PHP 8.0 or newer will do.

---

**A host that keeps copies of pages for visitors.** The pages customers open by a link (an estimate, an invoice, a payment, a receipt, an agreement, a shared document) say `no-store, private`. Some managed hosts and CDNs keep them for some minutes all the same: a paid link shows its form again, and a link that was turned off still opens. Run **Tools -> Zorderz Integration Health** in a browser and read "Pages customers open (no kept copies)". If it fails, the person asks the host to leave these addresses out of its page cache: `^/estimate/`, `^/invoice/`, `^/pay/`, `^/receipt/`, `^/agreement/`, `^/vault/l/`.

**Behind a reverse proxy or CDN.** Login-code rate limits key on `REMOTE_ADDR`, never a forwarded header a client can set. If the proxy does not pass the visitor's address through as `REMOTE_ADDR`, every visitor shares one bucket and a few requests lock sign-in for everyone. Restore the real client address at the web server (for example the proxy's real-IP module), or return a proxy-validated address from **two** filters: `zdz_magic_link_rate_limit_ip` for sign-in, and `zdz_client_ip` for everything a customer or a visitor opens (receipts, the Document desk's pages, agreements, Knowledge links, registration). Without the second, all customers behind the proxy share one limit, 30 page loads a minute on a receipt or a document. If a page cache or CDN rule caches everything, exclude `/estimate/*` and `/invoice/*`.

---

## What you must never do

- **Never invent business data.** No names, catalog items, prices, people, territories or rules unless the operator supplied them (or they arrived in a bundle). The platform ships empty on purpose.
- **Never put a specific company, person, customer or brand into code, comments, prompts or a committed file.** Business-specific values belong in the Business Profile, an Identity Pack, or a Company Data bundle, which are configuration and data, not code.
- **Never paste a credential into an app, and never try to smuggle secrets into a bundle.** Secrets live only on Zorderz -> Credentials (connections and Identity Packs hold references, never values), and a bundle deliberately excludes them; reconnect on the new install instead.
- **Never turn on, for the person, a switch from the table in step 9**, and never send, approve, sign, pay, refund, or record a payment for them, or confirm what a place's rules say. An "Ask to see" request for a photo, a passkey, and a one-time code are answered by the person they were made for.
- **Never put the documents gateway's database back to an earlier time.** Everything that has reached the billing system since would be made there again. The steps that make it safe are in `gateway/docs-gate/RESTORE.md`, and they are the person's to take. The history's database may be put back without that harm: the site notices, and sends again what is missing.
