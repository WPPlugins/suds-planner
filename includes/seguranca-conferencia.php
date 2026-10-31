<?php
/**
 * SUDS Planner: conferência diária de segurança (1.9). Procura o rastro que o SEO hack deixa, sem mexer em nada:
 * - arquivos do WordPress e dos plugins do WordPress.org comparados com as somas oficiais (api.wordpress.org e
 *   downloads.wordpress.org), e PHP a mais dentro deles; o principal do SUDS Planner também (só as linhas do endereço e
 *   do token que o zip da ficha põe saem antes da soma);
 * - plugin escondido da tela Plugins (o caso da COS em 20/10/2026), plugin fora do WordPress.org, mu-plugins e drop-ins;
 * - código de invasor (eval de texto codificado, execução do que vem no pedido...) nos temas, nos plugins sem somas
 *   oficiais e em qualquer PHP solto; PHP na pasta de uploads; arquivos e pastas estranhos na raiz;
 * - .htaccess que manda só os robôs de busca para outro lugar (ou que faz uploads rodar código), auto_prepend_file;
 * - administrador novo; post com link escondido, script ofuscado, termos de spam ou texto em japonês/chinês;
 *   muitos posts publicados de uma vez;
 * - atualização parada há dias.
 * Roda 1x por dia pelo WP-Cron, em chamadas de até 20 s (continua 1 minuto depois). 1.9.2 (auditoria F05): o prazo é
 * conferido dentro das etapas, a cada arquivo, post ou lote; cada etapa guarda onde parou (pasta, arquivo, plugin, lote do
 * banco) e a chamada seguinte continua dali; o pedido ao WordPress.org nunca espera mais que o que sobra do prazo; uma
 * trava impede duas conferências ao mesmo tempo (a de um processo que morreu vence sozinha). O que não deu para conferir
 * (somas fora do ar, arquivo grande demais, pasta sem leitura, limite de arquivos) aparece como "Parte do site não foi
 * conferida" e a situação fica "incompleta"; etapa que parou com erro deixa a situação "erro".
 * O resultado fica em suds_planner_seg_relatorio; a REST suds/v1/seguranca entrega ao Planner e a tela de Configurações
 * mostra. 1.10.2: o achado que a agência marcou como conferido no Planner (REST suds/v1/seguranca/conferidos, guardado em
 * suds_planner_seg_conferidos) sai do aviso vermelho do painel e fica na tabela como "conferido pela agência", com a nota,
 * enquanto o arquivo for o mesmo (tamanho e data de modificação).
 */
if (!defined('ABSPATH')) { exit; }

define('SUDS_PLANNER_SEG_PHP', '/\.(php[0-9]?|phtml|phar|pht|phps)$/i');
define('SUDS_PLANNER_SEG_POR_TIPO', 40);     // achados do mesmo tipo além disso viram um "e mais N"
define('SUDS_PLANNER_SEG_TRAVA', 'suds_planner_seg_trava');
define('SUDS_PLANNER_SEG_CONFERIDOS_MAX', 200);   // achados conferidos guardados (o Planner guarda até 200 achados)

function suds_planner_seg_relatorio() {
    $r = get_option('suds_planner_seg_relatorio', []);
    $r = is_array($r) ? $r : [];
    return array_merge(['conferido_em' => 0, 'completo' => false, 'duracao_s' => 0, 'achados' => [], 'administradores' => [],
                        'admins_desde' => [], 'temas' => [], 'resultado' => 'concluida', 'nao_examinado' => [], 'erros' => []], $r);
}

// ---------- achados conferidos pela agência no Planner (1.10.2) ----------
// O Planner manda a lista inteira quando a agência marca ou desmarca um achado e a cada conferência; o site só guarda e
// compara. A marca é a do Planner (site_saude._marca): tamanho|modificado do arquivo, vazia em achado sem arquivo.
function suds_planner_seg_marca(array $a) {
    return empty($a['arquivo']) ? '' : (int) ($a['tamanho'] ?? 0) . '|' . (string) ($a['modificado'] ?? '');
}

function suds_planner_seg_conferidos() {
    $c = get_option('suds_planner_seg_conferidos', []);
    return is_array($c) ? $c : [];
}

// o conferido que vale para o achado (mesmo id e mesma marca): o arquivo mudou, o achado volta a contar
function suds_planner_seg_conferido(array $a, array $conferidos) {
    $c = $conferidos[(string) ($a['id'] ?? '')] ?? null;
    return is_array($c) && (string) ($c['marca'] ?? '') === suds_planner_seg_marca($a) ? $c : null;
}

// troca a lista guardada pela que o Planner mandou: [{id, marca, em, nota}], até SUDS_PLANNER_SEG_CONFERIDOS_MAX
function suds_planner_seg_conferidos_grava(array $lista) {
    $out = [];
    foreach ($lista as $c) {
        if (!is_array($c) || !is_string($c['id'] ?? null) || $c['id'] === '') { continue; }
        if (count($out) >= SUDS_PLANNER_SEG_CONFERIDOS_MAX) { break; }
        $out[substr($c['id'], 0, 300)] = ['marca' => substr(sanitize_text_field((string) ($c['marca'] ?? '')), 0, 80),
                                          'em' => substr(sanitize_text_field((string) ($c['em'] ?? '')), 0, 40),
                                          'nota' => mb_substr(sanitize_text_field((string) ($c['nota'] ?? '')), 0, 300)];
    }
    update_option('suds_planner_seg_conferidos', $out, false);
    return $out;
}

// para a REST: a lista como o Planner mandou (ele compara e só manda de novo o que mudou)
function suds_planner_seg_conferidos_lista() {
    $out = [];
    foreach (suds_planner_seg_conferidos() as $id => $c) { $out[] = ['id' => (string) $id] + $c; }
    return $out;
}

// ---------- WP-Cron: 1x por dia; uma conferência que não terminou continua 1 minuto depois ----------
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

// ---------- relógio, prazo e trava ----------
// o relógio da conferência (o teste troca pelo filtro para controlar o tempo)
function suds_planner_seg_relogio() {
    return (float) apply_filters('suds_planner_seg_relogio', microtime(true));
}

function suds_planner_seg_sem_tempo($ate) {
    return suds_planner_seg_relogio() >= (float) $ate;
}

// quanto um pedido ao WordPress.org pode esperar: o que sobra do prazo (menos meio segundo), no máximo 10 s; 0 = não dá
// tempo agora (a etapa para e o pedido sai na próxima chamada, com o prazo inteiro)
function suds_planner_seg_prazo_http($ate) {
    $sobra = (float) $ate - suds_planner_seg_relogio();
    return $sobra < 1.5 ? 0 : min(10.0, $sobra - 0.5);
}

/**
 * Trava da conferência (uma de cada vez): INSERT IGNORE na wp_options é atômico; a trava de um processo que morreu
 * (passou da validade) só é apagada se ainda for a mesma e a vez é tentada de novo. Devolve a trava, ou '' = outra
 * conferência está rodando agora.
 */
function suds_planner_seg_trava_pega($validade) {
    global $wpdb;
    $minha = (time() + (int) $validade) . ':' . bin2hex(random_bytes(8));
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- trava atômica: precisa ir direto ao banco, sem cache
    for ($i = 0; $i < 3; $i++) {
        if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", SUDS_PLANNER_SEG_TRAVA, $minha))) {
            return $minha;
        }
        $atual = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", SUDS_PLANNER_SEG_TRAVA));
        if ($atual !== '' && (int) strtok($atual, ':') > time()) { return ''; }
        if ($atual !== '') {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", SUDS_PLANNER_SEG_TRAVA, $atual));
        }
    }
    // phpcs:enable
    return '';
}

function suds_planner_seg_trava_solta($minha) {
    global $wpdb;
    if ($minha === '') { return; }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a trava só sai se ainda for esta
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", SUDS_PLANNER_SEG_TRAVA, $minha));
}

// alguma conferência rodando agora (trava dentro da validade)
function suds_planner_seg_trava_ativa() {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- idem
    $atual = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", SUDS_PLANNER_SEG_TRAVA));
    return $atual !== '' && (int) strtok($atual, ':') > time();
}

function suds_planner_seg_conf_nova() {
    return ['inicio' => time(), 'gasto' => 0.0, 'achados' => [], 'mais' => [], 'fila_plugins' => null, 'plug' => null, 'cursor' => [],
            'nao_examinado' => [], 'erros' => [],
            'passos' => ['core', 'plugins', 'escondidos', 'extras', 'temas', 'uploads', 'raiz', 'config', 'usuarios', 'conteudo', 'atualizacoes']];
}

/**
 * Roda a conferência por até $segundos. $do_zero recomeça; senão continua a que parou no meio (da etapa, do arquivo ou
 * do lote onde parou). true = terminou; false = falta (continua depois) ou outra está rodando agora.
 */
