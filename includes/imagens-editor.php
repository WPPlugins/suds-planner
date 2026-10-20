<?php
/**
 * SUDS Planner: os editores de imagem do WordPress (Imagick e GD) com a gravação em WebP que a conversão precisa
 * (includes/imagens.php). Carregado só na hora de converter.
 *
 * A imagem carregada é o ORIGINAL; cada tamanho sai dela, redimensionado como o WordPress faz os tamanhos (mesmo
 * filtro, mesmo corte), e é gravado direto em WebP: o JPG reduzido que o WordPress já comprimiu nunca é a fonte.
 * Foto: WebP com perda na qualidade pedida (sharp YUV no Imagick, cor de borda mais fiel). PNG: WebP sem perda.
 */
if (!defined('ABSPATH')) { exit; }

require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';

trait SUDS_Planner_WebP_Alvos {
    /**
     * Grava as cópias .webp dos tamanhos pedidos. Cada alvo: w, h, crop (o do tamanho registrado) e arquivo (o .webp).
     * Devolve, por arquivo, os bytes gravados ou o WP_Error daquele tamanho.
     */
    public function suds_webp(array $alvos, $qualidade, $sem_perda) {
        $out = [];
        foreach ($alvos as $a) {
            $tam = $this->get_size();
            if ($a['w'] > $tam['width'] + 1 || $a['h'] > $tam['height'] + 1) {
                // maior que a fonte (tamanho antigo que o WordPress deixa na ficha depois de um corte): não vem daqui
                $out[$a['arquivo']] = new WP_Error('suds_webp_maior', 'tamanho maior que a imagem de origem');
                continue;
            }
            $igual = abs($tam['width'] - $a['w']) <= 1 && abs($tam['height'] - $a['h']) <= 1;
            $tmp = $a['arquivo'] . '.tmp';
            $r = $igual ? $this->suds_grava_atual($tmp, $qualidade, $sem_perda) : $this->suds_grava_tamanho($a, $tmp, $qualidade, $sem_perda);
            if (!is_wp_error($r) && !@rename($tmp, $a['arquivo'])) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- arquivo local em uploads/: o .webp so aparece inteiro
                $r = new WP_Error('suds_webp', 'não consegui gravar o WebP em ' . basename($a['arquivo']));
            }
            if (is_wp_error($r) && is_file($tmp)) { wp_delete_file($tmp); }
            $out[$a['arquivo']] = is_wp_error($r) ? $r : (int) filesize($a['arquivo']);
        }
        return $out;
    }
}

class SUDS_Planner_WebP_Imagick extends WP_Image_Editor_Imagick {
    use SUDS_Planner_WebP_Alvos;

    // quantas cores a imagem tem em 200 px amostrados, sem misturar pixels, em 8 bits (foto: milhares; logo, arte com
    // texto, print: poucas)
    public function suds_cores() {
        try {
            $c = $this->image->getImage();
            $f = max(1, max($c->getImageWidth(), $c->getImageHeight()) / 200);
            $c->sampleImage(max(1, (int) round($c->getImageWidth() / $f)), max(1, (int) round($c->getImageHeight() / $f)));
            $c->setImageDepth(8);
            $n = (int) $c->getImageColors();
            $c->clear();
            $c->destroy();
            return $n;
        } catch (Exception $e) {
            return 0;
        }
    }

    protected function suds_grava_tamanho($a, $arquivo, $q, $sem_perda) {
        // como o make_subsize do WordPress: redimensiona uma cópia e a imagem carregada volta intacta para o próximo
        $orig = $this->image->getImage();
        $tam = $this->size;
        $r = $this->resize($a['w'], $a['h'], $a['crop']);
        if (!is_wp_error($r)) { $r = $this->suds_grava($this->image, $arquivo, $q, $sem_perda); }
        $this->image->clear();
        $this->image->destroy();
        $this->image = $orig;
        $this->size = $tam;
        return $r;
    }

    protected function suds_grava_atual($arquivo, $q, $sem_perda) {
        $orig = $this->image;
        $this->image = $orig->getImage();
        $this->strip_meta();        // tira EXIF e afins (fica o perfil de cor), como nos tamanhos do WordPress
        $r = $this->suds_grava($this->image, $arquivo, $q, $sem_perda);
        $this->image->clear();
        $this->image->destroy();
        $this->image = $orig;
        return $r;
    }

    private function suds_grava($im, $arquivo, $q, $sem_perda) {
        try {
            $c = clone $im;
            if ($c->getImageColorspace() === Imagick::COLORSPACE_CMYK) { $c->transformImageColorspace(Imagick::COLORSPACE_SRGB); }
            $c->setImageFormat('WEBP');
            $c->setOption('webp:method', '5');
            if ($sem_perda) {
                $c->setOption('webp:lossless', 'true');
                $c->setImageCompressionQuality(80);     // sem perda: aqui a "qualidade" é o esforço de compressão
            } else {
                $c->setOption('webp:lossless', 'false');
                $c->setOption('webp:use-sharp-yuv', 'true');
                $c->setImageCompressionQuality((int) $q);
            }
            $c->setOption('webp:alpha-quality', '100');
            $ok = $c->writeImage('webp:' . $arquivo);
            $c->clear();
            $c->destroy();
        } catch (Exception $e) {
            return new WP_Error('suds_webp', 'Imagick: ' . $e->getMessage());
        }
        return ($ok && is_file($arquivo)) ? true : new WP_Error('suds_webp', 'o Imagick não gravou o WebP');
    }
}

class SUDS_Planner_WebP_GD extends WP_Image_Editor_GD {
    use SUDS_Planner_WebP_Alvos;

    public function suds_cores() {
        $w = imagesx($this->image);
        $h = imagesy($this->image);
        $f = max(1, max($w, $h) / 200);
        $tw = max(1, (int) round($w / $f));
        $th = max(1, (int) round($h / $f));
        $t = imagecreatetruecolor($tw, $th);
        imagealphablending($t, false);
        imagesavealpha($t, true);
        imagecopyresized($t, $this->image, 0, 0, 0, 0, $tw, $th, $w, $h);        // amostra, sem misturar pixels
        $cores = [];
        for ($y = 0; $y < $th; $y++) {
            for ($x = 0; $x < $tw; $x++) { $cores[imagecolorat($t, $x, $y)] = 1; }
        }
        return count($cores);
    }

    protected function suds_grava_tamanho($a, $arquivo, $q, $sem_perda) {
        $img = $this->_resize($a['w'], $a['h'], $a['crop']);      // imagem nova: a carregada fica intacta
        if (is_wp_error($img)) { return $img; }
        return $this->suds_grava($img, $arquivo, $q, $sem_perda);
    }

    protected function suds_grava_atual($arquivo, $q, $sem_perda) {
        return $this->suds_grava($this->image, $arquivo, $q, $sem_perda);
    }

    private function suds_grava($img, $arquivo, $q, $sem_perda) {
        if (!imageistruecolor($img)) { imagepalettetotruecolor($img); }
        imagealphablending($img, false);
        imagesavealpha($img, true);
        // sem perda só no PHP 8.1+ (IMG_WEBP_LOSSLESS); antes, PNG vai com perda em 90
        $qq = $sem_perda ? (defined('IMG_WEBP_LOSSLESS') ? IMG_WEBP_LOSSLESS : 90) : (int) $q;
        $ok = imagewebp($img, $arquivo, $qq);
        return ($ok && is_file($arquivo)) ? true : new WP_Error('suds_webp', 'o GD não gravou o WebP');
    }
}
