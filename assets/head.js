/* SUDS Planner: tira o token da barra de revisao (#suds_review=... ou ?suds_review=) da barra de endereco antes de
   qualquer outro script da pagina ler o endereco; o token fica so na aba (sessionStorage). */
(function () {
  try {
    var cfg = window.sudsPlannerHead || {};
    var k = cfg.key || null, tok = "", h = location.hash || "", q = new URLSearchParams(location.search);
    var m = /(?:^#|&)suds_review=([A-Za-z0-9_-]+)/.exec(h);
    if (m) {
      tok = m[1];
      h = h.replace(/(^#|&)suds_review=[^&]*/, "$1").replace(/&{2,}/g, "&").replace(/^#&/, "#").replace(/&$/, "");
      if (h === "#") { h = ""; }
    }
    if (!tok && /^[A-Za-z0-9_-]{8,200}$/.test(q.get("suds_review") || "")) { tok = q.get("suds_review"); }
    if (m || q.has("suds_review") || q.has("suds_planner")) {
      q.delete("suds_review"); q.delete("suds_planner");
      var s = q.toString();
      history.replaceState(history.state, "", location.pathname + (s ? "?" + s : "") + h);
    }
    if (!k) { return; }
    if (tok) { try { sessionStorage.setItem(k, tok); } catch (e) {} }
    else { try { tok = sessionStorage.getItem(k) || ""; } catch (e) {} }
    window.__sudsReview = tok;
  } catch (e) {}
})();
