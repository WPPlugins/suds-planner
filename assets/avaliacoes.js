/* SUDS Planner: feed de avaliacoes do Google (setas, "Ler mais" e o "Ocultar" do administrador). */
(function () {
  function feed(sec) {
    var trilho = sec.querySelector(".suds-aval-trilho");
    var ant = sec.querySelector(".suds-aval-ant"), prox = sec.querySelector(".suds-aval-prox");
    if (!trilho) { return; }
    function passo() {
      var c = trilho.querySelector(".suds-aval-card");
      return c ? c.getBoundingClientRect().width + parseFloat(getComputedStyle(trilho).columnGap || 20) : trilho.clientWidth;
    }
    function setas() {
      var max = trilho.scrollWidth - trilho.clientWidth - 2;
      if (ant) { ant.hidden = trilho.scrollLeft <= 2; }
      if (prox) { prox.hidden = trilho.scrollLeft >= max; }
    }
    if (ant) { ant.addEventListener("click", function () { trilho.scrollBy({ left: -passo(), behavior: "smooth" }); }); }
    if (prox) { prox.addEventListener("click", function () { trilho.scrollBy({ left: passo(), behavior: "smooth" }); }); }
    trilho.addEventListener("scroll", setas, { passive: true });
    window.addEventListener("resize", setas);
    trilho.addEventListener("keydown", function (e) {
      if (e.key === "ArrowRight") { trilho.scrollBy({ left: passo() }); e.preventDefault(); }
      if (e.key === "ArrowLeft") { trilho.scrollBy({ left: -passo() }); e.preventDefault(); }
    });
    sec.querySelectorAll(".suds-aval-card").forEach(function (card) {
      var p = card.querySelector(".suds-aval-texto p"), mais = card.querySelector(".suds-aval-mais");
      if (p && mais && p.scrollHeight > p.clientHeight + 2) {
        mais.hidden = false;
        mais.addEventListener("click", function () {
          var aberto = card.classList.toggle("aberto");
          mais.textContent = aberto ? "Ler menos" : "Ler mais";
        });
      }
      var oc = card.querySelector(".suds-aval-ocultar");
      if (oc && window.sudsAval) {
        oc.addEventListener("click", function () {
          if (!window.confirm("Ocultar esta avaliação do site? No Google nada muda.")) { return; }
          card.classList.add("saindo");
          fetch(window.sudsAval.rest, { method: "POST", credentials: "same-origin",
            headers: { "Content-Type": "application/json", "X-WP-Nonce": window.sudsAval.nonce },
            body: JSON.stringify({ id: card.getAttribute("data-id") }) })
            .then(function (r) { if (!r.ok) { throw new Error(String(r.status)); } card.remove(); setas(); })
            .catch(function () { card.classList.remove("saindo"); window.alert("Não consegui ocultar. Tente de novo em Configurações → SUDS Planner."); });
        });
      }
    });
    setas();
  }
  function init() { document.querySelectorAll(".suds-aval").forEach(feed); }
  if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", init); } else { init(); }
})();
