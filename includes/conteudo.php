<?php
/**
 * SUDS Planner: conteúdo pelo Planner (1.13). O Planner cria e edita qualquer tipo de conteúdo do site sem ninguém
 * abrir o painel: posts, páginas e tipos próprios (notícias, produtos, unidades...). Mexe no texto, resumo, slug, página
 * mãe, modelo de página, imagem destacada, termos das taxonomias, campos do ACF, SEO e nos textos, imagens e links de
 * uma página do Elementor, sem mexer no layout.
 * - Só pela REST (suds/v1/conteudo), com o token do plugin e o usuário da ficha (login da 1.11). Vale o que esse
 *   usuário pode fazer no site.
 * - Conteúdo novo nasce rascunho (ou pendente), nunca publicado. Publicar continua pelo Planner. Um conteúdo novo pode
 *   nascer de um modelo do mesmo tipo: uma cópia dele, com o layout do Elementor, os campos e os termos, que depois
 *   recebe os textos novos.
 * - Conteúdo já publicado pode ser editado, e a mudança vai ao ar na hora (o cache de página é limpo).
 * - Cada leitura devolve uma "versao" (hash do que pode ser editado). Editar exige essa versão: se alguém mudou pelo
 *   painel nesse meio-tempo, a gravação é recusada (409) e nada muda.
 * - Antes de cada edição, o estado anterior fica guardado (as 5 últimas, meta _suds_planner_antes). /desfazer volta a
 *   última, se ninguém mexeu depois dela.
 * - Tudo é conferido antes da primeira gravação: um campo errado recusa o pedido inteiro.
 */
if (!defined('ABSPATH')) { exit; }

define('SUDS_PLANNER_CONTEUDO_FORA', ['attachment', 'elementor_library', 'e-floating-buttons', 'elementor_snippet']);
define('SUDS_PLANNER_CONTEUDO_HIST', 5);
define('SUDS_PLANNER_CONTEUDO_CHAVES', ['titulo', 'slug', 'conteudo', 'resumo', 'pai', 'modelo_pagina', 'imagem', 'termos',
                                        'criar_termos', 'campos', 'elementor', 'seo']);
// meta que a cópia de um modelo não leva: travas e históricos do painel, coisas do Planner, caches do Elementor e o SEO
// do modelo (título, descrição e canonical do modelo na cópia seriam conteúdo duplicado)
define('SUDS_PLANNER_CONTEUDO_NAO_COPIA', ['_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wp_desired_post_slug',
    '_wp_trash_meta_status', '_wp_trash_meta_time', '_suds_preview', '_suds_feedback', '_suds_planner_antes', '_elementor_css',
    '_elementor_element_cache', '_elementor_page_assets', '_elementor_screenshot', '_suds_seo_title', '_suds_seo_desc',
    '_suds_seo_kw', '_suds_seo_canonical', '_suds_seo_noindex', 'rank_math_title', 'rank_math_description',
    'rank_math_focus_keyword', 'rank_math_canonical_url', 'rank_math_robots', '_yoast_wpseo_title', '_yoast_wpseo_metadesc',
    '_yoast_wpseo_focuskw', '_yoast_wpseo_canonical', '_seopress_titles_title', '_seopress_titles_desc',
    '_seopress_analysis_target_kw', '_seopress_robots_canonical']);

// ---------- quem pode ----------
// o token E o usuário que veio com ele (X-SUDS-User, 1.11): sem usuário, o pedido não tem permissões para conferir
function suds_planner_conteudo_pode(WP_REST_Request $req) {
    $ok = suds_planner_check_token($req);
    if ($ok !== true) { return $ok; }
    if (!is_user_logged_in()) {
        return new WP_Error('suds_usuario', 'o pedido não trouxe o usuário do WordPress: preencha o usuário na ficha do cliente no SUDS Planner', ['status' => 401]);
    }
    if (!current_user_can('edit_posts')) {
        return new WP_Error('suds_permissao', 'o usuário da ficha não pode editar conteúdo neste site', ['status' => 403]);
    }
    return true;
}

function suds_planner_conteudo_erro($msg, $status = 400, $extra = []) {
    return new WP_Error('suds_conteudo', $msg, ['status' => $status] + $extra);
}

// ---------- tipos ----------
function suds_planner_conteudo_tipo_ok($tipo) {
    $pt = is_string($tipo) && $tipo !== '' ? get_post_type_object($tipo) : null;
    if (!$pt || in_array($pt->name, SUDS_PLANNER_CONTEUDO_FORA, true) || empty($pt->show_ui) || !(!empty($pt->public) || !empty($pt->publicly_queryable))) {
        return null;
    }
    return $pt;
}

function suds_planner_conteudo_taxonomias($tipo) {
    $out = [];
    foreach (get_object_taxonomies($tipo, 'objects') as $tax) {
        if (empty($tax->show_ui) || $tax->name === 'post_format') { continue; }
        $out[] = $tax;
    }
    return $out;
}

function suds_planner_conteudo_tipo_desc($pt) {
    $taxs = [];
    foreach (suds_planner_conteudo_taxonomias($pt->name) as $tax) {
        $termos = [];
        $lista = get_terms(['taxonomy' => $tax->name, 'hide_empty' => false, 'number' => 200, 'orderby' => 'name']);
        foreach (is_wp_error($lista) ? [] : $lista as $t) {
            $termos[] = ['id' => (int) $t->term_id, 'nome' => $t->name, 'slug' => $t->slug, 'pai' => (int) $t->parent];
        }
        $taxs[] = ['slug' => $tax->name, 'nome' => $tax->labels->name, 'hierarquica' => !empty($tax->hierarchical),
                   'pode_criar' => current_user_can($tax->cap->edit_terms), 'termos' => $termos];
    }
    $exemplos = [];
    $q = new WP_Query(['post_type' => $pt->name, 'post_status' => ['publish', 'draft', 'pending', 'future', 'private'],
                       'posts_per_page' => 8, 'orderby' => 'modified', 'order' => 'DESC', 'ignore_sticky_posts' => true,
                       'no_found_rows' => false]);
    foreach ($q->posts as $p) {
        $exemplos[] = ['id' => (int) $p->ID, 'titulo' => $p->post_title, 'status' => $p->post_status, 'link' => get_permalink($p),
                       'elementor' => suds_planner_conteudo_el_usa($p->ID)];
    }
    $el = new WP_Query(['post_type' => $pt->name, 'post_status' => ['publish', 'draft', 'pending', 'future', 'private'],
                        'posts_per_page' => 1, 'fields' => 'ids', 'meta_key' => '_elementor_edit_mode', 'meta_value' => 'builder']); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- uma consulta por tipo, só quando o Planner pede a lista
    return [
        'post_type' => $pt->name, 'nome' => $pt->labels->name, 'singular' => $pt->labels->singular_name,
        'rest' => !empty($pt->show_in_rest) ? trim(($pt->rest_namespace ?? 'wp/v2') . '/' . ($pt->rest_base ?: $pt->name), '/') : '',
        'suporta' => ['editor' => post_type_supports($pt->name, 'editor'), 'resumo' => post_type_supports($pt->name, 'excerpt'),
                      'imagem' => post_type_supports($pt->name, 'thumbnail'), 'hierarquico' => !empty($pt->hierarchical)],
        'pode_criar' => current_user_can($pt->cap->create_posts ?? $pt->cap->edit_posts),
        'total' => (int) $q->found_posts,
        'taxonomias' => $taxs,
        'campos' => array_map('suds_planner_conteudo_acf_desc', suds_planner_conteudo_acf_campos($pt->name)),
        'elementor' => (int) $el->found_posts,
        'exemplos' => $exemplos,
    ];
}

