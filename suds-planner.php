<?php
/**
 * Plugin Name: SUDS Planner
 * Description: SEO do site (título, descrição, schema, sitemap e redirecionamentos, herdando o que o Rank Math ou o SEOPress deixaram), segurança leve contra SEO hack e spam (comentários desligados, login limitado, conferência diária dos arquivos, formulários sem spam), imagens em WebP com o original guardado, unidades como negócio local, schema por tipo de post (produto, serviço, negócio local), criação e edição de conteúdo pelo Planner (rascunhos de qualquer tipo, campos do ACF e textos do Elementor), prévia pública de rascunhos com a barra de revisão da SUDS, contagem das visitas dos robôs das IAs e evento de formulário enviado para o Google Analytics envios dos formulários no CRM do Planner e feed de avaliações 5 estrelas do Google. Usado pelo SUDS Planner.
 * Version: 1.16.1
 * Author: SUDS
 * Author URI: https://suds.com.br
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: suds-planner
 * Requires at least: 5.7
 * Requires PHP: 7.4
 *
 * Instalação: Plugins → Adicionar novo → Enviar plugin (suds-planner.zip, baixado na ficha do cliente no Planner) → Ativar.
 * Depois, em Configurações → SUDS Planner, cole o token que a ficha do cliente mostra.
 *
 * O que faz:
 * - REST /wp-json/suds/v1/ping (token): diz que o plugin está ativo.
 * - REST /wp-json/suds/v1/preview {id} (token): cria (ou devolve) o código secreto do rascunho e o link público.
 * - REST /wp-json/suds/v1/feedback {id, items} (token): guarda os comentários do cliente no post (meta _suds_feedback),
 *   visíveis no editor (caixa "Comentários do cliente (SUDS Planner)") e para qualquer ferramenta que leia o post.
 * - Link ?p=ID&suds_preview=CÓDIGO (página: ?page_id=ID&suds_preview=CÓDIGO): mostra SÓ esse rascunho (rascunho,
 *   pendente ou agendado; nunca privado nem lixeira) a quem tiver o código, com o layout normal do site (Elementor).
 *   Nada mais do site muda: listas, busca e feeds continuam só com o que está publicado.
 * - Nesse link, com #suds_review=TOKEN no fim (fragmento: o navegador não manda ao site, então não vai para logs nem
 *   para o Analytics; o plugin tira da barra de endereço ao abrir): a barra de revisão da SUDS (comentar trecho, aprovar,
 *   pedir ajustes), que fala só com o endereço do Planner fixo no plugin (SUDS_PLANNER_URL, padrão
 *   https://planner.suds.com.br). O endereço nunca vem do link.
 * - Robôs das IAs (ChatGPT, Claude, Perplexity...): conta as visitas deles por dia e página numa tabela própria
 *   ({prefixo}suds_ai_bots: só dia, robô, página e quantidade; nada do visitante). REST /wp-json/suds/v1/bots?desde=
 *   (token) devolve as contagens para o relatório SEO > IAs do Planner. Página servida pelo cache do site (sem PHP) não
 *   é contada.
 * - Formulário enviado: no envio com sucesso (Elementor, Contact Form 7, WPForms, Gravity Forms, Fluent Forms,
 *   Forminator) manda ao Google Analytics o evento formulario_enviado (gtag; com só o Tag Manager, vai para o dataLayer).
 *   Desliga em Configurações → SUDS Planner.
 * - Login do Planner na API do WordPress (1.11): pedido a /wp-json/ com o token do plugin (X-SUDS-Token) e o usuário da
 *   ficha (X-SUDS-User, login ou e-mail) roda como esse usuário, com as permissões dele. A senha de aplicativo fica
 *   opcional: em muitas hospedagens o Apache descarta o cabeçalho Authorization antes do PHP, e os cabeçalhos X-* chegam.
 *   Só na REST; cookie e senha de aplicativo, quando funcionam, continuam na frente.
 * - SEO (includes/seo.php, 1.4): título, descrição, canonical, robots, Open Graph, schema, sitemap, redirecionamentos,
 *   colunas e edição rápida na lista de posts e páginas. Herda o que o Rank Math ou o SEOPress deixaram salvo (1.5.1: só
 *   o que estava ativo quando o SUDS assumiu) e fica desligado enquanto algum plugin de SEO estiver ativo.
 *   1.10: redirecionamentos feitos à mão (De, Para, código e comparação) na seção Redirecionamentos das configurações.
 *   1.10.1: as regras do SEOPress importadas pela 1.9.1 são refeitas na atualização; publicar limpa as listas do sitemap;
 *   o "Indexar" com canonical para outro endereço (ou excluído no Rank Math) não volta ao sitemap do tipo noindex.
 * - REST /wp-json/suds/v1/seo (token, 1.5): GET ?pagina=&por_pagina= lista as páginas publicadas com a palavra principal
 *   (kw, kw_fonte); POST {id, kw} grava a palavra principal (no campo do Rank Math ou do SEOPress, se um deles estiver
 *   ativo). É o "Ler do site" e o "Gravar no site" do pool de palavras-chave do Planner.
 * - Imagens em WebP (includes/imagens.php, 1.6): cópia .webp de cada JPG/PNG feita a partir do original (que fica como
 *   backup), usada no site no lugar dele; tela em Mídia → WebP (SUDS) e REST /wp-json/suds/v1/imagens (token) para o
 *   Planner listar, converter e reverter.
 * - Unidades (includes/unidades.php, 1.7): cada unidade com a sua página vira um negócio local no schema, ligado à
 *   empresa; herda o que o Rank Math PRO guardou e mantém no ar as unidades dele (/unidades/<nome>/) sem ele.
 * - Schema por tipo de post (1.8): cada tipo de post público sai como produto, serviço, negócio local ou artigo, além da
 *   página, com os dados dos campos do ACF e das taxonomias do tipo, e a lista dos posts na página do tipo; sem escolha,
 *   o que o Rank Math ou o SEOPress davam ao tipo. 1.8.1: o país do negócio local vem do campo do post ou do código do
 *   telefone (+54...) antes do país fixo do tipo.
 * - Segurança (includes/seguranca.php, 1.9): comentários desligados por padrão, login limitado por IP, XML-RPC e lista
 *   de usuários fechados, editor de arquivos desligado, PHP bloqueado em uploads, plugins atualizados sozinhos;
 *   conferência diária dos arquivos e do banco contra o rastro do SEO hack (seguranca-conferencia.php) e spam barrado
 *   nos formulários sem captcha (formularios.php). REST /wp-json/suds/v1/seguranca (token) para o Planner.
 *   1.10.2: o achado grave que a agência conferiu no Planner (REST /wp-json/suds/v1/seguranca/conferidos, token) sai do
 *   aviso vermelho do painel enquanto o arquivo for o mesmo e fica na tabela como "conferido pela agência", com a nota.
 * - Conteúdo pelo Planner (includes/conteudo.php, 1.13): REST /wp-json/suds/v1/conteudo (token e usuário da ficha) para
 *   o Planner criar e editar qualquer tipo de conteúdo (posts, páginas e tipos próprios): texto, resumo, slug, imagem,
 *   termos, campos do ACF, SEO e os textos, imagens e links das páginas do Elementor, sem mexer no layout. Conteúdo novo
 *   nasce rascunho (pode copiar um modelo do mesmo tipo); editar exige a versão lida e guarda o estado anterior para
 *   desfazer.
 * - Formulários do site no CRM do Planner (includes/crm.php, 1.14): os formulários ligados em CRM → Configurações →
 *   Formulários têm cada envio guardado ({prefixo}suds_crm_envios, 90 dias) com a origem (UTMs e cliques guardados pelo
 *   assets/crm-origem.js) e avisado ao Planner na hora (assinado com o token); o Planner também busca a cada 5 minutos
 *   (REST /wp-json/suds/v1/crm, /crm/config e /crm/envios, token).
 * - Avaliações do Google no site (includes/avaliacoes.php, 1.15): o Planner manda uma vez por dia as avaliações de 5
 *   estrelas com texto das unidades do Google (REST /wp-json/suds/v1/avaliacoes, token) e o shortcode [suds_avaliacoes]
 *   mostra o feed horizontal, com filtros automáticos e "Ocultar" para o administrador. Desde 1.16 também a nota e o
 *   total de cada unidade, e [suds_avaliacoes de="Unidade"] mostra só as daquela unidade (página da unidade).
 */
