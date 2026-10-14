/* SUDS Planner: barra de revisao da previa publica (comentar trecho, aprovar, pedir ajustes).
   Fala so com o endereco do Planner fixo no plugin (window.sudsPlannerCfg.planner). */
(function () {
  var CFG = window.sudsPlannerCfg || {};
  var TOKEN = window.__sudsReview || "";
  if (!CFG.planner || !/^[A-Za-z0-9_-]{8,200}$/.test(TOKEN)) { return; }      // sem o token do link do cliente: sem barra
  document.body.classList.add("suds-review");
  var base = CFG.planner + "/api/public/artigo/" + encodeURIComponent(TOKEN);
  var api = function (m, path, body) {
    return fetch(base + path, { method: m, headers: { "Content-Type": "application/json" }, body: body ? JSON.stringify(body) : undefined })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) { throw new Error(j.detail || "erro"); } return j; }); });
  };
  var info = document.getElementById("suds-info"), bA = document.getElementById("suds-aprovar"), bR = document.getElementById("suds-ajustes");
  if (!info || !bA || !bR) { return; }
  var st = null;
  function marcar(items) {
    document.querySelectorAll("mark.suds-mark").forEach(function (m) { m.replaceWith(document.createTextNode(m.textContent)); });
    var root = document.querySelector(".elementor, article, main, body");
    (items || []).forEach(function (it) {
      if (!it.trecho || it.trecho.length < 3) { return; }
      var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT), n;
      while ((n = walker.nextNode())) {
        var i = n.nodeValue.indexOf(it.trecho);
        if (i < 0 || n.parentNode.closest("#suds-bar,#suds-box,script,style")) { continue; }
        var r = document.createRange(); r.setStart(n, i); r.setEnd(n, i + it.trecho.length);
        var mk = document.createElement("mark"); mk.className = "suds-mark"; mk.title = (it.autor || "") + ": " + it.texto;
        try { r.surroundContents(mk); } catch (e) {}
        break;
      }
    });
  }
  function render() {
    if (!st) { return; }
    var estado = st.draft ? "em edição pela agência" : st.state === "aprovado" ? "aprovado" : st.state === "ajustes" ? "ajustes pedidos" : st.can_decide ? "aguardando a sua aprovação" : "em revisão";
    info.textContent = st.user + " · " + estado + (st.draft ? "" : " · " + (st.comments || []).length + " comentário(s)");
    bA.disabled = bR.disabled = !st.can_decide;
    marcar(st.comments);
  }
  function load() {
    api("GET", "").then(function (j) { st = j; render(); }).catch(function (e) { info.textContent = "Planner: " + e.message; });
  }
  function caixa(titulo, trecho, enviar) {
    var old = document.getElementById("suds-box"); if (old) { old.remove(); }
    var box = document.createElement("div"); box.id = "suds-box";
    box.innerHTML = "<b></b>" + (trecho ? "<p class=\"q\"></p>" : "") + "<textarea placeholder=\"Escreva aqui\"></textarea><div class=\"row\"><button type=\"button\" class=\"ghost\">Cancelar</button><button type=\"button\" class=\"go\">Enviar</button></div>";
    box.querySelector("b").textContent = titulo;
    if (trecho) { box.querySelector(".q").textContent = "«" + trecho + "»"; }
    document.body.appendChild(box);
    box.querySelector(".ghost").onclick = function () { box.remove(); };
    box.querySelector(".go").onclick = function () {
      var t = box.querySelector("textarea").value.trim(); if (!t) { return; }
      box.querySelector(".go").disabled = true;
      enviar(t.slice(0, 2000)).then(function () { box.remove(); load(); }).catch(function (e) { alert("Não deu: " + e.message); box.querySelector(".go").disabled = false; });
    };
    box.querySelector("textarea").focus();
  }
  var pop = null;
  document.addEventListener("mouseup", function () {
    setTimeout(function () {
      var sel = window.getSelection(), txt = sel ? sel.toString().trim() : "";
      if (pop) { pop.remove(); pop = null; }
      if (!st || st.can_comment === false || !txt || txt.length < 2 || !sel.rangeCount || !sel.anchorNode.parentNode || sel.anchorNode.parentNode.closest("#suds-bar,#suds-box")) { return; }
      var rect = sel.getRangeAt(0).getBoundingClientRect();
      var ctx = (sel.anchorNode.parentNode.textContent || "").trim().slice(0, 300);
      pop = document.createElement("div"); pop.id = "suds-pop"; pop.textContent = "💬 Comentar este trecho";
      pop.style.left = (window.scrollX + rect.left) + "px"; pop.style.top = (window.scrollY + rect.bottom + 6) + "px";
      document.body.appendChild(pop);
      pop.onmousedown = function (e) {
        e.preventDefault(); var trecho = txt.slice(0, 600); pop.remove(); pop = null;
        caixa("Comentário sobre o trecho", trecho, function (t) { return api("POST", "/comentario", { trecho: trecho, texto: t, contexto: ctx }); });
      };
    }, 10);
  });
  bA.onclick = function () {
    if (!confirm("Aprovar este artigo?")) { return; }
    api("POST", "/decisao", { decision: "aprovado" }).then(function (j) { st = j; render(); alert("Aprovado. Obrigado!"); }).catch(function (e) { alert(e.message); });
  };
  bR.onclick = function () { caixa("Quais ajustes são necessários?", "", function (t) { return api("POST", "/decisao", { decision: "ajustes", comment: t }); }); };
  load();
})();
