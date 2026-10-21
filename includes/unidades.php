<?php
/**
 * SUDS Planner: unidades (1.7). Empresas com várias unidades (filiais, clínicas, lojas), cada uma com a sua página.
 * - Cada unidade tem a sua página. Nela o schema leva um negócio local (MedicalClinic, Dentist, HairSalon...) com nome,
 *   endereço, telefone, horário, coordenadas, mapa e perfil no Google, ligado à organização do site (parentOrganization);
 *   a página fala dele (about) e, na página inicial, a organização lista as unidades (subOrganization).
 * - Dados: os da caixa "Unidade (SUDS Planner)" na edição da página; campo vazio usa o que o Rank Math PRO guardou no
 *   schema da página (rank_math_schema_*, o tipo de negócio local, com %url%, %seo_title%... resolvidos).
 * - As unidades do Rank Math PRO são um tipo de conteúdo dele (rank_math_locations, "Locations", em /<base>/<unidade>/,
 *   ex.: /unidades/centro/). Sem o Rank Math PRO, o plugin registra o mesmo tipo, com a mesma base e os mesmos nomes:
 *   as páginas não somem e o modelo do Elementor continua valendo. Isso vale sempre que houver unidades salvas e
 *   ninguém mais registrar o tipo; o resto (schema, caixa) só com o SEO do plugin ligado.
 */
if (!defined('ABSPATH')) { exit; }

define('SUDS_PLANNER_UNIDADE_TIPOS', [
    'LocalBusiness' => 'Negócio local', 'MedicalClinic' => 'Clínica médica', 'MedicalBusiness' => 'Saúde (outros)',
    'Physician' => 'Consultório médico', 'Dentist' => 'Dentista', 'Optician' => 'Ótica', 'Pharmacy' => 'Farmácia',
    'HealthAndBeautyBusiness' => 'Saúde e beleza', 'BeautySalon' => 'Salão de beleza', 'HairSalon' => 'Cabeleireiro ou barbearia',
    'DaySpa' => 'Spa', 'ExerciseGym' => 'Academia', 'AutoRepair' => 'Oficina', 'AutomotiveBusiness' => 'Automotivo',
    'Store' => 'Loja', 'Restaurant' => 'Restaurante', 'ProfessionalService' => 'Serviço profissional', 'LegalService' => 'Advocacia',
    'AccountingService' => 'Contabilidade', 'RealEstateAgent' => 'Imobiliária',
]);
define('SUDS_PLANNER_UNIDADE_DIAS', ['seg' => 'Monday', 'ter' => 'Tuesday', 'qua' => 'Wednesday', 'qui' => 'Thursday', 'sex' => 'Friday',
                                     'sab' => 'Saturday', 'dom' => 'Sunday']);

// ---------- o tipo de conteúdo das unidades do Rank Math PRO ----------
function suds_planner_unidades_rm_existem() {
    $v = get_transient('suds_planner_unidades_rm');
    if ($v === '1' || $v === '0') { return $v === '1'; }
    global $wpdb;
    $tem = (bool) $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = %s LIMIT 1", 'rank_math_locations')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uma vez por dia (transient): o tipo dele pode nao estar registrado
    set_transient('suds_planner_unidades_rm', $tem ? '1' : '0', DAY_IN_SECONDS);
    return $tem;
}

// a base do endereço das unidades: a das configurações do plugin ou a que o Rank Math deixou (padrão dele: locations)
function suds_planner_unidades_base() {
    $b = suds_planner_seo_cfg('unidades_base');
    if ($b === '') {
        $o = get_option('rank-math-options-titles');
        $b = is_array($o) && !empty($o['locations_post_type_base']) && is_string($o['locations_post_type_base']) ? $o['locations_post_type_base'] : 'locations';
    }
    return trim(sanitize_title_with_dashes($b), '/') ?: 'locations';
}