function suds_planner_conteudo_rest_tipos() {
    $tipos = [];
    foreach (get_post_types([], 'objects') as $pt) {
        if (suds_planner_conteudo_tipo_ok($pt->name)) { $tipos[] = suds_planner_conteudo_tipo_desc($pt); }
    }
    $seo = suds_planner_conteudo_seo_chaves();
    $u = wp_get_current_user();
    return ['versao' => SUDS_PLANNER_VERSION, 'usuario' => $u ? $u->user_login : '', 'acf' => function_exists('acf_get_field_groups'),
            'elementor' => defined('ELEMENTOR_VERSION'), 'seo' => ['plugin' => $seo['plugin'], 'grava' => isset($seo['titulo'])],
            'tipos' => $tipos];
}

// ---------- campos do ACF ----------
function suds_planner_conteudo_acf_campos($tipo) {
    static $cache = [];
    if (isset($cache[$tipo])) { return $cache[$tipo]; }
    $out = [];
    if (function_exists('acf_get_field_groups') && function_exists('acf_get_fields')) {
        foreach ((array) acf_get_field_groups(['post_type' => $tipo]) as $g) {
            foreach ((array) acf_get_fields($g) as $f) {
                if (is_array($f) && !empty($f['name']) && !in_array($f['type'] ?? '', ['tab', 'message', 'accordion'], true)) { $out[] = $f; }
            }
        }
    }
    $cache[$tipo] = $out;
    return $out;
}

function suds_planner_conteudo_acf_desc($f) {
    $d = ['nome' => (string) $f['name'], 'rotulo' => (string) ($f['label'] ?? ''), 'tipo' => (string) ($f['type'] ?? ''),
          'obrigatorio' => !empty($f['required'])];
    if (!empty($f['instructions'])) { $d['instrucoes'] = wp_strip_all_tags((string) $f['instructions']); }
    if (!empty($f['choices']) && is_array($f['choices'])) { $d['opcoes'] = $f['choices']; }
    if (in_array($d['tipo'], ['image', 'file', 'gallery'], true)) { $d['valor'] = $d['tipo'] === 'gallery' ? 'lista de ids da mídia' : 'id da mídia'; }
    if (in_array($d['tipo'], ['post_object', 'relationship', 'page_link'], true)) { $d['valor'] = 'id (ou lista de ids) de conteúdo do site'; }
    if (in_array($d['tipo'], ['taxonomy'], true)) { $d['valor'] = 'id (ou lista de ids) de termo de ' . ($f['taxonomy'] ?? ''); }
    $sub = [];
    foreach ((array) ($f['sub_fields'] ?? []) as $s) {
        if (is_array($s) && !empty($s['name'])) { $sub[] = suds_planner_conteudo_acf_desc($s); }
    }
    if ($sub) { $d['subcampos'] = $sub; }
    if (!empty($f['layouts']) && is_array($f['layouts'])) {
        $d['layouts'] = [];
        foreach ($f['layouts'] as $l) {
            if (!is_array($l) || empty($l['name'])) { continue; }
            $d['layouts'][] = ['nome' => (string) $l['name'], 'rotulo' => (string) ($l['label'] ?? ''),
                               'subcampos' => array_values(array_map('suds_planner_conteudo_acf_desc', array_filter((array) ($l['sub_fields'] ?? []), function ($s) { return is_array($s) && !empty($s['name']); })))];
        }
    }
    return $d;
}

// o valor bruto do ACF (get_field sem formato) traz as linhas de repetidor, grupo e conteúdo flexível com as CHAVES
// dos subcampos (field_xxx): troca pelos nomes, que é o que o Planner lê e escreve
function suds_planner_conteudo_acf_nomes($v, $f) {
    $tipo = $f['type'] ?? '';
    if (!is_array($v)) { return $v; }
    $mapa = function ($subs) {
        $m = [];
        foreach ((array) $subs as $s) { if (is_array($s) && !empty($s['key'])) { $m[$s['key']] = $s; $m[$s['name']] = $s; } }
        return $m;
    };
    $linha = function ($row, $m) {
        if (!is_array($row)) { return $row; }
        $o = [];
        foreach ($row as $k => $x) {
            if ($k === 'acf_fc_layout') { $o[$k] = $x; continue; }
            $s = $m[$k] ?? null;
            $o[$s ? $s['name'] : $k] = $s ? suds_planner_conteudo_acf_nomes($x, $s) : $x;
        }
        return $o;
    };
    if ($tipo === 'repeater') {
        $m = $mapa($f['sub_fields'] ?? []);
        return array_values(array_map(function ($row) use ($linha, $m) { return $linha($row, $m); }, $v));
    }
    if ($tipo === 'group') { return $linha($v, $mapa($f['sub_fields'] ?? [])); }
    if ($tipo === 'flexible_content') {
        $layouts = [];
        foreach ((array) ($f['layouts'] ?? []) as $l) { if (is_array($l) && !empty($l['name'])) { $layouts[$l['name']] = $mapa($l['sub_fields'] ?? []); } }
        return array_values(array_map(function ($row) use ($linha, $layouts) {
            return $linha($row, $layouts[is_array($row) ? ($row['acf_fc_layout'] ?? '') : ''] ?? []);
        }, $v));
    }
    return $v;
}

function suds_planner_conteudo_campos_valores($p) {
    $out = [];
    if (!function_exists('get_field')) { return $out; }
    foreach (suds_planner_conteudo_acf_campos($p->post_type) as $f) {
        $out[$f['name']] = suds_planner_conteudo_acf_nomes(get_field($f['key'], $p->ID, false), $f);
    }
    return $out;
}