function suds_planner_seg_conferir($segundos, $do_zero = false) {
    $t0 = suds_planner_seg_relogio();
    $ate = $t0 + max(0.0, (float) $segundos);
    $trava = suds_planner_seg_trava_pega((int) ceil((float) $segundos) + 90);
    if ($trava === '') {
        // o cron e o "Conferir agora" juntos: a que está rodando segue; esta não mexe em nada
        if (!wp_next_scheduled('suds_planner_seg_continua')) { wp_schedule_single_event(time() + 120, 'suds_planner_seg_continua'); }
        return false;
    }
    try {
        if (function_exists('set_time_limit')) { @set_time_limit((int) ceil((float) $segundos) + 60); } // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- hospedagem pode bloquear
        $e = get_option('suds_planner_seg_conf');
        if ($do_zero || !is_array($e) || empty($e['passos']) || (int) ($e['inicio'] ?? 0) < time() - DAY_IN_SECONDS) {
            $e = suds_planner_seg_conf_nova();
        }
        $e += ['gasto' => 0.0, 'achados' => [], 'mais' => [], 'fila_plugins' => null, 'plug' => null, 'cursor' => [], 'nao_examinado' => [], 'erros' => []];
        $gasto = (float) $e['gasto'];
        $agora = $t0;
        while ($e['passos'] && $agora < $ate) {
            $p = (string) $e['passos'][0];
            $f = 'suds_planner_seg_passo_' . $p;
            try {
                $feito = function_exists($f) ? (bool) $f($e, $ate) : true;
            } catch (Throwable $x) {
                // a etapa sai da fila (sem travar as próximas) e fica no relatório como não conferida
                $msg = substr(preg_replace('/\s+/', ' ', $x->getMessage()), 0, 160);
                $e['erros'][] = $p . ': ' . $msg;
                suds_planner_seg_nao_examinado($e, 'Etapa da conferência parou com erro', $p . ': ' . $msg);
                $feito = true;
            }
            $agora = suds_planner_seg_relogio();
            $e['gasto'] = $gasto + ($agora - $t0);
            if ($feito) {
                array_shift($e['passos']);
                unset($e['cursor'][$p]);
                if ($e['passos']) { update_option('suds_planner_seg_conf', $e, false); }   // a posição fica salva a cada etapa
            }
        }
        if ($e['passos']) {
            update_option('suds_planner_seg_conf', $e, false);
            if (!wp_next_scheduled('suds_planner_seg_continua')) { wp_schedule_single_event(time() + 60, 'suds_planner_seg_continua'); }
            return false;
        }
        suds_planner_seg_fecha($e);
        return true;
    } finally {
        suds_planner_seg_trava_solta($trava);
    }
}

// fim da conferência: cada achado guarda desde quando aparece; o relatório diz se ficou algo sem conferir
function suds_planner_seg_fecha(array $e) {
    if (!empty($e['sem_leitura']['n'])) {
        $ex = (array) $e['sem_leitura']['ex'];
        suds_planner_seg_nao_examinado($e, 'Arquivos PHP que não foram lidos (maiores que 3 MB ou sem permissão de leitura)',
            implode(', ', $ex) . ((int) $e['sem_leitura']['n'] > count($ex) ? sprintf(' e mais %d', (int) $e['sem_leitura']['n'] - count($ex)) : ''));
    }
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
    $resultado = !empty($e['erros']) ? 'erro' : (!empty($e['nao_examinado']) ? 'incompleta' : 'concluida');
    update_option('suds_planner_seg_relatorio', ['conferido_em' => time(), 'completo' => true, 'duracao_s' => round((float) $e['gasto'], 1),
        'achados' => $lista, 'administradores' => $e['administradores'] ?? [], 'admins_desde' => $e['admins_desde'] ?? [],
        'temas' => $e['temas'] ?? [], 'resultado' => $resultado, 'nao_examinado' => array_values((array) $e['nao_examinado']),
        'erros' => array_values((array) $e['erros'])], false);
    delete_option('suds_planner_seg_conf');
    delete_option('suds_planner_seg_somas');
    unset($GLOBALS['suds_planner_seg_somas']);
    suds_planner_seg_uploads_confere();
}

// "Conferir agora" (tela e REST): continua a que está no meio, porque site com WP-Cron parado só avança assim; senão
// começa uma nova. 20 s por chamada: hospedagem lenta corta pedido longo (a Moreflex dava 503).
function suds_planner_seg_conferir_agora($segundos = 20) {
    $e = get_option('suds_planner_seg_conf');
    $meio = is_array($e) && !empty($e['passos']) && (int) ($e['inicio'] ?? 0) > time() - HOUR_IN_SECONDS;
    return suds_planner_seg_conferir($segundos, !$meio);
}

/**
 * Situação da conferência para a REST e a tela: em_andamento (começou e não terminou, ou rodando agora), concluida,
 * incompleta (terminou com parte sem conferir), erro (terminou com etapa que parou com erro) ou nao_rodou.
 */
function suds_planner_seg_situacao() {
    $e = get_option('suds_planner_seg_conf');
    $rodando = suds_planner_seg_trava_ativa();
    if (is_array($e) && !empty($e['passos']) && (int) ($e['inicio'] ?? 0) > time() - DAY_IN_SECONDS) {
        return ['situacao' => 'em_andamento', 'andamento' => ['iniciada_em' => gmdate('Y-m-d\TH:i:s\Z', (int) $e['inicio']),
                'etapa' => (string) $e['passos'][0], 'faltam' => array_values((array) $e['passos']), 'gasto_s' => round((float) ($e['gasto'] ?? 0), 1),
                'rodando_agora' => $rodando]];
    }
    if ($rodando) { return ['situacao' => 'em_andamento', 'andamento' => ['rodando_agora' => true]]; }
    $r = suds_planner_seg_relatorio();
    if (!$r['conferido_em']) { return ['situacao' => 'nao_rodou', 'andamento' => null]; }
    return ['situacao' => in_array($r['resultado'], ['concluida', 'incompleta', 'erro'], true) ? $r['resultado'] : 'concluida', 'andamento' => null];
}

function suds_planner_seg_achado(array &$e, $tipo, $gravidade, $titulo, $detalhe, $arquivo = null, array $extra = []) {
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
    foreach ($extra as $k => $v) {
        if (!isset($a[$k])) { $a[$k] = is_string($v) ? substr($v, 0, 500) : $v; }
    }
    $e['achados'][$id] = $a;
}

