/* Admin: the phone menu, lists as cards on phones, confirm before destructive buttons,
   copying links, and finding website text. */
(function () {
  "use strict";
  // the menu slides in on phones; while it's open the page behind can't be reached
  var btn = document.querySelector("[data-menu]"), side = document.getElementById("side");
  if (btn && side) {
    var page = [document.getElementById("main"), document.querySelector(".bar")];
    var toggle = function (open) {
      if (open === document.body.classList.contains("side-open")) return;
      document.body.classList.toggle("side-open", open);
      btn.setAttribute("aria-expanded", String(open));
      page.forEach(function (el) { el.inert = open; });
      if (open) (side.querySelector('[aria-current="page"]') || side.querySelector("a")).focus({ preventScroll: true });
      else btn.focus({ preventScroll: true });
    };
    btn.addEventListener("click", function () { toggle(true); });
    document.querySelectorAll("[data-menu-close]").forEach(function (el) { el.addEventListener("click", function () { toggle(false); }); });
    document.addEventListener("keydown", function (e) { if (e.key === "Escape") toggle(false); });
    window.matchMedia("(min-width: 981px)").addEventListener("change", function (e) { if (e.matches) toggle(false); });
  }

  // lists turn into cards on phones (admin.css): give each cell its column's name
  document.querySelectorAll(".table-wrap > table:not(.lines):not(.hours)").forEach(function (t) {
    var names = Array.prototype.map.call(t.querySelectorAll("thead th"), function (th) { return th.textContent.trim(); });
    if (!names.length) return;
    t.classList.add("cards");
    t.querySelectorAll("tbody tr").forEach(function (tr) {
      Array.prototype.forEach.call(tr.cells, function (td, i) {
        td.setAttribute("data-label", names[i] || "");
        if (!td.textContent.trim() && !td.querySelector("input, img, svg")) td.classList.add("is-empty");
        // a line of plain text becomes one block, so it sits next to its name
        Array.prototype.slice.call(td.childNodes).forEach(function (n) {
          if (n.nodeType === 3 && n.textContent.trim()) { var s = document.createElement("span"); s.textContent = n.textContent.trim(); td.replaceChild(s, n); }
        });
      });
    });
  });

  document.querySelectorAll("[data-copy]").forEach(function (b) {
    var words = b.textContent;
    b.setAttribute("aria-live", "polite");
    b.addEventListener("click", function () {
      navigator.clipboard.writeText(b.getAttribute("data-copy")).then(function () { b.textContent = "Copied"; }, function () { window.prompt("Copy this link:", b.getAttribute("data-copy")); });
      setTimeout(function () { b.textContent = words; }, 2000);
    });
  });

  document.addEventListener("submit", function (e) {
    var b = e.submitter || document.activeElement;
    var msg = (b && b.getAttribute && b.getAttribute("data-confirm")) || e.target.getAttribute("data-confirm");
    if (msg && !window.confirm(msg)) e.preventDefault();
  });

  // Website text: show only the boxes that hold the words typed
  var find = document.querySelector("[data-find]");
  if (find) {
    var groups = Array.prototype.slice.call(document.querySelectorAll("[data-group]"));
    var wasOpen = groups.map(function (g) { return g.open; });
    find.addEventListener("input", function () {
      var word = find.value.trim().toLowerCase();
      groups.forEach(function (g, i) {
        var any = false;
        Array.prototype.forEach.call(g.querySelectorAll(".field"), function (f) {
          var hit = !word || f.querySelector("input, textarea").value.toLowerCase().indexOf(word) >= 0;
          f.hidden = !hit;
          any = any || hit;
        });
        g.hidden = !any;
        g.open = word ? any : wasOpen[i];
      });
    });
    find.addEventListener("keydown", function (e) { if (e.key === "Enter") e.preventDefault(); });
  }

  // Documents: only the questions that go with what the document is for
  document.querySelectorAll("[data-doc-form]").forEach(function (form) {
    var uses = Array.prototype.slice.call(form.querySelectorAll("[data-use]"));
    var show = function () {
      var on = uses.filter(function (u) { return u.checked; }).map(function (u) { return u.value; });
      form.querySelectorAll("[data-when]").forEach(function (el) {
        el.hidden = !el.getAttribute("data-when").split(" ").some(function (u) { return on.indexOf(u) >= 0; });
      });
    };
    uses.forEach(function (u) {
      u.addEventListener("change", function () {
        // internal means nothing else
        if (u.checked) uses.forEach(function (o) { if (o !== u && (u.value === "internal") !== (o.value === "internal")) o.checked = false; });
        show();
      });
    });
    show();
  });

  // a link to one document or automation opens it
  var target = location.hash.length > 1 && document.getElementById(location.hash.slice(1));
  if (target && target.tagName === "SECTION" && target.id === "doc-new") { var d = target.querySelector("details"); if (d) d.open = true; }

  // Settings: the signature for agreements, drawn or from a picture
  document.querySelectorAll("[data-sign-form]").forEach(function (form) {
    if (!window.SignPad) return;
    var pad = SignPad(form.querySelector("[data-sign-pad]"));
    form.addEventListener("submit", function () {
      var s = pad.get();
      form.elements.signature.value = s ? s.image : "";
    });
  });

  // Two step login: the code to scan is drawn here, so the key never leaves this page
  document.querySelectorAll("[data-qr]").forEach(function (box) {
    if (window.cdiQr) box.innerHTML = window.cdiQr(box.getAttribute("data-qr"));
  });

  // Documents: a file that is too big is caught here, before it's sent
  document.querySelectorAll("input[type=file][data-max]").forEach(function (f) {
    f.addEventListener("change", function () {
      var max = Number(f.getAttribute("data-max")), file = f.files && f.files[0];
      f.setCustomValidity(file && file.size > max ? "This file is too big. Documents can be up to " + Math.round(max / 1048576) + " MB." : "");
      f.reportValidity();
    });
  });
})();
