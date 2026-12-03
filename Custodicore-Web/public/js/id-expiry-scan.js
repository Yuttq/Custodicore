/*
 * ID expiry scanning (panel revision).
 *
 * Two free ways for the Record Officer to read the "valid until" date off a
 * visitor's ID picture, both in the officer's browser (Tesseract.js; the
 * picture never leaves the computer). Nothing is saved by a scan: the date
 * is put in the expiry box and the officer checks it before saving.
 *
 *   "Scan ID"           — reads the whole ID. The picture is enlarged and
 *                         cleaned up first, then the text is read with each
 *                         line's position, so the date next to or below the
 *                         "Expiration / Valid until" label is taken (not just
 *                         any date). Passports are read from the machine-
 *                         readable lines, checked with their check digit.
 *                         Sideways photos are retried rotated.
 *   "Select date on ID" — the officer drags a box around the printed date;
 *                         only that part is read. Works on any ID layout.
 *
 * Markup: [data-id-scan] / [data-id-select] buttons with data-src (the ID
 * picture URL), inside a [data-id-scan-box] container that also holds
 * [data-id-expiry-date], [data-id-no-expiry] and [data-id-scan-status].
 *
 * The date finders (findExpiryDate, findExpiryInLines, mrzExpiry, datesIn)
 * do not touch the page, so they are tested on their own:
 *   node --test tests/js/*.test.mjs
 */
