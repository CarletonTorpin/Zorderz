# Zorderz: Knowledge

The business's documents in one place, bundled as an app module of the Zorderz distribution (loaded by
`zorderz-apps.php`). Upload, scan, paste, or email a document in: the Ai gives it a title, a category, and a summary, and
its whole text becomes searchable, here and in the chat.

A new site has no documents, no categories, and no product words. The business's name, trade, and sign-in page come from
the theme; its categories and words come from its Identity Pack.

## License

GPL-2.0-or-later.

## What it does

- **Upload, scan, or paste** documents (PDF, DOC/DOCX, MD, TXT, pictures, and transcripts and captions: SRT, VTT, ITT, and
  others), up to 50 MB each (`ZKV_MAX_UPLOAD_BYTES`; the server's own limits apply too). The scanner works in the browser
  and lays the pages out on the paper of the business's country.
- **Reading by the Ai**, in the background: a short title, a category, a summary, facts, names, and tags. The whole text is
  kept too, in pieces, so a search finds a price, a dimension, or a part number the summary leaves out. Where the server
  cannot read a PDF's text, an administrator's browser does it.
- **Who sees a document**: all employees, administrators only, or a private transcript, which opens only for its uploader
  and the people who speak in it, and for no administrator as such. Whoever speaks in one may share it, whole or as chosen
  lines, for reading only, with an end date, and stop it again.
- **Price sources**: an administrator marks a document, and the chat takes prices from it first. The pieces that hold the
  most amounts are found whatever the size of the amounts and however the business writes them. Where the business has a
  category for prices, only documents filed there can be marked.
- **Email-in (optional)**: staff forward mail to a mailbox the administrator sets (Microsoft 365), and it is filed. This
  site only ever calls out: there is no webhook, route, or `nopriv` AJAX.

## The mailbox reader's rules

- `Mail.Read` is enough. Which emails are new, the site knows by itself (`ZKV_Mailbox::letters()`). Whether somebody has
  opened one counts only for what came before that list began, or while an administrator had Email-in switched off for a
  day or longer. A reader that cannot look (Microsoft, or background jobs that stand still) was not switched off.
- An email is remembered as soon as the ingester is done with it, before it is marked or moved. Marking and moving, where
  the Azure app may, is tidiness: nothing may depend on it.
- An email that cannot be had whole just now holds up nobody. It is tried again for a day, and at least five times; one
  over which the server stops, three times. Then the settings page says so. What came of it at one look is not fetched
  again at the next.
- Whoever of the team sends an email is answered, and hears what of it is not filed or was not read (`$notes` in
  `ZKV_Email_Ingest::ingest()`). A stranger is never answered, no program is, and neither is one of the site's own
  answers that comes back. A new subject of ours belongs into `subjects()`.
- Whom to tell stands in one option, which a look and the indexing jobs write from different requests: read it through
  `queue()`, just before it is written.
- What a file is, its ending says (`mime_of()`). Only what cannot run in a browser is shown there
  (`zkv_safe_disposition()`).
- An answer to a direct message is never a document (`is_answer()`), also while Messages is off.
- Nothing old is filed without an administrator's word (`count_older()`).
- Each document says which letter made it, and as which of its files (its column `letter`, `made_before()`): so a letter
  that is begun a second time finds what is its own. Never by the sender, the subject, and the minute: two letters can
  share those.
- The last check never says nothing, and begins with "ERROR" when a look read nothing it should have read, also when
  Microsoft gives the list and not the letters. Messages goes
  by it (`ZIM_Email_Reply::mailbox_is_read()`). Whoever else reads this mailbox asks `letter_begin()` first: "unread" does
  not mean new.
- A look is done with Microsoft 55 seconds after its request began, because many servers end one after sixty. Filter:
  `zkv_mail_look_seconds`.

## How the files are guarded

The signed-in `/vault/{slug}` route guards every file: it asks for a sign-in, the app, and the right to open that document
before it sends a byte. The folder also carries a deny-all `.htaccess` (Apache) and `web.config` (IIS). A server that reads
neither (nginx) is covered by the route and by the files' names, which are 32 random characters (`ZKV_File_Names`); the
readable name lives only in `original_name`. `zkv_vault_protection_report()` warns administrators when a rule that should
be there is missing. `ZKV_PRIVATE_DIR` in `wp-config.php` can place the folder elsewhere.

Files that still have their original name are renamed where they are, a few at a time; each change is written down first,
so nothing loses its file.

**Private documents** (`ZKV_Private`) are never sent to an Ai service, and their files are stored encrypted (libsodium
secretstream) with no plain copy. The data key is wrapped by keys derived from the site's secret keys in `wp-config.php`
(or `ZKV_PRIVATE_KEK`); administrators can show, and must write down, the recovery code that unlocks it after those keys
change.

**Outside links** (`ZKV_Ext_Links`, `/vault/l/<token>`) open one document for a set number of days without signing in.
Only the token's hash is stored, and every request checks the link, its end, and its maker's right to share again.

## The business's own words

From its Identity Pack (`ZKV_Pack`), each optional:

```yaml
# knowledge.yml
documents:
  categories:                                   # where documents are filed; the Ai picks one of them
    - { label: "Price lists", holds: "What our suppliers charge" }
    - { label: "Handbooks",   holds: "How we do things" }
  price_categories: [ price-lists ]             # a price source must be filed in one of these
  price_words:      [ tariff ]                  # words for a price, besides price, cost, quote, rate, and fee
  product_words:    [ example lamp ]            # product names: they find a product's pages in a price source
```

A category the site has already stays as it is. One that leaves the pack goes only while no document is filed there.

## What it uses of the theme

- **`ZDZ_Plugin_API`**: registration, and `user_can_access_app()`.
- **`ZDZ_Business_Profile`**: the name and trade in the questions to the Ai (`zkv_business_descriptor()`), dates, colors,
  and the country's paper.
- **`ZDZ_LLM_Road`, `ZDZ_Core_Settings`, `ZDZ_Model_Registry`** (slot `knowledge`): the Ai, its key, and its model.
- **`ZDZ_User_Roles`, `ZDZ_Share_Link`, `ZDZ_Login_Next`**: administrators and the shared device, rate limits, and coming
  back to a document after signing in.

## Filters

| Filter | Purpose | Default |
|---|---|---|
| `zkv_pricing_keywords` | Words that say a question is about a price | price, cost, quote, and the like, and the pack's |
| `zkv_product_keywords` | The business's product names | the pack's |
| `zkv_pricing_category_slugs` | Categories a price source must be filed in, where the site has them | the pack's, else `pricing-documents` |
| `zkv_ext_link_days` | How long an outside link may last | 14 or 30 |
| `zkv_login_url` | The address people sign in on | `wp_login_url()`, which the theme points at the business's sign-in page |
| `zkv_pdftotext_paths` | Where the server keeps `pdftotext` | the usual places |

Another app asks for a document through `zdz_vault_find_for_user`, `zdz_vault_file_for_user`, `zdz_vault_file_bytes`, and
`zdz_vault_outside_link` (`ZKV_Files`).

## REST API

All routes live under the theme's `ZDZ_REST_NS` (`zorderz/v1`), for signed-in people who hold the app. Without the theme
none is registered.

| Route | Method | Purpose |
|---|---|---|
| `/{ZDZ_REST_NS}/vault/search?q=` | GET | Documents whose summary or text matches |
| `/{ZDZ_REST_NS}/vault/context?q=` | GET | The matches as text for the chat |
| `/{ZDZ_REST_NS}/vault/preview/{id}` | GET | A small card of one document |
| `/{ZDZ_REST_NS}/vault/pricing` | GET | The price sources |
| `/{ZDZ_REST_NS}/vault/deep-search?q=` | GET | The matching pieces of text |

## Data

Tables (made on activation, `wp_` prefix): `zkv_documents`, `zkv_index`, `zkv_chunks`, `zkv_categories`,
`zkv_doc_parties`, `zkv_doc_shares`, `zkv_transcript_lines`, `zkv_ext_links`, `zkv_access_log`.

## Registration

Registers with the theme through the `zdz_register_apps` filter on `after_setup_theme` and declines cleanly when the theme
is absent. Activation and deactivation run through the bundle manifest (`zkv_activate` / `zkv_deactivate`).
