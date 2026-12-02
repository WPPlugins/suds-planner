/* SUDS Planner: origem do lead nos formularios do site ligados ao CRM (includes/crm.php). Guarda no navegador da propria
   pessoa (localStorage, 90 dias) as UTMs e os identificadores de clique da pagina por onde ela entrou no site, e no envio
   de um formulario poe tudo num campo escondido (suds_origem): a primeira origem e a mais recente, a pagina do
   formulario e o dominio de onde ela chegou. Nada do que a pessoa escreveu e lido aqui. */
(function () {
  var CHAVE = "suds_origem", DIAS = 90;
  var UTM = ["utm_source", "utm_medium", "utm_campaign", "utm_id", "utm_content", "utm_term", "utm_source_platform"];
  var CLIQUES = ["gclid", "gbraid", "wbraid", "fbclid", "gad_campaignid", "msclkid", "ttclid"];
  var ler = function () { try { var x = JSON.parse(localStorage.getItem(CHAVE) || "null"); return x && Date.now() - (x.em || 0) < DIAS * 864e5 ? x : null; } catch (e) { return null; } };
  var gravar = function (x) { try { localStorage.setItem(CHAVE, JSON.stringify(x)); } catch (e) { /* navegador sem armazenamento: vai so a desta pagina */ } };
  var pega = function (q, lista) { var o = {}, n = 0; for (var i = 0; i < lista.length; i++) { var v = q.get(lista[i]); if (v) { o[lista[i]] = v.slice(0, 300); n++; } } return n ? o : null; };
  var host = function (u) { try { return u ? new URL(u).hostname : ""; } catch (e) { return ""; } };
  var agora = (function () {
    var q; try { q = new URLSearchParams(location.search); } catch (e) { return null; }
    var utm = pega(q, UTM), cliques = pega(q, CLIQUES), ref = host(document.referrer);
    if (ref === location.hostname) { ref = ""; }
    if (!utm && !cliques && !ref) { return null; }
    return { utm: utm || {}, click_ids: cliques || {}, referrer: ref, entrada: location.origin + location.pathname, em: Date.now() };
  })();
  var salvo = ler();
  if (agora) { salvo = { primeira: (salvo && salvo.primeira) || agora, ultima: agora, em: Date.now() }; gravar(salvo); }
  var valor = function () {
    var u = (salvo && salvo.ultima) || {}, p = (salvo && salvo.primeira) || null;
    return JSON.stringify({ utm: u.utm || {}, click_ids: u.click_ids || {}, referrer: u.referrer || "", entrada: u.entrada || "",
      pagina: location.origin + location.pathname, primeira: p && p !== u ? { utm: p.utm || {}, click_ids: p.click_ids || {} } : null,
      primeira_em: p ? new Date(p.em).toISOString() : "" });
  };
  var alvo = function (form) {
    if (!form || form.nodeName !== "FORM") { return false; }
    return String(form.getAttribute("method") || "").toLowerCase() === "post" ||
      /\b(elementor-form|wpcf7-form|wpforms-form|frm-fluent-form|forminator-custom-form)\b/.test(form.className) || /^gform_/.test(form.id || "");
  };
  var marca = function (form) {
    if (!alvo(form)) { return; }
    var i = form.querySelector('input[name="suds_origem"]');
    if (!i) { i = document.createElement("input"); i.type = "hidden"; i.name = "suds_origem"; form.appendChild(i); }
    i.value = valor();
  };
  var todos = function () { var f = document.forms; for (var i = 0; i < f.length; i++) { marca(f[i]); } };
  document.addEventListener("submit", function (e) { marca(e.target); }, true);
  if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", todos); } else { todos(); }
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
