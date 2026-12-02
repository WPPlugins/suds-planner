<?php
/**
 * SUDS Planner: formulários do site no CRM do Planner (1.14, pedido do Gustavo em 02/12/2026).
 * - O Planner liga os formulários em CRM → Configurações → Formulários (POST /wp-json/suds/v1/crm/config, token): só
 *   os envios dos formulários ligados são guardados, numa tabela própria ({prefixo}suds_crm_envios, 90 dias).
 * - Envio com sucesso (Elementor Pro, Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Forminator): guarda os
 *   campos (rótulo, tipo e valor) e a origem que assets/crm-origem.js pôs no envio (UTMs, gclid/fbclid, página e o
 *   domínio de onde a pessoa chegou) e avisa o Planner na hora (POST {SUDS_PLANNER_URL}/api/public/crm/site-forms,
 *   sem esperar a resposta, assinado com HMAC-SHA256 do token do plugin). Sem o aviso (hospedagem que bloqueia saída),
 *   o Planner busca a cada 5 minutos: GET /wp-json/suds/v1/crm/envios?depois=ID (token).
 * - GET /wp-json/suds/v1/crm (token): os formulários do site (das ferramentas e os já enviados, sem dados de ninguém),
 *   quais estão ligados e o último envio guardado.
 * - Formulário não ligado: só nome, ferramenta, página e contagem (para aparecer na lista do Planner). Nada do que a
 *   pessoa escreveu é guardado.
 */
if (!defined('ABSPATH')) { exit; }

define('SUDS_PLANNER_CRM_DB', '1');
define('SUDS_PLANNER_CRM_DIAS', 90);
define('SUDS_PLANNER_CRM_CAMPOS', 60);

function suds_planner_crm_tabela() {
    global $wpdb;
    return $wpdb->prefix . 'suds_crm_envios';
}

function suds_planner_crm_instala() {
    if (get_option('suds_planner_crm_db') === SUDS_PLANNER_CRM_DB) { return; }
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $t = suds_planner_crm_tabela();
    dbDelta("CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  criado datetime NOT NULL,
  chave varchar(90) NOT NULL,
  ferramenta varchar(20) NOT NULL,
  form_id varchar(64) NOT NULL,
  form_nome varchar(190) NOT NULL,
  pagina varchar(500) NOT NULL,
  dados longtext NOT NULL,
  PRIMARY KEY  (id),
  KEY criado (criado)
) " . $wpdb->get_charset_collate() . ';');
    update_option('suds_planner_crm_db', SUDS_PLANNER_CRM_DB);
}
add_action('plugins_loaded', 'suds_planner_crm_instala');

/** Chaves (ferramenta:id) dos formulários ligados ao CRM pelo Planner. */
function suds_planner_crm_ligados() {
    $l = get_option('suds_planner_crm_forms', []);
    return is_array($l) ? array_values(array_filter($l, 'is_string')) : [];
}

function suds_planner_crm_chave($ferramenta, $form_id) {
    return substr(sanitize_key($ferramenta) . ':' . preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $form_id), 0, 90);
}

// o script que guarda a origem (UTMs, cliques) só entra no site com algum formulário ligado
add_action('wp_enqueue_scripts', function () {
    if (!suds_planner_crm_ligados() || suds_planner_showing_target()) { return; }
    wp_enqueue_script('suds-planner-crm-origem', plugin_dir_url(SUDS_PLANNER_FILE) . 'assets/crm-origem.js', [], SUDS_PLANNER_VERSION, true);
}, 20);

// ---------- o que veio no envio ----------

/** Campos internos das ferramentas e do plugin (nunca vão ao CRM). */
function suds_planner_crm_interno($k) {
    $k = strtolower((string) $k);
    return $k === '' || $k[0] === '_' || in_array($k, ['suds_hp', 'suds_t', 'suds_origem', 'action', 'form_id', 'post_id', 'queried_id',
        'referer_title', 'referrer', 'g-recaptcha-response', 'h-captcha-response', 'cf-turnstile-response', 'wpforms_nonce',
        'nonce', 'page_id', 'form_type', 'current_url', 'render_id'], true)
        || preg_match('/(nonce|captcha|honeypot|^is_submit|^state_|^gform_|^wpcf7)/', $k);
}

