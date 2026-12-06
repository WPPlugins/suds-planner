<?php
/**
 * SUDS Planner: feed de avaliações 5 estrelas do Google no site (1.15, pedido do Gustavo em 04/12/2026).
 * - O Planner manda uma vez por dia (POST /wp-json/suds/v1/avaliacoes, token) as avaliações de 5 estrelas COM texto das
 *   unidades do Google do cliente (Perfil da Empresa, mais novas primeiro) e a nota e o total oficiais somados. O site
 *   guarda numa opção (sem autoload) e não fala com o Google: nenhuma chave do Google no site.
 * - O que aparece é automático: passa pelos filtros (texto mínimo, idade máxima, palavras bloqueadas sem diferença de
 *   acento ou maiúscula) e pelas ocultas. Ocultar não mexe no Google; fica guardado pelo id da avaliação, então o envio
 *   do dia seguinte não traz de volta.
 * - Shortcode [suds_avaliacoes] (atributos quantas, titulo, nota="nao", unidade="nao") ou suds_planner_avaliacoes_html()
 *   no tema. Cards num trilho horizontal (rolagem com encaixe, setas no computador, arrastar no celular), com a nota e
 *   o total do Google em cima e o link "Ver todas no Google".
 * - Administrador logado vê "Ocultar" em cada card (REST suds/v1/avaliacoes/ocultar, cookie + nonce); a lista completa,
 *   com o motivo de cada uma estar fora e o desfazer, fica em Configurações → SUDS Planner → Avaliações do Google.
 * - Sem schema Review/AggregateRating: avaliação que o próprio negócio publica sobre si não ganha estrelas no Google.
 */
if (!defined('ABSPATH')) { exit; }

define('SUDS_PLANNER_AVAL_DADOS', 'suds_planner_aval_dados');
define('SUDS_PLANNER_AVAL_OCULTAS', 'suds_planner_aval_ocultas');
define('SUDS_PLANNER_AVAL_MAX', 200);

function suds_planner_aval_padrao() {
    return ['ligado' => '1', 'quantas' => 12, 'min' => 60, 'meses' => 18, 'titulo' => '', 'nota' => '1', 'unidade' => '1',
            'link' => '', 'bloqueadas' => "preço\npreco\nvalor\nbarato\ndesconto\npromoção\nR$\nresultado\ncurou\ncura\nsumiu\nantes e depois\ngarantido\nmilagre"];
}

function suds_planner_aval_cfg($k = null) {
    $c = get_option('suds_planner_aval_cfg', []);
    $c = array_merge(suds_planner_aval_padrao(), is_array($c) ? $c : []);
    return $k === null ? $c : ($c[$k] ?? null);
}

function suds_planner_aval_sanitizar_cfg($v) {
    $v = is_array($v) ? $v : [];
    $p = suds_planner_aval_padrao();
    $int = function ($x, $min, $max, $pad) { $x = is_numeric($x) ? (int) $x : $pad; return max($min, min($max, $x)); };
    $link = isset($v['link']) ? esc_url_raw(trim((string) $v['link'])) : '';
    return ['ligado' => empty($v['ligado']) ? '0' : '1', 'nota' => empty($v['nota']) ? '0' : '1', 'unidade' => empty($v['unidade']) ? '0' : '1',
            'quantas' => $int($v['quantas'] ?? null, 3, 30, $p['quantas']), 'min' => $int($v['min'] ?? null, 0, 400, $p['min']),
            'meses' => $int($v['meses'] ?? null, 1, 24, $p['meses']),
            'titulo' => mb_substr(sanitize_text_field((string) ($v['titulo'] ?? '')), 0, 120),
            'link' => preg_match('#^https://#', $link) ? $link : '',
            'bloqueadas' => mb_substr(sanitize_textarea_field((string) ($v['bloqueadas'] ?? '')), 0, 3000)];
}

add_action('admin_init', function () {
    register_setting('suds_planner', 'suds_planner_aval_cfg', ['sanitize_callback' => 'suds_planner_aval_sanitizar_cfg', 'default' => []]);
});

// ---------- dados ----------

function suds_planner_aval_dados() {
    $d = get_option(SUDS_PLANNER_AVAL_DADOS, []);
    $vazio = ['avaliacoes' => [], 'nota' => null, 'total' => 0, 'unidades' => [], 'recebido' => ''];
    return is_array($d) ? array_merge($vazio, $d) : $vazio;
}