if (!defined('ABSPATH')) { exit; }

define('SUDS_PLANNER_VERSION', '1.16.1');
define('SUDS_PLANNER_FILE', __FILE__);
require_once __DIR__ . '/includes/seo.php';
require_once __DIR__ . '/includes/imagens.php';
require_once __DIR__ . '/includes/unidades.php';
require_once __DIR__ . '/includes/seguranca.php';
require_once __DIR__ . '/includes/conteudo.php';
require_once __DIR__ . '/includes/crm.php';
require_once __DIR__ . '/includes/avaliacoes.php';

// ---------- configuração: o token e o endereço do Planner ----------
add_action('admin_menu', function () {
    add_options_page('SUDS Planner', 'SUDS Planner', 'manage_options', 'suds-planner', 'suds_planner_settings_page');
});
// o token fica registrado no init (e nao so no admin) para a REST /wp/v2/settings: o Planner grava o token da ficha com a
// senha de aplicativo de administrador (plugin instalado pelo WordPress.org vem sem token; so administrador le e grava)
add_action('init', function () {
    register_setting('suds_planner', 'suds_planner_token', ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field',
        'show_in_rest' => ['name' => 'suds_planner_token', 'schema' => ['type' => 'string']], 'default' => '']);
    // o zip da ficha traz o token dentro do arquivo (SUDS_PLANNER_TOKEN); a atualizacao pelo WordPress.org troca o arquivo e
    // o apagaria: na primeira vez ele passa para as configuracoes
    if (defined('SUDS_PLANNER_TOKEN') && SUDS_PLANNER_TOKEN && get_option('suds_planner_token', '') === '') {
        update_option('suds_planner_token', sanitize_text_field(SUDS_PLANNER_TOKEN));
    }
});
add_action('admin_init', function () {
    register_setting('suds_planner', 'suds_planner_eventos', ['sanitize_callback' => function ($v) { return $v ? '1' : '0'; }]);
    register_setting('suds_planner', 'suds_planner_seo_cfg', ['sanitize_callback' => 'suds_planner_seo_sanitizar_cfg', 'default' => []]);
    register_setting('suds_planner', 'suds_planner_seo_schema', ['sanitize_callback' => 'suds_planner_seo_sanitizar_schema', 'default' => []]);
});
function suds_planner_settings_page() {
    ?>
    <div class="wrap"><h1>SUDS Planner</h1>
      <form method="post" action="options.php"><?php settings_fields('suds_planner'); ?>
        <table class="form-table"><tr><th scope="row"><label for="suds_planner_token">Token do Planner</label></th>
          <td><input type="text" id="suds_planner_token" name="suds_planner_token" class="regular-text" value="<?php echo esc_attr(get_option('suds_planner_token', '')); ?>" />
          <p class="description">Cole o token que aparece na ficha do cliente no SUDS Planner (Contas conectadas → WordPress).<?php if (defined('SUDS_PLANNER_TOKEN')) { echo ' Este plugin já veio com o token do cliente: deixe em branco para usá-lo.'; } ?></p></td></tr>
          <tr><th scope="row">Endereço do Planner</th><td><code><?php echo esc_html(suds_planner_url()); ?></code>
          <p class="description">A barra de revisão só fala com este endereço.</p></td></tr>
          <tr><th scope="row">Google Analytics</th><td><input type="hidden" name="suds_planner_eventos" value="0" />
          <label><input type="checkbox" name="suds_planner_eventos" value="1" <?php checked(suds_planner_eventos()); ?> /> Enviar o evento <code>formulario_enviado</code> quando um formulário do site é enviado com sucesso</label>
          <p class="description">Elementor, Contact Form 7, WPForms, Gravity Forms, Fluent Forms e Forminator. É a conversão de formulário do relatório da SUDS.</p></td></tr>
          <tr><th scope="row">Imagens em WebP</th><td><a href="<?php echo esc_url(admin_url('upload.php?page=suds-planner-webp')); ?>">Mídia → WebP (SUDS)</a>
          <p class="description">Converte as imagens em WebP, guarda o original e reverte quando quiser.</p></td></tr></table>
        <?php suds_planner_seg_config_html(); ?>
        <?php suds_planner_seo_config_html(); ?>
        <?php suds_planner_aval_config_html(); ?>
        <?php submit_button(); ?></form>
      <?php suds_planner_aval_lista_html(); ?>
      <?php suds_planner_seg_relatorio_html(); ?>
      <?php suds_planner_seo_redir_html(); ?>
      <p>Plugin versão <?php echo esc_html(SUDS_PLANNER_VERSION); ?>.</p></div>
    <?php
}