function suds_planner_crm_texto($v) {
    if (is_array($v)) {
        $p = [];
        array_walk_recursive($v, function ($x) use (&$p) { if (is_scalar($x) && trim((string) $x) !== '') { $p[] = trim((string) $x); } });
        $v = implode(', ', $p);
    }
    return mb_substr(sanitize_textarea_field((string) $v), 0, 2000);
}

/** Um campo como o CRM lê: chave, rótulo, tipo (email, tel, nome...) e valor em texto. */
function suds_planner_crm_campo($chave, $rotulo, $tipo, $valor) {
    return ['chave' => mb_substr(sanitize_text_field((string) $chave), 0, 80), 'rotulo' => mb_substr(sanitize_text_field(wp_strip_all_tags((string) $rotulo)), 0, 200),
            'tipo' => mb_substr(sanitize_key((string) $tipo), 0, 30), 'valor' => suds_planner_crm_texto($valor)];
}

/** A origem que o crm-origem.js mandou no envio (só as chaves conhecidas, só texto curto). */
function suds_planner_crm_origem($bruto) {
    $o = is_string($bruto) ? json_decode(wp_unslash($bruto), true) : (is_array($bruto) ? $bruto : null);
    if (!is_array($o)) { $o = []; }
    $limpa = function ($a, $chaves) {
        $r = [];
        foreach ($chaves as $k) {
            if (isset($a[$k]) && is_scalar($a[$k]) && trim((string) $a[$k]) !== '') { $r[$k] = mb_substr(sanitize_text_field((string) $a[$k]), 0, 300); }
        }
        return $r;
    };
    $utm = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_id', 'utm_content', 'utm_term', 'utm_source_platform'];
    $cliques = ['gclid', 'gbraid', 'wbraid', 'fbclid', 'gad_campaignid', 'msclkid', 'ttclid'];
    $out = ['utm' => $limpa(is_array($o['utm'] ?? null) ? $o['utm'] : [], $utm),
            'click_ids' => $limpa(is_array($o['click_ids'] ?? null) ? $o['click_ids'] : [], $cliques)];
    foreach (['pagina', 'entrada', 'referrer', 'primeira_em'] as $k) {
        if (isset($o[$k]) && is_scalar($o[$k])) { $out[$k] = mb_substr(esc_url_raw((string) $o[$k]) ?: sanitize_text_field((string) $o[$k]), 0, 500); }
    }
    if (is_array($o['primeira'] ?? null)) {
        $out['primeira'] = ['utm' => $limpa(is_array($o['primeira']['utm'] ?? null) ? $o['primeira']['utm'] : [], $utm),
                            'click_ids' => $limpa(is_array($o['primeira']['click_ids'] ?? null) ? $o['primeira']['click_ids'] : [], $cliques)];
    }
    return $out;
}

function suds_planner_crm_pagina($origem) {
    if (!empty($origem['pagina'])) { return $origem['pagina']; }
    $r = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash((string) $_SERVER['HTTP_REFERER'])) : '';
    return mb_substr((string) strtok($r, '?#'), 0, 500);
}

