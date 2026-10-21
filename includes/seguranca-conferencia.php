<?php
/**
 * SUDS Planner: conferência diária de segurança (1.9). Procura o rastro que o SEO hack deixa, sem mexer em nada:
 * - arquivos do WordPress e dos plugins do WordPress.org comparados com as somas oficiais (api.wordpress.org e
 *   downloads.wordpress.org), e PHP a mais dentro deles;
 * - plugin escondido da tela Plugins (o caso da COS em 20/10/2026), plugin fora do WordPress.org, mu-plugins e drop-ins;
 * - código de invasor (eval de texto codificado, execução do que vem no pedido...) nos temas, nos plugins sem somas
 *   oficiais e em qualquer PHP solto; PHP na pasta de uploads; arquivos e pastas estranhos na raiz;
 * - .htaccess que manda só os robôs de busca para outro lugar, auto_prepend_file;
 * - administrador novo; post com link escondido, script ofuscado, termos de spam ou texto em japonês/chinês;
 *   muitos posts publicados de uma vez;
 * - atualização parada há dias.
 * Roda 1x por dia pelo WP-Cron, em etapas de até 20 s (continua 1 minuto depois). O resultado fica em
 * suds_planner_seg_relatorio; a REST suds/v1/seguranca entrega ao Planner e a tela de Configurações mostra.
 */
if (!defined('ABSPATH')) { exit; }

define('SUDS_PLANNER_SEG_PHP', '/\.(php[0-9]?|phtml|phar|pht|phps)$/i');
define('SUDS_PLANNER_SEG_POR_TIPO', 40);     // achados do mesmo tipo além disso viram um "e mais N"

function suds_planner_seg_relatorio() {
    $r = get_option('suds_planner_seg_relatorio', []);
    $r = is_array($r) ? $r : [];
    return array_merge(['conferido_em' => 0, 'completo' => false, 'duracao_s' => 0, 'achados' => [], 'administradores' => [],
                        'admins_desde' => [], 'temas' => []], $r);
}

// ---------- WP-Cron: 1x por dia; uma etapa que não terminou continua 1 minuto depois ----------
add_action('init', function () {
    if (!wp_next_scheduled('suds_planner_seg_diaria')) { wp_schedule_event(time() + 10 * MINUTE_IN_SECONDS, 'daily', 'suds_planner_seg_diaria'); }
});
add_action('suds_planner_seg_diaria', function () { suds_planner_seg_conferir(20, true); });
add_action('suds_planner_seg_continua', function () { suds_planner_seg_conferir(20, false); });
register_deactivation_hook(SUDS_PLANNER_FILE, function () {
    wp_clear_scheduled_hook('suds_planner_seg_diaria');
    wp_clear_scheduled_hook('suds_planner_seg_continua');
    suds_planner_seg_uploads(false);
});

/**
 * Roda a conferência por até $segundos. $do_zero recomeça; senão continua a que parou no meio.
 */
function suds_planner_seg_conferir($segundos, $do_zero = false) {
    $ate = microtime(true) + (int) $segundos;
    if (function_exists('set_time_limit')) { @set_time_limit((int) $segundos + 60); } // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- hospedagem pode bloquear
    $e = get_option('suds_planner_seg_conf');
    if ($do_zero || !is_array($e) || empty($e['passos']) || (int) ($e['inicio'] ?? 0) < time() - DAY_IN_SECONDS) {
        $e = ['inicio' => time(), 'gasto' => 0.0, 'achados' => [], 'mais' => [], 'fila_plugins' => null,
              'passos' => ['core', 'plugins', 'escondidos', 'extras', 'temas', 'uploads', 'raiz', 'config', 'usuarios', 'conteudo', 'atualizacoes']];
    }
    $t0 = microtime(true);
    while ($e['passos'] && microtime(true) < $ate) {
        $f = 'suds_planner_seg_passo_' . $e['passos'][0];
        if ($f($e, $ate)) { array_shift($e['passos']); }
    }
    $e['gasto'] += microtime(true) - $t0;
    if ($e['passos']) {
        update_option('suds_planner_seg_conf', $e, false);
        if (!wp_next_scheduled('suds_planner_seg_continua')) { wp_schedule_single_event(time() + 60, 'suds_planner_seg_continua'); }
        return false;
    }
    // fim: cada achado guarda desde quando aparece
    $antes = suds_planner_seg_relatorio();
    $desde = [];
    foreach ((array) $antes['achados'] as $a) { $desde[$a['id']] = $a['desde'] ?? ''; }
    $agora = gmdate('Y-m-d\TH:i:s\Z');
    foreach ($e['mais'] as $tipo => $n) {
        $e['achados'][$tipo . ':mais'] = ['id' => $tipo . ':mais', 'tipo' => $tipo, 'gravidade' => 'info',
                                          'titulo' => 'E mais itens do mesmo tipo', 'detalhe' => sprintf('+%d', $n)];
    }
    $lista = [];
    foreach ($e['achados'] as $a) {
        $a['desde'] = !empty($desde[$a['id']]) ? $desde[$a['id']] : $agora;
        $lista[] = $a;
    }
    $ordem = ['alta' => 0, 'media' => 1, 'info' => 2];
    usort($lista, function ($a, $b) use ($ordem) { return $ordem[$a['gravidade']] <=> $ordem[$b['gravidade']]; });
    update_option('suds_planner_seg_relatorio', ['conferido_em' => time(), 'completo' => true, 'duracao_s' => round($e['gasto'], 1),
        'achados' => $lista, 'administradores' => $e['administradores'] ?? [], 'admins_desde' => $e['admins_desde'] ?? [],
        'temas' => $e['temas'] ?? []], false);
    delete_option('suds_planner_seg_conf');
    suds_planner_seg_uploads_confere();
    return true;
}

