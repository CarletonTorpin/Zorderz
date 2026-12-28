/**
 * Zorderz: the rows of the Item Engine's two forms (Zorderz → Item Engine).
 *
 * A list of rows ends with an empty one, so the forms work without this script. With it, "Add another" gives one more
 * empty row, "Remove" takes one out, and the numbers a pricing method does not use stay out of the way, unless something
 * stands in them.
 */
(function () {
  'use strict';

  function each(list, fn) { Array.prototype.forEach.call(list, fn); }

  /** One more empty row at the end of a list, with a number of its own in the names of its boxes. */
  function add(list) {
    var rows = list.querySelectorAll('.zie-row'), last = rows[rows.length - 1], next = parseInt(list.getAttribute('data-zie-next'), 10) || rows.length;
    if (!last) { return; }
    var row = last.cloneNode(true);
    each(row.querySelectorAll('[name]'), function (box) {
      box.setAttribute('name', box.getAttribute('name').replace(/\[\d+\](\[\w+\])$/, '[' + next + ']$1'));
      if (box.tagName === 'SELECT') { return; }
      box.setAttribute('value', '');
      box.value = '';
    });
    // a new value is of the kind the empty row proposes; an item is picked anew
    each(row.querySelectorAll('select'), function (s) { if (/\[item_id\]$/.test(s.getAttribute('name'))) { s.value = ''; } });
    list.setAttribute('data-zie-next', String(next + 1));
    list.insertBefore(row, last.nextSibling);
    var first = row.querySelector('select,input:not([type="hidden"])');
    if (first && first.focus) { first.focus(); }
  }

  /** Take a row out. The last one is emptied instead: "Add another" copies it. */
  function remove(row) {
    var list = row.parentNode;
    if (list.querySelectorAll('.zie-row').length > 1) { list.removeChild(row); return; }
    each(row.querySelectorAll('input'), function (box) { box.value = ''; });
    each(row.querySelectorAll('select'), function (s) { if (/\[item_id\]$/.test(s.getAttribute('name'))) { s.value = ''; } });
  }

  /** Show what this pricing method uses, and whatever already holds something. */
  function forMethod(method) {
    each(document.querySelectorAll('[data-zie-for]'), function (part) {
      var full = Array.prototype.some.call(part.querySelectorAll('input:not([type="hidden"])'), function (b) { return b.value.trim() !== ''; });
      part.hidden = !full && part.getAttribute('data-zie-for').split(' ').indexOf(method) === -1;
    });
  }

  function init() {
    each(document.querySelectorAll('[data-zie-add],[data-zie-remove]'), function (b) { b.hidden = false; });
    document.addEventListener('click', function (e) {
      var b = e.target.closest ? e.target.closest('[data-zie-add],[data-zie-remove]') : null;
      if (!b) { return; }
      e.preventDefault();
      if (b.hasAttribute('data-zie-add')) { add(b.closest('.zie-rows')); } else { remove(b.closest('.zie-row')); }
    });
    var method = document.getElementById('zie-method');
    if (method) {
      method.addEventListener('change', function () { forMethod(method.value); });
      forMethod(method.value);
    }
  }

  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