/** Chave para comparar unidades: 'Santo André', 'santo-andre' e 'SANTO ANDRE' são a mesma. */
function suds_planner_aval_chave_unidade($u) {
    return preg_replace('/[^a-z0-9]+/', '', mb_strtolower(remove_accents(trim((string) $u))));
}

/** Nota, total e link do Google de uma unidade (1.16), ou null. */
function suds_planner_aval_unidade($de) {
    $k = suds_planner_aval_chave_unidade($de);
    if ($k === '') { return null; }
    foreach (suds_planner_aval_dados()['unidades'] as $u) {
        if (suds_planner_aval_chave_unidade($u['unidade']) === $k) { return $u; }
    }
    return null;
}

function suds_planner_aval_ocultas() {
    $o = get_option(SUDS_PLANNER_AVAL_OCULTAS, []);
    return is_array($o) ? $o : [];
}

function suds_planner_aval_limpa_item($r) {
    if (!is_array($r)) { return null; }
    $id = isset($r['id']) ? preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $r['id']) : '';
    $texto = isset($r['texto']) ? trim(sanitize_textarea_field((string) $r['texto'])) : '';
    if ($id === '' || $texto === '' || (int) ($r['nota'] ?? 0) !== 5) { return null; }
    $link = isset($r['link']) ? esc_url_raw((string) $r['link']) : '';
    $data = isset($r['data']) ? sanitize_text_field((string) $r['data']) : '';
    return ['id' => substr($id, 0, 200), 'nome' => mb_substr(sanitize_text_field((string) ($r['nome'] ?? '')), 0, 120) ?: 'Cliente do Google',
            'texto' => mb_substr($texto, 0, 1500), 'data' => strtotime($data) ? gmdate('c', strtotime($data)) : '',
            'unidade' => mb_substr(sanitize_text_field((string) ($r['unidade'] ?? '')), 0, 120),
            'link' => preg_match('#^https://#', $link) ? $link : ''];
}

/** A coluna das opções não guarda emoji (utf8 de 3 bytes ou latin1, comum em sites antigos): o banco recusaria a gravação
 * inteira por um emoji numa avaliação. Aí o emoji vai como entidade HTML (&#x1f488;), como o próprio WordPress faz com o
 * conteúdo dos posts; esc_html não codifica de novo e o navegador mostra o emoji. */
function suds_planner_aval_sem_emoji() {
    global $wpdb;
    if (!function_exists('wp_encode_emoji') || !isset($wpdb) || !is_object($wpdb) || !method_exists($wpdb, 'get_col_charset')) { return false; }
    $c = $wpdb->get_col_charset($wpdb->options, 'option_value');
    return is_string($c) && $c !== '' && $c !== 'utf8mb4';
}

/** Grava o que o Planner mandou. Devolve quantas chegaram e quantas passam nos filtros. */
function suds_planner_aval_receber($body) {
    $itens = [];
    foreach (array_slice(is_array($body['avaliacoes'] ?? null) ? $body['avaliacoes'] : [], 0, SUDS_PLANNER_AVAL_MAX) as $r) {
        $x = suds_planner_aval_limpa_item($r);
        if ($x) { $itens[$x['id']] = $x; }
    }
    $nota = isset($body['nota']) && is_numeric($body['nota']) ? max(0, min(5, round((float) $body['nota'], 2))) : null;
    $unidades = [];
    foreach (array_slice(is_array($body['por_unidade'] ?? null) ? $body['por_unidade'] : [], 0, 50) as $u) {
        $nome = is_array($u) ? mb_substr(sanitize_text_field((string) ($u['unidade'] ?? '')), 0, 120) : '';
        if ($nome === '') { continue; }
        $link = esc_url_raw((string) ($u['link'] ?? ''));
        $unidades[] = ['unidade' => $nome, 'nota' => isset($u['nota']) && is_numeric($u['nota']) ? max(0, min(5, round((float) $u['nota'], 2))) : null,
                       'total' => max(0, (int) ($u['total'] ?? 0)), 'link' => strpos($link, 'https://') === 0 ? $link : ''];
    }
    if (suds_planner_aval_sem_emoji()) {   // 1.16.1: tabela de opções antiga recusaria a gravação inteira por um emoji
        foreach ($itens as &$x) { foreach (['nome', 'texto', 'unidade'] as $k) { $x[$k] = wp_encode_emoji($x[$k]); } }
        unset($x);
        foreach ($unidades as &$x) { $x['unidade'] = wp_encode_emoji($x['unidade']); }
        unset($x);
    }
    $d = ['avaliacoes' => array_values($itens), 'nota' => $nota, 'total' => max(0, (int) ($body['total'] ?? 0)),
          'unidades' => $unidades, 'recebido' => gmdate('c')];
    update_option(SUDS_PLANNER_AVAL_DADOS, $d, false);
    if (get_option(SUDS_PLANNER_AVAL_DADOS) != $d) {   // o banco recusou (o WordPress segue com o valor antigo): o Planner vê o erro, não "recebidas"
        return ['erro' => 'o banco do site recusou gravar as avaliações (veja o charset da tabela de opções)'];
    }
    // a oculta que saiu do envio (apagada no Google ou fora da janela) deixa de ocupar a lista
    $ocultas = suds_planner_aval_ocultas();
    $sobra = array_intersect_key($ocultas, $itens);
    if (count($sobra) !== count($ocultas)) { update_option(SUDS_PLANNER_AVAL_OCULTAS, $sobra, false); }
    suds_planner_aval_limpa_cache();
    return ['recebidas' => count($d['avaliacoes']), 'visiveis' => count(suds_planner_aval_visiveis(0))];
}

