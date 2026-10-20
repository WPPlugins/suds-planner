/* SUDS Planner: SEO no admin. Contador de caracteres nos campos de título e descrição SEO (no editor e na edição
   rápida) e a edição rápida da lista de posts e páginas preenchida com os valores da linha. Campo vazio mostra em cinza
   (placeholder) o valor em uso, herdado do Rank Math, do SEOPress ou do modelo do site. */
(function () {
  var contar = function (el) {
    if (!el || !el.classList || !el.classList.contains("suds-seo-contar")) { return; }
    var max = parseInt(el.getAttribute("data-max"), 10) || 0;
    var n = (el.value || el.getAttribute("placeholder") || "").length;
    var c = el.nextElementSibling;
    if (!c || !c.classList.contains("suds-seo-cont")) {
      c = document.createElement("span");
      c.className = "suds-seo-cont";
      el.parentNode.insertBefore(c, el.nextSibling);
    }
    c.textContent = n + " / " + max + (el.value ? "" : " (herdado)");
    c.classList.toggle("passou", max > 0 && n > max);
  };
  document.addEventListener("input", function (e) { contar(e.target); });
  var todos = function (raiz) {
    var els = (raiz || document).querySelectorAll(".suds-seo-contar");
    for (var i = 0; i < els.length; i++) { contar(els[i]); }
  };
  if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", function () { todos(); }); } else { todos(); }

  var ie = window.inlineEditPost;
  if (!ie || typeof ie.edit !== "function") { return; }
  var original = ie.edit;
  ie.edit = function (id) {
    var r = original.apply(this, arguments);
    var pid = typeof id === "object" ? parseInt(this.getId(id), 10) : parseInt(id, 10);
    if (!pid) { return r; }
    var dados = document.querySelector("#post-" + pid + " .suds-seo-qe");
    var linha = document.getElementById("edit-" + pid);
    if (!dados || !linha) { return r; }
    var t = linha.querySelector("[name=suds_seo_title]");
    var d = linha.querySelector("[name=suds_seo_desc]");
    if (t) { t.value = dados.getAttribute("data-title") || ""; t.placeholder = dados.getAttribute("data-title-ph") || ""; }
    if (d) { d.value = dados.getAttribute("data-desc") || ""; d.placeholder = dados.getAttribute("data-desc-ph") || ""; }
    todos(linha);
    return r;
  };
})();