// um valor de campo, conferido pelo tipo do campo; devolve [valor, erro]
function suds_planner_conteudo_acf_valor($f, $v, $nome) {
    $tipo = $f['type'] ?? '';
    $html = !current_user_can('unfiltered_html');
    if ($v === null) { return [null, '']; }
    switch ($tipo) {
        case 'image': case 'file':
            if (!is_numeric($v) || (int) $v < 0 || ((int) $v > 0 && get_post_type((int) $v) !== 'attachment')) { return [null, "$nome: use o id de uma mídia do site"]; }
            return [(int) $v, ''];
        case 'gallery':
            if (!is_array($v)) { return [null, "$nome: use uma lista de ids da mídia"]; }
            foreach ($v as $x) { if (!is_numeric($x) || get_post_type((int) $x) !== 'attachment') { return [null, "$nome: $x não é uma mídia do site"]; } }
            return [array_map('intval', array_values($v)), ''];
        case 'true_false':
            return [$v ? 1 : 0, ''];
        case 'number': case 'range':
            if ($v !== '' && !is_numeric($v)) { return [null, "$nome: número inválido"]; }
            return [$v, ''];
        case 'select': case 'radio': case 'checkbox': case 'button_group':
            $ops = array_map('strval', array_keys((array) ($f['choices'] ?? [])));
            foreach ((array) $v as $x) {
                if ($ops && !in_array((string) $x, $ops, true)) { return [null, "$nome: \"$x\" não é uma das opções (" . implode(', ', $ops) . ')']; }
            }
            return [$v, ''];
        case 'post_object': case 'relationship': case 'page_link':
            foreach ((array) $v as $x) { if (!is_numeric($x) || !get_post((int) $x)) { return [null, "$nome: $x não é um conteúdo do site"]; } }
            return [is_array($v) ? array_map('intval', array_values($v)) : (int) $v, ''];
        case 'repeater': case 'flexible_content':
            if (!is_array($v)) { return [null, "$nome: use uma lista de linhas"]; }
            $out = [];
            foreach (array_values($v) as $i => $row) {
                if (!is_array($row)) { return [null, "$nome.$i: cada linha é um objeto com os subcampos"]; }
                $subs = $f['sub_fields'] ?? [];
                if ($tipo === 'flexible_content') {
                    $lay = null;
                    foreach ((array) ($f['layouts'] ?? []) as $l) { if (($l['name'] ?? '') === ($row['acf_fc_layout'] ?? '')) { $lay = $l; } }
                    if (!$lay) { return [null, "$nome.$i: diga o layout em acf_fc_layout"]; }
                    $subs = $lay['sub_fields'] ?? [];
                }
                $r = suds_planner_conteudo_acf_linha($subs, $row, "$nome.$i");
                if ($r[1] !== '') { return $r; }
                if ($tipo === 'flexible_content') { $r[0]['acf_fc_layout'] = $row['acf_fc_layout']; }
                $out[] = $r[0];
            }
            return [$out, ''];
        case 'group':
            if (!is_array($v)) { return [null, "$nome: use um objeto com os subcampos"]; }
            return suds_planner_conteudo_acf_linha($f['sub_fields'] ?? [], $v, $nome);
        default:
            if (is_array($v) || is_object($v)) { return [null, "$nome: use texto"]; }
            $v = (string) $v;
            return [$html ? wp_kses_post($v) : $v, ''];
    }
}

function suds_planner_conteudo_acf_linha($subs, $row, $nome) {
    $m = [];
    foreach ((array) $subs as $s) { if (is_array($s) && !empty($s['name'])) { $m[$s['name']] = $s; } }
    $out = [];
    foreach ($row as $k => $x) {
        if ($k === 'acf_fc_layout') { continue; }
        if (!isset($m[$k])) { return [null, "$nome: subcampo desconhecido \"$k\" (" . implode(', ', array_keys($m)) . ')']; }
        $r = suds_planner_conteudo_acf_valor($m[$k], $x, "$nome.$k");
        if ($r[1] !== '') { return $r; }
        $out[$m[$k]['key'] ?? $k] = $r[0];
    }
    return [$out, ''];
}

// ---------- Elementor ----------
function suds_planner_conteudo_el_usa($id) {
    return get_post_meta($id, '_elementor_edit_mode', true) === 'builder';
}

function suds_planner_conteudo_el_dados($id) {
    $raw = get_post_meta($id, '_elementor_data', true);
    if (is_array($raw)) { return $raw; }
    if (!is_string($raw) || $raw === '') { return null; }
    $d = json_decode($raw, true);
    return is_array($d) ? $d : null;
}

function suds_planner_conteudo_el_e_texto($k) {
    if ($k === '' || $k[0] === '_' || preg_match('/(color|typography|size|align|width|height|margin|padding|border|shadow|position|animation|css|class|icon|tag|view|shape|layout|skin|style|type|duration|delay|speed|offset|effect|gap|spacing|ratio|opacity|blend|direction|z_index|motion|transform|filter|hover|font)/', $k)) {
        return false;
    }
    return (bool) preg_match('/(^|_)(title|text|editor|description|content|html|heading|caption|label|name|job|subtitle|prefix|suffix|price|period|placeholder)$/', $k);
}

// o que um valor de configuração é: texto, html, imagem ou link (ou '' quando o Planner não mexe)
function suds_planner_conteudo_el_tipo($k, $v, $widget) {
    if (is_string($v)) {
        if (!$widget || !suds_planner_conteudo_el_e_texto($k)) { return ''; }
        return preg_match('/(editor|html|content)$/', $k) ? 'html' : 'texto';
    }
    if (is_array($v) && array_key_exists('url', $v) && array_key_exists('id', $v) && (preg_match('/(^|_)image$/', $k) || $k === 'background_image')) {
        return ($widget || $k === 'background_image') ? 'imagem' : '';
    }
    if ($widget && is_array($v) && array_key_exists('url', $v) && array_key_exists('is_external', $v)) { return 'link'; }
    return '';
}

function suds_planner_conteudo_el_lista($v) {
    if (!is_array($v) || !$v) { return false; }
    $i = 0;
    foreach ($v as $k => $x) { if ($k !== $i++ || !is_array($x)) { return false; } }
    return true;
}