function suds_planner_eventos() {
    return get_option('suds_planner_eventos', '1') !== '0';
}

function suds_planner_token() {
    // o zip baixado na ficha do cliente ja traz o token (SUDS_PLANNER_TOKEN); o campo nas configuracoes vale por cima
    $tok = get_option('suds_planner_token', '');
    if (!$tok && defined('SUDS_PLANNER_TOKEN')) { $tok = SUDS_PLANNER_TOKEN; }
    return $tok;
}

// o endereco do Planner e fixo: vem no zip da ficha (SUDS_PLANNER_URL) ou e o da SUDS; nunca de parametro do link
function suds_planner_url() {
    $u = defined('SUDS_PLANNER_URL') ? (string) SUDS_PLANNER_URL : '';
    if (!preg_match('#^https?://[A-Za-z0-9.\-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~\-/]*)?$#', $u)) { $u = 'https://planner.suds.com.br'; }
    return rtrim($u, '/');
}

// ---------- REST ----------
function suds_planner_check_token(WP_REST_Request $req) {
    $tok = suds_planner_token();
    $got = $req->get_header('x-suds-token');
    if (!$tok || !$got || !hash_equals($tok, $got)) {
        return new WP_Error('suds_token', 'token inválido', ['status' => 401]);
    }
    return true;
}

