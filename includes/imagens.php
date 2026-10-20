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
 *   arte com texto ou print: WebP sem perda.
 *   Se o WebP não sair menor que o original, aquele tamanho fica no original ("mantida").
 * - No site (nunca no admin, no feed ou nos editores visuais), o endereço de cada imagem que tem cópia passa para o
 *   .webp: img, srcset, fundos no estilo da página e nos dados do Elementor, e os CSS que os construtores gravam em
 *   uploads/ (o do Elementor ganha uma cópia .suds-webp.css com os endereços trocados). As meta tags (og:image) ficam
 *   no original. O banco não muda: nenhum post passa a apontar para o .webp.
 * - Reverter apaga as cópias: o site volta ao original na hora (o plugin limpa o cache de página dos plugins conhecidos).
 * - Imagens novas: convertidas sozinhas logo depois do envio (WP-Cron), depois da primeira conversão.
 * - Tela: Mídia → WebP (SUDS), com a lista do original e da convertida, Converter e Reverter.
 * - REST suds/v1/imagens (token do Planner, ou administrador logado): o Planner e o Claude veem e comandam.
 * - Com outro plugin que serve WebP (EWWW, ShortPixel, Imagify, WebP Express, Converter for Media...) ativo, nada
 *   disto roda: a tela avisa.
 * Tudo funciona em qualquer site, com ou sem o token do Planner.
 */
if (!defined('ABSPATH')) { exit; }

define('SUDS_PLANNER_WEBP_TIPOS', ['image/jpeg', 'image/png']);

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