// ---------- filtros ----------

function suds_planner_aval_normaliza($t) {
    return mb_strtolower(remove_accents((string) $t));
}

function suds_planner_aval_termos() {
    $out = [];
    foreach (preg_split('/[\r\n,;]+/', (string) suds_planner_aval_cfg('bloqueadas')) as $t) {
        $t = trim(suds_planner_aval_normaliza($t));
        if ($t !== '') { $out[] = $t; }
    }
    return array_values(array_unique($out));
}

/** Por que a avaliação está fora do feed ('' = aparece). */
function suds_planner_aval_motivo($r, $ocultas = null, $termos = null) {
    $ocultas = $ocultas === null ? suds_planner_aval_ocultas() : $ocultas;
    if (isset($ocultas[$r['id']])) { return 'oculta'; }
    if (mb_strlen($r['texto']) < (int) suds_planner_aval_cfg('min')) { return 'texto curto'; }
    $quando = $r['data'] ? strtotime($r['data']) : 0;
    if ($quando && $quando < strtotime('-' . (int) suds_planner_aval_cfg('meses') . ' months')) { return 'antiga'; }
    $txt = suds_planner_aval_normaliza($r['texto']);
    foreach ($termos === null ? suds_planner_aval_termos() : $termos as $t) {
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($t, '/') . '(?![\p{L}\p{N}])/u', $txt)) { return 'palavra: ' . $t; }
    }
    return '';
}

/** As que aparecem, mais novas primeiro (0 = todas); $de = só as de uma unidade (nome ou slug). */
function suds_planner_aval_visiveis($quantas = null, $de = '') {
    $quantas = $quantas === null ? (int) suds_planner_aval_cfg('quantas') : (int) $quantas;
    $ocultas = suds_planner_aval_ocultas();
    $termos = suds_planner_aval_termos();
    $k = suds_planner_aval_chave_unidade($de);
    $out = [];
    foreach (suds_planner_aval_dados()['avaliacoes'] as $r) {
        if ($k !== '' && suds_planner_aval_chave_unidade($r['unidade']) !== $k) { continue; }
        if (suds_planner_aval_motivo($r, $ocultas, $termos) === '') { $out[] = $r; }
        if ($quantas > 0 && count($out) >= $quantas) { break; }
    }
    return $out;
}

function suds_planner_aval_ocultar($id, $ocultar = true) {
    $id = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $id);
    if ($id === '') { return false; }
    $o = suds_planner_aval_ocultas();
    if ($ocultar) { $o[$id] = gmdate('c'); } else { unset($o[$id]); }
    update_option(SUDS_PLANNER_AVAL_OCULTAS, $o, false);
    suds_planner_aval_limpa_cache();
    return true;
}

