/* SUDS Planner: marcas da checagem de spam nos formularios (includes/formularios.php). Em todo formulario do site, um
   campo invisivel (suds_hp: robo preenche, pessoa nao ve) e, no envio, quanto tempo a pagina ficou aberta (suds_t, ms).
   Nada do que a pessoa escreveu e lido aqui. */
(function () {
  var t0 = Date.now();
  var campo = function (form, nome, tipo) {
    var i = form.querySelector('input[name="' + nome + '"]');
    if (i) { return i; }
    i = document.createElement("input");
    i.type = tipo; i.name = nome; i.value = ""; i.tabIndex = -1;
    i.setAttribute("autocomplete", "off"); i.setAttribute("aria-hidden", "true");
    if (tipo === "text") {
      i.style.cssText = "position:absolute!important;left:-9999px!important;top:auto!important;width:1px!important;height:1px!important;opacity:0!important;";
    }
    form.appendChild(i);
    return i;
  };
  // so formulario que manda dados (POST, ou das ferramentas que enviam por AJAX): busca (GET) fica de fora, sem lixo no endereco
  var alvo = function (form) {
    if (!form || form.nodeName !== "FORM") { return false; }
    return String(form.getAttribute("method") || "").toLowerCase() === "post" ||
      /\b(elementor-form|wpcf7-form|wpforms-form|frm-fluent-form|forminator-custom-form)\b/.test(form.className) || /^gform_/.test(form.id || "");
  };
  var marca = function (form) { if (alvo(form)) { campo(form, "suds_hp", "text"); } };
  var todos = function () { var f = document.forms; for (var i = 0; i < f.length; i++) { marca(f[i]); } };
  // no envio (antes do script do proprio formulario montar o pedido): garante as marcas e grava o tempo
  document.addEventListener("submit", function (e) {
    var form = e.target;
    if (!alvo(form)) { return; }
    marca(form);
    campo(form, "suds_t", "hidden").value = String(Date.now() - t0);
  }, true);
  if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", todos); } else { todos(); }
  // formularios que aparecem depois (popup, carregados por AJAX)
  if (window.MutationObserver) {
    new MutationObserver(function (lista) {
      for (var i = 0; i < lista.length; i++) {
        var n = lista[i].addedNodes;
        for (var j = 0; j < n.length; j++) {
          if (n[j].nodeType !== 1) { continue; }
          if (n[j].nodeName === "FORM") { marca(n[j]); } else if (n[j].querySelectorAll) { var fs = n[j].querySelectorAll("form"); for (var k = 0; k < fs.length; k++) { marca(fs[k]); } }
        }
      }
    }).observe(document.documentElement, { childList: true, subtree: true });
  }
})();
