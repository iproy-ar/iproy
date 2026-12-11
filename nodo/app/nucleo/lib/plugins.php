<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
/**
 * Plugins (1.8.1, parte 14): funcionalidades que NO son del núcleo de iProy y se suman desde un archivo aparte, como los plugins de WordPress.
 *
 *  - Un plugin es un módulo (mismo modulo.json, mismas rutas, tareas, interfaz y migraciones) que llega en un .zip y se instala en
 *    data/plugins/<id>/: fuera del código, así una actualización de iProy no lo borra.
 *  - Lo sube solo quien tiene «modulos.admin» (el administrador). Primero se REVISA (sin ejecutar nada) y se muestra qué trae; recién después
 *    se instala, y queda DESACTIVADO hasta que el administrador lo activa.
 *  - Condiciones del .zip (se revisan todas; con una sola que falle no se instala): ver plug_inspeccionar().
 *  - Un plugin activo ejecuta PHP en el nodo con los mismos permisos que iProy: las condiciones son una valla contra errores y abusos
 *    evidentes, no un aislamiento. Se instala solo lo que viene de quien se confía; por eso se muestra su SHA-256 y queda en el diario firmado.
 *  - IPROY_PLUGINS_WEB=no en data/iproy.env apaga la instalación desde la pantalla (queda la copia a mano a data/plugins/).
 */
declare(strict_types=1);

namespace Nucleo;

const PLUG_ZIP_MAX = 4 * 1048576;        // el .zip
const PLUG_TOTAL_MAX = 16 * 1048576;     // descomprimido
const PLUG_ARCHIVO_MAX = 2 * 1048576;    // cada archivo
const PLUG_ARCHIVOS_MAX = 300;
const PLUG_EXT = ['php', 'js', 'json', 'sql', 'css', 'md', 'txt', 'csv', 'png', 'jpg', 'jpeg', 'webp', 'svg'];
const PLUG_SIN_EXT = ['LICENSE', 'LICENCIA', 'COPYING', 'LEEME', 'README', 'CHANGELOG'];
const PLUG_ID_RESERVADOS = ['nucleo', 'app', 'api', 'pim', 'colmena', 'sistema', 'usuarios', 'modulos', 'plugins', 'sesion', 'perfil', 'hoja', 'data', 'runtime'];
const PLUG_PHP_PROHIBIDO = ['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec', 'pcntl_fork', 'dl', 'putenv', 'ini_set',
    'symlink', 'link', 'chmod', 'chown', 'mail', 'assert', 'create_function', 'posix_kill', 'apache_setenv', 'opcache_compile_file'];

function dir_plugins(): string {
    $d = raiz() . '/data/plugins';
    if (!is_dir($d)) @mkdir($d, 0700, true);
    return $d;
}
function plug_web(): bool {
    $v = (string) (getenv('IPROY_PLUGINS_WEB') ?: '');
    if ($v === '' && preg_match('/^IPROY_PLUGINS_WEB=(\S+)/m', @file_get_contents(raiz() . '/data/iproy.env') ?: '', $m)) $v = trim($m[1], "\"'");
    return !in_array(strtolower($v), ['no', '0', 'false'], true);
}

