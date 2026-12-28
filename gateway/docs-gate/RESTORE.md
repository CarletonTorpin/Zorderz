# Putting the document database back to an earlier time

D1 keeps its own history ("Time Travel"), so the database behind the documents gateway can be put back to how it was at an
earlier moment. **Read this page to the end first. A restore can make the billing system get documents twice.**

A restore puts everything back, including who has been handed over to the billing system. Every estimate, invoice and payment
that reached it after that moment says "waiting" again, and the catch-up would make each of them a second time.

**The rule: never restore while the catch-up is on, and never turn it on again until step 7 is finished.**

This page is about the desk's own database (binding `DB`, `zdz-docs` in the commands). The history of the billing system has a
database of its own (binding `HISTORY`) and none of this care: see the end of the page. Putting one of the two back never touches
the other, and neither has to follow the other.

## Is a restore what you need?

- **The gateway misbehaves after an update.** Put the Worker back, not the database: Cloudflare dashboard, the Worker,
  Deployments, the version before, Rollback (or `npx wrangler rollback` in `gateway/docs-gate`). No data moves.
- **One document is wrong.** Void it and make it again, or edit it. Every version ever saved is still in the bucket.
- **Rows were lost or damaged.** Then a restore is the way. It is the last resort: whatever was made or changed after that
  moment, and was never handed over, is gone from the list and has to be made again.

You need the command-line tool Wrangler, signed in to the Cloudflare account, and `jq`. In the commands below the database is
called `zdz-docs`; use your own name. Try the whole page once on a test database before the day you need it.

## The steps

1. **Turn the catch-up off** on the desk's Admin page, look that it says off, and wait 15 minutes, so that nothing is on its way.

   **Then stop the gateway**: on the Worker, Settings, Variables and Secrets, delete `GATE_SECRET` (keep its value). Off stops the
   catch-up's runs, not people: sending one document by hand would still work, and so would a customer's press on Approve in the
   minutes between step 2 and step 5, which would then be lost. Without the secret every request is refused, so nothing can move.
   The desk and the customers' pages say that they cannot be shown just now.

2. **Keep the rows that must not go back in time**: every document that is in the billing system or may be, with all its
   payments. That is every row that is not `waiting`, and every waiting one that was ever tried (`fb_tries` over 0, or
   `fb_checked` 1), because its answer may have been lost. Each command prints statements that put the rows back:

   ```sh
   npx wrangler d1 execute zdz-docs --remote --json --command "$(cat pays.sql)" | jq -r '.[0].results[].put_back' >  put-back.sql
   npx wrangler d1 execute zdz-docs --remote --json --command "$(cat docs.sql)" | jq -r '.[0].results[].put_back' >> put-back.sql
   ```

   `pays.sql` (the payments come first: a payment is only sent once its document says it has arrived):

   ```sql
   SELECT 'INSERT OR REPLACE INTO pays ('
     || 'id, doc_id, amount_cents, paid_on, method, sealed, created_by, created_at, void, fb_state, fb_id, '
     || 'fb_note, fb_at, fb_tries, fb_checked'
     || ') VALUES ('
     || quote(id) || ', ' || quote(doc_id) || ', ' || quote(amount_cents) || ', ' || quote(paid_on)
     || ', ' || quote(method) || ', ' || quote(sealed) || ', ' || quote(created_by) || ', ' || quote(created_at)
     || ', ' || quote(void) || ', ' || quote(CASE fb_state WHEN 'sending' THEN 'check' ELSE fb_state END)
     || ', ' || quote(fb_id) || ', ' || quote(fb_note) || ', ' || quote(fb_at) || ', ' || quote(fb_tries)
     || ', ' || CASE fb_state WHEN 'sending' THEN 1 ELSE fb_checked END
     || ');' AS put_back
   FROM pays WHERE doc_id IN (SELECT id FROM docs WHERE (fb_state <> 'waiting' OR fb_tries > 0 OR fb_checked = 1)) ORDER BY created_at, id;
   ```

   `docs.sql`:

   ```sql
   SELECT 'INSERT OR REPLACE INTO docs ('
     || 'id, kind, number, version, status, from_doc, from_fb, total_cents, paid_cents, label, created_by, '
     || 'created_at, updated_by, updated_at, emailed_at, emailed_count, fb_state, fb_id, fb_number, fb_client_id, '
     || 'fb_note, fb_at, fb_tries, body_key, fb_checked, view_hash, view_sealed, view_at, opened_first, '
     || 'opened_last, opened_count, viewed_first, viewed_last, viewed_count, engaged_first, engaged_last, '
     || 'engaged_count, approved_at, approved_version, fb_accept, fb_accept_at'
     || ') VALUES ('
     || quote(id) || ', ' || quote(kind) || ', ' || quote(number) || ', ' || quote(version) || ', ' || quote(status)
     || ', ' || quote(from_doc) || ', ' || quote(from_fb) || ', ' || quote(total_cents)
     || ', ' || quote(paid_cents) || ', ' || quote(label) || ', ' || quote(created_by)
     || ', ' || quote(created_at) || ', ' || quote(updated_by) || ', ' || quote(updated_at)
     || ', ' || quote(emailed_at) || ', ' || quote(emailed_count)
     || ', ' || quote(CASE fb_state WHEN 'sending' THEN 'check' ELSE fb_state END) || ', ' || quote(fb_id)
     || ', ' || quote(fb_number) || ', ' || quote(fb_client_id) || ', ' || quote(fb_note) || ', ' || quote(fb_at)
     || ', ' || quote(fb_tries) || ', ' || quote(body_key)
     || ', ' || CASE fb_state WHEN 'sending' THEN 1 ELSE fb_checked END || ', ' || quote(view_hash)
     || ', ' || quote(view_sealed) || ', ' || quote(view_at) || ', ' || quote(opened_first)
     || ', ' || quote(opened_last) || ', ' || quote(opened_count) || ', ' || quote(viewed_first)
     || ', ' || quote(viewed_last) || ', ' || quote(viewed_count) || ', ' || quote(engaged_first)
     || ', ' || quote(engaged_last) || ', ' || quote(engaged_count) || ', ' || quote(approved_at)
     || ', ' || quote(approved_version) || ', ' || quote(fb_accept) || ', ' || quote(fb_accept_at)
     || ');' AS put_back
   FROM docs WHERE (fb_state <> 'waiting' OR fb_tries > 0 OR fb_checked = 1) ORDER BY created_at, id;
   ```