// achata as configurações de um elemento em [caminho => [tipo, valor]], com os repetidores (tabs.2.tab_title)
function suds_planner_conteudo_el_campos($settings, $widget, $prefixo = '') {
    $out = [];
    if (!is_array($settings)) { return $out; }
    $dinamicos = isset($settings['__dynamic__']) && is_array($settings['__dynamic__']) ? $settings['__dynamic__'] : [];
    foreach ($settings as $k => $v) {
        $k = (string) $k;
        if ($k === '__dynamic__' || $k === '__globals__' || isset($dinamicos[$k])) { continue; }   // tag dinâmica: o valor fixo não aparece
        $tipo = suds_planner_conteudo_el_tipo($k, $v, $widget);
        if ($tipo !== '') {
            if ($tipo === 'texto' || $tipo === 'html') {
                if (trim($v) === '') { continue; }
                $out[$prefixo . $k] = [$tipo, $v];
            } elseif ($tipo === 'imagem') {
                $out[$prefixo . $k] = [$tipo, ['id' => (int) ($v['id'] ?? 0), 'url' => (string) ($v['url'] ?? '')]];
            } else {
                $out[$prefixo . $k] = [$tipo, (string) ($v['url'] ?? '')];
            }
        } elseif ($widget && suds_planner_conteudo_el_lista($v)) {
            foreach ($v as $i => $linha) {
                $out += suds_planner_conteudo_el_campos($linha, true, $prefixo . $k . '.' . $i . '.');
            }
        }
    }
    return $out;
}

function suds_planner_conteudo_el_indice($dados, &$out = []) {
    foreach ((array) $dados as $el) {
        if (!is_array($el) || empty($el['id'])) { continue; }
        $widget = ($el['elType'] ?? '') === 'widget';
        $wt = $widget ? (string) ($el['widgetType'] ?? '') : (string) ($el['elType'] ?? '');
        if (!in_array($wt, ['global', 'template'], true)) {          // widget global ou modelo: mora em outro documento
            foreach (suds_planner_conteudo_el_campos($el['settings'] ?? [], $widget) as $caminho => $tv) {
                $out[$el['id'] . ':' . $caminho] = ['widget' => $wt, 'campo' => $caminho, 'tipo' => $tv[0], 'valor' => $tv[1]];
            }
        }
        if (!empty($el['elements'])) { suds_planner_conteudo_el_indice($el['elements'], $out); }
    }
    return $out;
}

function suds_planner_conteudo_el_textos($id) {
    $dados = suds_planner_conteudo_el_dados($id);
    if ($dados === null) { return []; }
    $out = [];
    foreach (suds_planner_conteudo_el_indice($dados) as $ref => $x) { $out[] = ['ref' => $ref] + $x; }
    return array_slice($out, 0, 1500);
}

// muda um valor dentro do elemento (pelo id) seguindo o caminho; devolve se achou
function suds_planner_conteudo_el_muda(&$dados, $elid, $caminho, $novo) {
    foreach ($dados as &$el) {
        if (!is_array($el)) { continue; }
        if (($el['id'] ?? '') === $elid) {
            $alvo = &$el['settings'];
            foreach (explode('.', $caminho) as $parte) {
                if (!is_array($alvo)) { return false; }
                $parte = ctype_digit($parte) ? (int) $parte : $parte;
                if (!array_key_exists($parte, $alvo)) { return false; }
                $alvo = &$alvo[$parte];
            }
            $alvo = is_array($alvo) && is_array($novo) ? array_merge($alvo, $novo) : $novo;
            return true;
        }
        if (!empty($el['elements']) && is_array($el['elements']) && suds_planner_conteudo_el_muda($el['elements'], $elid, $caminho, $novo)) { return true; }
    }
    return false;
}

function suds_planner_conteudo_el_valor($tipo, $v, $ref) {
    if ($tipo === 'imagem') {
        $id = is_array($v) ? (int) ($v['id'] ?? 0) : (is_numeric($v) ? (int) $v : 0);
        if ($id <= 0 || !wp_attachment_is_image($id)) { return [null, "$ref: use o id de uma imagem da mídia do site"]; }
        return [['id' => $id, 'url' => (string) wp_get_attachment_url($id), 'alt' => (string) get_post_meta($id, '_wp_attachment_image_alt', true), 'source' => 'library'], ''];
    }
    if (!is_string($v)) { return [null, "$ref: use texto"]; }
    if ($tipo === 'link') {
        $u = trim($v);
        if ($u !== '' && !preg_match('#^(https?://|/|\#|mailto:|tel:)#i', $u)) { return [null, "$ref: link inválido"]; }
        // âncora (#contato) fica como veio; o resto passa pelo esc_url_raw
        return [['url' => ($u === '' || $u[0] === '#') ? sanitize_text_field($u) : esc_url_raw($u, ['http', 'https', 'mailto', 'tel'])], ''];
    }
    return [current_user_can('unfiltered_html') ? $v : wp_kses_post($v), ''];
}

function suds_planner_conteudo_el_salvar($id, $dados) {
    update_post_meta($id, '_elementor_data', wp_slash(wp_json_encode($dados)));
    suds_planner_conteudo_el_cache($id);
}

function suds_planner_conteudo_el_cache($id) {
    // o CSS e o cache de elementos do Elementor saem do _elementor_data antigo: apagar faz o Elementor montar de novo
    foreach (['_elementor_css', '_elementor_element_cache', '_elementor_page_assets'] as $k) { delete_post_meta($id, $k); }
}

// ---------- SEO ----------
function suds_planner_conteudo_seo_chaves() {
    $c = suds_planner_seo_conflito();
    if ($c === '') { return ['plugin' => 'SUDS Planner', 'titulo' => '_suds_seo_title', 'descricao' => '_suds_seo_desc', 'kw' => '_suds_seo_kw']; }
    if ($c === 'Rank Math') { return ['plugin' => $c, 'titulo' => 'rank_math_title', 'descricao' => 'rank_math_description', 'kw' => 'rank_math_focus_keyword']; }
    if ($c === 'Yoast SEO') { return ['plugin' => $c, 'titulo' => '_yoast_wpseo_title', 'descricao' => '_yoast_wpseo_metadesc', 'kw' => '_yoast_wpseo_focuskw']; }
    if ($c === 'SEOPress') { return ['plugin' => $c, 'titulo' => '_seopress_titles_title', 'descricao' => '_seopress_titles_desc', 'kw' => '_seopress_analysis_target_kw']; }
    return ['plugin' => $c];       // All in One SEO, The SEO Framework, Slim SEO: guardam em outro lugar; o Planner não grava
}

function suds_planner_conteudo_seo_ler($p) {
    $ch = suds_planner_conteudo_seo_chaves();
    $out = ['plugin' => $ch['plugin']];
    foreach (['titulo', 'descricao', 'kw'] as $k) {
        if (isset($ch[$k])) { $out[$k] = (string) get_post_meta($p->ID, $ch[$k], true); }
    }
    return $out;
}

