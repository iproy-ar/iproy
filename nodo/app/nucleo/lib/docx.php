<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Ola P (P4), en el núcleo desde la Ola 4: documento .docx nativo (Office Open XML) sin bibliotecas, a partir de un modelo simple. Lo abren Word, LibreOffice y Google Docs.
// Modelo: {titulo, subtitulo?, membrete?: false, bloques: [{tipo: h2|p|tabla|firmas|espacio, texto?, cab?: [..], filas?: [[..]], items?: [..]}]}
// 1.8.1 (parte 13): membrete con el logo del nodo (el de Configuración › Apariencia; si no hay, el de iProy), institución y lema en el encabezado
// de cada página y pie con el nodo y «Página X de Y». Bloques nuevos: nota {numero?, iniciador?, extracto?, lugar?, fecha?}, kpis {items: [{t, v, s?}]},
// lista {items}, qr {texto, pie?}, imagen {base64, ancho_cm?, pie?}, salto. tabla admite anchos: [porcentajes].
declare(strict_types=1);

namespace Nucleo;


/** Nombre de archivo para descargar: sin tildes ni eñes (algunos navegadores descartan el nombre si no es ASCII) y sin caracteres raros. */
function nombre_archivo(string $n, string $ext): string {
    $a = strtr($n, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
        'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u', 'â' => 'a', 'ê' => 'e', 'ô' => 'o', 'ã' => 'a', 'õ' => 'o', 'ç' => 'c', 'Ç' => 'C', 'º' => 'o', 'ª' => 'a']);   // sin depender del locale del servidor
    $a = preg_replace('/[^A-Za-z0-9._-]+/', '_', $a) ?: 'documento';
    $a = trim(substr($a, 0, 150), '_.') ?: 'documento';
    return str_ends_with(strtolower($a), '.' . $ext) ? $a : $a . '.' . $ext;
}
/** Datos del membrete: logo (bytes y tipo), institución y lema de Configuración › Apariencia; sin logo propio va el de iProy. */
function membrete_datos(): array {
    $a = apariencia(); $f = '';
    if (imagen_url((string) $a['logo']) && is_file($x = dir_imagenes() . '/' . $a['logo'])) $f = $x;
    if ($f === '' && is_file($x = dirname(__DIR__, 2) . '/app/logo.png')) $f = $x;
    $b = $f !== '' ? (string) @file_get_contents($f) : ''; $t = $b !== '' ? @getimagesizefromstring($b) : false;
    if (!$t || !in_array($t[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) $b = '';
    return ['institucion' => trim((string) $a['institucion']) ?: (string) (producto()['nombre'] ?? 'iProy'), 'lema' => trim((string) $a['lema']), 'nodo' => (string) (nodo()['nombre'] ?? ''),
        'logo' => $b, 'logo_ext' => $b !== '' && $t[2] === IMAGETYPE_JPEG ? 'jpeg' : 'png', 'logo_w' => $b !== '' ? (int) $t[0] : 0, 'logo_h' => $b !== '' ? (int) $t[1] : 0, 'propio' => $f !== '' && !str_ends_with($f, '/app/logo.png')];
}
function docx(array $m): string {
    if (!class_exists(\ZipArchive::class)) throw new Fallo(501, 'Falta la extensión zip de PHP para armar el documento');
    $x = fn($t) => htmlspecialchars(mb_substr((string) $t, 0, 4000), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $run = function (string $t, bool $neg = false, ?int $tam = null, ?string $color = null) use ($x): string {
        $pr = ($neg ? '<w:b/>' : '') . ($color ? "<w:color w:val=\"$color\"/>" : '') . ($tam ? "<w:sz w:val=\"$tam\"/><w:szCs w:val=\"$tam\"/>" : '');
        $l = explode("\n", $t); $o = '';
        foreach ($l as $i => $s) $o .= ($i ? '<w:r><w:br/></w:r>' : '') . '<w:r>' . ($pr ? "<w:rPr>$pr</w:rPr>" : '') . '<w:t xml:space="preserve">' . $x($s) . '</w:t></w:r>';
        return $o;
    };
    $par = fn(string $runs, string $estilo = '', string $extra = '') => '<w:p>' . ($estilo || $extra ? '<w:pPr>' . ($estilo ? "<w:pStyle w:val=\"$estilo\"/>" : '') . $extra . '</w:pPr>' : '') . $runs . '</w:p>';
    $ancho = 9638;   // A4 con márgenes de 2 cm, en vigésimos de punto
    // imágenes (logo del membrete, QR, gráficos): cada una es un archivo en word/media y una relación de la parte que la usa
    $medios = []; $rels = ['doc' => [], 'hdr' => []];
    $imagen = function (string $bytes, string $ext, float $anchoCm, int $pw, int $ph, string $parte = 'doc') use (&$medios, &$rels): string {
        $n = count($medios) + 1; $arch = "imagen$n.$ext"; $medios[$arch] = $bytes; $rid = 'rIdImg' . $n; $rels[$parte][$rid] = $arch;
        $cx = (int) round($anchoCm * 360000); $cy = (int) round($cx * $ph / max(1, $pw));
        return '<w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="' . $cx . '" cy="' . $cy . '"/><wp:docPr id="' . $n . '" name="Imagen ' . $n . '"/>'
            . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:nvPicPr><pic:cNvPr id="' . $n . '" name="' . $arch . '"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
    };
    $sinBorde = '<w:tblBorders>' . implode('', array_map(fn($b) => "<w:$b w:val=\"nil\"/>", ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'])) . '</w:tblBorders>';
    $tabla = function (?array $cab, array $filas, array $anchos = []) use ($run, $par, $ancho): string {
        $n = max(1, count($cab ?? ($filas[0] ?? [1]))); $w = intdiv($ancho, $n);
        $anchos = array_values(array_filter(array_map('floatval', $anchos), fn($v) => $v > 0));
        if (count($anchos) === $n) return (function () use ($cab, $filas, $anchos, $n, $run, $par, $ancho): string {   // anchos por columna (porcentajes)
            $t = array_sum($anchos); $ws = array_map(fn($v) => (int) round($ancho * $v / $t), $anchos);
            $bord = '<w:tblBorders>' . implode('', array_map(fn($b) => "<w:$b w:val=\"single\" w:sz=\"4\" w:space=\"0\" w:color=\"999999\"/>", ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'])) . '</w:tblBorders>';
            $o = "<w:tbl><w:tblPr><w:tblW w:w=\"$ancho\" w:type=\"dxa\"/>$bord<w:tblLayout w:type=\"fixed\"/><w:tblCellMar><w:left w:w=\"80\" w:type=\"dxa\"/><w:right w:w=\"80\" w:type=\"dxa\"/></w:tblCellMar></w:tblPr><w:tblGrid>" . implode('', array_map(fn($x) => "<w:gridCol w:w=\"$x\"/>", $ws)) . '</w:tblGrid>';
            $celda = fn($v, bool $c, int $i) => "<w:tc><w:tcPr><w:tcW w:w=\"{$ws[$i]}\" w:type=\"dxa\"/>" . ($c ? '<w:shd w:val="clear" w:color="auto" w:fill="E8F1FB"/>' : '') . '</w:tcPr>' . $par($run((string) ($v ?? ''), $c, 20), '', '<w:spacing w:before="20" w:after="20"/>') . '</w:tc>';
            if ($cab) $o .= '<w:tr><w:trPr><w:tblHeader/></w:trPr>' . implode('', array_map(fn($v, $i) => $celda($v, true, $i), array_slice(array_pad(array_values($cab), $n, ''), 0, $n), range(0, $n - 1))) . '</w:tr>';
            foreach ($filas as $f) $o .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>' . implode('', array_map(fn($v, $i) => $celda($v, false, $i), array_pad(array_slice(array_values((array) $f), 0, $n), $n, ''), range(0, $n - 1))) . '</w:tr>';
            return $o . '</w:tbl>' . $par('');
        })();
        $bord = '<w:tblBorders>' . implode('', array_map(fn($b) => "<w:$b w:val=\"single\" w:sz=\"4\" w:space=\"0\" w:color=\"999999\"/>", ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'])) . '</w:tblBorders>';
        $o = "<w:tbl><w:tblPr><w:tblW w:w=\"$ancho\" w:type=\"dxa\"/>$bord<w:tblLayout w:type=\"fixed\"/><w:tblCellMar><w:left w:w=\"80\" w:type=\"dxa\"/><w:right w:w=\"80\" w:type=\"dxa\"/></w:tblCellMar></w:tblPr><w:tblGrid>" . str_repeat("<w:gridCol w:w=\"$w\"/>", $n) . '</w:tblGrid>';
        $celda = fn($v, bool $c) => "<w:tc><w:tcPr><w:tcW w:w=\"$w\" w:type=\"dxa\"/>" . ($c ? '<w:shd w:val="clear" w:color="auto" w:fill="E8F1FB"/>' : '') . '</w:tcPr>' . $par($run((string) ($v ?? ''), $c, 20), '', '<w:spacing w:before="20" w:after="20"/>') . '</w:tc>';
        if ($cab) $o .= '<w:tr><w:trPr><w:tblHeader/></w:trPr>' . implode('', array_map(fn($v) => $celda($v, true), $cab)) . '</w:tr>';
        foreach ($filas as $f) $o .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>' . implode('', array_map(fn($v) => $celda($v, false), array_pad(array_slice(array_values((array) $f), 0, $n), $n, ''))) . '</w:tr>';
        return $o . '</w:tbl>' . $par('');
    };
    $cuerpo = $par($run((string) ($m['titulo'] ?? 'Documento')), 'Titulo');
    if (!empty($m['subtitulo'])) $cuerpo .= $par($run((string) $m['subtitulo'], false, 20, '555555'));
    foreach (array_slice((array) ($m['bloques'] ?? []), 0, 400) as $b) {
        $t = (string) ($b['tipo'] ?? 'p');
        if ($t === 'h2') $cuerpo .= $par($run((string) ($b['texto'] ?? '')), 'Titulo2');
        elseif ($t === 'h3') $cuerpo .= $par($run((string) ($b['texto'] ?? ''), true, 22, '1E3A5F'), '', '<w:keepNext/><w:spacing w:before="120" w:after="60"/>');   // 1.8.1: subtítulo dentro de una sección
        elseif ($t === 'p') $cuerpo .= $par((isset($b['fuerte']) ? $run((string) $b['fuerte'] . ' ', true) : '') . $run((string) ($b['texto'] ?? '')));   // «fuerte»: arranque en negrita
        elseif ($t === 'espacio') $cuerpo .= str_repeat($par(''), max(1, min(10, (int) ($b['lineas'] ?? 1))));
        elseif ($t === 'tabla') $cuerpo .= $tabla(isset($b['cab']) ? array_slice((array) $b['cab'], 0, 12) : null, array_slice((array) ($b['filas'] ?? []), 0, 500), array_slice((array) ($b['anchos'] ?? []), 0, 12));
        elseif ($t === 'salto') $cuerpo .= '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
        elseif ($t === 'lista') { foreach (array_slice((array) ($b['items'] ?? []), 0, 200) as $it) $cuerpo .= $par($run('•  ' . (string) $it), '', '<w:ind w:left="340" w:hanging="340"/>'); }
        elseif ($t === 'nota') {   // bloque de nota: lugar y fecha a la derecha; número, iniciador y extracto
            $cuerpo .= $par($run(trim((string) ($b['lugar'] ?? '') . ', ' . (string) ($b['fecha'] ?? date('d/m/Y')), ', ')), '', '<w:jc w:val="right"/>');
            $f = [];
            foreach (['numero' => 'Nota N.º', 'iniciador' => 'Iniciador', 'destinatario' => 'Para', 'extracto' => 'Extracto'] as $k => $et) if (isset($b[$k])) $f[] = [$et, (string) $b[$k] !== '' ? (string) $b[$k] : '________ / ' . date('Y')];
            if ($f) { $w1 = 1900; $w2 = $ancho - $w1;
                $cuerpo .= "<w:tbl><w:tblPr><w:tblW w:w=\"$ancho\" w:type=\"dxa\"/>$sinBorde<w:tblLayout w:type=\"fixed\"/></w:tblPr><w:tblGrid><w:gridCol w:w=\"$w1\"/><w:gridCol w:w=\"$w2\"/></w:tblGrid>"
                    . implode('', array_map(fn($x) => "<w:tr><w:tc><w:tcPr><w:tcW w:w=\"$w1\" w:type=\"dxa\"/></w:tcPr>" . $par($run($x[0] . ':', true), '', '<w:spacing w:after="20"/>') . "</w:tc><w:tc><w:tcPr><w:tcW w:w=\"$w2\" w:type=\"dxa\"/></w:tcPr>" . $par($run($x[1]), '', '<w:spacing w:after="20"/>') . '</w:tc></w:tr>', $f)) . '</w:tbl>' . $par(''); }
        }
        elseif ($t === 'kpis') {   // tarjetas de indicadores, hasta 4 por fila
            foreach (array_chunk(array_slice((array) ($b['items'] ?? []), 0, 16), 4) as $fila) {
                $n = count($fila); $w = intdiv($ancho, $n);
                $bord = '<w:tblBorders>' . implode('', array_map(fn($x) => "<w:$x w:val=\"single\" w:sz=\"12\" w:space=\"0\" w:color=\"FFFFFF\"/>", ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'])) . '</w:tblBorders>';
                $cuerpo .= "<w:tbl><w:tblPr><w:tblW w:w=\"$ancho\" w:type=\"dxa\"/>$bord<w:tblLayout w:type=\"fixed\"/><w:tblCellMar><w:top w:w=\"80\" w:type=\"dxa\"/><w:left w:w=\"120\" w:type=\"dxa\"/><w:bottom w:w=\"80\" w:type=\"dxa\"/><w:right w:w=\"120\" w:type=\"dxa\"/></w:tblCellMar></w:tblPr><w:tblGrid>" . str_repeat("<w:gridCol w:w=\"$w\"/>", $n) . '</w:tblGrid><w:tr><w:trPr><w:cantSplit/></w:trPr>'
                    . implode('', array_map(fn($k) => "<w:tc><w:tcPr><w:tcW w:w=\"$w\" w:type=\"dxa\"/><w:shd w:val=\"clear\" w:color=\"auto\" w:fill=\"F2F5F9\"/></w:tcPr>"
                        . $par($run(mb_strtoupper((string) ($k['t'] ?? '')), true, 16, '5F6B7A'), '', '<w:spacing w:after="0"/>') . $par($run((string) ($k['v'] ?? '—'), true, 32, '0D47A1'), '', '<w:spacing w:after="0"/>')
                        . $par($run((string) ($k['s'] ?? ''), false, 16, '5F6B7A'), '', '<w:spacing w:after="0"/>') . '</w:tc>', $fila)) . '</w:tr></w:tbl>' . $par('');
            }
        }
        elseif ($t === 'qr' || $t === 'imagen') {
            $bytes = ''; $ext = 'png'; $cm = 3.2;
            if ($t === 'qr') { $tx = (string) ($b['texto'] ?? ''); if ($tx !== '' && strlen($tx) <= 213) $bytes = qr_png($tx, 6); }
            else { $bytes = (string) base64_decode(preg_replace('#^data:image/[a-z]+;base64,#', '', (string) ($b['base64'] ?? '')), true); $cm = max(2.0, min(17.0, (float) ($b['ancho_cm'] ?? 16))); if (strlen($bytes) > 1500000) $bytes = ''; }
            $ti = $bytes !== '' ? @getimagesizefromstring($bytes) : false;
            if ($ti && in_array($ti[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
                if ($ti[2] === IMAGETYPE_JPEG) $ext = 'jpeg';
                $cuerpo .= $par($imagen($bytes, $ext, $cm, (int) $ti[0], (int) $ti[1]), '', '<w:jc w:val="center"/><w:spacing w:after="0"/>');
                if (!empty($b['pie'])) $cuerpo .= $par($run((string) $b['pie'], false, 16, '5F6B7A'), '', '<w:jc w:val="center"/>');
            }
        }
        elseif ($t === 'firmas') {
            $it = array_slice((array) ($b['items'] ?? []), 0, 4); $n = max(1, count($it)); $w = intdiv($ancho, $n);
            $cuerpo .= $par('') . $par('') . "<w:tbl><w:tblPr><w:tblW w:w=\"$ancho\" w:type=\"dxa\"/><w:tblLayout w:type=\"fixed\"/></w:tblPr><w:tblGrid>" . str_repeat("<w:gridCol w:w=\"$w\"/>", $n) . '</w:tblGrid><w:tr>'
                . implode('', array_map(fn($s) => "<w:tc><w:tcPr><w:tcW w:w=\"$w\" w:type=\"dxa\"/></w:tcPr>" . $par($run('______________________')  , '', '<w:jc w:val="center"/>') . $par($run((string) $s, false, 18), '', '<w:jc w:val="center"/>') . '</w:tc>', $it)) . '</w:tr></w:tbl>';
        }
    }
    $NS = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"';
    $conM = ($m['membrete'] ?? true) !== false; $hdr = ''; $ftr = '';
    if ($conM) {
        $M = membrete_datos(); $w1 = $M['logo'] !== '' ? 1500 : 0; $w2 = $ancho - $w1;
        $txt = $par($run($M['institucion'], true, 24, '1E3A5F'), '', '<w:spacing w:after="0"/>') . ($M['lema'] !== '' ? $par($run($M['lema'], false, 17, '5F6B7A'), '', '<w:spacing w:after="0"/>') : '')
            . ($M['nodo'] !== '' && $M['nodo'] !== $M['institucion'] ? $par($run($M['nodo'], false, 17, '5F6B7A'), '', '<w:spacing w:after="0"/>') : '');
        $linea = '<w:tblBorders><w:top w:val="nil"/><w:left w:val="nil"/><w:bottom w:val="single" w:sz="8" w:space="0" w:color="1E3A5F"/><w:right w:val="nil"/><w:insideH w:val="nil"/><w:insideV w:val="nil"/></w:tblBorders>';
        $hdr = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:hdr ' . $NS . "><w:tbl><w:tblPr><w:tblW w:w=\"$ancho\" w:type=\"dxa\"/>$linea<w:tblLayout w:type=\"fixed\"/></w:tblPr><w:tblGrid>" . ($w1 ? "<w:gridCol w:w=\"$w1\"/>" : '') . "<w:gridCol w:w=\"$w2\"/></w:tblGrid><w:tr>"
            . ($w1 ? "<w:tc><w:tcPr><w:tcW w:w=\"$w1\" w:type=\"dxa\"/><w:vAlign w:val=\"center\"/></w:tcPr>" . $par($imagen($M['logo'], $M['logo_ext'], min(2.2, 1.5 * $M['logo_w'] / max(1, $M['logo_h'])), $M['logo_w'], $M['logo_h'], 'hdr'), '', '<w:spacing w:after="40"/>') . '</w:tc>' : '')
            . "<w:tc><w:tcPr><w:tcW w:w=\"$w2\" w:type=\"dxa\"/><w:vAlign w:val=\"center\"/></w:tcPr>$txt</w:tc></w:tr></w:tbl>" . $par('', '', '<w:spacing w:after="0"/>') . '</w:hdr>';
        $campo = fn(string $c) => '<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="5F6B7A"/></w:rPr><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="5F6B7A"/></w:rPr><w:instrText xml:space="preserve"> ' . $c . ' </w:instrText></w:r><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="5F6B7A"/></w:rPr><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="5F6B7A"/></w:rPr><w:t>1</w:t></w:r><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="5F6B7A"/></w:rPr><w:fldChar w:fldCharType="end"/></w:r>';
        $ftr = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:ftr ' . $NS . '>' . $par($run(trim((string) ($m['pie'] ?? ($M['institucion'] . ' · generado con iProy el ' . date('d/m/Y H:i'))) . ' · Página '), false, 16, '5F6B7A') . $campo('PAGE') . $run(' de ', false, 16, '5F6B7A') . $campo('NUMPAGES'), '', '<w:pBdr><w:top w:val="single" w:sz="4" w:space="4" w:color="BFC8D4"/></w:pBdr><w:jc w:val="center"/>') . '</w:ftr>';
    }
    $doc = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document ' . $NS . '><w:body>'
        . $cuerpo . '<w:sectPr>' . ($conM ? '<w:headerReference w:type="default" r:id="rIdHdr"/><w:footerReference w:type="default" r:id="rIdFtr"/>' : '') . '<w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="' . ($conM ? 1984 : 1134) . '" w:right="1134" w:bottom="1134" w:left="1134" w:header="567" w:footer="567" w:gutter="0"/></w:sectPr></w:body></w:document>';
    $estilos = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri" w:eastAsia="Calibri"/><w:sz w:val="22"/><w:szCs w:val="22"/><w:lang w:val="es-AR"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after="80"/></w:pPr></w:pPrDefault></w:docDefaults>'
        . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style>'
        . '<w:style w:type="paragraph" w:styleId="Titulo"><w:name w:val="Title"/><w:basedOn w:val="Normal"/><w:pPr><w:spacing w:after="60"/></w:pPr><w:rPr><w:b/><w:color w:val="0D47A1"/><w:sz w:val="32"/><w:szCs w:val="32"/></w:rPr></w:style>'
        . '<w:style w:type="paragraph" w:styleId="Titulo2"><w:name w:val="heading 2"/><w:basedOn w:val="Normal"/><w:pPr><w:keepNext/><w:spacing w:before="240" w:after="80"/><w:outlineLvl w:val="1"/></w:pPr><w:rPr><w:b/><w:color w:val="1E3A5F"/><w:sz w:val="26"/><w:szCs w:val="26"/></w:rPr></w:style>'
        . '<w:style w:type="table" w:default="1" w:styleId="TablaNormal"><w:name w:val="Normal Table"/><w:tblPr><w:tblInd w:w="0" w:type="dxa"/><w:tblCellMar><w:top w:w="0" w:type="dxa"/><w:left w:w="108" w:type="dxa"/><w:bottom w:w="0" w:type="dxa"/><w:right w:w="108" w:type="dxa"/></w:tblCellMar></w:tblPr></w:style></w:styles>';
    $ahora = gmdate('Y-m-d\TH:i:s\Z');
    $relImg = fn(array $l) => implode('', array_map(fn($id, $a) => '<Relationship Id="' . $id . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/' . $a . '"/>', array_keys($l), $l));
    $partes = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/><Default Extension="jpeg" ContentType="image/jpeg"/>' . ($conM ? '<Override PartName="/word/header1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/><Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>' : '') . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/><Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/></Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/></Relationships>',
        'word/_rels/document.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>' . $relImg($rels['doc'])
            . ($conM ? '<Relationship Id="rIdHdr" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header" Target="header1.xml"/><Relationship Id="rIdFtr" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/>' : '') . '</Relationships>',
        'word/document.xml' => $doc, 'word/styles.xml' => $estilos,
        'docProps/core.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>' . $x($m['titulo'] ?? '') . '</dc:title><dc:creator>iProy</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . $ahora . '</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">' . $ahora . '</dcterms:modified></cp:coreProperties>',
        'docProps/app.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>iProy</Application></Properties>',
    ];
    $tmp = tempnam(sys_get_temp_dir(), 'docx'); $z = new \ZipArchive();
    if ($z->open($tmp, \ZipArchive::OVERWRITE) !== true) throw new Fallo(500, 'No se pudo armar el documento');
    if ($conM) $partes += ['word/header1.xml' => $hdr, 'word/footer1.xml' => $ftr,
        'word/_rels/header1.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $relImg($rels['hdr']) . '</Relationships>'];
    foreach ($medios as $a => $bytes) $partes['word/media/' . $a] = $bytes;
    foreach ($partes as $n => $c) $z->addFromString($n, $c);
    $z->close(); $b = (string) file_get_contents($tmp); @unlink($tmp);
    return $b;
}