// o que a conferência não conseguiu olhar: vira um achado informativo e deixa o resultado "incompleta"
function suds_planner_seg_nao_examinado(array &$e, $titulo, $detalhe) {
    $t = $titulo . ': ' . $detalhe;
    if (!isset($e['nao_examinado']) || !is_array($e['nao_examinado'])) { $e['nao_examinado'] = []; }
    if (!in_array($t, $e['nao_examinado'], true) && count($e['nao_examinado']) < 60) { $e['nao_examinado'][] = $t; }
    suds_planner_seg_achado($e, 'conferencia_incompleta', 'info', $titulo, $detalhe);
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

/**
 * Percorre $raiz (com as subpastas, sem seguir atalho de pasta) em ordem alfabética e chama $cada($arquivo) para cada
 * nome que casa com $re. O cursor $c (guardado na conferência) diz a pasta e o arquivo onde parou: a chamada seguinte
 * continua dali. Confere o prazo a cada arquivo e a cada pasta lida. true = terminou (ou chegou a $limite arquivos:
 * $c['cortado']); false = acabou o tempo.
 */
function suds_planner_seg_percorre(&$c, $raiz, $re, $ate, callable $cada, $limite = 0) {
    if (!is_array($c) || !isset($c['pilha'])) {
        $c = ['pilha' => is_dir($raiz) ? [rtrim(str_replace('\\', '/', (string) $raiz), '/')] : [], 'arqs' => [], 'i' => 0, 'n' => 0,
              'cortado' => false, 'ilegiveis' => []];
    }
    while (true) {
        if ($c['i'] < count($c['arqs'])) {
            if ($limite && $c['n'] >= $limite) {
                $c['cortado'] = true;
                return true;
            }
            $f = $c['arqs'][$c['i']];
            $c['i']++;
            $c['n']++;
            $cada($f);
        } else {
            if (!$c['pilha']) { return true; }
            $d = array_pop($c['pilha']);
            $nomes = is_readable($d) ? @scandir($d) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- pasta sem leitura vira aviso no relatório
            $c['arqs'] = [];
            $c['i'] = 0;
            if ($nomes === false) {
                if (count($c['ilegiveis']) < 5) { $c['ilegiveis'][] = $d; }
            } else {
                $subs = [];
                foreach ($nomes as $n) {
                    if ($n === '.' || $n === '..') { continue; }
                    $p = $d . '/' . $n;
                    if (is_dir($p)) {
                        if (!is_link($p)) { $subs[] = $p; }
                    } elseif (preg_match($re, $n) && is_file($p)) {
                        $c['arqs'][] = $p;
                    }
                }
                for ($k = count($subs) - 1; $k >= 0; $k--) { $c['pilha'][] = $subs[$k]; }
            }
        }
        if (suds_planner_seg_sem_tempo($ate)) { return false; }
    }
}

// depois de percorrer uma região: o que ficou de fora vai para o relatório
function suds_planner_seg_percorreu(array &$e, array $c, $onde, $limite) {
    if (!empty($c['cortado'])) {
        suds_planner_seg_nao_examinado($e, 'Região conferida só em parte (limite de arquivos)', sprintf('%s: parou em %d arquivos', $onde, (int) $limite));
    }
    foreach ((array) ($c['ilegiveis'] ?? []) as $d) {
        suds_planner_seg_nao_examinado($e, 'Pasta que não deu para ler', suds_planner_seg_rel((string) $d, ABSPATH));
    }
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
 * Código de invasor num PHP: o motivo, ou ''. Só padrões que código normal não usa. Com $e, o arquivo que não deu para
 * ler (grande demais ou sem permissão) fica anotado para o relatório (não passa como limpo em silêncio).
 */
function suds_planner_seg_assinatura($f, &$e = null) {
    $s = suds_planner_seg_le($f);
    if ($s === '') {
        if (is_array($e) && file_exists($f) && (!is_readable($f) || (int) @filesize($f) > 0)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- arquivo que sumiu no meio
            $e['sem_leitura']['n'] = (int) ($e['sem_leitura']['n'] ?? 0) + 1;
            if (count((array) ($e['sem_leitura']['ex'] ?? [])) < 5) { $e['sem_leitura']['ex'][] = suds_planner_seg_rel(str_replace('\\', '/', (string) $f), ABSPATH); }
        }
        return '';
    }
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

// ---------- domínio do próprio site (1.9.2, auditoria F04) ----------
/**
 * O host de um endereço como o navegador entende: minúsculo, sem usuario:senha@, sem porta e sem o ponto final;
 * "//host/..." vale; barra invertida conta como barra (https://a.test\@b.test vai para a.test); http:host e
 * https:///host também. '' = endereço relativo, âncora, mailto:, tel:, javascript: etc.
 */
function suds_planner_seg_host($url) {
    $u = html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $u = str_replace(["\t", "\r", "\n"], '', trim($u, " \x00..\x1F"));
    $u = str_replace('\\', '/', $u);
    if (strpos($u, '//') === 0) { $u = 'http:' . $u; }
    if (preg_match('#^https?:/*([^/?\#]*)#i', $u, $m)) {
        $aut = $m[1];
    } elseif (preg_match('#^[a-z][a-z0-9+.\-]*://([^/?\#]*)#i', $u, $m)) {
        $aut = $m[1];
    } else {
        return '';
    }
    $at = strrpos($aut, '@');
    if ($at !== false) { $aut = substr($aut, $at + 1); }
    $h = strpos($aut, '[') === 0 ? substr($aut, 0, (int) strpos($aut . ']', ']') + 1) : (string) preg_replace('/:[^:]*$/', '', $aut);
    return strtolower(rtrim(rawurldecode($h), '.'));
}

/**
 * O host é do próprio site: o mesmo host, o par com/sem "www." ou um subdomínio dele, sempre com o ponto na divisa
 * (blog.site.test sim; site.test.outro.example, outrosite.test e site.test@outro.example não). Política: subdomínio do
 * site é do site.
 */
function suds_planner_seg_host_interno($host, $site) {
    $limpa = function ($x) {
        $x = (string) $x;
        return preg_match('#^([a-z][a-z0-9+.\-]*:)?//#i', $x) ? suds_planner_seg_host($x) : suds_planner_seg_host('//' . $x);
    };
    $host = $limpa($host);
    $site = $limpa($site);
    if ($host === '' || $site === '') { return false; }
    $base = strpos($site, 'www.') === 0 ? substr($site, 4) : $site;
    return $host === $base || substr($host, -(strlen($base) + 1)) === '.' . $base;
}

function suds_planner_seg_host_do_site() {
    return suds_planner_seg_host(home_url('/'));
}

// ---------- etapas (true = terminou; false = acabou o tempo, a posição fica em $e) ----------
// somas oficiais do WordPress (o pedido espera no máximo o que sobra do prazo): lista, false = não deu, 'tempo' = não há tempo agora
function suds_planner_seg_somas_core($versao, $local, $ate) {
    $t = suds_planner_seg_prazo_http($ate);
    if (!$t) { return 'tempo'; }
    $url = 'https://api.wordpress.org/core/checksums/1.0/?' . http_build_query(['version' => (string) $versao, 'locale' => (string) $local], '', '&');
    $r = wp_remote_get($url, ['timeout' => $t]);
    if (is_wp_error($r) || (int) wp_remote_retrieve_response_code($r) !== 200) { return false; }
    $j = json_decode((string) wp_remote_retrieve_body($r), true);
    return is_array($j) && !empty($j['checksums']) && is_array($j['checksums']) ? $j['checksums'] : false;
}

/**
 * As somas oficiais da etapa em andamento ficam numa opção à parte (num plugin grande passam de 1 MB; a conferência só
 * guarda a posição). Se a gravação foi recusada pelo banco (max_allowed_packet pequeno), a chamada seguinte baixa de novo
 * e segue da mesma posição, sem recomeçar a conferência.
 */
function suds_planner_seg_somas_guarda($chave, array $somas) {
    foreach ($somas as $rel => $h) {
        if (is_array($h) && !empty($h['sha256'])) { $somas[$rel] = ['sha256' => $h['sha256']]; }   // a sha256 basta
    }
    $GLOBALS['suds_planner_seg_somas'] = ['chave' => $chave, 'somas' => $somas];
    update_option('suds_planner_seg_somas', $GLOBALS['suds_planner_seg_somas'], false);
    return $somas;
}

// null = não está guardada (baixar de novo)
function suds_planner_seg_somas_le($chave) {
    $o = $GLOBALS['suds_planner_seg_somas'] ?? get_option('suds_planner_seg_somas');
    return is_array($o) && ($o['chave'] ?? '') === $chave && is_array($o['somas'] ?? null) ? $o['somas'] : null;
}

function suds_planner_seg_passo_core(array &$e, $ate) {
    if (suds_planner_seg_sem_tempo($ate)) { return false; }
    global $wp_version, $wp_local_package;
    $c = &$e['cursor']['core'];
    if (!is_array($c)) { $c = ['fase' => 'somas', 'local' => !empty($wp_local_package) ? (string) $wp_local_package : 'en_US']; }
    $chave = 'core:' . $wp_version;
    $somas = $c['fase'] === 'somas' || !empty($c['so_assinatura']) ? [] : suds_planner_seg_somas_le($chave);
    if ($somas === null) {
        $c['volta'] = $c['fase'];
        $c['fase'] = 'somas';
    }
    if ($c['fase'] === 'somas') {
        $somas = suds_planner_seg_somas_core($wp_version, $c['local'], $ate);
        if ($somas === 'tempo') { return false; }
        if (!$somas && $c['local'] !== 'en_US') {
            $c['local'] = 'en_US';
            if (suds_planner_seg_sem_tempo($ate)) { return false; }
            $somas = suds_planner_seg_somas_core($wp_version, 'en_US', $ate);
            if ($somas === 'tempo') { return false; }
        }
        if (!is_array($somas) || !$somas) {
            // sem as somas: wp-admin e wp-includes ainda passam pela procura de código de invasor
            suds_planner_seg_nao_examinado($e, 'Não deu para baixar as somas oficiais do WordPress', 'WordPress ' . $wp_version);
            $e['raiz_core'] = [];
            $somas = [];
            $c = ['fase' => 'extras', 'so_assinatura' => true, 'dirs' => ['wp-admin', 'wp-includes'], 'walk' => []];
        } else {
            ksort($somas);
            $raiz = [];
            foreach (array_keys($somas) as $arq) { if (strpos($arq, '/') === false) { $raiz[] = $arq; } }
            $e['raiz_core'] = $raiz;
            $somas = suds_planner_seg_somas_guarda($chave, $somas);
            $c['fase'] = $c['volta'] ?? 'hash';
            unset($c['volta']);
            $c += ['i' => 0];
        }
        if (suds_planner_seg_sem_tempo($ate)) { return false; }
    }
    if ($c['fase'] === 'hash') {
        $pode_faltar = ['readme.html', 'license.txt', 'licenca.txt', 'leiame.html', 'wp-config-sample.php', 'wp-admin/install.php'];
        $arqs = array_keys($somas);
        while ($c['i'] < count($arqs)) {
            $arq = $arqs[$c['i']];
            $c['i']++;
            if (strpos($arq, 'wp-content/') === 0) { continue; }
            $f = ABSPATH . $arq;
            if (!file_exists($f)) {
                if (!in_array($arq, $pode_faltar, true)) { suds_planner_seg_achado($e, 'core_faltando', 'media', 'Arquivo do WordPress faltando', $arq); }
                continue;
            }
            if (md5_file($f) !== $somas[$arq]) { suds_planner_seg_achado($e, 'core_modificado', 'alta', 'Arquivo do WordPress alterado', $arq); }
            if (suds_planner_seg_sem_tempo($ate)) { return false; }
        }
        $c['fase'] = 'extras';
        $c['dirs'] = ['wp-admin', 'wp-includes'];
        $c['walk'] = [];
        if (suds_planner_seg_sem_tempo($ate)) { return false; }
    }
    $so_assinatura = !empty($c['so_assinatura']);
    while ($c['dirs']) {
        $fim = suds_planner_seg_percorre($c['walk'], ABSPATH . $c['dirs'][0], SUDS_PLANNER_SEG_PHP, $ate, function ($f) use (&$e, $somas, $so_assinatura) {
            $rel = suds_planner_seg_rel($f, ABSPATH);
            if (isset($somas[$rel])) { return; }
            $m = suds_planner_seg_assinatura($f, $e);
            if (!$m && $so_assinatura) { return; }
            suds_planner_seg_achado($e, $m ? 'codigo_suspeito' : 'core_desconhecido', 'alta',
                $m ? 'Código de invasor (' . $m . ')' : 'Arquivo PHP que não é do WordPress', $rel, $f);
        }, 20000);
        if (!$fim) { return false; }
        suds_planner_seg_percorreu($e, $c['walk'], $c['dirs'][0], 20000);
        array_shift($c['dirs']);
        $c['walk'] = [];
        if ($c['dirs'] && suds_planner_seg_sem_tempo($ate)) { return false; }
    }
    return true;
}

// somas oficiais de um plugin do WordPress.org: lista de arquivos; null = não está lá; false = não deu para saber
function suds_planner_seg_somas_plugin($slug, $versao, $timeout = 10) {
    $r = wp_remote_get('https://downloads.wordpress.org/plugin-checksums/' . rawurlencode($slug) . '/' . rawurlencode($versao) . '.json', ['timeout' => $timeout]);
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

/**
 * O principal do SUDS Planner baixado na ficha do cliente leva o endereço do Planner e o token logo depois da linha da
 * versão (app/wordpress.py, plugin_zip). Só essas duas linhas, no formato exato que o Planner escreve, saem antes da
 * soma; qualquer outra mudança no arquivo (ou numa dessas linhas) não bate com o oficial.
 */
function suds_planner_seg_principal_sem_token($s) {
    return (string) preg_replace('/^(define\(\'SUDS_PLANNER_VERSION\', \'[0-9.]+\'\);)'
        . '(\ndefined\(\'SUDS_PLANNER_URL\'\) \|\| define\(\'SUDS_PLANNER_URL\', \'https?:\/\/[A-Za-z0-9.\-]+(?::\d{1,5})?(?:\/[A-Za-z0-9._~\-\/]*)?\'\);)?'
        . '(\ndefined\(\'SUDS_PLANNER_TOKEN\'\) \|\| define\(\'SUDS_PLANNER_TOKEN\', \'[A-Za-z0-9_\-]+\'\);)?$/m', '$1', (string) $s, 1);
}

function suds_planner_seg_principal_ok($f, $h) {
    $h = (array) $h;
    if (suds_planner_seg_hash_ok($f, $h)) { return true; }
    $s = suds_planner_seg_le($f, 1048576);
    $limpo = suds_planner_seg_principal_sem_token($s);
    if ($s === '' || $limpo === $s) { return false; }
    if (!empty($h['sha256'])) { return in_array(hash('sha256', $limpo), (array) $h['sha256'], true); }
    return !empty($h['md5']) && in_array(md5($limpo), (array) $h['md5'], true);
}

function suds_planner_seg_passo_plugins(array &$e, $ate) {
    if (suds_planner_seg_sem_tempo($ate)) { return false; }
    if (!function_exists('get_plugins')) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
    if (!isset($e['fila_plugins']) || !is_array($e['fila_plugins'])) {
        $e['fila_plugins'] = [];
        foreach (get_plugins() as $arq => $d) { $e['fila_plugins'][] = [$arq, (string) $d['Version'], (string) $d['Name'], wp_strip_all_tags((string) $d['Author'])]; }
    }
    while (true) {
        if (empty($e['plug'])) {
            if (!$e['fila_plugins']) { return true; }
            list($arq, $ver, $nome, $autor) = array_shift($e['fila_plugins']);
            $e['plug'] = ['arq' => (string) $arq, 'ver' => (string) $ver, 'nome' => (string) $nome, 'autor' => (string) $autor];
        }
        if (!suds_planner_seg_confere_plugin_passo($e, $ate)) { return false; }
        $e['plug'] = null;
        if (!$e['fila_plugins']) { return true; }
        if (suds_planner_seg_sem_tempo($ate)) { return false; }
    }
}

// um plugin inteiro de uma vez (sem prazo): o jeito da 1.9.1, para quem chama de fora
function suds_planner_seg_confere_plugin(array &$e, $arq, $ver, $nome, $autor) {
    $e['plug'] = ['arq' => (string) $arq, 'ver' => (string) $ver, 'nome' => (string) $nome, 'autor' => (string) $autor];
    suds_planner_seg_confere_plugin_passo($e, INF);
    $e['plug'] = null;
}

// o plugin em $e['plug'], de onde parou: somas oficiais -> cada arquivo oficial -> PHP a mais (ou só código de invasor, sem somas)
function suds_planner_seg_confere_plugin_passo(array &$e, $ate) {
    $p = &$e['plug'];
    $slug = dirname($p['arq']);
    if ($slug === '.') {      // plugin de um arquivo só (hello.php)
        $f = WP_PLUGIN_DIR . '/' . $p['arq'];
        $m = suds_planner_seg_assinatura($f, $e);
        if ($m) { suds_planner_seg_achado($e, 'codigo_suspeito', 'alta', 'Código de invasor (' . $m . ')', 'plugins/' . $p['arq'], $f); }
        return true;
    }
    $dir = WP_PLUGIN_DIR . '/' . $slug;
    $proprio = $slug === dirname(plugin_basename(SUDS_PLANNER_FILE));
    $chave = 'plugin:' . $slug . ':' . $p['ver'];
    if (empty($p['fase'])) { $p['fase'] = 'somas'; }
    $somas = in_array($p['fase'], ['hash', 'extras'], true) ? suds_planner_seg_somas_le($chave) : [];
    if ($somas === null) {      // a lista sumiu entre as chamadas: baixa de novo e segue da mesma posição
        $p['volta'] = $p['fase'];
        $p['fase'] = 'somas';
    }
    if ($p['fase'] === 'somas') {
        $t = suds_planner_seg_prazo_http($ate);
        if (!$t) { return false; }
        $somas = suds_planner_seg_somas_plugin($slug, $p['ver'], $t);
        if (is_array($somas)) {
            ksort($somas);
            $somas = suds_planner_seg_somas_guarda($chave, $somas);
            $p += ['i' => 0, 'falta' => ['n' => 0, 'ex' => []], 'walk' => []];
            $p['fase'] = $p['volta'] ?? 'hash';
            unset($p['volta']);
        } else {
            if ($somas === null && !$proprio) {
                suds_planner_seg_achado($e, 'plugin_fora_do_org', 'info', 'Plugin que não vem do WordPress.org (sem somas oficiais para conferir)',
                    sprintf('%s (%s), autor: %s', $p['nome'], trim($slug . ' ' . $p['ver']), $p['autor'] !== '' ? $p['autor'] : 'sem autor'));
            }
            if ($somas === null && $proprio) {
                suds_planner_seg_nao_examinado($e, 'SUDS Planner sem somas oficiais no WordPress.org (conferido só o código de invasor)', $slug . ' ' . $p['ver']);
            }
            if ($somas === false) { suds_planner_seg_nao_examinado($e, 'Não deu para baixar as somas oficiais do plugin', $slug . ' ' . $p['ver']); }
            $somas = [];
            $p['fase'] = 'assinatura';
            $p['walk'] = [];
        }
        if (suds_planner_seg_sem_tempo($ate)) { return false; }
    }
    if ($p['fase'] === 'hash') {
        $rels = array_keys($somas);
        while ($p['i'] < count($rels)) {
            $rel = $rels[$p['i']];
            $p['i']++;
            $f = $dir . '/' . $rel;
            if (!is_file($f)) {
                $p['falta']['n']++;
                if (count($p['falta']['ex']) < 5) { $p['falta']['ex'][] = $rel; }
                continue;
            }
            // o principal do SUDS Planner também: sem as linhas do endereço e do token que o zip da ficha põe
            $ok = $proprio && $rel === basename(SUDS_PLANNER_FILE) ? suds_planner_seg_principal_ok($f, $somas[$rel]) : suds_planner_seg_hash_ok($f, (array) $somas[$rel]);
            if (!$ok) { suds_planner_seg_achado($e, 'plugin_modificado', 'alta', 'Arquivo de plugin alterado', 'plugins/' . $slug . '/' . $rel, $f); }
            if (suds_planner_seg_sem_tempo($ate)) { return false; }
        }
        if ($p['falta']['n']) {
            suds_planner_seg_achado($e, 'plugin_faltando', 'info', 'Arquivo da versão oficial do plugin ausente',
                sprintf('plugins/%s: %s%s', $slug, implode(', ', $p['falta']['ex']), $p['falta']['n'] > count($p['falta']['ex']) ? sprintf(' e mais %d', $p['falta']['n'] - count($p['falta']['ex'])) : ''));
        }
        $p['fase'] = 'extras';
        if (suds_planner_seg_sem_tempo($ate)) { return false; }
    }
    $somas = (array) $somas;
    $com_somas = $p['fase'] === 'extras';
    $fim = suds_planner_seg_percorre($p['walk'], $dir, SUDS_PLANNER_SEG_PHP, $ate, function ($f) use (&$e, $dir, $slug, $somas, $com_somas) {
        $rel = suds_planner_seg_rel($f, $dir);
        if (isset($somas[$rel])) { return; }
        $m = suds_planner_seg_assinatura($f, $e);
        if ($m) {
            suds_planner_seg_achado($e, 'codigo_suspeito', 'alta', 'Código de invasor (' . $m . ')', 'plugins/' . $slug . '/' . $rel, $f);
        } elseif ($com_somas) {
            suds_planner_seg_achado($e, 'plugin_arquivo_extra', 'media', 'Arquivo PHP a mais num plugin (não está na versão oficial)', 'plugins/' . $slug . '/' . $rel, $f);
        }
    }, 8000);
    if (!$fim) { return false; }
    suds_planner_seg_percorreu($e, $p['walk'], 'plugins/' . $slug, 8000);
    return true;
}

// a tela Plugins acabou de montar a lista: o que está instalado e não está nela foi escondido por algum código
add_action('pre_current_active_plugins', function ($mostrados) {
    if (is_multisite() || !current_user_can('activate_plugins')) { return; }
    $esc = array_diff_key(get_plugins(), is_array($mostrados) ? $mostrados : []);
    update_option('suds_planner_seg_escondidos', array_fill_keys(array_keys($esc), time()), false);
});

function suds_planner_seg_passo_escondidos(array &$e, $ate) {
    if (suds_planner_seg_sem_tempo($ate)) { return false; }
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
    if (suds_planner_seg_sem_tempo($ate)) { return false; }
    if (!function_exists('get_mu_plugins')) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
    $c = &$e['cursor']['extras'];
    if (!is_array($c)) { $c = ['fase' => 'mu']; }
    if ($c['fase'] === 'mu') {
        foreach (get_mu_plugins() as $arq => $d) {
            suds_planner_seg_achado($e, 'mu_plugin', 'info', 'Plugin obrigatório (mu-plugin, roda sempre e não aparece na lista)', 'mu-plugins/' . $arq . ' (' . $d['Name'] . ')');
        }
        $c = ['fase' => 'mu_arquivos', 'walk' => []];
        if (suds_planner_seg_sem_tempo($ate)) { return false; }
    }
    if ($c['fase'] === 'mu_arquivos') {
        $fim = suds_planner_seg_percorre($c['walk'], WPMU_PLUGIN_DIR, SUDS_PLANNER_SEG_PHP, $ate, function ($f) use (&$e) {
            $m = suds_planner_seg_assinatura($f, $e);
            if ($m) { suds_planner_seg_achado($e, 'codigo_suspeito', 'alta', 'Código de invasor (' . $m . ')', 'mu-plugins/' . suds_planner_seg_rel($f, WPMU_PLUGIN_DIR), $f); }
        }, 3000);
        if (!$fim) { return false; }
        suds_planner_seg_percorreu($e, $c['walk'], 'mu-plugins', 3000);
        $c = ['fase' => 'resto'];
        if (suds_planner_seg_sem_tempo($ate)) { return false; }
    }
    $dropins = get_dropins();
    foreach ($dropins as $arq => $d) {
        $m = suds_planner_seg_assinatura(WP_CONTENT_DIR . '/' . $arq, $e);
        suds_planner_seg_achado($e, $m ? 'codigo_suspeito' : 'dropin', $m ? 'alta' : 'info',
            $m ? 'Código de invasor (' . $m . ')' : 'Arquivo especial do WordPress (drop-in)', 'wp-content/' . $arq, WP_CONTENT_DIR . '/' . $arq);
    }
    foreach ((array) glob(WP_CONTENT_DIR . '/*') as $f) {
        $n = basename((string) $f);
        if (!is_file($f) || !preg_match(SUDS_PLANNER_SEG_PHP, $n) || $n === 'index.php' || isset($dropins[$n])) { continue; }
        $m = suds_planner_seg_assinatura($f, $e);
        suds_planner_seg_achado($e, $m ? 'codigo_suspeito' : 'raiz_desconhecido', 'alta', $m ? 'Código de invasor (' . $m . ')' : 'Arquivo PHP solto em wp-content', 'wp-content/' . $n, $f);
    }
    foreach ([ABSPATH . 'wp-config.php', dirname(ABSPATH) . '/wp-config.php'] as $f) {
        $m = suds_planner_seg_assinatura($f, $e);
        if ($m) { suds_planner_seg_achado($e, 'codigo_suspeito', 'alta', 'Código de invasor no wp-config.php (' . $m . ')', 'wp-config.php', $f); }
    }
    return true;
}

function suds_planner_seg_passo_temas(array &$e, $ate) {
    if (suds_planner_seg_sem_tempo($ate)) { return false; }
    $antes = (array) suds_planner_seg_relatorio()['temas'];
    $quando = (int) suds_planner_seg_relatorio()['conferido_em'];
    $c = &$e['cursor']['temas'];
    if (!is_array($c)) {
        $c = ['fila' => [], 'walk' => []];
        $e['temas'] = [];
        foreach (wp_get_themes() as $slug => $tema) {
            $ver = (string) $tema->get('Version');
            $e['temas'][$slug] = $ver;
            $c['fila'][] = [(string) $slug, (string) $tema->get_stylesheet_directory(), $ver];
        }
    }
    while ($c['fila']) {
        list($slug, $dir, $ver) = $c['fila'][0];
        $mesmo = $quando && isset($antes[$slug]) && $antes[$slug] === $ver;
        $fim = suds_planner_seg_percorre($c['walk'], $dir, SUDS_PLANNER_SEG_PHP, $ate, function ($f) use (&$e, $slug, $dir, $mesmo, $quando) {
            $rel = 'themes/' . $slug . '/' . suds_planner_seg_rel($f, $dir);
            $m = suds_planner_seg_assinatura($f, $e);
            if ($m) {
                suds_planner_seg_achado($e, 'codigo_suspeito', 'alta', 'Código de invasor (' . $m . ')', $rel, $f);
            } elseif ($mesmo && (int) filemtime($f) > $quando) {
                suds_planner_seg_achado($e, 'tema_alterado', 'media', 'Arquivo do tema alterado sem atualização do tema', $rel, $f);
            }
        }, 5000);
        if (!$fim) { return false; }
        suds_planner_seg_percorreu($e, $c['walk'], 'themes/' . $slug, 5000);
        array_shift($c['fila']);
        $c['walk'] = [];
        if ($c['fila'] && suds_planner_seg_sem_tempo($ate)) { return false; }
    }
    return true;
}

// ---------- pasta de uploads (1.9.2, auditoria F03: nada de pasta inteira ou arquivo inteiro sem olhar) ----------
/**
 * Linhas de um .htaccess (ou .user.ini) da pasta de uploads que ligam código ou liberam PHP de novo. Desligam (e passam):
 * "php_flag engine off/0", "SetHandler none/default-handler", RemoveHandler/RemoveType, negar acesso, X-Robots-Tag (WPForms,
 * Sucuri) e o "AddHandler cgi-script ..." do Wordfence quando o arquivo tem "Options -ExecCGI" e nada liga o ExecCGI.
 */
function suds_planner_seg_htaccess_uploads($txt) {
    $txt = (string) $txt;
    $liga_cgi = (bool) preg_match('/^\s*Options\b[^\n]*(?<!-)\bExecCGI\b/mi', $txt);
    $sem_cgi = !$liga_cgi && preg_match('/^\s*Options\b[^\n]*-ExecCGI\b/mi', $txt);
    $ruins = [];
    $em_php = false;    // dentro de <Files>/<FilesMatch> que pega PHP
    foreach (preg_split('/\r?\n/', $txt) as $l) {
        $l = trim($l);
        if ($l === '' || $l[0] === '#' || $l[0] === ';') { continue; }
        if (preg_match('/^<(Files|FilesMatch)\b(.*)>$/i', $l, $m)) { $em_php = (bool) preg_match('/ph(p|tml|ar|t)|\*/i', $m[2]); continue; }
        if (preg_match('/^<\/(Files|FilesMatch)\s*>/i', $l)) { $em_php = false; continue; }
        if (preg_match('/^php_(admin_)?flag\s+engine\s+(off|0|false)\s*$/i', $l)
            || preg_match('/^SetHandler\s+(none|default-handler)\s*$/i', $l)
            || preg_match('/^(RemoveHandler|RemoveType)\b/i', $l)
            || ($sem_cgi && preg_match('/^AddHandler\s+cgi-script\b/i', $l))) {
            continue;
        }
        if (preg_match('/^(AddHandler|SetHandler|ForceType|Action|php_value|php_admin_value|php_flag|php_admin_flag)\b/i', $l)
            || preg_match('/^AddType\b.*(php|phtml|phar|x-httpd)/i', $l)
            || preg_match('/^AddOutputFilter\b.*\bINCLUDES\b/i', $l)
            || preg_match('/^Options\b.*(?<!-)\b(ExecCGI|Includes)\b/i', $l)
            || (preg_match('/auto_(prepend|append)_file/i', $l) && !preg_match('/auto_(prepend|append)_file\s*[= ]\s*["\']?none\b/i', $l))
            || preg_match('/^engine\s*=\s*(on|1|true)\b/i', $l)
            || ($em_php && preg_match('/^(Require\s+all\s+granted|Allow\s+from\s+all|Satisfy\s+any)\b/i', $l))) {
            $ruins[] = substr($l, 0, 200);
        }
    }
    return $ruins;
}

// o uploads/.htaccess sem o bloco do SUDS, quando o bloco é exatamente o que o SUDS escreve (fora os comentários do
// WordPress); bloco mexido fica e é conferido como o resto do arquivo
function suds_planner_seg_sem_bloco_suds($txt) {
    return (string) preg_replace_callback('/^# BEGIN SUDS Planner[ \t]*\r?$(.*?)^# END SUDS Planner[ \t]*\r?$/ms', function ($m) {
        $linhas = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $m[1])), function ($l) { return $l !== '' && $l[0] !== '#'; }));
        return $linhas === suds_planner_seg_uploads_linhas() ? '' : $m[0];
    }, (string) $txt);
}

