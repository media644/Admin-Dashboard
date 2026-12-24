/* Admin: mobile menu, confirm before destructive buttons, and finding website text. */
(function () {
  "use strict";
  var btn = document.querySelector("[data-menu]");
  if (btn) {
    btn.addEventListener("click", function () {
      var open = btn.getAttribute("aria-expanded") === "true";
      btn.setAttribute("aria-expanded", String(!open));
      document.getElementById("nav").classList.toggle("is-open", !open);
    });
  }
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

  // Documents: a file that is too big is caught here, before it's sent
  document.querySelectorAll("input[type=file][data-max]").forEach(function (f) {
    f.addEventListener("change", function () {
      var max = Number(f.getAttribute("data-max")), file = f.files && f.files[0];
      f.setCustomValidity(file && file.size > max ? "This file is too big. Documents can be up to " + Math.round(max / 1048576) + " MB." : "");
      f.reportValidity();
    });
  });
})();
