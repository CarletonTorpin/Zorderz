#!/usr/bin/env bash
#
# Build the four Zorderz release artifacts.
#
#   ./build.sh
#
# Produces, in dist/:
#   zorderz-theme-<version>.zip   The theme (platform kernel + Core services), with
#                                 the apps bundle VENDORED under zorderz/bundled/ so
#                                 a first install is ONE upload: once the theme is
#                                 active it installs + activates the apps itself
#                                 (see inc/class-zdz-apps-autoinstall.php).
#   zorderz-apps-<version>.zip    The apps bundle on its own. This is the update
#                                 path, and the manual second artifact for hosts
#                                 where the theme cannot write to wp-content/plugins.
#   zorderz-hub-<version>.zip     The reference Charts hub (a Python service the
#                                 business runs on its own computer; see
#                                 hub/README.md). Never inside the theme or apps zips.
#   zorderz-gateway-<version>.zip The gateways (Cloudflare Workers the business runs in
#                                 its own account) with their mirror; see
#                                 gateway/README.md. Never inside the theme or apps zips.
#
# The version is read from the theme's style.css, so all of them always agree.
# The vendored copy under zorderz/bundled/zorderz-apps/ is a build product and is
# gitignored; only zorderz/bundled/.gitkeep is tracked.
#
# ── Completeness / packaging gate (the "partial-zip" defense) ──
# Before ANY packaging, and again after vendoring, the build refuses to produce a
# zip that is not whole: every file the app loaders reference must resolve, no
# include may be pulled through a silent glob(), declared hot-path classes must be
# defined in the tree, every app PHP file must lint, and the vendored file set must
# equal the source set. A missing includes/*.php that would only fatal later at
# wp_head is caught here instead of shipping.
#
set -euo pipefail
cd "$(dirname "$0")"

VER="$(sed -n 's/^Version:[[:space:]]*//p' zorderz/style.css | head -1 | tr -d '\r')"
if [ -z "${VER}" ]; then
  echo "build.sh: could not read Version from zorderz/style.css" >&2
  exit 1
fi
echo "Building Zorderz ${VER}"

# ── Hot-path classes per app slug — code metadata only (no business literal).
#    Mirrors ZDZ_Plugin_API::default_required_classes() (which keys by config id;
#    here we key by the manifest slug / directory name). Extend as apps declare
#    render-time classes.
declare -A HOT_CLASSES=(
  [surveys]="ZSV_Survey_Manager ZSV_DB"
  [analytics]="ZANA_Chat ZANA_Prompt_Builder ZANA_Markers"
)

gate_fail=0
gate_note() { echo "  build.sh GATE: $1" >&2; gate_fail=$((gate_fail + 1)); }

echo "Gate: verifying app-bundle completeness..."
manifest="zorderz-apps/zorderz-apps.php"
if [ ! -f "${manifest}" ]; then
  echo "build.sh: apps manifest not found: ${manifest}" >&2
  exit 1
fi

# Every "file => 'apps/<slug>/app.php'" the loader lists must resolve to a real file.
manifest_files="$(grep -oE "'file'[[:space:]]*=>[[:space:]]*'apps/[^']+\.php'" "${manifest}" \
  | sed -E "s/.*'(apps\/[^']+\.php)'.*/\1/" || true)"
if [ -z "${manifest_files}" ]; then
  gate_note "could not read any app 'file' entries from the manifest"
fi

while IFS= read -r rel; do
  [ -z "${rel}" ] && continue
  appfile="zorderz-apps/${rel}"
  appdir="$(dirname "${appfile}")"
  slug="$(basename "${appdir}")"

  if [ ! -f "${appfile}" ]; then
    gate_note "manifest lists ${rel} but it does not exist"
    continue
  fi

  # (b) Every APP-LOCAL loader-referenced *.php file must resolve. This is the
  #     independent source-of-truth: a partial SOURCE (a dropped includes/*.php the
  #     loader still requires) cannot pass. WordPress-core requires (ABSPATH .
  #     'wp-admin/…', wp-includes/…) are not app files and are skipped.
  while IFS= read -r line; do
    case "${line}" in
      *ABSPATH*|*WP_PLUGIN_DIR*|*WPMU_PLUGIN_DIR*|*WP_CONTENT_DIR*|*WPINC*) continue ;;
    esac
    ref="$(printf '%s' "${line}" | grep -oE "'[^']+\.php'|\"[^\"]+\.php\"" | head -1 | tr -d "\"'" || true)"
    [ -z "${ref}" ] && continue
    case "${ref}" in
      wp-admin/*|wp-includes/*) continue ;;
    esac
    target="${appdir}/${ref#/}"
    # A file that several apps share stands beside zorderz-apps.php and is reached with dirname( ..., 2 ).
    case "${line}" in *"dirname("*", 2 )"*) target="zorderz-apps/${ref#/}" ;; esac
    if [ ! -f "${target}" ]; then
      gate_note "${slug}: loader requires '${ref}' but ${target} is missing (partial zip)"
    fi
  done < <(grep -E '((require|include)(_once)?|zdz_app_file)([[:space:]]|\()' "${appfile}" || true)

  # (b') A silent glob()-driven include is the exact partial-zip failure mode — forbid it
  #      on the load path (an enumerated require_once cannot silently skip a file).
  #      Catch a require/include and a glob() together on one line, in either order.
  if grep -E 'glob[[:space:]]*\(' "${appfile}" | grep -qE '(require|include)'; then
    gate_note "${slug}: app.php loads includes through glob() — enumerate require_once explicitly"
  fi

  # (d) Declared hot-path classes must be defined somewhere in the app tree (proves
  #     the defining file is present in the package).
  for cls in ${HOT_CLASSES[${slug}]:-}; do
    if ! grep -rqE "(^|[[:space:]])(abstract[[:space:]]+|final[[:space:]]+)?(class|interface|trait)[[:space:]]+${cls}\b" "${appdir}"; then
      gate_note "${slug}: declared hot-path class ${cls} is not defined under ${appdir} (missing file?)"
    fi
  done
done <<< "${manifest_files}"

# (e) Lint every app PHP file; a syntax error fatals the whole app at load.
while IFS= read -r -d '' php; do
  if ! php -l "${php}" >/dev/null 2>&1; then
    gate_note "PHP lint failed: ${php}"
  fi
done < <(find zorderz-apps -name '*.php' -not -path '*/.git*' -print0)

