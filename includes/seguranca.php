<?php
/**
 * SUDS Planner: segurança (1.9). Pedido do Gustavo em 20/10/2026: proteger os sites dos clientes do SEO hack e do spam
 * sem o peso do All-In-One Security.
 * - Comentários bloqueados por padrão (posts, páginas e mídia): sem formulário, sem envio, sem pingback e sem feed de
 *   comentários; os que já existem somem do site, mas ficam no banco. "Permitir comentários" volta tudo como era.
 *   Avaliações de produto da WooCommerce ficam com a configuração da loja.
 * - Portas de entrada fechadas: tentativas de login limitadas por IP, XML-RPC desligado (fica com o Jetpack), lista de
 *   usuários escondida de quem não entrou, editor de arquivos do painel desligado, PHP bloqueado na pasta de uploads
 *   (.htaccess, Apache e LiteSpeed) e cabeçalhos básicos. Com outro plugin de segurança ativo (AIOS, Wordfence,
 *   Solid...), só a proteção que ele confirma fazer fica com ele (1.9.2, uma por uma; ver suds_planner_seg_decide) e
 *   volta sozinha quando ele é desativado ou a desliga.
 * - Plugins atualizados sozinhos assim que sai a versão nova; o tema, 7 dias depois (a correção de uma versão com erro
 *   costuma sair nesse prazo).
 * - Conferência diária (seguranca-conferencia.php) e spam nos formulários (formularios.php).
 * - REST suds/v1/seguranca (token do Planner, ou administrador logado): o que está ligado, os achados da conferência e
 *   os bloqueios por dia; /conferir roda a conferência agora; /config liga e desliga.
 * Nada disto apaga dado do site. Tudo funciona em qualquer site, com ou sem o token do Planner.
 */
if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/seguranca-conferencia.php';
require_once __DIR__ . '/formularios.php';

// ---------- configuração ----------
function suds_planner_seg_padrao() {
    return ['comentarios_permitir' => false, 'login' => true, 'xmlrpc' => true, 'usuarios' => true, 'editor' => true,
            'uploads_php' => true, 'cabecalhos' => true, 'formularios' => true, 'atualizar_plugins' => true,
            'atualizar_temas' => true, 'tema_espera_dias' => 7];
}

// as proteções de entrada (as que outro plugin de segurança também faz)
function suds_planner_seg_entrada() {
    return ['login', 'xmlrpc', 'usuarios', 'editor', 'uploads_php', 'cabecalhos'];
}

function suds_planner_seg_limpa(array $in) {
    $out = [];
    foreach (suds_planner_seg_padrao() as $k => $p) {
        if (!array_key_exists($k, $in)) { continue; }
        $out[$k] = is_bool($p) ? rest_sanitize_boolean($in[$k]) : min(60, max(0, (int) $in[$k]));
    }
    return $out;
}

function suds_planner_seg_cfg($k = null) {
    $o = get_option('suds_planner_seg', []);
    $c = array_merge(suds_planner_seg_padrao(), suds_planner_seg_limpa(is_array($o) ? $o : []));
    return $k === null ? $c : ($c[$k] ?? null);
}

// grava só o que veio: o que nunca foi escolhido segue o padrão (que pode mudar numa versão nova)
function suds_planner_seg_cfg_grava(array $mudar) {
    $o = get_option('suds_planner_seg', []);
    update_option('suds_planner_seg', array_merge(is_array($o) ? $o : [], suds_planner_seg_limpa($mudar)));
}

// o formulário de Configurações → SUDS Planner (todas as caixas vêm, desmarcada = 0)
function suds_planner_seg_sanitizar($in) {
    $o = get_option('suds_planner_seg', []);
    return array_merge(is_array($o) ? $o : [], suds_planner_seg_limpa(is_array($in) ? $in : []));
}

/*
 * Outro plugin de segurança (1.9.2, auditoria F02): cada proteção de entrada é decidida sozinha. O SUDS só sai da frente
 * de uma proteção quando um plugin ATIVO (instalado e desativado não conta) confirma pela configuração dele que faz
 * aquilo mesmo. Instalado, ativo com o recurso desligado ou sem como confirmar: o SUDS segue com ela (repetir não briga:
 * o bloqueio do XML-RPC, o da lista de usuários e o .htaccess só somam "não"; o cabeçalho só sai se ninguém mandou; a
 * constante do editor só é definida se ninguém definiu).
 *   login       Limit Login Attempts Reloaded, Loginizer, Login LockDown, WPS Limit Login, Limit Login Attempts: ativos,
 *               limitam (é só o que fazem). Wordfence: wfConfig loginSecurityEnabled. AIOS: aiowps_enable_login_lockdown
 *               (aio_wp_security_configs). Solid Security: módulo brute-force ativo.
 *   usuarios    Wordfence: wfConfig loginSec_disableAuthorScan (?author, REST, oEmbed e sitemap). O "users enumeration"
 *               do AIOS só barra o ?author (não a REST): o SUDS segue.
 *   editor      DISALLOW_FILE_EDIT já definido antes do SUDS (wp-config.php ou outro plugin): true vale; false é escolha
 *               do dono no wp-config.php (desligado).
 *   xmlrpc      exceção: o Jetpack (e os plugins com a conexão dele) usa o XML-RPC; o SUDS não bloqueia (desligado).
 *   uploads_php, cabecalhos e o resto: sempre o SUDS.
 * Sucuri (scanner), Defender, Shield, SecuPress, BulletProof, Cerber, MalCare, Jetpack Protect, NinjaFirewall e CleanTalk
 * aparecem como plugin ativo, mas não tiram nenhuma proteção do SUDS (não há como confirmar o que estão fazendo).
 * Estado de cada uma (REST protecoes_estado): ativo (o SUDS faz), delegado (o plugin X faz, confirmado), desligado (pela
 * configuração ou exceção) e desconhecido (o SUDS faria, mas não deu para confirmar que vale: uploads sem o bloco).
 */