// ---------- login do Planner na API do WordPress pelo token (1.11, 04/11/2026) ----------
// A senha de aplicativo (Authorization: Basic) nao chega ao PHP em muitas hospedagens (o Apache descarta o cabecalho
// Authorization antes do FastCGI, e o .htaccess de cada site nao e da agencia), e o WordPress ignora o Basic enquanto
// nenhuma senha de aplicativo existir no site. Os cabecalhos X-* chegam sempre: o pedido a /wp-json/ com o token do
// plugin e o usuario da ficha (X-SUDS-User: login ou e-mail) roda como esse usuario, com as permissoes dele. So na REST
// (nunca no painel, no login ou no XML-RPC); cookie e senha de aplicativo, quando funcionam, vem antes (prioridades 10 e
// 20 do determine_current_user). O token sozinho, sem usuario, continua valendo so para as rotas suds/v1.
function suds_planner_rest_usuario_do_token() {
    static $u = false;
    if ($u !== false) { return $u; }
    $u = null;
    $tok = isset($_SERVER['HTTP_X_SUDS_TOKEN']) ? (string) $_SERVER['HTTP_X_SUDS_TOKEN'] : '';
    $quem = isset($_SERVER['HTTP_X_SUDS_USER']) ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_X_SUDS_USER'])) : '';
    $meu = (string) suds_planner_token();
    if ($tok === '' || $quem === '' || $meu === '' || !hash_equals($meu, $tok) || !suds_planner_e_pedido_rest()) { return $u; }
    $user = is_email($quem) ? get_user_by('email', $quem) : get_user_by('login', $quem);
    if ($user instanceof WP_User && $user->exists()) { $u = $user; }
    return $u;
}