/**
 * Os dois arquivos que o firewall do AIOS guarda em uploads/aios/firewall-rules/ (settings.php e allowlist.php): começam
 * com "<?php __halt_compiler();" (o PHP para ali; o resto é dado, nunca roda) e o resto é o comentário do AIOS mais o JSON
 * das regras ou a lista de IPs liberados. Vale com o AIOS ativo, desativado ou só com a pasta: contam o nome e o
 * conteúdo. Qualquer outro arquivo em uploads/aios é conferido como os demais.
 */
function suds_planner_seg_aios_benigno($rel, $f) {
    $tipos = ['aios/firewall-rules/settings.php' => 'json', 'aios/firewall-rules/allowlist.php' => 'ips'];
    if (!isset($tipos[$rel])) { return false; }
    $s = suds_planner_seg_le($f, 1048576);
    $inicio = '<?php __halt_compiler();';
    if (strpos($s, $inicio) !== 0) { return false; }
    $resto = ltrim(substr($s, strlen($inicio)));
    if (strpos($resto, '/*') === 0) {
        $fim = strpos($resto, '*/');
        if ($fim === false) { return false; }
        $resto = trim(substr($resto, $fim + 2));
    }
    if ($tipos[$rel] === 'json') { return $resto === '' || is_array(json_decode($resto, true)); }
    return (bool) preg_match('/^[0-9A-Fa-f.:\/*,\s\-]*$/', $resto);
}