// ---------- estado e histórico ----------
function suds_planner_conteudo_termos($p) {
    $out = [];
    foreach (suds_planner_conteudo_taxonomias($p->post_type) as $tax) {
        $ts = wp_get_object_terms($p->ID, $tax->name);
        if (is_wp_error($ts)) { continue; }
        $out[$tax->name] = array_map(function ($t) { return ['id' => (int) $t->term_id, 'nome' => $t->name]; }, $ts);
    }
    return $out;
}

function suds_planner_conteudo_termo_ids($p, $tax) {
    $ids = wp_get_object_terms($p->ID, $tax, ['fields' => 'ids']);
    $ids = is_wp_error($ids) ? [] : array_map('intval', $ids);
    sort($ids);
    return $ids;
}

// hash do que o Planner pode editar: o que muda pelo painel muda a versão (contadores de visita e travas, não)
function suds_planner_conteudo_versao($id) {
    clean_post_cache($id);
    $p = get_post($id);
    if (!$p) { return ''; }
    $termos = [];
    foreach (suds_planner_conteudo_taxonomias($p->post_type) as $tax) { $termos[$tax->name] = suds_planner_conteudo_termo_ids($p, $tax->name); }
    $seo = suds_planner_conteudo_seo_ler($p);
    $estado = [$p->post_title, $p->post_name, $p->post_content, $p->post_excerpt, (int) $p->post_parent, $p->post_status,
               (int) get_post_thumbnail_id($p), (string) get_post_meta($id, '_wp_page_template', true), $termos,
               suds_planner_conteudo_campos_valores($p), (string) get_post_meta($id, '_elementor_data', true), $seo];
    return substr(hash('sha256', (string) wp_json_encode($estado)), 0, 20);
}

function suds_planner_conteudo_historico($id) {
    $h = get_post_meta($id, '_suds_planner_antes', true);
    return is_array($h) ? array_values($h) : [];
}

// o que o plano vai mudar, como está agora (para o desfazer)
function suds_planner_conteudo_foto($p, $plano) {
    $f = ['em' => gmdate('c'), 'por' => wp_get_current_user()->user_login];
    if (!empty($plano['post'])) {
        foreach (array_keys($plano['post']) as $k) { $f['post'][$k] = $p->$k; }
    }
    if (array_key_exists('modelo_pagina', $plano)) { $f['modelo_pagina'] = (string) get_post_meta($p->ID, '_wp_page_template', true); }
    if (array_key_exists('imagem', $plano)) { $f['imagem'] = (int) get_post_thumbnail_id($p); }
    foreach (array_keys($plano['termos'] ?? []) as $tax) { $f['termos'][$tax] = suds_planner_conteudo_termo_ids($p, $tax); }
    foreach ($plano['campos'] ?? [] as $chave => $x) { $f['campos'][$chave] = get_field($chave, $p->ID, false); }
    if (!empty($plano['elementor'])) { $f['elementor'] = (string) get_post_meta($p->ID, '_elementor_data', true); }
    foreach (array_keys($plano['seo'] ?? []) as $meta) {
        $f['seo'][$meta] = metadata_exists('post', $p->ID, $meta) ? (string) get_post_meta($p->ID, $meta, true) : null;
    }
    return $f;
}