/** Cache de página dos plugins conhecidos: o feed muda sem o post mudar. */
function suds_planner_aval_limpa_cache() {
    if (function_exists('rocket_clean_domain')) { rocket_clean_domain(); }
    if (function_exists('wp_cache_clear_cache')) { wp_cache_clear_cache(); }
    if (function_exists('w3tc_flush_all')) { w3tc_flush_all(); }
    if (class_exists('LiteSpeed_Cache_API') && method_exists('LiteSpeed_Cache_API', 'purge_all')) { LiteSpeed_Cache_API::purge_all(); }
    do_action('litespeed_purge_all');
    if (isset($GLOBALS['wp_fastest_cache']) && method_exists($GLOBALS['wp_fastest_cache'], 'deleteCache')) { $GLOBALS['wp_fastest_cache']->deleteCache(true); }
}

// ---------- REST ----------

add_action('rest_api_init', function () {
    register_rest_route('suds/v1', '/avaliacoes', [
        ['methods' => 'POST', 'permission_callback' => 'suds_planner_check_token',
         'callback' => function (WP_REST_Request $req) {
             $b = $req->get_json_params();
             $r = suds_planner_aval_receber(is_array($b) ? $b : []);
             if (!empty($r['erro'])) { return new WP_Error('suds_aval_banco', $r['erro'], ['status' => 500]); }
             return array_merge(['ok' => true, 'version' => SUDS_PLANNER_VERSION], $r);
         }],
        ['methods' => 'GET', 'permission_callback' => 'suds_planner_check_token',
         'callback' => function () {
             $d = suds_planner_aval_dados();
             return ['ok' => true, 'version' => SUDS_PLANNER_VERSION, 'recebido' => $d['recebido'], 'recebidas' => count($d['avaliacoes']),
                     'visiveis' => count(suds_planner_aval_visiveis(0)), 'ocultas' => array_keys(suds_planner_aval_ocultas())];
         }],
    ]);
    // botão "Ocultar" do card: administrador logado (cookie + nonce wp_rest)
    register_rest_route('suds/v1', '/avaliacoes/ocultar', ['methods' => 'POST',
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'callback' => function (WP_REST_Request $req) {
            $ok = suds_planner_aval_ocultar((string) $req->get_param('id'), $req->get_param('mostrar') ? false : true);
            return $ok ? ['ok' => true] : new WP_Error('suds_aval', 'avaliação inválida', ['status' => 400]);
        }]);
});

// ---------- no site ----------

add_action('init', function () {
    $dir = plugin_dir_url(SUDS_PLANNER_FILE) . 'assets/';
    wp_register_style('suds-planner-avaliacoes', $dir . 'avaliacoes.css', [], SUDS_PLANNER_VERSION);
    wp_register_script('suds-planner-avaliacoes', $dir . 'avaliacoes.js', [], SUDS_PLANNER_VERSION, true);
    add_shortcode('suds_avaliacoes', function ($atts) {
        $a = shortcode_atts(['quantas' => '', 'titulo' => null, 'nota' => '', 'unidade' => '', 'de' => ''], $atts, 'suds_avaliacoes');
        return suds_planner_avaliacoes_html(['quantas' => $a['quantas'] !== '' ? (int) $a['quantas'] : null, 'titulo' => $a['titulo'], 'de' => $a['de'],
            'nota' => $a['nota'] === '' ? null : !in_array(strtolower($a['nota']), ['nao', 'não', '0', 'false', 'no'], true),
            'unidade' => $a['unidade'] === '' ? null : !in_array(strtolower($a['unidade']), ['nao', 'não', '0', 'false', 'no'], true)]);
    });
});

function suds_planner_aval_quando($iso) {
    $t = $iso ? strtotime($iso) : 0;
    if (!$t) { return ''; }
    $dias = (time() - $t) / DAY_IN_SECONDS;
    if ($dias < 1) { return 'hoje'; }
    if ($dias < 2) { return 'ontem'; }
    if ($dias < 7) { return 'há ' . (int) $dias . ' dias'; }
    if ($dias < 30) { $n = (int) floor($dias / 7); return $n === 1 ? 'há 1 semana' : "há {$n} semanas"; }
    if ($dias < 365) { $n = (int) floor($dias / 30); return $n === 1 ? 'há 1 mês' : "há {$n} meses"; }
    $n = (int) floor($dias / 365);
    return $n === 1 ? 'há 1 ano' : "há {$n} anos";
}

