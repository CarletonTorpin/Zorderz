/*
 * How the chat page reads a backslash before a mark, run by ChatAggLaneTest.php in Node:
 * node -e "<this file>" <path to chat-kit.js> <an answer, base64>. Prints one JSON object.
 */
var K = require(process.argv[1]);
var answer = Buffer.from(process.argv[2], 'base64').toString('utf8');
var blocks = K.parseBlocks(answer);
var table = blocks.filter(function (b) { return b.t === 'table'; })[0] || { rows: [[]], align: [] };
console.log(JSON.stringify({
  title: blocks[0] && blocks[0].t === 'p' ? blocks[0].lines[0] : blocks[0],
  cell: table.rows[0][0],
  align: table.align,
  rows: table.rows.length,
  copied: K.plainText(answer),
  plain: K.plainText('1\\.5 \\* 2 \\[x\\]'),
  path: K.parseInline('C:\\Users\\alex'),
  code: K.parseInline('`\\d+\\.\\d+`'),
  codeCopied: K.plainText('Use `\\d+\\.\\d+` or\n```\na\\*b\n```\nthen 1\\.5'),
  last: K.parseInline('end\\'),
  bold: K.parseInline('**bold**')
}));
