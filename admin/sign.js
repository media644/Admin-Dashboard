/* A box to sign in: draw with a finger, pen or mouse, or add a photo of a signature on
   paper, whose background is taken away. Used on the order page and in the dashboard's
   Settings (admin/sign.js is the same file).

     var pad = SignPad(element, { change: function () {} });
     pad.get()     {image: a small PNG as a data address, way: "draw" or "upload"}, or null
     pad.clear()   starts over
     pad.keep()    what is in the box now, to put back later with pad.back(kept) */
(function () {
  "use strict";

  var OUT_W = 900, OUT_H = 300; // the size it's saved in
  var count = 0;

  function make(tag, cls, text) {
    var el = document.createElement(tag);
    if (cls) el.className = cls;
    if (text) el.textContent = text;
    return el;
  }
  function button(cls, text) { var b = make("button", cls, text); b.type = "button"; return b; }
  function canvas(w, h) { var c = make("canvas"); c.width = Math.max(1, Math.round(w)); c.height = Math.max(1, Math.round(h)); return c; }

  /* ---------- drawing ---------- */
  // one stroke is a list of [x, y, width]; the line is thinner where the hand is fast
  function paint(ctx, strokes) {
    ctx.fillStyle = ctx.strokeStyle = "#000";
    ctx.lineCap = ctx.lineJoin = "round";
    strokes.forEach(function (s) {
      if (s.length === 1) {
        ctx.beginPath();
        ctx.arc(s[0][0], s[0][1], s[0][2] * 0.8, 0, 7);
        ctx.fill();
        return;
      }
      var from = s[0];
      for (var i = 1; i < s.length; i++) {
        var p = s[i - 1], q = s[i];
        var to = i === s.length - 1 ? q : [(p[0] + q[0]) / 2, (p[1] + q[1]) / 2];
        ctx.lineWidth = (p[2] + q[2]) / 2;
        ctx.beginPath();
        ctx.moveTo(from[0], from[1]);
        ctx.quadraticCurveTo(p[0], p[1], to[0], to[1]);
        ctx.stroke();
        from = to;
      }
    });
  }

  function edges(strokes) {
    var b = [Infinity, Infinity, -Infinity, -Infinity], long = 0;
    strokes.forEach(function (s) {
      s.forEach(function (p, i) {
        b = [Math.min(b[0], p[0] - p[2]), Math.min(b[1], p[1] - p[2]), Math.max(b[2], p[0] + p[2]), Math.max(b[3], p[1] + p[2])];
        if (i) long += Math.hypot(p[0] - s[i - 1][0], p[1] - s[i - 1][1]);
      });
    });
    return { x: b[0], y: b[1], w: b[2] - b[0], h: b[3] - b[1], long: long };
  }

  function drawn(strokes) {
    var e = edges(strokes);
    if (e.long < 40) return ""; // a dot or a slip of the finger isn't a signature
    var scale = Math.min(3, OUT_W / e.w, OUT_H / e.h);
    var c = canvas(e.w * scale + 8, e.h * scale + 8), ctx = c.getContext("2d");
    ctx.setTransform(scale, 0, 0, scale, 4 - e.x * scale, 4 - e.y * scale);
    paint(ctx, strokes);
    return c.toDataURL("image/png");
  }

  /* ---------- a photo of a signature ---------- */
  // Keeps what is clearly darker than the paper around it, so shadows and grey paper don't
  // matter, then drops specks, and anything too thick to be a pen: a table, a thumb.
  function fromPhoto(img) {
    var big = Math.max(img.naturalWidth, img.naturalHeight), k = Math.min(1, 1100 / big);
    var w = Math.max(1, Math.round(img.naturalWidth * k)), h = Math.max(1, Math.round(img.naturalHeight * k)), n = w * h;
    var c = canvas(w, h), ctx = c.getContext("2d", { willReadFrequently: true });
    ctx.fillStyle = "#fff";
    ctx.fillRect(0, 0, w, h);
    ctx.drawImage(img, 0, 0, w, h);
    var px = ctx.getImageData(0, 0, w, h).data, i, x, y;

    // sums of a square around any point, in one step
    var sums = function (value) {
      var s = new Float64Array((w + 1) * (h + 1));
      for (y = 0; y < h; y++) for (x = 0, i = 0; x < w; x++) { i += value(y * w + x); s[(y + 1) * (w + 1) + x + 1] = s[y * (w + 1) + x + 1] + i; }
      return function (cx, cy, r) {
        var x0 = Math.max(0, cx - r), y0 = Math.max(0, cy - r), x1 = Math.min(w, cx + r + 1), y1 = Math.min(h, cy + r + 1);
        return (s[y1 * (w + 1) + x1] - s[y0 * (w + 1) + x1] - s[y1 * (w + 1) + x0] + s[y0 * (w + 1) + x0]) / ((x1 - x0) * (y1 - y0));
      };
    };
    var light = new Float32Array(n);
    for (i = 0; i < n; i++) light[i] = 0.3 * px[i * 4] + 0.59 * px[i * 4 + 1] + 0.11 * px[i * 4 + 2];
    var around = sums(function (p) { return light[p]; });
    var r = Math.round(Math.max(w, h) / 16), ink = new Uint8Array(n);
    for (y = 0; y < h; y++) for (x = 0; x < w; x++) {
      var paper = around(x, y, r), low = 8 + 0.1 * paper, high = 14 + 0.3 * paper;
      ink[y * w + x] = Math.max(0, Math.min(255, 255 * (paper - light[y * w + x] - low) / (high - low)));
    }

    // connected pieces
    var solid = sums(function (p) { return ink[p] > 60 ? 1 : 0; }), thick = Math.max(4, Math.round(Math.max(w, h) * 0.018));
    var piece = new Int32Array(n), pieces = [null], stack = [];
    for (var start = 0; start < n; start++) {
      if (ink[start] <= 60 || piece[start]) continue;
      var me = { size: 0, edge: 0, thick: false }, id = pieces.push(me) - 1;
      piece[start] = id;
      stack.push(start);
      while (stack.length) {
        var at = stack.pop();
        x = at % w; y = (at - x) / w;
        me.size++;
        if (!x || !y || x === w - 1 || y === h - 1) me.edge++;
        if (!me.thick && solid(x, y, thick) > 0.97) me.thick = true;
        for (var dy = -1; dy <= 1; dy++) for (var dx = -1; dx <= 1; dx++) {
          var nx = x + dx, ny = y + dy, to = ny * w + nx;
          if (nx < 0 || ny < 0 || nx >= w || ny >= h || piece[to] || ink[to] <= 60) continue;
          piece[to] = id;
          stack.push(to);
        }
      }
    }
    var kept = pieces.map(function (p) { return !!p && !p.thick && p.edge < 0.12 * Math.max(w, h); }), total = 0;
    pieces.forEach(function (p, id) { if (kept[id]) total += p.size; });
    pieces.forEach(function (p, id) { if (kept[id] && p.size < Math.max(8, total * 0.0005)) kept[id] = false; });

    var x0 = w, y0 = h, x1 = -1, y1 = -1, strong = [];
    total = 0;
    for (i = 0; i < n; i++) {
      if (!kept[piece[i]]) { // the soft edge of a line that stays, stays
        var near = false;
        if (ink[i] && !piece[i]) { x = i % w; near = kept[piece[i - 1]] && x > 0 || kept[piece[i + 1]] && x < w - 1 || kept[piece[i - w]] || kept[piece[i + w]]; }
        if (!near) ink[i] = 0;
        continue;
      }
      x = i % w; y = (i - x) / w;
      x0 = Math.min(x0, x); x1 = Math.max(x1, x); y0 = Math.min(y0, y); y1 = Math.max(y1, y);
      total++;
      if (total % 7 === 0) strong.push(ink[i]);
    }
    var bw = x1 - x0 + 1, bh = y1 - y0 + 1;
    if (total < 80 || Math.max(bw, bh) < 40 || total > 0.5 * bw * bh && bw * bh > 5000) return "";
    strong.sort(function (a, b) { return a - b; });
    var boost = 255 / Math.max(90, strong[Math.floor(strong.length * 0.6)] || 255); // pale pencil becomes readable

    var out = ctx.createImageData(w, h);
    for (i = 0; i < n; i++) out.data[i * 4 + 3] = Math.min(255, ink[i] * boost);
    ctx.putImageData(out, 0, 0);
    var scale = Math.min(1, OUT_W / bw, OUT_H / bh), cut = canvas(bw * scale + 8, bh * scale + 8), pen = cut.getContext("2d");
    pen.imageSmoothingQuality = "high";
    pen.drawImage(c, x0, y0, bw, bh, 4, 4, bw * scale, bh * scale);
    return cut.toDataURL("image/png");
  }

  /* ---------- the box ---------- */
  window.SignPad = function (box, o) {
    o = o || {};
    var id = "sign" + (++count), way = "draw", strokes = [], live = null, photo = "";
    var changed = function () { if (o.change) o.change(); };

    var tabs = make("div", "sign-ways"), views = {}, buttons = {};
    tabs.setAttribute("role", "group");
    tabs.setAttribute("aria-label", "How to sign");
    [["draw", "Draw it"], ["upload", "Upload a photo"]].forEach(function (t) {
      var b = buttons[t[0]] = button("sign-way", t[1]);
      b.addEventListener("click", function () { show(t[0]); });
      tabs.appendChild(b);
    });

    // draw
    var draw = views.draw = make("div", "sign-view");
    var sheet = make("div", "sign-sheet"), cv = make("canvas", "sign-canvas"), hint = make("span", "sign-hint", "Sign here with your finger or mouse");
    cv.setAttribute("role", "img");
    cv.setAttribute("aria-label", "Your signature. Draw it here, or choose Upload a photo.");
    sheet.appendChild(cv);
    sheet.appendChild(hint);
    var tools = make("div", "sign-tools"), undo = button("sign-tool", "Undo"), wipe = button("sign-tool", "Clear");
    tools.appendChild(undo);
    tools.appendChild(wipe);
    draw.appendChild(sheet);
    draw.appendChild(tools);

    // upload
    var up = views.upload = make("div", "sign-view");
    var drop = make("label", "sign-drop"), file = make("input", "sign-file"), seen = make("img", "sign-photo"), say = make("p", "sign-error");
    file.type = "file";
    file.accept = "image/*";
    file.id = id + "-file";
    drop.htmlFor = file.id;
    var dropText = make("span", "sign-drop-text");
    dropText.appendChild(make("strong", "", "Take or choose a photo"));
    dropText.appendChild(make("span", "", "Sign with a dark pen on white paper. We remove the background."));
    seen.alt = "Your signature from the photo";
    seen.hidden = true;
    say.setAttribute("role", "alert");
    say.hidden = true;
    drop.appendChild(file);
    drop.appendChild(seen);
    drop.appendChild(dropText);
    var upTools = make("div", "sign-tools"), away = button("sign-tool", "Remove");
    upTools.appendChild(away);
    up.appendChild(drop);
    up.appendChild(say);
    up.appendChild(upTools);

    box.textContent = "";
    [tabs, draw, up].forEach(function (el) { box.appendChild(el); });

    function show(to) {
      way = to;
      Object.keys(views).forEach(function (k) {
        views[k].hidden = k !== to;
        buttons[k].setAttribute("aria-pressed", String(k === to));
      });
      if (to === "draw") redraw();
      state();
      changed();
    }
    function state() {
      hint.hidden = strokes.length > 0;
      undo.disabled = wipe.disabled = !strokes.length;
      seen.hidden = !photo;
      dropText.hidden = !!photo;
      away.disabled = !photo;
      drop.classList.toggle("has-photo", !!photo);
    }

    // the canvas has as many dots as the screen, so the line stays sharp
    function redraw() {
      var w = sheet.clientWidth, h = sheet.clientHeight, d = Math.min(3, window.devicePixelRatio || 1);
      if (!w || !h) return;
      if (cv.width !== Math.round(w * d) || cv.height !== Math.round(h * d)) { cv.width = Math.round(w * d); cv.height = Math.round(h * d); }
      var ctx = cv.getContext("2d");
      ctx.setTransform(1, 0, 0, 1, 0, 0);
      ctx.clearRect(0, 0, cv.width, cv.height);
      ctx.setTransform(d, 0, 0, d, 0, 0);
      paint(ctx, strokes);
    }
    if (window.ResizeObserver) new ResizeObserver(redraw).observe(sheet);

    function point(e) {
      var b = cv.getBoundingClientRect(), x = e.clientX - b.left, y = e.clientY - b.top, last = live && live[live.length - 1];
      var base = Math.max(2, Math.min(3.2, b.width / 170)), speed = last ? Math.hypot(x - last[0], y - last[1]) / Math.max(1, e.timeStamp - live.at) : 0;
      var aim = base * (e.pointerType === "pen" && e.pressure ? 0.6 + e.pressure : 1.25 - Math.min(0.55, speed * 0.28));
      return [x, y, last ? last[2] * 0.7 + aim * 0.3 : base];
    }
    cv.addEventListener("pointerdown", function (e) {
      if (e.button || live) return;
      e.preventDefault();
      try { cv.setPointerCapture(e.pointerId); } catch (x) { /* the pointer is gone already */ }
      live = [];
      live.id = e.pointerId;
      live.push(point(e));
      live.at = e.timeStamp;
      strokes.push(live);
      state();
      redraw();
    });
    cv.addEventListener("pointermove", function (e) {
      if (!live || e.pointerId !== live.id) return;
      var all = e.getCoalescedEvents ? e.getCoalescedEvents() : [];
      (all.length ? all : [e]).forEach(function (m) {
        var p = point(m), last = live[live.length - 1];
        if (Math.hypot(p[0] - last[0], p[1] - last[1]) < 1.2) return;
        live.push(p);
        live.at = m.timeStamp;
      });
      redraw();
    });
    ["pointerup", "pointercancel"].forEach(function (t) {
      cv.addEventListener(t, function (e) {
        if (!live || e.pointerId !== live.id) return;
        live = null;
        changed();
      });
    });
    // a finger that signs doesn't move the page
    cv.addEventListener("touchstart", function (e) { e.preventDefault(); }, { passive: false });
    undo.addEventListener("click", function () { strokes.pop(); redraw(); state(); changed(); });
    wipe.addEventListener("click", function () { strokes = []; redraw(); state(); changed(); });

    function fail(text) {
      photo = "";
      say.textContent = text;
      say.hidden = !text;
      state();
      changed();
    }
    function open(f) {
      if (!f) return;
      if (f.size > 30 * 1048576) return fail("That picture is too big. Choose one under 30 MB.");
      drop.setAttribute("aria-busy", "true");
      var done = function (text, image) {
        drop.removeAttribute("aria-busy");
        file.value = "";
        if (text) return fail(text);
        photo = seen.src = image;
        say.hidden = true;
        state();
        changed();
      };
      var reader = new FileReader();
      reader.onerror = function () { done("That picture couldn't be opened. Try another one."); };
      reader.onload = function () {
        var img = new Image();
        img.onerror = function () { done("That picture couldn't be opened. Choose a JPG or PNG photo."); };
        img.onload = function () {
          setTimeout(function () { // the page shows that it's working first
            var image = "";
            try { image = fromPhoto(img); } catch (e) { image = ""; }
            done(image ? "" : "We couldn't find a signature in that photo. Use a dark pen on plain white paper, and leave some white around it.", image);
          }, 30);
        };
        img.src = reader.result;
      };
      reader.readAsDataURL(f);
    }
    file.addEventListener("change", function () { open(file.files[0]); });
    ["dragover", "dragleave", "drop"].forEach(function (t) {
      drop.addEventListener(t, function (e) {
        e.preventDefault();
        drop.classList.toggle("is-over", t === "dragover");
        if (t === "drop") open(e.dataTransfer.files[0]);
      });
    });
    away.addEventListener("click", function () { fail(""); });

    show("draw");
    return {
      get: function () {
        var image = way === "draw" ? (strokes.length && !live ? drawn(strokes) : "") : photo;
        return image ? { image: image, way: way } : null;
      },
      // something was drawn, but too little to be a signature
      small: function () { return way === "draw" && strokes.length > 0 && !drawn(strokes); },
      keep: function () { return { way: way, strokes: strokes, photo: photo }; },
      back: function (k) {
        if (!k) return;
        strokes = Array.isArray(k.strokes) ? k.strokes.slice() : [];
        photo = /^data:image\/png;base64,/.test(k.photo) ? k.photo : "";
        if (photo) seen.src = photo;
        show(k.way === "upload" ? "upload" : "draw");
      },
      clear: function () { strokes = []; photo = ""; say.hidden = true; redraw(); show("draw"); },
      focus: function () { buttons[way].focus({ preventScroll: true }); }
    };
  };
})();
