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
  // faixa de cima: explica ao cliente como revisar (16/11/2026: o cliente nao sabia que podia selecionar e comentar; a
  // dica da barra de baixo sumia no celular). "Entendi" recolhe (fica so na aba); "Como revisar?" na barra reabre.
  var CHAVE_TOPO = "suds_review_topo_ok";
  var topo = document.createElement("div"); topo.id = "suds-topo"; topo.setAttribute("role", "note");
  topo.innerHTML = "<div class=\"t\"><button type=\"button\">Entendi</button><b>Revisão do artigo</b> <span class=\"x\"></span></div><ol></ol>";
  document.body.appendChild(topo);
  var bAjuda = document.createElement("button"); bAjuda.type = "button"; bAjuda.id = "suds-ajuda"; bAjuda.title = "Como revisar";
  bAjuda.innerHTML = "<span class=\"l\">Como revisar?</span><span class=\"c\" aria-hidden=\"true\">?</span>";
  bAjuda.setAttribute("aria-label", "Como revisar?");
  bA.parentNode.insertBefore(bAjuda, bA);
  function lido() { try { return sessionStorage.getItem(CHAVE_TOPO) === "1"; } catch (e) { return false; } }
  function mostraTopo(on) {
    topo.style.display = on ? "" : "none";
    document.body.style.paddingTop = on ? topo.offsetHeight + "px" : "";
  }
  topo.querySelector("button").onclick = function () { try { sessionStorage.setItem(CHAVE_TOPO, "1"); } catch (e) {} mostraTopo(false); };
  bAjuda.onclick = function () { mostraTopo(topo.style.display === "none"); };
  window.addEventListener("resize", function () { if (topo.style.display !== "none") { mostraTopo(true); } });
  function textoTopo() {
    var ol = topo.querySelector("ol"), x = topo.querySelector(".x"), passos = [];
    if (st && st.draft) {
      x.textContent = "A agência está ajustando este artigo: os comentários e a aprovação voltam quando ele for reenviado a você.";
    } else {
      x.textContent = "(como vai ficar no site)";
      if (!st || st.can_comment !== false) {
        passos.push("Para comentar, selecione um trecho do texto (no celular, toque e segure numa palavra) e toque em \u201c💬 Comentar este trecho\u201d.");
      }
      if (!st || st.can_decide) {
        passos.push("Ao terminar: \u201cAprovar\u201d ou \u201cPedir ajustes\u201d, na barra de baixo.");
      } else if (st.state === "aprovado") {
        passos.push("Este artigo já foi aprovado.");
      }
    }
    ol.innerHTML = "";
    passos.forEach(function (p) { var li = document.createElement("li"); li.textContent = p; ol.appendChild(li); });
    if (topo.style.display !== "none") { mostraTopo(true); }
  }
  textoTopo();
  mostraTopo(!lido());
  // onde o trecho comentado é procurado: o texto do artigo, na ordem (o mais justo primeiro). O mesmo trecho no menu,
  // no cabeçalho ou no rodapé nunca é marcado no lugar dele. Sem nenhum desses na página: main e body, sem cabeçalho
  // e rodapé do site.
  var CONTEUDO = [".elementor-widget-theme-post-content", ".entry-content", ".post-content", "[data-elementor-type=single-post]",
    "[data-elementor-type=single]", ".elementor-location-single", "article"];
  var FORA = "#suds-bar,#suds-box,#suds-pop,script,style,noscript,template,textarea,select,svg,math,nav";
  var MOLDURA = "header,footer,[data-elementor-type=header],[data-elementor-type=footer],.elementor-location-header,.elementor-location-footer,#masthead,#colophon,.site-header,.site-footer";
  var BRANCO = /[\s\u00ad\u200b-\u200d\u2060\ufeff]/;
  var BLOCO = "p,li,h1,h2,h3,h4,h5,h6,blockquote,td,th,dd,dt,figcaption,pre";
  function raizes() {
    var els = [];
    CONTEUDO.forEach(function (sel) { var el = document.querySelector(sel); if (el && els.indexOf(el) < 0) { els.push(el); } });
    if (els.length) { return els.map(function (el) { return { el: el, fora: FORA }; }); }
    var main = document.querySelector("main,[role=main]");
    return (main ? [{ el: main, fora: FORA + "," + MOLDURA }] : []).concat([{ el: document.body, fora: FORA + "," + MOLDURA }]);
  }
  // o texto sem espaços e sem diferença de maiúsculas, com o nó e a posição de cada caractere: o trecho é achado
  // mesmo atravessando negrito, itálico, link e parágrafos (a seleção do navegador junta tudo isso com espaços e quebras)
  function semBranco(t) {
    var out = [];
    for (var i = 0; i < t.length; i++) { var c = t.charAt(i); if (!BRANCO.test(c)) { var l = c.toLowerCase(); out.push(l.length === 1 ? l : c); } }
    return out.join("");
  }
  function indice(r) {
    var txt = [], pos = [], w = document.createTreeWalker(r.el, NodeFilter.SHOW_TEXT), n;
    while ((n = w.nextNode())) {
      if (!n.parentNode || n.parentNode.closest(r.fora)) { continue; }
      var v = n.nodeValue;
      for (var i = 0; i < v.length; i++) {
        var c = v.charAt(i);
        if (BRANCO.test(c)) { continue; }
        var l = c.toLowerCase(); txt.push(l.length === 1 ? l : c); pos.push([n, i]);
      }
    }
    return { txt: txt.join(""), pos: pos };
  }
  // entre as ocorrências, a que está no parágrafo de onde o trecho foi comentado (contexto) e visível
  function escolhe(ix, achados, ctx) {
    var melhor = achados[0], nota = -1;
    achados.forEach(function (k) {
      var p = ix.pos[k][0].parentNode, b = p.closest(BLOCO) || p;
      var v = (ctx && semBranco(b.textContent || "").indexOf(ctx) >= 0 ? 2 : 0) + (p.getClientRects().length ? 1 : 0);
      if (v > nota) { nota = v; melhor = k; }
    });
    return melhor;
  }
  // marca do caractere ini ao fim (exclusivo) do índice: um <mark> por nó de texto, dentro do elemento dele (o HTML da
  // página continua válido; os nós só de espaço entre blocos ficam de fora)
  function envolve(ix, ini, fim, it) {
    var segs = [];
    for (var k = ini; k < fim; k++) {
      var p = ix.pos[k], g = segs[segs.length - 1];
      if (g && g[0] === p[0]) { g[2] = p[1] + 1; } else { segs.push([p[0], p[1], p[1] + 1]); }
    }
    segs.forEach(function (g, i) {
      var no = g[0], v = no.nodeValue;
      // o espaço entre um nó e o próximo (negrito, link) entra na marca: o destaque fica contínuo
      if (i < segs.length - 1) { while (g[2] < v.length && BRANCO.test(v.charAt(g[2]))) { g[2]++; } }
      if (i > 0) { while (g[1] > 0 && BRANCO.test(v.charAt(g[1] - 1))) { g[1]--; } }
      if (g[2] < no.nodeValue.length) { no.splitText(g[2]); }
      if (g[1] > 0) { no = no.splitText(g[1]); }
      var mk = document.createElement("mark"); mk.className = "suds-mark"; mk.title = (it.autor || "") + ": " + (it.texto || "");
      no.parentNode.insertBefore(mk, no); mk.appendChild(no);
    });
  }
  // marca os trechos comentados; devolve os que não estão mais no texto (âncora não encontrada: nada é marcado no lugar)
  function marcar(items) {
    document.querySelectorAll("mark.suds-mark").forEach(function (m) {
      var p = m.parentNode; if (!p) { return; }
      while (m.firstChild) { p.insertBefore(m.firstChild, m); }
      p.removeChild(m); p.normalize();
    });
    var rs = raizes(), falta = [];
    (items || []).forEach(function (it) {
      if (!it.trecho || it.trecho.length < 3) { return; }
      var ag = semBranco(it.trecho), ctx = semBranco(it.contexto || "").slice(0, 300);
      if (!ag) { return; }
      for (var j = 0; j < rs.length; j++) {
        var ix = indice(rs[j]), achados = [], i = ix.txt.indexOf(ag);
        while (i >= 0 && achados.length < 50) { achados.push(i); i = ix.txt.indexOf(ag, i + 1); }
        if (!achados.length) { continue; }
        var ini = escolhe(ix, achados, ctx);
        envolve(ix, ini, ini + ag.length, it);
        return;
      }
      falta.push(it.trecho);
    });
    return falta;
  }
  function render() {
    if (!st) { return; }
    var estado = st.draft ? "em edição pela agência" : st.state === "aprovado" ? "aprovado" : st.state === "ajustes" ? "ajustes pedidos" : st.can_decide ? "aguardando a sua aprovação" : "em revisão";
    info.textContent = st.user + " · " + estado + (st.draft ? "" : " · " + (st.comments || []).length + " comentário(s)");
    info.title = "";
    bA.disabled = bR.disabled = !st.can_decide;
    textoTopo();
    var falta = marcar(st.comments);
    if (falta.length) {
      info.textContent += " · " + falta.length + " trecho(s) não encontrado(s) no texto";
      info.title = "Âncora não encontrada (o texto mudou depois do comentário):\n" + falta.map(function (t) { return "«" + t + "»"; }).join("\n");
    }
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
  // o botao de comentar aparece com a selecao pronta: mouseup no computador e selectionchange (com espera) no celular,
  // onde selecionar e tocar e segurar e arrastar as marcacoes, sem mouseup (antes o botao nao aparecia no celular)
  var pop = null, espera = null;
  function oferece() {
    var sel = window.getSelection(), txt = sel ? sel.toString().trim() : "";
    var dono = sel && sel.anchorNode ? (sel.anchorNode.nodeType === 1 ? sel.anchorNode : sel.anchorNode.parentNode) : null;
    if (pop) { pop.remove(); pop = null; }
    if (!st || st.draft || st.can_comment === false || !txt || txt.length < 2 || !sel.rangeCount || !dono || dono.closest("#suds-bar,#suds-box,#suds-topo,#suds-pop")) { return; }
    var rect = sel.getRangeAt(0).getBoundingClientRect();
    var ctx = (dono.textContent || "").trim().slice(0, 300), trecho = txt.slice(0, 600);
    pop = document.createElement("button"); pop.type = "button"; pop.id = "suds-pop"; pop.textContent = "💬 Comentar este trecho";
    var esq = Math.max(8, Math.min(rect.left, document.documentElement.clientWidth - 230));
    pop.style.left = (window.scrollX + esq) + "px"; pop.style.top = (window.scrollY + rect.bottom + 10) + "px";
    document.body.appendChild(pop);
    var vai = function (e) {
      e.preventDefault(); if (!pop) { return; } pop.remove(); pop = null;
      caixa("Comentário sobre o trecho", trecho, function (t) { return api("POST", "/comentario", { trecho: trecho, texto: t, contexto: ctx }); });
    };
    pop.addEventListener("mousedown", vai);
    pop.addEventListener("touchstart", vai, { passive: false });   // o toque nao desfaz a selecao antes de abrir a caixa
  }
  function depois(ms) { clearTimeout(espera); espera = setTimeout(oferece, ms); }
  document.addEventListener("mouseup", function () { depois(10); });
  document.addEventListener("touchend", function () { depois(350); });
  document.addEventListener("selectionchange", function () { if (!document.getElementById("suds-box")) { depois(450); } });
  bA.onclick = function () {
    if (!confirm("Aprovar este artigo?")) { return; }
    api("POST", "/decisao", { decision: "aprovado" }).then(function (j) { st = j; render(); alert("Aprovado. Obrigado!"); }).catch(function (e) { alert(e.message); });
  };
  bR.onclick = function () { caixa("Quais ajustes são necessários?", "", function (t) { return api("POST", "/decisao", { decision: "ajustes", comment: t }); }); };
  load();
})();