function suds_planner_seg_confere_upload(array &$e, $f, $base, $host) {
    $rel = suds_planner_seg_rel($f, $base);
    $n = basename($f);
    if ($n === '.htaccess' || $n === '.user.ini') {
        $txt = suds_planner_seg_le($f, 262144);
        if ($txt === '' && (int) @filesize($f) > 0) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- arquivo que sumiu no meio
            suds_planner_seg_nao_examinado($e, 'Configuração da pasta de uploads que não deu para ler (grande demais ou sem permissão)', 'uploads/' . $rel);
            return;
        }
        // o da raiz de uploads: o bloco do SUDS sai; o resto (WPForms, Wordfence, Sucuri, regra posta por outro) é conferido
        if ($rel === '.htaccess') { $txt = suds_planner_seg_sem_bloco_suds($txt); }
        $ruins = suds_planner_seg_htaccess_uploads($txt);
        if ($ruins) {
            suds_planner_seg_achado($e, 'htaccess_suspeito', 'alta', 'Configuração que faz a pasta de uploads rodar código', 'uploads/' . $rel, $f,
                ['trecho' => implode(' | ', array_slice($ruins, 0, 3))]);
        }
        if ($n === '.htaccess') {
            foreach (suds_planner_seg_htaccess_suspeito($txt, $host) as $regra) {
                suds_planner_seg_achado($e, 'htaccess_suspeito', 'alta', 'Regra que manda só os robôs de busca para outro lugar', 'uploads/' . $rel . ': ' . $regra, $f);
            }
        }
        return;
    }
    $s = suds_planner_seg_le($f, 2048);
    // "Silence is golden": index.php vazio ou só com comentário, que alguns plugins (WPForms...) põem nas pastas deles; só
    // com esse nome e sem nada de invasor nem no comentário (1.9.2: outro nome, ou marcador comentado, aparece)
    if (strtolower($n) === 'index.php' && filesize($f) < 300 && (trim($s) === '' || preg_match('#^\s*<\?php\s*(//[^\n]*\s*|/\*.*?\*/\s*|\#[^\n]*\s*)*(\?>)?\s*$#s', $s))
        && suds_planner_seg_assinatura($f) === '') { return; }
    // as regras do firewall do AIOS (só os dois arquivos dele, e só com o conteúdo dele)
    if (suds_planner_seg_aios_benigno($rel, $f)) { return; }
    $m = preg_match(SUDS_PLANNER_SEG_PHP, $n) ? suds_planner_seg_assinatura($f, $e) : '';
    suds_planner_seg_achado($e, 'uploads_php', 'alta', $m ? 'Código de invasor na pasta de uploads (' . $m . ')' : 'Arquivo de código na pasta de uploads', 'uploads/' . $rel, $f);
}