add_action('init', function () {
    if (post_type_exists('rank_math_locations') || !suds_planner_unidades_rm_existem()) { return; }
    $o = get_option('rank-math-options-titles');
    $o = is_array($o) ? $o : [];
    $um = !empty($o['locations_post_type_label']) && is_string($o['locations_post_type_label']) ? $o['locations_post_type_label'] : 'Unidade';
    $varios = !empty($o['locations_post_type_plural_label']) && is_string($o['locations_post_type_plural_label']) ? $o['locations_post_type_plural_label'] : 'Unidades';
    $base = suds_planner_unidades_base();
    register_post_type('rank_math_locations', [
        'labels' => ['name' => $varios, 'singular_name' => $um, 'menu_name' => $varios, 'add_new_item' => 'Adicionar ' . mb_strtolower($um),
                     'edit_item' => 'Editar ' . mb_strtolower($um), 'all_items' => $varios],
        'public' => true, 'show_in_rest' => true, 'rest_base' => 'rank-math-locations', 'menu_icon' => 'dashicons-location',
        'has_archive' => false, 'hierarchical' => false, 'rewrite' => ['slug' => $base, 'with_front' => false],
        'supports' => ['title', 'editor', 'thumbnail', 'excerpt', 'revisions', 'custom-fields', 'elementor'],
    ]);
    $cat = !empty($o['locations_category_base']) && is_string($o['locations_category_base']) ? sanitize_title_with_dashes($o['locations_category_base']) : 'locations-category';
    if (!taxonomy_exists('rank_math_location_category')) {
        register_taxonomy('rank_math_location_category', 'rank_math_locations', ['hierarchical' => true, 'public' => true, 'show_in_rest' => true,
            'labels' => ['name' => 'Categorias de ' . mb_strtolower($varios), 'singular_name' => 'Categoria'], 'rewrite' => ['slug' => $cat, 'with_front' => false]]);
    }
    // primeira vez (ou base nova): as regras de endereço do WordPress passam a conhecer /<base>/<unidade>/
    if (get_option('suds_planner_unidades_regras') !== $base) {
        flush_rewrite_rules(false);
        update_option('suds_planner_unidades_regras', $base, false);
    }
}, 30);

// ---------- os dados de uma unidade ----------
// tipo de negócio local; o Service puro (o schema de serviço do Rank Math nas páginas de especialidade) não é unidade,
// os subtipos ProfessionalService, LegalService... são
function suds_planner_unidade_tipo_ok($t) {
    return is_string($t) && $t !== 'Service' && preg_match('/^[A-Za-z]{3,40}$/', $t) && (isset(SUDS_PLANNER_UNIDADE_TIPOS[$t]) || preg_match('/(Business|Clinic|Store|Service|Salon|Spa|Dentist|Physician|Pharmacy|Restaurant|Gym|Repair|Agent|Shop)$/', $t));
}

function suds_planner_unidade_var($s, $post) {
    if (!is_string($s) || strpos($s, '%') === false) { return is_string($s) ? $s : ''; }
    $troca = ['%url%' => (string) get_permalink($post), '%title%' => get_the_title($post), '%sitename%' => get_bloginfo('name'),
              '%seo_title%' => suds_planner_seo_valor($post, 'title')['valor'], '%seo_description%' => suds_planner_seo_valor($post, 'desc')['valor'],
              '%excerpt%' => suds_planner_seo_valor($post, 'desc')['valor']];
    return trim((string) preg_replace('/%[a-z_()]+%/i', '', strtr($s, $troca)));
}

// o que o Rank Math PRO guardou no schema da página (o primeiro schema de negócio local), já no formato do plugin
function suds_planner_unidade_rm($post) {
    if (!function_exists('suds_planner_seo_herda') || !suds_planner_seo_herda('rank_math')) { return []; }
    foreach ((array) get_post_meta($post->ID) as $k => $vals) {
        if (strpos((string) $k, 'rank_math_schema_') !== 0 || !isset($vals[0])) { continue; }
        $v = maybe_unserialize($vals[0]);
        if (!is_array($v)) { continue; }
        $tipo = (string) ($v['@type'] ?? substr((string) $k, 17));
        $end = isset($v['address']) && is_array($v['address']) ? $v['address'] : [];
        if (!suds_planner_unidade_tipo_ok($tipo) && empty($end['streetAddress'])) { continue; }
        $geo = isset($v['geo']) && is_array($v['geo']) ? $v['geo'] : [];
        $perfis = [];
        foreach ((array) ($v['sameAs'] ?? []) as $u) {
            if (is_string($u) && preg_match('#^https?://#', $u)) { $perfis[] = $u; }
        }
        $horas = [];
        foreach ((array) ($v['openingHoursSpecification'] ?? []) as $h) {
            if (!is_array($h) || empty($h['dayOfWeek'])) { continue; }
            $horas[] = ['dias' => array_values(array_filter((array) $h['dayOfWeek'], 'is_string')), 'abre' => (string) ($h['opens'] ?? ''), 'fecha' => (string) ($h['closes'] ?? '')];
        }
        $s = function ($x) use ($post) { return suds_planner_unidade_var(is_scalar($x) ? (string) $x : '', $post); };
        return array_filter([
            'tipo' => suds_planner_unidade_tipo_ok($tipo) ? $tipo : 'LocalBusiness', 'nome' => $s($v['name'] ?? ''), 'descricao' => $s($v['description'] ?? ''),
            'rua' => $s($end['streetAddress'] ?? ''), 'cidade' => $s($end['addressLocality'] ?? ''), 'estado' => $s($end['addressRegion'] ?? ''),
            'cep' => $s($end['postalCode'] ?? ''), 'pais' => $s($end['addressCountry'] ?? ''), 'tel' => $s($v['telephone'] ?? ''),
            'email' => $s($v['email'] ?? ''), 'preco' => $s($v['priceRange'] ?? ''), 'lat' => $s($geo['latitude'] ?? ''), 'lng' => $s($geo['longitude'] ?? ''),
            'mapa' => $s($v['hasMap'] ?? ''), 'perfil' => implode("\n", $perfis), 'horas' => $horas,
        ]);
    }
    return [];
}

