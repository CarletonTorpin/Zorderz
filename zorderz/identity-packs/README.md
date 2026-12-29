# Identity Packs

An Identity Pack is a business, as data.

Core ships empty. It knows how to run a field-service operation (items, prices,
people, permissions, workflow); a pack tells it about a business: names, brand,
contact details, sending identities, role labels, and the rules, words, prices,
and pay plans the table below lists.

Applying a pack fills a fresh install with the business's own values. Exporting
one turns a running install back into reviewable files.

## Where packs live

```
wp-content/zorderz-identity/<pack>/      ← yours; survives theme updates. Preferred.
<theme>/identity-packs/<pack>/           ← shipped examples. Overwritten on update.
```

The first path wins if a pack of the same name exists in both. Put anything real
in `wp-content/zorderz-identity/`.

## The fifteen files

A full pack is fifteen files. **This version reads all fifteen**, each in part;
the table says which keys. What a read file carries that nothing reads is
listed on the preview, and the other files are recognized, reported, and left
completely alone, so a pack written today for a later version loses nothing by
being loaded now.

| File | What it carries | Read by this version |
|---|---|---|
| `profile.yml` | Names, brand, contact, domains, senders, locale | **yes** (`domains.public_pages`: whether visitors may read this site's published pages), plus `email.work_domains` and `email.shared_outage_domains`; `legal.agreement_pack`, `contact.function_mailboxes.cancellations`, `insurance.general_liability` (Agreements); `identity.registrations` (and rows of `compliance.registrations` with `on_paper: true`), `locale.paper_size`, `tax.rates`, `tax.prices_include`, `documents.payment_methods` (On your paper) |
| `org.yml` | Role labels, per-role app grants, departments, channels | labels, tiers, app grants, `data_permissions` (what a role may see), `app_groups`, `alerts.role_category_grants`, `work_hours.default` (one stretch a day, or a whole `week`); `messaging.channels` (Messaging); `team_roles.abilities`, `team_roles.vehicles`, `team_roles.driving_ability` (Team Roles); `project_types`, `repair_type` (Jobs: the kinds of project), `project_teams` (Jobs: who works a line of work together); `prep.shop_orders` (Prep: who sends an order from the shop, and who it goes to) |
| `parties.yml` | The roster: people, partners, shared devices, system actors | `people[].team_roles` with `items`, `abilities`, `vehicles` (Team Roles marks); `suppliers` (Stock: whose order mail becomes an order under Incoming) |
| `catalog.yml` | Products and services, subtypes, aliases, attributes | `subtypes`, `items` (the catalog itself); `price_book`; `vocabulary.plain_words`, `vocabulary.model_words`, `vocabulary.visit_words`, `vocabulary.things`, `vocabulary.size_numbers`; `estimate` (Estimates); `prep.rolls`, `prep.kinds`, `prep.spare_sheet`, `prep.materials`, `prep.bring`, `prep.reader_words` (Prep); `receipts.item`, `receipts.cards`, `receipts.line_words` (Receipts); `photo_look` (the photo reader), with `photo_look.names` (names for photos in Media); `survey_tags`, `marketing.promote`, `marketing.trailers`, `marketing.sign_designs`, `prospecting.products` (Route Planner); `canvassing.service`, `canvassing.hanger_types` (Doorhangers); `ledger.brands`, `ledger.product_codes` (the chat's sales figures) |
| `pricing.yml` | Pricing schemes and the price book | `price_book`: version, price rules, rules, prices, packages |
| `costs.yml` | Supplier costs and cost formulas | `price_book`: supplier costs (admin-only, never in the catalog); `cost_book` (Commission: what each item costs); `prep.material_cost_per_sq_in`, `prep.roll_cost_per_ft` (Prep) |
| `compensation.yml` | Commission structures, piece rates, floors | `plans`, `piece_rates`, `product_minimums`, `ledger_words`, `settings` (Commission); `hourly` (Hours) |
| `territories.yml` | Service areas and who owns them | `zones`, `rules`, `territories` (Territories app); `place_names`, `jurisdiction`; `postal_cities` (Estimates); `property_lots` (Jobs); `canvassing.default_area`, `.map_center`, `.places`, `.address_source`, `.hazard_layers`, `.hazard_names` (Doorhangers); `canvassing.jurisdictions`, `.school_layer`, `.rules_region_words`, `.rules_default_place` (Route Planner); `settings.areas_by` (Territories: what a territory is made of) |
| `connections.yml` | External systems: **references to secrets, never secrets** | `ai.*`, `vulnerability_feed.key`; `prep.backup_model` (Prep); `documents_gateway.url`, `.secret`, `.sealing_key` (Document desk); `media_gateway.url`, `.secret` (3D uploads) |
| `mappings.yml` | How this business's words map to external systems' words | `order_forms`, `jobs.crm` (Jobs); `messaging.video_embed_classes`, `messaging.video_hosts` (Messaging); `crm.desk_leads`, `crm.estimate_leads`, `crm.number_field`, `crm.lead_stage`, `crm.lead_pipelines`, `crm.keep_lead_current`, `crm.reuse_lead_hours`, `crm.photo_links` (Estimates' leads); `lead_sources.*` (the chat's sales figures); `crm.accepted_stage` (Estimates); `crm.lead_pipeline_words`, `crm.lead_pipeline_other`, `crm.pipelines_not_for_leads` (Leads); `advertising.lead_sources`, `advertising.channel_sources` (the chat) |
| `document-conventions.yml` | How paperwork is written and numbered | `estimate` (Estimates), including `estimate.followup`, `estimate.import_rules`, `estimate.closing_line`, `estimate.customer_link_days`, `estimate.pay_names`, `estimate.sale_form`, `estimate.sizes_on_paper`, `estimate.size_names`, `estimate.line_notes_on_paper`, `estimate.spoken_dates_as_dates`, `estimate.location_line`; `desk.pay_methods`, `desk.how_to_pay`, `desk.default_terms`, `desk.see_all_roles`, `reference_code.categories` (Document desk); `agreements.substantial_commencement` (Agreements); `ledger.*` (the chat's sales figures); `estimate.invoice_number`, `estimate.invoice_due_days`, `estimate.usual_terms_on`, `estimate.words` (paper); `agreements.words`; `desk.payment_schedule`, `desk.limits`, `desk.history_resend` (Document desk) |
| `flows.yml` | Workflow stages, timings, and what closes a stage | `steps` (Jobs: `steps.order.kinds`, the kinds of work ordered from a supplier; `steps.cut.kinds`; `steps.invoice.when`; `steps.<step>.who`, who does the step), `projects` (Jobs: how the Projects list is sorted, what finished work is called, and why a project is closed out); `visits` (Schedule: booked visits), `appointments` (Schedule: whether an appointment can invite people by email address, and which visits are not the work); `lead_times` (Agreements) |
| `rules.yml` | The business's own operating rules, as data | `notifications`, `contacts`, `usage_records`, `ai_spend`, `security_monitor.public_registration`, `home_tiles`; `media.same_property_m`, `media.photo_check`, `media.new_photo_visibility`; `estimates` (Estimates), including `estimates.side_notes`, `estimates.zero_by`, `estimates.required`, `estimates.stub_line`, `estimates.same_customer`, `estimates.returning_customer`, `estimates.away`, `estimates.field_rights`, `estimates.payment_schedule`; `commission.places`, `.product_words`, `.location_items`, `.quiet_words`, `.work_again`, `.no_cost_lines`, `.ai_rules`, `.lookback_days` (Commission: reading invoices); `commission.goods` (Commission: goods on invoices); `hours`; `prep` (Prep: `prep.queue`, `prep.sheets`, `prep.internal_orders`, `prep.side_convention`, `prep.first_roll`, `prep.match`, `prep.reader`); `surveys.google_reviews`, `surveys.once_per_address_days`, `surveys.copies`, `surveys.follow_up`, `surveys.work_categories`, `surveys.choice`, `surveys.lead`, `surveys.tasks`, `surveys.tell_waiting`, `surveys.sync_days`, `surveys.rating_page`; `canvassing` (Doorhangers); `marketing.sign_days`, `marketing.trailer`, `marketing.yard_signs`, `prospecting.weights`, `prospecting.wishes`, `prospecting.wish_words`, `prospecting.wish_labels` (Route Planner); `marketing.sign_homes` (Jobs: homes a yard sign may be offered to), `jobs.ask_finished` (Jobs: ask after the camera whether the work is finished), `jobs.solo_operator` (one person runs everything: jobs can be given to yourself), `jobs.time_rule` (who sets a job's time, and who asks for another one), `jobs.rules` (finishing and closing a job, and how long sold work without a day is shown), `jobs.repair_words`, `jobs.count_words`, `jobs.purchase_orders`, `jobs.log_repair` ("Log a repair" and its two lists), `jobs.accepted_without_salesperson`, `jobs.group_homes`, `jobs.orders`, `jobs.order_checks`, `jobs.teams_see_projects`, `jobs.photo_notes_for`; `schedule_paperwork` (the day of the work read out of estimates and invoices); `leads.from_catalog`, `leads.kinds`, `leads.general_words`, `leads.season`, `leads.area_from`, `leads.areas`, `leads.per_search`, `leads.lookback_days`, `leads.cooldown_days`, `leads.excluded_companies`, `leads.ignored_invoice_lines`, `leads.spend_steps`, `leads.crm_territory_field` (Leads); `lessons.allowed_hosts` (Lessons); `agreements.subcontractors_used`; `testing.fixture_customer_name`; `ledger.*`; `research` (deep research limits); `inbox.folders_left_out`, `email.history_months` (Email); `stock.costs_for` (Stock); `receipts.list_lines`, `receipts.photo_days`, `receipts.without_photos` (Receipts); `chat.pictures`, `chat.second_look`, `chat.customer_word`, `chat.customer_own`, `chat.website_pages`, `chat.shared_device`, `chat.shared_device_model`, `chat.shared_device_starters`, `chat.share_with_admins` |
| `knowledge.yml` | Company facts the assistant may state | `privacy_view`: safe words and phrases; `names.soundalikes`; `addresses.street_first_words`, `addresses.street_end_words`; `access_code_words`; `outside_ai.words`, `.towns`, `.makes` (what an outside Ai may be told); `documents` (Knowledge: categories and the words of a price list) |
| `voice.yml` | How the business writes | `assistant` (what the chat calls itself and how it sounds); `email.voice`; `ask.dictation`; `notes.crew_words`, `notes.places`; `estimates.followup` (messages written from the estimate list), `estimates.after_yes` (messages to a customer who said yes); `leads.checkin` (emails to leads); `receipts.wording`; `invoices.receipt_subject`, `.receipt_text`, `.thanks_heading`, `.thanks_text`, `.thanks_url` (Invoices: the receipt email and the thank-you page); `surveys.invite`, `surveys.status_vocabulary`, `surveys.note_reading` |

Every value goes through the same check the setting's own screen uses. A value
that fails is **refused**: the preview lists it with the reason, and it is not
applied. Nothing is guessed or rounded into range, and a safety limit is never
widened: a pack may choose a stricter value than the platform's, never a looser
one. One app reads differently: **Prep leaves out what it cannot use without a
word**, so on its rows compare what the preview says will be stored with what
you wrote. `example-business/` shows the most used files with neutral example
values; the shapes of the other keys are in the sections below.

**Some keys switch something on.** Read these twice in the preview, because each
sends, writes, or asks something from then on: `rules.yml`
`estimates.followup.rhythm.enabled`, `estimates.followup.billing_line`,
`estimates.payment_notes_mode`, `estimates.change_notes`,
`estimates.outside_changes`, `prep.match`, and `jobs.ask_finished`;
`mappings.yml` `crm.desk_leads` and `crm.estimate_leads`. Everything else that
reaches a customer or another system, or costs money by itself, is switched on by
a person on the site, never by a pack: the Document desk, 3D uploads, the photo
reader, what an account in Privacy View may open, sending from a mailbox, and
letting the Ai read each place's rules on signs and trailers.

## Two accepted schemas

Both are read; the loader detects which one it has and says so.

**The canonical schema** is the long-term one, and it is richer than what this
version stores: phones are an ordered list with one canonical entry, senders are
a list keyed by purpose that can inherit from one another, registrations repeat,
review destinations are typed. Write packs this way and they will still be
correct when the fuller consumers land. `example-business/` is written this way.

**The flat schema** mirrors the Business Profile's own field names exactly
(`identity.trading_name`, `contact.phone`, `web.app_domain`, `brand.ramp`). It is
the easy path if you are hand-writing a small pack for one install.

Anything the loader carries but cannot yet use is listed for you on the preview
screen. It is never dropped silently.

## Logo artwork

Four slots: two shapes, each in two ink colors.

```yaml
# profile.yml
brand:
  logo:
    wide:                       # 2:1 PNG: the lockup
      dark: "https://…/logo-wide.png"        # normal colors, for light surfaces
      light: "https://…/logo-wide-white.png" # white/pale, for the topbar
    square:                     # 1:1 PNG: the mark alone
      dark: "https://…/mark.png"
      light: "https://…/mark-white.png"
    favicon: ""                 # optional; falls back to the square mark
```

**`dark` and `light` name the ink, not the background.** Dark ink goes on light
surfaces; light ink is the white version for a dark topbar. This trips everyone
up, so nothing in the code asks you to think about it; a caller asks for the
background it is drawing on and the right ink is chosen for it.

Supplying only one file is fine. The resolver falls back in a declared order:
right shape and ink, then right shape wrong ink, then the other shape, then the
business name as text, and reports what it actually found, so a square standing
in for a wide slot is laid out as a square and centered rather than stretched.
The one exception is the home-screen icon, which takes a square or nothing: a
wordmark squashed into a launcher tile looks worse than the default icon.

If your artwork is 3:1 or 4:5, use it anyway. The settings screen will tell you
the proportions do not match the slot, and the image gets fitted inside its space
with room left over. That is a note, not a rejection.

## The price book

The price book is a priced list of variants (each with a SKU, a size and the
options that pick it) for each product family. It is split across three files
so that what a thing is, what it costs the customer and what it costs you stay
apart:

```yaml
# catalog.yml
price_book:
  families:
    - key: example_shelves        # 2-32 lower-case letters, digits, underscores
      label: "Example shelves"
      brand: "Example"
      match: { ... }              # the words that read an estimate line (see ZDZ_Price_Book::match_line)
      prompt: "..."               # how a model should write a line for this family
  variants:
    - { sku: EX-SH-10, family: example_shelves, kind: unit, label: "Shelf up to 10 x 20",
        dims: { max_width_in: 10, max_height_in: 20 }, attributes: { wood: pine } }
# pricing.yml
price_book:
  version: "example-1"
  families: [ { key: example_shelves, price_rules: { "Shelf": "100 each" }, rules: [] } ]
  prices:   [ { sku: EX-SH-10, price: 100 } ]
# costs.yml  (supplier costs: shown to administrators only, never written into the catalog)
price_book:
  costs:    [ { sku: EX-SH-10, cost: 50 } ]
```

A price or cost for a SKU the catalog does not have refuses the whole book, so a
typing slip never prices the wrong thing. A variant with no price is "quote by
hand". The matching block uses multi-line text, so write these files as JSON.

## One price for a whole job

Work that is sold at one price: the estimate has one line with the price, and under it
the parts with their count and no price. Zorderz adds it up. The list is on Zorderz →
Price Book too, and a pack replaces it whole. With one mistake in it nothing is taken.

```yaml
# pricing.yml
price_book:
  packages:
    - name: "Outdoor lighting, installed"      # the line that carries the price
      text: "All fixtures, wiring, and set-up"
      words: [ outdoor lighting ]
      parts:
        - { name: "Path light", words: [ walkway light ], price: 40 }
        - { name: "Flood light", price: 90, alone: 30 }   # alone: when the customer puts it up, the materials only
      extras:    [ { name: "Timer", price: 25, with: "Flood light", each: 1 } ]
      leave_out: [ { words: [ ladder ], note: "Ladder work needed." } ]
      alone:                                   # the customer takes the parts and does the work alone; leave it out for never
        name: "Outdoor lights, ready for you to put up"
        words: [ diy, do it themselves, by himself ]      # what calls for it when an estimate is changed in words
        share: 50                              # percent of the price of each part without a price of its own for it
        rest: "Outdoor lighting, the part we install"     # the line for what is left to the team
        always: [ "Path light" ]               # parts the customer does as soon as they do any of it
```

Also there: `general`, `general_part`, and `sizes` (a size that makes a line another part).

## The catalog and what it costs

What you sell and do, as Zorderz → Item Engine shows it. An item that is there already
keeps everything the pack does not name; an item the pack does not name is not touched.

```yaml
# catalog.yml
subtypes:
  - { id: lamps, name: "Lamps" }              # type: product or service; scope: global or one_off
items:
  - id: example-lamp                          # without one it is made of the name
    name: "Example lamp"
    subtype: lamps
    words: [ table lamp, bedside lamp ]       # what it is called on paper, besides its name
    not_words: [ lamp shade ]                 # with one of these on the line it is not this item
    unit: [ lamp, lamps ]                     # one of it, and several
    counted: true                             # it is counted, as pieces sold
    priority: 60                              # which of two items wins when both could be meant; 50 without it
    facts:
      brand: "Example Brand"                  # the sales list of Commission adds up by it
      on_job: [ { says: [ repair ], is: example-lamp-repair } ]   # on an invoice that says "repair" it is the other item
  - { id: example-lamp-repair, name: "Lamp repair", type: service }
# costs.yml  (shown to administrators only; needed by Commission)
cost_book:
  - { item: example-lamp, cost: 12.50, source: "Price list of the supplier" }        # money for one
  - { item: example-lamp-repair, percent: 40 }                                       # a share of what it was sold for
  - { item: example-shade, formula: "width_in * height_in * cost", cost: 0.05, usual_size: [ 10, 12 ] }   # the usual size, in inches, stands in where a line says none
```

An item can also say `type` (product or service), `sells` (standalone, component, or both),
`part_of` (the item it is a kind of), `made_of` (what one of it takes from the shelf:
`[{ item: example-bulb, qty: 1 }]`), `ids` (its ids in other systems), and `in_use`. A cost
written into `catalog.yml` is refused: everybody who signs in can read the catalog. An item's
cost says `cost`, `percent`, or `formula` (which can use `width_in`, `height_in`, `quantity`, and
`cost`); `in_use: false` keeps it without using it.
A new cost counts for months that are still open; a locked month keeps its figures. With
`from: 2027-01` it counts for invoices paid in that month and later, and the months before keep
the cost they had.

### New goods, or work on old ones

"Lamp, rewired" names a lamp and sells none. "Double lamp" at the price of two is two. From a
month you name, Commission reads the price of a line as well as its words. Each fact is
optional, and an item without any is read by its words:

```yaml
# catalog.yml
items:
  - id: example-lamp
    facts:
      sold_new:                               # what one new piece sells for
        from: 100                             # a line for less sold a part, or work on one
        with_work_from: 150                   # beside a word such as "repair": from here on a new one was sold too; without it never
        ask_from: 90                          # work at this price or more is listed for a person
        pair_from: 180                        # from here on "double", "pair", or "set" is two pieces
      only_with: [ lamp, shade ]              # its name counts only beside one of these words: for a name that is a place too
      on_line:                                # what else a line of it can hold, each an item with its own cost
        - { says: [ brass ], is: example-lamp-brass, not_before: [ screw ], unless: [ painted ] }
        - { says: [ dimmer ], adds: example-dimmer, each: true }    # one for each piece; without `each` one for the line
# rules.yml
commission:
  goods:
    costs_from: 2027-01                       # the first month whose commissions are worked out so
    pieces_from: 2027-02                      # the first month whose pieces are counted, and paid, so
    free_pieces: skip                         # pieces at no price do not count (count: they do, where the line gives a number)
    work_words: [ loose socket ]              # beside: repair, service, adjust, rewire, re-wire ...
    pair_words: [ twosome ]                   # beside: double, dbl, pair, set
    site_from: 2027-02                        # the first month whose pay by the piece leaves out work at the customer's place
    site_words: [ on site, in place ]         # a line that says so was done there; "approved on site" does not count
    site_items: [ example-lamp ]              # the kinds of piece that are not paid by the piece there; they still count as sold
```

Until a month is named nothing changes. The tab "Goods on invoices" of Commission's settings shows what would.

## Privacy View words

An account in Privacy View sees every capitalised word it does not know as a
name. Your product, trade and place words are known once your pack lists them:

```yaml
# knowledge.yml
privacy_view:
  safe_words:   [ lampshade, footstool ]
  safe_phrases: [ "example hill", "example falls" ]   # two words or more; safe only together
```

## Trade and street words

Zorderz knows general words for the parts of a building and general street
words. Your trade's words for things and your region's own street words are
added by the pack. A number beside one of
your trade's words is read as a count, a size or a price, never an access code;
an address written with one of your street words is hidden before anything is
sent to the Ai, and becomes a map link in chat answers.

```yaml
# catalog.yml
vocabulary:
  things: [ lamp shade, footstool ]         # also the ask bar's words for things

# knowledge.yml
addresses:
  street_first_words: [ rue, strada ]       # a word or two of letters each
  street_end_words: [ Close, Crescent, Mews ] # one word each: endings beyond the common ones
```

Access codes (gate, lockbox, alarm, door, keypad) are sealed before anything is stored
or sent to the Ai. The usual words for one are known in English, German, French, Spanish,
Portuguese, Italian, Dutch, Danish, Norwegian, Swedish, and Polish. Add your own here, or
under **Zorderz → Gate code key**:

```yaml
# knowledge.yml
access_code_words: [ Hofbox, key cabinet ]  # a number after one of these is a code; 2 to 40 letters, digits, or spaces
```

Phones and addresses are read the way the country of your Business Profile writes them.

Your words for things also tell the code reader what a number beside them means:
list the kinds, colors and materials your paperwork puts beside a size.

## What an outside Ai may be told

The model gateway, and any provider without a zero-retention contract, is told only words
that are known to be nobody's name. Zorderz knows everyday English, everyday Spanish, sizes,
and the everyday things of many trades; the names of your items, your price book, and the
places in `territories.yml` come on top. Every other word is held on the site: a new product,
a make, and, in a business that writes in another language, most words. Nothing breaks, but an
answer says less, so list the words here, or under **Zorderz → Ai usage**, where a line can be
tried:

```yaml
# knowledge.yml
outside_ai:
  words: [ Zephyrline, wingback, Leuchte ]   # letters, with spaces, digits, or hyphens between them; never a person's name
  towns: [ Springfield, Northtown ]          # beside your own places: a town that is in no list is not told
  makes: [ Alma ]                            # a make that is a first or last name too: read as the make only right before a thing
```

## Your documents

```yaml
# knowledge.yml
documents:
  categories:       [ { label: "Price lists", holds: "What our suppliers charge" } ]   # the Ai files a document in one of them
  price_categories: [ price-lists ]         # only a document filed here may be marked as a price source; none: any may
  price_words:      [ tariff ]              # words that make a question about a price, beside the general ones
  product_words:    [ example lamp ]
```

## Your words for visits, sides, paperwork and video pages

Four things every business words its own way. Each has a built-in default that a
pack replaces; leave a key out and the default stays.

```yaml
# catalog.yml: the words your visits go by after a customer's name, so that
# "the Example checkup" codes the name before anything reaches the Ai.
# One word each, three letters or more; job, install, estimate and repair are built in.
vocabulary:
  visit_words: [ checkup, handover, walkthrough ]
  size_numbers:                              # numbers your trade writes a size with, a width and a height as one ("shelf 1218"):
    - { digits: "12(18|24)" }                # a size beside a building word or one of vocabulary.things, never an access code
    - { digits: "16(20|30)", after: shelf }  # after: only right after this word. pair: the second of two ("1218 and 1224")

# rules.yml: how your paperwork names the places its pieces go to, as one line Prep's
# cut-list reader is told (also on Prep's own settings page, "How places are named").
prep:
  side_convention: "Places are lettered: A is the front, B the back."

# document-conventions.yml: how your own paperwork reads, for the estimate import
# reader. Your list REPLACES the built-in rules (salesperson initials, header
# discounts, several things under one price); at most 20, one line each.
estimate:
  import_rules:
    - 'A line that starts with "Opt." is an optional extra the customer has not chosen. Its kind is "note".'
    - 'A salesperson code is the two letters after the word Rep at the foot of the page.'

# mappings.yml: the class names on your own video pages, so a page pasted
# into Messages keeps its chapter list. Give any of the four; the rest stay Zorderz' own
# (zdz-video-embed, zdz-video-chapter, zdz-video-heading, zdz-video-title).
# video_hosts: the sites whose videos play in a message (vimeo, youtube; vimeo
# alone when it is left out). A video from another site shows as a link.
messaging:
  video_hosts: [vimeo, youtube]
  video_embed_classes: { embed: video-embed, chapter: chapter-link, heading: chapters-heading, title: chapter-title }
```

For code, each also has a filter that runs after the pack's value:
`zdz_private_job_words`, `zprep_side_convention`, `zest_import_paperwork_rules` and
`zim_video_embed_classes`.

## Settings in rules.yml

```yaml
# rules.yml
notifications:
  quiet_hours: { start: "21:00", end: "07:00" }   # 24-hour times; the same in both turns quiet hours off
contacts:
  reaching_results: [talked, replied]             # of talked, voicemail, no_answer, replied
usage_records:
  raw_days: 180                                   # whole days, at least 90
media:
  same_property_m: 120                            # meters, 10 to 1000
chat:
  pictures: false                                 # true: a question in the chat may bring pictures and PDFs; the Ai gets them as they are
  second_look: off                                # complex or all: a quick model compares an answer with its data before it is shown
  customer_word: garden                           # sent as a message on its own, it turns customer view on and off
  customer_own: true                              # whoever turns it on can say which customer looks on: their own amounts and the list prices then show
  shared_device: false                            # true: the shared device may ask how many, what an item costs, and how things are done
  shared_device_model: same                       # which model answers there: same (everybody's), quick, or quick_high (thinks longer)
  shared_device_starters: ["How many jobs did we do this month?"]   # its starter questions; none: neutral ones
  share_with_admins: false                        # true: people may let administrators read a chat of theirs, or all
  website_pages:                                  # pages of the website the chat may open when somebody asks for one
    - { name: Services, url: "https://www.example.com/services", words: [our work], kind: page }   # page, tool, or company
ledger:
  pay_methods: { Quick transfer: Bank Transfer }  # what people here call a payment type of the billing system
email:
  history_months: 12                              # how far back mail is read, 1 to 120
inbox:
  folders_left_out: [Newsletters]                 # folders of this name are read in no mailbox
stock:
  costs_for: admins                               # who sees what things cost: admins or everyone
ai_spend:
  monthly_usd: { app: 25, all: 25, ceiling: 50 }  # app is required: with no line set, nothing is sent
security_monitor:
  public_registration: follow                     # follow (WordPress's setting) or open
```

`security_monitor.public_registration: closed` is refused from a pack (it lowers
how serious flaws that need a login are reported); choose it on Zorderz →
Security Monitor. The monitor's own components, its digest recipients and the
request time limit are set there too, never from a pack.

## Connections

`connections.yml` holds the non-secret half of a connection. Where a credential
is needed, the pack names its row on Zorderz → Credentials with a `secret://`
reference: `secret://anthropic_api_key` and `secret://zdz_core_anthropic_api_key`
name the same row. The preview says whether that row is filled; it never reads
the value and a pack never writes one. **A pack that carries a credential value
anywhere is refused whole**, and the preview says where, so it can be removed
(and the value treated as exposed).

```yaml
# connections.yml
ai:
  models: { primary: example-model-large, quick: example-model-small, fallback: example-model-small }
  prices:                                  # USD per million tokens: in, cache write 5 min, cache write 1 h, cache read, out
    example-model-large: [3.00, 3.75, 6.00, 0.30, 15.00]
  anthropic:
    inference_geo: ""                      # a region word (2 to 12 letters), or empty
    geo_price_factor: 1.0                  # 1 to 3: a region never makes a call cheaper
    api_key: "secret://anthropic_api_key"  # checked, never read
  roles:
    reason: { model: example-model-large, effort: high, cap_usd: 2 }   # cap at most 5 a call
  external_callers: [example-reporting]    # outside tools whose spending counts toward the account only
vulnerability_feed:
  key: "secret://wordfence_feed_key"
```

Prices are kept only for models a slot names, and other models' prices stay. A
role's model must be one a slot names. Which provider receives a kind of call is
chosen on the site, never in a pack; so is the Anthropic workspace ID, which
lives next to its key on Zorderz → Credentials (a pack's `workspace_id` is only
compared with it). An app of this site can never be an "outside" caller. Not
read from a pack at all: OpenAI-compatible entries (where business data would be
sent, with retention terms a person must check), a networked geocoder, and
staging hosts (`ZDZ_STAGING_HOSTS` in wp-config.php).

## A public website in the same WordPress

```yaml
# profile.yml
domains:
  public_pages: true                         # visitors may read the published pages and posts; left out or false: only the sign-in page
```

Then a visitor's browser opens the published pages, and the feeds and the
sitemap list them. The home address stays the app's sign-in page. Files, people,
and what the apps keep are not shown to visitors either way.

## Your paper and your week

```yaml
# profile.yml
identity:
  registrations: [{ label: VAT, number: "GB 000 0000 00", on_paper: true }]   # printed on estimates and invoices
locale:
  paper_size: a4                             # letter or a4; follows the country when left out
tax:                                         # none when left out: no tax line anywhere
  rates: [{ name: VAT, percent: 20, usual: true }, { name: Reduced VAT, percent: 5 }]
  prices_include: false                      # true: your prices have the tax inside; not with a connected billing system
documents:
  payment_methods: [Check, Cash, Card]       # the ways to pay named at the top of every estimate and invoice; wins over estimate.pay_names

# org.yml
work_hours:
  default:
    week: { monday: [["09:00", "14:00"], ["17:00", "20:00"]], saturday: [["10:00", "13:00"]] }   # up to two stretches; a day left out is free

# parties.yml
suppliers: [{ name: Example Supply, match: "@example.com" }]   # whose order mail becomes an order under Incoming

# mappings.yml
advertising:
  lead_sources: [Online ad]                  # the lead sources, as invoices name them, that advertising brings
  channel_sources: { Paid Search: Online ad }   # a website channel, and the lead source it is
```

A catalog item names its own tax with the fact `tax` (the name of a rate).

## Territories and the people in a pack

A pack names a person by their **initials on this site** (User Management),
never by email or user ID. Someone not on the team, the shared device, or
initials two people share is skipped and listed; nothing is guessed.

```yaml
# territories.yml
place_names:
  multi_word: ["North Example", "Example Falls"]   # never read as a name; one-word towns are refused
  ask_visible: ["Springfield"]                   # left visible by "Ask chat about this"
jurisdiction:
  code_words: ["example state"]                  # "<word> code 2024" is not an access code
  postcode: { digits: '^\d{5}$', region: 'IL' }  # the whole shape, ^ to $, in single quotes
zones:
  - id: service_area
    label: "Service area"
    kind: service                                # service | area | nogo
    visible: staff                               # staff | admin
    zips: ["62701", "62702"]
  - label: "Kept out"
    kind: nogo                                   # never given work here
    people: [SE]
    zips: ["62703"]
rules:
  stub:                                        # who sells a new estimate that has no prices yet; install: who does a won job
    - id: by_territory
      who: territory
    - fallback: true
      who: default
territories:
  - person: AE
    zips: ["62701", "62702"]

# parties.yml
people:
  - initials: AE
    name: "Alex (example)"                        # for the reader; not applied
    team_roles:
      items:
        ex-table: { sell: can, install: learning } # can | learning | cannot
      abilities:
        heavy-lifting: learning
```

Write ZIP codes in quotes so a leading zero survives. Zones replace the zone
list; each person named under `territories` gets exactly those ZIP codes, and
people not named keep theirs. **Every Territories rule a pack writes is in
shadow**, whatever the file says: the apps keep their own picks and the rules'
choices are recorded beside them until a person turns each rule live from the
go-live checklist. Team Roles marks keep each cell's note and date; cells the
pack does not name are left as they are.

Revert puts back what the pack replaced in these apps only where nothing changed
since, and says what it left alone. Territories rules come back in shadow too,
like every revert in Territories; the ones that were live before are named.

## Keys for each app

One block an app, with made-up values. Leave out what you do not need: a key that
is not there keeps its default, which is what the comment beside it says.

### The ask bar, Notes, and the chat

```yaml
# voice.yml
ask:
  dictation:                    # words a phone's dictation gets wrong here, at most 60; none by default
    - { heard: [self unit, shell unit], meant: shelf unit, before: [list, order] }
    - { heard: lamb shade, meant: lamp shade, plural: true }
    # heard: a word or phrase, or up to 8 of them. before: words that must follow it; after: words it must follow.
    # start: true = only at the start of the ask. A very common word needs after or before.
notes:                          # for reminders said in the ask bar; at most 40 of each, none by default
  crew_words: [builders, night team]         # who "everyone on the job" is: "remind the builders to ..."
  places: [the wood store, Example Mart]     # where people go that is never a job
assistant:
  name: Robin                   # what the chat calls itself; none: "the assistant"
  lines: ["Plain words, short sentences."]   # how it sounds, never facts, prices, or people
email:
  voice:                        # how your emails sound: a list of sentences, 200 to 40,000 characters in all
    - "Write to the reader by first name, the way you would speak to them at the counter."
    - "Say what happens next and when, in the first two sentences."
    - "Never promise a day we have not put on the schedule, and never use pressure to close."
```

`catalog.yml vocabulary.things` (above) also marks a question for the chat's quick
answers, and a word listed there is never taken for a slip of dictation.

### Leads

```yaml
# voice.yml
leads:
  checkin:                                   # the emails Leads drafts for a past customer; all of it or none
    about: "Example Co, shelves and tables in Springfield"   # default: your industry and town from the Business Profile
    offer: "glad to answer any question about it"
    sign_off: "Example Co"                   # the line under the sender's first name
    rules: ["Never mention a price."]        # at most 12 lines of 300 characters
    template:                                # the plain email, used when the Ai cannot write one
      subjects: ["Checking in on your {product}"]
      openers: ["{time} we did your {product}. I hope it holds up well."]
      offers: ["If anything needs a look, call me at {phone}."]
      fallback_product: "the work we did"    # what {product} says when the line cannot be read

# rules.yml
leads:                                       # what is left out keeps its default, shown here
  per_search: 50                             # leads in a full search, 1 to 200
  lookback_days: 730                         # 180, 365, 730, 1095, 1825, 3650, 5475, or "all"
  cooldown_days: 90                          # how long a customer is left alone after a search, 0 to 365
  excluded_companies: [Example Co]           # part of a company's or a person's name: never a lead; none by default
  ignored_invoice_lines: [discount, "note:"] # words of invoice lines that are no purchase; your list replaces ours
  spend_steps: [400, 300, 200, 100]          # largest first: what earns 25, 20, 15, and 10 of a lead's 100 points, less
                                             # earns 5; by default each customer is compared with the middle one of the search
  crm_territory_field: Area                  # the CRM's own field with a contact's territory; none by default
  from_catalog: true                         # the kinds of work are your catalog's
  kinds: { Lamps: [lamp, lantern] }          # and these
  general_words: [service]                   # words too general to tell a kind of work by
  season: { march: 2, november: 1 }          # 0 to 5 more points for work of that month
  area_from: territories                     # who works where: territories (the app) or own (the list below)
  areas: { "00011": AB }                     # a postal code, and somebody's initials

# mappings.yml
crm:
  lead_pipeline_words: { "lamp post": Installations }   # a lead with these words goes to that pipeline of the CRM
  lead_pipeline_other: Service               # the pipeline for the rest; the CRM's own when left out
  pipelines_not_for_leads: [survey]          # part of a pipeline's name
```

### Jobs

```yaml
# flows.yml
steps:
  order: { kinds: [supply-only] }            # the kinds of work ordered from a supplier
  invoice: { when: finished }                # finished | accepted (you send the invoice before the work)
  cut: { who: [zdz_mfg] }                    # who prepares the work in the shop: initials, or a role (everybody who has it);
                                             # the same under order (orders the materials) and office (invoice and payment)
projects:                                    # the Projects list; what is left out keeps its default
  quote_days: 60                             # an open quote moves to Older after this many quiet days
  sold_days: 60                              # sold work with no job and no visit, the same
  finished_days: 30                          # finished work stays under Finished lately this long
  finished_word: Installed                   # what finished work is called, on the cards and the "Mark installed" button
  close_reasons:                             # why a project is closed out; means: finished | cancelled | test
    - { label: "Installed, receipt", means: finished }
    - { label: The customer moved, means: cancelled }

# rules.yml
jobs:
  solo_operator: false                       # true: one person runs everything. They give jobs to themselves, set their time,
                                             # and close them with a written statement; off by default
  time_rule: ask                             # who sets the time of a job or a visit: ask (whoever does it, while nobody else has;
                                             # a time somebody else set they ask to change), own (whoever does it, always), or
                                             # office (only whoever hands it out, an administrator, or the crew lead)
  ask_finished: { on: false, minutes: 30 }   # after the camera: "Service finished?", 5 to 240 minutes on site
  rules:                                     # what is left out keeps its default, shown here
    close_days: 60                           # a finished job waits this long for its sign-off, then closes by itself
    extend_days: 60                          # what one extension adds
    soon_days: 7                             # "closes soon" from this many days before
    finish_photos: 1                         # photos a finish needs, 0 to 20; with 0 a job may be finished without one, and says so
    gps_m: 100                               # how exact the phone's position must be for "on site", in meters
    board_days: 180                          # sold work without a day waits on the board this long
    upcoming_days: 60                        # and is shown to the shop as coming up this long
    manual_form: false                       # true: jobs may also be made without an estimate
    job_amounts: false                       # true: whoever may open a job sees what its estimate's lines cost; else only who may
                                             # see that project's money
    hide_tests: false                        # true: test projects stay out of the Projects list and My next; administrators
                                             # find them under "Tests"
  repair_words: [repair, mend, leak]         # what makes a line a repair; your list replaces the built-in one
  count_words: [tile, pallet]                # what you count, so that "Total 250 tiles" is not taken for an amount and hidden
  purchase_orders:                           # how the number on an order to a supplier is written
    prefix: PO                               # letters and digits
    separator: "-"                           # "-", "_" or ""
    stock_word: STOCK                        # stands in an order for the shop's own stock
    drop_zeros: false                        # true: 001001 is written 1001
    required: { supplier-a: false }          # suppliers whose orders may go without a number; every other needs one
    supplier_invoices_shown_to: desk         # or everyone: whoever may open a job sees its supplier invoices, without the amounts
  orders:
    operators_see_costs: false               # true: the people who check and order materials see what the supplier charges
  order_checks:                              # shown on an open order, to tick or answer; never blocks it
    - { id: dimmer, forms: [supplier-a-lamps], on: [sold], words: [dimmer], say: "The estimate names a dimmer. Is it on the order?" }
    - { id: tall, on: [line], field: [high], is: over, value: 96, say: "Higher than 96. Check the measurement.", say_many: "{n} lines are higher than 96. Check them." }
  teams_see_projects: false                  # true: somebody on a team may open every Project of the team, without its amounts
  photo_notes_for: people                    # who sees a drawing shared with a Project's people: people (confirmed on it) or open (whoever may open it)
  log_repair:                                # "Log a repair" in Projects; off by default
    on: false
    products: { gate: Gate, lamp: Lamp }     # what is repaired; a key that is one of your project_types counts as that kind
    work: { cord: New cord, paint: Painted }   # what is done; without a list it is typed
  accepted_without_salesperson: { people: [], administrators: true }   # who hears of an accepted estimate nobody sold (initials)
  group_homes: true                          # a customer's estimates at one house share a card
schedule_paperwork:                          # the day of the work, written into your estimates and invoices ("Scheduled 1/6, 10 am");
  on: false                                  # suggested on the project, never booked; off by default
  words: [sched, install, appointment]       # it stands after one of these; "sched" finds "Scheduled" too
  skip: ["installation included"]            # never on a line that says this
  line: ""                                   # only on a line that says this, such as "Location"; "" for any
  not_initials: [USA, LLC]                   # capitals that are nobody's initials
  days: 60                                   # paper of the last days, 7 to 730
marketing:
  sign_homes: { days: 180, near_days: 90, near_m: 400 }   # how long after the work a home may be offered for a yard
                                             # sign (1 to 730 days); how far back, and how near a corner, work counts

# org.yml
project_types:                               # the kinds of project you do; a catalog item says its own in project_type
  - { slug: fences, label: Fences }
  - { slug: upkeep, label: Upkeep and repairs }
repair_type: upkeep                          # the one that means service and repairs; none by default

# mappings.yml
jobs:
  crm:                                       # names as they stand in your CRM account
    tag: Internal Job                        # put on the lead of work handed to somebody inside; "" for none
    outcome: ""                              # the not-won outcome it is closed with; "" takes one such as "Internal - done", else a cancelled one
    stages: { service: "To schedule" }       # kind of job: the stage its lead starts in; none by default
    follow: false                            # true: a job says which stage its lead is in, read once an hour
    moves:                                   # whose move it is in a stage: seller, worker, shop, or nobody; it stands in their
      - { stage: "Ready to cut", who: shop, says: "In the shop" }   # Present then, and says this
      - { stage: "Closed", who: nobody }
    sources: [Neighbor, Fair, Online ad]     # where customers come from, for a business whose CRM has no such list
```

An order form of `mappings.yml` `order_forms` can fill itself from the estimate: `prefill`, `takes`, `pair`, `sizes`, and
`cost`, and `from`, `words`, and `not_beside` on a field. Settings → Zorderz Jobs → Supplier order forms has a field for each,
and says what it does. `pair`, for example, names the words that make one line two units, each half as wide: a banner printed
in two halves.

```yaml
# org.yml
project_teams:                               # who works a line of work together: by initials, or by an ability of Team Roles
  - { key: shelves, label: Shelves, people: [AB, CD], can: woodwork }

# flows.yml
appointments:
  invite_by_email: true                      # false: an appointment has no box to invite people by email address
  look_words: [estimate, measure, quote]     # words in a title that mean a visit to look or to sell, not the work
```

### Abilities, vehicles, and lessons

```yaml
# org.yml
team_roles:
  abilities:                                 # beside the items of the catalog; none by default
    - { key: heavy-lifting, label: "Heavy lifting", group: site }          # work, site, or task
    - { key: fence-work, label: "Fence work", group: work, type: fences }  # work: its kind of project
    - { key: drive-van, label: "Drive the van", group: task }              # task: job_role names a step in Jobs
  driving_ability: drive-van                 # who may take a vehicle nobody marked them for: the key of an
                                             # ability above, or of one on the Team Roles page; none by default
  vehicles:                                  # at most 60; none by default
    - { key: van_1, kind: van, name: "Van 1", brand: "Example Co", assigned_to: AE }
    - { key: flat_trailer, kind: trailer, name: "Flat trailer", length_ft: 10 }   # or length_m
    # kind: truck, van, car, or trailer. A key is chosen once and never changes. in_use: false takes one off the list.

# parties.yml
people:
  - initials: AE
    team_roles:
      vehicles: { flat_trailer: can }        # can or cannot

# rules.yml
lessons:
  allowed_hosts: [videos.example.com]        # where a video page may be, besides this site and your own domains
```

### Photos

```yaml
# rules.yml
media:
  new_photo_visibility: private              # private: the taker and administrators | team: everyone signed in
  photo_check:
    clear_evidence: refuse                   # a picture that says an Ai model made it: refuse | record
    soft_signs: record                       # no place, an old date, another device: record | refuse_as_proof

# connections.yml
media_gateway:                               # 3D uploads; a person turns them on (Zorderz → 3D uploads)
  url: "https://zdz-media-gate.example.workers.dev"
  secret: "secret://media_gate_secret"
```

`catalog.yml photo_look` tells the photo reader what your trailers, signs, and
products look like: at most 12 trailers, 40 kinds, and 6 questions of 8 answers.
`example-business/catalog.yml` shows the whole block with comments. The Charts
hub's own pack needs the same block, because the hub does the reading
(`hub/README.md`). `photo_look.names` names photos that are in Media already
(at most 20,000), and stays out of the hub's pack: a press on Zorderz → Photo
reader puts them on and another takes them off. The same list can be brought
there as a CSV, without a pack.

A kind can list the sizes it comes in (`sizes`, the usual one first, at most
20; `usual_size: no` when there are too many to call one usual). `size_unit`
(in, cm, or mm), `size_range`, and `round_words` say how you measure. In
`names`, an entry can have a `size`, and `kind: off` takes off the name an
earlier list put on. `none_look`, `looks_like`, `catch_all`, and `measure` are
for the hub's half: what a photo without your products shows, kinds that are
hard to tell apart, a kind that means "anything else", and counting evenly
spaced parts to suggest a size.

### Booked visits

```yaml
# flows.yml
visits:
  kinds:
    install: { label: Install, book: Book install, person: Installer, minutes: 180 }   # default words, and 120 minutes
    visit: { label: Estimate visit, book: Book a visit, minutes: 60 }   # 15 to 720 minutes
  times: { first: "07:00", last: "18:00", step_minutes: 30 }   # default: two hours around the usual hours, every 30
  days: [monday, tuesday, wednesday, thursday, friday]         # the days offered; default: the working days
  ahead_days: 400                                              # 7 to 1095
  installer_roles: [tech]                                      # listed as installers when Team Roles has no answer
```

The usual hours and working days are `org.yml work_hours.default`.

### Estimates and the Document desk

```yaml
# rules.yml
estimates:
  tools_for: admin_tier                      # who sees the Tools tab: admin_tier | administrators
  change_notes: off                          # each save as a note on the CRM lead: off | test | on
  outside_changes: { watch: off, documents: all, notes: off }   # lines changed in the billing system itself;
                                             # documents: all | pieces (those with a piece Prep makes)
  extra_pieces: { min_inches: 1, max_inches: 240 }              # the sizes taken for an extra piece
  field_rights:                              # what a role may not do on an estimate; everything when left out
    zdz_sales: { view_pricing: true, edit_pricing: false, edit_quantity: true, edit_wording: true }
  blind_pricing: false                       # true: an account in Safe Mode sees no prices
  office_sees_open: false                    # true: the office sees everybody's open estimates
  shared_device_lookup: false                # true: the shared device's ask bar may say which estimates and invoices a customer has
  away: off                                  # on: estimates go on with the Document desk while the billing system does not answer,
                                             # and where there is none; it needs the desk to be set up
  same_customer:                             # a new estimate for somebody with one that waits for prices asks whether it is that one
    days: 180                                # how far back; 0 never asks
    many_places: [property management]       # words in the names of customers with many addresses: asked for the same address only
  returning_customer: keep                   # update: a new estimate brings the customer's record in the billing system up to date
  payment_schedule:                          # more than a deposit and the rest: two to six parts
    parts: [{ percent: 30, when: approve }, { percent: 40, when: start }, { percent: 30, when: done }]
                                             # when: approve, sign, start, together, half, done; the law's deposit limit still holds
  side_notes:                                # which side something is on, kept for the team and never told the customer
    - name: "Water connection"
      words: [connection, inlet]             # what people call the part
      on: [sink]                             # what it is on, as said before it; may be left out
      seen_from: [front, back]               # where left and right are said from, the usual place first
      opposite: { name: "Drain", words: [drain], items: [vanity] }   # goes on the other side, on lines that name one of the items
  followup:
    rhythm: { enabled: false, not_opened: 2, due: 7, rest: 14, last_check: 30, older: 90 }   # days, in rising order

# voice.yml
estimates:
  followup:                                  # the emails and texts drafted from the list of open estimates
    about: "shelves and tables in Springfield"   # default: your industry and town from the Business Profile
    sign_off: "Example Co"                   # the line under the sender's first name
    rules: ["Never mention a price."]        # at most 12
    purpose: { due: "Ask whether they have questions, once, kindly." }   # unopened, due, replied, last_check, check_in
  after_yes:                                 # what a salesperson writes to a customer who said yes: visit, order, question
    visit: { label: A visit day, subject: "Your visit, {number}", body: "Hello {first_name}, which day suits you? {sender}" }

# document-conventions.yml
estimate:
  closing_line: "Thank you for asking us"    # the $0 line an estimate ends with; none by default
  customer_link_days: 90                     # how long a customer's page of a document opens, 7 to 365
  pay_names: [Card, Bank transfer]           # the ways to pay named at the top of a printed document; none by default
  earlier_number_line: "Earlier number: {number}"   # on a desk document in the billing system; "" writes none
  client_phone_second_line: false            # a new customer's phone also on the address's second line there
  invoice_number: { template: "{YYYY}-{NNNN}", start: 1 }   # plain numbers from 1001 when left out; a number that is out never changes
  invoice_due_days: 30
  usual_terms_on: all                        # the usual terms on every estimate and invoice, or on the desk's alone
  sale_form:                                 # your own blank sale form: a PDF with boxes to type in (or choose it on Zorderz → Settings)
    blank_url: "https://forms.example.com/sale-form.pdf"
    sha256: "0000000000000000000000000000000000000000000000000000000000000000"   # of that very file; another one is not filled
    fields: { buyer_name: prepared, buyer_phone: phone, item_1: items.0.what, amount_1: items.0.price, price: contract }   # box: fact
    # older: { blank_url: ..., sha256: ... }  # the same boxes, for a buyer of 65 or older where the law gives them longer
  words: { lang: fr, estimate: Devis, invoice: Facture }   # the words on your paper; a word left out stays the app's
desk:
  pay_methods:                               # the ways a payment is recorded; default: card, check, cash, transfer
    - { key: check, label: Check, said: Check, number: true, billing: Check }
    - { key: transfer, label: Bank transfer, said: Bank transfer, number: false, billing: Bank Transfer }
  how_to_pay:                                # what an invoice says under "How to pay"; none by default, at most 6
    - { label: Card, text: "call us at {phone}" }
  default_terms: "Due upon completion"
  see_all_roles: [zdz_sales]                 # who sees every document, besides administrators and the office
  payment_schedule: off                      # the payments an estimate names, on the desk's own documents: off, test, on
  limits: { emails_hour: 15, emails_day: 60, lines: 60 }   # for each person who is not an administrator
  history_resend: off                        # on: estimates made in the billing system itself can be sent again; needs the sealed history
reference_code:
  categories: { "table": TB, "rug": RG }     # a word on a line, and what a reference says for it: "10001-TB". Without
                                             # such codes a new site writes no reference by itself

# connections.yml
documents_gateway:
  url: "https://zdz-docs-gate.example.workers.dev"
  secret: "secret://docs_gate_secret"        # references only: the values are typed on Zorderz → Credentials
  sealing_key: "secret://docs_key"

# mappings.yml
crm:                                         # a desk estimate's lead; every name exactly as your CRM shows it
  desk_leads: false                          # make one when an estimate is first emailed from the desk
  accepted_stage: "Won"                      # the stage a lead moves to when its estimate is accepted; none: nothing is moved
  number_field: "Estimate number"
  lead_stage: "New estimate"
  lead_pipelines: { example-table: "Tables" }   # by catalog item id; none: the CRM's own
```

### Prep

```yaml
# catalog.yml
prep:
  rolls:                                     # the rolls you cut from; none by default
    - { width_in: 40, color: white }         # available: false keeps one on the list that is not on hand
  kinds:                                     # the pieces you make, tried in this order; none by default
    - { key: shelf, label: Shelf, words: [shelf, side shelf], blank: { w: 40, h: 80 }, extra: 1 }
    - { key: rug, label: Rug, words: [rug, runner], needs_size: true }
    # blank: a standard size it is cut from, in inches. extra: how much larger than the measured size it is cut.
  spare_sheet: { w: 40, h: 40, label: Spare sheet }   # goes with a job for a piece nobody gave a size for
  materials:                                 # how your paperwork names the material: "white oak board" cuts the job in white
    words: [board, oak board]                # what the material is called; "material" without this
    colors:                                  # other names of a roll's color
      - { color: white, words: [ivory, off white] }
    usual_grade: standard                    # only for a material kept in more than one grade:
    grades:                                  # its words in the notes, and which roll is that color in that grade
      - { grade: outdoor, words: [outdoor grade], colors: { white: white outdoor } }   # list "white outdoor" under rolls too
  bring:                                     # what goes with ready-made pieces; none by default
    - wood glue
    - { text: dark glue, words: [walnut] }   # only when the notes say one of the words
  reader_words:                              # words that may go to the Ai as they are; names stay out
    pieces: [bracket, table leg]
    brands: [Example Woods]
    short_forms: [MDF]
    ordinary: [varnish]

# costs.yml
prep:
  roll_cost_per_ft: [{ width_in: 40, color: white, cost: 1.00 }]   # what a foot of a roll in the catalog costs you

# rules.yml
prep:
  cutting:                                   # how the shop cuts, in inches; what is left out keeps what is set
    rough_edge_in: 0                         # of a roll's width, never cut from; 0: the whole width is used
    max_sheet_in: 100                        # the longest sheet cut from a roll
    max_sheet_wide_in: 0                     # the same, for a roll of wide_roll_in or more; 0: no other length
    wide_roll_in: 0                          # 0: no roll counts as a wide one
    min_saveable_in: 12                      # a leftover is kept when both its sides are at least this
    bought_shapes: []                        # circle, half_circle: what comes ready-made where the catalog does not say
    half_blank_in: 0                         # the square two half pieces without a size are cut from; 0 asks for the size
    section_overage_grace_in: 6              # how far parts measured later may run over what was sold
    section_height_grace_in: 0               # how much taller than the longer piece a part may be before somebody is asked
    roll_tiebreaker: fewest_sheets           # which width wins when two would do: fewest_sheets | shortest_length
  jobs: { subtype: shelves, tag: Shop, cut_stage: Cut }   # which jobs are prep work: product type, CRM tag, and stage
  queue: { show: 25, scheduled_only: false }   # the list of jobs: how many (0: all), and only those with an install day
  sheets:                                    # upcoming production: one prep sheet for each kind of work, at most 30
    - key: shelves
      label: Shelves
      kinds: [shelves]                       # the kinds of project it is for, or words of the job
      lead_days: 2                           # working days before the install day
      steps: [Cut the boards, Sand the edges]
      fields: [Wood, Finish]                 # boxes for the whole job
      unit: shelf                            # a row for each piece, with these boxes
      unit_fields: [Where, Width, Depth]
      abilities: [woodwork]                  # Team Roles: who can do it and who is learning it are named on the sheet
  first_roll: { "*": 40, white: 20 }         # the roll width tried first, by color; or one number for all
  match: { on: false, decide: newer, cover: true, hide: false }   # each job against its bill; decide: newer | billing | office
  reader: { road: both, lines: strict, seconds: 52, tell_team: true }   # road: both | router | gateway;
                                             # lines: strict | coded; seconds: 20 to 170
  internal_orders:
    purposes:
      - { key: samples, label: Samples, code: SM, sizes: measured }   # its sizes are what was measured, not the pieces
      - { key: favour, label: For a customer, code: FC, customer: true }   # a customer's job: listed apart, not counted
      # counted: false lists a purpose apart from the shop's own use without calling it a customer's

# org.yml
prep:
  shop_orders:                               # orders sent from the shop; what is saved on Prep's settings page stands over it
    from_roles: [zdz_mfg]                    # who may send one; none: managers only
    to_role: zdz_operator                    # whose list it waits for; none: any manager

# connections.yml
prep:
  backup_model: example-model-small          # the gateway model that reads when the first gives nothing
```

### Commission

```yaml
# compensation.yml
ledger_words:                                # a line with one of these is money, no sale: nothing is earned on it
  pass_through: [license renewal]            # money you only pass on
  discount: [club price]                     # also: refund, card_fee, gratuity. Yours stand beside the built-in words
plans:
  - { party: { initials: AB }, base: net }   # earned on what is left after costs (net), or on what was billed (billed)
settings:
  payability:
    part_paid: all                           # a part-paid invoice earns all of it, its paid share, or none until it is paid
    in_question: wait                        # a sale whose commission is in question waits for an administrator; pay: it is paid as worked out. An item without a cost is in question: give it one, 0 for none
  splits: { pool_rate_policy: max }          # a shared sale: max, min, average, first, or own (each at their own rate)
  statement: { costs: administrators }       # who sees the costs behind a commission: administrators or everyone
  attribution:
    source: code                             # who sold it: the code on the invoice, "(AB)"; code_or_estimate: without one, the salesperson of its estimate
    codes: letters                           # 2 to 4 letters from A to Z; any: also 1 to 4 letters of any alphabet or digits that are exactly somebody's code
    reserved_tokens: [PVC, LED]              # in brackets on your invoices, but nobody's code

# rules.yml
commission:
  no_cost_lines: [Permit, Rush fee]          # names of lines that are work or a fee, cost you nothing, and are not in the catalog: no commission waits for them
  work_again: [rekey]                        # work done again that you sell: "Rekey 3 locks" counts as it is billed. Without it, such a line waits for a person
```

For code, the filter `zdz_compensation_ledger_kinds` runs after the pack's words.

### Receipts and Surveys

```yaml
# catalog.yml
receipts:
  item: ""                                   # receipts only for jobs with this catalog item; "" = any finished job
  cards:                                     # what a receipt says about a material; none by default, at most 12
    - title: "Example oak"
      match: [example oak]                   # words of an invoice line; or item: a catalog id; or always: true
      url: "https://example.com/oak"
      specifications: [{ label: Thickness, value: 10 mm }]
      documents: [{ name: Care sheet, note: Hand wash only }]
      about: "A few words about it."
      grades:                                # it comes in more than one grade: the form asks, or reads it from the job
        - id: heavy                          # its name, as in Prep
          title: "Heavy oak"                 # what the receipt calls it
          match: [heavy oak]                 # its words in a line or a note; never a number alone
          specifications: [{ label: Thickness, value: 20 mm }]   # these rows take the place of the card's
          details: [{ label: Care, value: Oil once a year }]     # printed only when the receipt names two grades
      usual_grade: ""                        # the one to state when nothing names another; "" = none is stated
                                             # the invoice, the shop, and the notes name different ones: each is printed, as "on record"
      colours: [{ id: grey, match: [grey, gray], specifications: [{ label: Finish, value: Grey oil }] }]
      usual_colour: ""
  line_words:                                # words of an invoice line, and where the work was
    - { match: [study, office], say: the study }

# rules.yml
receipts:
  list_lines: true                           # list what the invoice's lines are called
  photo_days: 180                            # photos of the last so many days can be chosen, 1 to 1100
  without_photos: false                      # true: a receipt may be made without a photo; it says so

# voice.yml
receipts:
  wording:                                   # one sentence a key, at most 400 characters; a key left out stays neutral
    headline: "{count} delivered to {address}."
    warranty: "This work is covered for one year from {date}."
    thanks: "Thank you for choosing {business}."
    closing_line: "Built to last"            # the last line of the page; none by default
    link_label: "Receipt - Link"             # what the line on the invoice is called
invoices:                                    # what a customer who paid by card reads; one left out stays neutral
  receipt_subject: "Thank you from {business}"
  receipt_text: "Thank you, {customer}."     # above the amount and the invoice's number, which are always there
  thanks_heading: "Thank you"
  thanks_text: "{business} has received your payment."
  thanks_url: ""                             # the address of a thank-you page of your own instead, https://...
surveys:
  invite:                                    # the review email; {business} and {work} are filled in
    subject: "{business}: how did we do?"
    message: "Thanks for choosing {business}. Would you take a moment to tell us how it went?"
    button_review: Leave a review
    button_rate: Rate your experience
    signoff: "Thank you, {business}"         # none unless it is set
    last_line: "Reply and we send no more."  # in small letters at the very end; none unless it is set
    subject_rate: "How was {work}?"          # an email that leads to your own rating page: its own subject,
    message_rate: "Tell us about {work}."    #   its own message,
    no_account: "You need no account there." #   and a sentence for a customer without one at the main review site

# rules.yml
surveys:
  once_per_address_days: 365                 # one review email to an address in this many days, 180 to 3650
  copies: { first: true, max_age_days: 14 }  # a batch reads the site's own copies first; none older than 1 to 30 days
  follow_up:
    wait_hours: 168                          # how long a follow-up stays open before the daily look at it
    wait_hours_not_reached: 168              # the same, for a customer still to be called again
    batch_size: 10                           # follow-ups one batch opens, 1 to 50
    lookback_days: 90                        # how far back a batch reads invoices
  work_categories:                           # the first kind an invoice names is its kind; the last is for the rest
    - "Lamp repair: lamp + repair, new cord"     # or known by words: a comma for "or", a plus sign for "and"
    - Installation
    - Other
  choice:                                    # whom a batch takes
    spread: true                             # over salespeople, towns, and kinds of work, when more are paid than fit
    large_job: 0                             # an invoice from this amount on goes before a smaller one; 0: no difference
    first: Springfield                       # a word whose customers go first; none by default
    companies: "off"                         # off; rules: left out by their name; ai: and the Ai is asked about the rest
    company_words: [llc, property management]   # these two lists replace the app's own
    household_domains: [example.com]
    about: repairs in private homes          # what the Ai is told of the business
  lead:                                      # the follow-up's lead in the CRM
    title: "Satisfaction follow-up: {kind} for {customer}[ in {town}]"   # also {date}; [ ] goes when it is not known
    tag: Survey
    pipelines: { Installation: After the job, "": Service }   # the CRM's name or number; "" is every other kind
    earlier_survey_words: [customer survey]  # what survey leads made by another program are called
    exclusion_markers: ["[Old program] Left out"]   # how its notes about somebody left out begin
  tasks: { from_call_notes: true }           # a call note that tells of a problem makes a task for the salesperson
  tell_waiting: true                         # one notice about each follow-up that waits too long
  sync_days: 60                              # follow-ups a sync asks the CRM about; 0: all of them
  rating_page:                               # your own rating page
    stars: false                             # five star buttons in the email instead of one
    stars_as: number                         # number or symbols
    fields: { stars: rating, name: name }    # what the page calls them in its address; also email, kind
```

Every sentence name a receipt has, and the `{names}` each may use, is in
`ZRCPT_Receipt_Builder::WORDING`
(`zorderz-apps/apps/receipts/includes/class-zrcpt-receipt-builder.php`).

### Doorhangers, trailers, and yard signs

```yaml
# territories.yml
canvassing:
  default_area: { city: Springfield, state: IL, county: Example County }   # default: the Business Profile's address
  places: [Northtown, Sampletown]            # towns a typed address may end with
  jurisdictions:                             # the places whose rules on signs and trailers count, by the road map's own code
    NT: Northtown                            # the name is enough; or what helps to find its rules:
    SP: { name: Springfield, code_name: Example Municipal Code, hosts: [rules.example.org], places: [Old Mill] }
  school_layer:                              # the region's own map of schools; none: the open street map
    label: Example schools
    url: "https://maps.example.com/rest/services/Schools/MapServer/0/query"
    fields: { name: SCHOOL, short_name: SHORT, kind: LEVEL }
    kinds: { "E": elementary, "M": middle, "H": high }   # also all, private, other
  rules_region_words: ["advertising vehicle"]   # what the region's own law calls a sign on a parked trailer
  rules_default_place: NT                    # whose rules hold where the road map names none; none: never offered
  address_source:                            # a regional map service; none: the open street map
    label: Example County map
    base: "https://maps.example.com/rest/services/"      # then the layer's name, then the path
    layers: { addresses: Addresses, roads: Roads }
    path: FeatureServer/0/query
    fields:
      addresses: { number: HOUSE_NO, name: STREET, zip: ZIP, segment: ROAD_ID }
      roads: { segment: ROAD_ID, full: FULLNAME, road_class: CLASS }
    road_kinds: { "1": major, "4": local, "P": private }   # freeway, highway, major, ramp, collector, local,
                                             # alley, unpaved, private, walkway, unbuilt
    busy_classes: ["1"]
  hazard_layers:                             # zones a walk's record names (a flood zone, say); none by default
    - url: "https://maps.example.com/rest/services/Zones/MapServer/0/query"
      fields: [ZONE]                         # where the zone's class stands
      rank: [Low, High]                      # from the least to the most; a class that is not listed is no zone
      label: Example County zones            # who publishes it
  hazard_names: { zone: "Flood zone", event: "flood" }   # what the screen calls a zone and one past event there
property_lots:                               # Jobs: tells the photos of two neighboring houses apart
  label: Example County lots
  url: "https://maps.example.com/rest/services/Lots/MapServer/0/query"   # https, ends in /query
  fields: { lot: LOT_ID, number: HOUSE_NO, street: STREET }

# rules.yml
canvassing:
  revisit_days: 100                          # 0 to 730
  walk_size: 50                              # houses a walk, 5 to 500
  walk_rate: 30                              # houses an hour, 5 to 300
  map_key: ["Green line = walked", "X = skipped"]   # what the marks on your paper maps mean, for the reader
  route_style: loop                          # loop | street
  school_days_off: ["07-01 to 08-20", "3rd Mon 01"]
  school_hours: { elementary: ["07:30-09:00", "14:00-16:00"] }
  worship_hours: ["Sun 08:00-13:00"]
marketing:
  sign_days: { home: 10, elsewhere: 20 }     # how long a yard sign stays, in days
  yard_signs: { apart_m: 300 }               # how far apart yard signs stand, 100 to 2000 meters
  trailer:                                   # a sign trailer's limits
    gust_mph: 30                             # not parked while gusts pass this, 1 to 100; or gust_kmh
    back_by: "18:00"                         # fetched by this hour where it may not stay the night, "12:00" to "23:00"
    apart_m: 1000                            # between two spots, 200 to 5000 meters
    weight_lb: 1000                          # for places whose rules go by weight; or weight_kg; none by default
prospecting:                                 # how door-hanger routes are ranked; none: Charts' own mix
  weights:                                   # each figure 0 (left out) to 1; "default", or a product's key in Charts
    default: { owners: 0.8, not_hung: 0.6 }  # few_customers, product_nearby, lot_size, single_family, owners, older_homes,
                                             # not_hung, close; and, where the Charts hub's region has them, hazard_zone,
                                             # past_event, in_community, near_coast, far_from_coast
  wishes: [lot_size]                         # offered on the plan's form beside the usual seven: lot_size, hazard_zone,
                                             # past_event, in_community, near_coast, far_from_coast
  wish_words:                                # what people near you call a wish, beside the plain words built in
    open_land: [the marsh, the common]       # any figure above, or over_55, new_homes, open_land, income, near_customers
  wish_labels: { hazard_zone: "Flood zone" }   # a name of your own for one of them on the page

# catalog.yml
survey_tags:                                 # what a survey drive listens for, beside "gated" and "no soliciting"; none by default
  corner_lots:                               # the tag's short name
    label: Corner lots
    product: shelf_building                  # what it points to; both can be left out
    product_label: Shelf building
    phrases: [corner lot, on the corner]     # as people say it, plurals aside
    marks: [hard_to_see]                     # rarely visible: one home seen means the neighborhood likely has them
  porches: { label: "Porches (open or closed?)", phrases: [porch], marks: [ask], choices: [open_porches, closed_porches] }   # the Review list asks which
  open_porches:   { label: Open porches,   phrases: [open porch] }
  closed_porches: { label: Closed porches, phrases: [closed porch] }   # a third mark, code: the words may hold a gate code, which is sealed
canvassing:
  service: "Shelf building"
  hanger_types: [Plain, Large print]
marketing:
  promote: ["Tables made to measure"]        # what signs and trailers' banners say; none by default
  trailers:                                  # by its key in Team Roles; without Team Roles also name, brand, length_ft
    flat_trailer: { color: "#0072B2", banner: "Tables made to measure" }
  sign_designs:                              # at most 12; none by default. owned: how many you have, when you count them
    plain: { name: Plain sign, width_in: 10, height_in: 20, promotes: "Tables made to measure" }
prospecting:
  products:                                  # what a door-hanger route is for, as people say it; none by default
    shelf_building: { label: Shelf building, words: [shelves, bookcases], charts: shelves }   # charts: its key there
```

## For apps: the consumer registry

Everything after `profile` and `org` is read through one registry,
`ZDZ_Identity_Pack::consumers()`. The platform's own settings are always in it;
a Core service or an app adds an entry on the `zdz_identity_pack_consumers`
filter (a built-in id cannot be taken):

```php
add_filter( 'zdz_identity_pack_consumers', function ( $c ) {
	$c['example-app'] = array(
		'label'    => 'Example app',
		'files'    => array( 'flows' ),                     // pack files it reads
		'paths'    => array( 'flows' => array( 'stages' ) ), // optional: the keys it reads; others are reported unused
		'preview'  => 'example_preview',   // ( $files ) => rows [file, path, from, to]; 'kind' => refused|note|unconsumed
		'apply'    => 'example_apply',     // ( $files, $slug ) => messages
		'snapshot' => 'example_snapshot',  // ( $files, $slug ) => what to keep; taken before anything is written
		'restore'  => 'example_restore',   // ( $kept ) => messages saying what could not be put back
	);
	return $c;
} );
```

`$files` is stem => parsed file. An app whose data lives in its own tables or
versioned lists keeps exactly what it needs in its snapshot and decides what
putting it back means. `ZDZ_Identity_Pack::person_id( $ref, $ids )` resolves a
pack's person reference the same way for every app.

## Format

YAML or JSON. JSON is preferred when both exist for the same file, because it
parses exactly. The YAML reader handles the subset a pack needs: nested maps by
indentation, lists, quoted strings, inline `[a, b, c]` lists and
`{ key: value, key: [a, b] }` maps (a list or a map may stand inside one),
booleans, null and comments. A value with ` #` in it goes in quotes, and so
does one with a comma inside a one-line list or map. **An item with a colon in
it** goes in quotes: `- "Sun 08:00-13:00"`. Without them it is read as a key and
its value (a web address is not). The reader does **not** handle anchors, tags, or multi-line scalars (`|` and `>`):
write a long text as a list of lines where the key takes one, or ship JSON.

## What a pack may not do

- **It may not create, rename or remove roles.** Role slugs belong to the
  platform; several are matched as literal strings by security checks, so a pack
  that could rename one could silently disable a privacy boundary. A pack may
  relabel a role and choose which apps it opens with. That is all.
- **It may not carry secrets.** `connections.yml` holds `secret://` references
  to credentials, never credential values. A pack is a file that gets emailed,
  committed and copied between machines; treat it accordingly. A pack that
  carries a value is refused whole.
- **It may not loosen a safety limit.** Where a setting has a floor (usage
  records kept at least 90 days, a call's cost cap, the shared device never
  getting a notice), a pack's value goes through the same check and is refused
  if it would cross it.
- **It may not turn a rule live.** Rules a pack brings for other apps start in
  shadow; a person turns them live.
- **It may not carry customer records or employee personal contact details.**
  Those are records, not settings. A pack describes the shape of
  a business, not its people's private information.
- **It may not apply itself.** Nothing writes without a preview, a typed
  confirmation, a snapshot, and a log entry.

## Applying one

**Zorderz → Identity Pack**. Preview shows the actual before-and-after of every
value that would change, what is refused and why, and what nothing reads.
Applying records everything it is about to write first, so **Revert** restores
exactly what was there, "not set" included. Revert is one step deep: the
snapshot of the most recent apply, used once.

Editing a field by hand afterwards overrides the pack for that field. The pack
files are never modified by the platform.

## Writing your own

Copy `example-business/`, change the values, drop it in
`wp-content/zorderz-identity/`, and preview it. Start with `profile.yml` alone;
`org.yml` is optional, and the loader is content with a pack of one file.