function suds_planner_seg_passo_uploads(array &$e, $ate) {
    if (suds_planner_seg_sem_tempo($ate)) { return false; }
    $up = wp_upload_dir(null, false);
    $base = isset($up['basedir']) ? (string) $up['basedir'] : '';
    if ($base === '' || !is_dir($base)) { return true; }
    $re = '/(\.(php[0-9]?|phtml|phar|pht|phps|cgi|pl|py|sh|asp|aspx|jsp)$)|(^\.htaccess$)|(^\.user\.ini$)/i';
    $host = suds_planner_seg_host_do_site();
    $c = &$e['cursor']['uploads'];
    $fim = suds_planner_seg_percorre($c, $base, $re, $ate, function ($f) use (&$e, $base, $host) {
        suds_planner_seg_confere_upload($e, $f, $base, $host);
    }, 5000);
    if (!$fim) { return false; }
    suds_planner_seg_percorreu($e, $c, 'uploads', 5000);
    return true;
}

function suds_planner_seg_raiz_item(array &$e, $n, array $core) {
    $sabidos = ['wp-config.php', '.htaccess', '.user.ini', 'php.ini', 'robots.txt', 'favicon.ico', 'ads.txt', 'app-ads.txt', 'llms.txt',
                'llms-full.txt', 'humans.txt', 'security.txt', 'sitemap.xml', 'manifest.json', 'site.webmanifest', 'browserconfig.xml',
                'wordfence-waf.php', 'aios-bootstrap.php', 'error_log', 'php_errorlog', '.DS_Store', 'BingSiteAuth.xml', '.maintenance', 'apple-touch-icon.png',
                'apple-app-site-association', 'web.config', 'index.html.bak'];
    $pastas = ['wp-admin', 'wp-includes', 'wp-content', '.well-known', 'cgi-bin'];
    $f = ABSPATH . $n;
    if (is_dir($f)) {
        if (!in_array($n, $pastas, true)) { suds_planner_seg_achado($e, 'raiz_desconhecido', 'media', 'Pasta que não é do WordPress na raiz do site', $n . '/'); }
        return;
    }
    if (in_array($n, $core, true) || in_array($n, $sabidos, true)) { return; }
    // sem as somas oficiais (o WordPress.org não respondeu, já listado em "não examinado"): os arquivos de sempre da raiz
    // do WordPress não viram alarme por existir; só código de invasor neles conta (1.9.2)
    $padrao = ['index.php', 'wp-activate.php', 'wp-blog-header.php', 'wp-comments-post.php', 'wp-config-sample.php', 'wp-cron.php',
               'wp-links-opml.php', 'wp-load.php', 'wp-login.php', 'wp-mail.php', 'wp-settings.php', 'wp-signup.php', 'wp-trackback.php',
               'xmlrpc.php', 'license.txt', 'readme.html', 'leiame.html', 'liesmich.html'];
    if (!$core && in_array($n, $padrao, true)) {
        $m = preg_match(SUDS_PLANNER_SEG_PHP, $n) ? suds_planner_seg_assinatura($f, $e) : '';
        if ($m) { suds_planner_seg_achado($e, 'codigo_suspeito', 'alta', 'Código de invasor (' . $m . ')', $n, $f); }
        return;
    }
    if (preg_match('/^google[0-9a-f]{16}\.html$/i', $n)) {
        suds_planner_seg_achado($e, 'raiz_verificacao_google', 'info', 'Verificação do Google Search Console (confira se o dono é da agência ou do cliente)', $n);
        return;
    }
    if (preg_match('/^(yandex_[0-9a-f]+\.html|pinterest-[0-9a-f]+\.html|[0-9a-z]{20,40}\.txt)$/i', $n)) { return; }
    if (preg_match(SUDS_PLANNER_SEG_PHP, $n)) {
        $m = suds_planner_seg_assinatura($f, $e);
        suds_planner_seg_achado($e, $m ? 'codigo_suspeito' : 'raiz_desconhecido', 'alta', $m ? 'Código de invasor (' . $m . ')' : 'Arquivo PHP que não é do WordPress na raiz', $n, $f);
    } elseif (preg_match('/\.(html?|shtml)$/i', $n)) {
        suds_planner_seg_achado($e, 'raiz_desconhecido', 'media', 'Página HTML solta na raiz (o SEO hack costuma criar páginas assim)', $n, $f);
    } elseif (preg_match('/\.(sql|zip|tar|gz|tgz|rar|7z|bak|old|wpress)$/i', $n)) {
        suds_planner_seg_achado($e, 'raiz_desconhecido', 'media', 'Backup ou cópia na raiz: qualquer um baixa', $n, $f);
    }
}

