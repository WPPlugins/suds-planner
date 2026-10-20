<?php
/**
 * SUDS Planner: SEO do site (1.4). Assume o lugar do Rank Math e do SEOPress quando eles saem, sem perder nada:
 * - título, descrição, canonical, robots, Open Graph, Twitter e schema (JSON-LD) de cada página;
 * - valores próprios (_suds_seo_*) e, vazios, os que o Rank Math ou o SEOPress deixaram salvos no post e nas opções
 *   (os dados deles nunca são apagados nem alterados: reativar o plugin antigo volta tudo como era); 1.5.1: só os do
 *   plugin que estava ativo quando o SUDS assumiu (dados velhos do outro, de antes de uma troca, não voltam ao ar);
 * - colunas "Título SEO" e "Descrição SEO" na lista de posts e páginas, com edição rápida;
 * - o que os relatórios do Planner precisam: a tag do GA4 e a verificação do Search Console que o plugin antigo punha,
 *   e o endereço do sitemap enviado ao Search Console (sitemap_index.xml, sitemaps.xml) respondendo;
 * - URLs que não mudam: redirecionamentos importados, 301 sozinho quando o endereço de um post publicado muda,
 *   /category/ fora da URL e anexos levados ao post, se o plugin antigo fazia isso;
 * - sitemap e robots como o plugin antigo deixava (tipos e taxonomias fora, taxonomia noindex por padrão) e uma meta
 *   description só no <head> (1.5.1);
 * - REST suds/v1/seo (1.5, token do Planner): a palavra principal de cada página, que o pool de palavras-chave lê e grava.
 * Com Rank Math, Yoast, AIOSEO, SEOPress, The SEO Framework ou Slim SEO ativos, nada disto roda (não duplica nada),
 * fora a rota: com o Rank Math ou o SEOPress, ela lê e grava a palavra principal no campo dele.
 * Tudo funciona em qualquer site, com ou sem o token do Planner.
 */
if (!defined('ABSPATH')) { exit; }

define('SUDS_PLANNER_SEO_DB', '1');

// ---------- quando o SEO do plugin roda ----------
function suds_planner_seo_conflito() {
    $outros = [
        'Rank Math'         => defined('RANK_MATH_VERSION') || class_exists('RankMath'),
        'Yoast SEO'         => defined('WPSEO_VERSION'),
        'All in One SEO'    => defined('AIOSEO_VERSION') || function_exists('aioseo'),
        'SEOPress'          => defined('SEOPRESS_VERSION'),
        'The SEO Framework' => defined('THE_SEO_FRAMEWORK_VERSION'),
        'Slim SEO'          => defined('SLIM_SEO_VER'),
    ];
    foreach ($outros as $nome => $ativo) {
        if ($ativo) { return $nome; }
    }
    return '';
}

function suds_planner_seo_ligado() {
    return suds_planner_seo_cfg('desligado') !== '1' && suds_planner_seo_conflito() === '';
}

// tipos de post com SEO: os públicos com tela no admin (sem anexos e modelos do Elementor)
function suds_planner_seo_tipos() {
    $t = get_post_types(['public' => true, 'show_ui' => true]);
    unset($t['attachment'], $t['elementor_library'], $t['e-floating-buttons']);
    return array_values($t);
}

// ---------- configurações: as do plugin e as que o Rank Math e o SEOPress deixaram ----------
function suds_planner_seo_cfg($k) {
    $o = get_option('suds_planner_seo_cfg', []);
    return (is_array($o) && isset($o[$k]) && is_scalar($o[$k])) ? trim((string) $o[$k]) : '';
}

// ---------- de quem herdar: o plugin de SEO que estava ativo quando o SUDS assumiu ----------
// Um site que trocou do Rank Math para o SEOPress (ou o contrário) guarda os dados velhos do primeiro nos posts; no ar
// valiam só os do ativo. rank_math | seopress | ambos (não se sabe: os dois, o Rank Math primeiro, como na 1.4).
function suds_planner_seo_de() {
    $c = suds_planner_seo_cfg('herdar');
    if ($c === 'rank_math' || $c === 'seopress' || $c === 'ambos') { return $c; }
    $o = get_option('suds_planner_seo_de');
    return ($o === 'rank_math' || $o === 'seopress') ? $o : 'ambos';
}
function suds_planner_seo_herda($plugin) {
    $de = suds_planner_seo_de();
    return $de === 'ambos' || $de === $plugin;
}
// o plugin dono de um campo salvo no post ou no termo (rank_math_* ou _seopress_*); os nossos sempre valem
function suds_planner_seo_herda_chave($k) {
    if (strpos($k, 'rank_math') === 0) { return suds_planner_seo_herda('rank_math'); }
    if (strpos($k, '_seopress') === 0) { return suds_planner_seo_herda('seopress'); }
    return true;
}
function suds_planner_seo_meta($id, $k, $termo = false) {
    if (!suds_planner_seo_herda_chave($k)) { return ''; }
    return $termo ? get_term_meta($id, $k, true) : get_post_meta($id, $k, true);
}
// site que trocou antes da 1.5.1, sem o registro: o plugin desativado por último (o WordPress guarda uma semana) ou o
// único dos dois ainda instalado
function suds_planner_seo_de_adivinha() {
    $arq = ['rank_math' => 'seo-by-rank-math/rank-math.php', 'seopress' => 'wp-seopress/seopress.php'];
    $rec = get_option('recently_activated');
    $quando = [];
    foreach ($arq as $p => $f) {
        if (is_array($rec) && isset($rec[$f])) { $quando[$p] = (int) $rec[$f]; }
    }
    if ($quando) {
        arsort($quando);
        return (string) key($quando);
    }
    $tem = array_keys(array_filter($arq, function ($f) { return file_exists(WP_PLUGIN_DIR . '/' . $f); }));
    return count($tem) === 1 ? $tem[0] : 'ambos';
}

function suds_planner_seo_rm($grupo, $chave) {
    if (!suds_planner_seo_herda('rank_math')) { return null; }
    $o = get_option('rank-math-options-' . $grupo);
    return (is_array($o) && isset($o[$chave])) ? $o[$chave] : null;
}
function suds_planner_seo_sp($grupo, $chave) {
    if (!suds_planner_seo_herda('seopress')) { return null; }
    $o = get_option('seopress_' . $grupo . '_option_name');
    return (is_array($o) && isset($o[$chave])) ? $o[$chave] : null;
}
function suds_planner_seo_um(...$vs) {
    foreach ($vs as $v) {
        if (is_scalar($v) && trim((string) $v) !== '') { return trim((string) $v); }
    }
    return '';
}

// o valor que o plugin antigo usava para cada configuração (vazio = nenhum)
function suds_planner_seo_herdado($k) {
    $um = 'suds_planner_seo_um';
    $rm = function ($c, $g = 'titles') { return suds_planner_seo_rm($g, $c); };
    $sp = function ($c, $g = 'social') { return suds_planner_seo_sp($g, $c); };
    $end = $rm('local_address');
    $end = is_array($end) ? $end : [];
    $spt = $sp('seopress_titles_single_titles', 'titles');
    $spt = is_array($spt) && isset($spt['post']) && is_array($spt['post']) ? $spt['post'] : [];
    switch ($k) {
        case 'sep':           return $um($rm('title_separator'), $sp('seopress_titles_sep', 'titles'));
        case 'modelo_titulo': return $um($rm('pt_post_title'), $spt['title'] ?? '');
        case 'modelo_desc':   return $um($rm('pt_post_description'), $spt['description'] ?? '');
        case 'home_titulo':   return $um($rm('homepage_title'), $sp('seopress_titles_home_site_title', 'titles'));
        case 'home_desc':     return $um($rm('homepage_description'), $sp('seopress_titles_home_site_desc', 'titles'));
        case 'org_nome':      return $um($rm('knowledgegraph_name'), $sp('seopress_social_knowledge_name'));
        case 'org_logo':      return $um($rm('knowledgegraph_logo'), $sp('seopress_social_knowledge_img'));
        case 'org_tel':       return $um($rm('phone'), $sp('seopress_social_knowledge_phone'));
        case 'org_email':     return $um($rm('email'), $sp('seopress_social_knowledge_email'));
        case 'org_rua':       return $um($end['streetAddress'] ?? '', $sp('seopress_social_knowledge_street'));
        case 'org_cidade':    return $um($end['addressLocality'] ?? '', $sp('seopress_social_knowledge_locality'));
        case 'org_estado':    return $um($end['addressRegion'] ?? '', $sp('seopress_social_knowledge_region'));
        case 'org_cep':       return $um($end['postalCode'] ?? '', $sp('seopress_social_knowledge_postal_code'));
        case 'org_pais':      return $um($end['addressCountry'] ?? '', $sp('seopress_social_knowledge_country'));
        case 'imagem':        return $um($rm('open_graph_image'), $sp('seopress_social_facebook_img'));
        case 'verif_google':  return $um(suds_planner_seo_rm('general', 'google_verify'), suds_planner_seo_sp('advanced', 'seopress_advanced_advanced_google'));
        case 'verif_bing':    return $um(suds_planner_seo_rm('general', 'bing_verify'), suds_planner_seo_sp('advanced', 'seopress_advanced_advanced_bing'));
        case 'org_tipo':
            $t = $rm('knowledgegraph_type');
            if ($t === 'person') { return 'Person'; }
            if ($t === 'company') { return $um($rm('local_business_type'), 'Organization'); }
            $t = $sp('seopress_social_knowledge_type');
            return (is_string($t) && $t !== '' && $t !== 'none') ? $t : '';
        case 'perfis':
            $p = [$rm('social_url_facebook')];
            $tw = $rm('twitter_author_names');
            if (is_string($tw) && trim($tw) !== '') { $p[] = 'https://x.com/' . ltrim(trim($tw), '@'); }
            $p = array_merge($p, preg_split('/\R/', (string) $rm('social_additional_profiles')));
            foreach (['facebook', 'instagram', 'linkedin', 'youtube', 'pinterest'] as $r) { $p[] = $sp('seopress_social_accounts_' . $r); }
            $tw = $sp('seopress_social_accounts_twitter');
            if (is_string($tw) && trim($tw) !== '') { $p[] = preg_match('#^https?://#', trim($tw)) ? trim($tw) : 'https://x.com/' . ltrim(trim($tw), '@'); }
            $p = array_merge($p, preg_split('/\R/', (string) $sp('seopress_social_accounts_extra')));
            $ok = [];
            foreach ($p as $u) {
                $u = is_string($u) ? trim($u) : '';
                if ($u !== '' && preg_match('#^https?://#i', $u) && !in_array($u, $ok, true)) { $ok[] = $u; }
            }
            return implode("\n", $ok);
        case 'ga4':
            $o = get_option('rank_math_google_analytic_options');
            $mods = get_option('rank_math_modules');
            if (suds_planner_seo_herda('rank_math') && is_array($o) && !empty($o['install_code']) && !empty($o['measurement_id'])
                && (!is_array($mods) || in_array('analytics', $mods, true))) {
                return (string) $o['measurement_id'];
            }
            $t = get_option('seopress_toggle');
            if ((string) suds_planner_seo_sp('google_analytics', 'seopress_google_analytics_enable') === '1'
                && (!is_array($t) || (string) ($t['toggle-google-analytics'] ?? '') === '1')) {
                return $um(suds_planner_seo_sp('google_analytics', 'seopress_google_analytics_ga4'));
            }
            return '';
    }
    return '';
}

// a configuração em uso: a do plugin; vazia, a herdada
function suds_planner_seo_get($k) {
    $v = suds_planner_seo_cfg($k);
    return $v !== '' ? $v : suds_planner_seo_herdado($k);
}

function suds_planner_seo_sep() {
    $s = suds_planner_seo_get('sep');
    return $s !== '' ? html_entity_decode($s, ENT_QUOTES, 'UTF-8') : '-';
}

