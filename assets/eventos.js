/* SUDS Planner: manda ao Google Analytics o evento formulario_enviado quando um formulario do site e enviado com
   sucesso (a conversao de formulario do relatorio da SUDS). Com o gtag (Analytics direto ou Site Kit) vai para o GA4;
   so com o Tag Manager, vai para o dataLayer (o Tag Manager precisa de uma tag para repassar). Nada do que a pessoa
   escreveu sai daqui: so a ferramenta do formulario e o id dele. */
(function () {
  var enviar = function (ferramenta, id) {
    var p = { form_tool: ferramenta, form_id: String(id || "") };
    if (typeof window.gtag === "function") { window.gtag("event", "formulario_enviado", p); return; }
    window.dataLayer = window.dataLayer || [];
    var x = { event: "formulario_enviado" }; for (var k in p) { x[k] = p[k]; } window.dataLayer.push(x);
  };
  document.addEventListener("wpcf7mailsent", function (e) { enviar("contact_form_7", e.detail && e.detail.contactFormId); });
  var jq = function () {
    var $ = window.jQuery; if (!$) { return; }
    $(document).on("submit_success", function (e) { enviar("elementor", e.target && (e.target.getAttribute("name") || e.target.id)); });
    $(document).on("wpformsAjaxSubmitSuccess", function (e) { enviar("wpforms", e.target && e.target.id); });
    $(document).on("gform_confirmation_loaded", function (e, id) { enviar("gravity_forms", id); });
    $(document).on("fluentform_submission_success", function (e) { enviar("fluent_forms", e.target && e.target.id); });
    $(document).on("forminator:form:submit:success", function (e) { enviar("forminator", e.target && e.target.id); });
  };
  if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", jq); } else { jq(); }
})();
