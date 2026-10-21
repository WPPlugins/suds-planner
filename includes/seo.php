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
 *   /category/ fora da URL e anexos levados ao post, se o plugin antigo fazia isso; e os redirecionamentos feitos à mão
 *   em Configurações → SUDS Planner (1.10: cadastrar, editar, desativar e excluir);
 * - sitemap e robots como o plugin antigo deixava (tipos e taxonomias fora, taxonomia noindex por padrão) e uma meta
 *   description só no <head> (1.5.1);
 * - REST suds/v1/seo (1.5, token do Planner): a palavra principal de cada página, que o pool de palavras-chave lê e grava;
 * - unidades (includes/unidades.php, 1.7): o negócio local de cada unidade na página dela, ligado à empresa;
 * - schema por tipo de post (1.8): produto (Product), serviço (Service), negócio local (LocalBusiness e subtipos) ou
 *   artigo, com os campos do ACF e os termos das taxonomias do tipo, e a lista (ItemList) na página do tipo; sem escolha,
 *   o que o Rank Math ou o SEOPress davam ao tipo. suds_planner_seo_schema_proprio() diz ao plugin de schema próprio de
 *   um site o que já sai daqui.
 * Com Rank Math, Yoast, AIOSEO, SEOPress, The SEO Framework ou Slim SEO ativos, nada disto roda (não duplica nada),
 * fora a rota: com o Rank Math ou o SEOPress, ela lê e grava a palavra principal no campo dele.
 * Tudo funciona em qualquer site, com ou sem o token do Planner.
 */
if (!defined('ABSPATH')) { exit; }

define('SUDS_PLANNER_SEO_DB', '3');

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
        case 'unidades_base': return $um($rm('locations_post_type_base'), '');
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

// post com senha (1.9.2): no <head> e no schema só o que o WordPress mostra a quem não tem a senha (título, endereço,
// imagem destacada, datas e autor); nada do texto, do resumo, das descrições SEO nem dos campos do post. Vale para todos,
// com ou sem a senha digitada, para nenhum cache de página guardar a versão de quem digitou
function suds_planner_seo_fechado($post) {
    return $post instanceof WP_Post && isset($post->post_password) && (string) $post->post_password !== '';
}

