<?php
/**
 * SUDS Planner: imagens em WebP (1.6). Pedido do Gustavo em 20/10/2026: converter as imagens do site em WebP leve,
 * manter o original como backup e o site usar a versão nova.
 * - Cada JPG ou PNG da biblioteca de mídia ganha uma cópia .webp ao lado de cada tamanho (foto-300x200.jpg →
 *   foto-300x200.jpg.webp). O arquivo original nunca é alterado, movido nem apagado: ele é o backup.
 * - Toda cópia sai do ORIGINAL enviado (o maior que houver, de antes do -scaled), redimensionada para aquele tamanho:
 *   nunca de um .webp nem do JPG reduzido que o WordPress já comprimiu, então não há perda somada. O que já foi
 *   convertido não é convertido de novo (só o que faltar, ou tudo se o arquivo original mudar). Imagem enviada já em
 *   WebP fica como está.
 * - Foto (JPG, e PNG que é foto: 4.000 cores ou mais): WebP com perda na qualidade da tela (86 por padrão). PNG de logo,
 *   arte com texto ou print: WebP sem perda (conferido no arquivo; servidor que só grava com perda deixa o PNG).
 *   Se o WebP não sair menor que o original, aquele tamanho fica no original ("mantida").
 * - Cada cópia gravada fica registrada com a impressão (md5) do arquivo: só ela é trocada ou apagada. Um .webp que já
 *   estava lá (outro conversor) nunca é sobrescrito nem apagado; aquele tamanho fica no original (1.9.2).
 * - No site (nunca no admin, no feed ou nos editores visuais), o endereço de cada imagem que tem cópia passa para o
 *   .webp: img, srcset, fundos no estilo da página e nos dados do Elementor, e os CSS que os construtores gravam em
 *   uploads/ (o do Elementor ganha uma cópia .suds-webp-<impressão>.css com os endereços trocados: o nome muda quando o
 *   conteúdo muda, então navegador e CDN nunca usam a cópia velha na página nova). As meta tags (og:image) ficam no
 *   original. O banco não muda: nenhum post passa a apontar para o .webp.
 * - Reverter tira as cópias do site na hora (o plugin limpa o cache de página dos plugins conhecidos) e apaga os
 *   arquivos; a cópia que um CSS já servido usa, e a cópia antiga do CSS, ficam no disco por SUDS_PLANNER_WEBP_CARENCIA
 *   (7 dias) para quem ainda tem a página ou o CSS antigos em cache não ver fundo quebrado.
 * - Imagens novas: convertidas sozinhas logo depois do envio (WP-Cron), depois da primeira conversão.
 * - Tela: Mídia → WebP (SUDS), com a lista do original e da convertida, Converter e Reverter.
 * - REST suds/v1/imagens (token do Planner, ou administrador logado): o Planner e o Claude veem e comandam.
 * - Com outro plugin que serve WebP (EWWW, ShortPixel, Imagify, WebP Express, Converter for Media...) ativo, nada
 *   disto roda: a tela avisa.
 * Tudo funciona em qualquer site, com ou sem o token do Planner.
 */
if (!defined('ABSPATH')) { exit; }

define('SUDS_PLANNER_WEBP_TIPOS', ['image/jpeg', 'image/png']);
// carência: quanto tempo um arquivo que saiu do site (cópia velha de CSS, WebP que um CSS já servido usa) fica no disco.
// Navegador e CDN guardam o CSS pelo endereço; o HTML novo aponta para outro nome, mas página velha em cache ainda pede
// o antigo e as imagens dele
if (!defined('SUDS_PLANNER_WEBP_CARENCIA')) { define('SUDS_PLANNER_WEBP_CARENCIA', 7 * 86400); }

// ---------- configuração ----------
function suds_planner_webp_cfg() {
    $o = get_option('suds_planner_webp', []);
    $o = is_array($o) ? $o : [];
    return [
        'ativo'     => !empty($o['ativo']),                       // o site usa as cópias (liga na 1a conversão)
        'auto'      => !isset($o['auto']) || !empty($o['auto']),  // imagens novas convertidas sozinhas (com ativo)
        // 86: nas fotos reais do teste (20/10), tão fiel ao original quanto o JPG 82 que o WordPress grava, ~28% menor
        'qualidade' => min(95, max(50, (int) ($o['qualidade'] ?? 86))),
        'mudou'     => (int) ($o['mudou'] ?? 0),                  // última conversão ou reversão: refaz as cópias dos CSS
        'fila'      => !empty($o['fila']),                        // converter todas em segundo plano (WP-Cron)
    ];
}

// grava só o que mudou: o que nunca foi escolhido segue o padrão (que pode mudar numa versão nova). mudou só cresce: duas
// mudanças no mesmo segundo ainda contam como duas (a cópia do CSS servida antes da segunda é refeita)
function suds_planner_webp_cfg_grava(array $mudar) {
    $o = get_option('suds_planner_webp', []);
    $o = is_array($o) ? $o : [];
    if (isset($mudar['mudou'])) { $mudar['mudou'] = max((int) $mudar['mudou'], (int) ($o['mudou'] ?? 0) + 1); }
    update_option('suds_planner_webp', array_merge($o, $mudar));
}

// outro plugin que já serve WebP ou AVIF: o do SUDS sai do caminho (as duas trocas brigariam)
function suds_planner_webp_conflito() {
    $ativos = (array) get_option('active_plugins', []);
    if (is_multisite()) { $ativos = array_merge($ativos, array_keys((array) get_site_option('active_sitewide_plugins', []))); }
    $outros = ['ewww-image-optimizer' => 'EWWW Image Optimizer', 'shortpixel-image-optimiser' => 'ShortPixel', 'imagify' => 'Imagify',
               'webp-express' => 'WebP Express', 'webp-converter-for-media' => 'Converter for Media', 'optimole-wp' => 'Optimole',
               'robin-image-optimizer' => 'Robin Image Optimizer', 'webp-uploads' => 'Modern Image Formats',
               'images-to-webp' => 'Images to WebP', 'wp-smush-pro' => 'Smush Pro'];
    foreach ($ativos as $p) {
        $slug = strtok((string) $p, '/');
        if (isset($outros[$slug])) { return $outros[$slug]; }
    }
    $smush = get_option('wp-smush-settings');
    if (in_array('wp-smushit/wp-smush.php', $ativos, true) && is_array($smush) && !empty($smush['webp_mod'])) { return 'Smush (WebP)'; }
    if (defined('LSCWP_V') && get_option('litespeed.conf.img_optm-webp')) { return 'LiteSpeed Cache (WebP)'; }
    return '';
}

// o servidor grava WebP? 'imagick', 'gd' ou ''
function suds_planner_webp_suporte() {
    static $s = null;
    if ($s !== null) { return $s; }
    $s = '';
    if (extension_loaded('imagick') && class_exists('Imagick', false)) {
        try {
            if (Imagick::queryFormats('WEBP')) { $s = 'imagick'; }
        } catch (Exception $e) {
            $s = '';
        }
    }
    $gd = function_exists('imagewebp') && function_exists('gd_info') && !empty(gd_info()['WebP Support']);
    if ($s === '' && $gd) { $s = 'gd'; }
    // hospedagem com Imagick que grava WebP mal pode forçar o GD (ou desligar): só vale o que o servidor tem de fato
    $f = (string) apply_filters('suds_planner_webp_suporte', $s);
    if ($f === '' || ($f === 'gd' && $gd)) { $s = $f; }
    return $s;
}

function suds_planner_webp_base() {
    return untrailingslashit(wp_normalize_path(wp_get_upload_dir()['basedir']));
}

// ---------- os arquivos de cada imagem ----------
/**
 * Os tamanhos da imagem que viram WebP, por caminho relativo a uploads/ (com a barra no começo): o arquivo principal
 * (o que o site usa, -scaled se houver) e cada tamanho gerado pelo WordPress.
 */