/** Prefijos de tabla que ya usa el núcleo o un módulo de fábrica (un plugin no puede tocarlos). */
function plug_prefijos_ocupados(?string $menos = null): array {
    $o = ['nucleo' => 'el núcleo', 'pim' => 'el Servidor PIM', 'legado' => 'las vistas de migración', 'mysql' => 'MariaDB'];
    foreach (manifiestos() as $id => $m) {
        if ($id === $menos) continue;
        if (!empty($m['plugin'])) { if (!empty($m['tablas'])) $o[rtrim((string) $m['tablas'], '_')] = "el plugin $id"; continue; }
        foreach (glob($m['dir'] . '/sql/*.sql') ?: [] as $f)
            if (preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([a-z0-9]+)_/i', (string) file_get_contents($f), $x)) foreach ($x[1] as $p) $o[strtolower($p)] = "el módulo $id";
        $o[$id] = $o[$id] ?? "el módulo $id";
    }
    return $o;
}

/** Entradas del .zip con sus límites: nombre → contenido. No confía en nada de lo que el archivo dice de sí mismo. */
function plug_zip_leer(string $archivo): array {
    if (!is_file($archivo) || filesize($archivo) > PLUG_ZIP_MAX) throw new Fallo(413, 'El .zip del plugin pesa más de ' . (PLUG_ZIP_MAX / 1048576) . ' MB');
    $bin = (string) file_get_contents($archivo);
    if (!str_starts_with($bin, "PK\x03\x04")) throw new Fallo(422, 'El archivo no es un .zip');
    $fin = strrpos($bin, "PK\x05\x06"); if ($fin === false || strlen($bin) < $fin + 22) throw new Fallo(422, 'El .zip está dañado (sin directorio central)');
    $d = unpack('vn/Vtam/Vini', substr($bin, $fin + 10, 10)); $p = $d['ini'];
    if ($d['n'] > PLUG_ARCHIVOS_MAX * 2) throw new Fallo(422, 'El .zip trae demasiadas entradas');
    $o = []; $total = 0;
    for ($k = 0; $k < $d['n']; $k++) {
        if (substr($bin, $p, 4) !== "PK\x01\x02") throw new Fallo(422, 'El .zip está dañado (directorio central)');
        $c = unpack('Vfirma/vv1/vv2/vflag/vmet/vt/vf/Vcrc/Vcomp/Vtam/vln/vle/vlc/vdisk/vint/Vext/Vloc', substr($bin, $p, 46));
        $n = substr($bin, $p + 46, $c['ln']); $p += 46 + $c['ln'] + $c['le'] + $c['lc'];
        if ($n === '' || str_ends_with($n, '/')) continue;
        if ($c['flag'] & 1) throw new Fallo(422, "«{$n}» está cifrado: el .zip va sin contraseña");
        if (($c['v1'] >> 8) === 3 && ((($c['ext'] >> 16) & 0xF000) === 0xA000)) throw new Fallo(422, "«{$n}» es un enlace simbólico: no se admiten");
        if (!in_array($c['met'], [0, 8], true)) throw new Fallo(422, "«{$n}» usa una compresión no admitida (solo «deflate»)");
        if ($c['tam'] > PLUG_ARCHIVO_MAX) throw new Fallo(422, "«{$n}» pesa más de " . (PLUG_ARCHIVO_MAX / 1048576) . ' MB');
        $total += $c['tam']; if ($total > PLUG_TOTAL_MAX) throw new Fallo(422, 'El plugin descomprimido pesa más de ' . (PLUG_TOTAL_MAX / 1048576) . ' MB');
        if (isset($o[$n])) throw new Fallo(422, "«{$n}» está dos veces en el .zip");
        $l = unpack('vln/vle', substr($bin, $c['loc'] + 26, 4)); $dat = substr($bin, $c['loc'] + 30 + $l['ln'] + $l['le'], $c['comp']);
        $dat = $c['met'] === 8 ? @gzinflate($dat, PLUG_ARCHIVO_MAX + 1) : $dat;   // el tope corta las «bombas» aunque el encabezado mienta
        if ($dat === false || strlen($dat) !== $c['tam'] || crc32($dat) !== $c['crc']) throw new Fallo(422, "«{$n}» no se pudo descomprimir bien (tamaño o CRC distintos)");
        $o[$n] = $dat;
    }
    if (!$o) throw new Fallo(422, 'El .zip está vacío');
    return $o;
}

/** Condiciones del manifiesto de un plugin (además de las de cualquier módulo). También se aplican al cargar, por si alguien copió la carpeta a mano. */
function plug_condiciones(array $j, string $id): array {
    $e = [];
    if (($j['tipo'] ?? '') !== 'plugin') $e[] = 'falta "tipo": "plugin" en modulo.json';
    if (in_array($id, PLUG_ID_RESERVADOS, true)) $e[] = "el id «{$id}» está reservado";
    foreach (['nombre', 'descripcion', 'autor'] as $k) if (trim((string) ($j[$k] ?? '')) === '') $e[] = "falta «{$k}»";
    foreach (array_keys((array) ($j['capacidades'] ?? [])) as $cap) if (!str_starts_with((string) $cap, "$id.")) $e[] = "la capacidad «{$cap}» debe empezar con «{$id}.» (un plugin no cambia los permisos del núcleo)";
    foreach ((array) ($j['capacidades'] ?? []) as $cap => $roles) foreach ((array) $roles as $r) if (!isset(ROLES[$r])) $e[] = "la capacidad «{$cap}» nombra un rol que no existe: {$r}";
    foreach ((array) ($j['concedibles'] ?? []) as $cap) if (!isset($j['capacidades'][$cap])) $e[] = "«concedibles» nombra una capacidad que el plugin no define: {$cap}";
    foreach (array_keys((array) ($j['suscribe'] ?? [])) as $tema) if (!is_string($tema) || $tema === '') $e[] = 'tema de suscripción inválido';
    if (isset($j['tablas']) && !preg_match('/^[a-z][a-z0-9]{1,11}_$/', (string) $j['tablas'])) $e[] = '"tablas": prefijo de 2 a 12 letras o números, terminado en «_» (por ejemplo "sg_")';
    if (isset($j['ui']['grupo']) && (!is_array($j['ui']['grupo']) || !preg_match('/^[a-z][a-z0-9_]{1,19}$/', (string) ($j['ui']['grupo']['id'] ?? '')) || trim((string) ($j['ui']['grupo']['nombre'] ?? '')) === ''
        || !preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($j['ui']['grupo']['color'] ?? '#000000')))) $e[] = '"ui.grupo": {"id", "nombre", "color" #rrggbb}';
    return $e;
}

