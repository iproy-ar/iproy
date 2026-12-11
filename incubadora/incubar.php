<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
/**
 * Incubadora de software: crea, a partir de la distribución base (../nodo), un sistema de gestión propio,
 * operativo en minutos, estandarizado (PIM / HL7 FHIR R4, ISA-18.2, EN 13306, ISO 14224) y libre (AGPL-3.0-or-later).
 *
 *   php incubar.php nuevo --nombre Colmen [--sigla CLM] [--destino ../../Colmen] [--color "#0b6e4f"] [--plantilla gestion-mantenimiento] [--version 0.2.0]
 *                         [--descripcion "…"] [--fuente https://…/colmen]
 *   php incubar.php modulo <id> --nombre "Calibraciones" --campos "equipo:texto!,fecha:fecha!,resultado:opcion(apto|no-apto),patron:texto"
 *                         [--destino ../nodo/modulos] [--ver GM,EJ,CI] [--editar GM]
 *   php incubar.php actualizar <carpeta-del-producto> [--sumar migracion]   código nuevo para un producto ya instalado, sin tocar sus datos
 *   php incubar.php verificar <carpeta>          licencias, cabeceras SPDX, manifiestos, secretos y datos institucionales
 *   php incubar.php plantillas                    lista las plantillas
 *
 * Reglas que la incubadora garantiza (y `verificar` controla):
 *  - El derivado conserva la licencia AGPL-3.0-or-later y los avisos de copyright del original (AGPL §4-§5) y suma los suyos.
 *  - Los espacios de nombres canónicos de PIM (https://iproy.com.ar/fhir y su alias /pim) NO se renombran: son del estándar, no del producto;
 *    así un nodo Colmen y uno iProy se entienden sin alias.
 *  - El protocolo de colmena («colmena/1») es neutral: los derivados se reconocen entre sí.
 *  - Nunca se copian data/, runtime/, descargas/ ni secretos: el derivado nace vacío y genera sus claves al instalarse.
 */
declare(strict_types=1);

// Extensiones obligatorias: en Windows el PHP oficial las trae desactivadas (1.3.1).
foreach (['mbstring' => 'mbstring', 'json' => 'json'] as $ext => $ini) {
    if (!extension_loaded($ext)) {
        fwrite(STDERR, "✖ A tu PHP le falta la extensión «{$ext}».\n"
            . "  Abrí el php.ini que muestra `php --ini` y quitá el ; de la línea ;extension=$ini\n"
            . "  (en Windows, si no hay php.ini: copiá php.ini-development como php.ini en la carpeta de php.exe).\n"
            . "  Guía: https://iproy.com.ar/pim/instalar\n");
        exit(2);
    }
}

const TEXTO = ['php', 'js', 'mjs', 'json', 'md', 'sql', 'sh', 'ps1', 'bat', 'txt', 'tpl', 'css', 'html', 'yaml', 'yml', 'toml', 'xml', 'svg', 'ini', ''];
const EXCLUIR = ['data', 'runtime', 'descargas', '.git', 'node_modules'];
const VERBATIM = ['conf/pim-guia'];                  // artefactos del estándar PIM: se copian tal cual (no son de la marca)
const PROTEGIDO = [                                  // nunca se renombran (estándar, atribución, protocolo)
    'https://iproy.com.ar/pim', 'https://iproy.com.ar/fhir', 'ar.iproy.pim',
    'Proyecto iProy y colaboradores',
    'iproy-ar/iproy',                                 // de dónde bajan sus actualizaciones los productos derivados (1.7.0)
    'https://iproy.com.ar/aprende-iproy',             // manual de usuario de la aplicación (1.7.0)
];
const PLANTILLAS = [
    'gestion-mantenimiento' => ['descripcion' => 'Gestión de mantenimiento completa: órdenes, solicitudes, inventario, stock del pañol, preventivos, alarmas ISA-18.2, telemetría, MQTT, Modbus, equipos médicos por IHE MEM-DMC y migración de datos de otros sistemas.',
                                'modulos' => ['pim', 'stock', 'telemetria', 'alarmas', 'preventivos', 'mqtt', 'modbus', 'mem', 'migracion', 'intercambio',
                                              // 1.8.1: los paneles que usa el sistema anterior (Req. Mantenimiento, Req. Ing. Clinica, Ver Sábanas, reportes, auditoría, avisos, paneles y widgets)
                                              'requerimientos', 'reportes', 'auditoria', 'notificaciones', 'paneles', 'widgets',
                                              // 1.8.1: pedir trabajos a otros nodos y Dash-gráficas (con el auditor central)
                                              'pedidos_red', 'dash_graficas']],
    'mantenimiento-basico'  => ['descripcion' => 'Órdenes, solicitudes, inventario, stock del pañol y preventivos (sin integración industrial).',
                                'modulos' => ['pim', 'stock', 'preventivos']],
    'monitoreo-industrial'  => ['descripcion' => 'Telemetría, alarmas ISA-18.2, MQTT y Modbus sobre el inventario PIM (tipo SCADA liviano).',
                                'modulos' => ['pim', 'telemetria', 'alarmas', 'mqtt', 'modbus']],
    'minima'                => ['descripcion' => 'Solo el núcleo y el Servidor PIM: base para construir módulos propios.',
                                'modulos' => ['pim']],
];

function salir(string $m, int $c = 1): never { fwrite($c ? STDERR : STDOUT, $m . "\n"); exit($c); }
function dice(string $m): void { echo $m, "\n"; }
function args(array $a): array {
    $r = ['_' => []];
    for ($i = 0; $i < count($a); $i++) {
        if (str_starts_with($a[$i], '--')) { $k = substr($a[$i], 2); $r[$k] = (isset($a[$i + 1]) && !str_starts_with($a[$i + 1], '--')) ? $a[++$i] : true; }
        else $r['_'][] = $a[$i];
    }
    return $r;
}
function es_texto(string $f): bool { return in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), TEXTO, true) && !is_link($f); }