// ---------- textos ----------
function suds_planner_seo_limpo($t) {
    $t = html_entity_decode(wp_strip_all_tags((string) $t, true), ENT_QUOTES, 'UTF-8');
    return trim(preg_replace('/\s+/u', ' ', $t));
}

function suds_planner_seo_corta($t, $max = 160) {
    $t = suds_planner_seo_limpo($t);
    if (mb_strlen($t) <= $max) { return $t; }
    $c = preg_replace('/\s+\S*$/u', '', mb_substr($t, 0, $max + 1));
    return rtrim($c !== '' ? $c : mb_substr($t, 0, $max), " ,.;:-\u{2013}\u{2014}");
}

// resumo automático (sem rodar os filtros do conteúdo: o Elementor já salva o texto da página no post_content)
function suds_planner_seo_resumo_auto($post) {
    $t = $post->post_excerpt !== '' ? $post->post_excerpt : strip_shortcodes($post->post_content);
    return suds_planner_seo_corta($t, 160);
}

function suds_planner_seo_titulo_post($post) {
    return suds_planner_seo_limpo(get_the_title($post));
}

// variáveis dos modelos: %title% (Rank Math) e %%post_title%% (SEOPress); as desconhecidas somem
function suds_planner_seo_vars($texto, $post = null, $extra = []) {
    $texto = is_string($texto) ? $texto : '';
    if (strpos($texto, '%') === false) { return trim($texto); }
    $sep = suds_planner_seo_sep();
    $pag = max((int) get_query_var('paged'), (int) get_query_var('page'));
    $pagina = $pag > 1 ? $sep . ' Página ' . $pag : '';
    $v = [
        'sep' => $sep, 'sitename' => get_bloginfo('name'), 'sitetitle' => get_bloginfo('name'),
        'sitedesc' => get_bloginfo('description'), 'tagline' => get_bloginfo('description'),
        'currentyear' => wp_date('Y'), 'currentmonth' => wp_date('F'), 'currentday' => wp_date('j'),
        'currentdate' => wp_date(get_option('date_format')), 'page' => $pagina, 'current_pagination' => $pagina,
    ];
    if ($post instanceof WP_Post) {
        $cats = $post->post_type === 'post' ? get_the_category($post->ID) : [];
        $cat = $cats ? $cats[0]->name : '';
        $autor = get_userdata((int) $post->post_author);
        $tipo = get_post_type_object($post->post_type);
        $titulo = suds_planner_seo_titulo_post($post);
        $resumo = suds_planner_seo_resumo_auto($post);
        $kw = suds_planner_seo_valor($post, 'kw');
        $v = array_merge($v, [
            'title' => $titulo, 'post_title' => $titulo, 'excerpt' => $resumo, 'post_excerpt' => $resumo,
            'excerpt_only' => suds_planner_seo_limpo($post->post_excerpt), 'category' => $cat, 'post_category' => $cat,
            'primary_category' => $cat, 'name' => $autor ? $autor->display_name : '', 'post_author' => $autor ? $autor->display_name : '',
            'date' => get_the_date('', $post), 'post_date' => get_the_date('', $post), 'modified' => get_the_modified_date('', $post),
            'parent_title' => $post->post_parent ? suds_planner_seo_titulo_post(get_post($post->post_parent)) : '',
            'id' => (string) $post->ID, 'focuskw' => $kw['valor'], 'target_keyword' => $kw['valor'],
            'pt_single' => $tipo ? $tipo->labels->singular_name : '', 'pt_plural' => $tipo ? $tipo->labels->name : '',
            'cpt_plural' => $tipo ? $tipo->labels->name : '',
        ]);
    }
    $v = array_merge($v, $extra);
    $out = preg_replace_callback('/%%([a-z0-9_]+)%%|%([a-z0-9_]+)(?:\(([^)%]*)\))?%/i', function ($m) use ($v, $post) {
        $k = strtolower($m[1] !== '' ? $m[1] : $m[2]);
        // campo personalizado do post: %customfield(nome)% (Rank Math) e %%_cf_nome%% (SEOPress)
        $cf = '';
        if ($k === 'customfield' && isset($m[3])) { $cf = trim($m[3]); }
        if (strpos($m[1], '_cf_') === 0) { $cf = substr($m[1], 4); }
        if ($cf !== '') {
            $x = $post instanceof WP_Post ? get_post_meta($post->ID, $cf, true) : '';
            return is_scalar($x) ? (string) $x : '';
        }
        return isset($v[$k]) ? (string) $v[$k] : '';
    }, $texto);
    $out = suds_planner_seo_limpo($out);
    if ($sep !== '') {      // separador sobrando no começo, no fim ou repetido (variável vazia)
        $q = preg_quote($sep, '/');
        $out = preg_replace('/^(?:' . $q . '\s*)+|(?:\s*' . $q . ')+$/u', '', $out);
        $out = preg_replace('/' . $q . '(?:\s*' . $q . ')+/u', $sep, $out);
    }
    return trim($out);
}

// ---------- valores de cada post: o próprio, o do Rank Math, o do SEOPress, o modelo ----------
/**
 * O valor em uso de um campo do post e de onde ele veio.
 * campo: title | desc | kw. origem: suds | rank_math | seopress | modelo ('' = nenhum).
 */
function suds_planner_seo_valor($post, $campo) {
    $post = get_post($post);
    if (!$post) { return ['valor' => '', 'origem' => '']; }
    $chaves = [
        'title' => ['_suds_seo_title', 'rank_math_title', '_seopress_titles_title'],
        'desc'  => ['_suds_seo_desc', 'rank_math_description', '_seopress_titles_desc'],
        'kw'    => ['_suds_seo_kw', 'rank_math_focus_keyword', '_seopress_analysis_target_kw'],
    ];
    if (!isset($chaves[$campo])) { return ['valor' => '', 'origem' => '']; }
    $origens = ['suds', 'rank_math', 'seopress'];
    foreach ($chaves[$campo] as $i => $k) {
        $v = suds_planner_seo_meta($post->ID, $k);
        if (!is_string($v) || trim($v) === '') { continue; }
        if ($campo === 'kw') {      // o Rank Math guarda várias separadas por vírgula: a primeira é a principal
            $p = explode(',', $v);
            return ['valor' => trim($p[0]), 'origem' => $origens[$i]];
        }
        $v = suds_planner_seo_vars($v, $post);
        if ($v !== '') { return ['valor' => $v, 'origem' => $origens[$i]]; }
    }
    if ($campo === 'kw') { return ['valor' => '', 'origem' => '']; }
    $modelo = suds_planner_seo_cfg($campo === 'title' ? 'modelo_titulo' : 'modelo_desc');
    if ($modelo === '') {
        $modelo = suds_planner_seo_um(suds_planner_seo_rm('titles', 'pt_' . $post->post_type . ($campo === 'title' ? '_title' : '_description')));
    }
    if ($modelo === '') {
        $spt = suds_planner_seo_sp('titles', 'seopress_titles_single_titles');
        $k = $campo === 'title' ? 'title' : 'description';
        $modelo = (is_array($spt) && isset($spt[$post->post_type][$k])) ? suds_planner_seo_um($spt[$post->post_type][$k]) : '';
    }
    if ($modelo === '') { $modelo = $campo === 'title' ? '%title% %sep% %sitename%' : '%excerpt%'; }
    $v = suds_planner_seo_vars($modelo, $post);
    if ($v === '') { $v = $campo === 'title' ? suds_planner_seo_titulo_post($post) : suds_planner_seo_resumo_auto($post); }
    return ['valor' => $v, 'origem' => 'modelo'];
}

function suds_planner_seo_origem_txt($o) {
    $m = ['suds' => 'Do SUDS Planner', 'rank_math' => 'Herdado do Rank Math', 'seopress' => 'Herdado do SEOPress', 'modelo' => 'Gerado pelo modelo'];
    return $m[$o] ?? '';
}

function suds_planner_seo_home($campo) {
    $v = suds_planner_seo_get($campo === 'title' ? 'home_titulo' : 'home_desc');
    if ($v === '') { $v = $campo === 'title' ? '%sitename% %sep% %sitedesc%' : '%sitedesc%'; }
    return suds_planner_seo_vars($v);
}

function suds_planner_seo_termo($termo, $campo) {
    $chaves = $campo === 'title' ? ['_suds_seo_title', 'rank_math_title', '_seopress_titles_title'] : ['_suds_seo_desc', 'rank_math_description', '_seopress_titles_desc'];
    $nome = suds_planner_seo_limpo($termo->name);
    $desc = suds_planner_seo_corta($termo->description);
    $extra = ['term_title' => $nome, 'term' => $nome, 'title' => $nome, 'category' => $nome, 'tag' => $nome, '_category_title' => $nome,
              'tag_title' => $nome, 'term_description' => $desc, '_category_description' => $desc, 'category_description' => $desc,
              'tag_description' => $desc];
    foreach ($chaves as $k) {
        $v = suds_planner_seo_meta($termo->term_id, $k, true);
        if (is_string($v) && trim($v) !== '') {
            $v = suds_planner_seo_vars($v, null, $extra);
            if ($v !== '') { return $v; }
        }
    }
    // o modelo da taxonomia: o do Rank Math, o do SEOPress ou "categoria | site"
    $spt = suds_planner_seo_sp('titles', 'seopress_titles_tax_titles');
    $modelo = suds_planner_seo_um(
        suds_planner_seo_rm('titles', 'tax_' . $termo->taxonomy . ($campo === 'title' ? '_title' : '_description')),
        is_array($spt) && isset($spt[$termo->taxonomy][$campo === 'title' ? 'title' : 'description']) ? $spt[$termo->taxonomy][$campo === 'title' ? 'title' : 'description'] : '',
        $campo === 'title' ? '%term_title% %page% %sep% %sitename%' : '%term_description%'
    );
    return suds_planner_seo_vars($modelo, null, $extra);
}

// noindex por padrão de um tipo de post ou de uma taxonomia, como o plugin antigo deixava
function suds_planner_seo_pt_noindex($tipo) {
    $pr = suds_planner_seo_rm('titles', 'pt_' . $tipo . '_robots');
    if (suds_planner_seo_rm('titles', 'pt_' . $tipo . '_custom_robots') === 'on' && is_array($pr)) { return in_array('noindex', $pr, true); }
    $spt = suds_planner_seo_sp('titles', 'seopress_titles_single_titles');
    return is_array($spt) && !empty($spt[$tipo]['noindex']);
}
function suds_planner_seo_tax_noindex($tax) {
    $tr = suds_planner_seo_rm('titles', 'tax_' . $tax . '_robots');
    if (suds_planner_seo_rm('titles', 'tax_' . $tax . '_custom_robots') === 'on' && is_array($tr)) { return in_array('noindex', $tr, true); }
    $spt = suds_planner_seo_sp('titles', 'seopress_titles_tax_titles');
    return is_array($spt) && !empty($spt[$tax]['noindex']);
}

// noindex e nofollow do post: o do SUDS (1 = não indexar, 0 = indexar), o do Rank Math, o do SEOPress, o padrão do tipo
function suds_planner_seo_robots_post($post) {
    $r = ['noindex' => false, 'nofollow' => false];
    $rm = suds_planner_seo_meta($post->ID, 'rank_math_robots');
    if (is_array($rm) && $rm) {
        $r['noindex'] = in_array('noindex', $rm, true);
        $r['nofollow'] = in_array('nofollow', $rm, true);
    } elseif (suds_planner_seo_meta($post->ID, '_seopress_robots_index') === 'yes') {
        $r['noindex'] = true;
    } else {
        $r['noindex'] = suds_planner_seo_pt_noindex($post->post_type);
    }
    if (suds_planner_seo_meta($post->ID, '_seopress_robots_follow') === 'yes') { $r['nofollow'] = true; }
    $own = get_post_meta($post->ID, '_suds_seo_noindex', true);
    if ($own === '1') { $r['noindex'] = true; }
    if ($own === '0') { $r['noindex'] = false; }
    return $r;
}