/** Revisa el PHP sin ejecutarlo: sintaxis, espacio de nombres propio y llamadas que un plugin subido por la web no puede traer. */
function plug_revisar_php(string $rel, string $src, string $id): array {
    $e = [];
    if (!str_starts_with($src, '<?php')) return ["$rel: debe empezar con «<?php»"];
    if (!function_exists('token_get_all')) return [];
    try { $tk = token_get_all($src, TOKEN_PARSE); } catch (\Throwable $x) { return ["$rel: error de sintaxis en la línea {$x->getLine()}: {$x->getMessage()}"]; }
    $sig = function (int $i) use ($tk) { for ($k = $i + 1; isset($tk[$k]); $k++) if (!is_array($tk[$k]) || !in_array($tk[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) return [$k, $tk[$k]]; return [null, null]; };
    $ant = function (int $i) use ($tk) { for ($k = $i - 1; $k >= 0; $k--) if (!is_array($tk[$k]) || !in_array($tk[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) return $tk[$k]; return null; };
    $ns = null; $declara = false; $esp = 'Plugins\\' . str_replace(' ', '', ucwords(str_replace('_', ' ', $id)));
    foreach ($tk as $i => $t) {
        if ($t === '`') { $e[] = "$rel: no se admiten comandos entre acentos graves"; continue; }
        if (!is_array($t)) continue;
        [$tipo, $txt, $lin] = $t;
        if ($tipo === T_INLINE_HTML && trim($txt) !== '') $e[] = "$rel: no se admite HTML suelto fuera de «<?php» (línea $lin)";
        if ($tipo === T_EVAL) $e[] = "$rel: no se admite eval() (línea $lin)";
        if ($tipo === T_NAMESPACE) { [, $s] = $sig($i); if (is_array($s) && in_array($s[0], [T_STRING, T_NAME_QUALIFIED], true)) $ns = $s[1]; }
        if (in_array($tipo, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) { $a = $ant($i); if (!(is_array($a) && in_array($a[0], [T_NEW, T_DOUBLE_COLON], true))) $declara = true; }
        if ($tipo === T_FUNCTION) { [, $s] = $sig($i); if ($s === '&') { [, $s] = $sig($i + 1); } if (is_array($s) && $s[0] === T_STRING) $declara = true; }
        if ($tipo === T_CONST) $declara = true;
        if (in_array($tipo, [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
            $nom = strtolower(ltrim($txt, '\\')); [, $s] = $sig($i); $a = $ant($i);
            if ($s === '(' && in_array($nom, PLUG_PHP_PROHIBIDO, true) && !(is_array($a) && in_array($a[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)))
                $e[] = "$rel: no se admite {$nom}() en un plugin (línea $lin)";
        }
        if (in_array($tipo, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
            [, $s] = $sig($i); if ($s === '(') { [$k2] = $sig($i); [, $s] = $sig((int) $k2); }
            if (!(is_array($s) && in_array($s[0], [T_DIR, T_FILE], true))) $e[] = "$rel: los include/require van con __DIR__ . '/archivo.php' (línea $lin)";
        }
    }
    if ($ns !== null && $ns !== $esp && !str_starts_with($ns, $esp . '\\')) $e[] = "$rel: el espacio de nombres debe ser «{$esp}» (trae «{$ns}»)";
    if ($ns === null && $declara) $e[] = "$rel: declara funciones, clases o constantes sin «namespace {$esp};»";
    return $e;
}

/** Revisa las migraciones: nombre NNN_nombre.sql y solo tablas con el prefijo declarado en "tablas". */
function plug_revisar_sql(string $rel, string $sql, string $pref): array {
    $e = [];
    if (!preg_match('#^sql/\d{3}_[a-z0-9_]+\.sql$#', $rel)) return ["$rel: las migraciones se llaman sql/NNN_nombre.sql"];
    $limpio = preg_replace(['/^\s*--.*$/m', '#/\*.*?\*/#s', "/'(?:[^'\\\\]|\\\\.|'')*'/s"], ['', '', "''"], $sql);
    foreach (dividir_sql((string) $limpio) as $st) {
        if (preg_match('/^\s*(GRANT|REVOKE|CREATE\s+USER|DROP\s+USER|ALTER\s+USER|SET\s+GLOBAL|SET\s+PASSWORD|USE|CREATE\s+DATABASE|DROP\s+DATABASE|LOAD\s+DATA|INSTALL|SHUTDOWN|FLUSH|CALL|CREATE\s+(?:DEFINER\s*=\s*\S+\s+)?(?:TRIGGER|PROCEDURE|FUNCTION|EVENT|VIEW))\b/i', $st, $m)
            || preg_match('/\b(INTO\s+OUTFILE|INTO\s+DUMPFILE|LOAD_FILE)\b/i', $st, $m)) { $e[] = "$rel: no se admite «" . strtoupper(preg_replace('/\s+/', ' ', $m[1])) . '»'; continue; }
        if (!preg_match_all('/\b(?:CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|ALTER\s+TABLE|DROP\s+TABLE(?:\s+IF\s+EXISTS)?|RENAME\s+TABLE|TRUNCATE(?:\s+TABLE)?|INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO|UPDATE|DELETE\s+FROM|FROM|JOIN|REFERENCES|\bON)\s+`?([A-Za-z_][A-Za-z0-9_$.]*)`?/i', $st, $x, PREG_SET_ORDER)) {
            if (!preg_match('/^\s*(SET\s+(NAMES|@|FOREIGN_KEY_CHECKS|SQL_MODE)|CREATE\s+(UNIQUE\s+)?INDEX|DROP\s+INDEX)\b/i', $st)) $e[] = "$rel: sentencia que no se reconoce: " . texto_corto($st, 60);
            continue;
        }
        foreach ($x as $t) {
            $tabla = $t[1];
            if (preg_match('/^(ON)\s/i', ltrim($t[0])) && preg_match('/^(DELETE|UPDATE|DUPLICATE)$/i', $tabla)) continue;   // ON DELETE / ON UPDATE / ON DUPLICATE KEY
            if (preg_match('/^UPDATE\s/i', ltrim($t[0])) && preg_match('/^(CASCADE|RESTRICT|SET|NO|CURRENT_TIMESTAMP)$/i', $tabla)) continue;   // … ON UPDATE CASCADE
            if (str_contains($tabla, '.')) { $e[] = "$rel: no se nombran otras bases ({$tabla})"; continue; }
            if (!str_starts_with(strtolower($tabla), $pref)) $e[] = "$rel: la tabla «{$tabla}» no empieza con «{$pref}» (el prefijo de este plugin)";
        }
    }
    return array_values(array_unique($e));
}

/**
 * Revisa las entradas de un .zip SIN ejecutar nada y dice qué trae. Condiciones:
 *  1. modulo.json en la raíz del .zip o dentro de UNA sola carpeta (la que arma el botón «Comprimir»); nada fuera de ella.
 *  2. Nombres simples (letras, números, punto, guion y guion bajo), hasta 5 carpetas de profundidad, sin archivos ocultos ni «..».
 *  3. Solo archivos de texto y de imagen (PLUG_EXT); nada ejecutable ni comprimido adentro.
 *  4. Manifiesto de módulo válido (id, version, abi, nucleo, estabilidad, licencia) + "tipo": "plugin", nombre, descripcion y autor.
 *  5. El id no es el de un módulo de fábrica ni uno reservado; las capacidades empiezan con «<id>.».
 *  6. El PHP no tiene errores de sintaxis, usa el espacio de nombres Plugins\<Id> y no trae llamadas al sistema ni eval.
 *  7. Las migraciones se llaman sql/NNN_nombre.sql y solo tocan tablas con el prefijo de "tablas", que no puede ser de otro.
 *  8. Los archivos que nombra el manifiesto (rutas, lib, tareas, suscribe, ui.script, hoja) existen.
 */
function plug_inspeccionar(array $entradas): array {
    $e = []; $avisos = [];
    $utiles = array_filter($entradas, fn($n) => !preg_match('#(^|/)(__MACOSX/|\.DS_Store$|Thumbs\.db$|desktop\.ini$)#i', $n), ARRAY_FILTER_USE_KEY);
    $pref = null;
    foreach (array_keys($utiles) as $n) if (preg_match('#^([^/]+/)?modulo\.json$#', $n, $m)) { if ($pref !== null) throw new Fallo(422, 'El .zip trae más de un modulo.json: va un plugin por archivo'); $pref = $m[1] ?? ''; }
    if ($pref === null) throw new Fallo(422, 'No es un plugin de iProy: falta modulo.json en la raíz del .zip (o dentro de una sola carpeta)');
    $arch = [];
    foreach ($utiles as $n => $dat) {
        if (!str_starts_with($n, $pref)) { $e[] = "«{$n}» está fuera de la carpeta del plugin"; continue; }
        $rel = substr($n, strlen($pref));
        if (!preg_match('#^[A-Za-z0-9_][A-Za-z0-9._-]*(/[A-Za-z0-9_][A-Za-z0-9._-]*){0,5}$#', $rel) || str_contains($rel, '..') || strlen($rel) > 120) { $e[] = "nombre de archivo no admitido: «{$rel}»"; continue; }
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
        if ($ext === '' ? !in_array(basename($rel), PLUG_SIN_EXT, true) : !in_array($ext, PLUG_EXT, true)) { $e[] = "tipo de archivo no admitido: «{$rel}»"; continue; }
        if (in_array($ext, ['php', 'js', 'json', 'sql', 'css', 'md', 'txt', 'csv', 'svg'], true) && !mb_check_encoding($dat, 'UTF-8')) $e[] = "«{$rel}» no está en UTF-8";
        if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true) && !@getimagesizefromstring($dat)) $e[] = "«{$rel}» no es una imagen válida";
        if ($ext === 'svg' && preg_match('/<script|\son[a-z]+\s*=|javascript:/i', $dat)) $e[] = "«{$rel}»: el SVG no puede traer scripts";
        $arch[$rel] = $dat;
    }
    if (count($arch) > PLUG_ARCHIVOS_MAX) $e[] = 'el plugin trae más de ' . PLUG_ARCHIVOS_MAX . ' archivos';
    $j = json_decode($arch['modulo.json'] ?? '', true);
    if (!is_array($j)) throw new Fallo(422, 'El modulo.json del plugin no es JSON válido');
    $id = (string) ($j['id'] ?? '');
    if (!preg_match('/^[a-z][a-z0-9_]{1,38}$/', $id)) throw new Fallo(422, 'modulo.json: "id" con minúsculas, números y «_» (2 a 39), empezando con una letra');
    if ($pref !== '' && rtrim($pref, '/') !== $id && !preg_match('/^' . preg_quote($id, '/') . '[-_ ]?v?\d/', rtrim($pref, '/'))) $avisos[] = "La carpeta del .zip se llama «" . rtrim($pref, '/') . "»: se instala como «{$id}».";
    // las mismas reglas que cualquier módulo
    if (!preg_match('/^\d+\.\d+\.\d+$/', (string) ($j['version'] ?? ''))) $e[] = 'version: semver x.y.z';
    if ((int) ($j['abi'] ?? 0) !== ABI) $e[] = 'abi ' . ($j['abi'] ?? '?') . ' incompatible con este iProy (ABI ' . ABI . ')';
    if (empty($j['nucleo'])) $e[] = 'falta "nucleo": el rango de versiones de iProy con las que anda (por ejemplo ">=1.8 <2.0")';
    elseif (!version_en_rango(VERSION, (string) $j['nucleo'])) $e[] = "pide núcleo {$j['nucleo']} y este es " . VERSION;
    if (!in_array($j['estabilidad'] ?? 'pruebas', ['estable', 'pruebas', 'obsoleto'], true)) $e[] = 'estabilidad: estable | pruebas | obsoleto';
    if (empty($j['licencia'])) $e[] = 'falta licencia (identificador SPDX)';
    elseif (!in_array($j['licencia'], LICENCIAS_LIBRES, true)) $avisos[] = "Licencia «{$j['licencia']}»: no es de las libres conocidas. Si se activa, el nodo queda marcado como «contaminado».";
    $e = array_merge($e, plug_condiciones($j, $id));
    // archivos que nombra el manifiesto
    $ref = array_filter([$j['rutas'] ?? null, $j['lib'] ?? null, $j['hoja'] ?? null, $j['ui']['script'] ?? null]);
    foreach ((array) ($j['tareas'] ?? []) as $t) $ref[] = $t['archivo'] ?? '?';
    foreach ((array) ($j['suscribe'] ?? []) as $a) $ref[] = $a;
    foreach ($ref as $r) if (!is_string($r) || !isset($arch[$r])) $e[] = 'el manifiesto nombra un archivo que no está: ' . (is_string($r) ? $r : '?');
    if (!empty($j['ui']['script']) && !str_ends_with((string) $j['ui']['script'], '.js')) $e[] = 'ui.script debe ser un .js';
    // de quién es el id
    $man = manifiestos();
    if (isset($man[$id]) && empty($man[$id]['plugin'])) $e[] = "«{$id}» es un módulo de fábrica de iProy: un plugin no puede reemplazarlo";
    foreach ((array) ($j['requiere'] ?? []) as $dep) { $d = preg_replace('/>=.*/', '', (string) $dep); if (!isset($man[$d])) $avisos[] = "Requiere «{$d}», que no está en este nodo: no va a cargar hasta que esté."; }
    // código y migraciones
    $haySql = (bool) array_filter(array_keys($arch), fn($r) => str_starts_with($r, 'sql/'));
    $tpref = (string) ($j['tablas'] ?? '');
    if ($haySql && $tpref === '') $e[] = 'trae migraciones y le falta "tablas": el prefijo de sus tablas (por ejemplo "sg_")';
    if ($tpref !== '' && ($de = plug_prefijos_ocupados($id)[rtrim($tpref, '_')] ?? null)) $e[] = "el prefijo de tablas «{$tpref}» ya lo usa {$de}";
    foreach ($arch as $rel => $dat) {
        if (str_ends_with($rel, '.php')) $e = array_merge($e, plug_revisar_php($rel, $dat, $id));
        elseif (str_starts_with($rel, 'sql/') && str_ends_with($rel, '.sql') && $tpref !== '') $e = array_merge($e, plug_revisar_sql($rel, $dat, $tpref));
        elseif (str_ends_with($rel, '.sql')) $e[] = "$rel: los .sql van en la carpeta sql/";
        elseif (str_ends_with($rel, '.json') && json_decode($dat, true) === null && trim($dat) !== 'null') $e[] = "$rel: no es JSON válido";
    }
    if (!function_exists('token_get_all')) $avisos[] = 'Este PHP no trae «tokenizer»: no se pudo revisar la sintaxis del PHP del plugin.';
    $resumen = ['rutas' => !empty($j['rutas']), 'interfaz' => !empty($j['ui']['script']), 'tareas' => count((array) ($j['tareas'] ?? [])), 'suscribe' => array_keys((array) ($j['suscribe'] ?? [])),
        'migraciones' => array_values(array_filter(array_keys($arch), fn($r) => str_starts_with($r, 'sql/') && str_ends_with($r, '.sql'))), 'hoja_publica' => !empty($j['hoja']),
        'capacidades' => (array) ($j['capacidades'] ?? []), 'concedibles' => array_values((array) ($j['concedibles'] ?? [])), 'grupo' => $j['ui']['grupo'] ?? null];
    $inst = $man[$id] ?? null; $cmp = 'nuevo';
    if ($inst && !empty($inst['plugin'])) { $v = version_compare((string) $j['version'], (string) $inst['version']); $cmp = $v > 0 ? 'actualiza' : ($v === 0 ? 'igual' : 'anterior'); }
    return ['id' => $id, 'nombre' => (string) ($j['nombre'] ?? $id), 'version' => (string) ($j['version'] ?? ''), 'autor' => (string) ($j['autor'] ?? ''), 'sitio' => (string) ($j['sitio'] ?? ''),
        'descripcion' => (string) ($j['descripcion'] ?? ''), 'licencia' => (string) ($j['licencia'] ?? ''), 'libre' => in_array($j['licencia'] ?? '', LICENCIAS_LIBRES, true), 'nucleo' => (string) ($j['nucleo'] ?? ''),
        'requiere' => array_values((array) ($j['requiere'] ?? [])), 'archivos' => array_map('strlen', $arch), 'bytes' => array_sum(array_map('strlen', $arch)), 'trae' => $resumen,
        'comparacion' => $cmp, 'instalada' => $inst && !empty($inst['plugin']) ? (string) $inst['version'] : null,
        'errores' => array_values(array_unique($e)), 'avisos' => $avisos, '_contenido' => $arch];
}

function plug_exigir_web(): void { if (!plug_web()) throw new Fallo(403, 'En este nodo la instalación de plugins desde la pantalla está apagada (IPROY_PLUGINS_WEB=no)', 'plugins-apagados'); }

/** Recibe el .zip (cuerpo crudo), lo revisa y lo guarda en espera. No instala ni ejecuta nada. */
function plug_recibir(string $nombre): array {
    plug_exigir_web();
    $raw = (string) file_get_contents('php://input', false, null, 0, PLUG_ZIP_MAX + 1);
    if ($raw === '') throw new Fallo(422, 'No llegó ningún archivo');
    if (strlen($raw) > PLUG_ZIP_MAX) throw new Fallo(413, 'El .zip del plugin pesa más de ' . (PLUG_ZIP_MAX / 1048576) . ' MB');
    $sha = hash('sha256', $raw); $d = dir_datos('plugins-en-espera');
    foreach (glob("$d/*.zip") ?: [] as $v) if (filemtime($v) < time() - 86400) @unlink($v);
    $f = "$d/$sha.zip"; file_put_contents($f, $raw); @chmod($f, 0600);
    try { $r = plug_inspeccionar(plug_zip_leer($f)); } catch (Fallo $x) { @unlink($f); asentar('plugin.rechazado', ['archivo' => texto_corto(basename($nombre), 80), 'sha256' => $sha, 'motivo' => $x->getMessage()]); throw $x; }
    unset($r['_contenido']);
    $r += ['sha256' => $sha, 'archivo' => texto_corto(basename($nombre) ?: 'plugin.zip', 80), 'zip_bytes' => strlen($raw)];
    if ($r['errores']) { @unlink($f); asentar('plugin.rechazado', ['archivo' => $r['archivo'], 'sha256' => $sha, 'errores' => array_slice($r['errores'], 0, 8)], $r['id']); }
    else escribir_json("$d/$sha.json", ['archivo' => $r['archivo'], 'recibido' => date('c')]);
    return $r;
}

/** Instala (o actualiza) el plugin que quedó en espera con ese SHA-256. Un plugin nuevo queda desactivado. */
function plug_instalar(string $sha, array $o, array $u): array {
    plug_exigir_web();
    if (!preg_match('/^[0-9a-f]{64}$/', $sha)) throw new Fallo(422, 'Falta el SHA-256 del plugin revisado');
    $d = dir_datos('plugins-en-espera'); $f = "$d/$sha.zip";
    if (!is_file($f) || hash_file('sha256', $f) !== $sha) throw new Fallo(404, 'Ese plugin ya no está en espera: volvé a subirlo');
    $r = plug_inspeccionar(plug_zip_leer($f));
    if ($r['errores']) throw new Fallo(422, 'El plugin no cumple las condiciones: ' . implode('; ', array_slice($r['errores'], 0, 4)));
    if ($r['comparacion'] === 'anterior' && empty($o['anterior'])) throw new Fallo(409, "Está instalada la {$r['instalada']} y este archivo trae la {$r['version']}. Para instalarla igual, confirmá «Instalar una versión anterior».", 'anterior');
    $id = $r['id']; $dest = dir_plugins() . "/$id"; $tmp = dir_plugins() . "/.$id.nuevo";
    $estaba = is_dir($dest); $activo = $estaba && (resolver()['estado'][$id] ?? '') !== 'desactivado' && (int) (valor('SELECT activo FROM nucleo_modulo WHERE id = ?', [$id]) ?? 0) === 1;
    plug_borrar_dir($tmp);
    foreach ($r['_contenido'] as $rel => $dat) {
        $a = "$tmp/$rel"; if (!is_dir(dirname($a))) mkdir(dirname($a), 0700, true);
        if (file_put_contents($a, $dat) !== strlen($dat)) { plug_borrar_dir($tmp); throw new Fallo(500, 'No se pudo escribir el plugin en data/plugins (¿permisos o disco lleno?)'); }
    }
    $info = ['id' => $id, 'version' => $r['version'], 'sha256' => $sha, 'archivo' => leer_json("$d/$sha.json")['archivo'] ?? 'plugin.zip', 'instalado' => date('c'), 'por' => (string) ($u['usuario'] ?? 'sistema'),
        'anterior' => $estaba ? (manifiestos()[$id]['version'] ?? null) : null, 'archivos' => count($r['_contenido'])];
    if ($estaba) {   // la versión anterior se guarda (una sola) por si hay que volver
        $ant = dir_plugins() . "/.$id.anterior"; plug_borrar_dir($ant);
        if (!@rename($dest, $ant)) { plug_borrar_dir($tmp); throw new Fallo(500, 'No se pudo apartar la versión instalada del plugin'); }
    }
    if (!@rename($tmp, $dest)) { if ($estaba) @rename(dirname($dest) . "/.$id.anterior", $dest); plug_borrar_dir($tmp); throw new Fallo(500, 'No se pudo dejar el plugin en data/plugins'); }
    escribir_json(dir_datos('plugins') . "/$id.json", $info);
    @unlink($f); @unlink("$d/$sha.json");
    olvidar_cache();
    if (!$estaba) q('INSERT INTO nucleo_modulo (id, version, activo, estado) VALUES (?,?,0,?) ON DUPLICATE KEY UPDATE version = VALUES(version), activo = 0, estado = VALUES(estado)', [$id, $r['version'], 'desactivado']);
    asentar($estaba ? 'plugin.actualizado' : 'plugin.instalado', array_diff_key($info, ['id' => 1]), $id);
    $arr = $activo ? arrancar() : [];   // si estaba activo: corre sus migraciones nuevas y registra sus tareas
    return ['plugin' => plug_uno($id), 'actualizado' => $estaba, 'migraciones' => $arr[$id] ?? []];
}

/** Quita el plugin (tiene que estar desactivado). Sus tablas y su configuración quedan; la carpeta se aparta en data/plugins/.quitados/. */
function plug_quitar(string $id): void {
    plug_exigir_web();
    $m = manifiestos()[$id] ?? throw new Fallo(404, "No existe el plugin $id");
    if (empty($m['plugin'])) throw new Fallo(409, "«{$id}» es un módulo de fábrica de iProy: no se quita, se desactiva");
    if (isset(activos()[$id])) throw new Fallo(409, 'Primero desactivá el plugin');
    $q = dir_plugins() . '/.quitados'; if (!is_dir($q)) mkdir($q, 0700, true);
    if (!@rename($m['dir'], "$q/$id-{$m['version']}-" . date('Ymd-His'))) throw new Fallo(500, 'No se pudo apartar la carpeta del plugin');
    plug_borrar_dir(dir_plugins() . "/.$id.anterior");
    @unlink(dir_datos('plugins') . "/$id.json");
    q('DELETE FROM nucleo_modulo WHERE id = ?', [$id]);
    q('DELETE FROM nucleo_tarea WHERE id LIKE ?', ["$id:%"]);
    asentar('plugin.quitado', ['version' => $m['version']], $id);
    olvidar_cache();
}
function plug_borrar_dir(string $d): void {
    if (!is_dir($d) || !str_starts_with(realpath($d) ?: '', realpath(dir_plugins()) . DIRECTORY_SEPARATOR)) return;
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $x) { $x->isDir() && !$x->isLink() ? @rmdir($x->getPathname()) : @unlink($x->getPathname()); }
    @rmdir($d);
}
function plug_uno(string $id): ?array {
    $m = manifiestos()[$id] ?? null; if (!$m || empty($m['plugin'])) return null;
    $i = leer_json(dir_datos('plugins') . "/$id.json");
    return ['id' => $id, 'nombre' => $m['nombre'], 'version' => $m['version'] ?? '', 'autor' => (string) ($m['autor'] ?? ''), 'sitio' => (string) ($m['sitio'] ?? ''), 'descripcion' => $m['descripcion'],
        'licencia' => (string) ($m['licencia'] ?? ''), 'libre' => (bool) $m['libre'], 'estado' => resolver()['estado'][$id] ?? '?', 'error' => $m['errores'] ? implode('; ', $m['errores']) : valor('SELECT error FROM nucleo_modulo WHERE id = ?', [$id]),
        'interfaz' => !empty($m['ui']['script']), 'instalado' => $i['instalado'] ?? null, 'por' => $i['por'] ?? null, 'sha256' => $i['sha256'] ?? null, 'archivo' => $i['archivo'] ?? null,
        'a_mano' => !$i, 'puede_volver' => is_dir(dir_plugins() . "/.$id.anterior")];
}
function plug_lista(): array {
    $l = []; foreach (manifiestos() as $id => $m) if (!empty($m['plugin'])) $l[] = plug_uno($id);
    return ['plugins' => $l, 'web' => plug_web(), 'carpeta' => 'data/plugins',
        'condiciones' => ['zip_mb' => PLUG_ZIP_MAX / 1048576, 'total_mb' => PLUG_TOTAL_MAX / 1048576, 'archivo_mb' => PLUG_ARCHIVO_MAX / 1048576, 'archivos' => PLUG_ARCHIVOS_MAX, 'extensiones' => PLUG_EXT, 'abi' => ABI, 'nucleo' => VERSION]];
}