/** Reemplazos que conservan mayúsculas: iProy→Colmen, IPROY→COLMEN, iproy→colmen, Iproy→Colmen. */
function mapa(string $de, string $a): array {
    return [$de => $a, strtoupper($de) => strtoupper($a), strtolower($de) => strtolower($a), ucfirst(strtolower($de)) => ucfirst(strtolower($a))];
}
function renombrar_texto(string $s, array $m, array &$cuenta): string {
    $marcas = [];
    foreach (PROTEGIDO as $i => $p) { $t = "\x01P{$i}\x01"; if (str_contains($s, $p)) { $marcas[$t] = $p; $s = str_replace($p, $t, $s); } }
    foreach ($m as $de => $a) $cuenta[$de] = ($cuenta[$de] ?? 0) + substr_count($s, $de);
    $s = strtr($s, $m);
    return strtr($s, $marcas);
}
function copiar(string $orig, string $dest, array $m, array &$cuenta, array &$archivos, string $rel = ''): void {
    if (!is_dir($dest)) mkdir($dest, 0755, true);
    $tal = in_array($rel, VERBATIM, true);
    foreach (scandir($orig) as $n) {
        if ($n === '.' || $n === '..' || in_array($n, EXCLUIR, true)) continue;
        $o = "$orig/$n"; $d = $dest . '/' . ($tal ? $n : strtr($n, $m));
        if (is_link($o)) continue;                                          // enlaces: nunca (pueden apuntar a datos)
        if (is_dir($o)) { copiar($o, $d, $m, $cuenta, $archivos, ltrim("$rel/$n", '/')); continue; }
        if ($tal) copy($o, $d);
        elseif (es_texto($o)) file_put_contents($d, renombrar_texto((string) file_get_contents($o), $m, $cuenta));
        else copy($o, $d);
        @chmod($d, fileperms($o) & 0777);
        $archivos[] = $d;
    }
}

/** Logo propio: hexágono (celda de colmena) con degradé del color elegido y la sigla. PNG 192/512 sin dependencias externas (GD). */
function logo(string $sigla, string $color, string $archivo, int $t): void {
    if (!function_exists('imagecreatetruecolor')) { $GLOBALS['sin_gd'] = true; return; }   // se avisa una sola vez, al final (1.1.1)
    $im = imagecreatetruecolor($t, $t); imagesavealpha($im, true); imagealphablending($im, false);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127)); imagealphablending($im, true);
    [$r, $g, $b] = sscanf(ltrim($color, '#'), '%02x%02x%02x');
    $c = $t / 2; $R = $t * 0.47;
    for ($k = 0; $k < 40; $k++) {                                            // degradé radial por capas
        $f = 1 - $k / 40; $rr = $R * $f; $mix = $k / 40 * 0.55;
        $col = imagecolorallocate($im, (int) ($r + (255 - $r) * $mix), (int) ($g + (255 - $g) * $mix), (int) ($b + (255 - $b) * $mix));
        $pts = []; for ($i = 0; $i < 6; $i++) { $an = deg2rad(60 * $i - 30); $pts[] = (int) round($c + $rr * cos($an)); $pts[] = (int) round($c + $rr * sin($an)); }
        imagefilledpolygon($im, $pts, $col);
    }
    $blanco = imagecolorallocate($im, 255, 255, 255);
    $fuente = null;
    foreach (['/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/TTF/DejaVuSans-Bold.ttf', 'C:/Windows/Fonts/arialbd.ttf', '/System/Library/Fonts/Supplemental/Arial Bold.ttf'] as $ff) if (is_file($ff)) { $fuente = $ff; break; }
    $txt = mb_strtoupper(mb_substr($sigla, 0, 3));
    if ($fuente && function_exists('imagettftext')) {
        $tam = $t * (strlen($txt) > 2 ? 0.2 : 0.26);
        $bb = imagettfbbox($tam, 0, $fuente, $txt); $w = $bb[2] - $bb[0]; $hh = $bb[1] - $bb[7];
        imagettftext($im, $tam, 0, (int) ($c - $w / 2 - $bb[0]), (int) ($c + $hh / 2), $blanco, $fuente, $txt);
    } else {
        $w = imagefontwidth(5) * strlen($txt); imagestring($im, 5, (int) ($c - $w / 2), (int) ($c - 8), $txt, $blanco);
    }
    imagepng($im, $archivo); imagedestroy($im);
}

