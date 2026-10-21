<?php
/**
 * SUDS Planner: spam nos formulários (1.9), sem captcha.
 * - assets/formularios.js põe em todo formulário do site um campo invisível (suds_hp: robô preenche, pessoa não vê) e,
 *   no envio, quanto tempo a página ficou aberta (suds_t, em ms).
 * - No servidor, antes de a ferramenta do formulário mandar o e-mail: campo invisível preenchido, envio em menos de 3
 *   segundos, 3 links ou mais, link em HTML ou BBCode, ou texto quase todo em cirílico/chinês/japonês = spam.
 *   Envio sem os campos do script (robô que posta direto, sem abrir a página) também, depois de 1 dia com o recurso
 *   ligado: o tempo de as páginas guardadas em cache ganharem o script (o cache conhecido é limpo ao ligar).
 * - Barrado, a ferramenta responde com erro e não manda nada: o evento formulario_enviado (Google Analytics) só sai em
 *   envio de verdade. Elementor Pro, Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Forminator e comentários
 *   (quando permitidos).
 */
if (!defined('ABSPATH')) { exit; }

define('SUDS_PLANNER_FORM_MIN_MS', 3000);

add_action('wp_enqueue_scripts', function () {
    if (!suds_planner_seg_ativa('formularios') || suds_planner_showing_target()) { return; }
    wp_enqueue_script('suds-planner-formularios', plugin_dir_url(SUDS_PLANNER_FILE) . 'assets/formularios.js', [], SUDS_PLANNER_VERSION, true);
}, 20);

// quando o recurso passou a valer: no primeiro dia, envio sem os campos do script ainda passa (páginas em cache)
add_action('init', function () {
    if (!suds_planner_seg_ativa('formularios')) {
        if (get_option('suds_planner_form_desde') !== false) { delete_option('suds_planner_form_desde'); }
        return;
    }
    if (get_option('suds_planner_form_desde') === false) {
        add_option('suds_planner_form_desde', time(), '', false);
        if (function_exists('suds_planner_webp_limpa_cache')) { suds_planner_webp_limpa_cache(); }
    }
});

function suds_planner_form_estrito() {
    $d = (int) get_option('suds_planner_form_desde', 0);
    return $d > 0 && time() - $d > DAY_IN_SECONDS;
}

/**
 * O motivo do spam, ou ''. $marcas: onde estão suds_hp e suds_t (o $_POST, ou os dados que a ferramenta já leu);
 * $textos: o que a pessoa escreveu.
 */
function suds_planner_form_motivo(array $marcas, array $textos) {
    if (!suds_planner_seg_ativa('formularios')) { return ''; }
    if (isset($marcas['suds_hp']) && trim((string) (is_array($marcas['suds_hp']) ? implode('', $marcas['suds_hp']) : $marcas['suds_hp'])) !== '') { return 'campo_invisivel'; }
    if (isset($marcas['suds_t']) && is_scalar($marcas['suds_t'])) {
        if ((int) $marcas['suds_t'] < SUDS_PLANNER_FORM_MIN_MS) { return 'rapido'; }
    } elseif (suds_planner_form_estrito()) {
        return 'sem_verificacao';
    }
    $plano = [];
    array_walk_recursive($textos, function ($v) use (&$plano) { if (is_scalar($v)) { $plano[] = (string) $v; } });
    $t = implode("\n", $plano);
    if (preg_match_all('#https?://|www\.#i', $t) >= 3) { return 'links'; }
    if (preg_match('#<a\s[^>]*href|\[url[=\]]#i', $t)) { return 'links'; }
    if (!preg_match('/^(ru|uk|bg|sr|mk|be|kk|zh|ja|ko|th)/', get_locale())) {
        $estranho = preg_match_all('/[\x{0400}-\x{04FF}\x{3040}-\x{30FF}\x{4E00}-\x{9FFF}\x{0E00}-\x{0E7F}]/u', $t);
        $letras = preg_match_all('/\p{L}/u', $t);
        if ($estranho > 10 && $estranho > 0.3 * max(1, $letras)) { return 'alfabeto'; }
    }
    return '';
}

function suds_planner_form_barrado($motivo) {
    suds_planner_seg_conta('formulario');
    /**
     * Um envio de formulário foi barrado como spam ($motivo: campo_invisivel, rapido, sem_verificacao, links, alfabeto).
     */
    do_action('suds_planner_formulario_barrado', $motivo);
}

define('SUDS_PLANNER_FORM_MSG', 'Não foi possível enviar agora. Recarregue a página e tente de novo.');