// ---------- conferir o pedido (nada é gravado aqui) ----------
// $base: o post que recebe a mudança (na criação com modelo, o modelo; sem modelo, null); devolve [plano, erros]
function suds_planner_conteudo_plano($tipo, $base, $d) {
    $erros = [];
    $plano = ['post' => []];
    foreach (array_keys($d) as $k) {
        if (!in_array($k, SUDS_PLANNER_CONTEUDO_CHAVES, true) && !in_array($k, ['tipo', 'modelo', 'status', 'versao'], true)) {
            $erros[] = "campo desconhecido: $k (use " . implode(', ', SUDS_PLANNER_CONTEUDO_CHAVES) . ')';
        }
    }
    $pt = get_post_type_object($tipo);
    $el = $base ? suds_planner_conteudo_el_usa($base->ID) : false;
    if (array_key_exists('titulo', $d)) {
        $t = is_string($d['titulo']) ? trim($d['titulo']) : '';
        if ($t === '' || mb_strlen($t) > 500) { $erros[] = 'titulo: texto de 1 a 500 caracteres'; } else { $plano['post']['post_title'] = $t; }
    }
    if (array_key_exists('slug', $d)) {
        $s = is_string($d['slug']) ? sanitize_title($d['slug']) : '';
        if ($s === '') { $erros[] = 'slug inválido'; } else { $plano['post']['post_name'] = $s; }
    }
    if (array_key_exists('conteudo', $d)) {
        if (!is_string($d['conteudo']) || strlen($d['conteudo']) > 2 * 1024 * 1024) { $erros[] = 'conteudo: texto (HTML) de até 2 MB'; }
        elseif ($el) { $erros[] = 'conteudo: esta página é do Elementor; mude os textos por elementor (as refs de textos_elementor)'; }
        elseif (!post_type_supports($tipo, 'editor')) { $erros[] = "conteudo: o tipo $tipo não tem texto"; }
        else { $plano['post']['post_content'] = $d['conteudo']; }
    }
    if (array_key_exists('resumo', $d)) {
        if (!is_string($d['resumo']) || mb_strlen($d['resumo']) > 5000) { $erros[] = 'resumo: texto de até 5000 caracteres'; }
        else { $plano['post']['post_excerpt'] = $d['resumo']; }
    }
    if (array_key_exists('pai', $d)) {
        $pai = is_numeric($d['pai']) ? (int) $d['pai'] : -1;
        $pp = $pai > 0 ? get_post($pai) : null;
        if (empty($pt->hierarchical)) { $erros[] = "pai: o tipo $tipo não tem página mãe"; }
        elseif ($pai < 0 || ($pai > 0 && (!$pp || $pp->post_type !== $tipo)) || ($base && $pai === (int) $base->ID && !isset($d['modelo']))) { $erros[] = 'pai: id de outro conteúdo do mesmo tipo (0 = nenhum)'; }
        else { $plano['post']['post_parent'] = $pai; }
    }
    if (array_key_exists('modelo_pagina', $d)) {
        $m = is_string($d['modelo_pagina']) ? trim($d['modelo_pagina']) : null;
        $validos = array_merge(['', 'default'], array_keys((array) wp_get_theme()->get_page_templates(null, $tipo)));
        if ($m === null || !in_array($m, $validos, true)) { $erros[] = 'modelo_pagina: use um destes: ' . implode(', ', array_filter($validos)); }
        else { $plano['modelo_pagina'] = $m === 'default' ? '' : $m; }
    }
    if (array_key_exists('imagem', $d)) {
        $img = is_numeric($d['imagem']) ? (int) $d['imagem'] : -1;
        if (!post_type_supports($tipo, 'thumbnail')) { $erros[] = "imagem: o tipo $tipo não tem imagem destacada"; }
        elseif ($img < 0 || ($img > 0 && !wp_attachment_is_image($img))) { $erros[] = 'imagem: id de uma imagem da mídia do site (0 tira a imagem)'; }
        else { $plano['imagem'] = $img; }
    }
    if (array_key_exists('termos', $d)) {
        $taxs = [];
        foreach (suds_planner_conteudo_taxonomias($tipo) as $tx) { $taxs[$tx->name] = $tx; }
        if (!is_array($d['termos'])) { $erros[] = 'termos: objeto {taxonomia: [ids ou nomes]}'; }
        foreach (is_array($d['termos']) ? $d['termos'] : [] as $tax => $lista) {
            if (!isset($taxs[$tax])) { $erros[] = "termos: $tax não é taxonomia de $tipo (" . implode(', ', array_keys($taxs)) . ')'; continue; }
            if (!current_user_can($taxs[$tax]->cap->assign_terms)) { $erros[] = "termos: o usuário não pode usar termos de $tax"; continue; }
            $ids = [];
            $criar = [];
            foreach (array_slice((array) $lista, 0, 100) as $x) {
                if (is_numeric($x)) {
                    $t = get_term((int) $x, $tax);
                    if (!$t || is_wp_error($t)) { $erros[] = "termos: $x não é termo de $tax"; } else { $ids[] = (int) $t->term_id; }
                    continue;
                }
                $nome = is_string($x) ? trim(sanitize_text_field($x)) : '';
                if ($nome === '') { $erros[] = "termos: nome vazio em $tax"; continue; }
                $t = term_exists($nome, $tax);
                if (!$t) { $t = term_exists(sanitize_title($nome), $tax); }
                if ($t) { $ids[] = (int) (is_array($t) ? $t['term_id'] : $t); continue; }
                if (empty($d['criar_termos'])) { $erros[] = "termos: \"$nome\" não existe em $tax (use criar_termos para criar)"; continue; }
                if (!current_user_can($taxs[$tax]->cap->edit_terms)) { $erros[] = "termos: o usuário não pode criar termos em $tax"; continue; }
                $criar[] = $nome;
            }
            $plano['termos'][$tax] = ['ids' => array_values(array_unique($ids)), 'criar' => array_values(array_unique($criar))];
        }
    }
    if (array_key_exists('campos', $d)) {
        $defs = [];
        foreach (suds_planner_conteudo_acf_campos($tipo) as $f) { $defs[$f['name']] = $f; }
        if (!function_exists('update_field')) { $erros[] = 'campos: o ACF não está ativo neste site'; }
        elseif (!is_array($d['campos'])) { $erros[] = 'campos: objeto {nome do campo: valor}'; }
        else {
            foreach ($d['campos'] as $nome => $v) {
                if (!isset($defs[$nome])) { $erros[] = "campos: $tipo não tem o campo \"$nome\"" . ($defs ? ' (' . implode(', ', array_keys($defs)) . ')' : ''); continue; }
                $r = suds_planner_conteudo_acf_valor($defs[$nome], $v, "campos.$nome");
                if ($r[1] !== '') { $erros[] = $r[1]; continue; }
                $plano['campos'][$defs[$nome]['key']] = $r[0];
            }
        }
    }
    if (array_key_exists('elementor', $d)) {
        $indice = $el ? suds_planner_conteudo_el_indice(suds_planner_conteudo_el_dados($base->ID) ?: []) : [];
        if (!$el) { $erros[] = 'elementor: este conteúdo não é do Elementor' . ($base ? '' : ' (para uma página do Elementor, crie a partir de um modelo)'); }
        elseif (!is_array($d['elementor']) || count($d['elementor']) > 500) { $erros[] = 'elementor: objeto {ref: valor} com até 500 mudanças'; }
        else {
            foreach ($d['elementor'] as $ref => $v) {
                if (!isset($indice[$ref])) { $erros[] = "elementor: a ref $ref não existe (leia textos_elementor)"; continue; }
                $r = suds_planner_conteudo_el_valor($indice[$ref]['tipo'], $v, "elementor.$ref");
                if ($r[1] !== '') { $erros[] = $r[1]; continue; }
                $plano['elementor'][$ref] = $r[0];
            }
        }
    }
    if (array_key_exists('seo', $d)) {
        $ch = suds_planner_conteudo_seo_chaves();
        if (!isset($ch['titulo'])) { $erros[] = 'seo: o SEO do site é do ' . $ch['plugin'] . ', que o Planner não grava'; }
        elseif (!is_array($d['seo'])) { $erros[] = 'seo: objeto {titulo, descricao, kw}'; }
        else {
            foreach ($d['seo'] as $k => $v) {
                if (!in_array($k, ['titulo', 'descricao', 'kw'], true)) { $erros[] = "seo: campo desconhecido $k (titulo, descricao, kw)"; continue; }
                if (!is_string($v) || mb_strlen($v) > ($k === 'kw' ? 120 : 1000)) { $erros[] = "seo.$k: texto curto"; continue; }
                if ($k === 'kw') {
                    $v = trim(preg_replace('/\s+/u', ' ', str_replace(',', ' ', sanitize_text_field($v))));
                    $atual = $base ? (string) get_post_meta($base->ID, $ch['kw'], true) : '';
                    if ($v !== '' && $ch['kw'] !== '_suds_seo_kw' && $ch['kw'] !== '_yoast_wpseo_focuskw') {   // várias palavras: a nova primeiro
                        $lista = [$v];
                        foreach (array_slice(explode(',', $atual), 1) as $x) { $x = trim($x); if ($x !== '' && mb_strtolower($x) !== mb_strtolower($v)) { $lista[] = $x; } }
                        $v = implode(',', $lista);
                    }
                } else {
                    $v = suds_planner_seo_limpa_modelo($v);
                }
                $plano['seo'][$ch[$k]] = $v;
            }
        }
    }
    return [$plano, $erros];
}