function suds_planner_unidade_propria($post) {
    $d = get_post_meta($post->ID, '_suds_seo_unidade', true);
    return is_array($d) ? $d : [];
}

/**
 * Os dados da unidade (os próprios por cima dos herdados, campo a campo) ou [] se a página não é uma unidade. É unidade
 * quem marcou na caixa, quem tem negócio local no schema do Rank Math ou quem é do tipo de unidades dele.
 */
function suds_planner_unidade_dados($post) {
    $post = get_post($post);
    if (!$post) { return []; }
    $p = suds_planner_unidade_propria($post);
    $ativo = (string) ($p['ativo'] ?? '');
    if ($ativo === '0') { return []; }
    $h = suds_planner_unidade_rm($post);
    if ($ativo !== '1' && !$h && $post->post_type !== 'rank_math_locations') { return []; }
    $d = $h;
    foreach ($p as $k => $v) {
        if ($k === 'ativo' || $v === '' || $v === []) { continue; }
        $d[$k] = $k === 'horas' ? suds_planner_unidade_horas_de_texto((string) $v) : $v;
    }
    $d['tipo'] = suds_planner_unidade_tipo_ok($d['tipo'] ?? '') ? $d['tipo'] : 'LocalBusiness';
    $d['nome'] = ($d['nome'] ?? '') !== '' ? $d['nome'] : get_the_title($post);
    return $d;
}

// ---------- horário: "seg-sex 08:00-18:00" (uma linha por faixa) <-> openingHoursSpecification ----------
function suds_planner_unidade_hora($t) {
    if (!preg_match('/^(\d{1,2})(?:[:h](\d{2}))?h?$/', trim($t), $m) || (int) $m[1] > 24) { return ''; }
    return sprintf('%02d:%02d', (int) $m[1], isset($m[2]) ? (int) $m[2] : 0);
}

function suds_planner_unidade_horas_de_texto($txt) {
    $chaves = array_keys(SUDS_PLANNER_UNIDADE_DIAS);
    $out = [];
    foreach (preg_split('/\R/', (string) $txt) as $l) {
        $l = strtr(mb_strtolower(trim($l)), ['á' => 'a', 'ç' => 'c', 'à' => 'a', '–' => '-', ' a ' => '-', ' às ' => '-', ' as ' => '-', ' ate ' => '-', ' até ' => '-']);
        if (!preg_match('/^([a-z ,\-]+?)\s+(\d{1,2}(?:[:h]\d{2})?h?)\s*-\s*(\d{1,2}(?:[:h]\d{2})?h?)$/', $l, $m)) { continue; }
        $dias = [];
        foreach (explode(',', $m[1]) as $parte) {
            $ab = array_map(function ($x) { return substr(trim($x), 0, 3); }, explode('-', $parte));
            $i = array_search($ab[0], $chaves, true);
            $j = isset($ab[1]) ? array_search($ab[1], $chaves, true) : $i;
            if ($i === false || $j === false) { continue; }
            for ($k = $i; ; $k = ($k + 1) % 7) {
                $dias[] = SUDS_PLANNER_UNIDADE_DIAS[$chaves[$k]];
                if ($k === $j) { break; }
            }
        }
        $abre = suds_planner_unidade_hora($m[2]);
        $fecha = suds_planner_unidade_hora($m[3]);
        if ($dias && $abre !== '' && $fecha !== '') { $out[] = ['dias' => array_values(array_unique($dias)), 'abre' => $abre, 'fecha' => $fecha]; }
    }
    return $out;
}

