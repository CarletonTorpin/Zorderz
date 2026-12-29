# Zorderz: Scheduler (module)

A calendar for the Zorderz dashboard: personal appointments, paint-your-own
availability, and a color-coded shared team calendar. It works entirely on its
own tables, and can sync with outside calendars in one of two ways. Both are off
until an administrator sets one up.

This is a bundled app **module**, not a standalone plugin. It loads from
`zorderz-apps.php`, registers with the theme through the `zdz_register_apps`
filter on `after_setup_theme`, and declines cleanly when the theme is absent.

- **Class prefix:** `ZSCH_` · **function/option/table prefix:** `zsch_`
- **App id:** `scheduler`
- **REST:** every route under the theme's single `ZDZ_REST_NS` constant, at
  `zorderz/v1/scheduler/…` (the namespace literal is never hand-typed).
- **On a new site** there is nothing to clear out: no credentials, no mailboxes,
  no appointments, and the time zone is the site's own.

## Calendar sync: two ways, both optional

### 1. Connected Calendars

Each user connects **their own** Google and/or Microsoft (Exchange) account via
per-user *delegated* OAuth and picks which of their calendars count as busy time.
This needs no administrator of the whole organization and works for any mix of
providers, so start with it. Only the user sees their event details; teammates
see only busy or free.

**Admin setup** (Settings → Zorderz Scheduler → *Connected Calendars*):

1. Register a **Google OAuth client** (Web application) and/or a **Microsoft
   Entra multitenant delegated** app. These are separate from the one connection for the whole team below.
2. Register the exact redirect URI the settings screen prints for each provider
   (`/?zsch_oauth=callback&provider=google|microsoft`).
3. Paste each provider's client id + client secret (secrets are stored
   server-side only, never returned to the browser).
4. Tick **Enable Connected Calendars**.

Users then connect from the Schedule widget's ⚙ *Connected calendars* card, or
from the theme's **Settings → App Authorizations → Connect a Calendar** button,
which deep-links here via `?zdz_connect_calendar=open` (the cross-component
contract with the theme's App Authorizations card).

**Copies in a person's own calendar** (off until an administrator ticks it on the
same page): each person picks one of their calendars, and how much a copy says
(only that the time is taken, the title and the time, or everything). Moved,
cancelled, and repeating appointments follow; a repeating one is copied sixty
days ahead. A copy somebody deletes in their own calendar stays deleted, and one
press takes every copy out again. No customer is ever invited. The Microsoft app
needs the delegated permission `Calendars.ReadWrite` for this, the Google client
the scope `calendar.events`; people who want copies connect once more.

Immutable provider keys identify an account (Google `sub`, Entra `tid:oid`);
email is a display label only. Tokens are encrypted at rest.

### 2. One Microsoft 365 connection for the whole team (optional)

Where every mailbox is in **one** Microsoft 365 organization (Microsoft calls it a
tenant), an administrator may register a single Azure AD app, and every mailbox
syncs both ways without each user connecting.

**Azure setup** (Settings → Zorderz Scheduler → *One Microsoft 365 connection for the whole team*):

1. In the Azure portal, **App registrations → New registration** (single tenant).
2. **API permissions → Microsoft Graph → Application permissions →
   `Calendars.ReadWrite`**, then **Grant admin consent** for the organization.
3. **Certificates & secrets → New client secret**; copy the secret *value*.
4. In the settings screen paste the **Directory (tenant) ID**, **Application
   (client) ID** and the **client secret**, set the default time zone if you want
   to pin one, tick **Enable sync**, and save. Use **Test connection** to verify.
5. Under **Mailboxes**, which appears then, fill in each person's address (the one
   that is known stands beside the empty field; **Use …** puts it in) and press
   **Save mailboxes**. An empty field: nothing of that person is synced.

**Only a confirmed mailbox is opened** (`ZSCH_Mailboxes`, user meta
`zsch_mailbox_ok`). The one key opens every mailbox of the organization, so the
address an account happens to have, or that Mailbox Identity knows
(`zsch_mailbox`), is offered on that page and used for nothing. An address that
is somebody else's, or a shared mailbox, is refused; one that becomes somebody
else's later stops counting, and the page says why. A site whose sync was on
before mailboxes were confirmed keeps the ones it used, once, and administrators
are asked to look at them until they press Save mailboxes.

**What a change made in Outlook does here.** A visit made here for the team, or any
shared appointment made here: its time and its place follow (a copy without a place
leaves ours), and it is cancelled when it is cancelled there; its title, its notes,
and busy or free stay as they were made. A private appointment, and one that came
from Outlook, follow in those too. Whose an appointment is, and who sees it, never
change. Outlook hands over the first 255 characters of the notes: longer notes that
begin with them stay whole, and are sent back only once they are changed here.

Until either is set up nothing is sent anywhere, and the calendar works on its own.

## Identity & Core services

The business's facts come from Core:

- **Time zone** resolves through `ZDZ_Business_Profile` / the WP site setting
  (`ZSCH_Settings::default_tz()`), with an optional setting of its own.
- **Roles / access** use the platform role slugs (`zdz_owner … zdz_general`) and
  caps (`zdz_access_app`); the shared kiosk (`zdz_general`) is read-only and every
  write path refuses it server-side.
- **Dates, the clock and the first day of the week** follow the Business Profile's
  Locale and the site's own setting; what a visit is called, how long it takes and
  which times are offered are the business's (Settings → Zorderz Scheduler, or an
  Identity Pack's `flows.visits`).

## Repeating appointments

An appointment can repeat (the editor's **Repeats** menu, or `rrule` on the REST
create/update). A series is ONE row carrying an RFC 5545 rule, expanded into
occurrences when the calendar is read; a rule the engine cannot expand is refused
at the write with its reason. Editing or deleting one occurrence asks **just this
one / this and all following / every one**, each a different write
(`/events/{id}/instance`, `/events/{id}/split`, `/events/{id}/following`).
Occurrences hold their wall-clock time across daylight-saving changes; a time that
occurs twice resolves to the first, a skipped one to the offset before the gap. A
job that spans several days is linked appointments sharing a `job_id`, not a
repeating one.

Every appointment carries a stable `uid` and a `sequence`, and every write is
recorded in `wp_zsch_change_log` with its source (a person, or a sync).

## Work calendars

On the team grid, busy time from a connected calendar shows only *that* a person
is busy. If the business lists its own mail domains under **Settings → Zorderz
Scheduler → Work calendar domains** (`zsch_work_domains`), busy time from accounts
on those exact domains also shows *what*: never for a personal account, never for
an event marked private, never for a feed set to busy-only. Blank (the default)
discloses no titles.

## Health

The settings screen ends with a read-only **Health** panel: running build vs.
schema, the five-minute tick, expected columns and indexes, the database's index
limits, the backfill, and the zone database (fingerprint and a DST self-test). The
running version and any zone-database change are also written to the site's own
PHP error log (`Zorderz Scheduler ACTIVE`, `Zorderz Scheduler TZDATA`); nothing is
sent anywhere else.

## Appointment states

An appointment is `confirmed`, `tentative` or `cancelled`; a painted hour is `open`
or `busy`. The states are the calendar's own and are not a setting.

## Tables

`wp_zsch_appointments` · `wp_zsch_availability` · `wp_zsch_graph_map` ·
`wp_zsch_calendar_accounts` · `wp_zsch_calendar_feeds` · `wp_zsch_external_events` ·
`wp_zsch_participants` · `wp_zsch_writeback_map` · `wp_zsch_change_log` ·
`wp_zsch_time_asks`