// "Conferir agora" (tela e REST): continua a que está no meio, porque site com WP-Cron parado só avança assim; senão
// começa uma nova. 20 s por chamada: hospedagem lenta corta pedido longo (a Moreflex dava 503).
function suds_planner_seg_conferir_agora($segundos = 20) {
    $e = get_option('suds_planner_seg_conf');
    $meio = is_array($e) && !empty($e['passos']) && (int) ($e['inicio'] ?? 0) > time() - HOUR_IN_SECONDS;
    return suds_planner_seg_conferir($segundos, !$meio);
}

function suds_planner_seg_achado(array &$e, $tipo, $gravidade, $titulo, $detalhe, $arquivo = null) {
    $id = substr($tipo . ':' . $detalhe, 0, 300);
    if (isset($e['achados'][$id])) { return; }
    $n = 0;
    foreach ($e['achados'] as $a) { if ($a['tipo'] === $tipo) { $n++; } }
    if ($n >= SUDS_PLANNER_SEG_POR_TIPO) {
        $e['mais'][$tipo] = (int) ($e['mais'][$tipo] ?? 0) + 1;
        return;
    }
    $a = ['id' => $id, 'tipo' => $tipo, 'gravidade' => $gravidade, 'titulo' => $titulo, 'detalhe' => substr((string) $detalhe, 0, 500)];
    // o arquivo: caminho a partir da raiz, tamanho e data (para conferir sem FTP; o começo dele sai na REST /arquivo)
    if ($arquivo && is_file($arquivo)) {
        $a['arquivo'] = suds_planner_seg_rel(str_replace('\\', '/', (string) $arquivo), ABSPATH);
        $a['tamanho'] = (int) filesize($arquivo);
        $a['modificado'] = gmdate('Y-m-d\\TH:i:s\\Z', (int) filemtime($arquivo));
    }
    $e['achados'][$id] = $a;
}

/**
 * O começo (até 4 KB) de um arquivo que está nos achados da última conferência, como texto: para ver o que é sem FTP e
 * sem executar. Só arquivo que a conferência apontou; null se não for um deles.
 */