function suds_planner_unidade_horas_texto($horas) {
    $nomes = array_flip(SUDS_PLANNER_UNIDADE_DIAS);
    $ordem = array_values(SUDS_PLANNER_UNIDADE_DIAS);
    $linhas = [];
    foreach ((array) $horas as $h) {
        $idx = [];
        foreach ((array) ($h['dias'] ?? []) as $d) {
            $i = array_search(preg_replace('#^https?://schema\.org/#', '', (string) $d), $ordem, true);
            if ($i !== false) { $idx[] = $i; }
        }
        sort($idx);
        if (!$idx) { continue; }
        $seguidos = $idx === range($idx[0], $idx[count($idx) - 1]);
        $dias = $seguidos && count($idx) > 2 ? $nomes[$ordem[$idx[0]]] . '-' . $nomes[$ordem[end($idx)]]
                                             : implode(',', array_map(function ($i) use ($nomes, $ordem) { return $nomes[$ordem[$i]]; }, $idx));
        $linhas[] = $dias . ' ' . ($h['abre'] ?? '') . '-' . ($h['fecha'] ?? '');
    }
    return implode("\n", $linhas);
}

// ---------- schema ----------
function suds_planner_unidade_no($post, $org) {
    $post = get_post($post);
    $d = $post ? suds_planner_unidade_dados($post) : [];
    if (!$d) { return null; }
    $url = (string) get_permalink($post);
    $n = ['@type' => $d['tipo'], '@id' => $url . '#localbusiness', 'name' => $d['nome'], 'url' => $url, 'parentOrganization' => ['@id' => $org]];
    if (($d['descricao'] ?? '') !== '') { $n['description'] = $d['descricao']; }
    $img = has_post_thumbnail($post) ? (string) wp_get_attachment_image_url((int) get_post_thumbnail_id($post), 'full') : '';
    $img = $img !== '' ? $img : suds_planner_seo_get('org_logo');
    if ($img !== '') { $n['image'] = $img; }
    foreach (['tel' => 'telephone', 'email' => 'email', 'preco' => 'priceRange'] as $k => $s) {
        if (($d[$k] ?? '') !== '') { $n[$s] = $d[$k]; }
    }
    $end = array_filter(['streetAddress' => $d['rua'] ?? '', 'addressLocality' => $d['cidade'] ?? '', 'addressRegion' => $d['estado'] ?? '',
                         'postalCode' => $d['cep'] ?? '', 'addressCountry' => ($d['pais'] ?? '') !== '' ? suds_planner_seo_pais($d['pais'])
                             : (($d['rua'] ?? '') !== '' ? suds_planner_seo_um(suds_planner_seo_pais_do_telefone($d['tel'] ?? ''), suds_planner_seo_pais_padrao()) : '')]);
    if ($end) { $n['address'] = ['@type' => 'PostalAddress'] + $end; }
    if (is_numeric($d['lat'] ?? '') && is_numeric($d['lng'] ?? '')) {
        $n['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float) $d['lat'], 'longitude' => (float) $d['lng']];
    }
    if (($d['mapa'] ?? '') !== '' && preg_match('#^https?://#', $d['mapa'])) { $n['hasMap'] = $d['mapa']; }
    $perfis = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($d['perfil'] ?? ''))), function ($u) { return (bool) preg_match('#^https?://#', $u); }));
    if ($perfis) { $n['sameAs'] = $perfis; }
    $horas = [];
    foreach ((array) ($d['horas'] ?? []) as $h) {
        if (empty($h['dias']) || ($h['abre'] ?? '') === '' || ($h['fecha'] ?? '') === '') { continue; }
        $horas[] = ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => array_values($h['dias']), 'opens' => $h['abre'], 'closes' => $h['fecha']];
    }
    if ($horas) { $n['openingHoursSpecification'] = $horas; }
    return $n;
}