function suds_planner_seg_conhecidos() {
    return ['all-in-one-wp-security-and-firewall' => 'All-In-One Security (AIOS)', 'wordfence' => 'Wordfence',
            'better-wp-security' => 'Solid Security', 'ithemes-security-pro' => 'Solid Security Pro', 'sucuri-scanner' => 'Sucuri Security',
            'wp-defender' => 'Defender', 'defender-security' => 'Defender', 'wp-simple-firewall' => 'Shield Security',
            'secupress' => 'SecuPress', 'secupress-pro' => 'SecuPress Pro', 'bulletproof-security' => 'BulletProof Security',
            'wp-cerber' => 'WP Cerber', 'malcare-security' => 'MalCare', 'jetpack-protect' => 'Jetpack Protect',
            'ninjafirewall' => 'NinjaFirewall', 'cleantalk-security' => 'CleanTalk Security'];
}

// plugins que só limitam o login (ativos = limitando)
function suds_planner_seg_so_login() {
    return ['limit-login-attempts-reloaded' => 'Limit Login Attempts Reloaded', 'loginizer' => 'Loginizer', 'login-lockdown' => 'Login LockDown',
            'wps-limit-login' => 'WPS Limit Login', 'limit-login-attempts' => 'Limit Login Attempts'];
}

// slugs dos plugins ativos (no multisite, também os ativos na rede)
function suds_planner_seg_plugins_ativos() {
    $ativos = (array) get_option('active_plugins', []);
    if (is_multisite()) { $ativos = array_merge($ativos, array_keys((array) get_site_option('active_sitewide_plugins', []))); }
    $out = [];
    foreach ($ativos as $p) { $out[(string) strtok((string) $p, '/')] = true; }
    return $out;
}

// o plugin $slug confirma que faz a proteção $k: true, false (desligada nele) ou null (não dá para saber)
function suds_planner_seg_cobre($slug, $k) {
    try {
        if ($k === 'login' && isset(suds_planner_seg_so_login()[$slug])) { return true; }
        if ($slug === 'wordfence' && in_array($k, ['login', 'usuarios'], true)) {
            if (!class_exists('wfConfig') || !is_callable(['wfConfig', 'get'])) { return null; }
            return (bool) call_user_func(['wfConfig', 'get'], $k === 'login' ? 'loginSecurityEnabled' : 'loginSec_disableAuthorScan');
        }
        if ($slug === 'all-in-one-wp-security-and-firewall' && $k === 'login') {
            $c = get_option('aio_wp_security_configs');
            if (!is_array($c) || !array_key_exists('aiowps_enable_login_lockdown', $c)) { return null; }
            return (string) $c['aiowps_enable_login_lockdown'] === '1';
        }
        if (in_array($slug, ['better-wp-security', 'ithemes-security-pro'], true) && $k === 'login') {
            if (!class_exists('ITSEC_Modules') || !is_callable(['ITSEC_Modules', 'is_active'])) { return null; }
            return (bool) call_user_func(['ITSEC_Modules', 'is_active'], 'brute-force');
        }
    } catch (Throwable $x) {
        return null;
    }
    return null;
}

/**
 * A decisão de cada proteção de entrada: ['estado' => ativo|delegado|desligado, 'plugin' => slug, 'nome' => ..., 'motivo' => ...].
 * Sem cache entre mudanças: a chave inclui a configuração e os plugins ativos.
 */
