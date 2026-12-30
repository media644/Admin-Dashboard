/* Makes a QR code as an SVG picture, here in the browser: nothing is sent anywhere.
   window.cdiQr("https://...") returns the SVG's code. Text up to about 850 letters. Short
   texts get medium error correction (15% of the code can be covered or dirty); long ones,
   like Stripe's payment pages, get low (7%), so the squares stay big enough for a phone's
   camera. ISO 18004. */
(function () {
  "use strict";

  // for versions 1 to 20: bytes per block, and blocks. Medium up to version 9, then low
  var MEDIUM = 9;
  var EC = [0, 10, 16, 26, 18, 24, 16, 18, 22, 22, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28];
  var BLOCKS = [0, 1, 1, 1, 2, 2, 4, 4, 4, 5, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8];

  function rawBits(v) {
    var n = (16 * v + 128) * v + 64;
    if (v >= 2) {
      var a = Math.floor(v / 7) + 2;
      n -= (25 * a - 10) * a - 55;
      if (v >= 7) n -= 36;
    }
    return n;
  }
  function dataBytes(v) { return Math.floor(rawBits(v) / 8) - EC[v] * BLOCKS[v]; }

  /* ---- Reed Solomon, over GF(256) ---- */
  function mul(x, y) {
    var z = 0;
    for (var i = 7; i >= 0; i--) { z = (z << 1) ^ ((z >>> 7) * 0x11d); z ^= ((y >>> i) & 1) * x; }
    return z;
  }
  function divisor(degree) {
    var out = [];
    for (var i = 0; i < degree - 1; i++) out.push(0);
    out.push(1);
    var root = 1;
    for (i = 0; i < degree; i++) {
      for (var j = 0; j < degree; j++) { out[j] = mul(out[j], root); if (j + 1 < degree) out[j] ^= out[j + 1]; }
      root = mul(root, 2);
    }
    return out;
  }
  function remainder(data, div) {
    var out = div.map(function () { return 0; });
    data.forEach(function (b) {
      var f = b ^ out.shift();
      out.push(0);
      div.forEach(function (d, i) { out[i] ^= mul(d, f); });
    });
    return out;
  }

  /* ---- the text as bytes, padded, with error correction, blocks interleaved ---- */
  function codewords(bytes, v) {
    var bits = [];
    var put = function (val, len) { for (var i = len - 1; i >= 0; i--) bits.push((val >>> i) & 1); };
    put(4, 4);
    put(bytes.length, v < 10 ? 8 : 16);
    bytes.forEach(function (b) { put(b, 8); });
    var room = dataBytes(v) * 8;
    put(0, Math.min(4, room - bits.length));
    put(0, (8 - bits.length % 8) % 8);
    for (var pad = 0xec; bits.length < room; pad ^= 0xec ^ 0x11) put(pad, 8);
    var data = [];
    for (var i = 0; i < bits.length; i += 8) data.push(parseInt(bits.slice(i, i + 8).join(""), 2));

    var count = BLOCKS[v], ec = EC[v], raw = Math.floor(rawBits(v) / 8);
    var shortOnes = count - raw % count, shortLen = Math.floor(raw / count);
    var div = divisor(ec), blocks = [], at = 0;
    for (i = 0; i < count; i++) {
      var d = data.slice(at, at + shortLen - ec + (i < shortOnes ? 0 : 1));
      at += d.length;
      var e = remainder(d, div);
      if (i < shortOnes) d.push(null);
      blocks.push(d.concat(e));
    }
    var out = [];
    for (i = 0; i < blocks[0].length; i++) blocks.forEach(function (b) { if (b[i] !== null) out.push(b[i]); });
    return out;
  }

  /* ---- drawing ---- */
  function draw(v, words) {
    var size = v * 4 + 17, m = [], fixed = [];
    for (var y = 0; y < size; y++) { m.push(new Array(size).fill(false)); fixed.push(new Array(size).fill(false)); }
    var set = function (x, y, dark) { m[y][x] = !!dark; fixed[y][x] = true; };
    var i, j, x;

    for (i = 0; i < size; i++) { set(6, i, i % 2 === 0); set(i, 6, i % 2 === 0); }
    [[3, 3], [size - 4, 3], [3, size - 4]].forEach(function (c) {
      for (var dy = -4; dy <= 4; dy++) for (var dx = -4; dx <= 4; dx++) {
        var far = Math.max(Math.abs(dx), Math.abs(dy)), xx = c[0] + dx, yy = c[1] + dy;
        if (xx >= 0 && xx < size && yy >= 0 && yy < size) set(xx, yy, far !== 2 && far !== 4);
      }
    });
    if (v > 1) {
      var n = Math.floor(v / 7) + 2, stepBy = Math.floor((v * 8 + n * 3 + 5) / (n * 4 - 4)) * 2, pos = [6];
      for (i = size - 7; pos.length < n; i -= stepBy) pos.splice(1, 0, i);
      pos.forEach(function (cx, a) {
        pos.forEach(function (cy, b) {
          if ((a === 0 && b === 0) || (a === 0 && b === n - 1) || (a === n - 1 && b === 0)) return;
          for (var dy = -2; dy <= 2; dy++) for (var dx = -2; dx <= 2; dx++) set(cx + dx, cy + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
        });
      });
    }
    if (v >= 7) {
      var rem = v;
      for (i = 0; i < 12; i++) rem = (rem << 1) ^ ((rem >>> 11) * 0x1f25);
      var info = (v << 12) | rem;
      for (i = 0; i < 18; i++) {
        var a = size - 11 + i % 3, b = Math.floor(i / 3);
        set(a, b, (info >>> i) & 1);
        set(b, a, (info >>> i) & 1);
      }
    }
    var format = function (mask) {
      var data = (v > MEDIUM ? 8 : 0) | mask, r = data; // level M is 00, L is 01
      for (var k = 0; k < 10; k++) r = (r << 1) ^ ((r >>> 9) * 0x537);
      var f = ((data << 10) | r) ^ 0x5412;
      var bit = function (k) { return (f >>> k) & 1; };
      for (k = 0; k <= 5; k++) set(8, k, bit(k));
      set(8, 7, bit(6)); set(8, 8, bit(7)); set(7, 8, bit(8));
      for (k = 9; k < 15; k++) set(14 - k, 8, bit(k));
      for (k = 0; k < 8; k++) set(size - 1 - k, 8, bit(k));
      for (k = 8; k < 15; k++) set(8, size - 15 + k, bit(k));
      set(8, size - 8, true);
    };
    format(0); // holds their places

    i = 0;
    for (var right = size - 1; right >= 1; right -= 2) {
      if (right === 6) right = 5;
      for (var vert = 0; vert < size; vert++) for (j = 0; j < 2; j++) {
        x = right - j;
        y = ((right + 1) & 2) === 0 ? size - 1 - vert : vert;
        if (!fixed[y][x] && i < words.length * 8) { m[y][x] = ((words[i >>> 3] >>> (7 - (i & 7))) & 1) === 1; i++; }
      }
    }

    var MASKS = [
      function (x, y) { return (x + y) % 2; }, function (x, y) { return y % 2; }, function (x) { return x % 3; }, function (x, y) { return (x + y) % 3; },
      function (x, y) { return (Math.floor(x / 3) + Math.floor(y / 2)) % 2; }, function (x, y) { return x * y % 2 + x * y % 3; },
      function (x, y) { return (x * y % 2 + x * y % 3) % 2; }, function (x, y) { return ((x + y) % 2 + x * y % 3) % 2; }
    ];
    var flip = function (k) { for (var y = 0; y < size; y++) for (var x = 0; x < size; x++) if (!fixed[y][x] && MASKS[k](x, y) === 0) m[y][x] = !m[y][x]; };
    // the easiest pattern to scan: no long runs, no big blocks, about half dark
    var score = function () {
      var bad = 0, dark = 0;
      for (var y = 0; y < size; y++) {
        var row = "", col = "";
        for (var x = 0; x < size; x++) {
          row += m[y][x] ? 1 : 0;
          col += m[x][y] ? 1 : 0;
          if (m[y][x]) dark++;
          if (x && y && m[y][x] === m[y][x - 1] && m[y][x] === m[y - 1][x] && m[y][x] === m[y - 1][x - 1]) bad += 3;
        }
        [row, col].forEach(function (line) {
          (line.match(/0{5,}|1{5,}/g) || []).forEach(function (run) { bad += run.length - 2; });
          bad += 40 * (line.match(/(?=00001011101|10111010000)/g) || []).length;
        });
      }
      return bad + 10 * Math.floor(Math.abs(dark * 20 / (size * size) - 10));
    };
    var best = 0, least = Infinity;
    for (var k = 0; k < 8; k++) {
      flip(k);
      format(k);
      var s = score();
      if (s < least) { least = s; best = k; }
      flip(k);
    }
    flip(best);
    format(best);
    return m;
  }

  window.cdiQr = function (text) {
    var bytes = Array.prototype.slice.call(new TextEncoder().encode(String(text)));
    var v = 1;
    while (v < EC.length && dataBytes(v) * 8 < 4 + (v < 10 ? 8 : 16) + bytes.length * 8) v++;
    if (v >= EC.length) return "";
    var m = draw(v, codewords(bytes, v)), path = "", side = m.length + 8;
    m.forEach(function (row, y) {
      for (var x = 0; x < row.length; x++) {
        if (!row[x]) continue;
        var from = x;
        while (row[x + 1]) x++;
        path += "M" + (from + 4) + " " + (y + 4) + "h" + (x - from + 1) + "v1H" + (from + 4) + "z";
      }
    });
    return '<svg class="qr" viewBox="0 0 ' + side + " " + side + '" shape-rendering="crispEdges" role="img" aria-label="QR code"><path fill="#fff" d="M0 0h' + side + "v" + side + 'H0z"/><path fill="#000" d="' + path + '"/></svg>';
  };
})();