function suds_planner_aval_estrelas($rotulo = '5 de 5 estrelas') {
    $e = '<svg viewBox="0 0 20 20" aria-hidden="true" focusable="false"><path d="M10 1.6l2.6 5.3 5.8.8-4.2 4.1 1 5.8L10 14.9l-5.2 2.7 1-5.8L1.6 7.7l5.8-.8z"/></svg>';
    return '<span class="suds-aval-estrelas" role="img" aria-label="' . esc_attr($rotulo) . '">' . str_repeat($e, 5) . '</span>';
}

function suds_planner_aval_google() {
    return '<svg class="suds-aval-g" viewBox="0 0 48 48" aria-hidden="true" focusable="false"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.6 5.4 2.6 13.2l7.9 6.2C12.4 13.7 17.7 9.5 24 9.5z"/><path fill="#4285F4" d="M46.1 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.4c-.5 2.9-2.2 5.3-4.6 6.9l7.4 5.8c4.3-4 6.9-9.9 6.9-17.2z"/><path fill="#FBBC05" d="M10.5 28.6c-.5-1.4-.8-3-.8-4.6s.3-3.2.8-4.6l-7.9-6.2C1 16.6 0 20.2 0 24s1 7.4 2.6 10.8l7.9-6.2z"/><path fill="#34A853" d="M24 48c6.5 0 11.9-2.1 15.9-5.8l-7.4-5.8c-2.1 1.4-4.8 2.3-8.5 2.3-6.3 0-11.6-4.2-13.5-9.9l-7.9 6.2C6.6 42.6 14.6 48 24 48z"/></svg>';
}