// ---------- gravar ----------
function suds_planner_conteudo_gravar($id, $plano) {
    if (!empty($plano['post'])) {
        $r = wp_update_post(wp_slash(['ID' => $id] + $plano['post']), true);
        if (is_wp_error($r)) { return $r; }
    }
    if (array_key_exists('modelo_pagina', $plano)) {
        if ($plano['modelo_pagina'] === '') { delete_post_meta($id, '_wp_page_template'); } else { update_post_meta($id, '_wp_page_template', $plano['modelo_pagina']); }
    }
    if (array_key_exists('imagem', $plano)) {
        if ($plano['imagem'] > 0) { set_post_thumbnail($id, $plano['imagem']); } else { delete_post_thumbnail($id); }
    }
    foreach ($plano['termos'] ?? [] as $tax => $t) {
        $ids = $t['ids'];
        foreach ($t['criar'] as $nome) {
            $novo = wp_insert_term($nome, $tax);
            if (is_wp_error($novo)) {
                $existe = $novo->get_error_data('term_exists');
                if (!$existe) { return $novo; }
                $ids[] = (int) $existe;
            } else {
                $ids[] = (int) $novo['term_id'];
            }
        }
        $r = wp_set_object_terms($id, array_values(array_unique($ids)), $tax, false);
        if (is_wp_error($r)) { return $r; }
    }
    foreach ($plano['campos'] ?? [] as $chave => $v) { update_field($chave, $v, $id); }
    if (!empty($plano['elementor'])) {
        $dados = suds_planner_conteudo_el_dados($id) ?: [];
        foreach ($plano['elementor'] as $ref => $v) {
            list($elid, $caminho) = explode(':', $ref, 2);
            suds_planner_conteudo_el_muda($dados, $elid, $caminho, $v);
        }
        suds_planner_conteudo_el_salvar($id, $dados);
    }
    foreach ($plano['seo'] ?? [] as $meta => $v) {
        if ($v === '') { delete_post_meta($id, $meta); } else { update_post_meta($id, $meta, wp_slash($v)); }
    }
    clean_post_cache($id);
    return true;
}

function suds_planner_conteudo_no_ar($id) {
    if (get_post_status($id) === 'publish' && function_exists('suds_planner_webp_limpa_cache')) { suds_planner_webp_limpa_cache(); }
}

// copia o modelo num rascunho novo: campos do post, meta (menos a da lista), termos e imagem
function suds_planner_conteudo_duplicar($modelo, $status) {
    $id = wp_insert_post(wp_slash([
        'post_type' => $modelo->post_type, 'post_status' => $status, 'post_title' => $modelo->post_title,
        'post_content' => $modelo->post_content, 'post_excerpt' => $modelo->post_excerpt, 'post_parent' => (int) $modelo->post_parent,
        'menu_order' => (int) $modelo->menu_order, 'comment_status' => $modelo->comment_status, 'ping_status' => $modelo->ping_status,
        'post_author' => get_current_user_id(),
    ]), true);
    if (is_wp_error($id)) { return $id; }
    foreach ((array) get_post_meta($modelo->ID) as $k => $vals) {
        if (in_array($k, SUDS_PLANNER_CONTEUDO_NAO_COPIA, true) || stripos($k, 'canonical') !== false) { continue; }
        foreach ((array) $vals as $v) { add_post_meta($id, $k, wp_slash(maybe_unserialize($v))); }
    }
    foreach (suds_planner_conteudo_taxonomias($modelo->post_type) as $tax) {
        $ids = suds_planner_conteudo_termo_ids($modelo, $tax->name);
        if ($ids) { wp_set_object_terms($id, $ids, $tax->name, false); }
    }
    suds_planner_conteudo_el_cache($id);
    return $id;
}

// ---------- rotas ----------
function suds_planner_conteudo_post($id) {
    $p = $id > 0 ? get_post($id) : null;
    if (!$p || !suds_planner_conteudo_tipo_ok($p->post_type) || in_array($p->post_status, ['trash', 'auto-draft', 'inherit'], true)) {
        return suds_planner_conteudo_erro('conteúdo não encontrado', 404);
    }
    if (!current_user_can('edit_post', $p->ID)) { return suds_planner_conteudo_erro('o usuário da ficha não pode editar este conteúdo', 403); }
    return $p;
}

function suds_planner_conteudo_item($id) {
    $p = get_post($id);
    $pt = get_post_type_object($p->post_type);
    $el = suds_planner_conteudo_el_usa($p->ID);
    $img = (int) get_post_thumbnail_id($p);
    $out = [
        'id' => (int) $p->ID, 'post_type' => $p->post_type, 'tipo_nome' => $pt ? $pt->labels->singular_name : $p->post_type,
        'titulo' => $p->post_title, 'slug' => $p->post_name, 'status' => $p->post_status, 'link' => get_permalink($p),
        'editar' => admin_url('post.php?post=' . $p->ID . '&action=' . ($el ? 'elementor' : 'edit')),
        'data' => $p->post_date, 'modificado' => $p->post_modified, 'pai' => (int) $p->post_parent,
        'modelo_pagina' => (string) get_post_meta($p->ID, '_wp_page_template', true),
        'elementor' => $el, 'conteudo' => $el ? null : $p->post_content, 'resumo' => $p->post_excerpt,
        'imagem' => $img ? ['id' => $img, 'url' => (string) wp_get_attachment_url($img)] : null,
        'termos' => suds_planner_conteudo_termos($p), 'campos' => suds_planner_conteudo_campos_valores($p),
        'seo' => suds_planner_conteudo_seo_ler($p), 'versao' => suds_planner_conteudo_versao($p->ID),
        'desfazer' => count(suds_planner_conteudo_historico($p->ID)),
    ];
    if ($el) { $out['textos_elementor'] = suds_planner_conteudo_el_textos($p->ID); }
    return $out;
}

function suds_planner_conteudo_rest_ler(WP_REST_Request $req) {
    $p = suds_planner_conteudo_post((int) $req['id']);
    return is_wp_error($p) ? $p : suds_planner_conteudo_item($p->ID);
}

function suds_planner_conteudo_rest_criar(WP_REST_Request $req) {
    $d = $req->get_json_params();
    if (!is_array($d)) { return suds_planner_conteudo_erro('corpo JSON inválido'); }
    $modelo = null;
    if (!empty($d['modelo'])) {
        $modelo = suds_planner_conteudo_post((int) $d['modelo']);
        if (is_wp_error($modelo)) { return $modelo; }
    }
    $tipo = isset($d['tipo']) && is_string($d['tipo']) ? $d['tipo'] : ($modelo ? $modelo->post_type : '');
    $pt = suds_planner_conteudo_tipo_ok($tipo);
    if (!$pt) { return suds_planner_conteudo_erro("tipo de conteúdo inválido: $tipo"); }
    if ($modelo && $modelo->post_type !== $tipo) { return suds_planner_conteudo_erro("o modelo é de outro tipo ({$modelo->post_type})"); }
    if (!current_user_can($pt->cap->create_posts ?? $pt->cap->edit_posts)) { return suds_planner_conteudo_erro("o usuário da ficha não pode criar $tipo", 403); }
    $status = isset($d['status']) ? (string) $d['status'] : 'draft';
    if (!in_array($status, ['draft', 'pending'], true)) { return suds_planner_conteudo_erro('conteúdo novo nasce rascunho (draft) ou pendente (pending); publicar é pelo Planner'); }
    if (!$modelo && (!isset($d['titulo']) || !is_string($d['titulo']) || trim($d['titulo']) === '')) { return suds_planner_conteudo_erro('diga o titulo'); }
    list($plano, $erros) = suds_planner_conteudo_plano($tipo, $modelo, $d);
    if ($erros) { return suds_planner_conteudo_erro(implode('; ', $erros), 400, ['erros' => $erros]); }
    if ($modelo) {
        $id = suds_planner_conteudo_duplicar($modelo, $status);
    } else {
        $novo = ['post_type' => $tipo, 'post_status' => $status, 'post_author' => get_current_user_id()] + $plano['post'];
        $id = wp_insert_post(wp_slash($novo), true);
        $plano['post'] = [];
    }
    if (is_wp_error($id)) { return $id; }
    $r = suds_planner_conteudo_gravar($id, $plano);
    if (is_wp_error($r)) { return $r; }
    $out = suds_planner_conteudo_item($id);
    $out['criado'] = true;
    if ($modelo) { $out['modelo'] = (int) $modelo->ID; }
    return $out;
}

