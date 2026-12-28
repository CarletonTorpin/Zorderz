# Invoice Creator (optional / beta)

A bundled Zorderz app for pay-by-card invoicing. An admin creates an invoice; the
customer opens a hosted pay page (`/pay/<token>`) and pays by card through a
Stripe account; a signed Stripe webhook marks the invoice paid and emails a
receipt. Refunds and a CSV export are included.

**A pay link on an invoice.** When a FreshBooks connection is configured, type the
number printed on the invoice. It has to be the same customer's. The pay link is
added to it as one more line, and its own lines, total, and date stay as they are:
what FreshBooks saved is compared with what was there. When the invoice has a pay
link already, unpaid or paid, the page says which one and asks before it makes
another; an earlier unpaid link is closed then. When FreshBooks does not answer,
the link can be made without it and copied into the invoice by hand.

**An invoice has one payment**, on however many devices its pay page is opened.
Should a second one come in all the same, it is kept, the merchant is emailed, and
the Invoices page shows it under "Paid twice", with the button that gives it back.
An invoice that was paid less than it asks, or in another currency, reads "paid,
please check". Before anything is given back, the card service is asked what went
back already.

**What a button did** is said on the next page, and kept until somebody has read it.
A form that is sent twice makes one link.

Amounts are typed, charged and shown with the digits their currency has: 5,000 yen
is charged as 5,000 yen. The app stores hundredths of a unit in every currency.

This module is **optional and beta**. An admin configures it under
**Invoices → Settings**, and nothing is charged or sent before that.

## What it needs

- The Zorderz theme (provides the dashboard, roles, and the `zorderz/v1` REST
  namespace this app registers into).
- A Stripe account (secret key, publishable key, webhook secret).
- Optionally a Stripe **Connected Account** for Stripe Connect payouts, and a
  FreshBooks OAuth app for pay-link injection.

## Configurable settings

- **Platform fee.** *Invoices → Settings → Platform fee (%)*, **default 0 (off)**.
  It is charged as a Stripe Connect application fee **only** when a Connected
  Account ID is set; with no connected account the app makes a plain charge on the
  site's own Stripe account and no fee applies.
- **Thank-you / return URL.** Blank shows the built-in on-site thank-you page; set
  a full URL to send customers elsewhere.
- **A FreshBooks connection of its own.** This app keeps its own FreshBooks OAuth
  credentials and refreshes them itself, so no other connection's token refresh
  can lock it out.
- Identifiers use the `zic` prefix; REST routes live under the theme's single
  `ZDZ_REST_NS` constant.

## Settings reference

| Setting | Default | Notes |
|---|---|---|
| Stripe publishable / secret / webhook secret | empty | required to take payment |
| Connected Account ID | empty | optional; enables Stripe Connect + platform fee |
| Platform fee (%) | `0` | disclosed; only applies with a connected account |
| Thank-you / return URL | empty | blank = built-in on-site thank-you page |
| Thank-you page: heading, what it says | empty | blank = neutral words |
| Receipt email: subject, what it says | empty | blank = neutral words; the amount and the invoice's number are always there |
| FreshBooks Client ID / Secret / Account ID | empty | optional pay-link injection |
| Merchant email | admin email | payments, a payment to check, one that came in twice |

## Kill switch

Add to `wp-config.php` to load nothing from this module:

    define('ZIC_DISABLE', true);

## Data

Activation creates three tables: `wp_zic_invoices`, `wp_zic_payments`,
`wp_zic_webhook_events`.

License: GPL-2.0-or-later. Text Domain: `zorderz`.