function suds_planner_seo_canonical_post($post) {
    foreach (['_suds_seo_canonical', 'rank_math_canonical_url', '_seopress_robots_canonical'] as $k) {
        $v = suds_planner_seo_meta($post->ID, $k);
        if (is_string($v) && preg_match('#^https?://\S+$#i', trim($v))) { return trim($v); }
    }
    return '';
}

// ---------- o que a página atual usa ----------
function suds_planner_seo_titulo_atual() {
    $o = get_queried_object();
    if (is_front_page() && is_home()) { return suds_planner_seo_home('title'); }
    if ((is_singular() || is_home()) && $o instanceof WP_Post) { return suds_planner_seo_valor($o, 'title')['valor']; }
    if ((is_category() || is_tag() || is_tax()) && $o instanceof WP_Term) { return suds_planner_seo_termo($o, 'title'); }
    return '';
}

function suds_planner_seo_desc_atual() {
    $o = get_queried_object();
    if (is_front_page() && is_home()) { return suds_planner_seo_home('desc'); }
    if ((is_singular() || is_home()) && $o instanceof WP_Post) { return suds_planner_seo_valor($o, 'desc')['valor']; }
    if ((is_category() || is_tag() || is_tax()) && $o instanceof WP_Term) { return suds_planner_seo_termo($o, 'desc'); }
    if (is_author() && $o instanceof WP_User) { return suds_planner_seo_corta(get_the_author_meta('description', $o->ID)); }
    return '';
}

function suds_planner_seo_url_atual() {
    if (is_search() || is_404()) { return ''; }
    if (is_singular()) { return (string) wp_get_canonical_url(); }
    $o = get_queried_object();
    if (is_front_page() && is_home()) { $u = home_url('/'); }
    elseif (is_home() && $o instanceof WP_Post) { $u = get_permalink($o); }
    elseif ((is_category() || is_tag() || is_tax()) && $o instanceof WP_Term) { $u = get_term_link($o); }
    elseif (is_post_type_archive()) { $u = get_post_type_archive_link((string) get_query_var('post_type')); }
    elseif (is_author() && $o instanceof WP_User) { $u = get_author_posts_url($o->ID); }
    else { return ''; }
    if (!is_string($u) || $u === '') { return ''; }
    $pag = max(1, (int) get_query_var('paged'));
    if ($pag > 1) {
        $u = get_option('permalink_structure') ? trailingslashit($u) . user_trailingslashit('page/' . $pag, 'paged') : add_query_arg('paged', $pag, $u);
    }
    return $u;
}

// imagem de compartilhamento: a do Rank Math ou do SEOPress no post, a destacada, a padrão
function suds_planner_seo_imagem() {
    $o = get_queried_object();
    if (is_singular() && $o instanceof WP_Post) {
        foreach (['rank_math_facebook_image', '_seopress_social_fb_img'] as $k) {
            $v = suds_planner_seo_meta($o->ID, $k);
            if (is_string($v) && preg_match('#^https?://#i', $v)) { return ['url' => $v, 'w' => 0, 'h' => 0, 'alt' => '']; }
        }
        $id = get_post_thumbnail_id($o);
        if ($id) {
            $src = wp_get_attachment_image_src($id, 'full');
            if ($src) {
                return ['url' => $src[0], 'w' => (int) $src[1], 'h' => (int) $src[2],
                        'alt' => suds_planner_seo_limpo(get_post_meta($id, '_wp_attachment_image_alt', true))];
            }
        }
    }
    $u = suds_planner_seo_get('imagem');
    return preg_match('#^https?://#i', $u) ? ['url' => $u, 'w' => 0, 'h' => 0, 'alt' => ''] : null;
}

// ---------- head ----------
add_filter('pre_get_document_title', function ($t) {
    if (!suds_planner_seo_ligado() || is_feed()) { return $t; }
    $x = suds_planner_seo_titulo_atual();
    return $x !== '' ? $x : $t;
}, 15);
add_filter('wp_title', function ($t) {     // temas antigos, sem title-tag
    if (!suds_planner_seo_ligado() || is_feed()) { return $t; }
    $x = suds_planner_seo_titulo_atual();
    return $x !== '' ? $x : $t;
}, 15);

add_filter('get_canonical_url', function ($url, $post) {
    if (!suds_planner_seo_ligado()) { return $url; }
    $c = suds_planner_seo_canonical_post($post);
    return $c !== '' ? $c : $url;
}, 10, 2);

add_filter('wp_robots', function ($r) {
    if (!suds_planner_seo_ligado()) { return $r; }
    $o = get_queried_object();
    $ni = false;
    $nf = false;
    if (function_exists('suds_planner_showing_target') && suds_planner_showing_target()) {
        $ni = true;
        $nf = true;
    } elseif (is_singular() && $o instanceof WP_Post) {
        $x = suds_planner_seo_robots_post($o);
        $ni = $x['noindex'];
        $nf = $x['nofollow'];
    } elseif (is_search() || is_404() || is_date()) {
        $ni = true;
    } elseif (is_author()) {
        $ar = suds_planner_seo_rm('titles', 'author_robots');
        $ni = suds_planner_seo_rm('titles', 'author_custom_robots') === 'on' && is_array($ar) ? in_array('noindex', $ar, true) : true;
    } elseif ((is_category() || is_tag() || is_tax()) && $o instanceof WP_Term) {
        // o do termo (o "index" do Rank Math vale por cima do padrão da taxonomia), o padrão da taxonomia, termo vazio
        $tr = suds_planner_seo_meta($o->term_id, 'rank_math_robots', true);
        if (is_array($tr) && in_array('index', $tr, true)) {
            $ni = false;
        } else {
            $ni = (is_array($tr) && in_array('noindex', $tr, true)) || suds_planner_seo_meta($o->term_id, '_seopress_robots_index', true) === 'yes'
                || suds_planner_seo_tax_noindex($o->taxonomy);
        }
        $ni = $ni || (int) $o->count === 0;
    }
    if ($ni) {
        $r['noindex'] = true;
        unset($r['max-image-preview'], $r['max-snippet'], $r['max-video-preview']);
    } elseif (get_option('blog_public')) {
        // deixa o Google e as IAs usarem trechos e imagens grandes (o padrão do Rank Math)
        $r['max-snippet'] = '-1';
        $r['max-video-preview'] = '-1';
        $r['max-image-preview'] = 'large';
    }
    if ($nf) { $r['nofollow'] = true; }
    return $r;
}, 20);

add_filter('jetpack_enable_open_graph', function ($v) { return suds_planner_seo_ligado() ? false : $v; });

add_action('wp_head', function () {
    if (!suds_planner_seo_ligado()) { return; }
    echo "\n<!-- SEO: SUDS Planner " . esc_html(SUDS_PLANNER_VERSION) . " -->\n";
    $desc = suds_planner_seo_desc_atual();
    if ($desc !== '') { printf('<meta name="description" content="%s" />' . "\n", esc_attr($desc)); }
    if (!is_singular()) {       // no singular o canonical sai pelo WordPress (rel_canonical), com o filtro acima
        $c = suds_planner_seo_url_atual();
        if ($c !== '') { printf('<link rel="canonical" href="%s" />' . "\n", esc_url($c)); }
    }
    if (is_front_page()) {
        foreach (['verif_google' => 'google-site-verification', 'verif_bing' => 'msvalidate.01'] as $k => $nome) {
            $v = suds_planner_seo_get($k);
            if ($v !== '') { printf('<meta name="%s" content="%s" />' . "\n", esc_attr($nome), esc_attr($v)); }
        }
    }
    suds_planner_seo_og($desc);
    suds_planner_seo_schema($desc);
    echo "<!-- /SEO: SUDS Planner -->\n";
}, 1);