// REST_REQUEST so existe depois do parse_request; um plugin que pergunta o usuario antes disso (no init) fixaria
// "visitante" para o resto do pedido, entao o caminho /wp-json/ (ou ?rest_route=) tambem conta como REST
function suds_planner_e_pedido_rest() {
    if (defined('REST_REQUEST') && REST_REQUEST) { return true; }
    if (isset($_GET['rest_route'])) { return true; }
    $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
    $prefixo = '/' . trim((string) rest_get_url_prefix(), '/') . '/';
    return $uri !== '' && strpos($uri, $prefixo) !== false;
}

add_filter('determine_current_user', function ($user) {
    if ($user) { return $user; }
    $u = suds_planner_rest_usuario_do_token();
    return $u ? $u->ID : $user;
}, 30);
// a senha de aplicativo que veio junto e falhou (ou nem chegou ao PHP) nao derruba o pedido que o token autenticou
add_filter('rest_authentication_errors', function ($r) {
    if (!empty($r)) { return $r; }
    return suds_planner_rest_usuario_do_token() ? true : $r;
}, 5);
add_action('rest_api_init', function () {
    register_rest_route('suds/v1', '/ping', ['methods' => 'GET', 'permission_callback' => 'suds_planner_check_token',
        'callback' => function () { return ['ok' => true, 'version' => SUDS_PLANNER_VERSION, 'site' => home_url('/')]; }]);
    register_rest_route('suds/v1', '/preview', ['methods' => 'POST', 'permission_callback' => 'suds_planner_check_token',
        'callback' => function (WP_REST_Request $req) {
            $id = intval($req->get_param('id'));
            $post = $id > 0 ? get_post($id) : null;
            if (!$post) { return new WP_Error('suds_post', 'artigo não encontrado', ['status' => 404]); }
            if ($post->post_status === 'publish') { return ['url' => get_permalink($id), 'status' => $post->post_status]; }
            if (!in_array($post->post_status, ['draft', 'pending', 'future'], true)) {
                return new WP_Error('suds_status', 'só rascunho, pendente ou agendado tem prévia pública', ['status' => 409]);
            }
            $code = get_post_meta($id, '_suds_preview', true);
            if (!$code) { $code = wp_generate_password(24, false, false); update_post_meta($id, '_suds_preview', $code); }
            $arg = $post->post_type === 'page' ? 'page_id' : 'p';
            $url = add_query_arg([$arg => $id, 'suds_preview' => $code], home_url('/'));
            return ['url' => $url, 'status' => $post->post_status];
        }]);
    register_rest_route('suds/v1', '/feedback', ['methods' => 'POST', 'permission_callback' => 'suds_planner_check_token',
        'callback' => function (WP_REST_Request $req) {
            $id = intval($req->get_param('id'));
            if ($id <= 0 || !get_post($id)) { return new WP_Error('suds_post', 'artigo não encontrado', ['status' => 404]); }
            $items = $req->get_param('items');
            $clean = [];
            if (is_array($items)) {
                foreach (array_slice($items, 0, 300) as $it) {
                    if (!is_array($it)) { continue; }
                    $clean[] = ['trecho' => sanitize_textarea_field($it['trecho'] ?? ''), 'texto' => sanitize_textarea_field($it['texto'] ?? ''),
                                'autor' => sanitize_text_field($it['autor'] ?? ''), 'em' => sanitize_text_field($it['em'] ?? '')];
                }
            }
            update_post_meta($id, '_suds_feedback', $clean);
            return ['ok' => true, 'n' => count($clean)];
        }]);
    register_rest_route('suds/v1', '/bots', ['methods' => 'GET', 'permission_callback' => 'suds_planner_check_token',
        'callback' => function (WP_REST_Request $req) {
            global $wpdb;
            $desde = (string) $req->get_param('desde');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde)) { $desde = gmdate('Y-m-d', time() - 30 * DAY_IN_SECONDS); }
            $t = suds_planner_bots_table();
            $rows = $wpdb->get_results($wpdb->prepare("SELECT dia, robo, pagina, visitas FROM {$t} WHERE dia >= %s ORDER BY dia LIMIT 50000", $desde), ARRAY_A); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tabela propria do plugin ($wpdb->prefix + nome fixo), leitura pelo Planner sem cache
            return ['ok' => true, 'version' => SUDS_PLANNER_VERSION, 'desde' => $desde, 'rows' => $rows ?: []];
        }]);
});