// grava só o que mudou: o que nunca foi escolhido segue o padrão (que pode mudar numa versão nova)
function suds_planner_webp_cfg_grava(array $mudar) {
    $o = get_option('suds_planner_webp', []);
    update_option('suds_planner_webp', array_merge(is_array($o) ? $o : [], $mudar));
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
    if ($s === '' && function_exists('imagewebp') && function_exists('gd_info')) {
        $i = gd_info();
        if (!empty($i['WebP Support'])) { $s = 'gd'; }
    }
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
 * convertida não muda (nunca reconverte o que existe). Com $de_novo, uma imagem com erro tenta outra vez.
 */
function suds_planner_webp_converter($id, $de_novo = false) {
    $id = (int) $id;
    $mime = get_post_mime_type($id);
    if (!in_array($mime, SUDS_PLANNER_WEBP_TIPOS, true)) {
        return ['id' => $id, 'situacao' => 'nao', 'erro' => $mime === 'image/webp' ? 'já é WebP' : 'só JPG e PNG viram WebP'];
    }
    $sit = suds_planner_webp_situacao($id);
    if ($sit === 'erro' && !$de_novo) { return ['id' => $id, 'situacao' => 'erro', 'erro' => (string) (suds_planner_webp_registro($id)['erro'] ?? '')]; }
    $arq = get_attached_file($id);
    $meta = wp_get_attachment_metadata($id);
    if (!$arq || !is_file($arq) || !is_array($meta)) {
        // item da biblioteca sem o arquivo no servidor: sai das pendentes (a fila e o botão não ficam presos nele);
        // Converter de novo tenta outra vez
        update_post_meta($id, '_suds_webp', ['v' => 1, 'fonte' => '', 'em' => time(), 'itens' => [], 'falhas' => 2, 'erro' => 'o arquivo não está no servidor']);
        update_post_meta($id, '_suds_webp_ok', 'erro');
        return ['id' => $id, 'situacao' => 'erro', 'erro' => 'o arquivo não está no servidor'];
    }
    $alvos = suds_planner_webp_alvos($arq, $meta);
    $reg = suds_planner_webp_registro($id);
    $fonte = suds_planner_webp_fonte_assinatura($arq);
    $itens = (isset($reg['itens']) && is_array($reg['itens'])) ? $reg['itens'] : [];
    if ($reg && ($reg['fonte'] ?? '') !== $fonte) {
        // o original mudou (editado no WordPress, recomprimido por outro plugin): as cópias dele saem do disco antes,
        // para o site nunca mostrar a imagem velha, e tudo é refeito a partir do original novo
        foreach (array_keys($itens) as $rel) { suds_planner_webp_apaga_copia($rel); }
        $itens = [];
    }
    $faltam = [];
    foreach ($alvos as $rel => $a) {
        $it = $itens[$rel] ?? null;
        if (is_array($it) && ((int) $it['webp'] === 0 || is_file($a['arquivo']))) { continue; }     // já feito: não refaz
        $faltam[$rel] = $a;
    }
    if (!$faltam && in_array($sit, ['convertida', 'mantida'], true)) {
        return ['id' => $id, 'situacao' => $sit, 'convertidos' => 0, 'ja' => true, 'erro' => ''];
    }
    foreach (array_diff_key($itens, $alvos) as $rel => $it) { suds_planner_webp_apaga_copia($rel); }   // tamanho que a imagem não tem mais
    $erros = [];
    if ($faltam) {
        if (suds_planner_webp_suporte() === '') { return ['id' => $id, 'situacao' => $sit, 'erro' => 'o servidor do site não grava WebP']; }
        $ed = suds_planner_webp_editor($id, $arq, $meta);
        if (is_wp_error($ed)) {
            $erros[] = $ed->get_error_message();
        } else {
            // PNG que é foto (milhares de cores) vai com perda, como as fotos; logo, arte com texto e print (poucas
            // cores) vão sem perda. Medido em 20/10: fotos 4.600 a 23.000 cores, gráficos e prints até 200
            $sem_perda = $mime === 'image/png' && (!method_exists($ed, 'suds_cores') || $ed->suds_cores() < 4000);
            $q = suds_planner_webp_cfg()['qualidade'];
            $res = $ed->suds_webp(array_values($faltam), $q, $sem_perda);
            foreach ($faltam as $rel => $a) {
                $r = $res[$a['arquivo']] ?? new WP_Error('suds_webp', 'sem resultado');
                $o = (int) filesize($a['orig']);
                $motivo = '';
                if (is_wp_error($r)) {
                    // tamanho que não sai da fonte (maior que ela, ou o WordPress não acha a medida): fica no original
                    if (!in_array($r->get_error_code(), ['suds_webp_maior', 'error_getting_dimensions'], true)) {
                        $erros[] = wp_basename($a['orig']) . ': ' . $r->get_error_message();
                        continue;
                    }
                    $r = 0;
                    $motivo = 'fonte';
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
                $itens[$rel] = ['orig' => $o, 'webp' => (int) $r, 'q' => $sem_perda ? 'sem_perda' : $q] + ($motivo ? ['motivo' => $motivo] : []);
            }
        }
    }
    $falhas = $erros ? (int) ($reg['falhas'] ?? 0) + 1 : 0;
    $reg = ['v' => 1, 'fonte' => $fonte, 'em' => time(), 'itens' => array_intersect_key($itens, $alvos), 'falhas' => $falhas,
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
            'orig' => $o, 'webp' => $w, 'erro' => $reg['erro']];
}

// só apaga o que o plugin gravou (foto.jpg.webp, nunca o original)
function suds_planner_webp_apaga_copia($rel) {
    $f = suds_planner_webp_base() . $rel . '.webp';
    if (strpos($rel, '..') === false && preg_match('/\.(jpe?g|png)\.webp$/i', $f) && is_file($f)) { wp_delete_file($f); }
}

// reverter: apaga as cópias da imagem e o registro; o site volta a usar o original
function suds_planner_webp_reverter($id) {
    $id = (int) $id;
    $reg = suds_planner_webp_registro($id);
    $rels = array_keys((array) ($reg['itens'] ?? []));
    $arq = get_attached_file($id);
    $meta = wp_get_attachment_metadata($id);
    if ($arq && is_array($meta)) { $rels = array_merge($rels, array_keys(suds_planner_webp_alvos($arq, $meta))); }
    foreach (array_unique($rels) as $rel) { suds_planner_webp_apaga_copia($rel); }
    delete_post_meta($id, '_suds_webp');
    delete_post_meta($id, '_suds_webp_ok');
    delete_post_meta($id, '_suds_webp_bytes');
    return ['id' => $id, 'situacao' => suds_planner_webp_situacao($id)];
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
    $tem =function ($abs) { return $abs && is_file($abs . '.webp'); };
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
    $q = '';
    foreach ((array) ($reg['itens'] ?? []) as $it) { $q = (string) ($it['q'] ?? ''); }
    $bytes = $arq && is_file($arq) ? (int) filesize($arq) : 0;
    return ['id' => (int) $id, 'titulo' => get_the_title($id), 'arquivo' => $arq ? wp_basename($arq) : '', 'tipo' => get_post_mime_type($id),
            'largura' => (int) ($meta['width'] ?? 0), 'altura' => (int) ($meta['height'] ?? 0),
            'url' => $url, 'url_webp' => $tem($arq) ? $url . '.webp' : '',
            'miniatura' => $mini_url, 'miniatura_webp' => $tem($mini_abs) ? $mini_url . '.webp' : '',
            'bytes' => $bytes, 'bytes_webp' => $tem($arq) ? (int) filesize($arq . '.webp') : 0,
            'tamanhos' => $arq ? count(suds_planner_webp_alvos($arq, $meta)) : 0, 'total_antes' => $o, 'total_depois' => $w,
            'economia' => $o > 0 ? round(100 * ($o - $w) / $o, 1) : 0, 'situacao' => suds_planner_webp_situacao($id),
            'qualidade' => $q, 'em' => !empty($reg['em']) ? gmdate('c', (int) $reg['em']) : '', 'erro' => (string) ($reg['erro'] ?? '')];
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
    $lista = $ids ?: suds_planner_webp_consulta('com_copia', 1, 200)->posts;
    $feitas = [];
    foreach ($lista as $id) {
        if (microtime(true) > $ate) { break; }
        $feitas[] = suds_planner_webp_reverter((int) $id);
    }
    if ($feitas) { suds_planner_webp_cfg_grava(['mudou' => time()]); }
    return $feitas;
}

// cópias dos CSS (uploads/.../x.suds-webp.css) gravadas pelo plugin
function suds_planner_webp_apaga_css() {
    $lista = get_option('suds_planner_webp_css', []);
    foreach ((array) $lista as $rel) {
        $f = suds_planner_webp_base() . $rel;
        if (strpos($rel, '..') === false && substr($f, -14) === '.suds-webp.css' && is_file($f)) { wp_delete_file($f); }
    }
    delete_option('suds_planner_webp_css');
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
    if (get_post_meta($id, '_suds_webp', true)) { suds_planner_webp_reverter($id); }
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

// imagem com cópia: o endereço ganha .webp no fim (foto.jpg → foto.jpg.webp); sem cópia (ou mantida), fica
function suds_planner_webp_troca_img($m) {
    static $tem = [];
    $rel = suds_planner_webp_rel($m, $m['ext']);
    if ($rel === '') { return $m[0]; }
    if (!isset($tem[$rel])) { $tem[$rel] = is_file(suds_planner_webp_base() . $rel . '.webp'); }
    return $tem[$rel] ? $m[0] . '.webp' : $m[0];
}

// CSS em uploads/ (o Elementor grava o de cada página): troca pela cópia com os endereços das imagens trocados
function suds_planner_webp_troca_css($m) {
    $rel = suds_planner_webp_rel($m, 'css');
    if ($rel === '' || substr($rel, -14) === '.suds-webp.css') { return $m[0]; }
    $abs = suds_planner_webp_base() . $rel;
    if (!is_file($abs)) { return $m[0]; }
    $copia = substr($abs, 0, -4) . '.suds-webp.css';
    $mudou = suds_planner_webp_cfg()['mudou'];
    if (!is_file($copia) || filemtime($copia) < max((int) filemtime($abs), $mudou)) {
        $css = file_get_contents($abs); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- arquivo local em uploads/
        if (!is_string($css)) { return $m[0]; }
        $novo = preg_replace_callback(suds_planner_webp_re('jpe?g|png'), 'suds_planner_webp_troca_img', $css);
        if (!is_string($novo) || file_put_contents($copia, $novo) === false) { return $m[0]; } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- copia local em uploads/, apagada ao reverter
        $lista = (array) get_option('suds_planner_webp_css', []);
        $crel = substr($rel, 0, -4) . '.suds-webp.css';
        if (!in_array($crel, $lista, true) && count($lista) < 5000) {
            $lista[] = $crel;
            update_option('suds_planner_webp_css', $lista, false);
        }
    }
    return substr($m[0], 0, -4) . '.suds-webp.css';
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
        suds_planner_webp_apaga_css();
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
        intacto como backup: Reverter apaga a cópia e o site volta ao original na hora. A cópia sai sempre do original (nunca de outra
        cópia) e o que já foi convertido não é convertido de novo.</p>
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