// resumo automático (sem rodar os filtros do conteúdo: o Elementor já salva o texto da página no post_content)
function suds_planner_seo_resumo_auto($post) {
    if (suds_planner_seo_fechado($post)) { return ''; }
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
            'excerpt_only' => suds_planner_seo_fechado($post) ? '' : suds_planner_seo_limpo($post->post_excerpt), 'category' => $cat, 'post_category' => $cat,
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
            $x = $post instanceof WP_Post && !suds_planner_seo_fechado($post) ? get_post_meta($post->ID, $cf, true) : '';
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

// ---------- robots: as diretivas e os limites que o plugin antigo deixava (1.9.2: além de noindex e nofollow) ----------
// Precedência: o "Não indexar"/"Indexar" do SUDS > o do post no Rank Math > o padrão do tipo (ou da taxonomia) no Rank
// Math > o padrão do site no Rank Math. No SEOPress cada restrição do post, do tipo ou do site vale (como nele, somam).
// Uma restrição herdada nunca vira permissão: sem limite salvo, os limites abertos de sempre (-1, large) só entram onde
// não há nosnippet (trecho e vídeo) nem noimageindex (imagem).
function suds_planner_seo_diretivas() {
    return ['noindex', 'nofollow', 'nosnippet', 'noarchive', 'noimageindex'];
}
// os limites do Rank Math (max-snippet, max-video-preview: número; max-image-preview: none | standard | large)
function suds_planner_seo_rm_limites($v) {
    $out = [];
    if (!is_array($v)) { return $out; }
    foreach (['max-snippet', 'max-video-preview'] as $k) {
        if (isset($v[$k]) && is_numeric($v[$k])) { $out[$k] = (string) (int) $v[$k]; }
    }
    if (isset($v['max-image-preview']) && in_array($v['max-image-preview'], ['none', 'standard', 'large'], true)) { $out['max-image-preview'] = $v['max-image-preview']; }
    return $out;
}
// o padrão do Rank Math para pt_<tipo> ou tax_<taxonomia>: o do grupo, se ele tem robots próprios; senão o do site
// (robots_global). [diretivas, limites]; null sem nada salvo (ou sem herdar do Rank Math)
function suds_planner_seo_rm_robots($grupo) {
    $proprio = suds_planner_seo_rm('titles', $grupo . '_custom_robots') === 'on';
    $l = suds_planner_seo_rm('titles', $proprio ? $grupo . '_robots' : 'robots_global');
    $a = suds_planner_seo_rm('titles', $proprio ? $grupo . '_advanced_robots' : 'advanced_robots_global');
    if (!is_array($l) && !is_array($a)) { return null; }
    return [is_array($l) ? array_values(array_filter($l, 'is_string')) : [], suds_planner_seo_rm_limites($a)];
}
// as restrições do SEOPress de um tipo de post (single_titles) ou de uma taxonomia (tax_titles), com as do site
function suds_planner_seo_sp_robots($chave, $nome) {
    $r = [];
    $t = suds_planner_seo_sp('titles', $chave);
    $t = is_array($t) && isset($t[$nome]) && is_array($t[$nome]) ? $t[$nome] : [];
    foreach (suds_planner_seo_diretivas() as $k) {
        $r[$k] = !empty($t[$k]) || (string) suds_planner_seo_sp('titles', 'seopress_titles_' . $k) === '1';
    }
    return $r;
}

// noindex por padrão de um tipo de post ou de uma taxonomia, como o plugin antigo deixava
function suds_planner_seo_pt_noindex($tipo) {
    $p = suds_planner_seo_rm_robots('pt_' . $tipo);
    return ($p && in_array('noindex', $p[0], true)) || suds_planner_seo_sp_robots('seopress_titles_single_titles', $tipo)['noindex'];
}
function suds_planner_seo_tax_noindex($tax) {
    $p = suds_planner_seo_rm_robots('tax_' . $tax);
    return ($p && in_array('noindex', $p[0], true)) || suds_planner_seo_sp_robots('seopress_titles_tax_titles', $tax)['noindex'];
}

// os robots de um post ou de um termo: noindex, nofollow, nosnippet, noarchive, noimageindex e os limites
function suds_planner_seo_robots_de($id, $termo, $grupo, $sp_chave, $sp_nome) {
    $r = array_fill_keys(suds_planner_seo_diretivas(), false);
    $lim = [];
    $rm = suds_planner_seo_meta($id, 'rank_math_robots', $termo);
    $padrao = suds_planner_seo_rm_robots($grupo);
    if (is_array($rm) && $rm) {
        foreach (array_keys($r) as $k) { $r[$k] = in_array($k, $rm, true); }
        $lim = suds_planner_seo_rm_limites(suds_planner_seo_meta($id, 'rank_math_advanced_robots', $termo));
        if (!$lim && $padrao) { $lim = $padrao[1]; }
    } elseif ($padrao) {
        foreach (array_keys($r) as $k) { $r[$k] = in_array($k, $padrao[0], true); }
        $lim = $padrao[1];
    }
    $sp = suds_planner_seo_sp_robots($sp_chave, $sp_nome);
    $sp_meta = ['noindex' => 'index', 'nofollow' => 'follow', 'nosnippet' => 'snippet', 'noarchive' => 'archive', 'noimageindex' => 'imageindex'];
    foreach ($sp_meta as $k => $m) {
        if ($sp[$k] || suds_planner_seo_meta($id, '_seopress_robots_' . $m, $termo) === 'yes') { $r[$k] = true; }
    }
    $r['limites'] = $lim;
    return $r;
}

// robots do post: o do SUDS (1 = não indexar, 0 = indexar) por cima do herdado
function suds_planner_seo_robots_post($post) {
    $r = suds_planner_seo_robots_de($post->ID, false, 'pt_' . $post->post_type, 'seopress_titles_single_titles', $post->post_type);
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
    if ((is_singular() || is_home()) && $o instanceof WP_Post) { return suds_planner_seo_fechado($o) ? '' : suds_planner_seo_valor($o, 'desc')['valor']; }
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
    $x = null;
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
        $x = suds_planner_seo_robots_de($o->term_id, true, 'tax_' . $o->taxonomy, 'seopress_titles_tax_titles', $o->taxonomy);
        $tr = suds_planner_seo_meta($o->term_id, 'rank_math_robots', true);
        $ni = !(is_array($tr) && in_array('index', $tr, true)) && $x['noindex'];
        $ni = $ni || (int) $o->count === 0;
        $nf = $x['nofollow'];
    }
    if ($ni) {
        $r['noindex'] = true;
        unset($r['max-image-preview'], $r['max-snippet'], $r['max-video-preview']);
    } else {
        foreach (['nosnippet', 'noarchive', 'noimageindex'] as $k) {
            if (!empty($x[$k])) { $r[$k] = true; }
        }
        unset($r['max-image-preview'], $r['max-snippet'], $r['max-video-preview']);
        if (get_option('blog_public')) {
            // o limite salvo; sem ele, trechos e imagens grandes para o Google e as IAs (o padrão do Rank Math), menos onde
            // o dono restringiu (nosnippet: sem trecho nem vídeo; noimageindex: sem a imagem grande)
            $aberto = [];
            if (empty($x['nosnippet'])) { $aberto += ['max-snippet' => '-1', 'max-video-preview' => '-1']; }
            if (empty($x['noimageindex'])) { $aberto['max-image-preview'] = 'large'; }
            foreach ((($x['limites'] ?? []) + $aberto) as $k => $v) { $r[$k] = $v; }
        }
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
        $og_d = suds_planner_seo_fechado($o) ? '' : suds_planner_seo_um(suds_planner_seo_vars((string) suds_planner_seo_meta($o->ID, 'rank_math_facebook_description'), $o),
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

// ---------- schema por tipo de post (1.7): produto, serviço, negócio local ou artigo, além da página ----------
// O de cada tipo de post público: o escolhido em Configurações → SUDS Planner; sem escolha, o que o plugin antigo dava
// ao tipo (Rank Math: pt_<tipo>_default_rich_snippet; SEOPress PRO: esquema automático com a regra "tipo de post igual
// a"); sem nenhum dos dois, post é BlogPosting e o resto só a página, como na 1.6.
function suds_planner_seo_schemas() {
    return ['nenhum' => 'Nenhum (só a página)', 'Product' => 'Produto (Product)', 'Service' => 'Serviço (Service)',
            'LocalBusiness' => 'Negócio local (LocalBusiness)', 'Article' => 'Artigo (Article)', 'BlogPosting' => 'Post de blog (BlogPosting)',
            'NewsArticle' => 'Notícia (NewsArticle)'];
}
// o que se guarda de cada tipo: [tipo do valor, grupo, rótulo, exemplo, ajuda]. Tipo: schema, nome (modelo com variáveis),
// texto, campo (nome de um campo do ACF ou personalizado), campos (vários, separados por vírgula), tax, subtipo, check.
// Grupo: '' (todos), produto, local
function suds_planner_seo_tipo_campos() {
    return [
        'schema'         => ['schema', '', 'Schema', '', ''],
        'nome'           => ['nome', '', 'Nome', '%title%', 'Com as variáveis do título: %title%, %customfield(campo)%... Ex.: Curso de %title%. Vazio no post, o título.'],
        'descricao'      => ['campo', '', 'Campo da descrição', '', 'Vazio (ou vazio no post): a descrição SEO da página.'],
        'imagens'        => ['campos', '', 'Campos das imagens', '', 'imagem_* vale imagem_1 a imagem_10. A imagem destacada vem primeiro.'],
        'ativo'          => ['campo', '', 'Campo que liga o schema', '', 'Desmarcado ou 0 no post: o post sai só como página.'],
        'categoria'      => ['tax', '', 'Categoria (taxonomia)', '', ''],
        'categoria_fixa' => ['texto', '', 'Categoria quando o post não tem termo', '', ''],
        'preco'          => ['campo', '', 'Campo do preço', '', 'Sem preço, o schema sai sem oferta (offers).'],
        'moeda'          => ['texto', '', 'Moeda do preço', 'BRL', 'Sigla de 3 letras (BRL, USD, EUR...). Vazio: BRL.'],
        'marca'          => ['texto', '', 'Marca', '', 'Do produto ou do serviço oferecido pelo negócio local. Vazio: o nome da empresa.'],
        'codigo'         => ['campo', 'produto', 'Campo do código', '', 'Vira o modelo (model); vazio no post, o título.'],
        'repetidor'      => ['campo', 'produto', 'Repetidor do ACF', '', 'Cada linha vira uma propriedade: o rótulo, o valor de um subcampo e os outros subcampos na descrição.'],
        'rep_rotulo'     => ['texto', 'produto', 'Rótulo de cada linha', '', 'Vazio: o rótulo do repetidor. Ex.: Medida.'],
        'rep_valor'      => ['campo', 'produto', 'Subcampo do valor', '', 'Vazio: o primeiro.'],
        'subtipo'        => ['subtipo', 'local', 'Tipo do negócio', 'LocalBusiness', 'Um tipo do schema.org (AutoRepair, HairSalon, MedicalClinic...). A página marcada como unidade (caixa "Unidade") sai com o negócio local da unidade.'],
        'endereco'       => ['campos', 'local', 'Campos do endereço (rua, número, bairro)', '', 'Juntados com vírgula.'],
        'cidade'         => ['campo', 'local', 'Campo da cidade', '', 'Também vira a área atendida.'],
        'estado'         => ['campo', 'local', 'Campo do estado', '', ''],
        'cep'            => ['campo', 'local', 'Campo do CEP', '', ''],
        'pais'           => ['texto', 'local', 'País', 'BR', 'Quando o post não tem o país no campo abaixo nem um telefone de fora (+54, +595...). Vazio: o país da empresa, mais acima nesta tela.'],
        'pais_campo'     => ['campo', 'local', 'Campo do país', '', 'Nome ou sigla (Argentina, AR). Vazio no post: o do código do telefone ou o país acima.'],
        'telefone'       => ['campos', 'local', 'Campos do telefone', '', 'O primeiro preenchido (ex.: telefone, whatsapp).'],
        'email'          => ['campo', 'local', 'Campo do e-mail', '', ''],
        'perfis'         => ['campos', 'local', 'Campos dos perfis (sameAs)', '', 'Site, Instagram...'],
        'mapa'           => ['campo', 'local', 'Campo do link do mapa', '', ''],
        'lat'            => ['campo', 'local', 'Campo da latitude', '', ''],
        'lng'            => ['campo', 'local', 'Campo da longitude', '', ''],
        'logo'           => ['campo', 'local', 'Campo do logo', '', 'Também é a imagem quando não há outra.'],
        'horarios'       => ['campo', 'local', 'Campo do horário', '', 'Texto, uma linha por faixa: "Segunda a sexta: 8h às 18h", "Sábado: 8h às 12h".'],
        'rede'           => ['texto', 'local', 'Rede da empresa (memberOf)', '', 'Ex.: Rede de revendedores autorizados. Vira um programa da empresa do site.'],
        'servico'        => ['texto', 'local', 'Serviço oferecido (makesOffer)', '', 'Ex.: Instalação e manutenção dos produtos da marca.'],
        'servico_tipo'   => ['texto', 'local', 'Tipo do serviço oferecido', '', 'Ex.: Manutenção.'],
        'lista'          => ['check', '', 'Lista na página do tipo', '', 'Na página de arquivo do tipo (ou na página com o mesmo endereço), uma lista (ItemList) com os posts.'],
    ];
}
function suds_planner_seo_tcfg($tipo, $k) {
    $o = get_option('suds_planner_seo_schema', []);
    return (is_array($o) && isset($o[$tipo][$k]) && is_scalar($o[$tipo][$k])) ? trim((string) $o[$tipo][$k]) : '';
}

// o schema que o plugin antigo dava ao tipo; tipo '' = ele não dizia, ou dava um que o plugin não gera (evento, receita...)
function suds_planner_seo_schema_herdado($tipo) {
    $rm = suds_planner_seo_rm('titles', 'pt_' . $tipo . '_default_rich_snippet');
    if (is_string($rm) && $rm !== '') {
        $art = suds_planner_seo_rm('titles', 'pt_' . $tipo . '_default_article_type');
        $m = ['off' => 'nenhum', 'product' => 'Product', 'service' => 'Service',
              'article' => in_array($art, ['Article', 'BlogPosting', 'NewsArticle'], true) ? $art : 'Article'];
        return ['tipo' => $m[$rm] ?? '', 'de' => 'Rank Math'];
    }
    $sp = suds_planner_seo_sp_esquema($tipo);
    return ['tipo' => $sp, 'de' => $sp !== '' ? 'SEOPress' : ''];
}
// SEOPress PRO: esquema automático (tipo seopress_schemas) de produto, serviço ou artigo com a regra do tipo de post
// (guardado por um dia; a troca de estado, quando o SEOPress volta ou sai, apaga)
function suds_planner_seo_sp_esquema($tipo) {
    if (!suds_planner_seo_herda('seopress')) { return ''; }
    $por_tipo = get_transient('suds_planner_seo_sp_esquemas');
    if (!is_array($por_tipo)) {
        $por_tipo = [];
        $ids = get_posts(['post_type' => 'seopress_schemas', 'post_status' => 'publish', 'numberposts' => 50, 'fields' => 'ids']);
        foreach ($ids as $id) {
            $art = (string) get_post_meta($id, '_seopress_pro_rich_snippets_article_type', true);
            $m = ['products' => 'Product', 'services' => 'Service', 'localbusiness' => 'LocalBusiness',
                  'articles' => in_array($art, ['Article', 'BlogPosting', 'NewsArticle'], true) ? $art : 'Article'];
            $t = (string) get_post_meta($id, '_seopress_pro_rich_snippets_type', true);
            if (!isset($m[$t])) { continue; }
            foreach (suds_planner_seo_sp_regra_tipos(get_post_meta($id, '_seopress_pro_rich_snippets_rules', true)) as $pt) {
                if (!isset($por_tipo[$pt])) { $por_tipo[$pt] = $m[$t]; }
            }
        }
        set_transient('suds_planner_seo_sp_esquemas', $por_tipo, DAY_IN_SECONDS);
    }
    return $por_tipo[$tipo] ?? '';
}
// os tipos de post das condições "tipo de post igual a" (grupos de condições, em qualquer nível)
function suds_planner_seo_sp_regra_tipos($r) {
    if (!is_array($r)) { return []; }
    if (($r['filter'] ?? '') === 'post_type' && isset($r['cpt']) && is_string($r['cpt']) && ($r['cond'] ?? 'equal') === 'equal') { return [$r['cpt']]; }
    $out = [];
    foreach ($r as $x) { $out = array_merge($out, suds_planner_seo_sp_regra_tipos($x)); }
    return $out;
}

// o schema em uso no tipo: o escolhido, o herdado ou o padrão
function suds_planner_seo_schema_do_tipo($tipo) {
    $v = suds_planner_seo_tcfg($tipo, 'schema');
    if (!isset(suds_planner_seo_schemas()[$v])) { $v = suds_planner_seo_schema_herdado($tipo)['tipo']; }
    if ($v === '') { $v = $tipo === 'post' ? 'BlogPosting' : 'nenhum'; }
    return $v;
}

// valor de um campo do post: o do ACF (formatado) ou, sem ele, o campo personalizado
function suds_planner_seo_campo($id, $nome) {
    if ($nome === '') { return ''; }
    if (function_exists('get_field')) {
        $v = get_field($nome, $id);
        if ($v !== null && $v !== false && $v !== '' && $v !== []) { return $v; }
    }
    return get_post_meta($id, $nome, true);
}
// texto de um valor: número ou texto, o rótulo de uma escolha do ACF, uma lista separada por vírgula
function suds_planner_seo_campo_txt($v) {
    if (is_array($v) && isset($v['label']) && is_scalar($v['label'])) { $v = $v['label']; }
    if (is_array($v)) { return implode(', ', array_filter(array_map('suds_planner_seo_campo_txt', array_values($v)), 'strlen')); }
    return is_scalar($v) && !is_bool($v) ? suds_planner_seo_limpo((string) $v) : '';
}
// endereços das imagens de um campo: id do anexo, imagem do ACF, endereço ou galeria (lista deles)
function suds_planner_seo_campo_imagens($v) {
    if (is_array($v) && (isset($v['ID']) || isset($v['id']) || isset($v['url']))) { $v = $v['ID'] ?? ($v['id'] ?? $v['url']); }
    if (is_array($v)) {
        $u = [];
        foreach ($v as $x) { $u = array_merge($u, suds_planner_seo_campo_imagens($x)); }
        return $u;
    }
    if (is_numeric($v) && (int) $v > 0) {
        $x = wp_get_attachment_image_url((int) $v, 'full');
        return $x ? [$x] : [];
    }
    return is_string($v) && preg_match('#^https?://\S+$#i', trim($v)) ? [trim($v)] : [];
}
// nomes de campo separados por vírgula; imagem_* vale imagem_1 a imagem_10
function suds_planner_seo_nomes_campos($s) {
    $out = [];
    foreach (preg_split('/[\s,;]+/', (string) $s, -1, PREG_SPLIT_NO_EMPTY) as $n) {
        if (substr($n, -1) !== '*') { $out[] = $n; continue; }
        for ($i = 1; $i <= 10; $i++) { $out[] = substr($n, 0, -1) . $i; }
    }
    return array_values(array_unique($out));
}
// preço de um campo ("R$ 1.234,56", "1234.56", "US$ 1,234.56", "1.234") com ponto e duas casas; '' = sem preço. Com
// vírgula e ponto, o último separa os centavos; só pontos (ou só vírgulas) seguidos de 3 dígitos separam os milhares
function suds_planner_seo_preco($v) {
    $s = trim(preg_replace('/[^0-9,.]/', '', suds_planner_seo_campo_txt($v)), '.,');
    $dec = strpos($s, ',') !== false && strpos($s, '.') !== false ? (strrpos($s, ',') > strrpos($s, '.') ? ',' : '.') : '';
    if ($dec === '') {
        $sep = strpos($s, ',') !== false ? ',' : '.';
        $dec = preg_match('/^\d{1,3}(' . preg_quote($sep, '/') . '\d{3})+$/', $s) ? '' : $sep;
        if ($dec === '') { $s = str_replace($sep, '', $s); }
    }
    if ($dec !== '') { $s = str_replace([$dec === ',' ? '.' : ',', $dec], ['', '.'], $s); }
    $n = (float) $s;
    return $n > 0 ? number_format($n, 2, '.', '') : '';
}

// taxonomias públicas do tipo de post, com o rótulo de cada uma (o nome no singular)
function suds_planner_seo_taxonomias($tipo) {
    $out = [];
    foreach (get_object_taxonomies($tipo, 'objects') as $t) {
        if (empty($t->public) || $t->name === 'post_format') { continue; }
        $out[$t->name] = suds_planner_seo_limpo(!empty($t->labels->singular_name) ? $t->labels->singular_name : $t->label);
    }
    return $out;
}
function suds_planner_seo_termos_nomes($id, $tax) {
    $t = get_the_terms($id, $tax);
    if (!is_array($t)) { return []; }
    return array_values(array_filter(array_map(function ($x) { return suds_planner_seo_limpo($x->name); }, $t), 'strlen'));
}

// linhas de um repetidor do ACF, com o rótulo dele e o de cada subcampo (sem o ACF, do campo personalizado: nome = a
// quantidade de linhas, nome_0_subcampo... os valores)
function suds_planner_seo_repetidor($id, $nome) {
    $r = ['rotulo' => ucfirst(str_replace(['_', '-'], ' ', $nome)), 'subs' => [], 'linhas' => []];
    if (function_exists('get_field_object')) {
        $f = get_field_object($nome, $id, false, false);
        if (is_array($f)) {
            if (!empty($f['label'])) { $r['rotulo'] = suds_planner_seo_limpo($f['label']); }
            foreach ((array) ($f['sub_fields'] ?? []) as $s) {
                if (is_array($s) && !empty($s['name'])) { $r['subs'][$s['name']] = suds_planner_seo_limpo($s['label'] ?? $s['name']); }
            }
        }
    }
    $v = function_exists('get_field') ? get_field($nome, $id) : null;
    if (is_array($v)) {
        $r['linhas'] = array_values(array_filter($v, 'is_array'));
        return $r;
    }
    $n = min(100, (int) get_post_meta($id, $nome, true));
    $meta = $n > 0 ? get_post_meta($id) : [];
    for ($i = 0; $i < $n; $i++) {
        $p = $nome . '_' . $i . '_';
        $linha = [];
        foreach ((array) $meta as $k => $vals) {
            if (strpos((string) $k, $p) === 0 && is_array($vals) && $vals) { $linha[substr($k, strlen($p))] = maybe_unserialize($vals[0]); }
        }
        if ($linha) { $r['linhas'][] = $linha; }
    }
    return $r;
}
// cada linha do repetidor do tipo vira um PropertyValue: o rótulo, o valor do subcampo escolhido (vazio: o primeiro) e
// os outros subcampos na descrição
function suds_planner_seo_props_repetidor($id, $tipo) {
    $nome = suds_planner_seo_tcfg($tipo, 'repetidor');
    if ($nome === '') { return []; }
    $r = suds_planner_seo_repetidor($id, $nome);
    $rotulo = suds_planner_seo_um(suds_planner_seo_tcfg($tipo, 'rep_rotulo'), $r['rotulo']);
    $chave = suds_planner_seo_tcfg($tipo, 'rep_valor');
    $out = [];
    foreach ($r['linhas'] as $l) {
        $txt = [];
        foreach ($l as $k => $v) {
            $t = suds_planner_seo_campo_txt($v);
            if ($t !== '') { $txt[(string) $k] = $t; }
        }
        $k = $chave !== '' ? $chave : (string) key($txt);
        if (!isset($txt[$k])) { continue; }
        $p = ['@type' => 'PropertyValue', 'name' => $rotulo, 'value' => $txt[$k]];
        unset($txt[$k]);
        $d = [];
        foreach ($txt as $sk => $t) { $d[] = ($r['subs'][$sk] ?? ucfirst(str_replace(['_', '-'], ' ', $sk))) . ': ' . $t; }
        if ($d) { $p['description'] = implode('; ', $d); }
        $out[] = $p;
    }
    return $out;
}

// telefone brasileiro como +55-DD-NÚMERO (com DDD, com ou sem 55 e 0 na frente); o de negócio de outro país, o escrito
// com outro código (+54, +595...) e outro formato ficam como vieram
function suds_planner_seo_telefone($v, $pais = 'BR') {
    $t = suds_planner_seo_campo_txt($v);
    if ($pais !== 'BR' || (preg_match('/\+\s*\d/', $t) && !preg_match('/\+\s*55/', $t))) { return $t; }
    $d = preg_replace('/\D+/', '', $t);
    if (preg_match('/^0[3589]00/', $d)) { return $t; }       // 0800, 0300...
    if (strlen($d) > 11 && strpos($d, '55') === 0) { $d = substr($d, 2); }
    if ((strlen($d) === 11 || strlen($d) === 12) && $d[0] === '0') { $d = substr($d, 1); }
    return (strlen($d) === 10 || strlen($d) === 11) ? '+55-' . substr($d, 0, 2) . '-' . substr($d, 2) : $t;
}
// o país (sigla ISO de 2 letras) pelo código do telefone escrito com +: "(+54 343) 490-1971" → AR; sem + ou código
// que não está na lista: vazio
function suds_planner_seo_pais_do_telefone($t) {
    if (!preg_match('/\+\s*(\d{1,3})/', (string) $t, $m)) { return ''; }
    $codigos = ['55' => 'BR', '54' => 'AR', '595' => 'PY', '598' => 'UY', '56' => 'CL', '591' => 'BO', '51' => 'PE',
                '57' => 'CO', '58' => 'VE', '593' => 'EC', '597' => 'SR', '592' => 'GY', '52' => 'MX', '1' => 'US',
                '351' => 'PT', '34' => 'ES', '39' => 'IT', '33' => 'FR', '49' => 'DE', '44' => 'GB', '244' => 'AO', '258' => 'MZ'];
    for ($n = 3; $n >= 1; $n--) {
        $c = substr($m[1], 0, $n);
        if (strlen($c) === $n && isset($codigos[$c])) { return $codigos[$c]; }
    }
    return '';
}
// o país como sigla ISO: "BR", "ar" ou o nome ("Argentina", "Paraguai"...); nome que não está na lista fica como veio
function suds_planner_seo_pais($v) {
    $v = trim((string) $v);
    if (preg_match('/^[A-Za-z]{2}$/', $v)) { return strtoupper($v); }
    $nomes = ['brasil' => 'BR', 'brazil' => 'BR', 'argentina' => 'AR', 'paraguai' => 'PY', 'paraguay' => 'PY',
              'uruguai' => 'UY', 'uruguay' => 'UY', 'chile' => 'CL', 'bolivia' => 'BO', 'peru' => 'PE', 'colombia' => 'CO',
              'venezuela' => 'VE', 'equador' => 'EC', 'ecuador' => 'EC', 'mexico' => 'MX', 'portugal' => 'PT',
              'espanha' => 'ES', 'espana' => 'ES', 'estados unidos' => 'US', 'eua' => 'US', 'angola' => 'AO', 'mocambique' => 'MZ'];
    $k = strtolower(remove_accents($v));
    return $nomes[$k] ?? $v;
}
// o país de quem não diz outro: o da empresa em Configurações → SUDS Planner (ou herdado do plugin antigo), senão BR
function suds_planner_seo_pais_padrao() {
    return suds_planner_seo_um(suds_planner_seo_pais(suds_planner_seo_get('org_pais')), 'BR');
}
// "Segunda a sexta: 8h às 18h" (uma faixa por linha; "Sábado: 8h às 12h e 13h30 às 17h") → OpeningHoursSpecification.
// Linha fechada ou que não se entende fica de fora
function suds_planner_seo_horarios($texto) {
    $dias = ['seg' => 'Monday', 'ter' => 'Tuesday', 'qua' => 'Wednesday', 'qui' => 'Thursday', 'sex' => 'Friday', 'sab' => 'Saturday', 'dom' => 'Sunday'];
    $ordem = array_values($dias);
    $nomes = implode('|', array_keys($dias));
    $hora = function ($h) {
        return preg_match('/(\d{1,2})h(\d{2})?/', $h, $m) ? sprintf('%02d:%s', (int) $m[1], isset($m[2]) && $m[2] !== '' ? $m[2] : '00') : '';
    };
    $out = [];
    foreach (preg_split('/\R/', suds_planner_seo_campo_txt_linhas($texto)) as $linha) {
        $l = strtolower(remove_accents($linha));
        if (strpos($l, 'fechad') !== false) { continue; }
        if (!preg_match_all('/(\d{1,2}h\d{0,2})\s*(?:as|a|-|ate)\s*(\d{1,2}h\d{0,2})/', $l, $faixas, PREG_SET_ORDER)) {
            // o formato da caixa das unidades: "seg-sex 08:00-18:00"
            foreach (function_exists('suds_planner_unidade_horas_de_texto') ? suds_planner_unidade_horas_de_texto($linha) : [] as $h) {
                $out[] = ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => $h['dias'], 'opens' => $h['abre'], 'closes' => $h['fecha']];
            }
            continue;
        }
        $lista = [];
        if (preg_match('/\b(' . $nomes . ')[a-z\-]*\.?\s*(?:a|ate|-)\s*(' . $nomes . ')/', $l, $r)) {
            $i = array_search($dias[$r[1]], $ordem, true);
            $f = array_search($dias[$r[2]], $ordem, true);
            $lista = array_slice($ordem, $i, max(1, $f - $i + 1));
        } elseif (preg_match('/\b(' . $nomes . ')/', $l, $r)) {
            $lista = [$dias[$r[1]]];
        }
        foreach ($lista ? $faixas : [] as $fx) {
            $abre = $hora($fx[1]);
            $fecha = $hora($fx[2]);
            if ($abre && $fecha) { $out[] = ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => $lista, 'opens' => $abre, 'closes' => $fecha]; }
        }
    }
    return $out;
}
// texto de várias linhas de um campo (o campo_txt junta tudo numa linha)
function suds_planner_seo_campo_txt_linhas($v) {
    return is_scalar($v) && !is_bool($v) ? html_entity_decode(wp_strip_all_tags((string) $v), ENT_QUOTES, 'UTF-8') : '';
}
// o post sai com o schema do tipo? O campo que liga (se houver) desmarcado ou 0 no post: não
function suds_planner_seo_item_ativo($o) {
    $c = suds_planner_seo_tcfg($o->post_type, 'ativo');
    if ($c === '') { return true; }
    $v = suds_planner_seo_campo($o->ID, $c);
    return $v === '' || $v === null || (bool) $v;
}

// tipo de post cuja lista vai na página atual: o arquivo do tipo, ou a página com o endereço dele ('' = nenhum)
function suds_planner_seo_lista_de() {
    foreach (suds_planner_seo_tipos() as $t) {
        if (suds_planner_seo_tcfg($t, 'lista') !== '1') { continue; }
        if (is_post_type_archive($t)) { return $t; }
        $obj = get_post_type_object($t);
        $slugs = [$t];
        if ($obj && !empty($obj->rewrite['slug'])) { $slugs[] = $obj->rewrite['slug']; }
        if ($obj && is_string($obj->has_archive ?? null) && $obj->has_archive !== '') { $slugs[] = $obj->has_archive; }
        if (is_page($slugs)) { return $t; }
    }
    return '';
}
// a lista (ItemList) dos posts publicados do tipo com o schema ligado, em ordem de título; nome = a rede ou o tipo
function suds_planner_seo_lista($t, $url) {
    $posts = get_posts(['post_type' => $t, 'post_status' => 'publish', 'numberposts' => 500, 'orderby' => 'title', 'order' => 'ASC']); // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- a lista inteira do tipo, numa consulta, so na pagina da lista
    $itens = [];
    foreach ($posts as $p) {
        if (!suds_planner_seo_item_ativo($p)) { continue; }
        $itens[] = ['@type' => 'ListItem', 'position' => count($itens) + 1, 'url' => get_permalink($p), 'name' => suds_planner_seo_titulo_post($p)];
    }
    if (!$itens) { return null; }
    $obj = get_post_type_object($t);
    return ['@type' => 'ItemList', '@id' => $url . '#lista', 'name' => suds_planner_seo_um(suds_planner_seo_tcfg($t, 'rede'), $obj ? $obj->labels->name : $t),
            'numberOfItems' => count($itens), 'itemListElement' => $itens];
}

// o que o SEO do plugin põe no schema do tipo ('' = nada além da página; lista = a lista na página do tipo): para o
// plugin de schema próprio de um site sair do caminho e não duplicar
function suds_planner_seo_schema_proprio($tipo, $lista = false) {
    if (!suds_planner_seo_ligado() || suds_planner_seo_cfg('sem_schema') === '1') { return ''; }
    if ($lista) { return suds_planner_seo_tcfg($tipo, 'lista') === '1' ? 'ItemList' : ''; }
    $st = suds_planner_seo_schema_do_tipo($tipo);
    return $st === 'nenhum' ? '' : $st;
}

// o produto, o serviço ou o negócio local da página: nome, descrição (a do campo ou a do SEO), imagens, categoria e
// preço; o produto também com marca, fabricante (a empresa), código e propriedades (os termos de cada taxonomia do
// tipo e as linhas do repetidor); o negócio local com endereço, contato, mapa, horário, rede e serviço oferecido
function suds_planner_seo_item($st, $o, $url, $desc, $img) {
    $t = $o->post_type;
    $org = home_url('/') . '#organization';
    $cfg = function ($k) use ($t) { return suds_planner_seo_tcfg($t, $k); };
    $campo = function ($k) use ($o, $cfg) { return suds_planner_seo_campo($o->ID, $cfg($k)); };
    $sub = $cfg('subtipo');
    $tipo = $st === 'LocalBusiness' && preg_match('/^[A-Z][A-Za-z]+$/', $sub) ? $sub : $st;
    $ids = ['Product' => '#product', 'Service' => '#service', 'LocalBusiness' => '#localbusiness'];
    $nome = suds_planner_seo_vars(suds_planner_seo_um($cfg('nome'), '%title%'), $o);
    $e = ['@type' => $tipo, '@id' => $url . $ids[$st], 'name' => suds_planner_seo_um($nome, suds_planner_seo_titulo_post($o)), 'url' => $url];
    $d = suds_planner_seo_um(suds_planner_seo_campo_txt($campo('descricao')), $desc);
    if ($d !== '') { $e['description'] = $d; }
    $imgs = [];
    $dest = get_the_post_thumbnail_url($o, 'full');
    if ($dest) { $imgs[] = $dest; }
    foreach (suds_planner_seo_nomes_campos($cfg('imagens')) as $c) {
        $imgs = array_merge($imgs, suds_planner_seo_campo_imagens(suds_planner_seo_campo($o->ID, $c)));
    }
    $logo = $st === 'LocalBusiness' ? suds_planner_seo_campo_imagens($campo('logo')) : [];
    if (!$imgs) { $imgs = $logo; }
    if (!$imgs && $img) { $imgs[] = $img['url']; }      // a de compartilhamento da página
    if ($imgs) { $e['image'] = array_values(array_unique($imgs)); }
    $taxs = suds_planner_seo_taxonomias($t);
    $ct = $cfg('categoria');
    $cat = suds_planner_seo_um(isset($taxs[$ct]) ? implode(', ', suds_planner_seo_termos_nomes($o->ID, $ct)) : '', $cfg('categoria_fixa'));
    $marca = suds_planner_seo_um($cfg('marca'), suds_planner_seo_get('org_nome'), get_bloginfo('name'));
    if ($st === 'Service') {
        $e['provider'] = ['@id' => $org];
        if ($cat !== '') { $e['serviceType'] = $cat; }
    } elseif ($st === 'LocalBusiness') {
        $cidade = suds_planner_seo_campo_txt($campo('cidade'));
        $rua = [];
        foreach (suds_planner_seo_nomes_campos($cfg('endereco')) as $c) { $rua[] = suds_planner_seo_campo_txt(suds_planner_seo_campo($o->ID, $c)); }
        $end = array_filter(['streetAddress' => implode(', ', array_filter($rua, 'strlen')), 'addressLocality' => $cidade,
                             'addressRegion' => suds_planner_seo_campo_txt($campo('estado')), 'postalCode' => suds_planner_seo_campo_txt($campo('cep'))], 'strlen');
        $tel = '';
        foreach (suds_planner_seo_nomes_campos($cfg('telefone')) as $c) {
            $tel = suds_planner_seo_campo_txt(suds_planner_seo_campo($o->ID, $c));
            if ($tel !== '') { break; }
        }
        // o país: o do campo do post, o do código do telefone (+54...), o fixo do tipo ou o da empresa
        $pais = suds_planner_seo_um(suds_planner_seo_pais(suds_planner_seo_campo_txt($campo('pais_campo'))),
                                    suds_planner_seo_pais_do_telefone($tel), suds_planner_seo_pais($cfg('pais')), suds_planner_seo_pais_padrao());
        if ($end) { $e['address'] = array_merge(['@type' => 'PostalAddress'], $end, ['addressCountry' => $pais]); }
        if ($cidade !== '') { $e['areaServed'] = ['@type' => 'City', 'name' => $cidade]; }
        if ($tel !== '') { $e['telephone'] = suds_planner_seo_telefone($tel, $pais); }
        $email = suds_planner_seo_campo_txt($campo('email'));
        if ($email !== '' && is_email($email)) { $e['email'] = $email; }
        if ($logo) { $e['logo'] = $logo[0]; }
        $perfis = [];
        foreach (suds_planner_seo_nomes_campos($cfg('perfis')) as $c) {
            $u = suds_planner_seo_campo_txt(suds_planner_seo_campo($o->ID, $c));
            if (preg_match('#^https?://\S+$#i', $u)) { $perfis[] = $u; }
        }
        if ($perfis) { $e['sameAs'] = array_values(array_unique($perfis)); }
        $mapa = suds_planner_seo_campo_txt($campo('mapa'));
        if (preg_match('#^https?://\S+$#i', $mapa)) { $e['hasMap'] = $mapa; }
        $lat = str_replace(',', '.', suds_planner_seo_campo_txt($campo('lat')));
        $lng = str_replace(',', '.', suds_planner_seo_campo_txt($campo('lng')));
        if (is_numeric($lat) && is_numeric($lng)) { $e['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float) $lat, 'longitude' => (float) $lng]; }
        $h = suds_planner_seo_horarios($campo('horarios'));
        if ($h) { $e['openingHoursSpecification'] = $h; }
        if ($cfg('rede') !== '') { $e['memberOf'] = ['@type' => 'ProgramMembership', 'programName' => $cfg('rede'), 'hostingOrganization' => ['@id' => $org]]; }
        if ($cfg('servico') !== '') {
            $s = ['@type' => 'Service', 'name' => $cfg('servico')];
            if ($cfg('servico_tipo') !== '') { $s['serviceType'] = $cfg('servico_tipo'); }
            $s['brand'] = ['@type' => 'Brand', 'name' => $marca];
            $e['makesOffer'] = ['@type' => 'Offer', 'itemOffered' => $s];
        }
    } else {
        $e['brand'] = ['@type' => 'Brand', 'name' => $marca];
        $e['manufacturer'] = ['@id' => $org];
        if ($cfg('codigo') !== '') { $e['model'] = suds_planner_seo_um(suds_planner_seo_campo_txt($campo('codigo')), suds_planner_seo_titulo_post($o)); }
        if ($cat !== '') { $e['category'] = $cat; }
        $props = [];
        foreach ($taxs as $tax => $rotulo) {
            $n = $tax === $ct ? [] : suds_planner_seo_termos_nomes($o->ID, $tax);
            if ($n) { $props[] = ['@type' => 'PropertyValue', 'name' => $rotulo, 'value' => implode(', ', $n)]; }
        }
        $props = array_merge($props, suds_planner_seo_props_repetidor($o->ID, $t));
        if ($props) { $e['additionalProperty'] = $props; }
    }
    $preco = $st === 'LocalBusiness' ? '' : suds_planner_seo_preco($campo('preco'));
    if ($preco !== '') {        // sem preço, sem offers: oferta sem preço é erro no Google
        $moeda = strtoupper($cfg('moeda'));
        $e['offers'] = ['@type' => 'Offer', 'price' => $preco, 'priceCurrency' => preg_match('/^[A-Z]{3}$/', $moeda) ? $moeda : 'BRL',
                        'url' => $url, 'seller' => ['@id' => $org]];
    }
    $e['mainEntityOfPage'] = ['@id' => $url . '#webpage'];
    return $e;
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
        // a trilha só com dois itens ou mais (o Google pede dois; a página inicial fica sem trilha e sem a referência a ela)
        $lista = [];
        foreach (suds_planner_seo_migalhas() as $i => $m) {
            $lista[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $m['nome'], 'item' => is_string($m['url']) ? $m['url'] : ''];
        }
        $pag = [
            '@type' => 'WebPage', '@id' => $url . '#webpage', 'url' => $url, 'name' => suds_planner_seo_titulo_atual(),
            'isPartOf' => ['@id' => $site], 'datePublished' => get_post_time('c', false, $o),
            'dateModified' => get_post_modified_time('c', false, $o), 'inLanguage' => $lang,
        ];
        if (count($lista) >= 2) { $pag['breadcrumb'] = ['@id' => $url . '#breadcrumb']; }
        if ($desc !== '') { $pag['description'] = $desc; }
        if (is_front_page()) { $pag['about'] = ['@id' => $org]; }
        $img = suds_planner_seo_imagem();
        if ($img) {
            $im = ['@type' => 'ImageObject', '@id' => $url . '#primaryimage', 'url' => $img['url']];
            if ($img['w'] && $img['h']) { $im['width'] = $img['w']; $im['height'] = $img['h']; }
            $g[] = $im;
            $pag['primaryImageOfPage'] = ['@id' => $url . '#primaryimage'];
        }
        $lt = suds_planner_seo_lista_de();        // a página com o endereço de um tipo de post: a lista dele
        $il = $lt !== '' ? suds_planner_seo_lista($lt, $url) : null;
        if ($il) { $pag['mainEntity'] = ['@id' => $il['@id']]; }
        $g[] = $pag;
        if (isset($pag['breadcrumb'])) { $g[] = ['@type' => 'BreadcrumbList', '@id' => $url . '#breadcrumb', 'itemListElement' => $lista]; }
        if ($il) { $g[] = $il; }
        // o schema do tipo de post; a página inicial fica só como página, o produto da loja é o do WooCommerce e o post com
        // senha não leva os campos dele
        $st = is_front_page() || suds_planner_seo_fechado($o) || !suds_planner_seo_item_ativo($o) ? 'nenhum' : suds_planner_seo_schema_do_tipo($o->post_type);
        if ($st === 'Product' && $o->post_type === 'product' && class_exists('WooCommerce')) { $st = 'nenhum'; }
        // marcado como unidade na caixa do post (includes/unidades.php): o negócio local é o da unidade
        if ($st === 'LocalBusiness' && function_exists('suds_planner_unidade_propria') && (string) (suds_planner_unidade_propria($o)['ativo'] ?? '') === '1') { $st = 'nenhum'; }
        if (in_array($st, ['Product', 'Service', 'LocalBusiness'], true)) { $g[] = suds_planner_seo_item($st, $o, $url, $desc, $img); }
        if (in_array($st, ['Article', 'BlogPosting', 'NewsArticle'], true)) {
            $autor = get_userdata((int) $o->post_author);
            $art = [
                '@type' => $st, '@id' => $url . '#article', 'headline' => mb_substr($titulo, 0, 110),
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
    } elseif (is_post_type_archive() && ($lt = suds_planner_seo_lista_de()) !== '') {
        // arquivo do tipo com a lista ligada: a página da coleção e a lista
        $url = suds_planner_seo_url_atual();
        $il = suds_planner_seo_lista($lt, $url);
        if ($il) {
            $cp = ['@type' => 'CollectionPage', '@id' => $url . '#webpage', 'url' => $url, 'name' => suds_planner_seo_limpo(wp_get_document_title()),
                   'isPartOf' => ['@id' => $site], 'inLanguage' => $lang, 'mainEntity' => ['@id' => $il['@id']]];
            if ($desc !== '') { $cp['description'] = $desc; }
            array_push($g, $cp, $il);
        }
    }
    $g = apply_filters('suds_planner_seo_grafo', $g, $o, $org);      // includes/unidades.php: o negócio local de cada unidade
    $json = wp_json_encode(['@context' => 'https://schema.org', '@graph' => array_values($g)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
    if ($json) { wp_print_inline_script_tag($json, ['type' => 'application/ld+json', 'class' => 'suds-planner-schema']); }
}

// um nó por @id: o do schema por tipo de post (montado antes) fica e o repetido que um filtro trouxer sai (a unidade que só
// o schema velho do Rank Math indicava, num tipo de post que já sai como negócio local)
add_filter('suds_planner_seo_grafo', function ($g) {
    $vistos = [];
    foreach ($g as $i => $x) {
        $id = is_array($x) && isset($x['@id']) && is_string($x['@id']) ? $x['@id'] : '';
        if ($id === '') { continue; }
        if (isset($vistos[$id])) { unset($g[$i]); } else { $vistos[$id] = true; }
    }
    return $g;
}, 99);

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
// posts com "Indexar" explícito (o do SUDS ou o robots do post no Rank Math sem noindex) num tipo que é noindex por
// padrão (1.9.2): entram no sitemap desse tipo, como saem no <head>. [tipo => [ids]]
function suds_planner_seo_indexar_ids() {
    $ids = get_transient('suds_planner_seo_indexar');
    if (is_array($ids)) { return $ids; }
    global $wpdb;
    $sql = "SELECT p.ID, p.post_type FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_status = 'publish' AND m.meta_key = %s AND ";
    $linhas = (array) $wpdb->get_results($wpdb->prepare($sql . 'm.meta_value = %s', '_suds_seo_noindex', '0'), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- o primeiro %s (meta_key) esta em $sql; guardado no transient abaixo
    if (suds_planner_seo_herda('rank_math')) {
        $linhas = array_merge($linhas, (array) $wpdb->get_results($wpdb->prepare($sql . 'm.meta_value LIKE %s AND m.meta_value NOT LIKE %s', 'rank_math_robots', '%' . $wpdb->esc_like('"index"') . '%', '%' . $wpdb->esc_like('"noindex"') . '%'), ARRAY_A)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- o primeiro %s (meta_key) esta em $sql; guardado no transient abaixo
    }
    $ids = [];
    $noindex = [];
    foreach ($linhas as $l) {
        $t = (string) $l['post_type'];
        if (!isset($noindex[$t])) { $noindex[$t] = suds_planner_seo_pt_noindex($t); }
        if (!$noindex[$t] || in_array((int) $l['ID'], $ids[$t] ?? [], true)) { continue; }
        $p = get_post((int) $l['ID']);       // só os poucos de tipos noindex: o robots de verdade do post decide
        if ($p && !suds_planner_seo_robots_post($p)['noindex']) { $ids[$t][] = (int) $l['ID']; }
    }
    set_transient('suds_planner_seo_indexar', $ids, 12 * HOUR_IN_SECONDS);
    return $ids;
}

// a chave para comparar dois endereços: host em minúsculas (sem o ponto final), porta, caminho decodificado sem as barras
// das pontas e a consulta; http e https contam como o mesmo
function suds_planner_seo_url_chave($u) {
    $p = wp_parse_url((string) $u);
    if (!is_array($p)) { return ''; }
    return rtrim(strtolower((string) ($p['host'] ?? '')), '.') . (isset($p['port']) ? ':' . (int) $p['port'] : '') . '/'
        . trim(rawurldecode((string) ($p['path'] ?? '')), '/') . (isset($p['query']) && $p['query'] !== '' ? '?' . $p['query'] : '');
}

// posts que mandam o Google para outro endereço (1.9.2), fora do sitemap: o canonical aponta para outra URL, ou o endereço
// atual do post é a origem de um redirecionamento exato sem condição. Só se conferem os posts com canonical salvo e os
// que têm o slug de uma origem, nunca todos
function suds_planner_seo_desvia_ids() {
    $ids = get_transient('suds_planner_seo_desvia');
    if (is_array($ids)) { return $ids; }
    global $wpdb;
    $ids = [];
    $com = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s) AND meta_value <> '' LIMIT 5000", '_suds_seo_canonical', 'rank_math_canonical_url', '_seopress_robots_canonical')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- guardado no transient abaixo
    foreach ($com as $id) {
        $p = get_post((int) $id);
        if (!$p || $p->post_status !== 'publish') { continue; }
        $c = suds_planner_seo_canonical_post($p);
        if ($c !== '' && suds_planner_seo_url_chave($c) !== suds_planner_seo_url_chave((string) get_permalink($p))) { $ids[] = (int) $id; }
    }
    $t = suds_planner_seo_redir_tabela();
    $origens = $wpdb->get_col("SELECT origem FROM {$t} WHERE ativo = 1 AND comparacao = 'exact' AND quem = '' AND consulta = '' LIMIT 5000"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, guardado no transient abaixo
    $origens = array_flip(array_filter(array_map('strval', (array) $origens), 'strlen'));
    $nomes = [];
    foreach (array_keys($origens) as $o) {
        $b = basename($o);
        $nomes[$b] = true;
        $nomes[strtolower(rawurlencode($b))] = true;
    }
    foreach (array_chunk(array_keys($nomes), 300) as $parte) {
        $ph = implode(', ', array_fill(0, count($parte), '%s'));
        $achados = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_name IN ({$ph})", $parte)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- um %s por nome, guardado no transient abaixo
        foreach ($achados as $id) {
            if (isset($origens[suds_planner_seo_caminho_de(get_permalink((int) $id))])) { $ids[] = (int) $id; }
        }
    }
    $ids = array_values(array_unique($ids));
    set_transient('suds_planner_seo_desvia', $ids, 12 * HOUR_IN_SECONDS);
    return $ids;
}

function suds_planner_seo_limpa_sitemap() {
    delete_transient('suds_planner_seo_noindex');
    delete_transient('suds_planner_seo_indexar');
    delete_transient('suds_planner_seo_desvia');
}
function suds_planner_seo_limpa_noindex($mid, $pid, $chave) {
    if (in_array($chave, ['_suds_seo_noindex', 'rank_math_robots', '_seopress_robots_index', '_seopress_redirections_enabled',
                          '_suds_seo_canonical', 'rank_math_canonical_url', '_seopress_robots_canonical'], true)) { suds_planner_seo_limpa_sitemap(); }
}
foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $suds_planner_h) {
    add_action($suds_planner_h, 'suds_planner_seo_limpa_noindex', 10, 3);
}
unset($suds_planner_h);
add_action('save_post', function ($id, $p) {        // o endereço pode ter mudado (canonical para si mesmo, origem de redirecionamento)
    if ($p instanceof WP_Post && $p->post_status === 'publish') { delete_transient('suds_planner_seo_desvia'); }
}, 10, 2);
// publicar ou despublicar (no editor, pela REST ou pelo cron do agendado) muda as listas sem mexer no SEO do post: as do
// "Indexar" e do canonical só têm publicados (1.10.1)
add_action('transition_post_status', function ($novo, $velho) {
    if ($novo !== $velho && ($novo === 'publish' || $velho === 'publish')) { suds_planner_seo_limpa_sitemap(); }
}, 10, 2);

add_filter('wp_sitemaps_add_provider', function ($provider, $nome) {
    return (suds_planner_seo_ligado() && $nome === 'users') ? false : $provider;
}, 10, 2);
// o que o plugin antigo punha no sitemap: tipo de post (Rank Math: todos, menos os desligados; SEOPress: só os marcados,
// de fábrica post, page e product) e taxonomia (os dois: só as marcadas, de fábrica só a categoria); noindex por padrão,
// fora (1.9.2: menos os posts e termos marcados para indexar). Sem os dados dele, como o WordPress faz
function suds_planner_seo_pt_no_sitemap($tipo) {
    if (suds_planner_seo_rm('sitemap', 'pt_' . $tipo . '_sitemap') === 'off') { return false; }
    if (suds_planner_seo_pt_noindex($tipo) && empty(suds_planner_seo_indexar_ids()[$tipo])) { return false; }
    $sp = suds_planner_seo_sp('xml_sitemap', 'seopress_xml_sitemap_post_types_list');
    return !is_array($sp) || !empty($sp[$tipo]['include']);
}
function suds_planner_seo_tax_no_sitemap($tax) {
    if (suds_planner_seo_tax_noindex($tax) && empty(suds_planner_seo_termos_indexar()[$tax])) { return false; }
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
        // noindex ou redirecionado para outro endereço (1.9.2)
        $ids = array_merge($ids, $wpdb->get_col($wpdb->prepare("SELECT term_id FROM {$wpdb->termmeta} WHERE (meta_key = %s OR meta_key = %s) AND meta_value = %s", '_seopress_robots_index', '_seopress_redirections_enabled', 'yes'))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- guardado no transient abaixo
    }
    $ids = array_values(array_unique(array_merge(array_map('intval', $ids), suds_planner_seo_rm_excluidos('exclude_terms'))));
    set_transient('suds_planner_seo_termos_fora', $ids, 12 * HOUR_IN_SECONDS);
    return $ids;
}
// termos com "index" no Rank Math numa taxonomia noindex por padrão (1.9.2): entram no sitemap dela. [taxonomia => [ids]]
function suds_planner_seo_termos_indexar() {
    $ids = get_transient('suds_planner_seo_termos_indexar');
    if (is_array($ids)) { return $ids; }
    global $wpdb;
    $ids = [];
    if (suds_planner_seo_herda('rank_math')) {
        $linhas = $wpdb->get_results($wpdb->prepare("SELECT tt.term_id, tt.taxonomy FROM {$wpdb->termmeta} tm INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id WHERE tm.meta_key = %s AND tm.meta_value LIKE %s AND tm.meta_value NOT LIKE %s", 'rank_math_robots', '%' . $wpdb->esc_like('"index"') . '%', '%' . $wpdb->esc_like('"noindex"') . '%'), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- guardado no transient abaixo
        foreach ((array) $linhas as $l) {
            if (suds_planner_seo_tax_noindex((string) $l['taxonomy'])) { $ids[(string) $l['taxonomy']][] = (int) $l['term_id']; }
        }
    }
    set_transient('suds_planner_seo_termos_indexar', $ids, 12 * HOUR_IN_SECONDS);
    return $ids;
}
function suds_planner_seo_limpa_termos($mid, $tid, $chave) {
    if (in_array($chave, ['rank_math_robots', '_seopress_robots_index', '_seopress_redirections_enabled'], true)) {
        delete_transient('suds_planner_seo_termos_fora');
        delete_transient('suds_planner_seo_termos_indexar');
    }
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
add_filter('wp_sitemaps_taxonomies_query_args', function ($args, $tax = '') {
    if (!suds_planner_seo_ligado()) { return $args; }
    $fora = suds_planner_seo_termos_fora();
    if ($fora) { $args['exclude'] = array_merge(isset($args['exclude']) ? (array) $args['exclude'] : [], $fora); }
    // taxonomia noindex por padrão: só os termos marcados para indexar, menos os de fora (com include o WordPress ignora o
    // exclude, 1.10.1)
    if ($tax !== '' && suds_planner_seo_tax_noindex($tax)) {
        $args['include'] = array_values(array_diff(suds_planner_seo_termos_indexar()[$tax] ?? [], wp_parse_id_list($args['exclude'] ?? []))) ?: [0];
    }
    return $args;
}, 10, 2);
add_filter('wp_sitemaps_posts_query_args', function ($args, $tipo = '') {
    if (!suds_planner_seo_ligado()) { return $args; }
    $fora = array_merge(suds_planner_seo_noindex_ids(), suds_planner_seo_desvia_ids(), suds_planner_seo_rm_excluidos('exclude_posts'));
    if ($fora) { $args['post__not_in'] = array_merge(isset($args['post__not_in']) ? (array) $args['post__not_in'] : [], $fora); } // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- lista curta (os noindex e os que apontam para outro endereço)
    // tipo noindex por padrão: só os posts marcados para indexar, menos os de fora (com post__in o WP_Query ignora o
    // post__not_in: o "Indexar" com canonical para outro endereço voltava, 1.10.1)
    if ($tipo !== '' && suds_planner_seo_pt_noindex($tipo)) {
        $args['post__in'] = array_values(array_diff(suds_planner_seo_indexar_ids()[$tipo] ?? [], wp_parse_id_list($args['post__not_in'] ?? []))) ?: [0];
    }
    return $args;
}, 10, 2);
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
// no init, antes da troca de estado (99): as migrações usam get_permalink e url_to_postid, que no plugins_loaded ainda não
// têm o WP_Rewrite nem os tipos de post (1.10.1). A versão só muda depois de tudo; parou no meio, roda de novo
add_action('init', 'suds_planner_seo_db_atualiza', 98);
function suds_planner_seo_db_atualiza() {
    $antes = get_option('suds_planner_seo_db');
    if ($antes === SUDS_PLANNER_SEO_DB) { return; }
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
  quem varchar(12) NOT NULL DEFAULT '',
  params varchar(12) NOT NULL DEFAULT '',
  consulta varchar(255) NOT NULL DEFAULT '',
  criado datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
  PRIMARY KEY  (id),
  KEY origem (origem(191)),
  KEY ativo (ativo,comparacao)
) " . $wpdb->get_charset_collate() . ';');
    if ($antes === '1') { suds_planner_seo_redir_migra_2(); }
    if ($antes === '1' || $antes === '2') {
        suds_planner_seo_redir_migra_3();
        if (suds_planner_seo_ligado()) { suds_planner_seo_importar(); }     // as que a 1.9.1 deixava de fora (410/451, só logado)
    }
    update_option('suds_planner_seo_db', SUDS_PLANNER_SEO_DB);
    suds_planner_seo_limpa_sitemap();
    delete_transient('suds_planner_seo_redir_outros');
}

// 1.9.2: no site em subpasta (/blog) o 301 automático guardava o destino com a subpasta (/blog/novo) e a resolução
// (endereço do site + destino) ia para /blog/blog/novo. Uma vez: a subpasta sai das regras automáticas (fonte slug, que
// sempre a tinham) e das outras só quando o destino com a subpasta repetida não é um post e sem ela é (nada por adivinhação)
function suds_planner_seo_redir_migra_2() {
    $base = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
    if ($base === '') { return; }
    global $wpdb;
    $t = suds_planner_seo_redir_tabela();
    $rows = $wpdb->get_results($wpdb->prepare("SELECT id, destino, fonte FROM {$t} WHERE destino LIKE %s", $wpdb->esc_like($base . '/') . '%'), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, uma vez na atualizacao
    foreach ((array) $rows as $r) {
        $novo = substr((string) $r['destino'], strlen($base));
        if ($r['fonte'] !== 'slug' && !(url_to_postid(home_url((string) $r['destino'])) === 0 && url_to_postid(home_url($novo)) > 0)) { continue; }
        $wpdb->update($t, ['destino' => $novo], ['id' => (int) $r['id']]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
    }
}

// 1.10.1: a 1.9.1 importava tudo do SEOPress como exato (a expressão regular não batia mais, o "só deslogado" valia para
// todos, os parâmetros do PRO eram ignorados) e a 1.9.2 só importa de novo quando o plugin de origem muda. Uma vez: cada
// regra importada de um post é refeita pelo post, na mesma linha (os acessos e o "desativado à mão" ficam); a cópia certa
// que uma reimportação já tinha criado sai, com os acessos somados. Sem o post, ou com o post que não dá mais para levar,
// a regra fica como está
function suds_planner_seo_redir_migra_3() {
    global $wpdb;
    $t = suds_planner_seo_redir_tabela();
    $por_ref = [];
    foreach ((array) $wpdb->get_results("SELECT id, ref, ativo, acessos FROM {$t} WHERE fonte = 'seopress' AND ref > 0 ORDER BY id", ARRAY_A) as $r) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, uma vez na atualizacao
        $por_ref[(int) $r['ref']][] = $r;
    }
    foreach ($por_ref as $ref => $linhas) {
        $r = suds_planner_seo_sp_regra($ref);
        $l = is_array($r) ? suds_planner_seo_redir_linha($r['origem'], $r['destino'], $r['codigo'], $r['comparacao'], $r) : null;
        if (!$l) { continue; }
        // fica a desativada à mão, se houver; senão a mais antiga
        usort($linhas, function ($a, $b) { return [(int) $a['ativo'] !== 2, (int) $a['id']] <=> [(int) $b['ativo'] !== 2, (int) $b['id']]; });
        $fica = array_shift($linhas);
        $acessos = (int) $fica['acessos'];
        foreach ($linhas as $x) {
            $acessos += (int) $x['acessos'];
            $wpdb->delete($t, ['id' => (int) $x['id']]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
        }
        $wpdb->update($t, $l + ['acessos' => $acessos], ['id' => (int) $fica['id']]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
    }
}

// destinos: endereço completo (ou //host/...) como está; o resto é relativo ao endereço do site (/novo num site em /blog
// vai para /blog/novo), como desde a 1.4
function suds_planner_seo_redir_url($dest) {
    $dest = trim((string) $dest);
    if (preg_match('#^https?://#i', $dest)) { return $dest; }
    if (strpos($dest, '//') === 0) { return (string) wp_parse_url(home_url('/'), PHP_URL_SCHEME) . ':' . $dest; }
    return home_url('/' . ltrim($dest, '/'));
}
// um endereço do site como destino relativo a ele: /novo/ num site em /blog (o 301 automático; antes saía /blog/novo/)
function suds_planner_seo_relativo($url) {
    $rel = wp_make_link_relative((string) $url);
    $base = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
    if ($base !== '' && ($rel === $base || strpos($rel, $base . '/') === 0 || strpos($rel, $base . '?') === 0)) { $rel = substr($rel, strlen($base)); }
    return '/' . ltrim($rel, '/');
}
// a consulta (?a=1&b=2) em ordem, para comparar
function suds_planner_seo_consulta_chave($q) {
    parse_str(ltrim((string) $q, '?'), $a);
    ksort($a);
    return http_build_query($a);
}
// a regra vale para este pedido? quem (logado | deslogado) e parâmetros (exato: a consulta do pedido igual à da regra)
function suds_planner_seo_redir_vale($r, $consulta) {
    $quem = (string) ($r['quem'] ?? '');
    if (($quem === 'logado' && !is_user_logged_in()) || ($quem === 'deslogado' && is_user_logged_in())) { return false; }
    return (string) ($r['params'] ?? '') !== 'exato' || suds_planner_seo_consulta_chave($consulta) === suds_planner_seo_consulta_chave((string) ($r['consulta'] ?? ''));
}
// a origem como fica gravada: exato sem barras nas pontas (como o caminho do pedido); começa/contém/termina só sem a barra
// do começo, para "blog-antigo/" não passar a pegar "blog-antigos"; expressão regular como veio
function suds_planner_seo_redir_origem($origem, $comparacao) {
    if ($comparacao === 'regex') { return trim((string) $origem); }
    if ($comparacao === 'exact') { return trim(rawurldecode((string) $origem), '/'); }
    return ltrim(rawurldecode((string) $origem), '/');
}
// a origem da regra bate no caminho do pedido (sem barras nas pontas)? Devolve o texto em que bateu (na expressão regular,
// o caminho com ou sem a barra do começo) ou null
function suds_planner_seo_redir_bate($r, $p) {
    $o = (string) $r['origem'];
    switch ($r['comparacao']) {
        case 'exact': return strtolower($o) === strtolower($p) ? $p : null;
        case 'contains': return stripos($p, $o) !== false ? $p : null;
        case 'start': return stripos($p, $o) === 0 ? $p : null;
        case 'end': return $o !== '' && strtolower(substr($p, -strlen($o))) === strtolower($o) ? $p : null;
        case 'regex':
            // o SEOPress confere o caminho com a barra do começo (^/antigo/), o Rank Math sem ela (^antigo/): primeiro o
            // jeito do plugin de onde a regra veio, depois o outro
            $re = '~' . str_replace('~', '\~', $o) . '~i';
            foreach (($r['fonte'] ?? '') === 'seopress' ? ['/' . $p, $p] : [$p, '/' . $p] as $x) {
                if (@preg_match($re, $x) === 1) { return $x; } // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- expressao cadastrada pode ser invalida
            }
    }
    return null;
}

/**
 * Grava um redirecionamento (ou devolve o id do igual que já existe). origem: caminho sem barras nas pontas (exact,
 * contains, start, end) ou expressão regular (regex, conferida no caminho sem e com a barra do começo); destino: caminho
 * relativo ao site ou endereço completo. extra (1.9.2): quem ('' | logado | deslogado), params ('' = ignora a consulta |
 * exato = só com a consulta da regra | passa = leva a consulta ao destino) e consulta (a da regra exata).
 */
function suds_planner_seo_redir_salvar($origem, $destino, $codigo = 301, $comparacao = 'exact', $fonte = 'manual', $ref = 0, $extra = []) {
    global $wpdb;
    $l = suds_planner_seo_redir_linha($origem, $destino, $codigo, $comparacao, $extra);
    if (!$l) { return 0; }
    $t = suds_planner_seo_redir_tabela();
    // o desativado à mão (ativo 2, 1.10) da mesma fonte conta como o mesmo: importar de novo não o põe de volta no ar
    $ja = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t} WHERE origem = %s AND comparacao = %s AND quem = %s AND consulta = %s AND (ativo = 1 OR (ativo = 2 AND fonte = %s)) ORDER BY ativo LIMIT 1", $l['origem'], $l['comparacao'], $l['quem'], $l['consulta'], substr((string) $fonte, 0, 20))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin ($wpdb->prefix + nome fixo)
    delete_transient('suds_planner_seo_redir_outros');
    delete_transient('suds_planner_seo_desvia');
    if ($ja) {
        $wpdb->update($t, ['destino' => $l['destino'], 'codigo' => $l['codigo'], 'params' => $l['params']], ['id' => (int) $ja]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
        return (int) $ja;
    }
    $wpdb->insert($t, $l + ['fonte' => substr((string) $fonte, 0, 20), 'ref' => (int) $ref, 'criado' => current_time('mysql', true)]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
    return (int) $wpdb->insert_id;
}
// a regra como fica gravada: origem e consulta normalizadas, comparação, código, quem e parâmetros válidos; null = não dá
// para gravar (origem vazia ou com mais de 255 caracteres, ou sem destino num 3xx)
function suds_planner_seo_redir_linha($origem, $destino, $codigo = 301, $comparacao = 'exact', $extra = []) {
    $quem = in_array($extra['quem'] ?? '', ['logado', 'deslogado'], true) ? $extra['quem'] : '';
    $params = in_array($extra['params'] ?? '', ['exato', 'passa'], true) ? $extra['params'] : '';
    $consulta = $params === 'exato' ? substr(suds_planner_seo_consulta_chave($extra['consulta'] ?? ''), 0, 255) : '';
    $comparacao = in_array($comparacao, ['exact', 'contains', 'start', 'end', 'regex'], true) ? $comparacao : 'exact';
    $origem = suds_planner_seo_redir_origem($origem, $comparacao);
    $codigo = in_array((int) $codigo, [301, 302, 307, 308, 410, 451], true) ? (int) $codigo : 301;
    $destino = trim((string) $destino);
    if ($origem === '' || mb_strlen($origem) > 255 || ($destino === '' && $codigo < 400)) { return null; }
    return ['origem' => $origem, 'comparacao' => $comparacao, 'destino' => $destino, 'codigo' => $codigo, 'quem' => $quem, 'params' => $params, 'consulta' => $consulta];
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
    // SEOPress: redirecionamento ligado num post (o endereço dele vai para outro) e os do SEOPress PRO (tipo seopress_404),
    // com o modo (expressão regular), quem vê (logado, deslogado), os parâmetros (exatos, ignorados, levados ao destino) e o
    // 410/451 sem destino (1.9.2). O que não dá para levar fica na lista de avisos da tela, nunca some calado
    $avisos = [];
    $ids = !suds_planner_seo_herda('seopress') ? [] : $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", '_seopress_redirections_enabled', 'yes')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- importacao unica
    foreach ((array) $ids as $id) {
        $r = suds_planner_seo_sp_regra((int) $id);
        if (is_string($r)) { $avisos[] = $r; continue; }
        if (!$r) { continue; }
        if (suds_planner_seo_redir_salvar($r['origem'], $r['destino'], $r['codigo'], $r['comparacao'], 'seopress', (int) $id, $r)) {
            $n++;
        } else {
            $avisos[] = $r['nome'] . ': origem vazia ou longa demais';
        }
    }
    // e o da categoria, tag ou termo (o endereço do termo vai para outro), que a 1.9.1 deixava de fora
    $termos = !suds_planner_seo_herda('seopress') ? [] : $wpdb->get_col($wpdb->prepare("SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key = %s AND meta_value = %s", '_seopress_redirections_enabled', 'yes')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- importacao unica
    foreach ((array) $termos as $tid) {
        $termo = get_term((int) $tid);
        $link = $termo && !is_wp_error($termo) ? get_term_link($termo) : '';
        if (!is_string($link) || $link === '') { continue; }
        $m = function ($k) use ($tid) { return trim((string) get_term_meta((int) $tid, '_seopress_redirections_' . $k, true)); };
        $origem = suds_planner_seo_caminho_de($link);
        $quem = ['only_logged_in' => 'logado', 'only_not_logged_in' => 'deslogado'][$m('logged_status')] ?? '';
        if ($m('value') === '') { $avisos[] = '/' . $origem . ': sem destino'; continue; }
        if (suds_planner_seo_redir_salvar($origem, $m('value'), (int) $m('type') ?: 301, 'exact', 'seopress', 0, ['quem' => $quem])) { $n++; }
    }
    update_option('suds_planner_seo_import_avisos', array_slice($avisos, 0, 50), false);
    return $n;
}

// a regra de um post com o redirecionamento do SEOPress ligado (o endereço do post vai para outro, ou um do PRO, tipo
// seopress_404) como a importação a leva desde a 1.9.2: o texto do aviso quando não dá para levar, null sem o post ou com
// o redirecionamento desligado lá. origem e consulta saem como estão no SEOPress (o redir_salvar normaliza)
function suds_planner_seo_sp_regra($id) {
    $p = get_post((int) $id);
    $m = function ($k) use ($id) { return trim((string) get_post_meta((int) $id, '_seopress_redirections_' . $k, true)); };
    if (!$p || $m('enabled') !== 'yes') { return null; }
    $dest = $m('value');
    $cod = (int) $m('type') ?: 301;
    $quem = ['only_logged_in' => 'logado', 'only_not_logged_in' => 'deslogado'][$m('logged_status')] ?? '';
    $pro = $p->post_type === 'seopress_404';
    // parâmetros: só os do PRO (vazio = exatos, como nele); o do post (SEOPress grátis) redireciona com qualquer consulta
    $params = !$pro ? '' : (['without_param' => '', 'with_ignored_param' => 'passa'][$m('param')] ?? 'exato');
    $de = $pro ? trim((string) $p->post_title) : (string) get_permalink($p);
    $regex = $pro && $m('enabled_regex') === 'yes';
    $consulta = '';
    if ($regex) {
        $origem = $de;
    } else {
        $consulta = (string) wp_parse_url($de, PHP_URL_QUERY);
        $origem = preg_match('#^https?://#i', $de) ? suds_planner_seo_caminho_de($de) : trim(rawurldecode((string) strtok($de, '?')), '/');
    }
    $nome = ($regex ? 'regex ' : '/') . $origem;
    if (!in_array($cod, [301, 302, 307, 308, 410, 451], true)) { return $nome . ': código ' . $cod . ' não suportado'; }
    if ($dest === '' && $cod < 400) { return $nome . ': sem destino'; }
    if ($regex && @preg_match('~' . str_replace('~', '\~', $origem) . '~i', '') === false) { return $nome . ': expressão inválida'; } // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- so testa a expressao
    return ['nome' => $nome, 'origem' => $origem, 'destino' => $dest, 'codigo' => $cod, 'comparacao' => $regex ? 'regex' : 'exact',
            'quem' => $quem, 'params' => $params, 'consulta' => $consulta];
}

// a regra do caminho (sem barras nas pontas) e da consulta do pedido; alvo = o texto em que a expressão regular bateu (o
// caminho, com ou sem a barra do começo)
function suds_planner_seo_redir_achar($p, $consulta = '') {
    global $wpdb;
    $t = suds_planner_seo_redir_tabela();
    $exatas = $wpdb->get_results($wpdb->prepare("SELECT id, origem, comparacao, destino, codigo, quem, params, consulta FROM {$t} WHERE ativo = 1 AND comparacao = 'exact' AND origem = %s ORDER BY id DESC LIMIT 20", $p), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, consulta pelo indice a cada pedido
    foreach ((array) $exatas as $r) {
        if (suds_planner_seo_redir_vale($r, $consulta)) { return $r + ['alvo' => $p]; }
    }
    $outros = get_transient('suds_planner_seo_redir_outros');
    if (!is_array($outros)) {
        $outros = (array) $wpdb->get_results("SELECT id, origem, comparacao, destino, codigo, fonte, quem, params, consulta FROM {$t} WHERE ativo = 1 AND comparacao <> 'exact' ORDER BY id DESC LIMIT 500", ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, guardado no transient
        set_transient('suds_planner_seo_redir_outros', $outros, DAY_IN_SECONDS);
    }
    foreach ($outros as $r) {
        if (!suds_planner_seo_redir_vale($r, $consulta)) { continue; }
        $alvo = suds_planner_seo_redir_bate($r, $p);
        if ($alvo !== null) { return $r + ['alvo' => $alvo]; }
    }
    return null;
}

add_action('template_redirect', function () {
    if (!suds_planner_seo_ligado()) { return; }
    $pedido = suds_planner_seo_pedido();
    $p = suds_planner_seo_caminho_de($pedido);
    if ($p === '') { return; }
    $consulta = (string) wp_parse_url($pedido, PHP_URL_QUERY);
    $r = suds_planner_seo_redir_achar($p, $consulta);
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
        // os grupos da expressão ($1 ou \1) entram no destino
        if (@preg_match('~' . str_replace('~', '\~', (string) $r['origem']) . '~i', (string) $r['alvo'], $m, PREG_OFFSET_CAPTURE) === 1) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- expressao cadastrada pode ser invalida
            $dest = preg_replace_callback('/\$(\d+)|\\\\(\d+)/', function ($g) use ($m) {
                $i = (int) ($g[1] !== '' ? $g[1] : $g[2]);
                return isset($m[$i]) && $m[$i][1] >= 0 ? $m[$i][0] : '';
            }, $dest);
        }
    }
    $dest = suds_planner_seo_redir_url($dest);
    if ($r['params'] === 'passa' && $consulta !== '') { $dest .= (strpos($dest, '?') === false ? '?' : '&') . $consulta; }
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
    $novo_rel = suds_planner_seo_relativo($novo_url);      // relativo ao site (1.9.2): no site em /blog, /novo e não /blog/novo
    $wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE comparacao = 'exact' AND origem = %s AND quem = '' AND consulta = ''", $novo)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
    $wpdb->query($wpdb->prepare("UPDATE {$t} SET destino = %s WHERE destino IN (%s, %s, %s)", $novo_rel, suds_planner_seo_relativo($velho_url), wp_make_link_relative($velho_url), $velho_url)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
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

// troca de quem herdar: redirecionamentos importados do outro plugin saem do ar (sem apagar; voltam se ele voltar a valer;
// o desativado à mão, ativo 2, fica como está) e a lista de noindex do sitemap é refeita
function suds_planner_seo_redir_por_origem() {
    global $wpdb;
    $t = suds_planner_seo_redir_tabela();
    foreach (['rank_math', 'seopress'] as $p) {
        $wpdb->query($wpdb->prepare("UPDATE {$t} SET ativo = %d WHERE fonte = %s AND ativo <> 2", suds_planner_seo_herda($p) ? 1 : 0, $p)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin ($wpdb->prefix + nome fixo), so na troca de estado
    }
    delete_transient('suds_planner_seo_redir_outros');
    suds_planner_seo_limpa_sitemap();
    delete_transient('suds_planner_seo_termos_fora');
    delete_transient('suds_planner_seo_termos_indexar');
    delete_transient('suds_planner_seo_sp_esquemas');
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
// texto com variáveis (%title%, %%sitename%%...): sem HTML e sem quebras, mas com os % intactos (1.9.2). O
// sanitize_text_field tira "%ca" de %category% e "%da" de %date% como se fossem bytes codificados. Variável desconhecida
// fica gravada como veio e some na hora de montar o título (suds_planner_seo_vars)
function suds_planner_seo_limpa_modelo($v, $linhas = false) {
    $v = wp_strip_all_tags(wp_pre_kses_less_than(wp_check_invalid_utf8((string) $v)), !$linhas);
    return trim(preg_replace($linhas ? '/[^\S\n]+/u' : '/\s+/u', ' ', $v));
}
// canonical: só http ou https, com os %xx do endereço (o sanitize_text_field transformava /a%C3%A7%C3%A3o/ em /ao/)
function suds_planner_seo_limpa_url($v) {
    $v = trim((string) $v);
    return preg_match('#^https?://[^\s<>"]+$#i', $v) ? esc_url_raw($v, ['http', 'https']) : '';
}

function suds_planner_seo_salvar_post($id) {
    if (!isset($_POST['suds_seo_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['suds_seo_nonce'])), 'suds_seo_salvar')) { return; }
    if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($id) || !current_user_can('edit_post', $id)) { return; }
    $campos = [
        'title'     => isset($_POST['suds_seo_title']) ? suds_planner_seo_limpa_modelo(wp_unslash($_POST['suds_seo_title'])) : null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- limpo pelo suds_planner_seo_limpa_modelo (sem HTML, com as variaveis %)
        'desc'      => isset($_POST['suds_seo_desc']) ? suds_planner_seo_limpa_modelo(wp_unslash($_POST['suds_seo_desc'])) : null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- limpo pelo suds_planner_seo_limpa_modelo (sem HTML, com as variaveis %)
        'kw'        => isset($_POST['suds_seo_kw']) ? sanitize_text_field(wp_unslash($_POST['suds_seo_kw'])) : null,
        'canonical' => isset($_POST['suds_seo_canonical']) ? suds_planner_seo_limpa_url(wp_unslash($_POST['suds_seo_canonical'])) : null, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- limpo pelo suds_planner_seo_limpa_url (http/https, esc_url_raw)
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
        'unidades_base' => ['texto', 'Endereço das unidades do Rank Math', 'Só para as unidades criadas no Rank Math PRO: a parte do endereço antes do nome da unidade (unidades em /unidades/moema/). Cada unidade se edita na própria página, na caixa "Unidade".'],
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
            case 'textarea': $v = suds_planner_seo_limpa_modelo($v, true); break;
            case 'select': $v = isset($c[3][$v]) || preg_match('/^[A-Za-z]+$/', $v) ? $v : ''; break;
            case 'linhas':
                $ok = [];
                foreach (preg_split('/\R/', $v) as $u) {
                    $u = esc_url_raw(trim($u));
                    if ($u !== '') { $ok[] = $u; }
                }
                $v = implode("\n", $ok);
                break;
            default: $v = suds_planner_seo_limpa_modelo($v);       // os modelos têm variáveis com %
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
    suds_planner_seo_schema_tipos_html();
}

// schema por tipo de post (1.7), guardado em suds_planner_seo_schema: [tipo de post => [schema, nome, imagens...]]
function suds_planner_seo_sanitizar_schema($in) {
    $in = is_array($in) ? $in : [];
    $out = [];
    foreach (suds_planner_seo_tipos() as $t) {
        $c = isset($in[$t]) && is_array($in[$t]) ? $in[$t] : [];
        $l = [];
        foreach (suds_planner_seo_tipo_campos() as $k => $f) {
            $v = isset($c[$k]) && is_scalar($c[$k]) ? trim((string) $c[$k]) : '';
            switch ($f[0]) {
                case 'schema': $v = isset(suds_planner_seo_schemas()[$v]) ? $v : ''; break;
                case 'tax': $v = isset(suds_planner_seo_taxonomias($t)[$v]) ? $v : ''; break;
                case 'subtipo': $v = preg_match('/^[A-Z][A-Za-z]+$/', $v) ? $v : ''; break;
                case 'check': $v = $v ? '1' : ''; break;
                case 'campo': $v = preg_replace('/[^A-Za-z0-9_-]/', '', $v); break;
                case 'campos': $v = implode(', ', array_filter(preg_replace('/[^A-Za-z0-9_*-]/', '', preg_split('/[\s,;]+/', $v)), 'strlen')); break;
                // o sanitize_text_field tiraria os %xx das variáveis (%category%, %date%...)
                case 'nome': $v = suds_planner_seo_limpa_modelo($v); break;
                default: $v = sanitize_text_field($v);
            }
            if ($v !== '') { $l[$k] = $v; }
        }
        if ($l) { $out[$t] = $l; }
    }
    return $out;
}
// schema novo: a página guardada no cache ainda tem o velho
function suds_planner_seo_schema_mudou() {
    if (function_exists('suds_planner_webp_limpa_cache')) { suds_planner_webp_limpa_cache(); }
}
add_action('add_option_suds_planner_seo_schema', 'suds_planner_seo_schema_mudou');
add_action('update_option_suds_planner_seo_schema', 'suds_planner_seo_schema_mudou');

// um campo da tela do schema de um tipo (texto, nome de campo, taxonomia ou caixa de marcar)
function suds_planner_seo_schema_campo_html($t, $k, $f, $exemplo) {
    $id = 'suds_seo_schema_' . $t . '_' . $k;
    $nome = 'suds_planner_seo_schema[' . $t . '][' . $k . ']';
    $v = suds_planner_seo_tcfg($t, $k);
    echo '<p>';
    if ($f[0] === 'check') {
        printf('<label><input type="checkbox" id="%1$s" name="%2$s" value="1" %3$s> %4$s</label>', esc_attr($id), esc_attr($nome), checked($v, '1', false), esc_html($f[2]));
    } elseif ($f[0] === 'subtipo' && defined('SUDS_PLANNER_UNIDADE_TIPOS')) {      // os tipos de negócio das unidades
        $ops = SUDS_PLANNER_UNIDADE_TIPOS;
        if ($v !== '' && !isset($ops[$v])) { $ops[$v] = $v; }
        printf('<label for="%1$s">%2$s</label><br><select id="%1$s" name="%3$s">', esc_attr($id), esc_html($f[2]), esc_attr($nome));
        foreach ($ops as $ok => $ol) { printf('<option value="%s" %s>%s</option>', esc_attr($ok === 'LocalBusiness' ? '' : $ok), selected($v === '' ? 'LocalBusiness' : $v, $ok, false), esc_html($ol . ' (' . $ok . ')')); }
        echo '</select>';
    } elseif ($f[0] === 'tax') {
        printf('<label for="%1$s">%2$s</label><br><select id="%1$s" name="%3$s"><option value="">Nenhuma</option>', esc_attr($id), esc_html($f[2]), esc_attr($nome));
        foreach (suds_planner_seo_taxonomias($t) as $tk => $tl) { printf('<option value="%s" %s>%s</option>', esc_attr($tk), selected($v, $tk, false), esc_html($tl)); }
        echo '</select>';
    } else {
        printf('<label for="%1$s">%2$s</label><br><input type="text" id="%1$s" name="%3$s" class="regular-text" value="%4$s" placeholder="%5$s">',
               esc_attr($id), esc_html($f[2]), esc_attr($nome), esc_attr($v), esc_attr($exemplo !== '' ? $exemplo : $f[3]));
    }
    if ($f[4] !== '') { echo '<br><span class="description">' . esc_html($f[4]) . '</span>'; }
    echo '</p>';
}

function suds_planner_seo_schema_tipos_html() {
    $nomes = suds_planner_seo_schemas();
    $empresa = suds_planner_seo_um(suds_planner_seo_get('org_nome'), get_bloginfo('name'));
    $grupos = ['' => 'Produto, serviço ou negócio local: de onde vêm os dados', 'produto' => 'Só do produto', 'local' => 'Só do negócio local'];
    ?>
    <h2>Schema por tipo de post</h2>
    <p>Toda página já sai com a empresa, a página (WebPage) e a trilha (BreadcrumbList); aqui, o que mais entra em cada tipo de post.
      Automático usa o que o plugin antigo dava ao tipo; sem ele, post sai como post de blog e o resto só como página.
      Nos campos, use o nome do campo do ACF (ou do campo personalizado); vários, separados por vírgula.</p>
    <table class="form-table" role="presentation">
    <?php
    foreach (suds_planner_seo_tipos() as $t) {
        $obj = get_post_type_object($t);
        $id = 'suds_seo_schema_' . $t;
        $v = suds_planner_seo_tcfg($t, 'schema');
        $h = suds_planner_seo_schema_herdado($t);
        $auto = $h['tipo'] !== '' ? $nomes[$h['tipo']] . ', herdado do ' . $h['de'] : $nomes[$t === 'post' ? 'BlogPosting' : 'nenhum'];
        $em_uso = suds_planner_seo_schema_do_tipo($t);
        echo '<tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($obj ? $obj->labels->name : $t) . '</label> <code>' . esc_html($t) . '</code></th><td>';
        printf('<select id="%1$s" name="%2$s"><option value="" %3$s>%4$s</option>', esc_attr($id), esc_attr('suds_planner_seo_schema[' . $t . '][schema]'), selected($v, '', false),
               esc_html('Automático (hoje: ' . $auto . ')'));
        foreach ($nomes as $ok => $ol) { printf('<option value="%s" %s>%s</option>', esc_attr($ok), selected($v, $ok, false), esc_html($ol)); }
        echo '</select>';
        if ($t === 'product' && class_exists('WooCommerce')) { echo '<p class="description">O produto da loja sai com o schema do WooCommerce.</p>'; }
        suds_planner_seo_schema_campo_html($t, 'lista', suds_planner_seo_tipo_campos()['lista'], '');
        foreach ($grupos as $gk => $gl) {
            $aberto = $gk === '' ? in_array($em_uso, ['Product', 'Service', 'LocalBusiness'], true) : $em_uso === ($gk === 'produto' ? 'Product' : 'LocalBusiness');
            echo '<details' . ($aberto ? ' open' : '') . '><summary>' . esc_html($gl) . '</summary>';
            foreach (suds_planner_seo_tipo_campos() as $k => $f) {
                if ($f[1] !== $gk || in_array($k, ['schema', 'lista'], true)) { continue; }
                suds_planner_seo_schema_campo_html($t, $k, $f, $k === 'marca' ? $empresa : '');
            }
            if ($gk === 'produto' && ($taxs = suds_planner_seo_taxonomias($t))) {
                echo '<p class="description">' . esc_html('Propriedades do produto (additionalProperty), uma por taxonomia, menos a da categoria: ' . implode(', ', $taxs) . '.') . '</p>';
            }
            if ($gk === '' && function_exists('acf_get_field_groups') && function_exists('acf_get_fields')) {
                $campos = [];
                foreach ((array) acf_get_field_groups(['post_type' => $t]) as $grupo) {
                    foreach ((array) acf_get_fields($grupo) as $c) {
                        if (is_array($c) && !empty($c['name'])) { $campos[] = $c['name'] . ' (' . ($c['type'] ?? '') . ')'; }
                    }
                }
                if ($campos) { echo '<p class="description">' . esc_html('Campos do ACF neste tipo: ' . implode(', ', $campos) . '.') . '</p>'; }
            }
            echo '</details>';
        }
        echo '</td></tr>';
    }
    echo '</table>';
}

// ---------- redirecionamentos na tela (1.10): a lista de todos, e os feitos à mão cadastrados, editados, desativados e
// excluídos aqui. ativo: 1 no ar, 0 fora (importado do plugin que não é o herdado), 2 desativado à mão ----------
function suds_planner_seo_redir_codigos() {
    return [301 => '301: mudou de endereço para sempre', 302 => '302: temporário', 307 => '307: temporário, mantém o método',
            308 => '308: para sempre, mantém o método', 410 => '410: removido (sem Para)', 451 => '451: indisponível por motivo legal (sem Para)'];
}
function suds_planner_seo_redir_comparacoes() {
    return ['exact' => 'Exato', 'start' => 'Começa com', 'contains' => 'Contém', 'end' => 'Termina com', 'regex' => 'Expressão regular'];
}
function suds_planner_seo_redir_fontes() {
    return ['manual' => 'à mão', 'slug' => 'automático (o endereço do post mudou)', 'rank_math' => 'Rank Math', 'seopress' => 'SEOPress'];
}
// o host para comparar: sem maiúsculas e sem o www. (www.site e site são o mesmo site)
function suds_planner_seo_redir_host($url) {
    return (string) preg_replace('/^www\./', '', strtolower((string) wp_parse_url((string) $url, PHP_URL_HOST)));
}
// o De como fica no formulário e nas mensagens
function suds_planner_seo_redir_de($r) {
    if ($r['comparacao'] === 'regex') { return (string) $r['origem']; }
    return '/' . $r['origem'] . ((string) ($r['consulta'] ?? '') !== '' ? '?' . $r['consulta'] : '');
}
// lista nova: o cache das regras, os posts que saem do sitemap por redirecionar e as páginas guardadas pelo cache do site
// (sem isso, a página publicada que ficou no cache seguiria aparecendo no lugar do redirecionamento)
function suds_planner_seo_redir_mudou() {
    delete_transient('suds_planner_seo_redir_outros');
    delete_transient('suds_planner_seo_desvia');
    if (function_exists('suds_planner_webp_limpa_cache')) { suds_planner_webp_limpa_cache(); }
}

/**
 * Confere o redirecionamento do formulário. De: caminho ou endereço deste site (no exato, com ?parâmetros, só vale com
 * eles) ou a expressão regular; Para: caminho deste site ou endereço completo (outro domínio também), vazio no 410 e no
 * 451. $id: o que está sendo editado (fica fora das conferências de repetido e de cadeia).
 * Devolve ['erro' => texto] ou ['linha' => colunas da tabela, 'avisos' => textos].
 */
function suds_planner_seo_redir_confere($de, $para, $codigo, $comparacao, $id = 0) {
    global $wpdb;
    $comparacao = isset(suds_planner_seo_redir_comparacoes()[$comparacao]) ? (string) $comparacao : 'exact';
    $codigo = isset(suds_planner_seo_redir_codigos()[(int) $codigo]) ? (int) $codigo : 301;
    $de = trim((string) $de);
    $para = trim((string) $para);
    $site = suds_planner_seo_redir_host(home_url('/'));
    $consulta = '';
    $avisos = [];
    if ($de === '') { return ['erro' => 'Preencha o De: o endereço que vai redirecionar.']; }
    if ($comparacao === 'regex') {
        $origem = $de;
        if (@preg_match('~' . str_replace('~', '\~', $origem) . '~i', '') === false) { return ['erro' => 'De: a expressão regular não é válida.']; } // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- so testa a expressao
    } else {
        // o endereço deste site sem o https:// (site.com.br/pagina) também vale
        if (!preg_match('#^(https?:)?//#i', $de) && preg_match('#^(www\.)?' . preg_quote($site, '#') . '(:\d+)?([/?\#]|$)#i', $de)) { $de = 'http://' . $de; }
        $u = wp_parse_url($de);
        if (!is_array($u) || (isset($u['scheme']) && !in_array(strtolower($u['scheme']), ['http', 'https'], true))) {
            return ['erro' => 'De: use o caminho (/pagina-antiga/) ou o endereço de uma página deste site.'];
        }
        if (isset($u['host']) && suds_planner_seo_redir_host($de) !== $site) {
            return ['erro' => 'De: só endereços deste site (' . $site . ') podem redirecionar daqui. Use o caminho, como /pagina-antiga/.'];
        }
        $caminho = (string) ($u['path'] ?? '');
        $base = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');     // site em subpasta (/blog)
        if ($base !== '' && isset($u['host']) && ($caminho === $base || strpos($caminho, $base . '/') === 0)) { $caminho = substr($caminho, strlen($base)); }
        $origem = suds_planner_seo_redir_origem($caminho, $comparacao);
        $consulta = (string) ($u['query'] ?? '');
        if ($consulta !== '' && $comparacao !== 'exact') { return ['erro' => 'De: ?parâmetros só valem na comparação Exato (as outras conferem só o caminho).']; }
        if ($origem === '') {
            return ['erro' => $comparacao === 'exact' ? 'De: a página inicial não redireciona daqui. Use o caminho de uma página.' : 'De: escreva o pedaço do caminho que vai ser comparado.'];
        }
    }
    if (mb_strlen($origem) > 255) { return ['erro' => 'De: longo demais (até 255 caracteres).']; }
    $consulta = suds_planner_seo_consulta_chave($consulta);
    if (strlen($consulta) > 255) { return ['erro' => 'De: ?parâmetros longos demais.']; }

    $destino = '';
    if ($codigo < 400) {
        if ($para === '') { return ['erro' => 'Preencha o Para (/ é a página inicial). Só o 410 e o 451 ficam sem Para.']; }
        if (preg_match('#^(https?:)?//#i', $para)) {
            $destino = esc_url_raw($para, ['http', 'https']);
            if ($destino === '' || !wp_parse_url($destino, PHP_URL_HOST)) { return ['erro' => 'Para: o endereço não é válido.']; }
            // deste site, fica o caminho: segue valendo se o endereço do site mudar (de http para https, de domínio)
            if (suds_planner_seo_redir_host($destino) === $site) { $destino = suds_planner_seo_relativo($destino); }
        } elseif (preg_match('#^[a-z][a-z0-9+.-]*:#i', $para)) {
            return ['erro' => 'Para: use um caminho deste site ou um endereço com https://.'];
        } elseif ($para[0] !== '/' && preg_match('#^(?![^/?]*\.(html?|php|aspx?|jsp|pdf)([/?]|$))[a-z0-9-]+(\.[a-z0-9-]+)*\.[a-z]{2,}([/?]|$)#i', $para)) {
            return ['erro' => 'Para: para outro site, comece com https:// (https://' . $para . ').'];
        } else {
            $destino = esc_url_raw('/' . ltrim($para, '/'));
        }
        if ($destino === '' || mb_strlen($destino) > 2000) { return ['erro' => 'Para: o endereço não é válido.']; }
    }

    // laço: o Para (deste site) cai de novo neste De, direto ou pela cadeia dos outros redirecionamentos (até 10 saltos); os
    // grupos da expressão regular ($1) viram um pedaço qualquer na conferência (vazios, /velho/$1 escaparia de ^velho/)
    $regra = ['origem' => $origem, 'comparacao' => $comparacao, 'fonte' => 'manual'];
    $volta = function ($caminho, $q) use ($regra, $origem, $comparacao, $consulta) {
        if ($comparacao === 'exact') { return strtolower($caminho) === strtolower($origem) && ($consulta === '' || $q === $consulta); }
        return suds_planner_seo_redir_bate($regra, $caminho) !== null;
    };
    $sem_grupos = function ($d) { return (string) preg_replace('/\$\d+|\\\\\d+/', 'x', (string) $d); };
    $alvo = $destino !== '' ? suds_planner_seo_redir_url($sem_grupos($destino)) : '';
    $exato = $sem_grupos($destino) === $destino;           // sem grupos: o endereço final é conhecido
    $saltos = [];
    $vistos = [];
    while ($alvo !== '' && suds_planner_seo_redir_host($alvo) === $site) {
        $dp = suds_planner_seo_caminho_de($alvo);
        $dq = suds_planner_seo_consulta_chave((string) wp_parse_url($alvo, PHP_URL_QUERY));
        if ($volta($dp, $dq)) {
            return ['erro' => $saltos ? 'Laço: o Para volta para o De passando por ' . implode('; ', $saltos) . '.' : 'Laço: o Para cai de novo neste mesmo redirecionamento. Escolha um destino fora do De.'];
        }
        if (isset($vistos[$dp . '?' . $dq]) || count($saltos) >= 10) {
            return ['erro' => 'Laço: o Para cai num laço entre outros redirecionamentos (' . implode('; ', $saltos) . '). Corrija aqueles antes.'];
        }
        $vistos[$dp . '?' . $dq] = true;
        $outro = suds_planner_seo_redir_achar($dp, $dq);
        if (!$outro || (int) $outro['id'] === (int) $id) {
            // fim da cadeia: o endereço é uma página do site (ou devia ser)
            if ($dp !== '' && strpos($dp, 'wp-content/') !== 0 && $exato) {
                $pid = url_to_postid($alvo);
                if (!$pid || get_post_status($pid) !== 'publish') {
                    $avisos[] = 'Não achei um post ou página publicada em ' . ($saltos ? 'que o Para termina (/' . $dp . ')' : 'no Para') . '. Se for uma categoria, uma tag ou outra lista do site, tudo bem; se não, confira o endereço: quem for redirecionado pode cair numa página de erro 404.';
                }
            }
            break;
        }
        $saltos[] = suds_planner_seo_redir_de($outro) . ' → ' . ($outro['destino'] !== '' ? $outro['destino'] : $outro['codigo']);
        if ((int) $outro['codigo'] >= 400) {
            $avisos[] = sprintf('O Para termina num %d (%s): quem for redirecionado vai ver a página de removido.', (int) $outro['codigo'], suds_planner_seo_redir_de($outro));
            $saltos = [];
            break;
        }
        $exato = $exato && $sem_grupos($outro['destino']) === $outro['destino'];
        $alvo = suds_planner_seo_redir_url($sem_grupos($outro['destino']));
    }
    if ($saltos) {
        $avisos[] = sprintf('O Para também redireciona (%s): são %d saltos. Melhor pôr o destino final direto no Para.', implode('; ', $saltos), count($saltos) + 1);
    }

    $t = suds_planner_seo_redir_tabela();
    $igual = $wpdb->get_row($wpdb->prepare("SELECT id, fonte, destino FROM {$t} WHERE origem = %s AND comparacao = %s AND quem = '' AND consulta = %s AND ativo = 1 AND id <> %d LIMIT 1", $origem, $comparacao, $consulta, (int) $id), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, tela do admin
    if ($igual) {
        return ['erro' => sprintf('Já existe um redirecionamento com esse De (%s, para %s). Mude aquele na lista ou desative-o antes.',
            suds_planner_seo_redir_fontes()[$igual['fonte']] ?? $igual['fonte'], $igual['destino'] !== '' ? $igual['destino'] : 'sem destino')];
    }

    // o De é o endereço de uma página publicada: o redirecionamento roda antes dela e passa por cima
    if ($consulta === '' && in_array($comparacao, ['exact', 'start'], true)) {
        $c = trim($origem, '/');
        $pid = url_to_postid(home_url('/' . $c . '/'));
        if ($pid && get_post_status($pid) === 'publish' && strtolower(suds_planner_seo_caminho_de(get_permalink($pid))) === strtolower($c)) {
            $avisos[] = sprintf('/%s/ é o endereço de "%s", publicada: o redirecionamento passa por cima dela%s, e quem abrir vai para o Para. Se ela não deve mais aparecer, passe-a para rascunho.',
                $c, get_the_title($pid), $comparacao === 'start' ? ' (e de tudo o que começa com esse caminho)' : '');
        }
    }
    return ['linha' => ['origem' => $origem, 'comparacao' => $comparacao, 'destino' => $destino, 'codigo' => $codigo,
                        'params' => $consulta !== '' ? 'exato' : '', 'consulta' => $consulta], 'avisos' => $avisos];
}

/**
 * Cadastra, edita, desativa, ativa ou exclui um redirecionamento ($d: op, id, de, para, codigo, comparacao). Só os feitos à
 * mão se editam; os automáticos também se excluem; os importados só se desativam (excluídos, voltariam na próxima
 * importação). Devolve ['ok' => texto, 'avisos' => textos] ou ['erro' => texto].
 */
function suds_planner_seo_redir_acao($d) {
    global $wpdb;
    $t = suds_planner_seo_redir_tabela();
    $op = (string) ($d['op'] ?? '');
    $id = (int) ($d['id'] ?? 0);
    $r = $id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t} WHERE id = %d", $id), ARRAY_A) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, tela do admin
    if ($id && !$r) { return ['erro' => 'Esse redirecionamento não existe mais.']; }
    if ($op === 'salvar') {
        if ($r && $r['fonte'] !== 'manual') { return ['erro' => 'Só os redirecionamentos feitos à mão se editam.']; }
        $c = suds_planner_seo_redir_confere($d['de'] ?? '', $d['para'] ?? '', $d['codigo'] ?? 301, $d['comparacao'] ?? 'exact', $id);
        if (isset($c['erro'])) { return $c; }
        $l = $c['linha'];
        if ($r) {
            $wpdb->update($t, $l + ['ativo' => 1], ['id' => $id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
        } else {
            $id = suds_planner_seo_redir_salvar($l['origem'], $l['destino'], $l['codigo'], $l['comparacao'], 'manual', 0, ['params' => $l['params'], 'consulta' => $l['consulta']]);
            if (!$id) { return ['erro' => 'Não deu para gravar o redirecionamento.']; }
            // o desativado à mão com o mesmo De volta ao ar, com os dados novos
            $wpdb->update($t, ['ativo' => 1], ['id' => $id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
        }
        suds_planner_seo_redir_mudou();
        return ['ok' => ($r ? 'Redirecionamento alterado: ' : 'Redirecionamento criado: ') . suds_planner_seo_redir_de($l) . ' → '
            . ($l['destino'] !== '' ? $l['destino'] : 'sem destino') . ' (' . $l['codigo'] . ').', 'avisos' => $c['avisos']];
    }
    if (!$r) { return ['erro' => 'Escolha um redirecionamento da lista.']; }
    $nome = suds_planner_seo_redir_de($r) . ' → ' . ($r['destino'] !== '' ? $r['destino'] : 'sem destino');
    if ($op === 'desativar') {
        $wpdb->update($t, ['ativo' => 2], ['id' => $id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
        suds_planner_seo_redir_mudou();
        return ['ok' => 'Desativado (fica na lista, fora do ar): ' . $nome . '.'];
    }
    if ($op === 'ativar') {
        $igual = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t} WHERE origem = %s AND comparacao = %s AND quem = %s AND consulta = %s AND ativo = 1 AND id <> %d LIMIT 1", $r['origem'], $r['comparacao'], $r['quem'], $r['consulta'], $id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, tela do admin
        if ($igual) { return ['erro' => 'Já há outro redirecionamento no ar com esse De: desative aquele antes.']; }
        // o importado do plugin que não é o herdado volta a ficar fora do ar, como os outros dele
        $fora = in_array($r['fonte'], ['rank_math', 'seopress'], true) && !suds_planner_seo_herda($r['fonte']);
        $wpdb->update($t, ['ativo' => $fora ? 0 : 1], ['id' => $id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
        suds_planner_seo_redir_mudou();
        return ['ok' => $fora ? 'Reativado, mas fora do ar: neste site o SUDS não herda do ' . (suds_planner_seo_redir_fontes()[$r['fonte']] ?? $r['fonte']) . '.'
                              : 'Ativado de novo: ' . $nome . '.'];
    }
    if ($op === 'excluir') {
        if (!in_array($r['fonte'], ['manual', 'slug'], true)) { return ['erro' => 'Os importados não se excluem (voltariam na próxima importação): desative.']; }
        $wpdb->delete($t, ['id' => $id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin
        suds_planner_seo_redir_mudou();
        return ['ok' => 'Excluído: ' . $nome . '.'];
    }
    return ['erro' => 'Ação desconhecida.'];
}

add_action('admin_post_suds_planner_seo_redir', function () {
    if (!current_user_can('manage_options')) { wp_die(esc_html('Sem permissão.'), '', ['response' => 403]); }
    check_admin_referer('suds_planner_seo_redir');
    $d = [];
    foreach (['op', 'id', 'de', 'para', 'codigo', 'comparacao'] as $k) {
        // sem o sanitize_text_field, que tiraria os %xx do caminho e o <...> da expressão regular: cada campo é conferido
        // em suds_planner_seo_redir_confere e só vai ao banco pelo $wpdb (insert, update e prepare)
        $v = isset($_POST['suds_redir_' . $k]) && is_scalar($_POST['suds_redir_' . $k]) ? (string) wp_unslash($_POST['suds_redir_' . $k]) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- conferido em suds_planner_seo_redir_confere (caminho com %xx ou expressao regular)
        $d[$k] = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', wp_check_invalid_utf8($v)));
    }
    $res = suds_planner_seo_redir_acao($d);
    if (isset($res['erro']) && $d['op'] === 'salvar') { $res['form'] = $d; }      // o formulário volta preenchido
    set_transient('suds_planner_seo_redir_msg_' . get_current_user_id(), $res, 5 * MINUTE_IN_SECONDS);
    $editar = isset($res['form']) && (int) $d['id'] ? '&suds_redir_editar=' . (int) $d['id'] : '';
    wp_safe_redirect(admin_url('options-general.php?page=suds-planner' . $editar . '#suds-redir'));
    exit;
});

// a seção da tela: o resultado da última ação, o formulário (novo ou editando um feito à mão) e a lista
function suds_planner_seo_redir_html() {
    global $wpdb;
    $t = suds_planner_seo_redir_tabela();
    $rows = $wpdb->get_results("SELECT id, origem, comparacao, destino, codigo, fonte, acessos, ativo, quem, params, consulta FROM {$t} WHERE ativo IN (1, 2) ORDER BY ativo, id DESC LIMIT 100", ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, tela do admin
    $n = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE ativo = 1"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, tela do admin
    $todos = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE ativo IN (1, 2)"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, tela do admin
    $chave = 'suds_planner_seo_redir_msg_' . get_current_user_id();
    $msg = get_transient($chave);
    if ($msg !== false) { delete_transient($chave); }
    $msg = is_array($msg) ? $msg : [];
    $f = ['id' => 0, 'de' => '', 'para' => '', 'codigo' => 301, 'comparacao' => 'exact'];
    $editar = isset($_GET['suds_redir_editar']) ? absint(wp_unslash($_GET['suds_redir_editar'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- so preenche o formulario; gravar passa pelo nonce
    if ($editar) {
        $r = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t} WHERE id = %d AND fonte = 'manual'", $editar), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin, tela do admin
        if ($r) { $f = ['id' => (int) $r['id'], 'de' => suds_planner_seo_redir_de($r), 'para' => $r['destino'], 'codigo' => (int) $r['codigo'], 'comparacao' => $r['comparacao']]; }
    }
    if (isset($msg['form']) && is_array($msg['form'])) { $f = array_merge($f, array_intersect_key($msg['form'], $f)); }
    $nonce = wp_create_nonce('suds_planner_seo_redir');
    $acao = admin_url('admin-post.php');
    $fontes = suds_planner_seo_redir_fontes();
    $comparacoes = suds_planner_seo_redir_comparacoes();
    // páginas publicadas cujo endereço é a origem de um redirecionamento exato (ficam por baixo dele)
    $por_baixo = [];
    foreach (suds_planner_seo_desvia_ids() as $pid) { $por_baixo[strtolower(suds_planner_seo_caminho_de(get_permalink($pid)))] = get_the_title($pid); }
    echo '<h2 id="suds-redir">Redirecionamentos (' . (int) $n . ')</h2>';
    echo '<p>' . esc_html('Os feitos à mão passam por cima de qualquer página do site. A lista também mostra os automáticos (quando o endereço de um post publicado muda) e os importados do Rank Math e do SEOPress.') . '</p>';
    if (!suds_planner_seo_ligado()) {
        echo '<div class="notice notice-warning inline"><p>' . esc_html('O SEO do plugin está desligado neste site: os redirecionamentos daqui só valem com ele ligado.') . '</p></div>';
    }
    if (!empty($msg['erro'])) { echo '<div class="notice notice-error inline"><p>' . esc_html((string) $msg['erro']) . '</p></div>'; }
    if (!empty($msg['ok'])) { echo '<div class="notice notice-success inline"><p>' . esc_html((string) $msg['ok']) . '</p></div>'; }
    foreach ((array) ($msg['avisos'] ?? []) as $a) { echo '<div class="notice notice-warning inline"><p>' . esc_html((string) $a) . '</p></div>'; }
    $avisos = get_option('suds_planner_seo_import_avisos');
    if (is_array($avisos) && $avisos) {
        echo '<div class="notice notice-warning inline"><p>' . esc_html('Não importados do SEOPress (' . count($avisos) . '):') . '</p><ul>';
        foreach ($avisos as $a) { echo '<li>' . esc_html((string) $a) . '</li>'; }
        echo '</ul></div>';
    }
    ?>
    <h3><?php echo esc_html($f['id'] ? 'Editar redirecionamento' : 'Novo redirecionamento'); ?></h3>
    <form method="post" action="<?php echo esc_url($acao); ?>">
      <input type="hidden" name="action" value="suds_planner_seo_redir" /><input type="hidden" name="suds_redir_op" value="salvar" />
      <input type="hidden" name="suds_redir_id" value="<?php echo (int) $f['id']; ?>" /><input type="hidden" name="_wpnonce" value="<?php echo esc_attr($nonce); ?>" />
      <table class="form-table" role="presentation">
        <tr><th scope="row"><label for="suds_redir_de">De</label></th><td>
          <input type="text" id="suds_redir_de" name="suds_redir_de" class="regular-text code" value="<?php echo esc_attr($f['de']); ?>" placeholder="/pagina-antiga/" />
          <p class="description">Caminho ou endereço de uma página deste site. No Exato, com ?parâmetros, só vale com eles.</p></td></tr>
        <tr><th scope="row"><label for="suds_redir_comparacao">Comparação</label></th><td>
          <select id="suds_redir_comparacao" name="suds_redir_comparacao"><?php foreach ($comparacoes as $k => $l) { printf('<option value="%s" %s>%s</option>', esc_attr($k), selected($f['comparacao'], $k, false), esc_html($l)); } ?></select>
          <p class="description">Começa com, contém e termina com conferem o caminho sem a barra do começo. Na expressão regular, $1, $2... levam os grupos ao Para.</p></td></tr>
        <tr><th scope="row"><label for="suds_redir_para">Para</label></th><td>
          <input type="text" id="suds_redir_para" name="suds_redir_para" class="regular-text code" value="<?php echo esc_attr($f['para']); ?>" placeholder="/pagina-nova/" />
          <p class="description">Caminho deste site (/ é a página inicial) ou endereço completo, que pode ser de outro site (https://...). Fica vazio no 410 e no 451.</p></td></tr>
        <tr><th scope="row"><label for="suds_redir_codigo">Código</label></th><td>
          <select id="suds_redir_codigo" name="suds_redir_codigo"><?php foreach (suds_planner_seo_redir_codigos() as $k => $l) { printf('<option value="%d" %s>%s</option>', (int) $k, selected((int) $f['codigo'], (int) $k, false), esc_html($l)); } ?></select></td></tr>
      </table>
      <?php submit_button($f['id'] ? 'Salvar alterações' : 'Adicionar redirecionamento', 'secondary', 'submit', false); ?>
      <?php if ($f['id']) { printf(' <a href="%s">%s</a>', esc_url(admin_url('options-general.php?page=suds-planner#suds-redir')), esc_html('Cancelar')); } ?>
    </form>
    <?php
    if (!$rows) { echo '<p>Nenhum redirecionamento.</p>'; return; }
    // botão de uma ação da linha (formulário próprio, fora do das configurações)
    $botao = function ($op, $id, $rotulo, $confirma = '') use ($acao, $nonce) {
        printf('<form method="post" action="%1$s" style="display:inline"><input type="hidden" name="action" value="suds_planner_seo_redir" /><input type="hidden" name="suds_redir_op" value="%2$s" /><input type="hidden" name="suds_redir_id" value="%3$d" /><input type="hidden" name="_wpnonce" value="%4$s" /><button type="submit" class="button-link%5$s"%6$s>%7$s</button></form>',
               esc_url($acao), esc_attr($op), (int) $id, esc_attr($nonce), $op === 'excluir' ? ' button-link-delete' : '',
               $confirma !== '' ? ' onclick="return confirm(' . esc_attr((string) wp_json_encode($confirma)) . ')"' : '', esc_html($rotulo));
    };
    echo '<table class="widefat striped" style="margin-top:1em"><thead><tr><th>De</th><th>Para</th><th>Código</th><th>Origem</th><th>Acessos</th><th>Ações</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $ativo = (int) $r['ativo'] === 1;
        $de = $r['comparacao'] === 'exact' ? suds_planner_seo_redir_de($r) : ($comparacoes[$r['comparacao']] ?? $r['comparacao']) . ': ' . $r['origem'];
        $cond = array_filter([$r['quem'] === 'logado' ? 'só logado' : ($r['quem'] === 'deslogado' ? 'só visitante' : ''),
                              $r['params'] === 'exato' ? 'parâmetros exatos' : ($r['params'] === 'passa' ? 'leva os parâmetros' : '')]);
        if ($cond) { $de .= ' (' . implode(', ', $cond) . ')'; }
        $nota = !$ativo ? 'desativado' : '';
        if ($ativo && $r['comparacao'] === 'exact' && $r['quem'] === '' && $r['consulta'] === '' && isset($por_baixo[strtolower($r['origem'])])) {
            $nota = 'passa por cima da página publicada "' . $por_baixo[strtolower($r['origem'])] . '"';
        }
        printf('<tr%s><td><code>%s</code>%s</td><td>%s</td><td>%d</td><td>%s</td><td>%d</td><td>', $ativo ? '' : ' style="opacity:.6"', esc_html($de),
               $nota !== '' ? '<br><small>' . esc_html($nota) . '</small>' : '', $r['destino'] !== '' ? '<code>' . esc_html($r['destino']) . '</code>' : '—',
               (int) $r['codigo'], esc_html($fontes[$r['fonte']] ?? $r['fonte']), (int) $r['acessos']);
        if ($r['fonte'] === 'manual') {
            printf('<a href="%s">%s</a> | ', esc_url(admin_url('options-general.php?page=suds-planner&suds_redir_editar=' . (int) $r['id'] . '#suds-redir')), esc_html('Editar'));
        }
        $botao($ativo ? 'desativar' : 'ativar', $r['id'], $ativo ? 'Desativar' : 'Ativar');
        if (in_array($r['fonte'], ['manual', 'slug'], true)) {
            echo ' | ';
            $botao('excluir', $r['id'], 'Excluir', 'Excluir o redirecionamento ' . suds_planner_seo_redir_de($r) . '?');
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
    if ($todos > count($rows)) { echo '<p class="description">' . esc_html('Mostrando ' . count($rows) . ' de ' . $todos . ' (os desativados por último).') . '</p>'; }
}