function suds_planner_seg_decide($k) {
    static $memo = [];
    $ativos = suds_planner_seg_plugins_ativos();
    $chave = $k . '|' . md5(serialize([suds_planner_seg_cfg($k), array_keys($ativos), defined('DISALLOW_FILE_EDIT') ? DISALLOW_FILE_EDIT : null,
                                       !empty($GLOBALS['suds_planner_seg_editor_definido'])]));
    if (isset($memo[$chave])) { return $memo[$chave]; }
    $r = ['estado' => 'ativo', 'plugin' => '', 'nome' => 'SUDS Planner', 'motivo' => ''];
    if (!suds_planner_seg_cfg($k)) {
        $r = ['estado' => 'desligado', 'plugin' => '', 'nome' => '', 'motivo' => 'desligada na configuração do SUDS Planner'];
    } elseif ($k === 'xmlrpc' && (defined('JETPACK__VERSION') || class_exists('Jetpack') || class_exists('Automattic\\Jetpack\\Connection\\Manager'))) {
        $r = ['estado' => 'desligado', 'plugin' => 'jetpack', 'nome' => 'Jetpack', 'motivo' => 'o Jetpack usa o XML-RPC para falar com o WordPress.com'];
    } elseif ($k === 'editor' && defined('DISALLOW_FILE_EDIT') && empty($GLOBALS['suds_planner_seg_editor_definido'])) {
        $r = DISALLOW_FILE_EDIT
            ? ['estado' => 'delegado', 'plugin' => '', 'nome' => 'wp-config.php ou outro plugin', 'motivo' => 'DISALLOW_FILE_EDIT já estava definido']
            : ['estado' => 'desligado', 'plugin' => '', 'nome' => 'wp-config.php', 'motivo' => 'DISALLOW_FILE_EDIT definido como false no wp-config.php'];
    } else {
        $nomes = suds_planner_seg_so_login() + suds_planner_seg_conhecidos();
        $sem = [];
        foreach (array_keys($ativos) as $slug) {
            if (!isset($nomes[$slug])) { continue; }
            $c = suds_planner_seg_cobre($slug, $k);
            if ($c === true) {
                $r = ['estado' => 'delegado', 'plugin' => $slug, 'nome' => $nomes[$slug], 'motivo' => 'confirmado na configuração do ' . $nomes[$slug]];
                break;
            }
            if ($c === false) { $sem[] = $nomes[$slug] . ' (desligado nele)'; }
        }
        if ($r['estado'] === 'ativo' && $sem) { $r['motivo'] = 'o SUDS segue: ' . implode(', ', $sem); }
    }
    return $memo[$chave] = $r;
}

// o plugin de segurança (da lista dos conhecidos) que ficou com alguma proteção de entrada; vazio = nenhum
function suds_planner_seg_outro() {
    foreach (suds_planner_seg_entrada() as $k) {
        $d = suds_planner_seg_decide($k);
        if ($d['estado'] === 'delegado' && isset(suds_planner_seg_conhecidos()[$d['plugin']])) { return ['slug' => $d['plugin'], 'nome' => $d['nome']]; }
    }
    return ['slug' => '', 'nome' => ''];
}

// plugin que só limita o login ativo (o limite do SUDS sai do caminho)
function suds_planner_seg_outro_login() {
    $ativos = suds_planner_seg_plugins_ativos();
    foreach (array_keys(suds_planner_seg_so_login()) as $s) {
        if (isset($ativos[$s])) { return $s; }
    }
    return '';
}

// a proteção está ligada de fato no SUDS (escolhida e sem outro plugin confirmado cuidando dela)
function suds_planner_seg_ativa($k) {
    if (!suds_planner_seg_cfg($k)) { return false; }
    if (in_array($k, suds_planner_seg_entrada(), true)) { return suds_planner_seg_decide($k)['estado'] === 'ativo'; }
    return true;
}

// ---------- bloqueios por dia (login errado, formulário e comentário barrados) ----------
function suds_planner_seg_conta($tipo) {
    $b = get_option('suds_planner_seg_bloqueios', []);
    $b = is_array($b) ? $b : [];
    $dia = current_time('Y-m-d');
    $b[$dia][$tipo] = (int) ($b[$dia][$tipo] ?? 0) + 1;
    if (count($b) > 31) {
        ksort($b);
        $b = array_slice($b, -31, null, true);
    }
    update_option('suds_planner_seg_bloqueios', $b, false);
}

// ---------- comentários (bloqueados por padrão) ----------
function suds_planner_seg_comentarios_fechados($post = null) {
    if (suds_planner_seg_cfg('comentarios_permitir')) { return false; }
    // avaliações de produto da WooCommerce: a loja decide
    if ($post && class_exists('WooCommerce') && get_post_type($post) === 'product') { return false; }
    return true;
}
add_filter('comments_open', function ($aberto, $id) { return suds_planner_seg_comentarios_fechados($id) ? false : $aberto; }, 20, 2);
add_filter('pings_open', function ($aberto, $id) { return suds_planner_seg_comentarios_fechados($id) ? false : $aberto; }, 20, 2);
// os que já existem somem do site (ficam no banco e no painel)
add_filter('comments_array', function ($lista, $id) { return !is_admin() && suds_planner_seg_comentarios_fechados($id) ? [] : $lista; }, 20, 2);
add_filter('get_comments_number', function ($n, $id) { return !is_admin() && suds_planner_seg_comentarios_fechados($id) ? 0 : $n; }, 20, 2);
// widget e bloco "Comentários recentes"
add_filter('widget_comments_args', function ($a) {
    if (!suds_planner_seg_comentarios_fechados()) { return $a; }
    if (class_exists('WooCommerce')) { $a['post_type'] = 'product'; } else { $a['post__in'] = [0]; }
    return $a;
}, 20);
// sem a caixa "Discussão" no editor: o tema também deixa de montar a área de comentários
add_action('init', function () {
    if (!suds_planner_seg_comentarios_fechados()) { return; }
    foreach (get_post_types() as $t) {
        if ($t === 'product' && class_exists('WooCommerce')) { continue; }
        if (post_type_supports($t, 'comments')) { remove_post_type_support($t, 'comments'); }
        if (post_type_supports($t, 'trackbacks')) { remove_post_type_support($t, 'trackbacks'); }
    }
}, 100);
add_filter('feed_links_show_comments_feed', function ($mostrar) { return suds_planner_seg_comentarios_fechados() ? false : $mostrar; });
add_action('template_redirect', function () {
    if (is_comment_feed() && suds_planner_seg_comentarios_fechados(is_singular() ? get_queried_object_id() : null)) {
        wp_die(esc_html('Comentários desligados neste site.'), '', ['response' => 404]);
    }
}, 1);
// envio direto (wp-comments-post.php, REST, XML-RPC) num post fechado
add_action('comment_closed', function ($id) {
    if (suds_planner_seg_comentarios_fechados($id)) { suds_planner_seg_conta('comentario'); }
});
add_action('admin_notices', function () {
    if (!suds_planner_seg_comentarios_fechados() || !current_user_can('manage_options')) { return; }
    $s = get_current_screen();
    if (!$s || !in_array($s->id, ['edit-comments', 'options-discussion'], true)) { return; }
    printf('<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
        esc_html('SUDS Planner: os comentários estão desligados. O site não mostra nem aceita comentários; os que já existem continuam guardados aqui.'),
        esc_url(admin_url('options-general.php?page=suds-planner#suds-seg')), esc_html('Para permitir: Configurações → SUDS Planner.'));
});

