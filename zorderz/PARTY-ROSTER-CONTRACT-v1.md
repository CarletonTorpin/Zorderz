# Party Roster Contract (v1)

> **Status:** Stable. The Zorderz **Party** core service.
> **Provider:** `ZDZ_Party` (`inc/class-zdz-party.php`).
> **Should adopt:** every surface that asks "which person?" (a share/participant picker, a Jobs assignee, a Surveys owner, future @-mentions).

## The rule
A person is **selectable** wherever the platform asks "which person?" iff they are an **active registered user with a usable email**, and **nothing else** gates them. In particular, selectability is **NOT** filtered by whether the user happens to hold a given app's access grant.

A picker that builds its own list from `get_users()` and a capability leaves out real people who were never granted that app, and something shared with them silently reaches no one. **Read this list instead.**

## The API

### PHP (canonical)
```php
$people = ZDZ_Party::selectable_people( array(
    'exclude'      => array( get_current_user_id() ), // optional
    'include_self' => true,                            // default true
    'search'       => '',                              // optional name/email substring
) );
// => [ [ 'id'=>7, 'name'=>'Robin Q', 'initials'=>'RQ', 'role'=>'zdz_sales' ], ... ]
```

Excludes the shared-kiosk role (`zdz_general`, a device, not a person), users flagged inactive (`zdz_inactive` user-meta; multisite spam/deleted), and anyone without a valid email. Ordered by display name. Memoized per request.

### Filter (extend, don't rebuild)
```php
add_filter( 'zdz_selectable_people', function ( $people, $args ) {
    // ADD people or adjust presentation only.
    // NEVER re-introduce an app-grant / capability filter; it hides real people.
    return $people;
}, 10, 2 );
```

### REST
```
GET /wp-json/zorderz/v1/party/people?search=&exclude=1,2
-> 200 { "people": [ { "id", "name", "initials", "role" }, ... ] }
```
Permission: any logged-in user. **Email is intentionally not returned**: eligibility is decided server-side; a caller that must email a party resolves the address from the user id it already holds.

## What NOT to do
- Do NOT build a picker from `get_users()` filtered by `user_can($u, 'read_<app>')` or an app-access meta.
- Do NOT reuse a messaging/app-specific roster as "everyone."
- Do NOT return raw emails to the browser.

## Consumer note
A share or participant picker calls `ZDZ_Party::selectable_people()` (or the REST route) for its candidates, then applies its own **explicit-share** semantics on top (a user is a *candidate* here; whether a transcript is actually shared with them stays that app's deliberate, per-transcript grant). `ZDZ_Party` decides *who can be chosen*, not *who has been granted*.

*End of Party Roster Contract v1*