function suds_planner_conteudo_rest_editar(WP_REST_Request $req) {
    $p = suds_planner_conteudo_post((int) $req['id']);
    if (is_wp_error($p)) { return $p; }
    $d = $req->get_json_params();
    if (!is_array($d)) { return suds_planner_conteudo_erro('corpo JSON inválido'); }
    if (isset($d['status']) || isset($d['tipo']) || isset($d['modelo'])) { return suds_planner_conteudo_erro('a edição não muda status, tipo nem modelo; publicar é pelo Planner'); }
    $agora = suds_planner_conteudo_versao($p->ID);
    if (!isset($d['versao']) || !is_string($d['versao']) || $d['versao'] === '') { return suds_planner_conteudo_erro('leia o conteúdo antes e mande a versao que veio na leitura'); }
    if (!hash_equals($agora, $d['versao'])) { return suds_planner_conteudo_erro('o conteúdo mudou desde a leitura (alguém mexeu pelo painel?): leia de novo antes de editar', 409, ['versao' => $agora]); }
    list($plano, $erros) = suds_planner_conteudo_plano($p->post_type, $p, $d);
    if ($erros) { return suds_planner_conteudo_erro(implode('; ', $erros), 400, ['erros' => $erros]); }
    if (empty($plano['post']) && count($plano) === 1) { return suds_planner_conteudo_erro('nada para mudar'); }
    $foto = suds_planner_conteudo_foto($p, $plano);
    $r = suds_planner_conteudo_gravar($p->ID, $plano);
    if (is_wp_error($r)) { return $r; }
    $foto['depois'] = suds_planner_conteudo_versao($p->ID);
    $hist = suds_planner_conteudo_historico($p->ID);
    $hist[] = $foto;
    update_post_meta($p->ID, '_suds_planner_antes', wp_slash(array_slice($hist, -SUDS_PLANNER_CONTEUDO_HIST)));
    suds_planner_conteudo_no_ar($p->ID);
    return suds_planner_conteudo_item($p->ID);
}

function suds_planner_conteudo_rest_desfazer(WP_REST_Request $req) {
    $p = suds_planner_conteudo_post((int) $req['id']);
    if (is_wp_error($p)) { return $p; }
    $hist = suds_planner_conteudo_historico($p->ID);
    if (!$hist) { return suds_planner_conteudo_erro('não há mudança do Planner para desfazer', 404); }
    $f = $hist[count($hist) - 1];
    if (!hash_equals((string) ($f['depois'] ?? ''), suds_planner_conteudo_versao($p->ID))) {
        return suds_planner_conteudo_erro('o conteúdo mudou depois da última mudança do Planner: desfazer apagaria o que mudou depois', 409);
    }
    if (!empty($f['post'])) {
        $r = wp_update_post(wp_slash(['ID' => $p->ID] + $f['post']), true);
        if (is_wp_error($r)) { return $r; }
    }
    if (array_key_exists('modelo_pagina', $f)) {
        if ($f['modelo_pagina'] === '') { delete_post_meta($p->ID, '_wp_page_template'); } else { update_post_meta($p->ID, '_wp_page_template', $f['modelo_pagina']); }
    }
    if (array_key_exists('imagem', $f)) {
        if ((int) $f['imagem'] > 0) { set_post_thumbnail($p->ID, (int) $f['imagem']); } else { delete_post_thumbnail($p->ID); }
    }
    foreach ($f['termos'] ?? [] as $tax => $ids) { wp_set_object_terms($p->ID, array_map('intval', (array) $ids), $tax, false); }
    foreach ($f['campos'] ?? [] as $chave => $v) { update_field($chave, $v, $p->ID); }
    if (array_key_exists('elementor', $f)) {
        update_post_meta($p->ID, '_elementor_data', wp_slash((string) $f['elementor']));
        suds_planner_conteudo_el_cache($p->ID);
    }
    foreach ($f['seo'] ?? [] as $meta => $v) {
        if ($v === null) { delete_post_meta($p->ID, $meta); } else { update_post_meta($p->ID, $meta, wp_slash($v)); }
    }
    clean_post_cache($p->ID);
    array_pop($hist);
    if ($hist) { update_post_meta($p->ID, '_suds_planner_antes', wp_slash($hist)); } else { delete_post_meta($p->ID, '_suds_planner_antes'); }
    suds_planner_conteudo_no_ar($p->ID);
    $out = suds_planner_conteudo_item($p->ID);
    $out['desfeito'] = $f['em'] ?? '';
    return $out;
}

add_action('rest_api_init', function () {
    register_rest_route('suds/v1', '/conteudo/tipos', ['methods' => 'GET', 'permission_callback' => 'suds_planner_conteudo_pode',
        'callback' => 'suds_planner_conteudo_rest_tipos']);
    register_rest_route('suds/v1', '/conteudo', ['methods' => 'POST', 'permission_callback' => 'suds_planner_conteudo_pode',
        'callback' => 'suds_planner_conteudo_rest_criar']);
    register_rest_route('suds/v1', '/conteudo/(?P<id>\d+)', [
        ['methods' => 'GET', 'permission_callback' => 'suds_planner_conteudo_pode', 'callback' => 'suds_planner_conteudo_rest_ler'],
        ['methods' => 'POST', 'permission_callback' => 'suds_planner_conteudo_pode', 'callback' => 'suds_planner_conteudo_rest_editar'],
    ]);
    register_rest_route('suds/v1', '/conteudo/(?P<id>\d+)/desfazer', ['methods' => 'POST', 'permission_callback' => 'suds_planner_conteudo_pode',
        'callback' => 'suds_planner_conteudo_rest_desfazer']);
});