// as unidades do site (ids), para a organização listar na página inicial; refeito quando um post muda
function suds_planner_unidades_ids() {
    $c = get_transient('suds_planner_unidades_ids');
    if (is_array($c)) { return $c; }
    $ids = [];
    if (post_type_exists('rank_math_locations')) {
        $ids = get_posts(['post_type' => 'rank_math_locations', 'post_status' => 'publish', 'numberposts' => 100, 'fields' => 'ids', 'orderby' => 'menu_order title', 'order' => 'ASC']);
    }
    $outros = get_posts(['post_type' => suds_planner_seo_tipos(), 'post_status' => 'publish', 'numberposts' => 200, 'fields' => 'ids', 'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- uma vez por dia ou quando um post muda (transient)
        'relation' => 'OR', ['key' => '_suds_seo_unidade_ativo', 'value' => '1'], ['key' => 'rank_math_schema_', 'compare_key' => 'LIKE'],
    ]]);
    foreach ($outros as $id) {
        if (!in_array($id, $ids, true) && suds_planner_unidade_dados($id)) { $ids[] = $id; }
    }
    $ids = array_slice(array_map('intval', $ids), 0, 100);
    set_transient('suds_planner_unidades_ids', $ids, DAY_IN_SECONDS);
    return $ids;
}
add_action('save_post', function () { delete_transient('suds_planner_unidades_ids'); });
add_action('deleted_post', function () { delete_transient('suds_planner_unidades_ids'); });

add_filter('suds_planner_seo_grafo', function ($g, $o, $org) {
    if (is_singular() && $o instanceof WP_Post && !suds_planner_seo_fechado($o)) {     // página com senha: sem os dados da unidade
        $n = suds_planner_unidade_no($o, $org);
        if ($n) {
            foreach ($g as $i => $x) {
                if (($x['@type'] ?? '') === 'WebPage') { $g[$i]['about'] = ['@id' => $n['@id']]; }
            }
            $g[] = $n;
        }
    }
    if (is_front_page()) {
        $subs = [];
        foreach (suds_planner_unidades_ids() as $id) {
            $subs[] = ['@id' => get_permalink($id) . '#localbusiness', 'name' => suds_planner_unidade_dados($id)['nome'] ?? get_the_title($id), 'url' => get_permalink($id)];
        }
        if ($subs && isset($g[0]['@id']) && $g[0]['@id'] === $org) { $g[0]['subOrganization'] = $subs; }
    }
    return $g;
}, 10, 3);

// ---------- caixa "Unidade (SUDS Planner)" na edição da página ----------
function suds_planner_unidades_tipos_de_post() {
    $t = ['page'];
    if (post_type_exists('rank_math_locations')) { $t[] = 'rank_math_locations'; }
    return $t;
}

add_action('add_meta_boxes', function () {
    if (!suds_planner_seo_ligado()) { return; }
    foreach (suds_planner_unidades_tipos_de_post() as $t) {
        add_meta_box('suds_unidade', 'Unidade (SUDS Planner)', 'suds_planner_unidade_caixa', $t, 'normal', 'default');
    }
});