// ---------- robôs das IAs: visitas por dia e página (SEO > IAs do Planner) ----------
// Só o nome do robô (o trecho do user agent), o dia e o caminho da página; nada de quem visitou. O Planner traduz o
// robô (empresa e o que ele faz: responder alguém agora, indexar para a busca da IA ou coletar para treino).
define('SUDS_PLANNER_DB', '1');
function suds_planner_bots_table() {
    global $wpdb;
    return $wpdb->prefix . 'suds_ai_bots';
}
function suds_planner_bots_install() {
    if (get_option('suds_planner_db') === SUDS_PLANNER_DB) { return; }
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $t = suds_planner_bots_table();
    dbDelta("CREATE TABLE {$t} (
  dia date NOT NULL,
  robo varchar(40) NOT NULL,
  ph char(32) NOT NULL,
  pagina varchar(255) NOT NULL,
  visitas int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (dia,robo,ph)
) " . $wpdb->get_charset_collate() . ';');
    update_option('suds_planner_db', SUDS_PLANNER_DB);
}
add_action('plugins_loaded', 'suds_planner_bots_install');
function suds_planner_bot() {
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
    if (!$ua) { return ''; }
    foreach (['ChatGPT-User', 'OAI-SearchBot', 'GPTBot', 'Claude-User', 'Claude-SearchBot', 'ClaudeBot', 'Perplexity-User',
              'PerplexityBot', 'MistralAI-User', 'DuckAssistBot', 'meta-externalfetcher', 'meta-externalagent', 'Amazonbot',
              'YouBot', 'cohere-ai', 'Bytespider', 'CCBot'] as $b) {
        if (stripos($ua, $b) !== false) { return $b; }
    }
    return '';
}
add_action('template_redirect', function () {
    if (is_admin() || wp_doing_ajax() || wp_doing_cron() || is_404() || suds_planner_showing_target()) { return; }
    $bot = suds_planner_bot();
    if (!$bot) { return; }
    $uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
    $path = substr((string) wp_parse_url($uri, PHP_URL_PATH), 0, 255);
    if ($path === '') { $path = '/'; }
    global $wpdb;
    $t = suds_planner_bots_table();
    $wpdb->query($wpdb->prepare("INSERT INTO {$t} (dia, robo, ph, pagina, visitas) VALUES (%s, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE visitas = visitas + 1", current_time('Y-m-d'), $bot, md5($path), $path)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- contador da tabela propria ($wpdb->prefix + nome fixo)
    if (wp_rand(1, 200) === 1) {     // de vez em quando apaga o que tem mais de 400 dias
        $wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE dia < %s", gmdate('Y-m-d', time() - 400 * DAY_IN_SECONDS))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- limpeza da tabela propria ($wpdb->prefix + nome fixo)
    }
}, 5);

// ---------- formulário enviado: evento no Google Analytics (conversão do relatório) ----------
add_action('wp_enqueue_scripts', function () {
    if (!suds_planner_eventos() || suds_planner_showing_target()) { return; }
    wp_enqueue_script('suds-planner-eventos', plugin_dir_url(__FILE__) . 'assets/eventos.js', [], SUDS_PLANNER_VERSION, true);
}, 20);

// ---------- prévia pública do rascunho ----------
// Leitura dos parametros do link publico de previa: nao ha formulario nem usuario logado, o codigo secreto do artigo
// (conferido com hash_equals em suds_planner_preview_target) faz o papel do nonce.
// phpcs:disable WordPress.Security.NonceVerification.Recommended
function suds_planner_preview_code() {
    return (isset($_GET['suds_preview']) && is_string($_GET['suds_preview'])) ? sanitize_text_field(wp_unslash($_GET['suds_preview'])) : '';
}
function suds_planner_get_id($k) {
    $v = isset($_GET[$k]) && is_string($_GET[$k]) ? sanitize_text_field(wp_unslash($_GET[$k])) : '';
    return ctype_digit($v) ? (int) $v : 0;
}
// phpcs:enable WordPress.Security.NonceVerification.Recommended
/**
 * O rascunho da prévia (ID) ou 0. Só vale com ?p=ID ou ?page_id=ID na URL, o post existe, está como rascunho, pendente
 * ou agendado (nunca privado, lixeira ou publicado) e o código bate com o guardado nele. Calculado uma vez por pedido.
 */
function suds_planner_preview_target() {
    static $target = null;
    if ($target !== null) { return $target; }
    $target = 0;
    $code = suds_planner_preview_code();
    $p = suds_planner_get_id('p');
    $pg = suds_planner_get_id('page_id');
    $id = $p ?: $pg;
    if ($code === '' || $id <= 0 || ($p && $pg && $p !== $pg)) { return $target; }
    $post = get_post($id);              // tambem deixa o post (com o status real) no cache antes da consulta principal
    if (!$post || !in_array($post->post_status, ['draft', 'pending', 'future'], true)) { return $target; }
    $ok = (string) get_post_meta($id, '_suds_preview', true);
    if ($ok !== '' && hash_equals($ok, $code)) { $target = (int) $post->ID; }
    return $target;
}
// a consulta principal que foi aberta para o rascunho (so ela)
function suds_planner_widened($query = null) {
    static $q = null;
    if ($query !== null) { $q = $query; }
    return $q;
}
// pagina pedida com ?p=ID (links antigos): vira ?page_id=ID, que e como o WordPress acha pagina
add_filter('request', function ($qv) {
    $t = suds_planner_preview_target();
    if ($t && isset($qv['p']) && (int) $qv['p'] === $t && get_post_type($t) === 'page') {
        unset($qv['p']);
        $qv['page_id'] = $t;
    }
    return $qv;
});
add_action('pre_get_posts', function ($query) {
    if (is_admin() || !$query->is_main_query()) { return; }
    $t = suds_planner_preview_target();
    if (!$t || $query->is_feed() || $query->is_search() || !$query->is_singular()) { return; }
    $p = (int) $query->get('p');
    $pg = (int) $query->get('page_id');
    if ((!$p && !$pg) || ($p && $p !== $t) || ($pg && $pg !== $t)) { return; }    // so a consulta desse id
    $query->set('post_status', ['publish', 'draft', 'pending', 'future']);
    suds_planner_widened($query);
});
add_filter('posts_results', function ($posts, $query) {
    $t = suds_planner_preview_target();
    if (!$t || suds_planner_widened() !== $query) { return $posts; }
    $out = [];
    foreach ((array) $posts as $p) {
        if ((int) $p->ID !== $t) { continue; }      // a consulta aberta so devolve o rascunho do codigo
        $p->post_status = 'publish';                // só nesta leitura: o rascunho continua rascunho no banco
        $out[] = $p;
    }
    return $out;
}, 10, 2);
function suds_planner_showing_target() {
    $t = suds_planner_preview_target();
    return $t && is_singular() && (int) get_queried_object_id() === $t;
}
// a previa nao redireciona (o codigo ficaria para tras) nem fica em cache de pagina
add_filter('redirect_canonical', function ($url) {
    return suds_planner_preview_target() ? false : $url;
});
add_action('template_redirect', function () {
    if (!suds_planner_showing_target()) { return; }
    if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); } // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- constante padrao dos plugins de cache
    if (!headers_sent()) {
        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow', true);
        header('Referrer-Policy: strict-origin-when-cross-origin', true);
    }
}, 0);
// ---------- scripts e estilos (assets/): so na previa ----------
// head.js: o token da barra (no fragmento #suds_review=, ou ?suds_review= nos links antigos) sai da barra de endereco
// antes de qualquer outro script da pagina (Analytics, pixel) ler o endereco; fica so na aba (sessionStorage).
// review.js + review.css: a barra de revisao da SUDS, so no rascunho da previa (codigo conferido).
add_action('wp_enqueue_scripts', function () {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- so testa se o link e de previa (codigo conferido depois)
    if (!isset($_GET['suds_preview']) && !isset($_GET['suds_review'])) { return; }
    $t = suds_planner_showing_target() ? suds_planner_preview_target() : 0;
    $dir = plugin_dir_url(__FILE__) . 'assets/';
    wp_enqueue_script('suds-planner-head', $dir . 'head.js', [], SUDS_PLANNER_VERSION, false);
    wp_add_inline_script('suds-planner-head', 'var sudsPlannerHead = ' . wp_json_encode(['key' => $t ? 'suds_review_' . $t : ''], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
    if (!$t) { return; }
    wp_enqueue_style('suds-planner-review', $dir . 'review.css', [], SUDS_PLANNER_VERSION);
    wp_enqueue_script('suds-planner-review', $dir . 'review.js', [], SUDS_PLANNER_VERSION, true);
    wp_add_inline_script('suds-planner-review', 'var sudsPlannerCfg = ' . wp_json_encode(['planner' => suds_planner_url()], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
}, 0);
add_action('wp_head', function () {
    if (suds_planner_showing_target()) { echo "<meta name=\"robots\" content=\"noindex,nofollow\">\n"; }
}, 1);

// ---------- barra de revisão da SUDS (o HTML; estilo e script vem de assets/) ----------
add_action('wp_footer', function () {
    if (!suds_planner_showing_target()) { return; }
    ?>
<div id="suds-bar"><b>Revisão · SUDS Planner</b><span class="muted" id="suds-info">carregando…</span><span class="grow"></span>
  <span class="muted dica">Selecione um trecho do texto para comentar</span>
  <button type="button" id="suds-aprovar" class="ok" disabled>Aprovar</button><button type="button" id="suds-ajustes" class="bad" disabled>Pedir ajustes</button></div>
    <?php
});

// ---------- caixa no editor: comentários do cliente ----------
add_action('add_meta_boxes', function () {
    foreach (['post', 'page'] as $t) {
        add_meta_box('suds_feedback', 'Client comments (SUDS Planner)', function ($post) {
            $items = get_post_meta($post->ID, '_suds_feedback', true);
            if (!is_array($items) || !$items) { echo '<p>Nenhum comentário do cliente ainda.</p>'; return; }
            echo '<ol>';
            foreach ($items as $it) {
                echo '<li><b>' . esc_html($it['autor'] ?? '') . '</b> <small>' . esc_html($it['em'] ?? '') . '</small><br>«<i>' . esc_html($it['trecho'] ?? '') . '</i>»<br>' . esc_html($it['texto'] ?? '') . '</li>';
            }
            echo '</ol>';
        }, $t, 'side', 'high');
    }
});