// outra meta description no <head> (tema ou plugin do site que só se cala com o Rank Math ou o Yoast ativos): fica só a
// nossa. O <head> do wp_head passa por um buffer; sem descrição nossa, a do site fica
function suds_planner_seo_head_nivel($n = null) {
    static $nivel = 0;
    if ($n !== null) { $nivel = $n; }
    return $nivel;
}
function suds_planner_seo_sem_desc_repetida($h) {
    $marca = '<!-- /SEO: SUDS Planner -->';
    $ini = strpos($h, '<!-- SEO: SUDS Planner ');
    $fim = strpos($h, $marca);
    if ($ini === false || $fim === false || $fim < $ini) { return $h; }
    $fim += strlen($marca);
    $nosso = substr($h, $ini, $fim - $ini);
    $re = '/<meta\s[^>]*\bname\s*=\s*(["\']?)description\1(?=[\s\/>])[^>]*>[ \t]*\R?/i';
    if (!preg_match($re, $nosso)) { return $h; }
    return preg_replace($re, '', substr($h, 0, $ini)) . $nosso . preg_replace($re, '', substr($h, $fim));
}
add_action('wp_head', function () {
    if (!suds_planner_seo_ligado() || is_feed()) { return; }
    ob_start();
    suds_planner_seo_head_nivel(ob_get_level());
}, -99999);
add_action('wp_head', function () {
    $n = suds_planner_seo_head_nivel();
    if (!$n || ob_get_level() !== $n) { return; }       // outro código mexeu nos buffers: não toca em nada
    suds_planner_seo_head_nivel(0);
    echo suds_planner_seo_sem_desc_repetida((string) ob_get_clean()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- o HTML que o proprio wp_head acabou de imprimir, so sem as meta description repetidas
}, PHP_INT_MAX);

function suds_planner_seo_og($desc) {
    $o = get_queried_object();
    $titulo = suds_planner_seo_titulo_atual();
    if ($titulo === '') { $titulo = suds_planner_seo_limpo(wp_get_document_title()); }
    $og_t = $titulo;
    $og_d = $desc;
    if (is_singular() && $o instanceof WP_Post) {
        $og_t = suds_planner_seo_um(suds_planner_seo_vars((string) suds_planner_seo_meta($o->ID, 'rank_math_facebook_title'), $o),
                                    suds_planner_seo_vars((string) suds_planner_seo_meta($o->ID, '_seopress_social_fb_title'), $o), $titulo);
        $og_d = suds_planner_seo_um(suds_planner_seo_vars((string) suds_planner_seo_meta($o->ID, 'rank_math_facebook_description'), $o),
                                    suds_planner_seo_vars((string) suds_planner_seo_meta($o->ID, '_seopress_social_fb_desc'), $o), $desc);
    }
    $artigo = is_singular('post');
    $tags = [
        ['property', 'og:locale', get_locale()],
        ['property', 'og:type', $artigo ? 'article' : 'website'],
        ['property', 'og:title', $og_t],
        ['property', 'og:description', $og_d],
        ['property', 'og:url', suds_planner_seo_url_atual()],
        ['property', 'og:site_name', get_bloginfo('name')],
    ];
    if (is_singular() && $o instanceof WP_Post) {
        $tags[] = ['property', 'og:updated_time', get_post_modified_time('c', false, $o)];
        if ($artigo) {
            $tags[] = ['property', 'article:published_time', get_post_time('c', false, $o)];
            $tags[] = ['property', 'article:modified_time', get_post_modified_time('c', false, $o)];
        }
    }
    $img = suds_planner_seo_imagem();
    if ($img) {
        $tags[] = ['property', 'og:image', $img['url']];
        if ($img['w'] && $img['h']) {
            $tags[] = ['property', 'og:image:width', (string) $img['w']];
            $tags[] = ['property', 'og:image:height', (string) $img['h']];
        }
        if ($img['alt'] !== '') { $tags[] = ['property', 'og:image:alt', $img['alt']]; }
    }
    $tags[] = ['name', 'twitter:card', $img ? 'summary_large_image' : 'summary'];
    $tags[] = ['name', 'twitter:title', $og_t];
    $tags[] = ['name', 'twitter:description', $og_d];
    if ($img) { $tags[] = ['name', 'twitter:image', $img['url']]; }
    foreach ($tags as $t) {
        if ((string) $t[2] === '') { continue; }
        $val = in_array($t[1], ['og:url', 'og:image', 'twitter:image'], true) ? esc_url($t[2]) : esc_attr($t[2]);
        printf('<meta %s="%s" content="%s" />' . "\n", esc_attr($t[0]), esc_attr($t[1]), $val); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $val escapado na linha acima (esc_url ou esc_attr)
    }
}

// ---------- schema (JSON-LD) ----------
function suds_planner_seo_org($id) {
    $tipo = suds_planner_seo_get('org_tipo');
    $tipo = preg_match('/^[A-Za-z]+$/', $tipo) ? $tipo : 'Organization';
    $o = ['@type' => $tipo, '@id' => $id, 'name' => suds_planner_seo_um(suds_planner_seo_get('org_nome'), get_bloginfo('name')), 'url' => home_url('/')];
    $logo = suds_planner_seo_get('org_logo');
    if ($logo === '' && has_custom_logo()) { $logo = (string) wp_get_attachment_image_url((int) get_theme_mod('custom_logo'), 'full'); }
    if ($logo !== '') {
        $img = ['@type' => 'ImageObject', '@id' => home_url('/#logo'), 'url' => $logo, 'caption' => $o['name']];
        if ($tipo === 'Person') { $o['image'] = $img; } else { $o['logo'] = $img; $o['image'] = ['@id' => home_url('/#logo')]; }
    }
    $tel = suds_planner_seo_get('org_tel');
    if ($tel !== '') { $o['telephone'] = $tel; }
    $email = suds_planner_seo_get('org_email');
    if ($email !== '' && is_email($email)) { $o['email'] = $email; }
    $end = array_filter([
        'streetAddress' => suds_planner_seo_get('org_rua'), 'addressLocality' => suds_planner_seo_get('org_cidade'),
        'addressRegion' => suds_planner_seo_get('org_estado'), 'postalCode' => suds_planner_seo_get('org_cep'),
        'addressCountry' => suds_planner_seo_get('org_pais'),
    ]);
    if ($end && $tipo !== 'Person') { $o['address'] = array_merge(['@type' => 'PostalAddress'], $end); }
    $perfis = array_values(array_filter(array_map('trim', preg_split('/\R/', suds_planner_seo_get('perfis')))));
    if ($perfis) { $o['sameAs'] = $perfis; }
    return $o;
}

function suds_planner_seo_migalhas() {
    $o = get_queried_object();
    $itens = [['nome' => 'Início', 'url' => home_url('/')]];
    if (is_singular() && $o instanceof WP_Post && !is_front_page()) {
        if ($o->post_type === 'post') {
            $cats = get_the_category($o->ID);
            if ($cats) { $itens[] = ['nome' => suds_planner_seo_limpo($cats[0]->name), 'url' => get_category_link($cats[0]->term_id)]; }
        } elseif (is_post_type_hierarchical($o->post_type)) {
            foreach (array_reverse(get_post_ancestors($o)) as $a) {
                $itens[] = ['nome' => suds_planner_seo_titulo_post(get_post($a)), 'url' => get_permalink($a)];
            }
        }
        $itens[] = ['nome' => suds_planner_seo_titulo_post($o), 'url' => get_permalink($o)];
    } elseif ((is_category() || is_tag() || is_tax()) && $o instanceof WP_Term) {
        $itens[] = ['nome' => suds_planner_seo_limpo($o->name), 'url' => get_term_link($o)];
    }
    return $itens;
}

function suds_planner_seo_schema($desc) {
    if (suds_planner_seo_cfg('sem_schema') === '1') { return; }
    $home = home_url('/');
    $org = $home . '#organization';
    $site = $home . '#website';
    $lang = get_bloginfo('language');
    $g = [suds_planner_seo_org($org), [
        '@type' => 'WebSite', '@id' => $site, 'url' => $home, 'name' => get_bloginfo('name'), 'publisher' => ['@id' => $org],
        'inLanguage' => $lang,
        'potentialAction' => ['@type' => 'SearchAction', 'target' => ['@type' => 'EntryPoint', 'urlTemplate' => home_url('/?s={search_term_string}')],
                              'query-input' => 'required name=search_term_string'],
    ]];
    $d = get_bloginfo('description');
    if ($d !== '') { $g[1]['description'] = suds_planner_seo_limpo($d); }
    $o = get_queried_object();
    if (is_singular() && $o instanceof WP_Post) {
        $url = suds_planner_seo_um((string) wp_get_canonical_url($o), (string) get_permalink($o));
        $titulo = suds_planner_seo_titulo_post($o);
        $pag = [
            '@type' => 'WebPage', '@id' => $url . '#webpage', 'url' => $url, 'name' => suds_planner_seo_titulo_atual(),
            'isPartOf' => ['@id' => $site], 'datePublished' => get_post_time('c', false, $o),
            'dateModified' => get_post_modified_time('c', false, $o), 'inLanguage' => $lang, 'breadcrumb' => ['@id' => $url . '#breadcrumb'],
        ];
        if ($desc !== '') { $pag['description'] = $desc; }
        if (is_front_page()) { $pag['about'] = ['@id' => $org]; }
        $img = suds_planner_seo_imagem();
        if ($img) {
            $im = ['@type' => 'ImageObject', '@id' => $url . '#primaryimage', 'url' => $img['url']];
            if ($img['w'] && $img['h']) { $im['width'] = $img['w']; $im['height'] = $img['h']; }
            $g[] = $im;
            $pag['primaryImageOfPage'] = ['@id' => $url . '#primaryimage'];
        }
        $g[] = $pag;
        $lista = [];
        foreach (suds_planner_seo_migalhas() as $i => $m) {
            $lista[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $m['nome'], 'item' => is_string($m['url']) ? $m['url'] : ''];
        }
        $g[] = ['@type' => 'BreadcrumbList', '@id' => $url . '#breadcrumb', 'itemListElement' => $lista];
        if ($o->post_type === 'post') {
            $autor = get_userdata((int) $o->post_author);
            $art = [
                '@type' => 'BlogPosting', '@id' => $url . '#article', 'headline' => mb_substr($titulo, 0, 110),
                'datePublished' => $pag['datePublished'], 'dateModified' => $pag['dateModified'], 'publisher' => ['@id' => $org],
                'mainEntityOfPage' => ['@id' => $url . '#webpage'], 'isPartOf' => ['@id' => $url . '#webpage'], 'inLanguage' => $lang,
            ];
            if ($desc !== '') { $art['description'] = $desc; }
            if ($img) { $art['image'] = ['@id' => $url . '#primaryimage']; }
            $cats = wp_list_pluck(get_the_category($o->ID), 'name');
            if ($cats) { $art['articleSection'] = implode(', ', array_map('suds_planner_seo_limpo', $cats)); }
            if ($autor) {
                $pid = get_author_posts_url($autor->ID) . '#person';
                $p = ['@type' => 'Person', '@id' => $pid, 'name' => $autor->display_name, 'url' => get_author_posts_url($autor->ID)];
                $bio = suds_planner_seo_corta($autor->description, 300);
                if ($bio !== '') { $p['description'] = $bio; }
                if ($autor->user_url && preg_match('#^https?://#', $autor->user_url)) { $p['sameAs'] = [$autor->user_url]; }
                $g[] = $p;
                $art['author'] = ['@id' => $pid];
            }
            $g[] = $art;
        }
    }
    $json = wp_json_encode(['@context' => 'https://schema.org', '@graph' => $g], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
    if ($json) { wp_print_inline_script_tag($json, ['type' => 'application/ld+json', 'class' => 'suds-planner-schema']); }
}

// ---------- breadcrumbs: os shortcodes do Rank Math e do SEOPress continuam funcionando (sem eles, o texto cru aparece) ----------
function suds_planner_seo_breadcrumb_html() {
    $itens = suds_planner_seo_migalhas();
    if (count($itens) < 2) { return ''; }
    $sep = esc_html(suds_planner_seo_sep());
    $partes = [];
    foreach ($itens as $i => $m) {
        $ultimo = $i === count($itens) - 1;
        $partes[] = $ultimo || !is_string($m['url']) ? '<span class="last">' . esc_html($m['nome']) . '</span>'
                                                    : '<a href="' . esc_url($m['url']) . '">' . esc_html($m['nome']) . '</a>';
    }
    return '<nav aria-label="breadcrumbs" class="suds-breadcrumb rank-math-breadcrumb"><p>' . implode(' <span class="separator">' . $sep . '</span> ', $partes) . '</p></nav>';
}
add_action('init', function () {
    if (!suds_planner_seo_ligado()) { return; }
    foreach (['suds_breadcrumb', 'rank_math_breadcrumb', 'seopress_breadcrumbs'] as $sc) {
        if (!shortcode_exists($sc)) { add_shortcode($sc, 'suds_planner_seo_breadcrumb_html'); }
    }
}, 20);

// ---------- GA4: a tag que o plugin antigo punha (os relatórios e o evento formulario_enviado dependem dela) ----------
function suds_planner_seo_ga4() {
    $v = strtoupper(suds_planner_seo_get('ga4'));
    return preg_match('/^G-[A-Z0-9]{4,}$/', $v) ? $v : '';
}
add_action('wp_footer', function () {
    if (!suds_planner_seo_ligado() || (function_exists('suds_planner_showing_target') && suds_planner_showing_target())) { return; }
    if (is_user_logged_in() && current_user_can('edit_posts')) { return; }    // a equipe do site não conta
    $id = suds_planner_seo_ga4();
    if ($id === '') { return; }
    // outro plugin já cuida do Analytics: não duplica
    if (defined('GOOGLESITEKIT_VERSION') || defined('MONSTERINSIGHTS_VERSION') || defined('EXACTMETRICS_VERSION') || defined('GTM4WP_VERSION')) { return; }
    // no navegador: se o tema ou outro código já configurou esse ID (ou já carregou o gtag), só configura o que falta
    $js = '(function(id){var d=window.dataLayer=window.dataLayer||[];for(var i=0;i<d.length;i++){var x=d[i];if(x&&x[0]==="config"&&x[1]===id){return;}}'
        . 'window.gtag=window.gtag||function(){d.push(arguments);};'
        . 'if(!document.querySelector(\'script[src*="googletagmanager.com/gtag/js"]\')){var s=document.createElement("script");s.async=true;'
        . 's.src="https://www.googletagmanager.com/gtag/js?id="+encodeURIComponent(id);document.head.appendChild(s);gtag("js",new Date());}'
        . 'gtag("config",id);})(' . wp_json_encode($id) . ');';
    wp_print_inline_script_tag($js, ['id' => 'suds-planner-ga4']);
}, 100);

// ---------- sitemap: o do WordPress, sem usuários e sem o que é noindex; o endereço antigo continua respondendo ----------
function suds_planner_seo_noindex_ids() {
    $ids = get_transient('suds_planner_seo_noindex');
    if (is_array($ids)) { return $ids; }
    global $wpdb;
    // noindex (do SUDS e do plugin de onde herda) e post que redireciona para outro endereço (SEOPress)
    $sim = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", '_suds_seo_noindex', '1')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- guardado no transient abaixo
    if (suds_planner_seo_herda('rank_math')) {
        $sim = array_merge($sim, $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", 'rank_math_robots', '%' . $wpdb->esc_like('"noindex"') . '%'))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- guardado no transient abaixo
    }
    if (suds_planner_seo_herda('seopress')) {
        $sim = array_merge($sim, $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE (meta_key = %s AND meta_value = %s) OR (meta_key = %s AND meta_value = %s)", '_seopress_robots_index', 'yes', '_seopress_redirections_enabled', 'yes'))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- guardado no transient abaixo
    }
    $nao = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", '_suds_seo_noindex', '0')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- guardado no transient abaixo
    $ids = array_values(array_diff(array_map('intval', $sim), array_map('intval', $nao)));
    set_transient('suds_planner_seo_noindex', $ids, 12 * HOUR_IN_SECONDS);
    return $ids;
}
function suds_planner_seo_limpa_noindex($mid, $pid, $chave) {
    if (in_array($chave, ['_suds_seo_noindex', 'rank_math_robots', '_seopress_robots_index', '_seopress_redirections_enabled'], true)) { delete_transient('suds_planner_seo_noindex'); }
}
foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $suds_planner_h) {
    add_action($suds_planner_h, 'suds_planner_seo_limpa_noindex', 10, 3);
}
unset($suds_planner_h);

add_filter('wp_sitemaps_add_provider', function ($provider, $nome) {
    return (suds_planner_seo_ligado() && $nome === 'users') ? false : $provider;
}, 10, 2);
// o que o plugin antigo punha no sitemap: tipo de post (Rank Math: todos, menos os desligados; SEOPress: só os marcados,
// de fábrica post, page e product) e taxonomia (os dois: só as marcadas, de fábrica só a categoria); noindex por padrão,
// fora. Sem os dados dele, como o WordPress faz
function suds_planner_seo_pt_no_sitemap($tipo) {
    if (suds_planner_seo_pt_noindex($tipo) || suds_planner_seo_rm('sitemap', 'pt_' . $tipo . '_sitemap') === 'off') { return false; }
    $sp = suds_planner_seo_sp('xml_sitemap', 'seopress_xml_sitemap_post_types_list');
    return !is_array($sp) || !empty($sp[$tipo]['include']);
}
function suds_planner_seo_tax_no_sitemap($tax) {
    if (suds_planner_seo_tax_noindex($tax)) { return false; }
    if (suds_planner_seo_herda('rank_math') && is_array(get_option('rank-math-options-sitemap'))) {
        $v = suds_planner_seo_rm('sitemap', 'tax_' . $tax . '_sitemap');
        if ($v === null ? $tax !== 'category' : $v !== 'on') { return false; }
    }
    $sp = suds_planner_seo_sp('xml_sitemap', 'seopress_xml_sitemap_taxonomies_list');
    return !is_array($sp) || !empty($sp[$tax]['include']);
}
// ids da lista "excluir" do sitemap do Rank Math (posts ou termos, separados por vírgula)
function suds_planner_seo_rm_excluidos($chave) {
    return array_values(array_filter(array_map('intval', explode(',', (string) suds_planner_seo_rm('sitemap', $chave)))));
}
// termos noindex pelo termo (Rank Math, SEOPress), fora do sitemap
function suds_planner_seo_termos_fora() {
    $ids = get_transient('suds_planner_seo_termos_fora');
    if (is_array($ids)) { return $ids; }
    global $wpdb;
    $ids = [];
    if (suds_planner_seo_herda('rank_math')) {
        $ids = $wpdb->get_col($wpdb->prepare("SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key = %s AND meta_value LIKE %s", 'rank_math_robots', '%' . $wpdb->esc_like('"noindex"') . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- guardado no transient abaixo
    }
    if (suds_planner_seo_herda('seopress')) {
        $ids = array_merge($ids, $wpdb->get_col($wpdb->prepare("SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key = %s AND meta_value = %s", '_seopress_robots_index', 'yes'))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- guardado no transient abaixo
    }
    $ids = array_values(array_unique(array_merge(array_map('intval', $ids), suds_planner_seo_rm_excluidos('exclude_terms'))));
    set_transient('suds_planner_seo_termos_fora', $ids, 12 * HOUR_IN_SECONDS);
    return $ids;
}
function suds_planner_seo_limpa_termos($mid, $tid, $chave) {
    if (in_array($chave, ['rank_math_robots', '_seopress_robots_index'], true)) { delete_transient('suds_planner_seo_termos_fora'); }
}
foreach (['added_term_meta', 'updated_term_meta', 'deleted_term_meta'] as $suds_planner_h) {
    add_action($suds_planner_h, 'suds_planner_seo_limpa_termos', 10, 3);
}
unset($suds_planner_h);

add_filter('wp_sitemaps_post_types', function ($tipos) {
    if (!suds_planner_seo_ligado()) { return $tipos; }
    unset($tipos['elementor_library'], $tipos['e-floating-buttons']);
    foreach (array_keys($tipos) as $t) {
        if (!suds_planner_seo_pt_no_sitemap($t)) { unset($tipos[$t]); }
    }
    return $tipos;
});
add_filter('wp_sitemaps_taxonomies', function ($tax) {
    if (!suds_planner_seo_ligado()) { return $tax; }
    unset($tax['post_format']);
    foreach (array_keys($tax) as $t) {
        if (!suds_planner_seo_tax_no_sitemap($t)) { unset($tax[$t]); }
    }
    return $tax;
});
add_filter('wp_sitemaps_taxonomies_query_args', function ($args) {
    if (!suds_planner_seo_ligado()) { return $args; }
    $fora = suds_planner_seo_termos_fora();
    if ($fora) { $args['exclude'] = array_merge(isset($args['exclude']) ? (array) $args['exclude'] : [], $fora); }
    return $args;
});
add_filter('wp_sitemaps_posts_query_args', function ($args) {
    if (!suds_planner_seo_ligado()) { return $args; }
    $fora = array_merge(suds_planner_seo_noindex_ids(), suds_planner_seo_rm_excluidos('exclude_posts'));
    if ($fora) { $args['post__not_in'] = array_merge(isset($args['post__not_in']) ? (array) $args['post__not_in'] : [], $fora); } // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- lista curta (só os noindex)
    return $args;
});
add_filter('wp_sitemaps_posts_entry', function ($entry, $post) {
    if (suds_planner_seo_ligado()) { $entry['lastmod'] = get_post_modified_time(DATE_W3C, true, $post); }
    return $entry;
}, 10, 2);

// ---------- caminho do pedido (relativo ao site, sem barras nas pontas) ----------
function suds_planner_seo_caminho_de($url) {
    $p = (string) wp_parse_url((string) $url, PHP_URL_PATH);
    $base = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
    if ($base !== '' && strpos($p, $base . '/') === 0) { $p = substr($p, strlen($base)); }
    return trim(rawurldecode($p), '/');
}
function suds_planner_seo_pedido() {
    return isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
}

add_action('template_redirect', function () {
    if (!suds_planner_seo_ligado()) { return; }
    if (get_query_var('sitemap') !== '') { return; }        // o próprio sitemap do WordPress
    $p = suds_planner_seo_caminho_de(suds_planner_seo_pedido());
    // sitemap do Rank Math (sitemap_index.xml, post-sitemap.xml...) e do SEOPress (sitemaps.xml, post-sitemap1.xml...);
    // nunca o do WordPress (wp-sitemap.xml), que voltaria para ele mesmo
    if (strpos($p, 'wp-sitemap') !== 0 && (preg_match('#^(sitemap_index|sitemaps)\.xml$#', $p) || preg_match('#^[a-z0-9_-]+-sitemap[0-9]*\.xml$#', $p))) {
        $dest = get_sitemap_url('index');
        if ($dest) { wp_safe_redirect($dest, 301, 'SUDS Planner'); exit; }
    }
}, 0);

// ---------- redirecionamentos ----------
function suds_planner_seo_redir_tabela() {
    global $wpdb;
    return $wpdb->prefix . 'suds_redirects';
}
add_action('plugins_loaded', function () {
    if (get_option('suds_planner_seo_db') === SUDS_PLANNER_SEO_DB) { return; }
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $t = suds_planner_seo_redir_tabela();
    dbDelta("CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL auto_increment,
  origem varchar(255) NOT NULL,
  comparacao varchar(10) NOT NULL DEFAULT 'exact',
  destino text NOT NULL,
  codigo smallint(5) unsigned NOT NULL DEFAULT 301,
  fonte varchar(20) NOT NULL DEFAULT '',
  ref bigint(20) unsigned NOT NULL DEFAULT 0,
  acessos bigint(20) unsigned NOT NULL DEFAULT 0,
  ativo tinyint(1) NOT NULL DEFAULT 1,
  criado datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
  PRIMARY KEY  (id),
  KEY origem (origem(191)),
  KEY ativo (ativo,comparacao)
) " . $wpdb->get_charset_collate() . ';');
    update_option('suds_planner_seo_db', SUDS_PLANNER_SEO_DB);
});

/**
 * Grava um redirecionamento (ou devolve o id do igual que já existe). origem: caminho sem barras nas pontas (exact,
 * contains, start, end) ou expressão regular (regex); destino: caminho do site ou endereço completo.
 */
function suds_planner_seo_redir_salvar($origem, $destino, $codigo = 301, $comparacao = 'exact', $fonte = 'manual', $ref = 0) {
    global $wpdb;
    $comparacao = in_array($comparacao, ['exact', 'contains', 'start', 'end', 'regex'], true) ? $comparacao : 'exact';
    // exato: sem barras nas pontas (como o caminho do pedido); começa/contém/termina: só sem a barra do começo,
    // para "blog-antigo/" não passar a pegar "blog-antigos"
    if ($comparacao === 'regex') { $origem = trim((string) $origem); }
    elseif ($comparacao === 'exact') { $origem = trim(rawurldecode((string) $origem), '/'); }
    else { $origem = ltrim(rawurldecode((string) $origem), '/'); }
    $codigo = in_array((int) $codigo, [301, 302, 307, 308, 410, 451], true) ? (int) $codigo : 301;
    $destino = trim((string) $destino);
    if ($origem === '' || mb_strlen($origem) > 255 || ($destino === '' && $codigo < 400)) { return 0; }
    $t = suds_planner_seo_redir_tabela();
    $ja = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t} WHERE origem = %s AND comparacao = %s AND ativo = 1 LIMIT 1", $origem, $comparacao)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin ($wpdb->prefix + nome fixo)
    if ($ja) {
        $wpdb->update($t, ['destino' => $destino, 'codigo' => $codigo], ['id' => (int) $ja]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
        delete_transient('suds_planner_seo_redir_outros');
        return (int) $ja;
    }
    $linha = ['origem' => $origem, 'comparacao' => $comparacao, 'destino' => $destino, 'codigo' => $codigo, 'fonte' => substr((string) $fonte, 0, 20),
              'ref' => (int) $ref, 'criado' => current_time('mysql', true)];
    $wpdb->insert($t, $linha); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
    delete_transient('suds_planner_seo_redir_outros');
    return (int) $wpdb->insert_id;
}

// importa os redirecionamentos do Rank Math e do SEOPress (sem apagar nada lá; repetir não duplica)
function suds_planner_seo_importar() {
    global $wpdb;
    $n = 0;
    $rm = $wpdb->prefix . 'rank_math_redirections';
    if (suds_planner_seo_herda('rank_math') && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($rm))) === $rm) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- importacao unica
        $rows = $wpdb->get_results("SELECT id, sources, url_to, header_code FROM {$rm} WHERE status = 'active'", ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela do Rank Math ($wpdb->prefix + nome fixo), importacao unica
        foreach ((array) $rows as $r) {
            $fontes = maybe_unserialize($r['sources']);
            if (!is_array($fontes)) { continue; }
            foreach ($fontes as $f) {
                if (!is_array($f) || empty($f['pattern'])) { continue; }
                if (suds_planner_seo_redir_salvar($f['pattern'], (string) $r['url_to'], (int) $r['header_code'], (string) ($f['comparison'] ?? 'exact'), 'rank_math', (int) $r['id'])) { $n++; }
            }
        }
    }
    // SEOPress: redirecionamento ligado num post (o endereço dele vai para outro) e os do SEOPress PRO (tipo seopress_404)
    $ids = !suds_planner_seo_herda('seopress') ? [] : $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", '_seopress_redirections_enabled', 'yes')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- importacao unica
    foreach ((array) $ids as $id) {
        $p = get_post((int) $id);
        $dest = (string) get_post_meta((int) $id, '_seopress_redirections_value', true);
        $quem = (string) get_post_meta((int) $id, '_seopress_redirections_logged_status', true);
        if (!$p || $dest === '' || $quem === 'only_logged_in') { continue; }
        $origem = $p->post_type === 'seopress_404' ? $p->post_title : suds_planner_seo_caminho_de(get_permalink($p));
        $cod = (int) get_post_meta((int) $id, '_seopress_redirections_type', true);
        if (suds_planner_seo_redir_salvar($origem, $dest, $cod ?: 301, 'exact', 'seopress', (int) $id)) { $n++; }
    }
    return $n;
}

function suds_planner_seo_redir_achar($p) {
    global $wpdb;
    $t = suds_planner_seo_redir_tabela();
    $r = $wpdb->get_row($wpdb->prepare("SELECT id, origem, comparacao, destino, codigo FROM {$t} WHERE ativo = 1 AND comparacao = 'exact' AND origem = %s ORDER BY id DESC LIMIT 1", $p), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, consulta pelo indice a cada pedido
    if ($r) { return $r; }
    $outros = get_transient('suds_planner_seo_redir_outros');
    if (!is_array($outros)) {
        $outros = (array) $wpdb->get_results("SELECT id, origem, comparacao, destino, codigo FROM {$t} WHERE ativo = 1 AND comparacao <> 'exact' ORDER BY id DESC LIMIT 500", ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, guardado no transient
        set_transient('suds_planner_seo_redir_outros', $outros, DAY_IN_SECONDS);
    }
    foreach ($outros as $r) {
        $o = (string) $r['origem'];
        switch ($r['comparacao']) {
            case 'contains': $ok = stripos($p, $o) !== false; break;
            case 'start': $ok = stripos($p, $o) === 0; break;
            case 'end': $ok = $o !== '' && strtolower(substr($p, -strlen($o))) === strtolower($o); break;
            case 'regex': $ok = @preg_match('~' . str_replace('~', '\~', $o) . '~i', $p) === 1; break; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- expressao cadastrada pode ser invalida
            default: $ok = false;
        }
        if ($ok) { return $r; }
    }
    return null;
}

add_action('template_redirect', function () {
    if (!suds_planner_seo_ligado()) { return; }
    $p = suds_planner_seo_caminho_de(suds_planner_seo_pedido());
    if ($p === '') { return; }
    $r = suds_planner_seo_redir_achar($p);
    if (!$r) { return; }
    global $wpdb;
    $wpdb->query($wpdb->prepare('UPDATE ' . suds_planner_seo_redir_tabela() . ' SET acessos = acessos + 1 WHERE id = %d', (int) $r['id'])); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin ($wpdb->prefix + nome fixo)
    $cod = (int) $r['codigo'];
    if ($cod === 410 || $cod === 451) {
        global $wp_query;
        $wp_query->set_404();
        status_header($cod);
        nocache_headers();
        return;
    }
    $dest = (string) $r['destino'];
    if ($r['comparacao'] === 'regex') {
        $x = @preg_replace('~' . str_replace('~', '\~', (string) $r['origem']) . '~i', $dest, $p); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- expressao cadastrada pode ser invalida
        if (is_string($x)) { $dest = $x; }
    }
    if (!preg_match('#^https?://#i', $dest)) { $dest = home_url('/' . ltrim($dest, '/')); }
    if (suds_planner_seo_caminho_de($dest) === $p && wp_parse_url($dest, PHP_URL_HOST) === wp_parse_url(home_url(), PHP_URL_HOST)) { return; } // nao volta para o mesmo endereco
    wp_redirect(esc_url_raw($dest), in_array($cod, [301, 302, 307, 308], true) ? $cod : 301, 'SUDS Planner'); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- destino cadastrado pelo administrador do site (pode ser outro dominio)
    exit;
}, 1);

// 301 sozinho quando o endereço de um post publicado muda (e quem apontava para o antigo passa a apontar para o novo)
add_action('post_updated', function ($id, $depois, $antes) {
    if (!suds_planner_seo_ligado() || wp_is_post_revision($id) || $antes->post_status !== 'publish' || $depois->post_status !== 'publish') { return; }
    if (!in_array($depois->post_type, suds_planner_seo_tipos(), true)) { return; }
    $velho_url = get_permalink($antes);
    $novo_url = get_permalink($depois);
    $velho = suds_planner_seo_caminho_de($velho_url);
    $novo = suds_planner_seo_caminho_de($novo_url);
    if ($velho === '' || $novo === '' || $velho === $novo) { return; }
    global $wpdb;
    $t = suds_planner_seo_redir_tabela();
    $novo_rel = wp_make_link_relative($novo_url);
    $wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE comparacao = 'exact' AND origem = %s", $novo)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
    $wpdb->query($wpdb->prepare("UPDATE {$t} SET destino = %s WHERE destino IN (%s, %s)", $novo_rel, wp_make_link_relative($velho_url), $velho_url)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
    suds_planner_seo_redir_salvar($velho, $novo_rel, 301, 'exact', 'slug', (int) $id);
}, 10, 3);

// ---------- /category/ fora da URL e anexos: como o plugin antigo deixava ----------
function suds_planner_seo_sem_base() {
    $c = suds_planner_seo_cfg('sem_base');
    if ($c !== '') { return $c === '1'; }
    return suds_planner_seo_rm('general', 'strip_category_base') === 'on'
        || in_array((string) suds_planner_seo_sp('advanced', 'seopress_advanced_advanced_category_url'), ['1', 'yes', 'on'], true);
}
function suds_planner_seo_cat_base() {
    $b = trim((string) get_option('category_base'), '/');
    return $b !== '' ? $b : 'category';
}
add_filter('category_link', function ($link) {
    if (!suds_planner_seo_ligado() || !suds_planner_seo_sem_base()) { return $link; }
    return preg_replace('#/' . preg_quote(suds_planner_seo_cat_base(), '#') . '/#', '/', $link, 1);
});
add_filter('category_rewrite_rules', function ($regras) {
    if (!suds_planner_seo_ligado() || !suds_planner_seo_sem_base()) { return $regras; }
    $novas = [];
    foreach (get_categories(['hide_empty' => false]) as $c) {
        $slugs = [];
        foreach (array_reverse(get_ancestors($c->term_id, 'category')) as $a) {
            $t = get_term($a, 'category');
            if ($t && !is_wp_error($t)) { $slugs[] = $t->slug; }
        }
        $slugs[] = $c->slug;
        $s = preg_quote(implode('/', $slugs), '#');
        $novas['(' . $s . ')/(?:feed/)?(feed|rdf|rss|rss2|atom)/?$'] = 'index.php?category_name=$matches[1]&feed=$matches[2]';
        $novas['(' . $s . ')/page/?([0-9]{1,})/?$'] = 'index.php?category_name=$matches[1]&paged=$matches[2]';
        $novas['(' . $s . ')/?$'] = 'index.php?category_name=$matches[1]';
    }
    $novas[preg_quote(suds_planner_seo_cat_base(), '#') . '/(.+)$'] = 'index.php?suds_cat_antiga=$matches[1]';
    return $novas;
});
add_filter('query_vars', function ($v) {
    $v[] = 'suds_cat_antiga';
    return $v;
});
add_filter('request', function ($qv) {
    if (isset($qv['suds_cat_antiga']) && suds_planner_seo_ligado()) {
        wp_safe_redirect(home_url(user_trailingslashit(trim((string) $qv['suds_cat_antiga'], '/'), 'category')), 301, 'SUDS Planner');
        exit;
    }
    return $qv;
});
function suds_planner_seo_pede_flush() {
    update_option('suds_planner_seo_flush', '1', false);
}
foreach (['created_category', 'edited_category', 'delete_category'] as $suds_planner_h) { add_action($suds_planner_h, 'suds_planner_seo_pede_flush'); }
unset($suds_planner_h);

function suds_planner_seo_anexo_vai_ao_post() {
    $c = suds_planner_seo_cfg('anexo');
    if ($c !== '') { return $c === '1'; }
    $rm = suds_planner_seo_rm('general', 'attachment_redirect_urls');
    if ($rm !== null) { return $rm === 'on'; }
    $sp = suds_planner_seo_sp('advanced', 'seopress_advanced_advanced_attachments');
    if ($sp !== null) { return in_array((string) $sp, ['1', 'yes', 'on'], true); }
    return true;
}
add_action('template_redirect', function () {
    if (!suds_planner_seo_ligado()) { return; }
    if (is_attachment() && suds_planner_seo_anexo_vai_ao_post()) {
        $a = get_queried_object();
        $pai = $a instanceof WP_Post ? (int) $a->post_parent : 0;
        $dest = $pai && get_post_status($pai) === 'publish' ? get_permalink($pai) : suds_planner_seo_um(suds_planner_seo_rm('general', 'attachment_redirect_default'), home_url('/'));
        wp_safe_redirect(wp_validate_redirect($dest, home_url('/')), 301, 'SUDS Planner');
        exit;
    }
    // arquivos de autor e de data que o Rank Math tirava do ar continuam fora
    if ((is_author() && suds_planner_seo_rm('titles', 'disable_author_archives') === 'on')
        || (is_date() && suds_planner_seo_rm('titles', 'disable_date_archives') === 'on')) {
        wp_safe_redirect(home_url('/'), 301, 'SUDS Planner');
        exit;
    }
}, 2);

// troca de quem herdar: redirecionamentos importados do outro plugin saem do ar (sem apagar; voltam se ele voltar a valer)
// e a lista de noindex do sitemap é refeita
function suds_planner_seo_redir_por_origem() {
    global $wpdb;
    $t = suds_planner_seo_redir_tabela();
    foreach (['rank_math', 'seopress'] as $p) {
        $wpdb->query($wpdb->prepare("UPDATE {$t} SET ativo = %d WHERE fonte = %s", suds_planner_seo_herda($p) ? 1 : 0, $p)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin ($wpdb->prefix + nome fixo), so na troca de estado
    }
    delete_transient('suds_planner_seo_redir_outros');
    delete_transient('suds_planner_seo_noindex');
    delete_transient('suds_planner_seo_termos_fora');
}

// ---------- troca de estado: o plugin antigo saiu (importa os redirecionamentos) e regras de URL a refazer ----------
add_action('init', function () {
    $c = suds_planner_seo_conflito();
    // o Rank Math ou o SEOPress ativo agora é de onde herdar quando o SUDS assumir; site que trocou antes da 1.5.1, uma vez
    $de = $c === 'Rank Math' ? 'rank_math' : ($c === 'SEOPress' ? 'seopress' : '');
    if ($c === '' && get_option('suds_planner_seo_de') === false) { $de = suds_planner_seo_de_adivinha(); }
    if ($de !== '' && get_option('suds_planner_seo_de') !== $de) { update_option('suds_planner_seo_de', $de, true); }
    $estado = ($c === '' ? 'ligado' : 'fora') . '|' . (suds_planner_seo_cfg('desligado') === '1' ? 'off' : 'on') . '|' . (suds_planner_seo_sem_base() ? 'semcat' : 'cat')
        . '|' . suds_planner_seo_de();
    $antes = get_option('suds_planner_seo_estado');
    if ($antes !== $estado) {
        update_option('suds_planner_seo_estado', $estado, true);
        suds_planner_seo_redir_por_origem();
        if (suds_planner_seo_ligado()) { suds_planner_seo_importar(); }
        suds_planner_seo_pede_flush();
    }
    if (get_option('suds_planner_seo_flush') === '1') {
        delete_option('suds_planner_seo_flush');
        flush_rewrite_rules(false);
    }
}, 99);

// ---------- REST suds/v1/seo (token do Planner): a palavra principal de cada página, lida e gravada pelo pool ----------
// Com o Rank Math ou o SEOPress ativo, a palavra é a dele (é o que a caixa dele mostra e analisa): o Planner lê e grava
// no campo dele, como primeira da lista, sem tirar as outras. Com o SEO do plugin, a _suds_seo_kw (vazia, a herdada).
// Com outro plugin de SEO (Yoast...), só lê o que houver e não grava.
function suds_planner_seo_kw_campo() {
    $c = suds_planner_seo_conflito();
    if ($c === 'Rank Math') { return 'rank_math_focus_keyword'; }
    if ($c === 'SEOPress') { return '_seopress_analysis_target_kw'; }
    return $c === '' ? '_suds_seo_kw' : '';
}

function suds_planner_seo_kw_rest($post) {
    $campo = suds_planner_seo_kw_campo();
    if ($campo === '' || $campo === '_suds_seo_kw') { return suds_planner_seo_valor($post, 'kw'); }
    $v = get_post_meta($post->ID, $campo, true);
    $kw = is_string($v) ? trim(explode(',', $v)[0]) : '';
    return ['valor' => $kw, 'origem' => $kw === '' ? '' : ($campo === 'rank_math_focus_keyword' ? 'rank_math' : 'seopress')];
}

function suds_planner_seo_rest_ler(WP_REST_Request $req) {
    // campos=kw: o único campo por enquanto
    $pagina = max(1, (int) $req->get_param('pagina'));
    $por = min(100, max(1, (int) ($req->get_param('por_pagina') ?: 100)));
    $q = new WP_Query(['post_type' => suds_planner_seo_tipos(), 'post_status' => 'publish', 'posts_per_page' => $por, 'paged' => $pagina,
                       'orderby' => 'ID', 'order' => 'ASC', 'ignore_sticky_posts' => true, 'suppress_filters' => true]);
    $itens = [];
    foreach ($q->posts as $p) {
        $kw = suds_planner_seo_kw_rest($p);
        $itens[] = ['id' => $p->ID, 'tipo' => $p->post_type, 'url' => get_permalink($p), 'titulo' => suds_planner_seo_titulo_post($p),
                    'kw' => $kw['valor'], 'kw_fonte' => $kw['origem']];
    }
    return ['itens' => $itens, 'mais' => $pagina < (int) $q->max_num_pages, 'total' => (int) $q->found_posts,
            'seo' => suds_planner_seo_conflito() ?: 'SUDS Planner'];
}

function suds_planner_seo_rest_gravar(WP_REST_Request $req) {
    $id = (int) $req->get_param('id');
    $p = $id > 0 ? get_post($id) : null;
    if (!$p || !in_array($p->post_type, suds_planner_seo_tipos(), true) || in_array($p->post_status, ['trash', 'auto-draft', 'inherit'], true)) {
        return new WP_Error('suds_post', 'página não encontrada', ['status' => 404]);
    }
    // vírgula separa palavras no Rank Math e no SEOPress: dentro de uma palavra vira espaço
    $kw = mb_substr(trim(preg_replace('/\s+/u', ' ', str_replace(',', ' ', sanitize_text_field((string) $req->get_param('kw'))))), 0, 120);
    if ($kw === '') { return new WP_Error('suds_kw', 'palavra principal vazia', ['status' => 400]); }
    $campo = suds_planner_seo_kw_campo();
    if ($campo === '') {
        return new WP_Error('suds_seo', 'o SEO do site é do ' . suds_planner_seo_conflito() . ': o Planner não grava nele', ['status' => 409]);
    }
    if ($campo === '_suds_seo_kw') {
        update_post_meta($id, $campo, $kw);
    } else {
        $atual = get_post_meta($id, $campo, true);
        $lista = [$kw];
        foreach (array_slice(explode(',', is_string($atual) ? $atual : ''), 1) as $x) {
            $x = trim($x);
            if ($x !== '' && mb_strtolower($x) !== mb_strtolower($kw)) { $lista[] = $x; }
        }
        update_post_meta($id, $campo, implode(',', $lista));
    }
    $v = suds_planner_seo_kw_rest($p);
    return ['id' => $id, 'kw' => $v['valor'], 'kw_fonte' => $v['origem']];
}

add_action('rest_api_init', function () {
    register_rest_route('suds/v1', '/seo', [
        ['methods' => 'GET', 'permission_callback' => 'suds_planner_check_token', 'callback' => 'suds_planner_seo_rest_ler'],
        ['methods' => 'POST', 'permission_callback' => 'suds_planner_check_token', 'callback' => 'suds_planner_seo_rest_gravar'],
    ]);
});

// ---------- admin: caixa no editor, colunas e edição rápida ----------
function suds_planner_seo_salvar_post($id) {
    if (!isset($_POST['suds_seo_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['suds_seo_nonce'])), 'suds_seo_salvar')) { return; }
    if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($id) || !current_user_can('edit_post', $id)) { return; }
    $campos = [
        'title'     => isset($_POST['suds_seo_title']) ? sanitize_text_field(wp_unslash($_POST['suds_seo_title'])) : null,
        'desc'      => isset($_POST['suds_seo_desc']) ? trim(preg_replace('/\s+/', ' ', sanitize_textarea_field(wp_unslash($_POST['suds_seo_desc'])))) : null,
        'kw'        => isset($_POST['suds_seo_kw']) ? sanitize_text_field(wp_unslash($_POST['suds_seo_kw'])) : null,
        'canonical' => isset($_POST['suds_seo_canonical']) ? esc_url_raw(trim(sanitize_text_field(wp_unslash($_POST['suds_seo_canonical'])))) : null,
        'noindex'   => isset($_POST['suds_seo_noindex']) ? sanitize_text_field(wp_unslash($_POST['suds_seo_noindex'])) : null,
    ];
    if ($campos['noindex'] !== null && !in_array($campos['noindex'], ['', '0', '1'], true)) { $campos['noindex'] = ''; }
    foreach ($campos as $k => $v) {
        if ($v === null) { continue; }
        if ($v === '') { delete_post_meta($id, '_suds_seo_' . $k); } else { update_post_meta($id, '_suds_seo_' . $k, $v); }
    }
}
add_action('save_post', 'suds_planner_seo_salvar_post');

add_action('add_meta_boxes', function () {
    if (!suds_planner_seo_ligado()) { return; }
    foreach (suds_planner_seo_tipos() as $t) {
        add_meta_box('suds_seo', 'SEO (SUDS Planner)', 'suds_planner_seo_caixa', $t, 'normal', 'high');
    }
});
function suds_planner_seo_caixa($post) {
    wp_nonce_field('suds_seo_salvar', 'suds_seo_nonce');
    $ph = function ($campo) use ($post) {
        $v = suds_planner_seo_valor($post, $campo);
        return $v['origem'] !== 'suds' ? $v['valor'] : '';
    };
    $own = function ($k) use ($post) { return (string) get_post_meta($post->ID, '_suds_seo_' . $k, true); };
    $r = suds_planner_seo_robots_post($post);
    ?>
    <p class="description">Campo vazio usa o valor herdado, mostrado em cinza (do Rank Math, do SEOPress ou do modelo do site).</p>
    <p><label for="suds_seo_title"><b>Título SEO</b></label><br>
      <input type="text" id="suds_seo_title" name="suds_seo_title" class="widefat suds-seo-contar" data-max="60" maxlength="300" value="<?php echo esc_attr($own('title')); ?>" placeholder="<?php echo esc_attr($ph('title')); ?>"></p>
    <p><label for="suds_seo_desc"><b>Descrição SEO</b></label><br>
      <textarea id="suds_seo_desc" name="suds_seo_desc" class="widefat suds-seo-contar" data-max="160" rows="2" maxlength="600" placeholder="<?php echo esc_attr($ph('desc')); ?>"><?php echo esc_textarea($own('desc')); ?></textarea></p>
    <p><label for="suds_seo_kw"><b>Palavra principal</b></label><br>
      <input type="text" id="suds_seo_kw" name="suds_seo_kw" class="widefat" maxlength="120" value="<?php echo esc_attr($own('kw')); ?>" placeholder="<?php echo esc_attr($ph('kw')); ?>"></p>
    <p><label for="suds_seo_noindex"><b>No Google</b></label>
      <select id="suds_seo_noindex" name="suds_seo_noindex">
        <option value="" <?php selected($own('noindex'), ''); ?>>Padrão (hoje: <?php echo esc_html($r['noindex'] && $own('noindex') === '' ? 'não indexar' : 'indexar'); ?>)</option>
        <option value="0" <?php selected($own('noindex'), '0'); ?>>Indexar</option>
        <option value="1" <?php selected($own('noindex'), '1'); ?>>Não indexar</option>
      </select></p>
    <p><label for="suds_seo_canonical"><b>Canonical</b></label><br>
      <input type="url" id="suds_seo_canonical" name="suds_seo_canonical" class="widefat" value="<?php echo esc_attr($own('canonical')); ?>" placeholder="<?php echo esc_attr(suds_planner_seo_um(suds_planner_seo_canonical_post($post), get_permalink($post))); ?>"></p>
    <?php
}

function suds_planner_seo_colunas($cols) {
    $novo = [];
    foreach ($cols as $k => $v) {
        $novo[$k] = $v;
        if ($k === 'title') {
            $novo['suds_seo_title'] = 'Título SEO';
            $novo['suds_seo_desc'] = 'Descrição SEO';
        }
    }
    if (!isset($novo['suds_seo_title'])) {
        $novo['suds_seo_title'] = 'Título SEO';
        $novo['suds_seo_desc'] = 'Descrição SEO';
    }
    return $novo;
}
function suds_planner_seo_coluna($col, $id) {
    if ($col !== 'suds_seo_title' && $col !== 'suds_seo_desc') { return; }
    $campo = $col === 'suds_seo_title' ? 'title' : 'desc';
    $v = suds_planner_seo_valor($id, $campo);
    $cls = $v['origem'] === 'suds' ? 'suds-seo-proprio' : 'suds-seo-herdado';
    printf('<span class="%s" title="%s">%s</span> <span class="suds-seo-n">%d</span>', esc_attr($cls), esc_attr(suds_planner_seo_origem_txt($v['origem'])),
           esc_html($v['valor']), (int) mb_strlen($v['valor']));
    if ($campo === 'title') {       // o que a edição rápida precisa, uma vez por linha
        $d = suds_planner_seo_valor($id, 'desc');
        printf('<div class="hidden suds-seo-qe" data-title="%s" data-desc="%s" data-title-ph="%s" data-desc-ph="%s"></div>',
               esc_attr((string) get_post_meta($id, '_suds_seo_title', true)), esc_attr((string) get_post_meta($id, '_suds_seo_desc', true)),
               esc_attr($v['origem'] !== 'suds' ? $v['valor'] : ''), esc_attr($d['origem'] !== 'suds' ? $d['valor'] : ''));
    }
}
add_action('admin_init', function () {
    if (!suds_planner_seo_ligado()) { return; }
    foreach (suds_planner_seo_tipos() as $t) {
        add_filter("manage_{$t}_posts_columns", 'suds_planner_seo_colunas');
        add_action("manage_{$t}_posts_custom_column", 'suds_planner_seo_coluna', 10, 2);
    }
});
add_action('quick_edit_custom_box', function ($col, $tipo) {
    if ($col !== 'suds_seo_title' || !suds_planner_seo_ligado() || !in_array($tipo, suds_planner_seo_tipos(), true)) { return; }
    wp_nonce_field('suds_seo_salvar', 'suds_seo_nonce', true, true);
    ?>
    <fieldset class="inline-edit-col-left suds-seo-qe-box"><div class="inline-edit-col">
      <label><span class="title">Título SEO</span><span class="input-text-wrap"><input type="text" name="suds_seo_title" class="suds-seo-contar" data-max="60" maxlength="300" value=""></span></label>
      <label><span class="title">Descrição SEO</span><span class="input-text-wrap"><textarea name="suds_seo_desc" class="suds-seo-contar" data-max="160" rows="2" maxlength="600"></textarea></span></label>
    </div></fieldset>
    <?php
}, 10, 2);

add_action('admin_enqueue_scripts', function ($hook) {
    if (!suds_planner_seo_ligado() || !in_array($hook, ['edit.php', 'post.php', 'post-new.php'], true)) { return; }
    $s = get_current_screen();
    if (!$s || !in_array($s->post_type, suds_planner_seo_tipos(), true)) { return; }
    $dir = plugin_dir_url(SUDS_PLANNER_FILE) . 'assets/';
    wp_enqueue_style('suds-planner-seo-admin', $dir . 'seo-admin.css', [], SUDS_PLANNER_VERSION);
    wp_enqueue_script('suds-planner-seo-admin', $dir . 'seo-admin.js', $hook === 'edit.php' ? ['inline-edit-post'] : [], SUDS_PLANNER_VERSION, true);
});

add_action('admin_notices', function () {
    $c = suds_planner_seo_conflito();
    if ($c === '' || !current_user_can('manage_options')) { return; }
    $s = get_current_screen();
    if (!$s || !in_array($s->id, ['dashboard', 'plugins', 'settings_page_suds-planner'], true)) { return; }
    printf('<div class="notice notice-info"><p>%s</p></div>', esc_html(sprintf(
        'SUDS Planner: o SEO do plugin está desligado porque o %1$s está ativo. Ao desativar o %1$s, o SUDS Planner assume título, descrição, schema, sitemap e redirecionamentos com os dados que ficaram salvos nele.', $c)));
});

// ---------- configurações (Configurações → SUDS Planner) ----------
function suds_planner_seo_campos() {
    $tipos = ['Organization' => 'Empresa (Organization)', 'LocalBusiness' => 'Negócio local (LocalBusiness)', 'MedicalClinic' => 'Clínica (MedicalClinic)',
              'Physician' => 'Médico (Physician)', 'Dentist' => 'Dentista (Dentist)', 'LegalService' => 'Advocacia (LegalService)',
              'Store' => 'Loja (Store)', 'HairSalon' => 'Salão ou barbearia (HairSalon)', 'Person' => 'Pessoa (Person)'];
    return [
        'desligado'     => ['check', 'Desligar o SEO do plugin', 'Use se o site tiver outro jeito de cuidar do SEO.'],
        'herdar'        => ['herdar', 'Herdar do plugin antigo', 'O plugin de SEO que o site usava antes do SUDS Planner: só os dados dele valem (os do outro, de antes de uma troca, ficam de fora).'],
        'sep'           => ['texto', 'Separador do título', ''],
        'modelo_titulo' => ['texto', 'Modelo do título', 'Ex.: %title% %sep% %sitename%. Vale quando o post não tem título SEO.'],
        'modelo_desc'   => ['texto', 'Modelo da descrição', 'Ex.: %excerpt%.'],
        'home_titulo'   => ['texto', 'Título da página inicial (lista de posts)', ''],
        'home_desc'     => ['textarea', 'Descrição da página inicial (lista de posts)', ''],
        'org_tipo'      => ['select', 'Tipo da empresa', '', $tipos],
        'org_nome'      => ['texto', 'Nome da empresa', ''],
        'org_logo'      => ['url', 'Logo (endereço da imagem)', ''],
        'org_tel'       => ['texto', 'Telefone', ''],
        'org_email'     => ['texto', 'E-mail', ''],
        'org_rua'       => ['texto', 'Endereço (rua e número)', ''],
        'org_cidade'    => ['texto', 'Cidade', ''],
        'org_estado'    => ['texto', 'Estado', ''],
        'org_cep'       => ['texto', 'CEP', ''],
        'org_pais'      => ['texto', 'País', 'Ex.: BR.'],
        'perfis'        => ['linhas', 'Perfis da empresa (um endereço por linha)', 'Instagram, Google Meu Negócio, LinkedIn, YouTube, Doctoralia...'],
        'imagem'        => ['url', 'Imagem padrão de compartilhamento', 'Usada quando a página não tem imagem destacada.'],
        'ga4'           => ['texto', 'Google Analytics 4 (ID G-...)', 'Só se nenhum outro plugin ou o tema já põe o Google Analytics no site.'],
        'verif_google'  => ['texto', 'Verificação do Google Search Console', 'O código do meta google-site-verification.'],
        'verif_bing'    => ['texto', 'Verificação do Bing', 'O código do meta msvalidate.01.'],
        'sem_base'      => ['trio', 'Tirar /category/ das URLs das categorias', ''],
        'anexo'         => ['trio', 'Página de anexo vai para o post', ''],
        'sem_schema'    => ['check', 'Não gerar schema (JSON-LD)', 'Só se outro plugin já gera.'],
    ];
}

function suds_planner_seo_sanitizar_cfg($in) {
    $in = is_array($in) ? $in : [];
    $out = [];
    foreach (suds_planner_seo_campos() as $k => $c) {
        $v = isset($in[$k]) && is_scalar($in[$k]) ? (string) $in[$k] : '';
        switch ($c[0]) {
            case 'check': $v = $v ? '1' : ''; break;
            case 'trio': $v = in_array($v, ['1', '0'], true) ? $v : ''; break;
            case 'herdar': $v = in_array($v, ['rank_math', 'seopress', 'ambos'], true) ? $v : ''; break;
            case 'url': $v = esc_url_raw(trim($v)); break;
            case 'textarea': $v = sanitize_textarea_field($v); break;
            case 'select': $v = isset($c[3][$v]) || preg_match('/^[A-Za-z]+$/', $v) ? $v : ''; break;
            case 'linhas':
                $ok = [];
                foreach (preg_split('/\R/', $v) as $u) {
                    $u = esc_url_raw(trim($u));
                    if ($u !== '') { $ok[] = $u; }
                }
                $v = implode("\n", $ok);
                break;
            default: $v = sanitize_text_field($v);
        }
        if (in_array($k, ['verif_google', 'verif_bing'], true) && preg_match('/content=["\']?([^"\'\s>]+)/i', (string) ($in[$k] ?? ''), $m)) {
            $v = sanitize_text_field($m[1]);     // colaram a tag <meta> inteira
        }
        if ($k === 'ga4' && $v !== '' && !preg_match('/^G-[A-Z0-9]{4,}$/i', $v)) { $v = ''; }
        $out[$k] = $v;
    }
    return $out;
}

function suds_planner_seo_config_html() {
    $c = suds_planner_seo_conflito();
    $estado = $c !== '' ? 'Desligado: o ' . $c . ' está ativo e cuida do SEO.'
        : (suds_planner_seo_cfg('desligado') === '1' ? 'Desligado nas configurações.' : 'Ligado: título, descrição, schema, sitemap e redirecionamentos saem deste plugin.');
    ?>
    <h2>SEO</h2>
    <p><b><?php echo esc_html($estado); ?></b> Campo vazio usa o valor que o Rank Math ou o SEOPress deixaram salvo (em cinza), se houver.
      Sitemap: <a href="<?php echo esc_url(get_sitemap_url('index')); ?>" target="_blank" rel="noopener"><?php echo esc_html(get_sitemap_url('index')); ?></a></p>
    <table class="form-table" role="presentation">
    <?php
    foreach (suds_planner_seo_campos() as $k => $f) {
        $nome = 'suds_planner_seo_cfg[' . $k . ']';
        $v = suds_planner_seo_cfg($k);
        $h = suds_planner_seo_herdado($k);
        echo '<tr><th scope="row"><label for="suds_seo_cfg_' . esc_attr($k) . '">' . esc_html($f[1]) . '</label></th><td>';
        switch ($f[0]) {
            case 'check':
                printf('<label><input type="checkbox" id="suds_seo_cfg_%1$s" name="%2$s" value="1" %3$s> %4$s</label>', esc_attr($k), esc_attr($nome), checked($v, '1', false), esc_html($f[2]));
                break;
            case 'trio':
                $atual = $k === 'sem_base' ? suds_planner_seo_sem_base() : suds_planner_seo_anexo_vai_ao_post();
                printf('<select id="suds_seo_cfg_%1$s" name="%2$s"><option value="" %3$s>Como já estava (hoje: %4$s)</option><option value="1" %5$s>Sim</option><option value="0" %6$s>Não</option></select>',
                       esc_attr($k), esc_attr($nome), selected($v, '', false), esc_html($atual ? 'sim' : 'não'), selected($v, '1', false), selected($v, '0', false));
                break;
            case 'herdar':
                $auto = get_option('suds_planner_seo_de');
                $nomes = ['rank_math' => 'Rank Math', 'seopress' => 'SEOPress', 'ambos' => 'os dois, o Rank Math primeiro'];
                printf('<select id="suds_seo_cfg_%1$s" name="%2$s"><option value="" %3$s>Automático (hoje: %4$s)</option>', esc_attr($k), esc_attr($nome),
                       selected($v, '', false), esc_html($nomes[in_array($auto, ['rank_math', 'seopress'], true) ? $auto : 'ambos']));
                foreach ($nomes as $ok => $ol) { printf('<option value="%s" %s>%s</option>', esc_attr($ok), selected($v, $ok, false), esc_html(ucfirst($ol))); }
                echo '</select>';
                break;
            case 'select':
                $ops = $f[3];
                if ($h !== '' && !isset($ops[$h])) { $ops[$h] = $h; }
                printf('<select id="suds_seo_cfg_%1$s" name="%2$s"><option value="">%3$s</option>', esc_attr($k), esc_attr($nome), esc_html($h !== '' ? 'Herdado: ' . $ops[$h] : 'Empresa (Organization)'));
                foreach ($ops as $ok => $ol) { printf('<option value="%s" %s>%s</option>', esc_attr($ok), selected($v, $ok, false), esc_html($ol)); }
                echo '</select>';
                break;
            case 'textarea':
            case 'linhas':
                printf('<textarea id="suds_seo_cfg_%1$s" name="%2$s" class="large-text" rows="%3$d" placeholder="%4$s">%5$s</textarea>', esc_attr($k), esc_attr($nome),
                       $f[0] === 'linhas' ? 4 : 2, esc_attr($h), esc_textarea($v));
                break;
            default:
                printf('<input type="%1$s" id="suds_seo_cfg_%2$s" name="%3$s" class="regular-text" value="%4$s" placeholder="%5$s">', esc_attr($f[0] === 'url' ? 'url' : 'text'),
                       esc_attr($k), esc_attr($nome), esc_attr($v), esc_attr($h));
        }
        if ($f[0] !== 'check' && $f[2] !== '') { echo '<p class="description">' . esc_html($f[2]) . '</p>'; }
        echo '</td></tr>';
    }
    echo '</table>';
}

// lista dos redirecionamentos (só leitura; o Planner cuida deles)
function suds_planner_seo_redir_html() {
    global $wpdb;
    $t = suds_planner_seo_redir_tabela();
    $rows = $wpdb->get_results("SELECT origem, comparacao, destino, codigo, fonte, acessos FROM {$t} WHERE ativo = 1 ORDER BY id DESC LIMIT 50", ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, tela do admin
    $n = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE ativo = 1"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, tela do admin
    echo '<h2>Redirecionamentos (' . (int) $n . ')</h2>';
    if (!$rows) { echo '<p>Nenhum redirecionamento.</p>'; return; }
    echo '<table class="widefat striped"><thead><tr><th>De</th><th>Para</th><th>Código</th><th>Origem</th><th>Acessos</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $de = $r['comparacao'] === 'exact' ? '/' . $r['origem'] : $r['comparacao'] . ': ' . $r['origem'];
        printf('<tr><td>%s</td><td>%s</td><td>%d</td><td>%s</td><td>%d</td></tr>', esc_html($de), esc_html($r['destino']), (int) $r['codigo'], esc_html($r['fonte']), (int) $r['acessos']);
    }
    echo '</tbody></table>';
    if ($n > 50) { echo '<p class="description">Mostrando os 50 mais recentes.</p>'; }
}
