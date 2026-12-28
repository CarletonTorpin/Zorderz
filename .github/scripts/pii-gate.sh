#!/usr/bin/env bash
# ─────────────────────────────────────────────────────────────────────────────
# A check for contributors: no real person's data gets into the repository or a release.
#
# Whoever tries a change on a site of their own can keep a list of the names in it (customers,
# staff, their business) and look for them in the built zips before sending the change. The list
# stays with them: it comes in the ZDZ_PII_WORDLIST environment variable, one term a line, and is
# never committed or stored as a GitHub Actions secret, so the check runs by hand, not in CI:
#
#     ZDZ_PII_WORDLIST="$(cat /path/to/private/wordlist.txt)" \
#       bash .github/scripts/pii-gate.sh dist
#
# The wordlist is newline-separated; blank lines and #-comment/section-header lines are ignored.
#
# The script itself holds no terms, so it is safe to keep in the repo. It never
# prints the wordlist or the matched text — only the offending file and a redacted
# match count — so even its output cannot leak the terms.
#
# Usage:  bash .github/scripts/pii-gate.sh [dist-dir]   (default: dist)
# Exit:   0 clean · 1 leak found · 2 misconfigured (wordlist/zips missing)
# ─────────────────────────────────────────────────────────────────────────────
set -uo pipefail

if [ -z "${ZDZ_PII_WORDLIST:-}" ]; then
  echo "PII gate: ZDZ_PII_WORDLIST is not set." >&2
  echo "  Give the wordlist from a local file; never commit it or store it as a GitHub Actions" >&2
  echo "  secret (see the header). For example:" >&2
  echo "    ZDZ_PII_WORDLIST=\"\$(cat /path/to/wordlist.txt)\" bash \$0 dist" >&2
  echo "  Refusing to report a gate as passed when it never actually ran." >&2
  exit 2
fi

DIST_DIR="${1:-dist}"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

shopt -s nullglob
zips=( "$DIST_DIR"/*.zip )
if [ "${#zips[@]}" -eq 0 ]; then
  echo "PII gate: no zips found in '$DIST_DIR' — run ./build.sh first." >&2
  exit 2
fi

for z in "${zips[@]}"; do
  unzip -q -o "$z" -d "$work/$(basename "$z" .zip)"
done

# Recursively extract any NESTED zips (e.g. a bundled sample-data seed shipped
# inside the artifact). A data bundle carried inside the release must be held to
# the same no-PII standard as the code, but a plain unzip leaves it as an opaque
# binary the scan below would skip. Extract each nested zip beside itself, then
# repeat until none remain (bounded, so a crafted zip bomb cannot loop forever).
for _pass in 1 2 3 4 5; do
  found=0
  while IFS= read -r nz; do
    dest="${nz%.zip}.extracted"
    [ -d "$dest" ] && continue
    mkdir -p "$dest"
    unzip -q -o "$nz" -d "$dest" 2>/dev/null || true
    found=1
  done < <(find "$work" -type f -name '*.zip')
  [ "$found" -eq 0 ] && break
done

# One fixed-string term per line; drop blanks. (Fixed strings, case-insensitive, matched on
# WORD BOUNDARIES via grep -F -w: a name like "Robin" is caught as a whole word, but NOT as a
# substring inside ordinary code. A term with a dash or a space in it matches too, since the
# separators are themselves word boundaries.)
pat="$work/.patterns"
# Normalize the supplied wordlist: strip CR (CRLF files), trim surrounding whitespace, then
# drop comment lines (# …) and blanks, so that a list may hold headings and notes. (A term that
# must literally begin with '#' is not supported — that leading character marks a comment.)
printf '%s\n' "$ZDZ_PII_WORDLIST" \
  | tr -d '\r' \
  | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e '/^#/d' -e '/^$/d' > "$pat"
terms="$(wc -l < "$pat" | tr -d ' ')"
echo "PII gate: scanning ${#zips[@]} artifact(s) against ${terms} term(s)…"

fail=0
while IFS= read -r f; do
  n="$(grep -F -w -i -c -f "$pat" "$f" 2>/dev/null || true)"
  if [ "${n:-0}" -gt 0 ]; then
    echo "  LEAK: $(printf '%s' "$f" | sed "s#${work}/##")  (${n} match(es); term redacted)"
    fail=1
  fi
done < <(find "$work" -type f ! -name '.patterns' \
           \( -name '*.php' -o -name '*.js'  -o -name '*.css'  -o -name '*.html' \
           -o -name '*.json' -o -name '*.txt' -o -name '*.md'  -o -name '*.yml' \
           -o -name '*.yaml' -o -name '*.svg' -o -name '*.pot' -o -name '*.po' \) )

if [ "$fail" -ne 0 ]; then
  echo "PII gate: FAILED — terms of the list found in the release artifacts (redacted from this log)." >&2
  exit 1
fi
echo "PII gate: clean — no term of the list in the release artifacts."