/** Formulário visto (ligado ou não): só nome, ferramenta, página e contagem, para a lista do Planner. */
function suds_planner_crm_visto($chave, $ferramenta, $form_id, $nome, $pagina, array $campos) {
    $v = get_option('suds_planner_crm_vistos', []);
    if (!is_array($v)) { $v = []; }
    $at = $v[$chave] ?? [];
    $v[$chave] = ['ferramenta' => $ferramenta, 'form_id' => (string) $form_id, 'nome' => mb_substr((string) $nome, 0, 190),
                  'pagina' => mb_substr((string) $pagina, 0, 500), 'ultimo' => gmdate('c'), 'envios' => (int) ($at['envios'] ?? 0) + 1,
                  'campos' => array_slice(array_values(array_unique(array_filter(array_map(function ($c) { return $c['rotulo'] ?: $c['chave']; }, $campos)))), 0, 30)];
    if (count($v) > 200) {     // o mais antigo sai
        uasort($v, function ($a, $b) { return strcmp((string) ($b['ultimo'] ?? ''), (string) ($a['ultimo'] ?? '')); });
        $v = array_slice($v, 0, 200, true);
    }
    update_option('suds_planner_crm_vistos', $v, false);
}

/**
 * Envio com sucesso de qualquer ferramenta. $campos: lista de suds_planner_crm_campo. $origem_bruta: o suds_origem do
 * envio (o $_POST, ou os dados que a ferramenta já leu).
 */
function suds_planner_crm_envio($ferramenta, $form_id, $nome, array $campos, $origem_bruta = null) {
    $chave = suds_planner_crm_chave($ferramenta, $form_id);
    if ($origem_bruta === null && isset($_POST['suds_origem'])) { $origem_bruta = $_POST['suds_origem']; } // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- o formulario conferiu o proprio nonce; limpo em suds_planner_crm_origem
    $origem = suds_planner_crm_origem($origem_bruta);
    $pagina = suds_planner_crm_pagina($origem);
    $campos = array_slice(array_values(array_filter($campos, function ($c) { return !suds_planner_crm_interno($c['chave']) && $c['valor'] !== ''; })), 0, SUDS_PLANNER_CRM_CAMPOS);
    $nome = $nome !== '' ? $nome : ucfirst($ferramenta) . ' ' . $form_id;
    suds_planner_crm_visto($chave, $ferramenta, $form_id, $nome, $pagina, $campos);
    if (!in_array($chave, suds_planner_crm_ligados(), true) || !$campos) { return; }
    global $wpdb;
    $t = suds_planner_crm_tabela();
    $linha = ['criado' => gmdate('Y-m-d H:i:s'), 'chave' => $chave, 'ferramenta' => $ferramenta, 'form_id' => (string) $form_id,
              'form_nome' => mb_substr((string) $nome, 0, 190), 'pagina' => $pagina,
              'dados' => wp_json_encode(['campos' => $campos, 'origem' => $origem])];
    if (!$wpdb->insert($t, $linha)) { return; } // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- tabela propria do plugin
    $linha['id'] = (int) $wpdb->insert_id;
    if (wp_rand(1, 50) === 1) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE criado < %s", gmdate('Y-m-d H:i:s', time() - SUDS_PLANNER_CRM_DIAS * DAY_IN_SECONDS))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- limpeza da tabela propria ($wpdb->prefix + nome fixo)
    }
    suds_planner_crm_avisa([suds_planner_crm_saida($linha)]);
}

/** Como o envio sai para o Planner (REST e aviso). */
function suds_planner_crm_saida(array $l) {
    $d = json_decode((string) $l['dados'], true);
    return ['id' => (int) $l['id'], 'criado' => str_replace(' ', 'T', (string) $l['criado']) . 'Z', 'chave' => $l['chave'],
            'ferramenta' => $l['ferramenta'], 'form_id' => (string) $l['form_id'], 'form_nome' => $l['form_nome'], 'pagina' => $l['pagina'],
            'campos' => is_array($d['campos'] ?? null) ? $d['campos'] : [], 'origem' => is_array($d['origem'] ?? null) ? $d['origem'] : (object) []];
}