3. **Write down three answers** (`check.sql`, one statement at a time):

   ```sql
   SELECT 'doc' AS what, fb_state, COUNT(*) AS n FROM docs WHERE (fb_state <> 'waiting' OR fb_tries > 0 OR fb_checked = 1) GROUP BY fb_state UNION ALL SELECT 'pay', fb_state, COUNT(*) FROM pays WHERE doc_id IN (SELECT id FROM docs WHERE (fb_state <> 'waiting' OR fb_tries > 0 OR fb_checked = 1)) GROUP BY fb_state;
   SELECT number, version, total_cents, emailed_at FROM docs WHERE fb_state = 'waiting' AND status <> 'void' ORDER BY created_at;
   SELECT p.id, d.number, p.amount_cents FROM pays p JOIN docs d ON d.id = p.doc_id WHERE p.fb_state = 'waiting' AND p.void = 0 ORDER BY p.created_at;
   ```

   `put-back.sql` must have as many lines as the first answer counts, documents and payments together. If you restore *because*
   some of these rows are wrong, take those lines out and settle them one by one. Keep the file private: it holds sealed
   customer details and page links. Delete it when all is well.

4. **Restore**, and keep the bookmark it prints: restoring to that bookmark undoes the restore.

   ```sh
   npx wrangler d1 time-travel restore zdz-docs --timestamp=2026-01-15T17:00:00Z
   ```

5. **Put the rows back**, with the gateway still stopped:

   ```sh
   npx wrangler d1 execute zdz-docs --remote --file=put-back.sql
   ```

   A row that is there is replaced, one made since is there again, and running the file twice does no harm. A row that said
   `sending` comes back as `check`: a person looks at it, and the catch-up never sends it by itself. The documents' own files
   are in the bucket, which a restore does not touch, so every row finds its file again.

   If it answers that a table or a column does not exist, that moment is from before the gateway, or an update of it, had made
   one. Set `GATE_SECRET` again, open the desk once (the first request adds what is missing), delete the secret again, and run
   the file again.

6. **Check in the database, before anything is turned on:**

   - The first answer again: the same numbers, with any `sending` now counted under `check`.
   - The second and third again: every number in them was there before the restore. Search the billing system for each of them
     (the catch-up writes the temporary number on every document it makes, until it has finished with it): nothing may be
     found. If one is there after all, mark it by hand, its payments first:

     ```sql
     UPDATE pays SET fb_state = 'done', fb_id = '<the payment id there>', fb_note = NULL, fb_at = '2026-01-15T18:00:00Z' WHERE id = '<p_...>' AND fb_state = 'waiting';
     UPDATE docs SET fb_state = 'done', fb_id = '<its id there>', fb_number = '<its number there>', fb_note = NULL, fb_at = '2026-01-15T18:00:00Z' WHERE number = '<its temporary number>' AND fb_state = 'waiting';
     ```

   - What the second and third answers had before and lack now was made after that moment and never handed over. Write it down:
     it is gone, and has to be made again.

7. **Start the gateway again** by setting `GATE_SECRET` to the same value, with the catch-up still off. On the desk, open one
   document of the list: it says it is in the billing system, with its payments under it. Make again what was gone, and send those
   customers the new links. A link that was turned off after that moment works again: turn it off again.

   Then, and only then, turn the catch-up on.

`node gateway/docs-gate/test-restore.mjs` runs exactly the statements on this page against a stand-in for D1, and shows what the
restore alone would do.

## The history's database

The database behind `HISTORY` holds copies only. Nothing in it is ever sent to the billing system, so it can be put back to an
earlier time, or replaced by a new, empty one, without any of the steps above, while the desk goes on working:

```sh
npx wrangler d1 time-travel restore zdz-history --timestamp=2026-01-15T17:00:00Z
```

The website notices within a day that the store is not the one it was, and sends again what is missing. If that happens twice in
one day it pauses the history and tells an administrator: something else than a restore is then going on. Turning the history off,
on the desk's Admin page, is always the first thing to try; it deletes nothing.

Do not delete this database "to start again" while the website's own copies are in doubt: it may then be the only copy there is.