// a raiz do site em ordem alfabética; o cursor é o último nome conferido
function suds_planner_seg_passo_raiz(array &$e, $ate) {
    if (suds_planner_seg_sem_tempo($ate)) { return false; }
    $core = (array) ($e['raiz_core'] ?? []);
    $c = &$e['cursor']['raiz'];
    $depois = is_array($c) ? (string) ($c['ultimo'] ?? '') : '';
    $nomes = (array) scandir(ABSPATH);
    sort($nomes, SORT_STRING);
    foreach ($nomes as $n) {
        $n = (string) $n;
        if ($n === '.' || $n === '..' || $n === '' || ($depois !== '' && strcmp($n, $depois) <= 0)) { continue; }
        suds_planner_seg_raiz_item($e, $n, $core);
        $c = ['ultimo' => $n];
        if (suds_planner_seg_sem_tempo($ate)) { return false; }
    }
    return true;
}

/**
 * Regras do .htaccess que mandam só os robôs de busca (ou quem vem da busca) para outro site ou para um PHP: o
 * jeito clássico do SEO hack de mostrar spam ao Google e o site normal ao dono. "Outro site" = host que não é o do site
 * nem subdomínio dele (suds_planner_seg_host_interno), lido como o navegador lê.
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
            $alvo = str_replace('\\', '/', str_ireplace(['%{HTTP_HOST}', '%{SERVER_NAME}'], (string) $host, $m[1]));
            $h = preg_match('#^([a-z][a-z0-9+.\-]*:|//)#i', $alvo) ? suds_planner_seg_host($alvo) : '';
            $fora = $h !== '' && !suds_planner_seg_host_interno($h, $host);
            if ($robo && ($fora || preg_match('/\.php/i', $m[1]))) { $achou[] = substr($l, 0, 200); }
        }
        $robo = false;
    }
    return $achou;
}

function suds_planner_seg_passo_config(array &$e, $ate) {
    if (suds_planner_seg_sem_tempo($ate)) { return false; }
    $host = suds_planner_seg_host_do_site();
    foreach (['.htaccess', '.user.ini', 'php.ini', 'wp-content/.htaccess'] as $n) {
        $txt = suds_planner_seg_le(ABSPATH . $n, 1048576);
        if ($txt === '') {
            if (is_file(ABSPATH . $n) && (int) @filesize(ABSPATH . $n) > 0) { suds_planner_seg_nao_examinado($e, 'Arquivo de configuração que não deu para ler (grande demais ou sem permissão)', $n); } // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- idem
            continue;
        }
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
    if (suds_planner_seg_sem_tempo($ate)) { return false; }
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
 * Spam ou código escondido num HTML de post ou opção: o motivo, ou ''. Link escondido conta quando o host (lido como o
 * navegador lê: //host, maiúsculas, porta, ponto final, usuario@) não é o do site nem subdomínio dele.
 */