/** Avisa o Planner na hora, sem esperar a resposta (falhou: a busca de 5 em 5 minutos traz). */
function suds_planner_crm_avisa(array $envios) {
    $tok = (string) suds_planner_token();
    if ($tok === '' || !function_exists('wp_remote_post')) { return; }
    $corpo = wp_json_encode(['site' => home_url('/'), 'envios' => $envios]);
    wp_remote_post(suds_planner_url() . '/api/public/crm/site-forms', [
        'blocking' => false, 'timeout' => 3, 'data_format' => 'body', 'body' => $corpo,
        'headers' => ['Content-Type' => 'application/json', 'X-SUDS-Assinatura' => hash_hmac('sha256', $corpo, $tok)],
    ]);
}

// ---------- ganchos de cada ferramenta (depois do envio aceito: spam barrado em formularios.php não chega aqui) ----------
// phpcs:disable WordPress.Security.NonceVerification.Missing

// Elementor Pro
add_action('elementor_pro/forms/new_record', function ($record) {
    $campos = [];
    foreach ((array) $record->get('fields') as $id => $c) {
        $campos[] = suds_planner_crm_campo($c['id'] ?? $id, $c['title'] ?? '', $c['type'] ?? '', $c['value'] ?? '');
    }
    suds_planner_crm_envio('elementor', (string) $record->get_form_settings('id'), (string) $record->get_form_settings('form_name'), $campos);
}, 20);

// Contact Form 7
add_action('wpcf7_mail_sent', function ($cf) {
    if (!class_exists('WPCF7_Submission') || !($sub = WPCF7_Submission::get_instance())) { return; }
    $tipos = [];
    if (method_exists($cf, 'scan_form_tags')) {
        foreach ((array) $cf->scan_form_tags() as $tag) { if (!empty($tag->name)) { $tipos[$tag->name] = $tag->basetype; } }
    }
    $campos = [];
    foreach ((array) $sub->get_posted_data() as $k => $v) {
        $campos[] = suds_planner_crm_campo($k, $k, $tipos[$k] ?? '', $v);
    }
    suds_planner_crm_envio('cf7', (string) $cf->id(), (string) $cf->title(), $campos);
});

// WPForms
add_action('wpforms_process_complete', function ($fields, $entry, $form_data) {
    $campos = [];
    foreach ((array) $fields as $id => $c) {
        $campos[] = suds_planner_crm_campo('campo_' . ($c['id'] ?? $id), $c['name'] ?? '', $c['type'] ?? '', $c['value'] ?? '');
    }
    suds_planner_crm_envio('wpforms', (string) ($form_data['id'] ?? ''), (string) ($form_data['settings']['form_title'] ?? ''), $campos);
}, 20, 3);

// Gravity Forms
add_action('gform_after_submission', function ($entry, $form) {
    $campos = [];
    foreach ((array) ($form['fields'] ?? []) as $f) {
        $id = is_object($f) ? $f->id : ($f['id'] ?? '');
        $tipo = is_object($f) ? $f->type : ($f['type'] ?? '');
        $rot = is_object($f) ? $f->label : ($f['label'] ?? '');
        $sub = is_object($f) ? $f->inputs : ($f['inputs'] ?? null);
        if (is_array($sub) && $sub) {
            $v = [];
            foreach ($sub as $i) { $x = $entry[(string) ($i['id'] ?? '')] ?? ''; if ($x !== '') { $v[] = $x; } }
        } else {
            $v = $entry[(string) $id] ?? '';
        }
        $campos[] = suds_planner_crm_campo('campo_' . $id, $rot, $tipo, $v);
    }
    suds_planner_crm_envio('gravity', (string) ($form['id'] ?? ''), (string) ($form['title'] ?? ''), $campos);
}, 20, 2);