function suds_planner_seg_arquivo($caminho) {
    $caminho = (string) $caminho;
    foreach (suds_planner_seg_relatorio()['achados'] as $a) {
        if (empty($a['arquivo']) || $a['arquivo'] !== $caminho || strpos($caminho, '..') !== false) { continue; }
        $f = strpos($caminho, '/') === 0 ? $caminho : ABSPATH . $caminho;
        if (!is_file($f) || !is_readable($f)) { return ['caminho' => $caminho, 'existe' => false]; }
        $h = fopen($f, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- leitura local de no máximo 4 KB
        $txt = $h ? (string) fread($h, 4096) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- idem
        if ($h) { fclose($h); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- idem
        return ['caminho' => $caminho, 'existe' => true, 'tamanho' => (int) filesize($f), 'modificado' => gmdate('Y-m-d\\TH:i:s\\Z', (int) filemtime($f)),
                'inicio' => function_exists('mb_convert_encoding') ? mb_convert_encoding($txt, 'UTF-8', 'UTF-8') : wp_check_invalid_utf8($txt, true)];
    }
    return null;
}

// arquivos de uma pasta (com as subpastas) cujo nome casa com $re; sem seguir atalhos
function suds_planner_seg_arquivos($dir, $re, $limite = 100000) {
    $out = [];
    if (!is_dir($dir)) { return $out; }
    try {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                                            RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($it as $f) {
            if (!$f->isFile() || !preg_match($re, $f->getFilename())) { continue; }
            $out[] = str_replace('\\', '/', $f->getPathname());
            if (count($out) >= $limite) { break; }
        }
    } catch (Exception $x) {
        return $out;
    }
    return $out;
}

function suds_planner_seg_rel($f, $base) {
    $base = rtrim(str_replace('\\', '/', $base), '/') . '/';
    return strpos($f, $base) === 0 ? substr($f, strlen($base)) : $f;
}

function suds_planner_seg_le($f, $max = 3145728) {
    if (!is_file($f) || !is_readable($f)) { return ''; }
    $t = filesize($f);
    if ($t === false || $t > $max) { return ''; }
    return (string) file_get_contents($f); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- arquivo local do site
}

/**
 * Código de invasor num PHP: o motivo, ou ''. Só padrões que código normal não usa.
 */
function suds_planner_seg_assinatura($f) {
    $s = suds_planner_seg_le($f);
    if ($s === '') { return ''; }
    $pad = [
        'eval de texto codificado' => '/\beval\s*\(\s*(base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|rawurldecode|hex2bin|convert_uudecode)\s*\(/i',
        'executa o que vem no pedido' => '/\b(eval|assert|system|exec|passthru|shell_exec|popen|proc_open|pcntl_exec)\s*\(\s*(stripslashes\s*\(\s*)?\$_(POST|GET|REQUEST|COOKIE|SERVER\s*\[\s*[\'"]HTTP_)/i',
        'função montada com o que vem no pedido' => '/\$[a-z_][a-z0-9_]*\s*\(\s*\$_(POST|GET|REQUEST|COOKIE)\s*\[/i',
        'create_function com código de fora' => '/\bcreate_function\s*\([^)]{0,200}(base64_decode|\$_(POST|GET|REQUEST|COOKIE))/i',
        'include de imagem' => '/\b(include|require)(_once)?\s*\(?\s*[\'"][^\'"]{1,300}\.(ico|png|jpe?g|gif|bmp|svg)[\'"]/i',
    ];
    foreach ($pad as $motivo => $re) {
        if (preg_match($re, $s)) { return $motivo; }
    }
    // bloco codificado e texto em hexadecimal: só em arquivo pequeno (biblioteca grande, como o phpseclib, tem os dois de verdade)
    $executa = strlen($s) < 61440 && preg_match('/\beval\s*\(|\bassert\s*\(|\bcreate_function\s*\(|\bgzinflate\s*\(|\bstr_rot13\s*\(/i', $s);
    if ($executa && preg_match('/[\'"][A-Za-z0-9+\/=]{3000,}[\'"]/', $s)) { return 'bloco codificado enorme'; }
    if ($executa && preg_match('/(?:\\\\x[0-9a-fA-F]{2}){12,}/', $s)) { return 'texto em hexadecimal'; }
    return '';
}

// ---------- etapas (true = terminou) ----------
function suds_planner_seg_passo_core(array &$e, $ate) {
    require_once ABSPATH . 'wp-admin/includes/update.php';
    global $wp_version, $wp_local_package;
    $loc = !empty($wp_local_package) ? $wp_local_package : 'en_US';
    $somas = get_core_checksums($wp_version, $loc);
    if ((!is_array($somas) || !$somas) && $loc !== 'en_US') { $somas = get_core_checksums($wp_version, 'en_US'); }
    if (!is_array($somas) || !$somas) {
        suds_planner_seg_achado($e, 'conferencia_incompleta', 'info', 'Não deu para baixar as somas oficiais do WordPress', 'WordPress ' . $wp_version);
        $e['raiz_core'] = [];
        return true;
    }
    $pode_faltar = ['readme.html', 'license.txt', 'licenca.txt', 'leiame.html', 'wp-config-sample.php', 'wp-admin/install.php'];
    $raiz = [];
    foreach ($somas as $arq => $md5) {
        if (strpos($arq, 'wp-content/') === 0) { continue; }
        if (strpos($arq, '/') === false) { $raiz[] = $arq; }
        $f = ABSPATH . $arq;
        if (!file_exists($f)) {
            if (!in_array($arq, $pode_faltar, true)) { suds_planner_seg_achado($e, 'core_faltando', 'media', 'Arquivo do WordPress faltando', $arq); }
            continue;
        }
        if (md5_file($f) !== $md5) { suds_planner_seg_achado($e, 'core_modificado', 'alta', 'Arquivo do WordPress alterado', $arq); }
    }
    foreach (['wp-admin', 'wp-includes'] as $d) {
        foreach (suds_planner_seg_arquivos(ABSPATH . $d, SUDS_PLANNER_SEG_PHP, 20000) as $f) {
            $rel = suds_planner_seg_rel($f, ABSPATH);
            if (isset($somas[$rel])) { continue; }
            $m = suds_planner_seg_assinatura($f);
            suds_planner_seg_achado($e, $m ? 'codigo_suspeito' : 'core_desconhecido', 'alta',
                $m ? 'Código de invasor (' . $m . ')' : 'Arquivo PHP que não é do WordPress', $rel, $f);
        }
    }
    $e['raiz_core'] = $raiz;
    return true;
}

// somas oficiais de um plugin do WordPress.org: lista de arquivos; null = não está lá; false = não deu para saber
function suds_planner_seg_somas_plugin($slug, $versao) {
    $r = wp_remote_get('https://downloads.wordpress.org/plugin-checksums/' . rawurlencode($slug) . '/' . rawurlencode($versao) . '.json', ['timeout' => 10]);
    if (is_wp_error($r)) { return false; }
    $c = (int) wp_remote_retrieve_response_code($r);
    if ($c === 404) { return null; }
    if ($c !== 200) { return false; }
    $j = json_decode((string) wp_remote_retrieve_body($r), true);
    return is_array($j) && !empty($j['files']) && is_array($j['files']) ? $j['files'] : null;
}

function suds_planner_seg_hash_ok($f, $h) {
    if (!empty($h['sha256'])) { return in_array(hash_file('sha256', $f), (array) $h['sha256'], true); }
    if (!empty($h['md5'])) { return in_array(md5_file($f), (array) $h['md5'], true); }
    return true;
}

function suds_planner_seg_passo_plugins(array &$e, $ate) {
    if (!function_exists('get_plugins')) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
    if (!is_array($e['fila_plugins'])) {
        $e['fila_plugins'] = [];
        foreach (get_plugins() as $arq => $d) { $e['fila_plugins'][] = [$arq, (string) $d['Version'], (string) $d['Name'], wp_strip_all_tags((string) $d['Author'])]; }
    }
    while ($e['fila_plugins']) {
        if (microtime(true) > $ate) { return false; }
        list($arq, $ver, $nome, $autor) = array_shift($e['fila_plugins']);
        suds_planner_seg_confere_plugin($e, $arq, $ver, $nome, $autor);
    }
    return true;
}

function suds_planner_seg_confere_plugin(array &$e, $arq, $ver, $nome, $autor) {
    $slug = dirname($arq);
    if ($slug === '.') {      // plugin de um arquivo só (hello.php)
        $m = suds_planner_seg_assinatura(WP_PLUGIN_DIR . '/' . $arq);
        if ($m) { suds_planner_seg_achado($e, 'codigo_suspeito', 'alta', 'Código de invasor (' . $m . ')', 'plugins/' . $arq, WP_PLUGIN_DIR . '/' . $arq); }
        return;
    }
    $dir = WP_PLUGIN_DIR . '/' . $slug;
    $proprio = $slug === dirname(plugin_basename(SUDS_PLANNER_FILE));
    $somas = suds_planner_seg_somas_plugin($slug, $ver);
    if (!is_array($somas)) {
        if ($somas === null && !$proprio) {
            suds_planner_seg_achado($e, 'plugin_fora_do_org', 'info', 'Plugin que não vem do WordPress.org (sem somas oficiais para conferir)',
                sprintf('%s (%s), autor: %s', $nome, trim($slug . ' ' . $ver), $autor !== '' ? $autor : 'sem autor'));
        }
        if ($somas === false) { suds_planner_seg_achado($e, 'conferencia_incompleta', 'info', 'Não deu para baixar as somas oficiais do plugin', $slug . ' ' . $ver); }
        foreach (suds_planner_seg_arquivos($dir, SUDS_PLANNER_SEG_PHP, 8000) as $f) {
            $m = suds_planner_seg_assinatura($f);
            if ($m) { suds_planner_seg_achado($e, 'codigo_suspeito', 'alta', 'Código de invasor (' . $m . ')', 'plugins/' . suds_planner_seg_rel($f, WP_PLUGIN_DIR), $f); }
        }
        return;
    }
    foreach ($somas as $rel => $h) {
        $f = $dir . '/' . $rel;
        if (!is_file($f) || ($proprio && $rel === basename(SUDS_PLANNER_FILE))) { continue; }   // o zip da ficha leva o token no principal
        if (!suds_planner_seg_hash_ok($f, (array) $h)) { suds_planner_seg_achado($e, 'plugin_modificado', 'alta', 'Arquivo de plugin alterado', 'plugins/' . $slug . '/' . $rel, $f); }
    }
    foreach (suds_planner_seg_arquivos($dir, SUDS_PLANNER_SEG_PHP, 8000) as $f) {
        $rel = suds_planner_seg_rel($f, $dir);
        if (isset($somas[$rel])) { continue; }
        $m = suds_planner_seg_assinatura($f);
        if ($m) {
            suds_planner_seg_achado($e, 'codigo_suspeito', 'alta', 'Código de invasor (' . $m . ')', 'plugins/' . $slug . '/' . $rel, $f);
        } else {
            suds_planner_seg_achado($e, 'plugin_arquivo_extra', 'media', 'Arquivo PHP a mais num plugin (não está na versão oficial)', 'plugins/' . $slug . '/' . $rel, $f);
        }
    }
}

// a tela Plugins acabou de montar a lista: o que está instalado e não está nela foi escondido por algum código
add_action('pre_current_active_plugins', function ($mostrados) {
    if (is_multisite() || !current_user_can('activate_plugins')) { return; }
    $esc = array_diff_key(get_plugins(), is_array($mostrados) ? $mostrados : []);
    update_option('suds_planner_seg_escondidos', array_fill_keys(array_keys($esc), time()), false);
});

function suds_planner_seg_passo_escondidos(array &$e, $ate) {
    if (!function_exists('get_plugins')) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
    $todos = get_plugins();
    $vistos = apply_filters('all_plugins', $todos); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- o filtro da tela Plugins, que o código escondido usa
    $esc = array_keys(array_diff_key($todos, is_array($vistos) ? $vistos : []));
    if (!is_multisite()) { $esc = array_merge($esc, array_keys((array) get_option('suds_planner_seg_escondidos', []))); }
    foreach (array_unique($esc) as $arq) {
        if (isset($todos[$arq])) {
            suds_planner_seg_achado($e, 'plugin_escondido', 'alta', 'Plugin escondido da tela Plugins', $arq . ' (' . $todos[$arq]['Name'] . ')');
        }
    }
    foreach ((array) get_option('active_plugins', []) as $arq) {
        if (!isset($todos[$arq])) { suds_planner_seg_achado($e, 'plugin_escondido', 'alta', 'Plugin ativo que não aparece na lista de plugins', (string) $arq); }
    }
    return true;
}

// mu-plugins, drop-ins, PHP solto em wp-content e o wp-config.php
function suds_planner_seg_passo_extras(array &$e, $ate) {
    if (!function_exists('get_mu_plugins')) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
    foreach (get_mu_plugins() as $arq => $d) {
        suds_planner_seg_achado($e, 'mu_plugin', 'info', 'Plugin obrigatório (mu-plugin, roda sempre e não aparece na lista)', 'mu-plugins/' . $arq . ' (' . $d['Name'] . ')');
    }
    foreach (suds_planner_seg_arquivos(WPMU_PLUGIN_DIR, SUDS_PLANNER_SEG_PHP, 3000) as $f) {
        $m = suds_planner_seg_assinatura($f);
        if ($m) { suds_planner_seg_achado($e, 'codigo_suspeito', 'alta', 'Código de invasor (' . $m . ')', 'mu-plugins/' . suds_planner_seg_rel($f, WPMU_PLUGIN_DIR), $f); }
    }
    $dropins = get_dropins();
    foreach ($dropins as $arq => $d) {
        $m = suds_planner_seg_assinatura(WP_CONTENT_DIR . '/' . $arq);
        suds_planner_seg_achado($e, $m ? 'codigo_suspeito' : 'dropin', $m ? 'alta' : 'info',
            $m ? 'Código de invasor (' . $m . ')' : 'Arquivo especial do WordPress (drop-in)', 'wp-content/' . $arq, WP_CONTENT_DIR . '/' . $arq);
    }
    foreach ((array) glob(WP_CONTENT_DIR . '/*') as $f) {
        $n = basename((string) $f);
        if (!is_file($f) || !preg_match(SUDS_PLANNER_SEG_PHP, $n) || $n === 'index.php' || isset($dropins[$n])) { continue; }
        $m = suds_planner_seg_assinatura($f);
        suds_planner_seg_achado($e, $m ? 'codigo_suspeito' : 'raiz_desconhecido', 'alta', $m ? 'Código de invasor (' . $m . ')' : 'Arquivo PHP solto em wp-content', 'wp-content/' . $n, $f);
    }
    foreach ([ABSPATH . 'wp-config.php', dirname(ABSPATH) . '/wp-config.php'] as $f) {
        $m = suds_planner_seg_assinatura($f);
        if ($m) { suds_planner_seg_achado($e, 'codigo_suspeito', 'alta', 'Código de invasor no wp-config.php (' . $m . ')', 'wp-config.php', $f); }
    }
    return true;
}

function suds_planner_seg_passo_temas(array &$e, $ate) {
    $antes = (array) suds_planner_seg_relatorio()['temas'];
    $quando = (int) suds_planner_seg_relatorio()['conferido_em'];
    $e['temas'] = [];
    foreach (wp_get_themes() as $slug => $tema) {
        $ver = (string) $tema->get('Version');
        $e['temas'][$slug] = $ver;
        $dir = $tema->get_stylesheet_directory();
        $mesmo = $quando && isset($antes[$slug]) && $antes[$slug] === $ver;
        foreach (suds_planner_seg_arquivos($dir, SUDS_PLANNER_SEG_PHP, 5000) as $f) {
            $rel = 'themes/' . $slug . '/' . suds_planner_seg_rel($f, $dir);
            $m = suds_planner_seg_assinatura($f);
            if ($m) {
                suds_planner_seg_achado($e, 'codigo_suspeito', 'alta', 'Código de invasor (' . $m . ')', $rel, $f);
            } elseif ($mesmo && (int) filemtime($f) > $quando) {
                suds_planner_seg_achado($e, 'tema_alterado', 'media', 'Arquivo do tema alterado sem atualização do tema', $rel, $f);
            }
        }
    }
    return true;
}

function suds_planner_seg_passo_uploads(array &$e, $ate) {
    $up = wp_upload_dir(null, false);
    $base = isset($up['basedir']) ? (string) $up['basedir'] : '';
    if ($base === '' || !is_dir($base)) { return true; }
    $re = '/(\.(php[0-9]?|phtml|phar|pht|phps|cgi|pl|py|sh|asp|aspx|jsp)$)|(^\.htaccess$)|(^\.user\.ini$)/i';
    foreach (suds_planner_seg_arquivos($base, $re, 5000) as $f) {
        $rel = suds_planner_seg_rel($f, $base);
        $n = basename($f);
        if ($n === '.htaccess' || $n === '.user.ini') {
            if ($rel === '.htaccess') { continue; }     // o do SUDS (bloqueio de PHP)
            // só o que LIGA código; "php_flag engine off", "SetHandler none" e "RemoveHandler" (WPForms, Wordfence) desligam
            $txt = preg_replace('/^\s*(php_(admin_)?flag\s+engine\s+off|SetHandler\s+(none|default-handler)|RemoveHandler\b|RemoveType\b).*$/mi', '', suds_planner_seg_le($f, 65536));
            if (preg_match('/AddHandler|SetHandler|AddType[^\n]*php|php_value|php_(admin_)?flag|auto_prepend_file|auto_append_file/i', (string) $txt)) {
                suds_planner_seg_achado($e, 'htaccess_suspeito', 'alta', 'Configuração que faz a pasta de uploads rodar código', 'uploads/' . $rel, $f);
            }
            continue;
        }
        $s = suds_planner_seg_le($f, 2048);
        // "Silence is golden": index.php vazio ou só com comentário, que alguns plugins (WPForms...) põem nas pastas deles
        if (filesize($f) < 300 && (trim($s) === '' || preg_match('#^\s*<\?php\s*(//[^\n]*\s*|/\*.*?\*/\s*|\#[^\n]*\s*)*(\?>)?\s*$#s', $s))) { continue; }
        // regras do firewall do AIOS (ele as guarda como PHP em uploads/aios/), com o AIOS instalado
        if (strpos($rel, 'aios/') === 0 && is_dir(WP_PLUGIN_DIR . '/all-in-one-wp-security-and-firewall')) { continue; }
        $m = preg_match(SUDS_PLANNER_SEG_PHP, $n) ? suds_planner_seg_assinatura($f) : '';
        suds_planner_seg_achado($e, 'uploads_php', 'alta', $m ? 'Código de invasor na pasta de uploads (' . $m . ')' : 'Arquivo de código na pasta de uploads', 'uploads/' . $rel, $f);
    }
    return true;
}

function suds_planner_seg_passo_raiz(array &$e, $ate) {
    $core = (array) ($e['raiz_core'] ?? []);
    $sabidos = ['wp-config.php', '.htaccess', '.user.ini', 'php.ini', 'robots.txt', 'favicon.ico', 'ads.txt', 'app-ads.txt', 'llms.txt',
                'llms-full.txt', 'humans.txt', 'security.txt', 'sitemap.xml', 'manifest.json', 'site.webmanifest', 'browserconfig.xml',
                'wordfence-waf.php', 'aios-bootstrap.php', 'error_log', 'php_errorlog', '.DS_Store', 'BingSiteAuth.xml', '.maintenance', 'apple-touch-icon.png',
                'apple-app-site-association', 'web.config', 'index.html.bak'];
    $pastas = ['wp-admin', 'wp-includes', 'wp-content', '.well-known', 'cgi-bin'];
    foreach ((array) scandir(ABSPATH) as $n) {
        $n = (string) $n;
        if ($n === '.' || $n === '..' || $n === '') { continue; }
        $f = ABSPATH . $n;
        if (is_dir($f)) {
            if (!in_array($n, $pastas, true)) { suds_planner_seg_achado($e, 'raiz_desconhecido', 'media', 'Pasta que não é do WordPress na raiz do site', $n . '/'); }
            continue;
        }
        if (in_array($n, $core, true) || in_array($n, $sabidos, true)) { continue; }
        if (preg_match('/^google[0-9a-f]{16}\.html$/i', $n)) {
            suds_planner_seg_achado($e, 'raiz_verificacao_google', 'info', 'Verificação do Google Search Console (confira se o dono é da agência ou do cliente)', $n);
            continue;
        }
        if (preg_match('/^(yandex_[0-9a-f]+\.html|pinterest-[0-9a-f]+\.html|[0-9a-z]{20,40}\.txt)$/i', $n)) { continue; }
        if (preg_match(SUDS_PLANNER_SEG_PHP, $n)) {
            $m = suds_planner_seg_assinatura($f);
            suds_planner_seg_achado($e, $m ? 'codigo_suspeito' : 'raiz_desconhecido', 'alta', $m ? 'Código de invasor (' . $m . ')' : 'Arquivo PHP que não é do WordPress na raiz', $n, $f);
        } elseif (preg_match('/\.(html?|shtml)$/i', $n)) {
            suds_planner_seg_achado($e, 'raiz_desconhecido', 'media', 'Página HTML solta na raiz (o SEO hack costuma criar páginas assim)', $n, $f);
        } elseif (preg_match('/\.(sql|zip|tar|gz|tgz|rar|7z|bak|old|wpress)$/i', $n)) {
            suds_planner_seg_achado($e, 'raiz_desconhecido', 'media', 'Backup ou cópia na raiz: qualquer um baixa', $n, $f);
        }
    }
    return true;
}

/**
 * Regras do .htaccess que mandam só os robôs de busca (ou quem vem da busca) para outro site ou para um PHP: o
 * jeito clássico do SEO hack de mostrar spam ao Google e o site normal ao dono.
 */
function suds_planner_seg_htaccess_suspeito($txt, $host) {
    $robo = false;
    $achou = [];
    foreach (preg_split('/\r?\n/', (string) $txt) as $l) {
        $l = trim($l);
        if ($l === '' || $l[0] === '#') { continue; }
        if (preg_match('/^RewriteCond\s+%\{HTTP_(USER_AGENT|REFERER)\}\s+(\S+)/i', $l, $m)) {
            if ($m[2][0] !== '!' && preg_match('/google|bing|yahoo|baidu|yandex|msn|aol|duckduck/i', $m[2])) { $robo = true; }
            continue;
        }
        if (preg_match('/^RewriteCond\s/i', $l)) { continue; }
        if (preg_match('/^RewriteRule\s+\S+\s+(\S+)/i', $l, $m)) {
            $fora = preg_match('#^https?://#i', $m[1]) && stripos($m[1], $host) === false;
            if ($robo && ($fora || preg_match('/\.php/i', $m[1]))) { $achou[] = substr($l, 0, 200); }
        }
        $robo = false;
    }
    return $achou;
}

function suds_planner_seg_passo_config(array &$e, $ate) {
    $host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
    foreach (['.htaccess', '.user.ini', 'php.ini', 'wp-content/.htaccess'] as $n) {
        $txt = suds_planner_seg_le(ABSPATH . $n, 1048576);
        if ($txt === '') { continue; }
        if (preg_match_all('/auto_(prepend|append)_file\s*[= ]\s*["\']?([^"\'\s]+)/i', $txt, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                if (stripos($m[2], 'wordfence-waf.php') !== false || strtolower($m[2]) === 'none') { continue; }
                suds_planner_seg_achado($e, 'prepend', 'alta', 'Código carregado antes de toda página (auto_' . strtolower($m[1]) . '_file)', $n . ': ' . $m[2], ABSPATH . $n);
            }
        }
        if (substr($n, -9) === '.htaccess') {
            foreach (suds_planner_seg_htaccess_suspeito($txt, $host) as $regra) {
                suds_planner_seg_achado($e, 'htaccess_suspeito', 'alta', 'Regra que manda só os robôs de busca para outro lugar', $n . ': ' . $regra, ABSPATH . $n);
            }
        }
    }
    return true;
}

function suds_planner_seg_passo_usuarios(array &$e, $ate) {
    $desde = (array) suds_planner_seg_relatorio()['admins_desde'];
    $e['administradores'] = [];
    $e['admins_desde'] = [];
    foreach (get_users(['role' => 'administrator', 'fields' => ['ID', 'user_login', 'user_registered']]) as $u) {
        $id = (int) $u->ID;
        $criado = (int) strtotime($u->user_registered . ' UTC');
        // visto pela primeira vez: na 1a conferência vale a data de cadastro (os antigos não viram "novos")
        $visto = isset($desde[$id]) ? (int) $desde[$id] : ($desde ? time() : $criado);
        $e['admins_desde'][$id] = $visto;
        $e['administradores'][] = ['id' => $id, 'login' => (string) $u->user_login, 'criado' => gmdate('Y-m-d', $criado)];
        if ($visto > time() - 7 * DAY_IN_SECONDS) {
            suds_planner_seg_achado($e, 'admin_novo', 'alta', 'Administrador novo (confira se é de alguém da equipe)',
                sprintf('%s (cadastro em %s)', $u->user_login, gmdate('d/m/Y', $criado)));
        }
    }
    return true;
}

/**
 * Spam ou código escondido num HTML de post ou opção: o motivo, ou ''.
 */
function suds_planner_seg_spam_texto($html, $host) {
    $html = (string) $html;
    if (preg_match_all('/<(div|span|p|a|section|font)\b[^>]*style\s*=\s*["\'][^"\']*(display\s*:\s*none|visibility\s*:\s*hidden|font-size\s*:\s*0|(left|top)\s*:\s*-\d{3,}px)[^"\']*["\'][^>]*>(.{0,3000}?)<\/\1>/is', $html, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            if (preg_match_all('#<a\b[^>]*href\s*=\s*["\']https?://([^/"\']+)#i', $m[0], $ll)) {
                foreach ($ll[1] as $dom) {
                    if (stripos($dom, $host) === false) { return 'link escondido para ' . strtolower($dom); }
                }
            }
        }
    }
    if (preg_match_all('/<script\b[^>]*>(.*?)<\/script>/is', $html, $ss)) {
        foreach ($ss[1] as $js) {
            if (preg_match('/\beval\s*\(|\batob\s*\(|fromCharCode|document\.write\s*\(\s*unescape|(?:\\\\x[0-9a-f]{2}){10,}/i', $js)) { return 'script ofuscado'; }
        }
    }
    $txt = wp_strip_all_tags($html);
    if (preg_match('/\b(viagra|cialis|levitra|kamagra|casino online|cassino online|online casino|slot gacor|judi online|togel|bet365|payday loans?|replica watches|porn|xxx videos?)\b/i', $txt, $m)) {
        return 'termos de spam: ' . strtolower($m[1]);
    }
    if (!preg_match('/^(ja|zh|ko)/', get_locale()) && preg_match_all('/[\x{3040}-\x{30FF}\x{4E00}-\x{9FFF}]/u', $txt) > 30) { return 'texto em japonês ou chinês'; }
    return '';
}

function suds_planner_seg_passo_conteudo(array &$e, $ate) {
    global $wpdb;
    $host = (string) wp_parse_url(home_url('/'), PHP_URL_HOST);
    $fora = "'revision','nav_menu_item','wp_global_styles','wp_template','wp_template_part','wp_navigation','attachment'";
    $likes = ['%display:none%', '%display: none%', '%visibility:hidden%', '%viagra%', '%cialis%', '%casino%', '%cassino%', '%<script%',
              '%porn%', '%gacor%', '%togel%', '%payday%', '%replica%'];
    $onde = implode(' OR ', array_fill(0, count($likes), 'post_content LIKE %s'));
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- leitura de uma vez por dia; $fora é a lista fixa de tipos daqui e os LIKE vão como parâmetros
    $suspeitos = $wpdb->get_results($wpdb->prepare("SELECT ID, post_title, post_type, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ($fora) AND ($onde) LIMIT 300", $likes));
    $recentes = $wpdb->get_results("SELECT ID, post_title, post_type, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ($fora) ORDER BY post_date_gmt DESC LIMIT 200");
    $em_massa = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ($fora) AND post_date_gmt > %s", gmdate('Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS)));
    $opcoes = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE (option_value LIKE '%<script%' OR option_value LIKE '%display:none%' OR option_value LIKE '%display: none%') AND option_name NOT LIKE '%transient%' LIMIT 300");
    // phpcs:enable
    $vistos = [];
    foreach (array_merge((array) $suspeitos, (array) $recentes) as $p) {
        if (isset($vistos[$p->ID])) { continue; }
        $vistos[$p->ID] = true;
        $m = suds_planner_seg_spam_texto($p->post_content, $host);
        if ($m) { suds_planner_seg_achado($e, 'conteudo_spam', 'alta', 'Spam ou código escondido num post', sprintf('#%d (%s) %s: %s', $p->ID, $p->post_type, wp_strip_all_tags($p->post_title), $m)); }
    }
    if ($em_massa > 30) { suds_planner_seg_achado($e, 'conteudo_spam', 'alta', 'Muitos posts publicados de uma vez', sprintf('%d nos últimos 3 dias', $em_massa)); }
    foreach ((array) $opcoes as $o) {
        $v = maybe_unserialize($o->option_value);
        $partes = [];
        if (is_array($v) || is_object($v)) {
            $v = (array) json_decode((string) wp_json_encode($v), true);
            array_walk_recursive($v, function ($x) use (&$partes) { if (is_string($x)) { $partes[] = $x; } });
        } else {
            $partes[] = (string) $v;
        }
        $m = suds_planner_seg_spam_texto(implode("\n", $partes), $host);
        if ($m && strpos($m, 'termos') !== 0) { suds_planner_seg_achado($e, 'conteudo_spam', 'alta', 'Spam ou código escondido nas opções do site', $o->option_name . ': ' . $m); }
    }
    return true;
}

function suds_planner_seg_passo_atualizacoes(array &$e, $ate) {
    foreach (suds_planner_seg_pendentes() as $p) {
        if ($p['nova'] === '') { continue; }
        $prazo = ($p['tipo'] === 'tema' ? (int) suds_planner_seg_cfg('tema_espera_dias') : 0) + 2;
        if (time() - suds_planner_seg_visto($p['tipo'], $p['slug'], $p['nova']) >= $prazo * DAY_IN_SECONDS) {
            suds_planner_seg_achado($e, 'desatualizado', 'media', 'Atualização parada há dias (sem permissão de escrita ou licença vencida?)',
                sprintf('%s %s %s → %s', $p['tipo'], $p['slug'], $p['versao'], $p['nova']));
        }
    }
    return true;
}

// ---------- tela: o resultado e o "Conferir agora" (fora do formulário das configurações) ----------
add_action('admin_post_suds_planner_seg_conferir', function () {
    if (!current_user_can('manage_options')) { wp_die(esc_html('Sem permissão.'), '', ['response' => 403]); }
    check_admin_referer('suds_planner_seg_conferir');
    suds_planner_seg_conferir_agora();
    wp_safe_redirect(admin_url('options-general.php?page=suds-planner#suds-seg-conferencia'));
    exit;
});

function suds_planner_seg_relatorio_html() {
    $r = suds_planner_seg_relatorio();
    $nomes = ['alta' => 'Grave', 'media' => 'Olhar', 'info' => 'Informação'];
    ?>
    <h2 id="suds-seg-conferencia">Conferência de segurança</h2>
    <p><?php
    if (!$r['conferido_em']) {
        echo esc_html('Ainda não rodou: a primeira conferência sai em alguns minutos, sozinha.');
    } else {
        echo esc_html(sprintf('Última: %s (%s s)%s. Roda sozinha 1x por dia.', wp_date('d/m/Y H:i', (int) $r['conferido_em']), number_format_i18n((float) $r['duracao_s'], 1),
            get_option('suds_planner_seg_conf') ? '; uma nova está em andamento' : ''));
    }
    ?></p>
    <?php if ($r['conferido_em'] && !$r['achados']) { echo '<p><b>' . esc_html('Nada encontrado.') . '</b></p>'; } ?>
    <?php if ($r['achados']) : ?>
      <table class="widefat striped" style="max-width:1100px"><thead><tr><th style="width:110px">Gravidade</th><th>O que é</th><th>Onde</th><th style="width:110px">Desde</th></tr></thead><tbody>
      <?php foreach ($r['achados'] as $a) : ?>
        <tr><td><?php echo esc_html($nomes[$a['gravidade']] ?? $a['gravidade']); ?></td><td><?php echo esc_html($a['titulo']); ?></td>
          <td><code><?php echo esc_html($a['detalhe']); ?></code><?php if (!empty($a['arquivo'])) { echo '<br><small>' . esc_html(sprintf('%s · alterado em %s', size_format((int) $a['tamanho']), wp_date('d/m/Y H:i', (int) strtotime($a['modificado'])))) . '</small>'; } ?></td><td><?php echo esc_html($a['desde'] ? wp_date('d/m/Y', (int) strtotime($a['desde'])) : ''); ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    <?php endif; ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="suds_planner_seg_conferir" />
      <?php wp_nonce_field('suds_planner_seg_conferir'); submit_button('Conferir agora', 'secondary', 'submit', false); ?></form>
    <?php
}

add_action('admin_notices', function () {
    if (!current_user_can('manage_options')) { return; }
    $s = get_current_screen();
    if (!$s || !in_array($s->id, ['dashboard', 'plugins', 'settings_page_suds-planner'], true)) { return; }
    $n = 0;
    foreach (suds_planner_seg_relatorio()['achados'] as $a) { if ($a['gravidade'] === 'alta') { $n++; } }
    if (!$n) { return; }
    printf('<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
        esc_html(sprintf('SUDS Planner: a conferência de segurança encontrou %d %s.', $n, $n === 1 ? 'item grave para olhar' : 'itens graves para olhar')),
        esc_url(admin_url('options-general.php?page=suds-planner#suds-seg-conferencia')), esc_html('Ver'));
});
