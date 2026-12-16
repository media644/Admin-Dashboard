/* Admin: mobile menu, confirm before destructive buttons, and size price rows. */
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
})();