// ====================================================================== nuevo producto
function cmd_nuevo(array $o): void {
    $base = realpath(__DIR__ . '/../nodo') ?: salir('No encuentro la distribución base (../nodo)');
    $bp = json_decode((string) file_get_contents("$base/producto.json"), true) ?: [];
    $nombre = trim((string) ($o['nombre'] ?? '')) ?: salir('Falta --nombre (p. ej. --nombre Colmen)');
    if (!preg_match('/^[A-Za-z][A-Za-z0-9]{2,19}$/', $nombre)) salir('--nombre: 3-20 letras o números, empezando con letra (se usa en archivos, bases y variables)');
    if (strcasecmp($nombre, $bp['nombre'] ?? 'iProy') === 0) salir('El nombre nuevo tiene que ser distinto del de la base');
    $sigla = strtoupper((string) ($o['sigla'] ?? substr($nombre, 0, 3)));
    $plant = (string) ($o['plantilla'] ?? 'gestion-mantenimiento');
    $P = PLANTILLAS[$plant] ?? salir("Plantilla desconocida: $plant (php incubar.php plantillas)");
    $color = (string) ($o['color'] ?? '#0d47a1');
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) salir('--color: formato #RRGGBB');
    $destRaiz = rtrim((string) ($o['destino'] ?? __DIR__ . "/../../$nombre"), '/');
    $dest = "$destRaiz/$nombre-Portable";
    if (file_exists($dest)) salir("Ya existe $dest: elegí otro --destino o movelo");
    $m = mapa($bp['nombre'] ?? 'iProy', $nombre);
    dice("Incubando «{$nombre}» desde {$bp['nombre']} {$bp['version']} · plantilla $plant");
    $cuenta = []; $arch = [];
    copiar($base, $dest, $m, $cuenta, $arch);
    // módulos de la plantilla: los demás quedan disponibles pero no se cargan (modulos.disponibles/)
    @mkdir("$dest/modulos.disponibles", 0755, true);
    foreach (glob("$dest/modulos/*", GLOB_ONLYDIR) as $md) if (!in_array(basename($md), $P['modulos'], true)) rename($md, "$dest/modulos.disponibles/" . basename($md));
    // identidad del producto
    $ver = (string) ($o['version'] ?? '0.1.0'); if (!preg_match('/^\d+\.\d+\.\d+$/', $ver)) salir('--version: MAYOR.MENOR.PARCHE');
    $prod = ['nombre' => $nombre, 'sigla' => $sigla, 'version' => $ver,
        'descripcion' => (string) ($o['descripcion'] ?? "$nombre: sistema de gestión basado en {$bp['nombre']} (plantilla $plant)."),
        'licencia' => 'AGPL-3.0-or-later', 'fuente' => (string) ($o['fuente'] ?? ''), 'base' => "{$bp['nombre']} {$bp['version']}",
        'plantilla' => $plant, 'incubado' => date('c'), 'colores' => ['primario' => $color, 'secundario' => aclarar($color, 0.25), 'claro' => aclarar($color, 0.88)]];
    file_put_contents("$dest/producto.json", json_encode($prod, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    logo($sigla, $color, "$dest/app/app/logo.png", 192);
    logo($sigla, $color, "$dest/app/app/logo-512.png", 512);
    // aviso de derivación (AGPL §5: indicar que se modificó y cuándo)
    file_put_contents("$dest/AVISO_DERIVADO.md", "# $nombre\n\n$nombre es una obra derivada de **{$bp['nombre']} {$bp['version']}**, creada con la incubadora el " . date('d-m-Y') .
        ".\n\n- Licencia: GNU AGPL-3.0-or-later (la misma del original). Quien use $nombre por red tiene derecho a recibir su código fuente completo, con las modificaciones.\n" .
        "- Se conservan los avisos de copyright del original («Proyecto iProy y colaboradores»); los cambios propios se agregan con una línea `SPDX-FileCopyrightText` nueva.\n" .
        "- Fuente de $nombre: " . ($prod['fuente'] ?: '**(completar en producto.json → «fuente» antes de ponerlo en servicio)**') . "\n" .
        "- Protocolos y estándares sin cambios: PIM v0.9 (HL7 FHIR R4) con espacio de nombres canónico https://iproy.com.ar/fhir, colmena/1.\n");
    $rep = ['producto' => $prod, 'archivos' => count($arch), 'reemplazos' => $cuenta, 'modulos' => $P['modulos'], 'protegidos' => PROTEGIDO];
    file_put_contents("$destRaiz/INCUBACION.json", json_encode($rep, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    $lanz = "$nombre-Control";
    file_put_contents("$destRaiz/LEEME_$nombre.md", "# $nombre · instalación\n\nGenerado por la incubadora de {$bp['nombre']} el " . date('d-m-Y H:i') . " · plantilla **$plant** (" . implode(', ', $P['modulos']) . ").\n\n" .
        "0. Esta carpeta quedó **al lado** del repositorio de {$bp['nombre']} (no adentro). Tutorial completo con Linux y Windows: https://iproy.com.ar/pim/instalar\n" .
        "1. Dentro de `$nombre-Portable/`: `bash tools/bajar-runtime.sh` (FrankenPHP) y después copiá a `descargas/` el MariaDB (el recortado de otro nodo con su `sha256sums.txt`, o el oficial de mariadb.org) y corré `bash $lanz.sh instalar-mariadb`. En Arch/EndeavourOS instalá antes `libxcrypt-compat`.\n" .
        "2. `bash $lanz.sh init --nombre \"PC $nombre\" --modo lan` (Windows: `$lanz.bat init -Nombre \"PC $nombre\" -Modo lan`).\n" .
        "3. `bash $lanz.sh start` y creá el administrador: `bash $lanz.sh usuario alta admin AD`.\n4. Abrí http://localhost:8080/ (aplicación) · /pim/ (consola PIM) · /api (núcleo).\n" .
        "5. Colmena: `bash $lanz.sh colmena vincular https://<IP-del-otro-nodo>:8443` y, en el otro nodo, `colmena aceptar <ID>` después de comparar la huella.\n\n" .
        "Reemplazos: " . json_encode($cuenta, JSON_UNESCAPED_UNICODE) . " en " . count($arch) . " archivos.\n");
    dice("✔ $dest");
    dice('  ' . count($arch) . ' archivos · reemplazos ' . json_encode($cuenta));
    dice("  módulos: " . implode(', ', $P['modulos']));
    $v = verificar($dest, true);
    dice($v['ok'] ? '✔ verificación: sin problemas' : '⚠ verificación: ' . count($v['problemas']) . ' observaciones (ver INCUBACION.json)');
    if (!$v['ok']) { $rep['verificacion'] = $v; file_put_contents("$destRaiz/INCUBACION.json", json_encode($rep, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"); }
    if (!empty($GLOBALS['sin_gd'])) {
        dice("⚠ PHP no tiene la extensión GD: $nombre conserva el logo de {$bp['nombre']}. Para tener el logo propio (hexágono con la sigla $sigla):");
        dice("    Arch/EndeavourOS: sudo pacman -S php-gd y quitá el «;» de «;extension=gd» en /etc/php/php.ini · Debian/Ubuntu: sudo apt install php-gd · Windows: extension=gd en php.ini");
        dice("    y volvé a correr este mismo comando (podés borrar antes la carpeta $destRaiz), o reemplazá a mano $dest/app/app/logo.png y logo-512.png.");
    }
    dice("Siguiente: $destRaiz/LEEME_$nombre.md");
    dice("Tutorial de instalación (Linux y Windows): https://iproy.com.ar/pim/instalar");
}
function aclarar(string $hex, float $f): string {
    [$r, $g, $b] = sscanf(ltrim($hex, '#'), '%02x%02x%02x');
    return sprintf('#%02x%02x%02x', (int) ($r + (255 - $r) * $f), (int) ($g + (255 - $g) * $f), (int) ($b + (255 - $b) * $f));
}

// ====================================================================== generador de módulos
const TIPOS_CAMPO = ['texto' => 'VARCHAR(255)', 'largo' => 'TEXT', 'numero' => 'DOUBLE', 'entero' => 'INT', 'fecha' => 'DATE', 'fechahora' => 'DATETIME', 'si-no' => 'TINYINT', 'opcion' => 'VARCHAR(40)', 'activo' => 'VARCHAR(64)'];
function cmd_modulo(array $o): void {
    $id = (string) ($o['_'][1] ?? '') ?: salir('uso: incubar.php modulo <id> --nombre "…" --campos "nombre:texto!,fecha:fecha,…"');
    if (!preg_match('/^[a-z][a-z0-9_]{1,38}$/', $id)) salir('id: minúsculas, números y _');
    $dest = rtrim((string) ($o['destino'] ?? __DIR__ . '/../nodo/modulos'), '/') . "/$id";
    if (file_exists($dest)) salir("Ya existe $dest");
    $nombre = (string) ($o['nombre'] ?? ucfirst($id));
    $campos = [];
    foreach (array_filter(array_map('trim', explode(',', (string) ($o['campos'] ?? '')))) as $c) {
        if (!preg_match('/^([a-z][a-z0-9_]{0,39}):([a-z\-]+)(?:\(([^)]*)\))?(!)?$/', $c, $x)) salir("Campo inválido: $c (nombre:tipo[(op1|op2)][!])");
        if (!isset(TIPOS_CAMPO[$x[2]])) salir("Tipo desconocido «{$x[2]}»: " . implode(', ', array_keys(TIPOS_CAMPO)));
        $campos[] = ['n' => $x[1], 'tipo' => $x[2], 'op' => ($x[3] ?? '') !== '' ? explode('|', $x[3]) : [], 'req' => ($x[4] ?? '') === '!'];
    }
    if (!$campos) salir('Indicá al menos un campo con --campos');
    $ver = array_filter(explode(',', (string) ($o['ver'] ?? 'GM,EJ,CI'))); $edi = array_filter(explode(',', (string) ($o['editar'] ?? 'GM')));
    $t = "mod_$id";
    @mkdir("$dest/sql", 0755, true);
    $cab = "// SPDX-License-Identifier: AGPL-3.0-or-later\n// SPDX-FileCopyrightText: " . date('Y') . " Proyecto iProy y colaboradores\n";
    file_put_contents("$dest/modulo.json", json_encode(['id' => $id, 'nombre' => $nombre, 'version' => '0.1.0', 'abi' => 1, 'nucleo' => '>=1.0 <2.0', 'estabilidad' => 'pruebas', 'licencia' => 'AGPL-3.0-or-later',
        'descripcion' => "Registro de $nombre generado por la incubadora (" . date('d-m-Y') . '). Altas, cambios, baja lógica, historial en el diario firmado y eventos en el bus.',
        'requiere' => [], 'lib' => 'lib.php', 'rutas' => 'rutas.php', 'capacidades' => ["$id.ver" => array_values($ver), "$id.editar" => array_values($edi)],
        'ui' => ['script' => 'ui.js', 'orden' => 60], 'config_defecto' => new stdClass()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    $cols = implode(",\n", array_map(fn($c) => "  `{$c['n']}` " . TIPOS_CAMPO[$c['tipo']] . ($c['req'] ? ' NOT NULL' : ' NULL'), $campos));
    file_put_contents("$dest/sql/001_$id.sql", "-- SPDX-License-Identifier: AGPL-3.0-or-later\nCREATE TABLE IF NOT EXISTS $t (\n  id INT AUTO_INCREMENT PRIMARY KEY,\n$cols,\n  activo TINYINT NOT NULL DEFAULT 1,\n" .
        "  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n  creado_por VARCHAR(60) NULL,\n  actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n");
    $ns = 'Modulos\\' . str_replace(' ', '', ucwords(str_replace('_', ' ', $id)));
    $def = var_export(array_map(fn($c) => ['tipo' => $c['tipo'], 'op' => $c['op'], 'req' => $c['req']], array_column($campos, null, 'n')), true);
    file_put_contents("$dest/lib.php", "<?php\n$cab" . "declare(strict_types=1);\n\nnamespace $ns;\n\nuse Nucleo\\Fallo;\n\nconst TABLA = '$t';\nconst CAMPOS = $def;\n\n" . <<<'PHP'
/** Valida y normaliza un registro según CAMPOS (generado: editalo con confianza, es tu módulo). */
function validar(array $c, bool $nuevo): array {
    $f = [];
    foreach (CAMPOS as $n => $d) {
        if (!array_key_exists($n, $c)) { if ($nuevo && $d['req']) throw new Fallo(422, "Falta $n"); continue; }
        $v = $c[$n];
        if ($v === '' || $v === null) { if ($d['req']) throw new Fallo(422, "$n es obligatorio"); $f[$n] = null; continue; }
        $f[$n] = match ($d['tipo']) {
            'numero' => is_numeric($v) ? (float) $v : throw new Fallo(422, "$n debe ser numérico"),
            'entero' => is_numeric($v) ? (int) $v : throw new Fallo(422, "$n debe ser entero"),
            'fecha' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? $v : throw new Fallo(422, "$n: AAAA-MM-DD"),
            'fechahora' => strtotime((string) $v) ? date('Y-m-d H:i:s', strtotime((string) $v)) : throw new Fallo(422, "$n: fecha y hora inválida"),
            'si-no' => $v ? 1 : 0,
            'opcion' => in_array($v, $d['op'], true) ? $v : throw new Fallo(422, "$n: " . implode(' | ', $d['op'])),
            default => mb_substr((string) $v, 0, $d['tipo'] === 'largo' ? 20000 : 255),
        };
    }
    return $f;
}
PHP);
    file_put_contents("$dest/rutas.php", "<?php\n$cab" . "declare(strict_types=1);\n\nuse Nucleo\\Fallo;\nuse function $ns\\validar;\nuse const $ns\\TABLA;\nuse function Nucleo\\{filas, fila, q, pdo, asentar, publicar};\n\n\$id_mod = '$id';\n" . <<<'PHP'
return [
    ['GET', '/registros', "$id_mod.ver", fn(array $c) => ['registros' => filas('SELECT * FROM ' . TABLA . ' WHERE activo = 1 ORDER BY id DESC LIMIT 500')]],
    ['GET', '/registros/{id}', "$id_mod.ver", fn(array $c) => ['registro' => fila('SELECT * FROM ' . TABLA . ' WHERE id = ?', [(int) $c['params']['id']]) ?? throw new Fallo(404, 'No existe')]],
    ['POST', '/registros', "$id_mod.editar", function (array $c) use ($id_mod) {
        $f = validar($c['cuerpo'], true) + ['creado_por' => $c['usuario']['usuario'] ?? null];
        q('INSERT INTO ' . TABLA . ' (`' . implode('`,`', array_keys($f)) . '`) VALUES (' . implode(',', array_fill(0, count($f), '?')) . ')', array_values($f));
        $id = (int) pdo()->lastInsertId();
        asentar("$id_mod.alta", $f, (string) $id); publicar("$id_mod/creado", ['id' => $id] + $f);
        return ['_http' => 201, 'registro' => fila('SELECT * FROM ' . TABLA . ' WHERE id = ?', [$id])];
    }],
    ['PUT', '/registros/{id}', "$id_mod.editar", function (array $c) use ($id_mod) {
        $id = (int) $c['params']['id']; fila('SELECT 1 FROM ' . TABLA . ' WHERE id = ?', [$id]) ?? throw new Fallo(404, 'No existe');
        $f = validar($c['cuerpo'], false);
        if ($f) q('UPDATE ' . TABLA . ' SET ' . implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($f))) . ' WHERE id = ?', [...array_values($f), $id]);
        asentar("$id_mod.cambio", $f, (string) $id); publicar("$id_mod/modificado", ['id' => $id] + $f);
        return ['registro' => fila('SELECT * FROM ' . TABLA . ' WHERE id = ?', [$id])];
    }],
    ['DELETE', '/registros/{id}', "$id_mod.editar", function (array $c) use ($id_mod) {        // baja lógica: nada se borra
        q('UPDATE ' . TABLA . ' SET activo = 0 WHERE id = ?', [(int) $c['params']['id']]);
        asentar("$id_mod.baja", [], (string) $c['params']['id']); publicar("$id_mod/baja", ['id' => (int) $c['params']['id']]);
        return ['baja' => true];
    }],
];
PHP);
    $cj = json_encode(array_map(fn($c) => ['n' => $c['n'], 't' => ucfirst(str_replace('_', ' ', $c['n'])), 'tipo' => match ($c['tipo']) { 'numero', 'entero' => 'number', 'fecha' => 'date', 'fechahora' => 'datetime-local', 'largo' => 'textarea', 'si-no' => 'check', 'opcion' => 'select', default => 'text' },
        'op' => $c['op'] ? array_map(fn($x) => [$x, $x], $c['op']) : null, 'req' => $c['req']], $campos), JSON_UNESCAPED_UNICODE);
    $nj = json_encode($nombre, JSON_UNESCAPED_UNICODE);
    file_put_contents("$dest/ui.js", str_replace(['__ID__', '__NOMBRE__', '__CAMPOS__'], [$id, $nj, $cj], "$cab" . <<<'JS'
// Pestaña generada por la incubadora: tabla + alta + edición. Usa la API del módulo (/api/m/__ID__/registros).
(() => {
  const { h, fecha, aviso, tabla, panel, form, api, puede } = Nucleo;
  const CAMPOS = __CAMPOS__;
  Nucleo.pestana({ id: '__ID__', titulo: __NOMBRE__, orden: 60, cap: '__ID__.ver', render: async (el) => {
    const l = (await api('GET', 'm/__ID__/registros')).registros;
    el.innerHTML = `<div class="tarjeta"><h2>${h(__NOMBRE__)}</h2>${tabla([{ t: '#', v: (r) => r.id }, ...CAMPOS.map((c) => ({ t: c.t, v: (r) => r[c.n] ?? '' })), { t: 'Alta', v: (r) => fecha(r.creado) }], l, editar)}
      ${puede('__ID__.editar') ? `<h2 style="margin-top:16px">Nuevo</h2>${form(CAMPOS, 'Guardar', async (d, m) => { await api('POST', 'm/__ID__/registros', d); aviso(m, 'ok', 'Guardado.'); setTimeout(() => Nucleo.ir('__ID__'), 600); })}` : ''}</div>`;
  } });
  function editar(r) {
    if (!puede('__ID__.editar')) return;
    const p = panel('Registro ' + r.id, form(CAMPOS.map((c) => ({ ...c, v: r[c.n] })), 'Guardar cambios', async (d, m) => { await api('PUT', 'm/__ID__/registros/' + r.id, d); aviso(m, 'ok', 'Cambios guardados.'); setTimeout(() => { Nucleo.cerrar(); Nucleo.ir('__ID__'); }, 600); })
      + '<div class="acciones"><button class="b peligro" id="gBaja">Dar de baja</button></div>');
    p.querySelector('#gBaja').onclick = async () => { await api('DELETE', 'm/__ID__/registros/' + r.id); Nucleo.cerrar(); Nucleo.ir('__ID__'); };
  }
})();
JS));
    file_put_contents("$dest/LEEME.md", "# Módulo $id · $nombre\n\nGenerado por la incubadora el " . date('d-m-Y') . ".\n\n- API: `GET|POST /api/m/$id/registros` · `GET|PUT|DELETE /api/m/$id/registros/{id}` (DELETE = baja lógica).\n" .
        "- Capacidades: `$id.ver` (" . implode(', ', $ver) . "), `$id.editar` (" . implode(', ', $edi) . ").\n- Bus: `$id/creado`, `$id/modificado`, `$id/baja`. Diario: `$id.alta|cambio|baja`.\n" .
        "- Campos: " . implode(', ', array_map(fn($c) => $c['n'] . ' (' . $c['tipo'] . ($c['op'] ? ': ' . implode('|', $c['op']) : '') . ($c['req'] ? ', obligatorio' : '') . ')', $campos)) . ".\n\n" .
        "Para activarlo: reiniciá el nodo (o `…-Control.sh nucleo arranque`): el núcleo aplica `sql/001_$id.sql` y la pestaña aparece para los roles con `$id.ver`.\n");
    dice("✔ módulo $id en $dest (" . count($campos) . ' campos). Activalo con «nucleo arranque».');
}

// ====================================================================== verificación
function verificar(string $dir, bool $silencioso = false): array {
    $pr = [];
    $dir = rtrim($dir, '/');
    if (is_dir("$dir/data")) $pr[] = 'contiene data/ (datos y claves de un nodo): no se distribuye';
    $libres = ['AGPL-3.0-or-later', 'AGPL-3.0-only', 'GPL-3.0-or-later', 'GPL-2.0-or-later', 'LGPL-3.0-or-later', 'LGPL-2.1-or-later', 'MPL-2.0', 'EUPL-1.2', 'Apache-2.0', 'MIT', 'BSD-2-Clause', 'BSD-3-Clause', 'ISC', '0BSD', 'CC0-1.0', 'CC-BY-SA-4.0', 'CC-BY-4.0'];
    foreach (glob("$dir/modulos/*/modulo.json") ?: [] as $f) {
        $j = json_decode((string) file_get_contents($f), true);
        $id = basename(dirname($f));
        if (!is_array($j)) { $pr[] = "$id: modulo.json inválido"; continue; }
        foreach (['id', 'nombre', 'version', 'abi', 'licencia'] as $k) if (!isset($j[$k])) $pr[] = "$id: falta «{$k}» en el manifiesto";
        if (isset($j['licencia']) && !in_array($j['licencia'], $libres, true)) $pr[] = "$id: licencia no libre ({$j['licencia']}) → el nodo queda «contaminado»";
    }
    $patrones = ['/-----BEGIN [A-Z ]*PRIVATE KEY-----/' => 'clave privada', '/\b(?:sk|pk)_(?:live|test)_[A-Za-z0-9]{16,}/' => 'token de servicio',
                 '/(?i)(?:password|contrase(?:ñ|n)a|db_pass|secret)\s*[=:]\s*[\'"][^\'"$\s]{8,}[\'"]/' => 'contraseña escrita en el código',
                 '/(?i)hospital\s+dr\.|marcial\s+v\.\s+quiroga/' => 'nombre de una institución (configuración institucional)'];
    $sinSpdx = 0; $n = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $p = $f->getPathname();
        if (preg_match('#/(data|runtime|descargas|\.git|LICENCIAS|LICENSES)/#', $p) || !es_texto($p) || $f->getSize() > 2_000_000) continue;
        $s = (string) file_get_contents($p); $n++;
        foreach ($patrones as $rx => $que) if (preg_match($rx, $s, $mm)) $pr[] = substr($p, strlen($dir) + 1) . ": posible $que (" . mb_substr($mm[0], 0, 40) . ')';
        if (preg_match('/\.(php|js|mjs)$/', $p) && preg_match('#/(app/nucleo|app/app|modulos)/#', $p) && !str_contains(substr($s, 0, 400), 'SPDX-License-Identifier')) $sinSpdx++;
    }
    if ($sinSpdx) $pr[] = "$sinSpdx archivos del núcleo o de módulos sin cabecera SPDX-License-Identifier";
    $r = ['ok' => !$pr, 'archivos_revisados' => $n, 'problemas' => $pr];
    if (!$silencioso) { dice("Revisados $n archivos de texto."); foreach ($pr as $x) dice("  ⚠ $x"); dice($pr ? count($pr) . ' observaciones.' : '✔ Sin problemas: licencias libres, sin secretos ni datos institucionales.'); }
    return $r;
}

// ====================================================================== actualizar un producto ya instalado (1.7.0)
/**
 * Lleva un producto incubado e instalado al código de esta distribución sin tocar sus datos:
 *   php incubar.php actualizar <carpeta-del-producto> [--sumar migracion,reportes]
 * Se vuelve a incubar con la misma identidad (producto.json: nombre, sigla, color, plantilla, versión) en una carpeta al lado, se guarda
 * el código anterior en <carpeta>.codigo-anterior-<fecha> y se reemplaza solo el código. Quedan como estaban: data/, runtime/, descargas/,
 * python/, los módulos activos del producto, su logo y todo archivo que la incubación no trae (informes, desinstalador).
 * --sumar activa además esos módulos (y los que ellos requieren). El producto tiene que estar detenido; al iniciarlo se aplican las migraciones.
 */
function cmd_actualizar(array $o): void {
    $dir = (string) ($o['_'][1] ?? salir('uso: incubar.php actualizar <carpeta-del-producto> [--sumar id1,id2]'));
    $dir = realpath(rtrim($dir, '/\\')) ?: salir("No existe la carpeta $dir");
    $pj = json_decode((string) @file_get_contents("$dir/producto.json"), true) ?: salir("$dir no tiene producto.json: no parece un producto incubado");
    $nombre = (string) ($pj['nombre'] ?? '');
    if (!preg_match('/^[A-Za-z][A-Za-z0-9]{2,19}$/', $nombre) || (!is_file("$dir/$nombre-Control.sh") && !is_file("$dir/$nombre-Control.ps1"))) salir("No encuentro el lanzador $nombre-Control en $dir");
    if (!is_dir("$dir/data")) salir("$dir no tiene data/: sin datos no hay nada que conservar (incubalo de nuevo)");
    foreach (glob("$dir/data/*.env") ?: [] as $env) {
        if (str_contains(basename($env), 'secrets')) continue;
        foreach (file($env, FILE_IGNORE_NEW_LINES) ?: [] as $l) if (preg_match('/^[A-Z0-9_]+_PUERTO=(\d+)/', $l, $m)) {
            $s = @fsockopen('127.0.0.1', (int) $m[1], $en, $es, 1.0);
            if ($s) { fclose($s); salir("$nombre está funcionando (puerto {$m[1]}): detenelo antes con «$nombre-Control stop»"); }
        }
    }
    $base = json_decode((string) file_get_contents(__DIR__ . '/../nodo/producto.json'), true) ?: [];
    dice("Actualizando «{$nombre}» con el código de {$base['nombre']} {$base['version']} de esta carpeta · plantilla " . ($pj['plantilla'] ?? '?'));
    // 1) incubar de nuevo, al lado (mismo disco: los rename no copian)
    $tmp = dirname($dir) . '/.incubar-' . $nombre . '-' . bin2hex(random_bytes(3));
    ob_start();
    if (strcasecmp($nombre, (string) ($base['nombre'] ?? '')) === 0) copia_simple(realpath(__DIR__ . '/../nodo'), "$tmp/$nombre-Portable");   // el producto base (iProy) no se incuba: se copia
    else cmd_nuevo(array_filter(['nombre' => $nombre, 'sigla' => $pj['sigla'] ?? null, 'plantilla' => $pj['plantilla'] ?? 'gestion-mantenimiento', 'color' => $pj['colores']['primario'] ?? null,
        'version' => $pj['version'] ?? null, 'descripcion' => $pj['descripcion'] ?? null, 'fuente' => ($pj['fuente'] ?? '') ?: null, 'destino' => $tmp], fn($v) => $v !== null));
    $log = (string) ob_get_clean();
    $nuevo = "$tmp/$nombre-Portable";
    if (!is_dir($nuevo)) { borrar($tmp); salir("La incubación no terminó:\n$log"); }
    // 2) módulos: los activos del producto, más los pedidos, más lo que requieran
    $req = [];
    foreach (array_merge(glob("$nuevo/modulos/*/modulo.json") ?: [], glob("$nuevo/modulos.disponibles/*/modulo.json") ?: []) as $mj) {
        $j = json_decode((string) file_get_contents($mj), true) ?: []; $req[$j['id'] ?? basename(dirname($mj))] = (array) ($j['requiere'] ?? []);
    }
    $activos = array_map('basename', glob("$dir/modulos/*", GLOB_ONLYDIR) ?: []);
    $sumar = array_values(array_filter(array_map('trim', explode(',', (string) ($o['sumar'] ?? '')))));
    foreach ($sumar as $id) if (!isset($req[$id])) { borrar($tmp); salir("--sumar: no existe el módulo «{$id}» (" . implode(', ', array_keys($req)) . ')'); }
    // 1.8.0: un módulo que esta versión trae por primera vez (no estaba ni activo ni disponible) y que la plantilla del producto incluye se activa solo
    $conocidos = array_merge($activos, array_map('basename', glob("$dir/modulos.disponibles/*", GLOB_ONLYDIR) ?: []));
    $estrenos = array_values(array_diff(array_map('basename', glob("$nuevo/modulos/*", GLOB_ONLYDIR) ?: []), $conocidos));
    $quiero = array_values(array_unique(array_merge(array_filter($activos, fn($id) => isset($req[$id])), $sumar, $estrenos)));
    for ($i = 0; $i < count($quiero); $i++) foreach ($req[$quiero[$i]] ?? [] as $r) if (isset($req[$r]) && !in_array($r, $quiero, true)) $quiero[] = $r;
    // 3) el código anterior se guarda al lado; el nuevo ocupa su lugar
    $bk = "$dir.codigo-anterior-" . gmdate('Ymd-His'); mkdir($bk, 0755, true);   // hora UTC: el nombre ordena igual con cualquier zona horaria
    $CONSERVAR = ['data', 'runtime', 'descargas', 'python'];
    $movidos = [];
    foreach (scandir($nuevo) as $n) {
        if ($n === '.' || $n === '..' || in_array($n, $CONSERVAR, true)) continue;
        // 1.8.1: en Windows una carpeta abierta (Explorador, antivirus, indexador) no se deja renombrar: se copia archivo por archivo; si tampoco se puede, se frena acá
        if (file_exists("$dir/$n") || is_link("$dir/$n")) {
            if (!renombrar_con_reintentos("$dir/$n", "$bk/$n")) {
                if (!copiar_arbol("$dir/$n", "$bk/$n")) salir("No se pudo respaldar «{$n}» (¿hay una ventana o un programa usando esa carpeta?). Ya cambiado: " . (implode(', ', $movidos) ?: 'nada') . ". Código anterior: $bk");
                if (!sobrescribir("$dir/$n", "$nuevo/$n")) salir("No se pudo reemplazar «{$n}» archivo por archivo: cerrá lo que lo use y repetí con «actualizar … forzar». Código anterior: $bk");
                $movidos[] = $n; continue;
            }
        }
        if (!renombrar_con_reintentos("$nuevo/$n", "$dir/$n") && !copiar_arbol("$nuevo/$n", "$dir/$n")) salir("No se pudo poner «{$n}» nuevo. Código anterior: $bk");
        $movidos[] = $n;
    }
    @mkdir("$dir/modulos.disponibles", 0755, true);
    foreach (glob("$dir/modulos/*", GLOB_ONLYDIR) ?: [] as $md) if (!in_array(basename($md), $quiero, true)) rename($md, "$dir/modulos.disponibles/" . basename($md));
    foreach ($quiero as $id) if (!is_dir("$dir/modulos/$id") && is_dir("$dir/modulos.disponibles/$id")) rename("$dir/modulos.disponibles/$id", "$dir/modulos/$id");
    // 4) lo propio del producto: su logo, la fecha de incubación, su versión y su fuente
    foreach (['logo.png', 'logo-512.png'] as $l) if (is_file("$bk/app/app/$l")) copy("$bk/app/app/$l", "$dir/app/app/$l");
    $np = json_decode((string) file_get_contents("$dir/producto.json"), true) ?: [];
    // el producto base toma la versión del código nuevo; uno incubado conserva la suya (la del código base va en «base»)
    $propio = strcasecmp($nombre, (string) ($base['nombre'] ?? '')) === 0 ? ['incubado'] : ['incubado', 'version', 'descripcion', 'fuente'];
    foreach ($propio as $k) if (isset($pj[$k])) $np[$k] = $pj[$k];
    $np['actualizado'] = date('c');
    file_put_contents("$dir/producto.json", json_encode($np, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    foreach (array_merge(glob("$dir/*.sh") ?: [], glob("$dir/tools/*.sh") ?: []) as $sh) @chmod($sh, 0755);
    file_put_contents("$bk/.movidos.json", json_encode($movidos));   // para «volver a la versión anterior» (tools/actualizar.php volver)
    @mkdir("$dir/data/actualizaciones", 0700, true);
    $hist = "$dir/data/actualizaciones/codigo.json"; $h = json_decode((string) @file_get_contents($hist), true) ?: [];
    $h[] = ['fecha' => date('c'), 'antes' => $pj['base'] ?? null, 'ahora' => $np['base'] ?? null, 'codigo_anterior' => basename($bk), 'modulos' => $quiero, 'sumados' => array_values(array_diff($quiero, $activos))];
    file_put_contents($hist, json_encode($h, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    borrar($tmp);
    dice("✔ Código reemplazado (" . count($movidos) . ' elementos). Datos, runtime y descargas sin tocar.');
    dice('  Código anterior: ' . $bk);
    dice('  Módulos activos: ' . implode(', ', $quiero) . (($s = array_diff($quiero, $activos)) ? ' (sumados: ' . implode(', ', $s) . ')' : ''));
    dice("Siguiente: «$nombre-Control start». Al iniciar se aplican las migraciones de la base.");
}
function copia_simple(string $o, string $d): void {
    @mkdir($d, 0755, true);
    foreach (scandir($o) as $n) {
        if ($n === '.' || $n === '..' || in_array($n, EXCLUIR, true) || is_link("$o/$n")) continue;
        if (is_dir("$o/$n")) copia_simple("$o/$n", "$d/$n"); else { copy("$o/$n", "$d/$n"); @chmod("$d/$n", fileperms("$o/$n") & 0777); }
    }
}
/**
 * 1.8.1: en Windows un rename de carpeta falla un rato después de cerrar los procesos (antivirus, indexador, el propio FrankenPHP terminando):
 * se reintenta hasta ~6 s antes de pasar a copiar archivo por archivo. En Linux el primer intento alcanza.
 */
function renombrar_con_reintentos(string $de, string $a): bool {
    $n = PHP_OS_FAMILY === 'Windows' ? 7 : 1;
    for ($i = 0; $i < $n; $i++) { if (@rename($de, $a)) return true; clearstatcache(); if ($i < $n - 1) usleep(250000 * ($i + 1)); }
    if (PHP_OS_FAMILY === 'Windows') dice("  · «" . basename($de) . "» sigue en uso: se copia archivo por archivo");
    return false;
}
/** 1.8.1: copia recursiva (para cuando rename no puede). Devuelve false si algo no se copió. */
function copiar_arbol(string $a, string $b): bool {
    if (is_dir($a) && !is_link($a)) { if (!is_dir($b) && !@mkdir($b, 0755, true)) return false; $ok = true;
        foreach (scandir($a) as $n) if ($n !== '.' && $n !== '..') $ok = copiar_arbol("$a/$n", "$b/$n") && $ok; return $ok; }
    return @copy($a, $b);
}
/** 1.8.1: deja $dst igual a $src sin renombrar $dst: copia encima y quita lo que ya no está. */
function sobrescribir(string $dst, string $src): bool {
    if (!is_dir($src) || is_link($src)) return @copy($src, $dst);
    if (!is_dir($dst) && !@mkdir($dst, 0755, true)) return false; $ok = true;
    foreach (scandir($dst) as $n) if ($n !== '.' && $n !== '..' && !file_exists("$src/$n")) { borrar("$dst/$n"); $ok = !file_exists("$dst/$n") && $ok; }
    foreach (scandir($src) as $n) if ($n !== '.' && $n !== '..') $ok = (is_dir("$src/$n") ? sobrescribir("$dst/$n", "$src/$n") : @copy("$src/$n", "$dst/$n")) && $ok;
    return $ok;
}
function borrar(string $d): void {
    if (!file_exists($d) && !is_link($d)) return;
    if (is_dir($d) && !is_link($d)) { foreach (scandir($d) as $n) if ($n !== '.' && $n !== '..') borrar("$d/$n"); @rmdir($d); } else @unlink($d);
}

// ====================================================================== entrada
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'frankenphp-cli' && !str_contains(PHP_SAPI, 'cli')) { http_response_code(404); exit; }
$o = args(array_slice($argv, 1));
match ($o['_'][0] ?? '') {
    'nuevo' => cmd_nuevo($o),
    'modulo' => cmd_modulo($o),
    'actualizar' => cmd_actualizar($o),
    'verificar' => exit(verificar((string) ($o['_'][1] ?? salir('uso: incubar.php verificar <carpeta>')))['ok'] ? 0 : 2),
    'plantillas' => array_map(fn($k, $v) => dice(str_pad($k, 24) . $v['descripcion'] . ' [' . implode(', ', $v['modulos']) . ']'), array_keys(PLANTILLAS), PLANTILLAS),
    default => salir("Incubadora · uso:\n  php incubar.php nuevo --nombre <Nombre> [--sigla ABC] [--destino carpeta] [--color #RRGGBB] [--version 0.1.0] [--plantilla " . implode('|', array_keys(PLANTILLAS)) . "]\n  php incubar.php modulo <id> --nombre \"…\" --campos \"campo:tipo[!],…\"\n  php incubar.php actualizar <carpeta-del-producto> [--sumar modulo1,modulo2]\n  php incubar.php verificar <carpeta>\n  php incubar.php plantillas", 0),
};
