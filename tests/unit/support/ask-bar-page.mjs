/*
 * The home screen's ask bar over a list of asks, with the rules the server hands the page (AskBarDictationTest.php).
 *
 *   node tests/unit/support/ask-bar-page.mjs <path to a JSON file: {phrases, apps, asks}>
 *
 * The bar is the shipped one, out of the theme's app.js (tests/js/support/page.mjs). Prints one JSON object: for each ask,
 * the words the bar read, the rows it listed, what Enter opened and with what, and what the chat would be asked.
 */
import fs from 'node:fs';
import { askBar, lift, read, run } from '../../js/support/page.mjs';

const input = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const src = read('zorderz/assets/js/app.js');
const words = run(src, ['zdzAskRe', 'zdzAskRepair', 'zdzAskSaid'], { zdzData: { askPhrases: input.phrases } }, 'var _zdzAskReCache = {};');
// the launcher lists an app with a name, an icon and a colour; the chat is not one of its tiles
const apps = input.apps.map((id) => ({ id, nm: id, icon: 'box', cc: '#0072B2', springboard: id === 'sales-analytics' ? false : undefined }));
const bar = askBar({ apps, askPhrases: input.phrases });
const out = {};
for (const q of input.asks) {
  const rows = bar.type(q);
  const first = bar.needles[0] ?? null, chat = bar.chat();
  const inline = bar.ctx.__zdzPendingInline || null;
  const { opened } = bar.enter();
  const o = opened[0] || null;
  out[q] = {
    read: words.zdzAskRepair(q),
    said: words.zdzAskSaid(q),
    listed: first,
    rows,
    app: o && o[0] !== 'inline' ? o[0] : null,
    options: o && o[0] !== 'inline' ? o[1] : null,
    inline: inline ? { verb: inline.verb, query: inline.query, raw: inline.rawQuery } : null,
    chat,
  };
}
process.stdout.write(JSON.stringify(out));