// Os formulários conferem o próprio nonce antes destes ganchos; aqui só se lê o que veio no envio.
// phpcs:disable WordPress.Security.NonceVerification.Missing

// ---------- Elementor Pro ----------
add_action('elementor_pro/forms/validation', function ($record, $ajax) {
    $textos = [];
    foreach ((array) $record->get('fields') as $c) { $textos[] = $c['value'] ?? ''; }
    $m = suds_planner_form_motivo(wp_unslash($_POST), $textos);
    if ($m === '') { return; }
    suds_planner_form_barrado($m);
    $ajax->add_error('suds_planner', SUDS_PLANNER_FORM_MSG);
    $ajax->add_error_message(SUDS_PLANNER_FORM_MSG);
}, 10, 2);

// ---------- Contact Form 7 ----------
add_filter('wpcf7_spam', function ($spam, $submission = null) {
    if ($spam || !is_object($submission)) { return $spam; }
    $m = suds_planner_form_motivo(wp_unslash($_POST), (array) $submission->get_posted_data());
    if ($m === '') { return $spam; }
    suds_planner_form_barrado($m);
    if (method_exists($submission, 'add_spam_log')) { $submission->add_spam_log(['agent' => 'suds-planner', 'reason' => 'SUDS Planner: ' . $m]); }
    return true;
}, 20, 2);

// ---------- WPForms ----------
add_filter('wpforms_process_initial_errors', function ($errors, $form_data) {
    $id = isset($form_data['id']) ? $form_data['id'] : 0;
    $campos = isset($_POST['wpforms']['fields']) ? wp_unslash($_POST['wpforms']['fields']) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- só lido para a checagem
    $m = suds_planner_form_motivo(wp_unslash($_POST), (array) $campos);
    if ($m === '') { return $errors; }
    suds_planner_form_barrado($m);
    $errors[$id]['header'] = SUDS_PLANNER_FORM_MSG;
    return $errors;
}, 10, 2);

// ---------- Gravity Forms ----------
add_filter('gform_validation', function ($result) {
    $textos = [];
    foreach (wp_unslash($_POST) as $k => $v) {
        if (strpos((string) $k, 'input_') === 0) { $textos[] = $v; }
    }
    $m = suds_planner_form_motivo(wp_unslash($_POST), $textos);
    if ($m === '') { return $result; }
    suds_planner_form_barrado($m);
    $result['is_valid'] = false;
    return $result;
});

// ---------- Fluent Forms (manda o formulário inteiro serializado: as marcas estão nos dados dele) ----------
$suds_planner_fluent = function ($errors, $dados) {
    $dados = is_array($dados) ? $dados : [];
    $m = suds_planner_form_motivo($dados, array_diff_key($dados, array_flip(['suds_hp', 'suds_t', '_fluentform_1_fluentformnonce', '_wp_http_referer'])));
    if ($m === '') { return $errors; }
    suds_planner_form_barrado($m);
    $errors['suds_planner'] = [SUDS_PLANNER_FORM_MSG];
    return $errors;
};
add_filter('fluentform/validation_errors', $suds_planner_fluent, 10, 2);
add_filter('fluentform_validation_errors', $suds_planner_fluent, 10, 2);

// ---------- Forminator ----------
add_filter('forminator_custom_form_submit_errors', function ($errors, $form_id = 0, $dados = []) {
    $m = suds_planner_form_motivo(wp_unslash($_POST), is_array($dados) ? $dados : []);
    if ($m === '') { return $errors; }
    suds_planner_form_barrado($m);
    $errors = is_array($errors) ? $errors : [];
    $errors[] = ['suds_planner' => SUDS_PLANNER_FORM_MSG];
    return $errors;
}, 10, 3);

// ---------- comentários (quando permitidos): spam vai para a pasta de spam, sem aparecer ----------
add_filter('pre_comment_approved', function ($aprovado, $c) {
    if ($aprovado === 'spam' || $aprovado === 'trash' || is_user_logged_in() || !in_array($c['comment_type'] ?? '', ['', 'comment'], true)) { return $aprovado; }
    $m = suds_planner_form_motivo(wp_unslash($_POST), [$c['comment_content'] ?? '', $c['comment_author'] ?? '', $c['comment_author_url'] ?? '']);
    if ($m === '') { return $aprovado; }
    suds_planner_seg_conta('comentario');
    return 'spam';
}, 20, 2);

// phpcs:enable WordPress.Security.NonceVerification.Missing