/** HTML do feed (vazio quando desligado ou sem avaliação visível). */
function suds_planner_avaliacoes_html($args = []) {
    if (suds_planner_aval_cfg('ligado') !== '1') { return ''; }
    $quantas = isset($args['quantas']) && $args['quantas'] ? max(1, min(30, (int) $args['quantas'])) : null;
    $de = isset($args['de']) ? trim((string) $args['de']) : '';
    $itens = suds_planner_aval_visiveis($quantas, $de);
    if (!$itens) { return ''; }
    $d = suds_planner_aval_dados();
    if ($de !== '') {   // feed de uma unidade: a nota, o total e o link são os dela
        $u = suds_planner_aval_unidade($de) ?: ['nota' => null, 'total' => 0, 'link' => ''];
        $d = array_merge($d, ['nota' => $u['nota'], 'total' => $u['total']]);
    }
    $titulo = isset($args['titulo']) && $args['titulo'] !== null ? (string) $args['titulo'] : (string) suds_planner_aval_cfg('titulo');
    $com_nota = isset($args['nota']) && $args['nota'] !== null ? (bool) $args['nota'] : suds_planner_aval_cfg('nota') === '1';
    $com_unidade = isset($args['unidade']) && $args['unidade'] !== null ? (bool) $args['unidade'] : ($de === '' && suds_planner_aval_cfg('unidade') === '1');
    $link = $de !== '' ? (string) ($u['link'] ?? '') : (string) suds_planner_aval_cfg('link');
    if ($link === '') { $link = (string) ($itens[0]['link'] ?? ''); }
    $admin = current_user_can('manage_options');
    wp_enqueue_style('suds-planner-avaliacoes');
    wp_enqueue_script('suds-planner-avaliacoes');
    if ($admin) {
        wp_add_inline_script('suds-planner-avaliacoes', 'var sudsAval = ' . wp_json_encode(['rest' => esc_url_raw(rest_url('suds/v1/avaliacoes/ocultar')),
            'nonce' => wp_create_nonce('wp_rest')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
    }
    $h = '<section class="suds-aval" aria-label="' . esc_attr($titulo !== '' ? $titulo : 'Avaliações no Google') . '">';
    if ($titulo !== '' || ($com_nota && $d['nota'])) {
        $h .= '<div class="suds-aval-topo">';
        if ($titulo !== '') { $h .= '<h2 class="suds-aval-titulo">' . esc_html($titulo) . '</h2>'; }
        if ($com_nota && $d['nota']) {
            $nota = number_format((float) $d['nota'], 1, ',', '');
            $h .= '<p class="suds-aval-resumo">' . suds_planner_aval_google() . '<strong>' . esc_html($nota) . '</strong>'
                . suds_planner_aval_estrelas($nota . ' de 5 estrelas no Google')
                . ($d['total'] ? '<span>' . esc_html(number_format_i18n((int) $d['total'])) . ' avaliações no Google</span>' : '')
                . ($link ? '<a href="' . esc_url($link) . '" target="_blank" rel="noopener">Ver todas</a>' : '') . '</p>';
        }
        $h .= '</div>';
    }
    $h .= '<div class="suds-aval-janela"><button type="button" class="suds-aval-seta suds-aval-ant" aria-label="Avaliações anteriores" hidden>&#8249;</button>'
        . '<ul class="suds-aval-trilho" tabindex="0">';
    foreach ($itens as $r) {
        $nome = $r['nome'];
        $ini = mb_strtoupper(mb_substr(trim(html_entity_decode($nome, ENT_QUOTES, 'UTF-8')), 0, 1));
        $meta = array_filter([$com_unidade ? $r['unidade'] : '', suds_planner_aval_quando($r['data'])]);
        $h .= '<li class="suds-aval-card" data-id="' . esc_attr($r['id']) . '">' . suds_planner_aval_estrelas()
            . '<blockquote class="suds-aval-texto"><p>' . nl2br(esc_html($r['texto'])) . '</p></blockquote>'
            . '<button type="button" class="suds-aval-mais" hidden>Ler mais</button>'
            . '<footer class="suds-aval-autor"><span class="suds-aval-ini" aria-hidden="true">' . esc_html($ini) . '</span>'
            . '<span><cite>' . esc_html($nome) . '</cite>' . ($meta ? '<small>' . esc_html(implode(' · ', $meta)) . '</small>' : '') . '</span>'
            . suds_planner_aval_google() . '</footer>'
            . ($admin ? '<button type="button" class="suds-aval-ocultar" title="Só administradores veem este botão">Ocultar</button>' : '')
            . '</li>';
    }
    $h .= '</ul><button type="button" class="suds-aval-seta suds-aval-prox" aria-label="Próximas avaliações" hidden>&#8250;</button></div></section>';
    return $h;
}

// ---------- configurações (Configurações → SUDS Planner) ----------

function suds_planner_aval_config_html() {
    $c = suds_planner_aval_cfg();
    $d = suds_planner_aval_dados();
    $n = 'suds_planner_aval_cfg';
    ?>
    <h2 id="suds-avaliacoes">Avaliações do Google</h2>
    <p>O Planner manda uma vez por dia as avaliações de 5 estrelas com texto das unidades do Google. Use o shortcode
      <code>[suds_avaliacoes]</code> onde o feed deve aparecer; só as de uma unidade, com a nota dela:
      <code>[suds_avaliacoes de="Nome da unidade"]</code>.
      <?php echo $d['recebido'] ? esc_html(sprintf('Último envio: %s, %d avaliações (%d aparecem).', wp_date('d/m/Y H:i', strtotime($d['recebido'])), count($d['avaliacoes']), count(suds_planner_aval_visiveis(0)))) : 'O Planner ainda não mandou avaliações.'; ?></p>
    <table class="form-table" role="presentation">
      <tr><th scope="row">Feed</th><td><input type="hidden" name="<?php echo $n; ?>[ligado]" value="0" />
        <label><input type="checkbox" name="<?php echo $n; ?>[ligado]" value="1" <?php checked($c['ligado'], '1'); ?> /> Mostrar o feed onde estiver o shortcode</label></td></tr>
      <tr><th scope="row"><label for="suds_aval_quantas">Quantas aparecem</label></th>
        <td><input type="number" min="3" max="30" id="suds_aval_quantas" name="<?php echo $n; ?>[quantas]" value="<?php echo esc_attr($c['quantas']); ?>" class="small-text" />
        <p class="description">As mais novas que passam nos filtros.</p></td></tr>
      <tr><th scope="row"><label for="suds_aval_min">Texto mínimo</label></th>
        <td><input type="number" min="0" max="400" id="suds_aval_min" name="<?php echo $n; ?>[min]" value="<?php echo esc_attr($c['min']); ?>" class="small-text" /> caracteres</td></tr>
      <tr><th scope="row"><label for="suds_aval_meses">Mais antigas que</label></th>
        <td><input type="number" min="1" max="24" id="suds_aval_meses" name="<?php echo $n; ?>[meses]" value="<?php echo esc_attr($c['meses']); ?>" class="small-text" /> meses ficam de fora</td></tr>
      <tr><th scope="row"><label for="suds_aval_bloq">Palavras bloqueadas</label></th>
        <td><textarea id="suds_aval_bloq" name="<?php echo $n; ?>[bloqueadas]" rows="6" class="large-text code"><?php echo esc_textarea($c['bloqueadas']); ?></textarea>
        <p class="description">Uma por linha (palavra ou expressão inteira, sem diferença de acento ou maiúscula). A avaliação que tiver uma delas não aparece.</p></td></tr>
      <tr><th scope="row"><label for="suds_aval_titulo">Título</label></th>
        <td><input type="text" id="suds_aval_titulo" name="<?php echo $n; ?>[titulo]" value="<?php echo esc_attr($c['titulo']); ?>" class="regular-text" placeholder="sem título" /></td></tr>
      <tr><th scope="row">Mostrar</th><td>
        <input type="hidden" name="<?php echo $n; ?>[nota]" value="0" /><label><input type="checkbox" name="<?php echo $n; ?>[nota]" value="1" <?php checked($c['nota'], '1'); ?> /> Nota e total do Google em cima</label><br />
        <input type="hidden" name="<?php echo $n; ?>[unidade]" value="0" /><label><input type="checkbox" name="<?php echo $n; ?>[unidade]" value="1" <?php checked($c['unidade'], '1'); ?> /> Unidade em cada avaliação</label></td></tr>
      <tr><th scope="row"><label for="suds_aval_link">Link "Ver todas"</label></th>
        <td><input type="url" id="suds_aval_link" name="<?php echo $n; ?>[link]" value="<?php echo esc_attr($c['link']); ?>" class="regular-text" placeholder="perfil da unidade da avaliação mais nova" /></td></tr>
    </table>
    <?php
}

add_action('admin_post_suds_aval_ocultar', function () {
    if (!current_user_can('manage_options')) { wp_die('sem permissão', 403); }
    check_admin_referer('suds_aval_ocultar');
    suds_planner_aval_ocultar(isset($_POST['id']) ? sanitize_text_field(wp_unslash((string) $_POST['id'])) : '', empty($_POST['mostrar']));
    wp_safe_redirect(admin_url('options-general.php?page=suds-planner#suds-avaliacoes-lista'));
    exit;
});

function suds_planner_aval_lista_html() {
    $d = suds_planner_aval_dados();
    if (!$d['avaliacoes']) { return; }
    $ocultas = suds_planner_aval_ocultas();
    $termos = suds_planner_aval_termos();
    $vis = array_column(suds_planner_aval_visiveis(), 'id');
    ?>
    <h2 id="suds-avaliacoes-lista">Avaliações recebidas</h2>
    <p>No feed = aparece agora (as <?php echo (int) suds_planner_aval_cfg('quantas'); ?> mais novas que passam nos filtros). Ocultar só tira do site; no Google nada muda.</p>
    <table class="widefat striped"><thead><tr><th>Avaliação</th><th style="width:16%">Unidade</th><th style="width:10%">Data</th><th style="width:16%">Situação</th><th style="width:9%"></th></tr></thead><tbody>
    <?php foreach ($d['avaliacoes'] as $r) :
        $m = suds_planner_aval_motivo($r, $ocultas, $termos);
        $sit = $m === '' ? (in_array($r['id'], $vis, true) ? '<b>No feed</b>' : 'Na reserva') : esc_html(ucfirst($m)); ?>
      <tr><td><b><?php echo esc_html($r['nome']); ?></b><br /><?php echo esc_html(mb_strimwidth(html_entity_decode($r['texto'], ENT_QUOTES, 'UTF-8'), 0, 260, '…')); ?></td>
        <td><?php echo esc_html($r['unidade']); ?></td><td><?php echo $r['data'] ? esc_html(wp_date('d/m/Y', strtotime($r['data']))) : ''; ?></td>
        <td><?php echo $sit; // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
        <td><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('suds_aval_ocultar'); ?>
          <input type="hidden" name="action" value="suds_aval_ocultar" /><input type="hidden" name="id" value="<?php echo esc_attr($r['id']); ?>" />
          <?php if (isset($ocultas[$r['id']])) : ?><input type="hidden" name="mostrar" value="1" /><button class="button button-small">Mostrar</button>
          <?php else : ?><button class="button button-small">Ocultar</button><?php endif; ?></form></td></tr>
    <?php endforeach; ?>
    </tbody></table>
    <?php
}