# (f) The hub: every module must compile, and the example packs must be present.
if [ -d hub ]; then
  if command -v python3 >/dev/null 2>&1; then
    if ! python3 - <<'PYCHECK'
import pathlib, sys
bad = []
for p in sorted(pathlib.Path("hub").rglob("*.py")):
    try:
        compile(p.read_text(encoding="utf-8"), str(p), "exec")
    except SyntaxError as e:
        bad.append(f"{p}: {e}")
print("\n".join(bad), file=sys.stderr)
sys.exit(1 if bad else 0)
PYCHECK
    then
      gate_note "hub: a Python module does not compile"
    fi
  fi
  for f in hub/README.md hub/requirements.txt hub/zorderz_hub/__main__.py hub/packs/example/profile.yml \
           hub/regions/example/region.json; do
    [ -f "${f}" ] || gate_note "hub: ${f} is missing"
  done
fi

# (g) The plugin header's "N apps (…)" names exactly the manifest's apps, in its order, so the
#     description a site sees on the Plugins screen never drifts from what the bundle loads.
manifest_labels="$(sed -nE "s/^[[:space:]]*'label'[[:space:]]*=>[[:space:]]*'([^']*)',.*/\1/p" "${manifest}")"
manifest_count="$(printf '%s\n' "${manifest_labels}" | grep -c . || true)"
manifest_names="$(printf '%s\n' "${manifest_labels}" | paste -sd ',' - | sed 's/,/, /g')"
header_desc="$(grep -m1 -E '^ \* Description:' "${manifest}" || true)"
header_count="$(printf '%s' "${header_desc}" | sed -nE 's/.* - ([0-9]+) apps \(.*/\1/p')"
header_names="$(printf '%s' "${header_desc}" | sed -nE 's/.* [0-9]+ apps \(([^)]*)\)\..*/\1/p')"
if [ "${header_count}" != "${manifest_count}" ] || [ "${header_names}" != "${manifest_names}" ]; then
  gate_note "the plugin header says ${header_count:-?} apps (${header_names:-unreadable}); the manifest lists ${manifest_count}: write \"${manifest_count} apps (${manifest_names}).\" in its Description"
fi