(function (root) {
  'use strict';

  var TESSERACT_URL = 'https://cdn.jsdelivr.net/npm/tesseract.js@5.1.1/dist/tesseract.min.js';

  var MONTHS = {
    JAN: 1, JANUARY: 1, FEB: 2, FEBRUARY: 2, MAR: 3, MARCH: 3, APR: 4, APRIL: 4, MAY: 5,
    JUN: 6, JUNE: 6, JUL: 7, JULY: 7, AUG: 8, AUGUST: 8, SEP: 9, SEPT: 9, SEPTEMBER: 9,
    OCT: 10, OCTOBER: 10, NOV: 11, NOVEMBER: 11, DEC: 12, DECEMBER: 12
  };

  // Labels printed next to the expiry on Philippine IDs (LTO license,
  // passport, PRC, UMID, postal ID ...).
  var EXPIRY_LABEL = /(EXPIR\w*|VALID\s*(UNTIL|UNTL|THRU|THROUGH|TO)|DATE\s*OF\s*EXP\w*|EXP\.?\s*DATE|\bEXP\b)/;
  // Labels of the other dates on an ID, never the expiry.
  var OTHER_LABEL = /(BIRTH|\bDOB\b|ISSU|REGISTRATION|APPLICATION)/;

  function pad(n) { return (n < 10 ? '0' : '') + n; }

  function makeDate(y, m, d) {
    if (y < 100) y += 2000;
    if (m < 1 || m > 12 || d < 1 || d > 31) return null;
    var date = new Date(Date.UTC(y, m - 1, d));
    if (date.getUTCMonth() !== m - 1) return null; // e.g. Feb 30
    return y + '-' + pad(m) + '-' + pad(d);
  }

  // Common OCR slips inside numbers: O→0, I/L→1, S→5, B→8.
  function cleanDigits(s) {
    return s.replace(/(?<=\d)[O]|[O](?=\d)/g, '0').replace(/(?<=\d)[IL]|[IL](?=\d)/g, '1')
      .replace(/(?<=\d)S(?=\d)/g, '5').replace(/(?<=\d)B(?=\d)/g, '8');
  }

  /** Every date written in a piece of text, in reading order, as YYYY-MM-DD. */
  function datesIn(line) {
    var found = [];
    var s = cleanDigits(String(line).toUpperCase());
    var m;

    // 2028/03/04, 2028-03-04, 2028.03.04 (LTO license prints year first)
    var ymd = /\b(\d{4})\s*[\/\-.]\s*(\d{1,2})\s*[\/\-.]\s*(\d{1,2})\b/g;
    while ((m = ymd.exec(s))) push(m.index, makeDate(+m[1], +m[2], +m[3]));

    // 03/04/2028 → March 4 (month first, the common Philippine order);
    // 25/03/2028 can only be day first.
    var mdy = /\b(\d{1,2})\s*[\/\-.]\s*(\d{1,2})\s*[\/\-.]\s*(\d{4})\b/g;
    while ((m = mdy.exec(s))) {
      var a = +m[1], b = +m[2];
      push(m.index, a > 12 ? makeDate(+m[3], b, a) : makeDate(+m[3], a, b));
    }

    // 04 MAR 2028, 4 March 2028
    var dmonY = /\b(\d{1,2})\s*([A-Z]{3,9})\.?\s*,?\s*(\d{4})\b/g;
    while ((m = dmonY.exec(s))) if (MONTHS[m[2]]) push(m.index, makeDate(+m[3], MONTHS[m[2]], +m[1]));

    // MAR 04 2028, March 4, 2028
    var monDY = /\b([A-Z]{3,9})\.?\s*(\d{1,2})\s*,?\s*(\d{4})\b/g;
    while ((m = monDY.exec(s))) if (MONTHS[m[1]]) push(m.index, makeDate(+m[3], MONTHS[m[1]], +m[2]));

    function push(at, date) { if (date) found.push({ at: at, date: date }); }

    var seen = [];
    return found.sort(function (x, y) { return x.at - y.at; })
      .map(function (f) { return f.date; })
      .filter(function (d) { if (seen.indexOf(d) !== -1) return false; seen.push(d); return true; });
  }

  // ------------------------------------------------------------ passport MRZ

  /** ICAO 9303 check digit: weights 7, 3, 1; '<' = 0, A = 10 ... Z = 35. */
  function mrzCheckDigit(s) {
    var weights = [7, 3, 1];
    var total = 0;
    for (var i = 0; i < s.length; i++) {
      var c = s.charAt(i);
      var v = c === '<' ? 0 : /\d/.test(c) ? +c : c.charCodeAt(0) - 55;
      total += v * weights[i % 3];
    }
    return total % 10;
  }

  /**
   * Passport machine-readable zone (line 2): number(9) check nationality(3)
   * birth(6) check sex expiry(6) check. The expiry is only trusted when its
   * check digit matches, so a misread digit is never filled in.
   */
  function mrzExpiry(text) {
    var lines = String(text).toUpperCase().replace(/[ \t]/g, '').replace(/[«‹]/g, '<').split(/\r?\n/);
    for (var i = 0; i < lines.length; i++) {
      var m = /[A-Z0-9<]{9}[0-9<][A-Z<]{3}(\d{6})[0-9<]([MFX<])(\d{6})(\d)/.exec(lines[i]);
      if (!m) continue;
      if (mrzCheckDigit(m[3]) !== +m[4]) continue;
      var e = m[3];
      var date = makeDate(2000 + +e.slice(0, 2), +e.slice(2, 4), +e.slice(4, 6));
      if (date) return date;
    }
    return null;
  }

  // ------------------------------------------------------- date from text only

  /**
   * The ID's expiry date found in plain OCR text, or null.
   * Returns { date: 'YYYY-MM-DD', how: 'label' | 'mrz' | 'latest' }.
   *   label  — a date printed next to an expiry label ("Expiration Date")
   *   mrz    — read from a passport's machine-readable lines
   *   latest — no label found: the only date later than today (birth and
   *            issue dates are in the past); a weaker guess
   */
  function findExpiryDate(text, today) {
    if (!text) return null;
    today = today || new Date().toISOString().slice(0, 10);
    var lines = String(text).split(/\r?\n/).map(function (l) { return l.trim(); }).filter(Boolean);

    for (var i = 0; i < lines.length; i++) {
      var upper = lines[i].toUpperCase();
      var label = EXPIRY_LABEL.exec(upper);
      if (!label) continue;
      // The date after the label on the same line, else on the next line.
      var after = datesIn(upper.slice(label.index));
      if (after.length) return { date: after[0], how: 'label' };
      if (lines[i + 1] && !OTHER_LABEL.test(lines[i + 1].toUpperCase())) {
        var next = datesIn(lines[i + 1]);
        if (next.length) return { date: next[0], how: 'label' };
      }
    }

    var mrz = mrzExpiry(String(text));
    if (mrz) return { date: mrz, how: 'mrz' };

    var future = [];
    var afterOtherLabel = false; // "Date Issued" on one line, its date on the next
    lines.forEach(function (l) {
      var dates = datesIn(l);
      if (OTHER_LABEL.test(l.toUpperCase())) {
        afterOtherLabel = dates.length === 0;
        return;
      }
      var skip = afterOtherLabel;
      afterOtherLabel = false;
      if (skip) return;
      dates.forEach(function (d) { if (d > today && future.indexOf(d) === -1) future.push(d); });
    });
    return future.length === 1 ? { date: future[0], how: 'latest' } : null;
  }

  // ------------------------------------------------ date using line positions

  /**
   * The expiry date using where each line sits on the ID, or null.
   *   lines: [{ text, bbox: { x0, y0, x1, y1 } }]  (Tesseract's result.data.lines)
   * ID cards print a label with its value either on the same line, below it
   * or to its right. Plain text loses that layout (columns get mixed up), so
   * this looks for a date close to the label instead.
   */
  function findExpiryInLines(lines) {
    if (!lines || !lines.length) return null;
    lines = lines
      .map(function (l) { return { text: String(l.text || '').trim(), box: l.bbox }; })
      .filter(function (l) { return l.text && l.box; });

    for (var i = 0; i < lines.length; i++) {
      var line = lines[i];
      var upper = line.text.toUpperCase();
      var label = EXPIRY_LABEL.exec(upper);
      if (!label) continue;

      // 1. Same line, after the label.
      var after = datesIn(upper.slice(label.index));
      if (after.length) return { date: after[0], how: 'label' };

      var box = line.box;
      var height = Math.max(8, box.y1 - box.y0);
      var mid = (box.y0 + box.y1) / 2;

      // Where on the line the label starts (lines can hold several labels,
      // e.g. "License No.  Expiration Date  Agency Code").
      var share = upper.length ? label.index / upper.length : 0;
      var labelLeft = box.x0 + (box.x1 - box.x0) * share;
      var labelRight = labelLeft + (box.x1 - box.x0) * (label[0].length / Math.max(1, upper.length));

      var below = [];
      var right = [];
      lines.forEach(function (o) {
        if (o === line || OTHER_LABEL.test(o.text.toUpperCase())) return;
        var b = o.box;
        var gapBelow = b.y0 - box.y1;
        var overlapsColumn = b.x1 >= labelLeft - height && b.x0 <= labelRight + height * 4;
        if (gapBelow > -height / 2 && gapBelow < height * 2.5 && overlapsColumn) below.push(o);
        var oMid = (b.y0 + b.y1) / 2;
        if (Math.abs(oMid - mid) < height * 0.6 && b.x0 >= box.x1 - height) right.push(o);
      });

      // 2. The line just below, in the label's column (a date on that line
      //    closest to the label's left edge, if the line holds several).
      below.sort(function (a, b) { return a.box.y0 - b.box.y0; });
      for (var k = 0; k < below.length; k++) {
        var picked = closestDateTo(below[k], labelLeft);
        if (picked) return { date: picked, how: 'label' };
      }

      // 3. A separate line to the right on the same row.
      right.sort(function (a, b) { return a.box.x0 - b.box.x0; });
      for (var r = 0; r < right.length; r++) {
        var d = datesIn(right[r].text);
        if (d.length) return { date: d[0], how: 'label' };
      }
    }
    return null;
  }

  /** The date in a line that sits closest to a given x (for multi-column rows). */
  function closestDateTo(line, x) {
    var text = cleanDigits(line.text.toUpperCase());
    var dates = datesIn(text);
    if (dates.length <= 1) return dates[0] || null;
    var width = line.box.x1 - line.box.x0;
    var best = null;
    var bestGap = Infinity;
    dates.forEach(function (d) {
      // Where the date starts in the text, as a share of the line's width.
      var p = d.split('-');
      var guesses = [p[0], +p[1] + '', p[1]];
      var at = -1;
      for (var g = 0; g < guesses.length && at === -1; g++) at = text.indexOf(guesses[g]);
      var dx = line.box.x0 + width * (at < 0 ? 0 : at / Math.max(1, text.length));
      var gap = Math.abs(dx - x);
      if (gap < bestGap) { bestGap = gap; best = d; }
    });
    return best;
  }

  /** Best answer from one Tesseract result: positions first, then plain text. */
  function findInResult(data, today) {
    var byPosition = findExpiryInLines(data.lines || []);
    if (byPosition) return byPosition;
    return findExpiryDate(data.text || '', today);
  }

  // ======================================================================
  // Does the ID match what the visitor gave? (name, birthday, ID number)
  // ======================================================================

  /** Upper case, no accents, letters and digits only, single spaces. */
  function plain(s) {
    return String(s || '').toUpperCase()
      .normalize('NFD').replace(/[̀-ͯ]/g, '')
      .replace(/[^A-Z0-9]+/g, ' ').trim();
  }

  /** For comparing numbers that OCR may misread: O→0, I/L→1, S→5, B→8, no separators. */
  function looseCode(s) {
    return plain(s).replace(/ /g, '').replace(/O/g, '0').replace(/[IL]/g, '1').replace(/S/g, '5').replace(/B/g, '8');
  }

  /** Whether a name (one or more words) appears in the text, with or without its spaces ("DELA CRUZ" / "DELACRUZ"). */
  function hasName(text, name) {
    var n = plain(name);
    if (!n) return null;
    var t = ' ' + plain(text) + ' ';
    return t.indexOf(' ' + n + ' ') !== -1 || t.replace(/ /g, '').indexOf(n.replace(/ /g, '')) !== -1;
  }

  /** Passport birth date (YYMMDD) from the machine-readable line, only when its check digit matches. */
  function mrzBirth(text) {
    var lines = String(text).toUpperCase().replace(/[ \t]/g, '').replace(/[«‹]/g, '<').split(/\r?\n/);
    for (var i = 0; i < lines.length; i++) {
      var m = /[A-Z0-9<]{9}[0-9<][A-Z<]{3}(\d{6})(\d)[MFX<]\d{6}\d/.exec(lines[i]);
      if (m && mrzCheckDigit(m[1]) === +m[2]) return m[1];
    }
    return null;
  }

  /** The same day written the other way round (03/04 vs 04/03), for IDs printed day first. */
  function swapped(iso) {
    var p = iso.split('-');
    return +p[2] <= 12 ? p[0] + '-' + p[2] + '-' + p[1] : null;
  }

  /**
   * Compares what OCR read off the ID with what the visitor gave.
   *   expected: { first, middle, last, full, birth: 'YYYY-MM-DD', idNumber }
   * Returns [{ key: 'name'|'birth'|'number', status: 'ok'|'partial'|'missing', text }].
   * Only advisory: OCR misreads, so "not found" means "check by eye".
   */
  function checkIdentity(text, expected) {
    expected = expected || {};
    text = String(text || '');
    var results = [];

    // Name: last and first name (the middle name is a bonus); older
    // records with only a full name: how many of its words are on the ID.
    var last = hasName(text, expected.last);
    var first = hasName(text, expected.first);
    if (last !== null && first !== null) {
      var middle = expected.middle ? hasName(text, expected.middle) : null;
      results.push(last && first
        ? { key: 'name', status: 'ok', text: 'Name matches' + (middle === false ? ' (middle name not found)' : '') + '.' }
        : last || first
          ? { key: 'name', status: 'partial', text: 'Only the ' + (last ? 'last' : 'first') + ' name was found on the ID. Compare the name by eye.' }
          : { key: 'name', status: 'missing', text: 'The visitor\'s name was not found on the ID. Compare the name by eye.' });
    } else if (expected.full) {
      var words = plain(expected.full).split(' ').filter(function (w) { return w.length > 1; });
      var found = words.filter(function (w) { return hasName(text, w); });
      results.push(found.length === words.length && words.length
        ? { key: 'name', status: 'ok', text: 'Name matches.' }
        : { key: 'name', status: found.length ? 'partial' : 'missing',
            text: found.length ? 'Only part of the name was found on the ID. Compare the name by eye.' : 'The visitor\'s name was not found on the ID. Compare the name by eye.' });
    }

    // Birthday: any date on the ID (either day order), or the passport's checked MRZ birth date.
    if (expected.birth) {
      var dates = [];
      text.split(/\r?\n/).forEach(function (l) { dates = dates.concat(datesIn(l)); });
      var mrz = mrzBirth(text);
      var b = expected.birth;
      var ok = dates.indexOf(b) !== -1 || (swapped(b) && dates.indexOf(swapped(b)) !== -1)
        || (mrz && mrz === b.slice(2, 4) + b.slice(5, 7) + b.slice(8, 10));
      results.push(ok
        ? { key: 'birth', status: 'ok', text: 'Birthday matches (' + niceDate(b) + ').' }
        : { key: 'birth', status: 'missing', text: 'The birthday the visitor gave (' + niceDate(b) + ') was not found on the ID. Compare it by eye.' });
    }

    // ID number, ignoring spaces, dashes and common OCR slips.
    var number = looseCode(expected.idNumber);
    if (number.length >= 4 && number !== 'PEND1NG') {
      results.push(looseCode(text).indexOf(number) !== -1
        ? { key: 'number', status: 'ok', text: 'ID number matches.' }
        : { key: 'number', status: 'missing', text: 'The ID number the visitor gave (' + expected.idNumber + ') was not found on the ID. Compare it by eye.' });
    }

    return results;
  }

  // ======================================================================
  // Page: loading the picture, cleaning it up, running Tesseract
  // ======================================================================

  var tesseract = null;
  function loadTesseract() {
    if (root.Tesseract) return Promise.resolve(root.Tesseract);
    if (!tesseract) {
      tesseract = new Promise(function (resolve, reject) {
        var s = document.createElement('script');
        s.src = TESSERACT_URL;
        s.onload = function () { resolve(root.Tesseract); };
        s.onerror = function () { tesseract = null; reject(new Error('load')); };
        document.head.appendChild(s);
      });
    }
    return tesseract;
  }

  var worker = null;
  function getWorker() {
    if (!worker) {
      worker = loadTesseract()
        .then(function (T) { return T.createWorker('eng'); })
        .catch(function (e) { worker = null; throw e && e.message === 'load' ? e : new Error('load'); });
    }
    return worker;
  }

  /** Read a canvas. psm: 11 = scattered text (ID cards), 3 = auto, 7 = one line. */
  function read(canvas, psm, whitelist) {
    return getWorker().then(function (w) {
      return w.setParameters({
        tessedit_pageseg_mode: String(psm),
        tessedit_char_whitelist: whitelist || '',
        user_defined_dpi: '300',
        preserve_interword_spaces: '1'
      }).then(function () { return w.recognize(canvas); });
    }).then(function (result) { return result.data; });
  }

  function fetchPicture(src) {
    return fetch(src, { credentials: 'same-origin' })
      .then(function (r) {
        if (!r.ok) throw new Error('file');
        return r.blob();
      })
      .then(function (blob) {
        if (!/^image\//.test(blob.type)) throw new Error('pdf');
        return createImageBitmap(blob);
      });
  }

  /**
   * Draw the picture (or a part of it) on a canvas, turned by `turn` degrees,
   * enlarged to about `width` pixels wide, in grey with the contrast
   * stretched. Small, faint print on phone photos is what OCR misses most.
   */
  function prepare(source, turn, width, crop) {
    var sx = crop ? crop.x : 0;
    var sy = crop ? crop.y : 0;
    var sw = crop ? crop.w : source.width;
    var sh = crop ? crop.h : source.height;
    var sideways = turn === 90 || turn === 270;
    var scale = Math.min(4, Math.max(1, width / (sideways ? sh : sw)));

    var canvas = document.createElement('canvas');
    canvas.width = Math.round((sideways ? sh : sw) * scale);
    canvas.height = Math.round((sideways ? sw : sh) * scale);
    var ctx = canvas.getContext('2d', { willReadFrequently: true });
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.imageSmoothingQuality = 'high';
    ctx.translate(canvas.width / 2, canvas.height / 2);
    ctx.rotate(turn * Math.PI / 180);
    ctx.drawImage(source, sx, sy, sw, sh, -sw * scale / 2, -sh * scale / 2, sw * scale, sh * scale);
    ctx.setTransform(1, 0, 0, 1, 0, 0);

    // Grey + contrast stretch (darkest 2% → black, lightest 2% → white).
    var img = ctx.getImageData(0, 0, canvas.width, canvas.height);
    var px = img.data;
    var hist = new Array(256).fill(0);
    var n = px.length / 4;
    for (var i = 0; i < px.length; i += 4) {
      var g = Math.round(0.299 * px[i] + 0.587 * px[i + 1] + 0.114 * px[i + 2]);
      px[i] = g;
      hist[g]++;
    }
    var lo = 0, hi = 255, seen = 0;
    for (; lo < 255; lo++) { seen += hist[lo]; if (seen > n * 0.02) break; }
    seen = 0;
    for (; hi > 0; hi--) { seen += hist[hi]; if (seen > n * 0.02) break; }
    var range = Math.max(1, hi - lo);
    for (var j = 0; j < px.length; j += 4) {
      var v = Math.max(0, Math.min(255, Math.round((px[j] - lo) * 255 / range)));
      px[j] = px[j + 1] = px[j + 2] = v;
    }
    ctx.putImageData(img, 0, 0);
    return canvas;
  }

  function niceDate(iso) {
    var p = iso.split('-');
    var names = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    return names[+p[1] - 1] + ' ' + +p[2] + ', ' + p[0];
  }

  function boxParts(button) {
    var box = button.closest('[data-id-scan-box]');
    var status = box.querySelector('[data-id-scan-status]');
    return {
      box: box,
      dateInput: box.querySelector('[data-id-expiry-date]'),
      noExpiry: box.querySelector('[data-id-no-expiry]'),
      say: function (text, tone) {
        if (!status) return;
        status.textContent = text;
        status.className = 'id-scan-status' + (tone ? ' is-' + tone : '');
      }
    };
  }

  /** What the visitor gave (data-expect on the Scan ID button, JSON), or null. */
  function expectedOf(button) {
    try { return button.dataset.expect ? JSON.parse(button.dataset.expect) : null; } catch (e) { return null; }
  }

  /** The "matches what the visitor gave" list under the scan message (null clears it). */
  function showChecks(parts, results) {
    var list = parts.box.querySelector('[data-id-scan-checks]');
    if (!results || !results.length) {
      if (list) list.remove();
      return;
    }
    if (!list) {
      list = document.createElement('ul');
      list.className = 'id-scan-checks';
      list.setAttribute('data-id-scan-checks', '');
      list.setAttribute('aria-live', 'polite');
      var status = parts.box.querySelector('[data-id-scan-status]');
      if (status && status.parentNode) status.parentNode.insertBefore(list, status.nextSibling);
      else parts.box.appendChild(list);
    }
    list.innerHTML = '';
    var marks = { ok: '✓', partial: '⚠', missing: '✗' };
    results.forEach(function (r) {
      var li = document.createElement('li');
      li.className = 'is-' + r.status;
      li.textContent = marks[r.status] + ' ' + r.text;
      list.appendChild(li);
    });
  }

  function fill(parts, date) {
    if (parts.noExpiry) parts.noExpiry.checked = false;
    parts.dateInput.disabled = false;
    parts.dateInput.value = date;
    parts.dateInput.dispatchEvent(new Event('change', { bubbles: true }));
    parts.dateInput.focus();
  }

  function failMessage(e) {
    if (e && e.message === 'pdf') return 'This ID was uploaded as a PDF, which cannot be scanned. Type the date from the ID.';
    if (e && e.message === 'load') return 'The scanner could not load (no internet?). Type the date from the ID.';
    return "Couldn't scan this ID. Type the date from the ID.";
  }

  // -------------------------------------------------------------- Scan ID

  // Straight first; then other reading modes and sideways photos.
  var PASSES = [
    { turn: 0, psm: 11 },
    { turn: 0, psm: 3 },
    { turn: 90, psm: 11 },
    { turn: 270, psm: 11 },
    { turn: 180, psm: 11 }
  ];

  function scan(button) {
    var parts = boxParts(button);
    button.disabled = true;
    parts.say('Reading the ID… (the first scan takes a little longer)');
    showChecks(parts, null);
    var texts = []; // everything read, for the name / birthday / ID number checks

    fetchPicture(button.dataset.src)
      .then(function (picture) {
        var i = 0;
        function next() {
          if (i >= PASSES.length) return null;
          var pass = PASSES[i++];
          if (i > 1) parts.say('Still reading… (try ' + i + ' of ' + PASSES.length + ')');
          return read(prepare(picture, pass.turn, 2000), pass.psm)
            .then(function (data) {
              texts.push(data.text || '');
              return findInResult(data) || next();
            });
        }
        return next();
      })
      .then(function (found) {
        showChecks(parts, checkIdentity(texts.join('\n'), expectedOf(button)));
        if (!found) {
          parts.say("Couldn't find the expiry date. Use \"Select date on ID\", type it, or tick \"No expiry date\".", 'warn');
          return;
        }
        fill(parts, found.date);
        parts.say((found.how === 'latest' ? 'Possible expiry (no "expiry" label found): ' : 'Scanned: expires ')
          + niceDate(found.date) + '. Check it against the ID before saving.', found.how === 'latest' ? 'warn' : 'ok');
      })
      .catch(function (e) { parts.say(failMessage(e), 'warn'); })
      .then(function () { button.disabled = false; });
  }

  // ------------------------------------------------- Select date on the ID

  var DATE_CHARS = '0123456789/-., ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

  function selectOnId(button) {
    var parts = boxParts(button);
    button.disabled = true;
    parts.say('Opening the ID picture…');

    fetchPicture(button.dataset.src)
      .then(function (picture) {
        parts.say('Drag a box around the expiry date on the ID.');
        openPicker(picture, parts);
      })
      .catch(function (e) { parts.say(failMessage(e), 'warn'); })
      .then(function () { button.disabled = false; });
  }

  function openPicker(picture, parts) {
    var turn = 0;
    var view; // the picture as shown (full size, turned)
    var start = null;
    var sel = null;
    var opener = document.activeElement;

    var overlay = document.createElement('div');
    overlay.className = 'id-pick-overlay';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', 'Select the expiry date on the ID');
    overlay.innerHTML =
      '<div class="id-pick-panel">' +
      '  <div class="id-pick-head"><strong>Drag a box around the expiry date</strong>' +
      '    <span class="id-pick-hint">Include only the date (and its label if it is right next to it).</span></div>' +
      '  <div class="id-pick-stage"><canvas class="id-pick-canvas"></canvas><div class="id-pick-box" hidden></div></div>' +
      '  <div class="id-pick-msg" aria-live="polite"></div>' +
      '  <div class="id-pick-actions">' +
      '    <button type="button" class="btn btn-outline-neutral" data-pick-turn>Rotate</button>' +
      '    <span style="flex:1"></span>' +
      '    <button type="button" class="btn btn-outline-neutral" data-pick-cancel>Cancel</button>' +
      '    <button type="button" class="btn btn-blue" data-pick-read disabled>Read selection</button>' +
      '  </div>' +
      '</div>';
    document.body.appendChild(overlay);

    var canvas = overlay.querySelector('.id-pick-canvas');
    var boxEl = overlay.querySelector('.id-pick-box');
    var msg = overlay.querySelector('.id-pick-msg');
    var readBtn = overlay.querySelector('[data-pick-read]');

    function draw() {
      var sideways = turn === 90 || turn === 270;
      view = document.createElement('canvas');
      view.width = sideways ? picture.height : picture.width;
      view.height = sideways ? picture.width : picture.height;
      var c = view.getContext('2d');
      c.translate(view.width / 2, view.height / 2);
      c.rotate(turn * Math.PI / 180);
      c.drawImage(picture, -picture.width / 2, -picture.height / 2);
      canvas.width = view.width;
      canvas.height = view.height;
      canvas.getContext('2d').drawImage(view, 0, 0);
      sel = null;
      boxEl.hidden = true;
      readBtn.disabled = true;
    }

    function point(e) {
      var r = canvas.getBoundingClientRect();
      return {
        x: Math.max(0, Math.min(r.width, e.clientX - r.left)),
        y: Math.max(0, Math.min(r.height, e.clientY - r.top)),
        scale: canvas.width / r.width
      };
    }

    function show(a, b) {
      var left = Math.min(a.x, b.x), top = Math.min(a.y, b.y);
      var w = Math.abs(a.x - b.x), h = Math.abs(a.y - b.y);
      boxEl.hidden = false;
      boxEl.style.left = (canvas.offsetLeft + left) + 'px';
      boxEl.style.top = (canvas.offsetTop + top) + 'px';
      boxEl.style.width = w + 'px';
      boxEl.style.height = h + 'px';
      return { x: left * a.scale, y: top * a.scale, w: w * a.scale, h: h * a.scale };
    }

    canvas.addEventListener('pointerdown', function (e) {
      e.preventDefault();
      canvas.setPointerCapture(e.pointerId);
      start = point(e);
      sel = null;
      readBtn.disabled = true;
    });
    canvas.addEventListener('pointermove', function (e) {
      if (start) sel = show(start, point(e));
    });
    canvas.addEventListener('pointerup', function (e) {
      if (!start) return;
      sel = show(start, point(e));
      start = null;
      var ok = sel.w > 12 && sel.h > 6;
      readBtn.disabled = !ok;
      msg.textContent = ok ? 'Press "Read selection".' : 'Drag a bigger box around the date.';
    });

    function close() {
      document.removeEventListener('keydown', onKey);
      overlay.remove();
      if (opener && opener.focus) opener.focus();
    }
    function onKey(e) { if (e.key === 'Escape') close(); }
    document.addEventListener('keydown', onKey);

    overlay.querySelector('[data-pick-cancel]').addEventListener('click', function () {
      parts.say('Selection cancelled.');
      close();
    });
    overlay.querySelector('[data-pick-turn]').addEventListener('click', function () {
      turn = (turn + 90) % 360;
      draw();
      msg.textContent = '';
    });
    overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });

    readBtn.addEventListener('click', function () {
      if (!sel) return;
      readBtn.disabled = true;
      msg.textContent = 'Reading the selected part…';
      var crop = { x: sel.x, y: sel.y, w: sel.w, h: sel.h };
      var oneLine = crop.w / crop.h > 3;
      read(prepare(view, 0, 1400, crop), oneLine ? 7 : 6, DATE_CHARS)
        .then(function (data) {
          var dates = datesIn(data.text || '');
          if (!dates.length) {
            msg.textContent = "Couldn't read a date in the box. Try a tighter box around the date, or Rotate if the ID is sideways.";
            readBtn.disabled = false;
            return;
          }
          // If the box caught two dates, the later one is the expiry.
          var date = dates.slice().sort().pop();
          fill(parts, date);
          parts.say('Read from your selection: expires ' + niceDate(date) + '. Check it against the ID before saving.', 'ok');
          close();
        })
        .catch(function (e) {
          msg.textContent = failMessage(e);
          readBtn.disabled = false;
        });
    });

    draw();
    readBtn.focus();
  }

  if (typeof document !== 'undefined') {
    document.addEventListener('click', function (e) {
      var scanBtn = e.target.closest && e.target.closest('[data-id-scan]');
      if (scanBtn) { e.preventDefault(); scan(scanBtn); return; }
      var selectBtn = e.target.closest && e.target.closest('[data-id-select]');
      if (selectBtn) { e.preventDefault(); selectOnId(selectBtn); }
    });
  }

  var api = {
    findExpiryDate: findExpiryDate,
    findExpiryInLines: findExpiryInLines,
    findInResult: findInResult,
    mrzExpiry: mrzExpiry,
    mrzCheckDigit: mrzCheckDigit,
    checkIdentity: checkIdentity,
    datesIn: datesIn
  };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  root.IdExpiryScan = api;
})(typeof window !== 'undefined' ? window : globalThis);