// Fluent Forms (os dados vêm do formulário serializado: a origem está neles)
$suds_planner_crm_fluent = function ($entry_id, $dados, $form) {
    $dados = is_array($dados) ? $dados : [];
    $campos = [];
    foreach ($dados as $k => $v) {
        if (is_array($v) && !isset($v[0])) {         // nome em partes (first_name, last_name...)
            foreach ($v as $k2 => $v2) { $campos[] = suds_planner_crm_campo($k . '.' . $k2, $k2, $k2, $v2); }
            continue;
        }
        $campos[] = suds_planner_crm_campo($k, $k, '', $v);
    }
    suds_planner_crm_envio('fluent', (string) (is_object($form) ? $form->id : ''), (string) (is_object($form) ? $form->title : ''), $campos,
                           $dados['suds_origem'] ?? null);
};
add_action('fluentform/submission_inserted', $suds_planner_crm_fluent, 20, 3);
add_action('fluentform_submission_inserted', $suds_planner_crm_fluent, 20, 3);

// Forminator (nome do campo: email-1, phone-1, name-1...)
add_action('forminator_custom_form_submit_before_set_fields', function ($entry, $form_id, $dados) {
    $campos = [];
    foreach ((array) $dados as $c) {
        if (!is_array($c) || !isset($c['name'])) { continue; }
        $campos[] = suds_planner_crm_campo($c['name'], $c['name'], preg_replace('/-\d+$/', '', (string) $c['name']), $c['value'] ?? '');
    }
    suds_planner_crm_envio('forminator', (string) $form_id, (string) get_the_title((int) $form_id), $campos);
}, 20, 3);

// phpcs:enable WordPress.Security.NonceVerification.Missing

// ---------- formulários do site (para a lista do Planner) ----------

/** Formulários do Elementor dentro das páginas (widget form): id do elemento e nome do formulário. */
function suds_planner_crm_elementor() {
    global $wpdb;
    $out = [];
    $rows = $wpdb->get_results("SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_elementor_data' AND p.post_status IN ('publish', 'private', 'draft') AND p.post_type <> 'revision' AND m.meta_value LIKE '%\"widgetType\":\"form\"%' LIMIT 300", ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- leitura do Planner, sem cache
    foreach ((array) $rows as $r) {
        $data = json_decode((string) $r['meta_value'], true);
        if (!is_array($data)) { continue; }
        $anda = function ($els) use (&$anda, &$out, $r) {
            foreach ((array) $els as $el) {
                if (!is_array($el)) { continue; }
                if (($el['widgetType'] ?? '') === 'form' && !empty($el['id'])) {
                    $out[suds_planner_crm_chave('elementor', $el['id'])] = ['ferramenta' => 'elementor', 'form_id' => (string) $el['id'],
                        'nome' => (string) ($el['settings']['form_name'] ?? 'Formulário'), 'pagina' => (string) get_permalink((int) $r['post_id'])];
                }
                if (!empty($el['elements'])) { $anda($el['elements']); }
            }
        };
        $anda($data);
    }
    return $out;
}

function suds_planner_crm_formularios() {
    $out = [];
    $pt = function ($tipo, $ferramenta) use (&$out) {
        if (!post_type_exists($tipo)) { return; }
        foreach (get_posts(['post_type' => $tipo, 'post_status' => 'publish', 'numberposts' => 200, 'orderby' => 'title', 'order' => 'ASC']) as $p) {
            $out[suds_planner_crm_chave($ferramenta, $p->ID)] = ['ferramenta' => $ferramenta, 'form_id' => (string) $p->ID, 'nome' => $p->post_title, 'pagina' => ''];
        }
    };
    $pt('wpcf7_contact_form', 'cf7');
    $pt('wpforms', 'wpforms');
    $pt('forminator_forms', 'forminator');
    if (class_exists('GFAPI')) {
        foreach ((array) GFAPI::get_forms() as $f) {
            $out[suds_planner_crm_chave('gravity', $f['id'])] = ['ferramenta' => 'gravity', 'form_id' => (string) $f['id'], 'nome' => (string) $f['title'], 'pagina' => ''];
        }
    }
    global $wpdb;
    $ff = $wpdb->prefix . 'fluentform_forms';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $ff)) === $ff) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabela do Fluent Forms
        foreach ((array) $wpdb->get_results("SELECT id, title FROM {$ff} WHERE status = 'published' LIMIT 200", ARRAY_A) as $f) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela do Fluent Forms
            $out[suds_planner_crm_chave('fluent', $f['id'])] = ['ferramenta' => 'fluent', 'form_id' => (string) $f['id'], 'nome' => (string) $f['title'], 'pagina' => ''];
        }
    }
    if (defined('ELEMENTOR_PRO_VERSION')) { $out += suds_planner_crm_elementor(); }
    $vistos = get_option('suds_planner_crm_vistos', []);
    foreach (is_array($vistos) ? $vistos : [] as $k => $v) {
        $out[$k] = array_merge($out[$k] ?? [], ['ferramenta' => $v['ferramenta'] ?? '', 'form_id' => $v['form_id'] ?? '',
            'nome' => ($out[$k]['nome'] ?? '') ?: ($v['nome'] ?? ''), 'pagina' => ($v['pagina'] ?? '') ?: ($out[$k]['pagina'] ?? ''),
            'ultimo' => $v['ultimo'] ?? '', 'envios' => (int) ($v['envios'] ?? 0), 'campos' => $v['campos'] ?? []]);
    }
    $ligados = suds_planner_crm_ligados();
    $lista = [];
    foreach ($out as $k => $f) {
        $lista[] = array_merge(['chave' => $k, 'ultimo' => '', 'envios' => 0, 'campos' => []], $f, ['ligado' => in_array($k, $ligados, true)]);
    }
    return $lista;
}