function suds_planner_unidade_caixa($post) {
    wp_nonce_field('suds_unidade_salvar', 'suds_unidade_nonce');
    $p = suds_planner_unidade_propria($post);
    $h = suds_planner_unidade_rm($post);
    $ph = function ($k) use ($h) { return $k === 'horas' ? suds_planner_unidade_horas_texto($h['horas'] ?? []) : (string) ($h[$k] ?? ''); };
    $v = function ($k) use ($p) { return (string) ($p[$k] ?? ''); };
    $ativo = $v('ativo');
    $padrao = ($h || $post->post_type === 'rank_math_locations') ? 'sim' : 'não';
    ?>
    <p class="description">Uma página por unidade: o Google recebe o negócio local dela (endereço, telefone, horário, mapa) ligado à empresa.
      Campo vazio usa o que o Rank Math deixou salvo, mostrado em cinza.</p>
    <p><label for="suds_unidade_ativo"><b>Esta página é uma unidade</b></label>
      <select id="suds_unidade_ativo" name="suds_unidade[ativo]">
        <option value="" <?php selected($ativo, ''); ?>>Padrão (hoje: <?php echo esc_html($padrao); ?>)</option>
        <option value="1" <?php selected($ativo, '1'); ?>>Sim</option>
        <option value="0" <?php selected($ativo, '0'); ?>>Não</option>
      </select></p>
    <p><label for="suds_unidade_tipo"><b>Tipo</b></label>
      <select id="suds_unidade_tipo" name="suds_unidade[tipo]">
        <option value=""><?php echo esc_html($ph('tipo') !== '' ? 'Herdado: ' . (SUDS_PLANNER_UNIDADE_TIPOS[$ph('tipo')] ?? $ph('tipo')) : 'Negócio local'); ?></option>
        <?php foreach (SUDS_PLANNER_UNIDADE_TIPOS as $k => $l) { printf('<option value="%s" %s>%s (%s)</option>', esc_attr($k), selected($v('tipo'), $k, false), esc_html($l), esc_html($k)); } ?>
      </select></p>
    <table class="form-table" role="presentation">
    <?php
    $campos = ['nome' => 'Nome da unidade', 'rua' => 'Endereço (rua, número e bairro)', 'cidade' => 'Cidade', 'estado' => 'Estado', 'cep' => 'CEP',
               'pais' => 'País (ex.: BR ou Argentina; vazio: o do telefone com + ou o da empresa)', 'tel' => 'Telefone', 'email' => 'E-mail', 'lat' => 'Latitude', 'lng' => 'Longitude', 'mapa' => 'Link do mapa (Google Maps)',
               'perfil' => 'Perfil no Google e outros (um endereço por linha)', 'preco' => 'Faixa de preço (ex.: $$)', 'horas' => 'Horário (uma linha por faixa)'];
    foreach ($campos as $k => $l) {
        echo '<tr><th scope="row"><label for="suds_unidade_' . esc_attr($k) . '">' . esc_html($l) . '</label></th><td>';
        if ($k === 'perfil' || $k === 'horas') {
            printf('<textarea id="suds_unidade_%1$s" name="suds_unidade[%1$s]" class="large-text" rows="3" placeholder="%2$s">%3$s</textarea>', esc_attr($k), esc_attr($ph($k)), esc_textarea($v($k)));
            if ($k === 'horas') { echo '<p class="description">Ex.: seg-sex 08:00-18:00 · sab 08:00-12:00. Dia fechado: não escreva.</p>'; }
        } else {
            printf('<input type="text" id="suds_unidade_%1$s" name="suds_unidade[%1$s]" class="regular-text" value="%2$s" placeholder="%3$s">', esc_attr($k), esc_attr($v($k)), esc_attr($ph($k)));
        }
        echo '</td></tr>';
    }
    echo '</table>';
}

add_action('save_post', function ($id) {
    if (!isset($_POST['suds_unidade_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['suds_unidade_nonce'])), 'suds_unidade_salvar')) { return; }
    if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($id) || !current_user_can('edit_post', $id)) { return; }
    $in = isset($_POST['suds_unidade']) && is_array($_POST['suds_unidade']) ? wp_unslash($_POST['suds_unidade']) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cada campo e limpo abaixo
    $d = [];
    $d['ativo'] = in_array($in['ativo'] ?? '', ['1', '0'], true) ? $in['ativo'] : '';
    $d['tipo'] = suds_planner_unidade_tipo_ok($in['tipo'] ?? '') ? $in['tipo'] : '';
    foreach (['nome', 'rua', 'cidade', 'estado', 'cep', 'pais', 'tel', 'preco'] as $k) { $d[$k] = sanitize_text_field((string) ($in[$k] ?? '')); }
    $d['email'] = is_email((string) ($in['email'] ?? '')) ? sanitize_email((string) $in['email']) : '';
    foreach (['lat', 'lng'] as $k) {
        $x = str_replace(',', '.', trim(sanitize_text_field((string) ($in[$k] ?? ''))));
        $d[$k] = is_numeric($x) && abs((float) $x) <= ($k === 'lat' ? 90 : 180) ? $x : '';
    }
    $link = function ($u) { $u = trim((string) $u); return preg_match('#^https?://\S+$#i', $u) ? esc_url_raw($u) : ''; };     // só link de verdade
    $d['mapa'] = $link($in['mapa'] ?? '');
    $perfis = [];
    foreach (preg_split('/\R/', (string) ($in['perfil'] ?? '')) as $u) {
        $u = $link($u);
        if ($u !== '') { $perfis[] = $u; }
    }
    $d['perfil'] = implode("\n", $perfis);
    $horas = sanitize_textarea_field((string) ($in['horas'] ?? ''));
    $d['horas'] = suds_planner_unidade_horas_de_texto($horas) ? suds_planner_unidade_horas_texto(suds_planner_unidade_horas_de_texto($horas)) : '';
    $d = array_filter($d, function ($x) { return $x !== ''; });
    if ($d) { update_post_meta($id, '_suds_seo_unidade', $d); } else { delete_post_meta($id, '_suds_seo_unidade'); }
    if (($d['ativo'] ?? '') === '1') { update_post_meta($id, '_suds_seo_unidade_ativo', '1'); } else { delete_post_meta($id, '_suds_seo_unidade_ativo'); }
});
