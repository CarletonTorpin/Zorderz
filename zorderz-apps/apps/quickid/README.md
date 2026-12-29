# Zorderz Quick-ID

A full-screen, photographable digital business card for the signed-in person.
Pull it in from the left edge of the homepage; another person photographs the
screen to keep the card.

It only shows things: there is no request, no form, and no nonce in the page. The
card is rendered on the server and shows only the **signed-in person's own**
identity. The shared device never shows a card, because it is not a person.

## Where the card gets its content

What is on the card about the business comes from the theme's Business Profile;
the person's lines come from their own account, and from what is typed for them
on their profile.

| Card element | Source |
|---|---|
| Logo (or a text wordmark fallback) | `ZDZ_Business_Profile::logo('wide','light')` / `::name()` |
| Main phone | `contact.phone` |
| License line | `identity.license` (rendered only when set) |
| "Formerly '…'" line | `identity.former_names` (rendered only when set) |
| Promo banner (two lines) | `brand.taglines.card_banner_top` / `.card_banner_big` |
| Card email | the person's own choice → `people.staff_email_pattern` → account email |
| Name | the person's own choice → "First L." from the account → display name |
| Title / cell | the person's profile |
| Wave + accent colors | derived from the brand ramp (`--ref-brand-*`) |

Every business field ships **empty**, and the card leaves out what is empty.

The email pattern may hold `{first}`, `{last}`, `{f}` and `{l}` (small letters)
or `{First}`, `{Last}`, `{F}` and `{L}` (a capital first letter):
`{first}.{last}@example.com` gives `alex.morgan@example.com`.

A phone number is a link that dials it. Written with its country (`+44 …`) it is
dialed as it stands; ten digits get `+1` for a business in the United States or
Canada.

## Behavior

- **Open:** a long, deliberate pull-in from the left edge of the homepage. The
  card previews as you pull but only commits to open once the pull crosses
  most of the screen, so a short edge touch or a tablet's system edge-swipe
  does not open it. Desktop: triple-click an empty spot in the far-left region,
  or mouse-drag from the left edge.
- **Close:** swipe left anywhere on the card, tap outside it, tap the X, press
  Escape, or use the Back gesture/button.
- **Safe by construction:** only the card slides (the close button never
  moves), page scroll is locked only while the card is fully open, and a
  gesture the system interrupts (no touchend, the tab hidden) always settles
  closed, so the card can never half-open or leave the page locked.
- The screen is kept awake (wake lock) while the card is shown.
- The card scales to the largest 4:7 portrait rectangle that fits the screen.

## Who sees it

Anyone signed in, on the homepage, except the shared device. Narrow or widen
with the `zqid_should_load` filter; adjust the final fields with
`zqid_card_data`.

## Per-person card fields

Set under **Users → Profile → Quick-ID Card**: card name override, title, cell,
and email override (`zqid_*` user meta).

## Notes

- Prefix: `zqid`. Class: `ZQID_Card`. Text domain: `zorderz`.
- Typeface: bundled Source Sans 3 (SIL OFL, see `assets/fonts/LICENSE-OFL.txt`)
  with a system fallback.
- The card face intentionally ignores light/dark/sunlight modes; only the
  backdrop is themed.