function suds_planner_webp_alvos($arq, $meta) {
    $base = suds_planner_webp_base();
    $reg = function_exists('wp_get_registered_image_subsizes') ? wp_get_registered_image_subsizes() : [];
    $out = [];
    $add = function ($abs, $w, $h, $crop) use (&$out, $base) {
        $abs = wp_normalize_path($abs);
        if ((int) $w < 1 || (int) $h < 1 || strpos($abs, $base . '/') !== 0 || !preg_match('/\.(jpe?g|png)$/i', $abs) || !is_file($abs)) { return; }
        $rel = substr($abs, strlen($base));
        if (!isset($out[$rel])) { $out[$rel] = ['w' => (int) $w, 'h' => (int) $h, 'crop' => $crop, 'orig' => $abs, 'arquivo' => $abs . '.webp']; }
    };
    $add($arq, $meta['width'] ?? 0, $meta['height'] ?? 0, false);
    $dir = dirname($arq);
    foreach ((array) ($meta['sizes'] ?? []) as $nome => $s) {
        if (!is_array($s) || empty($s['file'])) { continue; }
        // tamanho que não existe mais no tema: corte exato no tamanho que ele tem (dá o mesmo quando não era cortado)
        $crop = isset($reg[$nome]) ? $reg[$nome]['crop'] : true;
        $add($dir . '/' . $s['file'], $s['width'] ?? 0, $s['height'] ?? 0, $crop);
    }
    return $out;
}

// o arquivo original como está: se mudar (imagem editada, outro plugin recomprimiu), as cópias são refeitas
function suds_planner_webp_fonte_assinatura($arq) {
    return md5(wp_basename($arq) . '|' . (int) @filesize($arq) . '|' . (int) @filemtime($arq)); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- arquivo pode ter sumido
}

function suds_planner_webp_registro($id) {
    $r = get_post_meta($id, '_suds_webp', true);
    return is_array($r) ? $r : [];
}

/**
 * O .webp ao lado do arquivo ($rel, relativo a uploads/) foi o SUDS que gravou? Só o que é comprovadamente dele é trocado
 * ou apagado: o registrado com a impressão do arquivo (h, md5; registro de antes da 1.9.2: o tamanho em bytes que ele
 * gravou), o reservado antes de gravar (conversão que parou no meio) ou o guardado depois de revertido (carência).
 * Sem registro (metadados apagados, outro conversor): não é dele.
 */
function suds_planner_webp_propria($rel, array $reg) {
    $f = suds_planner_webp_base() . $rel . '.webp';
    if (strpos($rel, '..') !== false || !is_file($f)) { return false; }
    $it = $reg['itens'][$rel] ?? null;
    if (is_array($it) && (int) ($it['webp'] ?? 0) > 0) {
        if (!empty($it['h'])) { return hash_equals((string) $it['h'], (string) md5_file($f)); }
        clearstatcache(true, $f);
        return (int) filesize($f) === (int) $it['webp'];
    }
    return isset($reg['reservas'][$rel]) || isset(suds_planner_webp_adiadas()[$rel . '.webp']);
}

/**
 * Como o WebP foi gravado, lido no próprio arquivo: 'sem_perda' (bloco VP8L), 'com_perda' (bloco "VP8 ") ou '' (não é
 * WebP). Os blocos VP8X, ICCP, ANIM e ALPH vêm antes do da imagem.
 */
function suds_planner_webp_modo($arquivo) {
    $h = @fopen($arquivo, 'rb'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- arquivo local em uploads/, pode ter sumido
    if (!$h) { return ''; }
    $cab = (string) fread($h, 12); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- idem
    $modo = '';
    if (strlen($cab) === 12 && substr($cab, 0, 4) === 'RIFF' && substr($cab, 8, 4) === 'WEBP') {
        for ($i = 0; $i < 8; $i++) {
            $c = (string) fread($h, 8); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- idem
            if (strlen($c) < 8) { break; }
            $tipo = substr($c, 0, 4);
            if ($tipo === 'VP8L') { $modo = 'sem_perda'; break; }
            if ($tipo === 'VP8 ') { $modo = 'com_perda'; break; }
            $n = unpack('V', substr($c, 4, 4))[1];
            if (fseek($h, $n + ($n & 1), SEEK_CUR) !== 0) { break; }
        }
    }
    fclose($h); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- idem
    return $modo;
}

/**
 * Uma imagem por vez: conversão e reversão da mesma imagem não correm juntas (WP-Cron, fila e REST ao mesmo tempo).
 * INSERT IGNORE na tabela de opções, como a trava das atualizações do WordPress: só um processo cria a linha. Trava de
 * mais de 10 minutos é de um processo que morreu no meio.
 */
function suds_planner_webp_trava($id) {
    global $wpdb;
    $k = 'suds_webp_trava_' . (int) $id;
    for ($i = 0; $i < 2; $i++) {
        if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $k, (string) time()))) { return true; } // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- trava: precisa ir direto ao banco
        $em = (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $k)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- idem
        if ($em > time() - 600) { return false; }
        $wpdb->delete($wpdb->options, ['option_name' => $k]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- idem
    }
    return false;
}