// ---------- login: 5 tentativas erradas em 15 minutos bloqueiam o IP por 30 ----------
// Só o formulário de login e o XML-RPC: a senha de aplicativo (Planner) não aceita a senha da conta, então não conta.
define('SUDS_PLANNER_SEG_TENTATIVAS', 5);
define('SUDS_PLANNER_SEG_JANELA', 15 * MINUTE_IN_SECONDS);
define('SUDS_PLANNER_SEG_BLOQUEIO', 30 * MINUTE_IN_SECONDS);

function suds_planner_seg_ip_na_faixa($ip, $faixa) {
    list($rede, $bits) = explode('/', $faixa);
    $a = @inet_pton($ip); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- IP malformado vira false
    $b = @inet_pton($rede); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- idem
    if ($a === false || $b === false || strlen($a) !== strlen($b)) { return false; }
    $bits = (int) $bits;
    $bytes = intdiv($bits, 8);
    if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) { return false; }
    $resto = $bits % 8;
    if (!$resto) { return true; }
    $m = chr((0xFF << (8 - $resto)) & 0xFF);
    return (substr($a, $bytes, 1) & $m) === (substr($b, $bytes, 1) & $m);
}

// o IP de quem pediu; atrás do Cloudflare, o que ele repassa (só se o pedido veio mesmo de um IP do Cloudflare)
function suds_planner_seg_ip() {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
    if (!filter_var($ip, FILTER_VALIDATE_IP)) { return ''; }
    $cf = isset($_SERVER['HTTP_CF_CONNECTING_IP']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_CF_CONNECTING_IP'])) : '';
    if ($cf && filter_var($cf, FILTER_VALIDATE_IP)) {
        foreach (['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
                  '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
                  '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32',
                  '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'] as $f) {
            if (suds_planner_seg_ip_na_faixa($ip, $f)) { return $cf; }
        }
    }
    return $ip;
}

function suds_planner_seg_login_chave() {
    $ip = suds_planner_seg_ip();
    return $ip ? 'suds_planner_login_' . md5($ip) : '';
}

// segundos que faltam do bloqueio deste IP (0 = liberado)
function suds_planner_seg_login_falta() {
    $k = suds_planner_seg_login_chave();
    $r = $k ? get_transient($k) : false;
    return is_array($r) && !empty($r['ate']) ? max(0, (int) $r['ate'] - time()) : 0;
}

// depois do usuário e senha do WordPress (prioridade 20): bloqueado, nem a senha certa entra
add_filter('authenticate', function ($user) {
    if (!suds_planner_seg_ativa('login')) { return $user; }
    $falta = suds_planner_seg_login_falta();
    if (!$falta) { return $user; }
    suds_planner_seg_conta('login');
    return new WP_Error('suds_bloqueado', esc_html(sprintf('Muitas tentativas de entrar com senha errada. Tente de novo em %d minutos.', (int) ceil($falta / 60))));
}, 99);
add_action('wp_login_failed', function () {
    if (!suds_planner_seg_ativa('login')) { return; }
    $k = suds_planner_seg_login_chave();
    if (!$k) { return; }
    $r = get_transient($k);
    $r = is_array($r) ? $r : ['n' => 0, 'ate' => 0];
    if (!empty($r['ate']) && $r['ate'] > time()) { return; }   // já bloqueado: contado no authenticate
    $r['n'] = (int) $r['n'] + 1;
    suds_planner_seg_conta('login');
    if ($r['n'] >= SUDS_PLANNER_SEG_TENTATIVAS) {
        set_transient($k, ['n' => $r['n'], 'ate' => time() + SUDS_PLANNER_SEG_BLOQUEIO], SUDS_PLANNER_SEG_BLOQUEIO);
    } else {
        set_transient($k, ['n' => $r['n'], 'ate' => 0], SUDS_PLANNER_SEG_JANELA);
    }
});
add_action('wp_login', function () {
    $k = suds_planner_seg_login_chave();
    if ($k) { delete_transient($k); }
});

// ---------- XML-RPC desligado (velha porta de tentativa de senha e de pingback em massa) ----------
add_action('plugins_loaded', function () {
    if (!defined('XMLRPC_REQUEST') || !XMLRPC_REQUEST || !suds_planner_seg_ativa('xmlrpc')) { return; }
    status_header(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo esc_html('XML-RPC desligado neste site.');
    exit;
}, 1);
add_filter('xmlrpc_enabled', function ($v) { return suds_planner_seg_ativa('xmlrpc') ? false : $v; });
add_filter('wp_headers', function ($h) {
    if (suds_planner_seg_ativa('xmlrpc')) { unset($h['X-Pingback']); }
    return $h;
});
add_action('init', function () {
    if (suds_planner_seg_ativa('xmlrpc')) { remove_action('wp_head', 'rsd_link'); }
});

// ---------- lista de usuários escondida de quem não entrou (o nome de login é metade da senha) ----------
add_action('template_redirect', function () {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só confere se o endereço pede ?author=N
    if (!isset($_GET['author']) || is_user_logged_in() || !suds_planner_seg_ativa('usuarios')) { return; }
    global $wp_query;
    $wp_query->set_404();
    status_header(404);
    nocache_headers();
}, 0);
add_filter('rest_pre_dispatch', function ($res, $server, $req) {
    if ($res !== null || !suds_planner_seg_ativa('usuarios') || is_user_logged_in()) { return $res; }
    if (preg_match('#^/wp/v2/users(/|$)#', (string) $req->get_route())) {
        return new WP_Error('rest_user_cannot_view', 'Sem permissão para listar usuários.', ['status' => 401]);
    }
    return $res;
}, 10, 3);
add_filter('wp_sitemaps_add_provider', function ($p, $nome) { return $nome === 'users' && suds_planner_seg_ativa('usuarios') ? false : $p; }, 10, 2);

// ---------- editor de arquivos do painel desligado (o invasor com uma senha de admin edita PHP por ali) ----------
add_action('plugins_loaded', function () {
    if (suds_planner_seg_ativa('editor') && !defined('DISALLOW_FILE_EDIT')) {
        define('DISALLOW_FILE_EDIT', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- constante padrão do WordPress
        $GLOBALS['suds_planner_seg_editor_definido'] = true;   // quem definiu foi o SUDS (o estado diz "ativo", não "delegado")
    }
}, 1);

// ---------- PHP bloqueado na pasta de uploads (.htaccess; Apache e LiteSpeed) ----------
function suds_planner_seg_uploads_linhas() {
    return ['<FilesMatch "\.(?i:php[0-9]?|phtml|phar|pht|phps)$">', '<IfModule mod_authz_core.c>', 'Require all denied', '</IfModule>',
            '<IfModule !mod_authz_core.c>', 'Order Allow,Deny', 'Deny from all', '</IfModule>', '</FilesMatch>'];
}

// põe ou tira o bloco do SUDS no uploads/.htaccess (o resto do arquivo fica como está); true = bloco no lugar
function suds_planner_seg_uploads($ligar) {
    global $is_apache;
    $up = wp_upload_dir(null, false);
    $dir = isset($up['basedir']) ? (string) $up['basedir'] : '';
    if ($dir === '' || !is_dir($dir)) { return false; }
    $f = trailingslashit($dir) . '.htaccess';
    require_once ABSPATH . 'wp-admin/includes/misc.php';
    $quer = $ligar && $is_apache ? suds_planner_seg_uploads_linhas() : [];
    // o que está no bloco hoje, sem as linhas de explicação que o WordPress põe dentro dele
    $tem = is_file($f) ? array_values(array_filter(extract_from_markers($f, 'SUDS Planner'), function ($l) { return strpos(ltrim($l), '#') !== 0; })) : [];
    if ($tem === $quer) { return (bool) $quer; }
    if (!$quer && !is_file($f)) { return false; }
    if (!wp_is_writable(is_file($f) ? $f : $dir)) { return false; }
    $ok = insert_with_markers($f, 'SUDS Planner', $quer);
    if (!$quer && $ok) {
        // o arquivo era só do SUDS: sem o bloco, sai
        $resto = preg_replace('/# BEGIN SUDS Planner.*# END SUDS Planner/s', '', (string) file_get_contents($f)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- arquivo local
        if (trim((string) $resto) === '') { wp_delete_file($f); }
    }
    return $ok && (bool) $quer;
}

function suds_planner_seg_uploads_confere() {
    $ok = suds_planner_seg_uploads(suds_planner_seg_ativa('uploads_php'));
    update_option('suds_planner_seg_uploads', ['ok' => $ok, 'em' => time()], false);
    return $ok;
}
// uma vez por dia (no painel e na conferência diária) e logo que a configuração muda
add_action('admin_init', function () {
    $u = get_option('suds_planner_seg_uploads');
    if (!is_array($u) || (int) ($u['em'] ?? 0) < time() - DAY_IN_SECONDS) { suds_planner_seg_uploads_confere(); }
});
add_action('update_option_suds_planner_seg', 'suds_planner_seg_uploads_confere');
add_action('add_option_suds_planner_seg', 'suds_planner_seg_uploads_confere');
// outro plugin de segurança ativado ou desativado: o bloco sai ou volta
add_action('activated_plugin', function () { delete_option('suds_planner_seg_uploads'); });
add_action('deactivated_plugin', function () { delete_option('suds_planner_seg_uploads'); });

// ---------- cabeçalhos básicos e a versão do WordPress fora da página ----------
add_action('send_headers', function () {
    if (is_admin() || headers_sent() || !suds_planner_seg_ativa('cabecalhos')) { return; }
    $ja = strtolower(implode("\n", headers_list()));
    foreach (['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'SAMEORIGIN', 'Referrer-Policy' => 'strict-origin-when-cross-origin'] as $k => $v) {
        if (strpos($ja, strtolower($k) . ':') === false) { header($k . ': ' . $v); }
    }
});
add_action('init', function () {
    if (suds_planner_seg_ativa('cabecalhos')) {
        remove_action('wp_head', 'wp_generator');
        add_filter('the_generator', '__return_empty_string');
    }
});

// ---------- atualizações automáticas: plugins na hora, o tema depois de N dias ----------
add_filter('auto_update_plugin', function ($v) { return suds_planner_seg_cfg('atualizar_plugins') ? true : $v; }, 20);
add_filter('auto_update_theme', function ($v, $item) {
    if (!suds_planner_seg_cfg('atualizar_temas')) { return $v; }
    $slug = is_object($item) && isset($item->theme) ? (string) $item->theme : '';
    $nova = is_object($item) && isset($item->new_version) ? (string) $item->new_version : '';
    if ($slug === '' || $nova === '') { return true; }    // tela de Temas, sem versão nova: mostra como automática
    return time() - suds_planner_seg_visto('tema', $slug, $nova) >= (int) suds_planner_seg_cfg('tema_espera_dias') * DAY_IN_SECONDS;
}, 20, 2);

// quando a versão nova de um plugin/tema/WordPress foi vista pela primeira vez (para a espera e para o "desatualizado")
function suds_planner_seg_visto($tipo, $slug, $versao) {
    $v = get_option('suds_planner_seg_visto', []);
    $v = is_array($v) ? $v : [];
    $k = $tipo . ':' . $slug . ':' . $versao;
    if (empty($v[$k])) {
        $v[$k] = time();
        if (count($v) > 300) { asort($v); $v = array_slice($v, -300, null, true); }
        update_option('suds_planner_seg_visto', $v, false);
    }
    return (int) $v[$k];
}

// atualizações que o WordPress já sabe que existem e ainda não foram feitas
function suds_planner_seg_pendentes() {
    $out = [];
    $p = get_site_transient('update_plugins');
    if (is_object($p) && !empty($p->response)) {
        if (!function_exists('get_plugins')) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
        $todos = get_plugins();
        foreach ((array) $p->response as $arq => $r) {
            $r = (object) $r;
            $out[] = ['tipo' => 'plugin', 'slug' => (string) ($r->slug ?? dirname($arq)), 'versao' => (string) ($todos[$arq]['Version'] ?? ''),
                      'nova' => (string) ($r->new_version ?? '')];
        }
    }
    $t = get_site_transient('update_themes');
    if (is_object($t) && !empty($t->response)) {
        foreach ((array) $t->response as $slug => $r) {
            $tema = wp_get_theme($slug);
            $out[] = ['tipo' => 'tema', 'slug' => (string) $slug, 'versao' => (string) $tema->get('Version'), 'nova' => (string) ($r['new_version'] ?? '')];
        }
    }
    $c = get_site_transient('update_core');
    if (is_object($c) && !empty($c->updates)) {
        foreach ((array) $c->updates as $u) {
            if (isset($u->response) && $u->response === 'upgrade') {
                $out[] = ['tipo' => 'core', 'slug' => 'wordpress', 'versao' => get_bloginfo('version'), 'nova' => (string) $u->current];
                break;
            }
        }
    }
    return $out;
}

// ---------- estado (REST e tela) ----------
// true/false por proteção (como na 1.9.1): true = o SUDS está fazendo
function suds_planner_seg_protecoes() {
    $p = [];
    foreach (suds_planner_seg_entrada() as $k) { $p[$k] = suds_planner_seg_ativa($k); }
    // o editor vale pela constante: escolhido e DISALLOW_FILE_EDIT true (do SUDS ou do wp-config.php, como na 1.9.1)
    $p['editor'] = (bool) suds_planner_seg_cfg('editor') && defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT;
    $u = get_option('suds_planner_seg_uploads');
    $p['uploads_php'] = $p['uploads_php'] && is_array($u) && !empty($u['ok']);   // servidor sem .htaccess (Nginx): não há bloco
    $p['comentarios_bloqueados'] = suds_planner_seg_comentarios_fechados();
    $p['formularios'] = suds_planner_seg_ativa('formularios');
    $p['atualizar_plugins'] = (bool) suds_planner_seg_cfg('atualizar_plugins');
    $p['atualizar_temas'] = (bool) suds_planner_seg_cfg('atualizar_temas');
    return $p;
}

// estado de cada proteção de entrada (1.9.2): ativo, delegado (a quem), desligado (por quê) ou desconhecido
function suds_planner_seg_protecoes_estado() {
    $out = [];
    foreach (suds_planner_seg_entrada() as $k) {
        $d = suds_planner_seg_decide($k);
        if ($k === 'uploads_php' && $d['estado'] === 'ativo') {
            $u = get_option('suds_planner_seg_uploads');
            if (!is_array($u) || empty($u['ok'])) {
                $d = ['estado' => 'desconhecido', 'plugin' => '', 'nome' => 'SUDS Planner', 'motivo' => is_array($u)
                    ? 'o bloco do SUDS não está no uploads/.htaccess (servidor sem .htaccess, como o Nginx, ou pasta sem permissão de escrita)'
                    : 'ainda não conferido (o painel ou a conferência diária grava o bloco)'];
            }
        }
        $out[$k] = $d;
    }
    return $out;
}

// os plugins de segurança reconhecidos que estão ativos e o que cada um ficou fazendo no lugar do SUDS
function suds_planner_seg_outros_ativos() {
    $nomes = suds_planner_seg_conhecidos() + suds_planner_seg_so_login();
    $out = [];
    foreach (array_keys(suds_planner_seg_plugins_ativos()) as $slug) {
        if (isset($nomes[$slug])) { $out[$slug] = ['slug' => $slug, 'nome' => $nomes[$slug], 'cuida' => []]; }
    }
    foreach (suds_planner_seg_entrada() as $k) {
        $d = suds_planner_seg_decide($k);
        if ($d['estado'] === 'delegado' && isset($out[$d['plugin']])) { $out[$d['plugin']]['cuida'][] = $k; }
    }
    return array_values($out);
}

function suds_planner_seg_estado() {
    $r = suds_planner_seg_relatorio();
    $b = get_option('suds_planner_seg_bloqueios', []);
    $b = is_array($b) ? $b : [];
    ksort($b);
    $s = suds_planner_seg_situacao();
    return ['ok' => true, 'version' => SUDS_PLANNER_VERSION, 'wp' => get_bloginfo('version'), 'php' => PHP_VERSION,
            'conferido_em' => $r['conferido_em'] ? gmdate('Y-m-d\TH:i:s\Z', (int) $r['conferido_em']) : null,
            'completo' => (bool) $r['completo'], 'duracao_s' => (float) $r['duracao_s'], 'achados' => array_values($r['achados']),
            'administradores' => $r['administradores'], 'protecoes' => suds_planner_seg_protecoes(), 'config' => suds_planner_seg_cfg(),
            'outro_plugin_de_seguranca' => suds_planner_seg_outro()['slug'], 'bloqueios' => (object) $b,
            'atualizacoes_pendentes' => suds_planner_seg_pendentes(),
            // 1.9.2: só campos novos (o Planner 1.9.1 ignora)
            'protecoes_estado' => suds_planner_seg_protecoes_estado(), 'outros_plugins_de_seguranca' => suds_planner_seg_outros_ativos(),
            'situacao' => $s['situacao'], 'andamento' => $s['andamento'], 'nao_examinado' => array_values((array) $r['nao_examinado']),
            // 1.10.2: os conferidos que o Planner mandou (ele compara com os dele e manda de novo se mudou)
            'conferidos' => suds_planner_seg_conferidos_lista()];
}

// ---------- REST suds/v1/seguranca (token do Planner, ou administrador logado) ----------
function suds_planner_seg_pode(WP_REST_Request $req) {
    if (current_user_can('manage_options')) { return true; }
    return suds_planner_check_token($req);
}
add_action('rest_api_init', function () {
    register_rest_route('suds/v1', '/seguranca', ['methods' => 'GET', 'permission_callback' => 'suds_planner_seg_pode',
        'callback' => 'suds_planner_seg_estado']);
    register_rest_route('suds/v1', '/seguranca/conferir', ['methods' => 'POST', 'permission_callback' => 'suds_planner_seg_pode',
        'callback' => function () {
            suds_planner_seg_conferir_agora();
            return suds_planner_seg_estado();
        }]);
    register_rest_route('suds/v1', '/seguranca/arquivo', ['methods' => 'GET', 'permission_callback' => 'suds_planner_seg_pode',
        'callback' => function (WP_REST_Request $req) {
            $r = suds_planner_seg_arquivo((string) $req->get_param('caminho'));
            return $r ?: new WP_Error('suds_arquivo', 'só arquivo apontado pela última conferência', ['status' => 404]);
        }]);
    register_rest_route('suds/v1', '/seguranca/config', ['methods' => 'POST', 'permission_callback' => 'suds_planner_seg_pode',
        'callback' => function (WP_REST_Request $req) {
            $mudar = [];
            foreach (array_keys(suds_planner_seg_padrao()) as $k) {
                if ($req->has_param($k)) { $mudar[$k] = $req->get_param($k); }
            }
            if ($mudar) { suds_planner_seg_cfg_grava($mudar); }
            return ['ok' => true, 'config' => suds_planner_seg_cfg(), 'protecoes' => suds_planner_seg_protecoes(),
                    'protecoes_estado' => suds_planner_seg_protecoes_estado()];
        }]);
    // 1.10.2: os achados que a agência conferiu no Planner (lista inteira: troca a guardada). Só com o token: é decisão
    // da agência, não do administrador do site
    register_rest_route('suds/v1', '/seguranca/conferidos', ['methods' => 'POST', 'permission_callback' => 'suds_planner_check_token',
        'callback' => function (WP_REST_Request $req) {
            $lista = $req->get_param('conferidos');
            if (!is_array($lista)) { return new WP_Error('suds_conferidos', 'mande conferidos: [{id, marca, em, nota}]', ['status' => 400]); }
            suds_planner_seg_conferidos_grava($lista);
            return ['ok' => true, 'conferidos' => suds_planner_seg_conferidos_lista(), 'graves_abertos' => suds_planner_seg_graves_abertos()];
        }]);
});

// ---------- tela: Configurações → SUDS Planner ----------
add_action('admin_init', function () {
    register_setting('suds_planner', 'suds_planner_seg', ['sanitize_callback' => 'suds_planner_seg_sanitizar', 'default' => []]);
});

function suds_planner_seg_caixa($k, $rotulo, $dica = '') {
    printf('<input type="hidden" name="suds_planner_seg[%1$s]" value="0" /><label><input type="checkbox" name="suds_planner_seg[%1$s]" value="1" %2$s /> %3$s</label>%4$s',
        esc_attr($k), checked((bool) suds_planner_seg_cfg($k), true, false), esc_html($rotulo), $dica !== '' ? '<p class="description">' . esc_html($dica) . '</p>' : '');
}

function suds_planner_seg_config_html() {
    $rotulos = ['login' => 'limite de login', 'xmlrpc' => 'XML-RPC', 'usuarios' => 'lista de usuários', 'editor' => 'editor de arquivos',
                'uploads_php' => 'PHP em uploads', 'cabecalhos' => 'cabeçalhos'];
    $fora = [];
    foreach (suds_planner_seg_protecoes_estado() as $k => $d) {
        if ($d['estado'] === 'delegado') { $fora[] = $rotulos[$k] . ': com o ' . $d['nome']; }
        if ($d['estado'] === 'desconhecido') { $fora[] = $rotulos[$k] . ': não confirmado (' . $d['motivo'] . ')'; }
        if ($d['estado'] === 'desligado' && $d['plugin'] !== '') { $fora[] = $rotulos[$k] . ': desligado (' . $d['motivo'] . ')'; }
    }
    ?>
    <h2 id="suds-seg">Segurança</h2>
    <p><?php echo esc_html('Leve: nada disto roda nas páginas do site além de uma checagem rápida. Nenhuma opção apaga dado do site.'); ?></p>
    <?php if ($fora) { echo '<p>' . esc_html('Fora do SUDS Planner agora — ' . implode('; ', $fora) . '. As outras proteções marcadas seguem com o SUDS Planner, mesmo com outro plugin de segurança ativo.') . '</p>'; } ?>
    <table class="form-table" role="presentation">
      <tr><th scope="row">Comentários</th><td><?php suds_planner_seg_caixa('comentarios_permitir', 'Permitir comentários',
        'Desmarcado (padrão), o site não mostra nem aceita comentários, pingbacks ou trackbacks: acaba o spam de comentário. Os que já existem ficam guardados; marcar volta tudo como era.'); ?></td></tr>
      <tr><th scope="row">Entrada no site</th><td>
        <?php suds_planner_seg_caixa('login', 'Limitar tentativas de login', '5 senhas erradas em 15 minutos bloqueiam o IP por 30 minutos.'); ?>
        <?php suds_planner_seg_caixa('xmlrpc', 'Desligar o XML-RPC', 'Porta antiga usada para testar senhas em massa. Fica ligado com o Jetpack.'); ?>
        <?php suds_planner_seg_caixa('usuarios', 'Esconder a lista de usuários', 'Quem não entrou no painel não descobre os nomes de login (?author=1 e /wp-json/wp/v2/users).'); ?>
        <?php suds_planner_seg_caixa('editor', 'Desligar o editor de arquivos do painel', 'Quem descobrir uma senha de administrador não edita o PHP do tema e dos plugins por ali.'); ?>
        <?php suds_planner_seg_caixa('uploads_php', 'Bloquear PHP na pasta de uploads', 'Um arquivo PHP enviado por um formulário ou plugin com falha não roda (Apache e LiteSpeed).'); ?>
        <?php suds_planner_seg_caixa('cabecalhos', 'Cabeçalhos de segurança', 'nosniff, o site só dentro dele mesmo em iframe, e a versão do WordPress fora da página.'); ?>
      </td></tr>
      <tr><th scope="row">Formulários</th><td><?php suds_planner_seg_caixa('formularios', 'Barrar spam nos formulários',
        'Campo invisível, tempo mínimo de preenchimento e conteúdo típico de spam, sem captcha. Envio barrado não vira formulario_enviado no Google Analytics. Elementor, Contact Form 7, WPForms, Gravity Forms, Fluent Forms e Forminator.'); ?></td></tr>
      <tr><th scope="row">Atualizações</th><td>
        <?php suds_planner_seg_caixa('atualizar_plugins', 'Atualizar os plugins sozinho', 'Assim que sai a versão nova. Plugin desatualizado é a porta mais comum do SEO hack.'); ?>
        <?php suds_planner_seg_caixa('atualizar_temas', 'Atualizar o tema sozinho'); ?>
        <label>depois de <input type="number" min="0" max="60" name="suds_planner_seg[tema_espera_dias]" value="<?php echo esc_attr((string) suds_planner_seg_cfg('tema_espera_dias')); ?>" class="small-text" /> dias da versão nova</label>
      </td></tr>
    </table>
    <?php
}