// ---------- REST (token) ----------
add_action('rest_api_init', function () {
    register_rest_route('suds/v1', '/crm', ['methods' => 'GET', 'permission_callback' => 'suds_planner_check_token',
        'callback' => function () {
            global $wpdb;
            $t = suds_planner_crm_tabela();
            return ['ok' => true, 'version' => SUDS_PLANNER_VERSION, 'site' => home_url('/'), 'ligados' => suds_planner_crm_ligados(),
                    'ultimo_id' => (int) $wpdb->get_var("SELECT MAX(id) FROM {$t}"), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabela propria
                    'formularios' => suds_planner_crm_formularios()];
        }]);
    register_rest_route('suds/v1', '/crm/config', ['methods' => 'POST', 'permission_callback' => 'suds_planner_check_token',
        'callback' => function (WP_REST_Request $req) {
            $l = $req->get_param('formularios');
            if (!is_array($l)) { return new WP_Error('suds_crm', 'formularios: lista das chaves', ['status' => 400]); }
            $l = array_values(array_unique(array_filter(array_map(function ($k) {
                return is_string($k) && preg_match('/^[a-z0-9_]+:[A-Za-z0-9_\-]+$/', $k) ? substr($k, 0, 90) : '';
            }, array_slice($l, 0, 200)))));
            update_option('suds_planner_crm_forms', $l, false);
            if (function_exists('suds_planner_webp_limpa_cache')) { suds_planner_webp_limpa_cache(); }   // o script da origem entra nas páginas guardadas
            return ['ok' => true, 'ligados' => $l];
        }]);
    register_rest_route('suds/v1', '/crm/envios', ['methods' => 'GET', 'permission_callback' => 'suds_planner_check_token',
        'callback' => function (WP_REST_Request $req) {
            global $wpdb;
            $t = suds_planner_crm_tabela();
            $depois = max(0, (int) $req->get_param('depois'));
            $lim = min(200, max(1, (int) ($req->get_param('limite') ?: 100)));
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$t} WHERE id > %d ORDER BY id LIMIT %d", $depois, $lim + 1), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria ($wpdb->prefix + nome fixo)
            $rows = (array) $rows;
            $mais = count($rows) > $lim;
            return ['ok' => true, 'envios' => array_map('suds_planner_crm_saida', array_slice($rows, 0, $lim)), 'mais' => $mais];
        }]);
});