function suds_planner_seg_spam_texto($html, $host) {
    $html = (string) $html;
    if (preg_match_all('/<(div|span|p|a|section|font)\b[^>]*style\s*=\s*["\'][^"\']*(display\s*:\s*none|visibility\s*:\s*hidden|font-size\s*:\s*0|(left|top)\s*:\s*-\d{3,}px)[^"\']*["\'][^>]*>(.{0,3000}?)<\/\1>/is', $html, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            if (preg_match_all('#<a\b[^>]*?(?<![\w-])href\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))#i', $m[0], $ll, PREG_SET_ORDER)) {
                foreach ($ll as $l) {
                    $dom = suds_planner_seg_host(implode('', array_slice($l, 1)));
                    if ($dom !== '' && !suds_planner_seg_host_interno($dom, $host)) { return 'link escondido para ' . $dom; }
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

function suds_planner_seg_confere_post(array &$e, array &$c, $p, $host) {
    if (isset($c['vistos'][(int) $p->ID])) { return; }
    $c['vistos'][(int) $p->ID] = true;
    $m = suds_planner_seg_spam_texto($p->post_content, $host);
    if ($m) { suds_planner_seg_achado($e, 'conteudo_spam', 'alta', 'Spam ou código escondido num post', sprintf('#%d (%s) %s: %s', $p->ID, $p->post_type, wp_strip_all_tags($p->post_title), $m)); }
}

/**
 * Posts e opções em lotes de 25, com cursor por ID: os suspeitos pelo LIKE (até 300), os 200 mais recentes, a conta de
 * publicados em 3 dias e as opções com script ou display:none (até 300). Os suspeitos que passam do limite (fora os 200
 * recentes, que são lidos) e as opções que passam dele entram em "não examinado" com a conta (1.10.1)
 */
function suds_planner_seg_passo_conteudo(array &$e, $ate) {
    global $wpdb;
    if (suds_planner_seg_sem_tempo($ate)) { return false; }
    $host = suds_planner_seg_host_do_site();
    $fora = "'revision','nav_menu_item','wp_global_styles','wp_template','wp_template_part','wp_navigation','attachment'";
    $c = &$e['cursor']['conteudo'];
    if (!is_array($c)) { $c = ['fase' => 'suspeitos', 'id' => 0, 'n' => 0, 'vistos' => [], 'ids' => null]; }
    $likes = ['%display:none%', '%display: none%', '%visibility:hidden%', '%viagra%', '%cialis%', '%casino%', '%cassino%', '%<script%',
              '%porn%', '%gacor%', '%togel%', '%payday%', '%replica%'];
    $onde = implode(' OR ', array_fill(0, count($likes), 'post_content LIKE %s'));
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- leitura de uma vez por dia; $fora é a lista fixa de tipos daqui e os valores vão como parâmetros
    if ($c['fase'] === 'suspeitos') {
        while ($c['n'] < 300) {
            $lote = (array) $wpdb->get_results($wpdb->prepare("SELECT ID, post_title, post_type, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ($fora) AND ID > %d AND ($onde) ORDER BY ID LIMIT 25", array_merge([(int) $c['id']], $likes)));
            foreach ($lote as $p) {
                $c['id'] = (int) $p->ID;
                $c['n']++;
                suds_planner_seg_confere_post($e, $c, $p, $host);
                if ($c['n'] >= 300) { break; }
                if (suds_planner_seg_sem_tempo($ate)) { return false; }
            }
            if (count($lote) < 25) { break; }
        }
        if ($c['n'] >= 300) { $c['corte'] = (int) $c['id']; }      // bateu no limite: o resto se conta com os recentes
        $c['fase'] = 'recentes';
        if (suds_planner_seg_sem_tempo($ate)) { return false; }
    }
    if ($c['fase'] === 'recentes') {
        if (!is_array($c['ids'])) {
            $ids = array_map('intval', (array) $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ($fora) ORDER BY post_date_gmt DESC LIMIT 200"));
            if (isset($c['corte'])) {
                $recentes = $ids ?: [0];
                $ph = implode(',', array_fill(0, count($recentes), '%d'));
                $sobra = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ($fora) AND ID > %d AND ($onde) AND ID NOT IN ($ph)",
                    array_merge([(int) $c['corte']], $likes, $recentes)));
                if ($sobra > 0) {
                    suds_planner_seg_nao_examinado($e, 'Posts com sinais suspeitos além do limite de 300', $sobra === 1 ? '1 não lido' : sprintf('%d não lidos', $sobra));
                }
            }
            $c['ids'] = array_values(array_diff($ids, array_keys($c['vistos'])));
            if (suds_planner_seg_sem_tempo($ate)) { return false; }
        }
        while ($c['ids']) {
            $lote = array_slice($c['ids'], 0, 25);
            $linhas = [];
            foreach ((array) $wpdb->get_results("SELECT ID, post_title, post_type, post_content FROM {$wpdb->posts} WHERE ID IN (" . implode(',', array_map('intval', $lote)) . ')') as $p) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- so ids inteiros (intval), em lotes de 25
                $linhas[(int) $p->ID] = $p;
            }
            foreach ($lote as $id) {
                array_shift($c['ids']);
                if (isset($linhas[$id])) { suds_planner_seg_confere_post($e, $c, $linhas[$id], $host); }
                if (suds_planner_seg_sem_tempo($ate)) { return false; }
            }
        }
        $c['fase'] = 'massa';
    }
    if ($c['fase'] === 'massa') {
        $em_massa = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type NOT IN ($fora) AND post_date_gmt > %s", gmdate('Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS)));
        if ($em_massa > 30) { suds_planner_seg_achado($e, 'conteudo_spam', 'alta', 'Muitos posts publicados de uma vez', sprintf('%d nos últimos 3 dias', $em_massa)); }
        $c = ['fase' => 'opcoes', 'id' => 0, 'n' => 0];
        if (suds_planner_seg_sem_tempo($ate)) { return false; }
    }
    while ($c['n'] < 300) {
        $lote = (array) $wpdb->get_results($wpdb->prepare("SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_id > %d AND (option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s) AND option_name NOT LIKE %s ORDER BY option_id LIMIT 25",
            (int) $c['id'], '%<script%', '%display:none%', '%display: none%', '%transient%'));
        foreach ($lote as $o) {
            $c['id'] = (int) $o->option_id;
            $c['n']++;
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
            if ($c['n'] >= 300) { break; }
            if (suds_planner_seg_sem_tempo($ate)) { return false; }
        }
        if (count($lote) < 25) { break; }
    }
    if ($c['n'] >= 300) {
        $sobra = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_id > %d AND (option_value LIKE %s OR option_value LIKE %s OR option_value LIKE %s) AND option_name NOT LIKE %s",
            (int) $c['id'], '%<script%', '%display:none%', '%display: none%', '%transient%'));
        if ($sobra > 0) {
            suds_planner_seg_nao_examinado($e, 'Opções com script ou display:none além do limite de 300', $sobra === 1 ? '1 não lida' : sprintf('%d não lidas', $sobra));
        }
    }
    // phpcs:enable
    return true;
}

function suds_planner_seg_passo_atualizacoes(array &$e, $ate) {
    if (suds_planner_seg_sem_tempo($ate)) { return false; }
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
    $s = suds_planner_seg_situacao();
    $nomes = ['alta' => 'Grave', 'media' => 'Olhar', 'info' => 'Informação'];
    $fim = ['incompleta' => '; terminou com partes não conferidas (veja os itens "Parte do site não foi conferida")',
            'erro' => '; uma etapa parou com erro e ficou sem conferir'];
    ?>
    <h2 id="suds-seg-conferencia">Conferência de segurança</h2>
    <p><?php
    if (!$r['conferido_em']) {
        echo esc_html($s['situacao'] === 'em_andamento' ? 'A primeira conferência está em andamento.' : 'Ainda não rodou: a primeira conferência sai em alguns minutos, sozinha.');
    } else {
        echo esc_html(sprintf('Última: %s (%s s)%s%s. Roda sozinha 1x por dia.', wp_date('d/m/Y H:i', (int) $r['conferido_em']), number_format_i18n((float) $r['duracao_s'], 1),
            $fim[$r['resultado']] ?? '', $s['situacao'] === 'em_andamento' ? '; uma nova está em andamento' : ''));
    }
    ?></p>
    <?php if ($r['conferido_em'] && !$r['achados']) { echo '<p><b>' . esc_html('Nada encontrado.') . '</b></p>'; } ?>
    <?php if ($r['achados']) : $conferidos = suds_planner_seg_conferidos(); ?>
      <table class="widefat striped" style="max-width:1100px"><thead><tr><th style="width:110px">Gravidade</th><th>O que é</th><th>Onde</th><th style="width:110px">Desde</th></tr></thead><tbody>
      <?php foreach ($r['achados'] as $a) : $c = suds_planner_seg_conferido($a, $conferidos); ?>
        <tr><td><?php echo esc_html($nomes[$a['gravidade']] ?? $a['gravidade']); if ($c) { echo '<br><small>' . esc_html('conferido') . '</small>'; } ?></td><td><?php echo esc_html($a['titulo']);
          if ($c) {
              $quando = strtotime((string) $c['em']);
              echo '<br><small>' . esc_html('Conferido pela agência' . ($quando ? ' em ' . wp_date('d/m/Y', $quando) : '') . ($c['nota'] !== '' ? ': ' . $c['nota'] : '')) . '</small>';
          } ?></td>
          <td><code><?php echo esc_html($a['detalhe']); ?></code><?php if (!empty($a['trecho'])) { echo '<br><small><code>' . esc_html($a['trecho']) . '</code></small>'; } ?><?php if (!empty($a['arquivo'])) { echo '<br><small>' . esc_html(sprintf('%s · alterado em %s', size_format((int) $a['tamanho']), wp_date('d/m/Y H:i', (int) strtotime($a['modificado'])))) . '</small>'; } ?></td><td><?php echo esc_html($a['desde'] ? wp_date('d/m/Y', (int) strtotime($a['desde'])) : ''); ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    <?php endif; ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><input type="hidden" name="action" value="suds_planner_seg_conferir" />
      <?php wp_nonce_field('suds_planner_seg_conferir'); submit_button('Conferir agora', 'secondary', 'submit', false); ?></form>
    <?php
}

// os graves que ainda pedem olhar: o que a agência conferiu (com o mesmo arquivo) fica de fora do aviso
function suds_planner_seg_graves_abertos() {
    $conferidos = suds_planner_seg_conferidos();
    $n = 0;
    foreach (suds_planner_seg_relatorio()['achados'] as $a) {
        if ($a['gravidade'] === 'alta' && !suds_planner_seg_conferido($a, $conferidos)) { $n++; }
    }
    return $n;
}

add_action('admin_notices', function () {
    if (!current_user_can('manage_options')) { return; }
    $s = get_current_screen();
    if (!$s || !in_array($s->id, ['dashboard', 'plugins', 'settings_page_suds-planner'], true)) { return; }
    $n = suds_planner_seg_graves_abertos();
    if (!$n) { return; }
    printf('<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
        esc_html(sprintf('SUDS Planner: a conferência de segurança encontrou %d %s.', $n, $n === 1 ? 'item grave para olhar' : 'itens graves para olhar')),
        esc_url(admin_url('options-general.php?page=suds-planner#suds-seg-conferencia')), esc_html('Ver'));
});