function suds_planner_webp_solta($id) {
    global $wpdb;
    $wpdb->delete($wpdb->options, ['option_name' => 'suds_webp_trava_' . (int) $id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- trava
}

// ---------- carência: arquivos que saíram do site e ainda ficam no disco ----------
// rel (relativo a uploads/, do .webp ou da cópia do CSS) => apagar a partir de (timestamp). Só o que um CSS servido usa e
// as cópias de CSS: o site lê uma vez por página enquanto troca endereços (o .webp guardado não é mais servido); fora
// do autoload, porque depois de reverter todas ele não é lido no site.
function suds_planner_webp_adiadas() {
    $a = get_option('suds_planner_webp_adiadas', []);
    return is_array($a) ? $a : [];
}

function suds_planner_webp_adia(array $rels) {
    if (!$rels) { return; }
    $a = suds_planner_webp_adiadas();
    $ate = time() + SUDS_PLANNER_WEBP_CARENCIA;
    foreach ($rels as $r) { $a[$r] = max((int) ($a[$r] ?? 0), $ate); }
    update_option('suds_planner_webp_adiadas', $a, false);
    if (!wp_next_scheduled('suds_planner_webp_limpeza')) { wp_schedule_single_event($ate + 60, 'suds_planner_webp_limpeza'); }
}

// o arquivo voltou a ser usado (convertida de novo, mesma cópia de CSS): sai da carência
function suds_planner_webp_desadia(array $rels) {
    $a = suds_planner_webp_adiadas();
    $n = count($a);
    foreach ($rels as $r) { unset($a[$r]); }
    if (count($a) !== $n) { update_option('suds_planner_webp_adiadas', $a, false); }
}

// é uma cópia de CSS do plugin? page.suds-webp-<impressão>.css (1.9.2+) ou page.suds-webp.css (até a 1.9.1)
function suds_planner_webp_eh_copia_css($rel) {
    return strpos($rel, '..') === false && (bool) preg_match('/\.suds-webp(?:-[0-9a-f]{12})?\.css$/', $rel);
}

// as cópias de CSS que o site já serviu e ainda estão no disco: a atual de cada CSS, as de antes da 1.9.2 e as guardadas
function suds_planner_webp_copias_css() {
    $l = array_merge(array_column(array_filter((array) get_option('suds_planner_webp_css_mapa', []), 'is_array'), 'c'),
                     (array) get_option('suds_planner_webp_css', []), array_keys(suds_planner_webp_adiadas()));
    $out = [];
    foreach ($l as $crel) {
        $crel = (string) $crel;
        if (suds_planner_webp_eh_copia_css($crel) && is_file(suds_planner_webp_base() . $crel)) { $out[$crel] = true; }
    }
    return array_keys($out);
}

/**
 * Os .webp que algum CSS já servido usa (rel do .webp => true), lidos nas próprias cópias do disco: a cópia que um deles
 * usa não é apagada na hora ao reverter (fica na carência).
 */
function suds_planner_webp_no_css($de_novo = false) {
    static $usados = null;
    if ($usados !== null && !$de_novo) { return $usados; }
    $usados = [];
    $re = suds_planner_webp_re('(?:jpe?g|png)\.webp');
    foreach (suds_planner_webp_copias_css() as $crel) {
        $css = file_get_contents(suds_planner_webp_base() . $crel); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- arquivo local em uploads/
        if (!is_string($css) || !preg_match_all($re, $css, $mm, PREG_SET_ORDER)) { continue; }
        foreach ($mm as $m) {
            $rel = suds_planner_webp_rel($m, $m['ext']);
            if ($rel !== '') { $usados[$rel] = true; }
        }
    }
    return $usados;
}

/**
 * Apaga o que venceu a carência: primeiro as cópias de CSS, depois os .webp que nenhuma cópia de CSS ainda no disco usa
 * (o que ainda é usado espera mais um dia). WP-Cron, e também no começo de cada lote.
 */
function suds_planner_webp_limpa_adiadas() {
    $a = suds_planner_webp_adiadas();
    if (!$a) { return; }
    $agora = time();
    $base = suds_planner_webp_base();
    foreach ([true, false] as $css) {
        $usados = $css ? [] : suds_planner_webp_no_css(true);
        foreach ($a as $rel => $ate) {
            $rel = (string) $rel;
            if ($ate > $agora || suds_planner_webp_eh_copia_css($rel) !== $css) { continue; }
            if (!$css && isset($usados[$rel])) { $a[$rel] = $agora + DAY_IN_SECONDS; continue; }
            $f = $base . $rel;
            if (strpos($rel, '..') === false && ($css || preg_match('/\.(jpe?g|png)\.webp$/i', $rel)) && is_file($f)) { wp_delete_file($f); }
            unset($a[$rel]);
        }
        update_option('suds_planner_webp_adiadas', $a, false);
    }
    if ($a && !wp_next_scheduled('suds_planner_webp_limpeza')) { wp_schedule_single_event(min($a) + 60, 'suds_planner_webp_limpeza'); }
}
add_action('suds_planner_webp_limpeza', 'suds_planner_webp_limpa_adiadas');

/**
 * Situação: convertida (tem cópia), mantida (nenhum WebP ficou menor: usa o original), pendente, erro (falhou duas
 * vezes: só com Converter de novo) ou nao (não é JPG/PNG ou o arquivo sumiu).
 */
function suds_planner_webp_situacao($id) {
    if (!in_array(get_post_mime_type($id), SUDS_PLANNER_WEBP_TIPOS, true)) { return 'nao'; }
    $ok = (string) get_post_meta($id, '_suds_webp_ok', true);
    return $ok !== '' ? $ok : 'pendente';
}

// ---------- converter ----------
/**
 * O editor (Imagick ou GD, com a gravação em WebP) carregado com o ORIGINAL: o enviado antes do -scaled, já girado
 * pelo EXIF como o WordPress faz. Se ele não tiver a proporção do arquivo do site (imagem cortada no editor de mídia),
 * a fonte é o arquivo do site.
 */
function suds_planner_webp_editor($id, $arq, $meta) {
    require_once __DIR__ . '/imagens-editor.php';
    $cls = suds_planner_webp_suporte() === 'imagick' ? 'SUDS_Planner_WebP_Imagick' : 'SUDS_Planner_WebP_GD';
    $fontes = [];
    $orig = function_exists('wp_get_original_image_path') ? wp_get_original_image_path($id) : '';
    if ($orig && is_file($orig) && $orig !== $arq) { $fontes[] = $orig; }
    $fontes[] = $arq;
    wp_raise_memory_limit('image');
    $erro = new WP_Error('suds_webp', 'não consegui abrir a imagem');
    foreach ($fontes as $f) {
        $ed = new $cls($f);
        $ok = $ed->load();
        if (is_wp_error($ok)) { $erro = $ok; continue; }
        if ($f !== $arq && method_exists($ed, 'maybe_exif_rotate')) { $ed->maybe_exif_rotate(); }
        $t = $ed->get_size();
        $w = (int) ($meta['width'] ?? 0);
        $h = (int) ($meta['height'] ?? 0);
        if ($f !== $arq && (!$w || !$h || abs($t['width'] / max(1, $t['height']) - $w / $h) > 0.01 || $t['width'] < $w)) { continue; }
        return $ed;
    }
    return $erro;
}

// a imagem reduzida a 24x24 sobre fundo branco (cores 0-255, RGB em sequência), para comparar duas versões
function suds_planner_webp_mini($f) {
    $n = 24;
    if (suds_planner_webp_suporte() === 'imagick') {
        try {
            $im = new Imagick();
            $im->setOption('jpeg:size', '96x96');      // o JPG já sai do disco reduzido (bem mais rápido)
            $im->readImage($f);
            $im->setImageBackgroundColor('white');
            $im = $im->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
            $im->resizeImage($n, $n, Imagick::FILTER_BOX, 1);
            $px = $im->exportImagePixels(0, 0, $n, $n, 'RGB', Imagick::PIXEL_CHAR);
            $im->clear();
            return $px;
        } catch (Exception $e) {
            return null;
        }
    }
    $src = @imagecreatefromstring((string) file_get_contents($f)); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- arquivo local em uploads/
    if (!$src) { return null; }
    $t = imagecreatetruecolor($n, $n);
    imagefill($t, 0, 0, imagecolorallocate($t, 255, 255, 255));
    imagecopyresampled($t, $src, 0, 0, 0, 0, $n, $n, imagesx($src), imagesy($src));
    $px = [];
    for ($y = 0; $y < $n; $y++) {
        for ($x = 0; $x < $n; $x++) {
            $c = imagecolorat($t, $x, $y);
            array_push($px, ($c >> 16) & 255, ($c >> 8) & 255, $c & 255);
        }
    }
    return $px;
}

/**
 * A cópia mostra a mesma imagem do arquivo que ela substitui? Mesmo tamanho em pixels e, reduzidas a 24x24, diferença
 * média pequena (a de compressão fica bem abaixo do limite; um recorte ou uma imagem trocada fica bem acima).
 */
function suds_planner_webp_confere($orig, $webp) {
    $a = @getimagesize($orig); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- arquivo pode estar corrompido
    $b = @getimagesize($webp); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- idem
    if (!$a || !$b || $a[0] !== $b[0] || $a[1] !== $b[1]) { return false; }
    $ma = suds_planner_webp_mini($orig);
    $mb = suds_planner_webp_mini($webp);
    if (!$ma || !$mb || count($ma) !== count($mb)) { return true; }        // sem como comparar: vale o tamanho igual
    $d = 0;
    foreach ($ma as $i => $v) { $d += abs($v - $mb[$i]); }
    return $d / count($ma) <= 8;
}

/**
 * Converte uma imagem: grava o WebP de cada tamanho que ainda não tem, sempre a partir do original. Imagem já
 * convertida não muda (nunca reconverte o que existe). Com $de_novo, uma imagem com erro tenta outra vez (e o tamanho
 * que ficou no original por falta de WebP sem perda, ou por um .webp de outro conversor que já saiu, também).
 */
function suds_planner_webp_converter($id, $de_novo = false) {
    $id = (int) $id;
    $mime = get_post_mime_type($id);
    if (!in_array($mime, SUDS_PLANNER_WEBP_TIPOS, true)) {
        return ['id' => $id, 'situacao' => 'nao', 'erro' => $mime === 'image/webp' ? 'já é WebP' : 'só JPG e PNG viram WebP'];
    }
    $sit = suds_planner_webp_situacao($id);
    if ($sit === 'erro' && !$de_novo) { return ['id' => $id, 'situacao' => 'erro', 'erro' => (string) (suds_planner_webp_registro($id)['erro'] ?? '')]; }
    // outra conversão ou reversão desta imagem em andamento: ela termina o trabalho (a fila volta nesta depois)
    if (!suds_planner_webp_trava($id)) { return ['id' => $id, 'situacao' => $sit, 'erro' => '', 'ocupada' => true]; }
    try {
        return suds_planner_webp_converte($id, $mime, $sit, $de_novo);
    } finally {
        suds_planner_webp_solta($id);
    }
}

function suds_planner_webp_converte($id, $mime, $sit, $de_novo) {
    $arq = get_attached_file($id);
    $meta = wp_get_attachment_metadata($id);
    if (!$arq || !is_file($arq) || !is_array($meta)) {
        // item da biblioteca sem o arquivo no servidor: sai das pendentes (a fila e o botão não ficam presos nele);
        // Converter de novo tenta outra vez
        update_post_meta($id, '_suds_webp', ['v' => 2, 'fonte' => '', 'em' => time(), 'itens' => [], 'falhas' => 2, 'erro' => 'o arquivo não está no servidor']);
        update_post_meta($id, '_suds_webp_ok', 'erro');
        return ['id' => $id, 'situacao' => 'erro', 'erro' => 'o arquivo não está no servidor'];
    }
    $alvos = suds_planner_webp_alvos($arq, $meta);
    $reg = suds_planner_webp_registro($id);
    $fonte = suds_planner_webp_fonte_assinatura($arq);
    $itens = (isset($reg['itens']) && is_array($reg['itens'])) ? $reg['itens'] : [];
    $reservas = (isset($reg['reservas']) && is_array($reg['reservas'])) ? $reg['reservas'] : [];
    if ($reg && ($reg['fonte'] ?? '') !== $fonte) {
        // o original mudou (editado no WordPress, recomprimido por outro plugin): as cópias dele saem do disco antes,
        // para o site nunca mostrar a imagem velha, e tudo é refeito a partir do original novo
        foreach (array_keys($itens + $reservas) as $rel) {
            if (suds_planner_webp_propria($rel, $reg)) { suds_planner_webp_tira_copia($rel); }
        }
        $itens = [];
    }
    $faltam = [];
    $outros = [];
    foreach ($alvos as $rel => $a) {
        $it = $itens[$rel] ?? null;
        $tem = is_file($a['arquivo']);
        if (is_array($it)) {
            $m = (string) ($it['motivo'] ?? '');
            $refaz = $de_novo && ($m === 'sem_perda' || ($m === 'outro' && !$tem));
            if (!$refaz && ((int) $it['webp'] === 0 || $tem)) { continue; }     // já feito: não refaz
        }
        if ($tem && !suds_planner_webp_propria($rel, $reg)) {
            // um .webp que o SUDS não gravou (outro conversor, de antes): nunca é sobrescrito nem apagado; esse
            // tamanho fica no original
            $itens[$rel] = ['orig' => (int) filesize($a['orig']), 'webp' => 0, 'motivo' => 'outro'];
            $outros[] = wp_basename($a['arquivo']);
            continue;
        }
        $faltam[$rel] = $a + ['substituir' => $tem];
    }
    if (!$faltam && !$outros && in_array($sit, ['convertida', 'mantida'], true)) {
        return ['id' => $id, 'situacao' => $sit, 'convertidos' => 0, 'ja' => true, 'erro' => ''];
    }
    // tamanho que a imagem não tem mais (e reserva de uma conversão que parou no meio)
    foreach (array_keys(array_diff_key($itens + $reservas, $alvos)) as $rel) {
        if (suds_planner_webp_propria($rel, $reg)) { suds_planner_webp_tira_copia($rel); }
    }
    $erros = [];
    if ($faltam) {
        if (suds_planner_webp_suporte() === '') { return ['id' => $id, 'situacao' => $sit, 'erro' => 'o servidor do site não grava WebP']; }
        // reserva antes de gravar: se a conversão parar no meio (tempo, memória), o .webp que ela deixou segue sendo do
        // SUDS (refeito ou apagado depois), e não confundido com o de outro conversor
        update_post_meta($id, '_suds_webp', ['v' => 2, 'fonte' => $fonte, 'em' => time(), 'itens' => array_intersect_key($itens, $alvos),
            'falhas' => (int) ($reg['falhas'] ?? 0), 'erro' => (string) ($reg['erro'] ?? ''), 'reservas' => array_fill_keys(array_keys($faltam), time())]);
        $ed = suds_planner_webp_editor($id, $arq, $meta);
        if (is_wp_error($ed)) {
            $erros[] = $ed->get_error_message();
        } else {
            // PNG que é foto (milhares de cores) vai com perda, como as fotos; logo, arte com texto e print (poucas
            // cores) vão sem perda. Medido em 20/10: fotos 4.600 a 23.000 cores, gráficos e prints até 200
            $sem_perda = $mime === 'image/png' && (!method_exists($ed, 'suds_cores') || $ed->suds_cores() < 4000);
            $q = suds_planner_webp_cfg()['qualidade'];
            $res = $ed->suds_webp(array_values($faltam), $q, $sem_perda);
            // tamanhos que ficam no original sem ser erro: maior que a fonte (ou o WordPress não acha a medida), sem WebP
            // sem perda no servidor, .webp de outro conversor que apareceu no meio
            $fica = ['suds_webp_maior' => 'fonte', 'error_getting_dimensions' => 'fonte', 'suds_webp_sem_perda' => 'sem_perda', 'suds_webp_outro' => 'outro'];
            $novos = [];
            foreach ($faltam as $rel => $a) {
                $r = $res[$a['arquivo']] ?? new WP_Error('suds_webp', 'sem resultado');
                $o = (int) filesize($a['orig']);
                $motivo = '';
                $modo = $sem_perda ? 'sem_perda' : $q;     // o que foi gravado (sem perda conferido no arquivo, no editor)
                if (is_wp_error($r)) {
                    $motivo = $fica[$r->get_error_code()] ?? '';
                    if ($motivo === '') {
                        $erros[] = wp_basename($a['orig']) . ': ' . $r->get_error_message();
                        continue;
                    }
                    if ($motivo === 'outro') { $outros[] = wp_basename($a['arquivo']); }
                    $r = 0;
                    $modo = '';                             // nada gravado
                } elseif (!suds_planner_webp_confere($a['orig'], $a['arquivo'])) {
                    // a cópia não mostra a mesma imagem do arquivo que ela substituiria (tamanho antigo depois de um
                    // corte, miniatura recortada à mão por outro plugin): esse tamanho fica no original
                    wp_delete_file($a['arquivo']);
                    $r = 0;
                    $motivo = 'difere';
                } elseif ($r >= $o) {    // o WebP não ficou menor: esse tamanho fica no original
                    wp_delete_file($a['arquivo']);
                    $r = 0;
                    $motivo = 'maior';
                }
                $itens[$rel] = ['orig' => $o, 'webp' => (int) $r] + ($modo !== '' ? ['q' => $modo] : [])
                             + ($r > 0 ? ['h' => (string) md5_file($a['arquivo'])] : []) + ($motivo ? ['motivo' => $motivo] : []);
                if ($r > 0) { $novos[] = $rel . '.webp'; }
            }
            suds_planner_webp_desadia($novos);           // gravada de novo durante a carência: volta a ser servida
        }
    }
    $falhas = $erros ? (int) ($reg['falhas'] ?? 0) + 1 : 0;
    $reg = ['v' => 2, 'fonte' => $fonte, 'em' => time(), 'itens' => array_intersect_key($itens, $alvos), 'falhas' => $falhas,
            'erro' => $erros ? implode('; ', array_slice($erros, 0, 3)) : ''];
    update_post_meta($id, '_suds_webp', $reg);
    $o = $w = 0;
    foreach ($reg['itens'] as $it) {
        $o += (int) $it['orig'];
        $w += (int) $it['webp'] ?: (int) $it['orig'];
    }
    update_post_meta($id, '_suds_webp_bytes', $o . '|' . $w);
    if ($erros) {
        // duas falhas seguidas: sai das pendentes (a fila não fica presa nela); Converter de novo tenta outra vez
        if ($falhas >= 2) { update_post_meta($id, '_suds_webp_ok', 'erro'); } else { delete_post_meta($id, '_suds_webp_ok'); }
    } else {
        $tem = false;
        foreach ($reg['itens'] as $it) { $tem = $tem || (int) $it['webp'] > 0; }
        update_post_meta($id, '_suds_webp_ok', $tem ? 'convertida' : 'mantida');
    }
    return ['id' => $id, 'situacao' => suds_planner_webp_situacao($id), 'convertidos' => count($faltam) - count($erros),
            'orig' => $o, 'webp' => $w, 'erro' => $reg['erro']] + ($outros ? ['outros' => $outros] : []);
}

/**
 * Tira do site uma cópia que é do SUDS (conferir antes com suds_planner_webp_propria): apaga o foto.jpg.webp, nunca o
 * original. Se um CSS já servido usa a cópia, ela fica no disco pela carência (não é mais servida) e sai depois.
 */
function suds_planner_webp_tira_copia($rel) {
    $f = suds_planner_webp_base() . $rel . '.webp';
    if (strpos($rel, '..') !== false || !preg_match('/\.(jpe?g|png)\.webp$/i', $f) || !is_file($f)) { return; }
    if (isset(suds_planner_webp_no_css()[$rel . '.webp'])) {
        suds_planner_webp_adia([$rel . '.webp']);
        return;
    }
    wp_delete_file($f);
}

/**
 * Reverter: tira as cópias que são do SUDS e apaga o registro; o site volta a usar o original. Um .webp ao lado que não
 * é comprovadamente dele (outro conversor, registro perdido) fica intacto e volta em preservados. $forcar: imagem
 * apagada da biblioteca (não espera a trava).
 */
function suds_planner_webp_reverter($id, $forcar = false) {
    $id = (int) $id;
    $trava = suds_planner_webp_trava($id);
    if (!$trava && !$forcar) {
        return ['id' => $id, 'situacao' => suds_planner_webp_situacao($id), 'erro' => 'a imagem está sendo convertida agora: tente de novo em instantes'];
    }
    try {
        $reg = suds_planner_webp_registro($id);
        $rels = array_keys((array) ($reg['itens'] ?? []) + (array) ($reg['reservas'] ?? []));
        $arq = get_attached_file($id);
        $meta = wp_get_attachment_metadata($id);
        if ($arq && is_array($meta)) { $rels = array_merge($rels, array_keys(suds_planner_webp_alvos($arq, $meta))); }
        $preservados = [];
        foreach (array_unique($rels) as $rel) {
            if (suds_planner_webp_propria($rel, $reg)) {
                suds_planner_webp_tira_copia($rel);
            } elseif (strpos($rel, '..') === false && is_file(suds_planner_webp_base() . $rel . '.webp')) {
                $preservados[] = wp_basename($rel) . '.webp';
            }
        }
        delete_post_meta($id, '_suds_webp');
        delete_post_meta($id, '_suds_webp_ok');
        delete_post_meta($id, '_suds_webp_bytes');
    } finally {
        if ($trava) { suds_planner_webp_solta($id); }
    }
    return ['id' => $id, 'situacao' => suds_planner_webp_situacao($id)] + ($preservados ? ['preservados' => $preservados] : []);
}

// ---------- listas e totais ----------
function suds_planner_webp_consulta($situacao, $pagina = 1, $por = 1, $busca = '') {
    $q = ['post_type' => 'attachment', 'post_status' => ['inherit', 'private'], 'post_mime_type' => SUDS_PLANNER_WEBP_TIPOS,
          'posts_per_page' => $por, 'paged' => max(1, (int) $pagina), 'orderby' => 'ID', 'order' => 'DESC', 'fields' => 'ids',
          'suppress_filters' => true, 'update_post_term_cache' => false];
    if ($busca !== '') { $q['s'] = $busca; }
    if ($situacao === 'pendentes') {
        $q['meta_query'] = [['key' => '_suds_webp_ok', 'compare' => 'NOT EXISTS']]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- so a tela e a fila, paginado
    } elseif (in_array($situacao, ['convertidas', 'mantidas', 'erros'], true)) {
        $v = ['convertidas' => 'convertida', 'mantidas' => 'mantida', 'erros' => 'erro'][$situacao];
        $q['meta_query'] = [['key' => '_suds_webp_ok', 'value' => $v]]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- so a tela e a fila, paginado
    } elseif ($situacao === 'com_copia') {
        $q['meta_query'] = [['key' => '_suds_webp', 'compare' => 'EXISTS']]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- reverter todas, paginado
    }
    return new WP_Query($q);
}

function suds_planner_webp_resumo() {
    global $wpdb;
    $n = [];
    foreach (['todas', 'convertidas', 'mantidas', 'pendentes', 'erros'] as $s) { $n[$s] = (int) suds_planner_webp_consulta($s)->found_posts; }
    $o = $w = 0;
    $vals = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", '_suds_webp_bytes')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- soma da economia de todas as imagens, so na tela e na REST
    foreach ((array) $vals as $v) {
        $p = explode('|', (string) $v);
        $o += (int) ($p[0] ?? 0);
        $w += (int) ($p[1] ?? 0);
    }
    $c = suds_planner_webp_cfg();
    return ['total' => $n['todas'], 'convertidas' => $n['convertidas'], 'mantidas' => $n['mantidas'], 'pendentes' => $n['pendentes'],
            'erros' => $n['erros'], 'bytes_antes' => $o, 'bytes_depois' => $w, 'economia' => $o > 0 ? round(100 * ($o - $w) / $o, 1) : 0,
            'ativo' => $c['ativo'], 'auto' => $c['auto'], 'qualidade' => $c['qualidade'], 'fila' => $c['fila'],
            'suporte' => suds_planner_webp_suporte(), 'conflito' => suds_planner_webp_conflito(), 'versao' => SUDS_PLANNER_VERSION];
}

function suds_planner_webp_item($id) {
    $arq = get_attached_file($id);
    $meta = wp_get_attachment_metadata($id);
    $meta = is_array($meta) ? $meta : [];
    $reg = suds_planner_webp_registro($id);
    $url = (string) wp_get_attachment_url($id);
    $fora = suds_planner_webp_adiadas();
    $base = suds_planner_webp_base();
    $tem = function ($abs) use ($fora, $base) {     // tem cópia servida (a guardada na carência não conta)
        if (!$abs || !is_file($abs . '.webp')) { return false; }
        $f = wp_normalize_path($abs) . '.webp';
        return strpos($f, $base . '/') !== 0 || !isset($fora[substr($f, strlen($base))]);
    };
    $mini = wp_get_attachment_image_src($id, 'medium');
    $mini_url = $mini ? (string) $mini[0] : $url;
    $mini_abs = '';
    if ($mini && !empty($meta['sizes']['medium']['file']) && $arq) { $mini_abs = dirname($arq) . '/' . $meta['sizes']['medium']['file']; }
    if (!$mini_abs) { $mini_abs = (string) $arq; }
    $o = $w = 0;
    foreach ((array) ($reg['itens'] ?? []) as $it) {
        $o += (int) $it['orig'];
        $w += (int) $it['webp'] ?: (int) $it['orig'];
    }
    // a qualidade é a das cópias que existem; o motivo, o de um tamanho que ficou no original (outro conversor primeiro)
    $q = '';
    $motivo = '';
    foreach ((array) ($reg['itens'] ?? []) as $rel => $it) {
        if ((int) ($it['webp'] ?? 0) > 0) {
            $q = (string) ($it['q'] ?? '');
            // registro de antes da 1.9.2: o GD sem IMG_WEBP_LOSSLESS gravava com perda em 90 e marcava sem perda
            if ($q === 'sem_perda' && empty($it['h']) && suds_planner_webp_modo($base . $rel . '.webp') === 'com_perda') { $q = '90'; }
        } elseif (!empty($it['motivo']) && $motivo !== 'outro') {
            $motivo = (string) $it['motivo'];
        }
    }
    $bytes = $arq && is_file($arq) ? (int) filesize($arq) : 0;
    return ['id' => (int) $id, 'titulo' => get_the_title($id), 'arquivo' => $arq ? wp_basename($arq) : '', 'tipo' => get_post_mime_type($id),
            'largura' => (int) ($meta['width'] ?? 0), 'altura' => (int) ($meta['height'] ?? 0),
            'url' => $url, 'url_webp' => $tem($arq) ? $url . '.webp' : '',
            'miniatura' => $mini_url, 'miniatura_webp' => $tem($mini_abs) ? $mini_url . '.webp' : '',
            'bytes' => $bytes, 'bytes_webp' => $tem($arq) ? (int) filesize($arq . '.webp') : 0,
            'tamanhos' => $arq ? count(suds_planner_webp_alvos($arq, $meta)) : 0, 'total_antes' => $o, 'total_depois' => $w,
            'economia' => $o > 0 ? round(100 * ($o - $w) / $o, 1) : 0, 'situacao' => suds_planner_webp_situacao($id),
            'qualidade' => $q, 'motivo' => $motivo, 'em' => !empty($reg['em']) ? gmdate('c', (int) $reg['em']) : '', 'erro' => (string) ($reg['erro'] ?? '')];
}

// ---------- em lote (tela, REST e fila) ----------
function suds_planner_webp_prazo($segundos) {
    wp_raise_memory_limit('image');
    if (function_exists('set_time_limit')) { @set_time_limit((int) $segundos + 60); } // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- converter imagens demora; hospedagem pode bloquear
    return microtime(true) + (int) $segundos;
}

/**
 * Converte as imagens pedidas ($ids) ou as pendentes, até acabar o tempo. Uma imagem começada vai até o fim.
 */
function suds_planner_webp_lote(array $ids, $segundos, $de_novo = false) {
    $ate = suds_planner_webp_prazo($segundos);
    suds_planner_webp_limpa_adiadas();           // o que venceu a carência (o WP-Cron também faz)
    $lista = $ids ?: suds_planner_webp_consulta('pendentes', 1, 40)->posts;
    $feitas = [];
    foreach ($lista as $id) {
        if (microtime(true) > $ate) { break; }
        $feitas[] = suds_planner_webp_converter((int) $id, $de_novo);
    }
    if ($feitas) { suds_planner_webp_cfg_grava(['ativo' => true, 'mudou' => time()]); }
    return $feitas;
}

function suds_planner_webp_reverte_lote(array $ids, $segundos) {
    $ate = suds_planner_webp_prazo($segundos);
    suds_planner_webp_limpa_adiadas();
    $lista = $ids ?: suds_planner_webp_consulta('com_copia', 1, 200)->posts;
    $feitas = [];
    foreach ($lista as $id) {
        if (microtime(true) > $ate) { break; }
        $feitas[] = suds_planner_webp_reverter((int) $id);
    }
    if ($feitas) { suds_planner_webp_cfg_grava(['mudou' => time()]); }
    return $feitas;
}

// todas revertidas: as cópias dos CSS (uploads/.../x.suds-webp-<impressão>.css) saem do site, mas ficam no disco pela
// carência: o HTML velho em cache (CDN, navegador) ainda pede a cópia, e sem ela a página ficaria sem estilo
function suds_planner_webp_tira_css() {
    suds_planner_webp_adia(suds_planner_webp_copias_css());
    delete_option('suds_planner_webp_css');
    delete_option('suds_planner_webp_css_mapa');
}

// o cache de página guardou o HTML com os endereços antigos: limpa o dos plugins de cache conhecidos
function suds_planner_webp_limpa_cache() {
    if (function_exists('rocket_clean_domain')) { rocket_clean_domain(); }
    if (function_exists('w3tc_flush_all')) { w3tc_flush_all(); }
    if (function_exists('wp_cache_clear_cache')) { wp_cache_clear_cache(); }
    if (function_exists('sg_cachepress_purge_cache')) { sg_cachepress_purge_cache(); }
    if (isset($GLOBALS['wp_fastest_cache']) && is_object($GLOBALS['wp_fastest_cache']) && method_exists($GLOBALS['wp_fastest_cache'], 'deleteCache')) {
        $GLOBALS['wp_fastest_cache']->deleteCache(true);
    }
    if (class_exists('autoptimizeCache') && method_exists('autoptimizeCache', 'clearall')) { autoptimizeCache::clearall(); }
    // ganchos que os próprios plugins de cache oferecem para isso
    do_action('litespeed_purge_all'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- gancho do LiteSpeed Cache
    do_action('breeze_clear_all_cache'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- gancho do Breeze
    do_action('cache_enabler_clear_complete_cache'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- gancho do Cache Enabler
    do_action('wphb_clear_page_cache'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- gancho do Hummingbird
    do_action('rt_nginx_helper_purge_all'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- gancho do Nginx Helper
}

// ---------- imagens novas e editadas; imagem apagada ----------
add_filter('wp_update_attachment_metadata', function ($data, $id) {
    if (!is_array($data) || !in_array(get_post_mime_type($id), SUDS_PLANNER_WEBP_TIPOS, true)) { return $data; }
    $sit = (string) get_post_meta($id, '_suds_webp_ok', true);
    if ($sit !== '') {
        // editada no WordPress (corte, giro) ou tamanhos novos: volta a pendente (converte só o que faltar)
        $arq = get_attached_file($id);
        $reg = suds_planner_webp_registro($id);
        $falta = ($reg['fonte'] ?? '') !== ($arq ? suds_planner_webp_fonte_assinatura($arq) : '');
        if (!$falta && $arq) { $falta = (bool) array_diff_key(suds_planner_webp_alvos($arq, $data), (array) ($reg['itens'] ?? [])); }
        if ($falta && $sit !== 'erro') { delete_post_meta($id, '_suds_webp_ok'); }
    }
    $c = suds_planner_webp_cfg();
    if ($c['ativo'] && $c['auto'] && suds_planner_webp_conflito() === '') {
        wp_schedule_single_event(time() + 20, 'suds_planner_webp_um', [(int) $id]);   // o WordPress ignora o repetido
    }
    return $data;
}, 20, 2);

add_action('suds_planner_webp_um', function ($id) {
    $c = suds_planner_webp_cfg();
    if (!$c['ativo'] || !$c['auto'] || suds_planner_webp_conflito() !== '' || suds_planner_webp_situacao((int) $id) !== 'pendente') { return; }
    suds_planner_webp_prazo(60);
    suds_planner_webp_converter((int) $id);
    suds_planner_webp_cfg_grava(['mudou' => time()]);
});

// fila (converter todas em segundo plano): lotes de 20 s, um por minuto, até acabar
add_action('suds_planner_webp_fila', function () {
    $c = suds_planner_webp_cfg();
    if (!$c['fila']) { return; }
    $feitas = $c['ativo'] && suds_planner_webp_conflito() === '' && suds_planner_webp_suporte() !== '' ? suds_planner_webp_lote([], 20) : [];
    if ($feitas && suds_planner_webp_consulta('pendentes')->found_posts > 0) {
        wp_schedule_single_event(time() + 60, 'suds_planner_webp_fila');
        return;
    }
    suds_planner_webp_cfg_grava(['fila' => false]);
    suds_planner_webp_limpa_cache();
});

add_action('delete_attachment', function ($id) {
    if (get_post_meta($id, '_suds_webp', true)) { suds_planner_webp_reverter($id, true); }
});

// ---------- no site: os endereços das imagens passam para o .webp ----------
function suds_planner_webp_usar() {
    return suds_planner_webp_cfg()['ativo'] && suds_planner_webp_conflito() === '';
}

/**
 * Endereço de arquivo em uploads/ deste site, com o domínio (http, https, //, com ou sem www) ou começando no caminho,
 * com "/" ou "\/" (JSON no HTML, como o data-settings do Elementor). Grupos: caminho (depois de uploads, sem a
 * extensão) e ext.
 */
function suds_planner_webp_re($ext) {
    static $re = [];
    if (isset($re[$ext])) { return $re[$ext]; }
    $up = wp_get_upload_dir();
    $hosts = [];
    foreach ([home_url(), site_url(), $up['baseurl']] as $x) {
        $h = strtolower((string) wp_parse_url($x, PHP_URL_HOST));
        if ($h === '') { continue; }
        $hosts[] = $h;
        $hosts[] = strpos($h, 'www.') === 0 ? substr($h, 4) : 'www.' . $h;
    }
    $b = '(?:\\\\/|/)';
    $q = function ($x) { return preg_quote($x, '#'); };
    $p = implode($b, array_map($q, array_values(array_filter(explode('/', (string) wp_parse_url($up['baseurl'], PHP_URL_PATH)), 'strlen'))));
    $dom = $hosts ? '(?:https?:)?' . $b . $b . '(?:' . implode('|', array_map($q, array_unique($hosts))) . ')(?::\d+)?|' : '';
    $re[$ext] = '#(?:' . $dom . '(?<=[\s"\'(=,]))' . ($p !== '' ? $b . $p : '')
              . '(?P<caminho>(?:' . $b . '[^"\'\s()<>?\#\\\\/,]+)+?)\.(?P<ext>' . $ext . ')(?=[?\#"\'\s),<>\\\\&;]|$)#i';
    return $re[$ext];
}

function suds_planner_webp_rel($m, $ext) {
    $rel = rawurldecode(str_replace('\\/', '/', $m['caminho'])) . '.' . $ext;
    return strpos($rel, '..') === false ? $rel : '';
}

// imagem com cópia: o endereço ganha .webp no fim (foto.jpg → foto.jpg.webp); sem cópia (ou mantida, ou guardada na
// carência depois de revertida), fica
function suds_planner_webp_troca_img($m) {
    static $tem = [], $fora = null;
    $rel = suds_planner_webp_rel($m, $m['ext']);
    if ($rel === '') { return $m[0]; }
    if ($fora === null) { $fora = suds_planner_webp_adiadas(); }
    if (!isset($tem[$rel])) { $tem[$rel] = !isset($fora[$rel . '.webp']) && is_file(suds_planner_webp_base() . $rel . '.webp'); }
    return $tem[$rel] ? $m[0] . '.webp' : $m[0];
}

/**
 * CSS em uploads/ (o Elementor grava o de cada página): troca pela cópia com os endereços das imagens trocados. O nome
 * da cópia leva a impressão do conteúdo (page.suds-webp-<12 hex>.css): converter ou reverter uma imagem que o CSS usa,
 * ou o construtor regravar o CSS, dá outro nome, então a página nova pede outro endereço e navegador e CDN nunca usam a
 * cópia velha (o ?ver= do construtor não muda nesses casos). Mesmo conteúdo, mesmo nome. A cópia anterior não é
 * apagada: fica pela carência para quem ainda tem o HTML antigo em cache (e os .webp que ela usa também, ver
 * suds_planner_webp_tira_copia). A cópia é gravada inteira (temporário + rename) e nunca muda depois de servida.
 */
function suds_planner_webp_troca_css($m) {
    $rel = suds_planner_webp_rel($m, 'css');
    if ($rel === '' || suds_planner_webp_eh_copia_css($rel)) { return $m[0]; }
    $base = suds_planner_webp_base();
    $abs = $base . $rel;
    if (!is_file($abs)) { return $m[0]; }
    // mapa: CSS => c (a cópia atual), m (o mudou da conversão quando ela foi feita) e f (data e tamanho do CSS de
    // origem). Refaz quando a conversão mudou, o construtor regravou o CSS ou a cópia sumiu
    $mapa = get_option('suds_planner_webp_css_mapa', []);
    $mapa = is_array($mapa) ? $mapa : [];
    $e = is_array($mapa[$rel] ?? null) ? $mapa[$rel] : [];
    $crel = (string) ($e['c'] ?? '');
    $mudou = suds_planner_webp_cfg()['mudou'];
    $fonte = (int) filemtime($abs) . '|' . (int) filesize($abs);
    if ($crel === '' || !suds_planner_webp_eh_copia_css($crel) || !is_file($base . $crel) || (int) ($e['m'] ?? -1) !== $mudou || (string) ($e['f'] ?? '') !== $fonte) {
        $css = file_get_contents($abs); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- arquivo local em uploads/
        if (!is_string($css)) { return $m[0]; }
        $novo = preg_replace_callback(suds_planner_webp_re('jpe?g|png'), 'suds_planner_webp_troca_img', $css);
        if (!is_string($novo)) { return $m[0]; }
        $nrel = substr($rel, 0, -4) . '.suds-webp-' . substr(md5($novo), 0, 12) . '.css';
        $nabs = $base . $nrel;
        if (!is_file($nabs)) {                   // a mesma cópia já no disco: não regrava (nunca muda depois de servida)
            $tmp = $nabs . '.' . substr(md5(uniqid('', true)), 0, 8) . '.tmp';
            if (file_put_contents($tmp, $novo) === false || !@rename($tmp, $nabs)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- copia local em uploads/, apagada depois da carencia
                if (is_file($tmp)) { wp_delete_file($tmp); }
                return $m[0];
            }
        }
        if ($crel !== $nrel) {
            // a cópia anterior (ou a de antes da 1.9.2, page.suds-webp.css) fica para o HTML velho em cache
            $velha = $crel !== '' ? $crel : substr($rel, 0, -4) . '.suds-webp.css';
            if (is_file($base . $velha)) { suds_planner_webp_adia([$velha]); }
            suds_planner_webp_desadia([$nrel]);
        }
        if (isset($mapa[$rel]) || count($mapa) < 5000) {
            $mapa[$rel] = ['c' => $nrel, 'm' => $mudou, 'f' => $fonte];
            update_option('suds_planner_webp_css_mapa', $mapa);
        }
        $crel = $nrel;
    }
    return substr($m[0], 0, -4) . substr($crel, strlen($rel) - 4);
}

function suds_planner_webp_html($html) {
    if (!is_string($html) || stripos(substr($html, 0, 2000), '<html') === false) { return $html; }
    // as meta tags (og:image, twitter:image) ficam no original: nem toda rede social lê WebP
    $partes = preg_split('#(<meta\b[^>]*>)#i', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($partes)) { return $html; }
    $img = suds_planner_webp_re('jpe?g|png');
    $css = suds_planner_webp_re('css');
    foreach ($partes as $i => $p) {
        if ($i % 2 === 1) { continue; }
        $p2 = preg_replace_callback($img, 'suds_planner_webp_troca_img', $p);
        $p2 = is_string($p2) ? preg_replace_callback($css, 'suds_planner_webp_troca_css', $p2) : null;
        if (is_string($p2)) { $partes[$i] = $p2; }
    }
    return implode('', $partes);
}

add_action('template_redirect', function () {
    if (!suds_planner_webp_usar() || is_admin() || is_feed() || is_robots() || is_trackback() || is_embed() || is_customize_preview()
        || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) { return; }
    // editores visuais abertos no site (Elementor, Beaver, Divi, Oxygen, Bricks, WPBakery): ficam com o original
    foreach (['elementor-preview', 'fl_builder', 'et_fb', 'ct_builder', 'bricks', 'vc_editable', 'brizy-edit-iframe'] as $k) {
        if (isset($_GET[$k])) { return; } // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- so testa se e o editor visual
    }
    ob_start('suds_planner_webp_html');
}, 1);

// ---------- REST suds/v1/imagens (token do Planner, ou administrador logado na tela) ----------
function suds_planner_webp_pode(WP_REST_Request $req) {
    if (current_user_can('manage_options')) { return true; }
    return suds_planner_check_token($req);
}

function suds_planner_webp_bloqueio() {
    $c = suds_planner_webp_conflito();
    if ($c !== '') { return new WP_Error('suds_webp_conflito', 'o site já usa o ' . $c . ' para WebP: o SUDS Planner não converte enquanto ele estiver ativo', ['status' => 409]); }
    if (suds_planner_webp_suporte() === '') {
        return new WP_Error('suds_webp_suporte', 'o servidor do site não grava WebP (o PHP não tem o Imagick nem o GD com WebP): peça à hospedagem', ['status' => 409]);
    }
    return null;
}

function suds_planner_webp_ids(WP_REST_Request $req) {
    $ids = $req->get_param('ids');
    $ids = is_array($ids) ? $ids : (is_scalar($ids) && $ids !== '' ? explode(',', (string) $ids) : []);
    return array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, 200);
}

function suds_planner_webp_rest_lista(WP_REST_Request $req) {
    $sit = (string) $req->get_param('situacao');
    $sit = in_array($sit, ['convertidas', 'mantidas', 'pendentes', 'erros'], true) ? $sit : 'todas';
    $por = min(100, max(1, (int) ($req->get_param('por_pagina') ?: 30)));
    $pagina = max(1, (int) $req->get_param('pagina'));
    $ids = suds_planner_webp_ids($req);
    if ($ids) {
        $lista = $ids;
        $total = count($ids);
    } else {
        $q = suds_planner_webp_consulta($sit, $pagina, $por, sanitize_text_field((string) $req->get_param('busca')));
        $lista = $q->posts;
        $total = (int) $q->found_posts;
    }
    $itens = [];
    foreach ($lista as $id) {
        if (get_post_type($id) === 'attachment') { $itens[] = suds_planner_webp_item((int) $id); }
    }
    return ['resumo' => suds_planner_webp_resumo(), 'situacao' => $sit, 'pagina' => $pagina, 'por_pagina' => $por, 'total' => $total,
            'paginas' => (int) ceil($total / $por), 'itens' => $itens];
}

function suds_planner_webp_rest_config(WP_REST_Request $req) {
    $mudar = [];
    foreach (['ativo', 'auto'] as $k) {
        if ($req->has_param($k)) { $mudar[$k] = rest_sanitize_boolean($req->get_param($k)); }
    }
    if ($req->has_param('qualidade')) { $mudar['qualidade'] = min(95, max(50, (int) $req->get_param('qualidade'))); }
    $antes = suds_planner_webp_cfg()['ativo'];
    if ($mudar) { suds_planner_webp_cfg_grava($mudar + ['mudou' => time()]); }
    if (isset($mudar['ativo']) && $mudar['ativo'] !== $antes) { suds_planner_webp_limpa_cache(); }
    return ['resumo' => suds_planner_webp_resumo()];
}

function suds_planner_webp_rest_converter(WP_REST_Request $req) {
    $b = suds_planner_webp_bloqueio();
    if ($b) { return $b; }
    $ids = suds_planner_webp_ids($req);
    if (!$ids && rest_sanitize_boolean($req->get_param('fundo'))) {
        // todas em segundo plano: a fila do WP-Cron segue sozinha (precisa de visitas no site ou do cron do servidor)
        suds_planner_webp_cfg_grava(['ativo' => true, 'fila' => true]);
        if (!wp_next_scheduled('suds_planner_webp_fila')) { wp_schedule_single_event(time(), 'suds_planner_webp_fila'); }
        return ['fila' => true, 'feitas' => [], 'resumo' => suds_planner_webp_resumo()];
    }
    $seg = min(20, max(3, (int) ($req->get_param('segundos') ?: 12)));
    $feitas = suds_planner_webp_lote($ids, $seg, $ids && rest_sanitize_boolean($req->get_param('de_novo')));
    $resumo = suds_planner_webp_resumo();
    // a página guardada no cache ainda tem os endereços antigos: limpa ao fim (de uma imagem ou das pendentes)
    if ($feitas && ($ids || $resumo['pendentes'] === 0)) { suds_planner_webp_limpa_cache(); }
    return ['feitas' => $feitas, 'resumo' => $resumo];
}

function suds_planner_webp_rest_reverter(WP_REST_Request $req) {
    $ids = suds_planner_webp_ids($req);
    $todas = !$ids && rest_sanitize_boolean($req->get_param('todas'));
    if (!$ids && !$todas) { return new WP_Error('suds_webp_ids', 'diga as imagens (ids) ou todas=true', ['status' => 400]); }
    if ($todas) { suds_planner_webp_cfg_grava(['fila' => false]); }
    $feitas = suds_planner_webp_reverte_lote($ids, min(20, max(3, (int) ($req->get_param('segundos') ?: 12))));
    $restantes = $todas ? (int) suds_planner_webp_consulta('com_copia')->found_posts : 0;
    if ($todas && $restantes === 0) {
        // nada mais convertido: o site para de trocar endereços (a próxima conversão liga de novo)
        suds_planner_webp_cfg_grava(['ativo' => false, 'mudou' => time()]);
        suds_planner_webp_tira_css();
    }
    if ($feitas || ($todas && $restantes === 0)) { suds_planner_webp_limpa_cache(); }
    return ['feitas' => $feitas, 'restantes' => $restantes, 'resumo' => suds_planner_webp_resumo()];
}

add_action('rest_api_init', function () {
    register_rest_route('suds/v1', '/imagens', [
        ['methods' => 'GET', 'permission_callback' => 'suds_planner_webp_pode', 'callback' => 'suds_planner_webp_rest_lista'],
        ['methods' => 'POST', 'permission_callback' => 'suds_planner_webp_pode', 'callback' => 'suds_planner_webp_rest_config'],
    ]);
    register_rest_route('suds/v1', '/imagens/converter', ['methods' => 'POST', 'permission_callback' => 'suds_planner_webp_pode',
        'callback' => 'suds_planner_webp_rest_converter']);
    register_rest_route('suds/v1', '/imagens/reverter', ['methods' => 'POST', 'permission_callback' => 'suds_planner_webp_pode',
        'callback' => 'suds_planner_webp_rest_reverter']);
});

// ---------- tela: Mídia → WebP (SUDS) ----------
add_action('admin_menu', function () {
    add_media_page('Imagens em WebP', 'WebP (SUDS)', 'manage_options', 'suds-planner-webp', 'suds_planner_webp_tela');
});

function suds_planner_webp_tela() {
    ?>
    <div class="wrap" id="suds-webp"><h1>Imagens em WebP</h1>
      <p class="description">Cada JPG ou PNG ganha uma cópia em WebP, mais leve, e o site passa a mostrar a cópia. O arquivo original fica
        intacto como backup: Reverter apaga a cópia e o site volta ao original na hora (a cópia que um CSS já servido usa fica 7 dias no
        disco, para quem ainda tem a página antiga em cache). A cópia sai sempre do original (nunca de outra cópia), o que já foi
        convertido não é convertido de novo e um WebP de outro conversor nunca é trocado nem apagado.</p>
      <div id="suds-webp-app"><p>Carregando…</p></div></div>
    <?php
}

add_action('admin_enqueue_scripts', function ($hook) {
    if ($hook !== 'media_page_suds-planner-webp') { return; }
    $dir = plugin_dir_url(SUDS_PLANNER_FILE) . 'assets/';
    wp_enqueue_style('suds-planner-webp', $dir . 'imagens.css', [], SUDS_PLANNER_VERSION);
    wp_enqueue_script('suds-planner-webp', $dir . 'imagens.js', [], SUDS_PLANNER_VERSION, true);
    wp_add_inline_script('suds-planner-webp', 'var sudsWebp = ' . wp_json_encode(['api' => esc_url_raw(rest_url('suds/v1/imagens')),
        'nonce' => wp_create_nonce('wp_rest')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
});