# (h) The gateways: every file their guide names must be there, each Worker must be one whole file that can be pasted into
#     Cloudflare's editor (no imports), and everything must parse.
GATEWAY_FILES=(
  README.md contract-vectors.json
  docs-gate/zdz-docs-gate.js docs-gate/wrangler.example.toml docs-gate/RESTORE.md docs-gate/fake-cloudflare.mjs
  docs-gate/serve-local.mjs docs-gate/test-docs-gate.mjs docs-gate/test-history.mjs docs-gate/test-restore.mjs
  media-gate/zdz-media-gate.js media-gate/wrangler.example.toml media-gate/fake-bucket.mjs media-gate/serve-local.mjs
  media-gate/test-media-gate.mjs
  media-mirror/media_mirror.py media-mirror/zdz3d_open.py media-mirror/test_media_mirror.py
  make-keys/make_keys.py make-keys/test_make_keys.py
)
for f in "${GATEWAY_FILES[@]}"; do
  if [ ! -s "gateway/${f}" ]; then
    gate_note "gateway: ${f} is missing or empty"
    continue
  fi
  case "${f}" in
    *-gate/zdz-*-gate.js)
      if grep -qE '^[[:space:]]*import[[:space:]({*]|[^.A-Za-z]import\(|(^|[^.A-Za-z])require\(' "gateway/${f}"; then
        gate_note "gateway: ${f} imports something; a Worker is one file"
      fi ;;
  esac
  case "${f}" in
    *.js|*.mjs)
      if command -v node >/dev/null 2>&1 && ! node --input-type=module --check < "gateway/${f}" >/dev/null 2>&1; then
        gate_note "gateway: ${f} does not parse"
      fi ;;
    *.py)
      if command -v python3 >/dev/null 2>&1 \
        && ! python3 -c 'import sys; compile(open(sys.argv[1], encoding="utf-8").read(), sys.argv[1], "exec")' "gateway/${f}" >/dev/null 2>&1; then
        gate_note "gateway: ${f} does not compile"
      fi ;;
  esac
done

if [ "${gate_fail}" -ne 0 ]; then
  echo "build.sh: REFUSING to package — ${gate_fail} completeness problem(s) above." >&2
  exit 1
fi
echo "Gate: apps complete."

rm -rf dist
mkdir -p dist

# 1) The apps bundle on its own.
zip -rq "dist/zorderz-apps-${VER}.zip" zorderz-apps -x '*.git*' -x '*/.DS_Store'

# 2) Vendor the apps INTO the theme so one upload brings the whole platform.
rm -rf zorderz/bundled/zorderz-apps
mkdir -p zorderz/bundled
cp -r zorderz-apps zorderz/bundled/zorderz-apps
find zorderz/bundled/zorderz-apps -name '.git*' -prune -exec rm -rf {} + 2>/dev/null || true

# 2b) The packaged (vendored) file set MUST equal the source set — no stray, no
#     missing. Catches a copy that dropped or added a file before it ships.
if ! diff <(cd zorderz-apps && find . -type f -not -path '*/.git*' | sort) \
          <(cd zorderz/bundled/zorderz-apps && find . -type f -not -path '*/.git*' | sort) >/dev/null; then
  echo "build.sh: REFUSING to package — vendored apps set differs from source:" >&2
  diff <(cd zorderz-apps && find . -type f -not -path '*/.git*' | sort) \
       <(cd zorderz/bundled/zorderz-apps && find . -type f -not -path '*/.git*' | sort) >&2 || true
  exit 1
fi

# 3) The theme, now carrying the bundled apps.
zip -rq "dist/zorderz-theme-${VER}.zip" zorderz -x '*.git*' -x '*/.DS_Store'

# 4) The reference Charts hub, on its own (no caches).
if [ -d hub ]; then
  zip -rq "dist/zorderz-hub-${VER}.zip" hub -x '*.git*' -x '*/.DS_Store' -x '*/__pycache__/*' -x '*.pyc' -x '*/.pytest_cache/*'
fi

# 5) The gateways and their mirror, on their own: exactly the files listed above, so nothing somebody keeps beside them
#    (a filled-in wrangler.toml, keys, caches) can ride along.
gateway_list="$(printf 'gateway/%s\n' "${GATEWAY_FILES[@]}" | sort)"
printf '%s\n' "${gateway_list}" | zip -q "dist/zorderz-gateway-${VER}.zip" -@
if ! diff <(printf '%s\n' "${gateway_list}") <(unzip -Z1 "dist/zorderz-gateway-${VER}.zip" | sort) >&2; then
  echo "build.sh: REFUSING — the gateway zip is not whole." >&2
  exit 1
fi
# A tracked file that the list does not name would be left out without a word.
if command -v git >/dev/null 2>&1 && git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
  if ! diff <(git ls-files gateway | sort) <(printf '%s\n' "${gateway_list}") >&2; then
    echo "build.sh: REFUSING — GATEWAY_FILES and the tracked files of gateway/ differ (above)." >&2
    exit 1
  fi
fi

# The hub and the gateways never ride inside the theme or the apps bundle.
for z in "dist/zorderz-theme-${VER}.zip" "dist/zorderz-apps-${VER}.zip"; do
  if unzip -Z1 "${z}" | grep -qE '(^|/)hub/zorderz_hub/'; then
    echo "build.sh: REFUSING — ${z} contains the hub." >&2
    exit 1
  fi
  if unzip -Z1 "${z}" | grep -qE '(^|/)(gateway/(docs-gate|media-gate|media-mirror|make-keys)/|zdz-(docs|media)-gate\.js$)'; then
    echo "build.sh: REFUSING — ${z} contains the gateways." >&2
    exit 1
  fi
done

echo "Done:"
ls -la dist/
