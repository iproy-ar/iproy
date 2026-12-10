<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
/**
 * Módulo intercambio · formato «pim-intercambio/1»: el paquete con el que dos sistemas de mantenimiento se pasan todos sus datos.
 *
 * Un .zip (sin ZIP64) que cualquiera de los dos puede escribir y leer:
 *   manifest.json                  bases, tablas, columnas, clave primaria, filas, clase y SHA-256 de cada archivo
 *   estructura/<base>.sql          CREATE TABLE / CREATE VIEW
 *   datos/<base>/<tabla>.sql.gz    datos de UNA tabla (gzip)
 *   xlsx/<base>.xlsx               la misma base en una planilla: «Índice», «Estructura» y una hoja por tabla
 *   traduccion.json                (opcional) cómo leer esas tablas en el modelo PIM y qué acepta de vuelta el sistema que exportó
 * Reglas de los datos (para no tener que interpretar SQL): cada línea que empieza con «INSERT INTO» es una sentencia completa de forma
 * fija, INSERT INTO `tabla` (`col`,…) VALUES (…),(…); con valores NULL · número · 0xHEX · 'texto con escape de barra'.
 * utf8mb4, time_zone '+00:00' (solo afecta a TIMESTAMP), sql_mode NO_AUTO_VALUE_ON_ZERO.
 * Nunca viajan claves, tokens ni secretos (tablas «sensible» enteras y columnas sueltas, que el manifiesto lista).
 * Todo trabaja por pasos reanudables: cada pedido hace unos segundos y devuelve el avance.
 * Especificación completa: docs/intercambio/FORMATO.md. Este archivo no depende del núcleo salvo por la carpeta de datos.
 */
declare(strict_types=1);

namespace Modulos\Intercambio;

use PDO;
use RuntimeException;
use Throwable;

function ix_sistema(): string { return (string) ($GLOBALS['ix_sistema'] ?? 'iProy'); }
function ix_version(): string { return (string) ($GLOBALS['ix_version'] ?? IX_V); }
const IX_V = '1.0.0';
const IX_FORMATO = 'pim-intercambio/1';
const IX_LOTE = 1000;                 // filas por consulta
const IX_FILAS_SENT = 200;            // filas por sentencia INSERT
const IX_BYTES_SENT = 131072;         // tamaño orientativo de una sentencia
const IX_XLSX_MAX = 200000;           // filas por hoja de Excel (lo que pasa va solo en el .sql.gz)
const IX_CELDA_MAX = 32000;           // Excel admite 32.767 caracteres por celda
const IX_ZIP_MAX = 4000000000;        // sin ZIP64
const IX_SUBIDA_MAX = 3500000000;
const IX_RE_COL_SENSIBLE = '/((^|_)(password|passwd|pass|contrasena|pwd|token|tokens|secreto|secret|pimienta|salt|bearer|apikey|api_key|hash_clave|clave_hash|clave_privada|privada)(_|$)|^script_url|^oauth_sub$|^clave_local$|chat_id$)/i';
const IX_RE_TABLA_SENSIBLE = '/^(nucleo_recuperacion|nucleo_malla_hub|iproy_auth_local|nucleo_hub_nonce|nucleo_sobre_visto|pim_cliente|pim_clientes|pim_token.*|pim_jti.*|.*_token|.*_tokens)$/i';
const IX_RE_COLA = '/^(nucleo_salida|nucleo_hub_buzon|nucleo_hub_oyente|nucleo_rpc|nucleo_puente_visto|sync_outbox|sync_changelog|iproy_gas_cola|iproy_gas_cache)$/i';
const IX_RE_PESADA = '/^(nucleo_evento|tel_.*|telemetria_.*|pim_observacion|alarma_evento.*)$/i';

final class IxError extends RuntimeException {}

// ───────────────────────── carpeta y estado ─────────────────────────
function ix_dir(): string {
    $d = (string)(getenv('IPROY_IX_DIR') ?: \Nucleo\dir_datos('intercambio'));
    if (!is_dir($d)) @mkdir($d, 0700, true);
    return $d;
}
function ix_id_ok(string $id): bool { return (bool)preg_match('/^(exp|imp)-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$/', $id); }
function ix_id_nuevo(string $pref): string { return $pref . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)); }
function ix_ruta(string $id): string { if (!ix_id_ok($id)) throw new IxError('identificador inválido'); return ix_dir() . '/' . $id; }
function ix_est_leer(string $id): array {
    $f = ix_ruta($id) . '/estado.json';
    $e = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if (!is_array($e)) throw new IxError('no existe ese paquete');
    return $e;
}
function ix_est_guardar(string $id, array $e): void {
    $d = ix_ruta($id); if (!is_dir($d)) mkdir($d, 0755, true);
    $t = $d . '/estado.json.tmp';
    if (file_put_contents($t, json_encode($e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX) === false) throw new IxError('no se pudo guardar el estado (¿disco lleno?)');
    rename($t, $d . '/estado.json');
}
function ix_borrar_arbol(string $d): void {
    if (!is_dir($d)) return;
    foreach (scandir($d) ?: [] as $x) { if ($x === '.' || $x === '..') continue; $p = $d . '/' . $x; is_dir($p) ? ix_borrar_arbol($p) : @unlink($p); }
    @rmdir($d);
}
function ix_nombre_ok(string $s): bool { return (bool)preg_match('/^[A-Za-z0-9_$]{1,64}$/', $s); }
function ix_q(string $s): string { if (!ix_nombre_ok($s)) throw new IxError('nombre no admitido: ' . mb_substr($s, 0, 40)); return '`' . $s . '`'; }

// ───────────────────────── esquema ─────────────────────────
function ix_clase(string $tabla): string {
    if (preg_match(IX_RE_TABLA_SENSIBLE, $tabla)) return 'sensible';
    if (preg_match(IX_RE_COLA, $tabla)) return 'cola';
    if (preg_match(IX_RE_PESADA, $tabla)) return 'pesada';
    return 'normal';
}
/** Tablas y vistas de la base de $p con sus columnas y clave primaria. */
function ix_esquema(PDO $p): array {
    try { $p->exec('SET SESSION information_schema_stats_expiry = 0'); } catch (Throwable $e) { }
    $o = [];
    foreach ($p->query("SELECT TABLE_NAME t, TABLE_TYPE tp, TABLE_ROWS f, COALESCE(DATA_LENGTH,0) + COALESCE(INDEX_LENGTH,0) b, TABLE_COMMENT c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!ix_nombre_ok((string)$r['t'])) continue;
        $o[$r['t']] = ['tipo' => $r['tp'] === 'VIEW' ? 'vista' : 'tabla', 'filas' => (int)$r['f'], 'bytes' => (int)$r['b'], 'coment' => (string)$r['c'], 'cols' => [], 'pk' => [], 'clase' => ix_clase((string)$r['t'])];
    }
    foreach ($p->query("SELECT TABLE_NAME t, COLUMN_NAME n, COLUMN_TYPE ct, DATA_TYPE dt, IS_NULLABLE nu, COLUMN_KEY k, COLUMN_DEFAULT d, EXTRA x, COLUMN_COMMENT c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!isset($o[$r['t']]) || !ix_nombre_ok((string)$r['n'])) continue;
        $gen = (bool)preg_match('/\\b(VIRTUAL|STORED|PERSISTENT)\\b/i', (string)$r['x']);      // ojo: MySQL 8 pone «DEFAULT_GENERATED» en columnas comunes con valor por defecto
        $o[$r['t']]['cols'][] = ['n' => $r['n'], 'tipo' => $r['ct'], 'dt' => strtolower((string)$r['dt']), 'nulo' => $r['nu'] === 'YES', 'clave' => (string)$r['k'], 'defecto' => $r['d'], 'extra' => (string)$r['x'], 'coment' => (string)$r['c'],
            'gen' => $gen, 'sens' => (bool)preg_match(IX_RE_COL_SENSIBLE, (string)$r['n']), 'uniq' => in_array((string)$r['k'], ['PRI', 'UNI'], true)];
    }
    foreach ($p->query("SELECT TABLE_NAME t, COLUMN_NAME n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME = 'PRIMARY' ORDER BY TABLE_NAME, SEQ_IN_INDEX")->fetchAll(PDO::FETCH_ASSOC) as $r)
        if (isset($o[$r['t']])) $o[$r['t']]['pk'][] = $r['n'];
    return $o;
}
/** Adapta un CREATE TABLE escrito por el otro motor (MySQL 8 ↔ MariaDB): solo cambia intercalaciones que el motor local no conoce. */
function ix_crear_portable(string $sql, string $motorLocal): string {
    if (stripos($motorLocal, 'mariadb') !== false)
        return (string)preg_replace(['/utf8mb4_0900_(as_cs|bin)/i', '/utf8mb4_0900_[a-z_]+/i', '/utf8mb4_[a-z]{2,3}_0900_[a-z_]+/i'], ['utf8mb4_bin', 'utf8mb4_unicode_ci', 'utf8mb4_unicode_ci'], $sql);
    return (string)preg_replace('/utf8mb4_uca1400_[a-z_]+/i', 'utf8mb4_unicode_ci', $sql);
}
function ix_base_nombre(PDO $p): string { return (string)$p->query('SELECT DATABASE()')->fetchColumn(); }
/** Inventario para la pantalla: qué hay, cuánto pesa y qué clase tiene cada tabla. */
function ix_inventario(array $con, bool $detalle = false): array {
    $o = [];
    foreach ($con as $k => $p) {
        $ts = [];
        foreach (ix_esquema($p) as $t => $x)
            $ts[] = ['t' => $t, 'tipo' => $x['tipo'], 'filas' => $x['filas'], 'bytes' => $x['bytes'], 'clase' => $x['clase'], 'cols' => count($x['cols']), 'pk' => $x['pk'],
                     'sensibles' => array_values(array_map(fn($c) => $c['n'], array_filter($x['cols'], fn($c) => $c['sens'])))] + ($detalle ? ['columnas' => array_map(fn($c) => $c['n'], $x['cols'])] : []);
        $o[$k] = ['nombre' => ix_base_nombre($p), 'tablas' => $ts];
    }
    return $o;
}

// ───────────────────────── valores ─────────────────────────
const IX_DT_NUM = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real', 'year'];
const IX_DT_BIN = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit', 'geometry', 'point', 'linestring', 'polygon'];
function ix_lit($v, string $dt): string {
    if ($v === null) return 'NULL';
    if (is_bool($v)) return $v ? '1' : '0';
    if (is_int($v)) return (string)$v;
    if (is_float($v)) return is_finite($v) ? var_export($v, true) : 'NULL';
    $v = (string)$v;
    if (in_array($dt, IX_DT_BIN, true)) return $v === '' ? "''" : '0x' . bin2hex($v);
    if (in_array($dt, IX_DT_NUM, true) && preg_match('/^-?[0-9]+(\.[0-9]+)?([eE][+-]?[0-9]+)?$/', $v)) return $v;
    return "'" . strtr($v, ["\\" => "\\\\", "'" => "\\'", "\0" => "\\0", "\n" => "\\n", "\r" => "\\r", "\x1a" => "\\Z"]) . "'";
}
/** ¿La parte VALUES de una sentencia tiene solo valores (NULL, números, 0xHEX, 'texto')? Lineal; no admite nada más. */
function ix_valores_ok(string $s, int $i): bool {
    $n = strlen($s);
    while (true) {
        if ($i >= $n || $s[$i] !== '(') return false;
        $i++;
        while (true) {
            if ($i >= $n) return false;
            if ($s[$i] === "'") {
                $i++;
                while (true) {
                    $i += strcspn($s, "'\\", $i);
                    if ($i >= $n) return false;
                    if ($s[$i] === '\\') { $i += 2; continue; }
                    $i++; break;
                }
            } else {
                $k = strspn($s, '0123456789abcdefABCDEFxX.+-NUL', $i);
                if ($k === 0) return false;
                $i += $k;
            }
            if ($i >= $n) return false;
            if ($s[$i] === ',') { $i++; continue; }
            if ($s[$i] === ')') { $i++; break; }
            return false;
        }
        if ($i >= $n) return false;
        if ($s[$i] === ',') { $i++; continue; }
        return $s[$i] === ';' && $i === $n - 1;
    }
}
function ix_utf8(string $s): string { return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252'); }
function ix_xml(string $s): string {
    $s = (string)preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', ix_utf8($s));
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}
function ix_celda($v, string $dt, int $estilo = 0): string {
    if ($v === null || $v === '') return '<c/>';
    $st = $estilo ? ' s="' . $estilo . '"' : '';
    if (is_int($v) || is_float($v)) return '<c' . $st . '><v>' . (is_float($v) ? var_export($v, true) : $v) . '</v></c>';
    $v = (string)$v;
    if (in_array($dt, IX_DT_BIN, true)) $v = '0x' . bin2hex(substr($v, 0, 15000)) . (strlen($v) > 15000 ? '…' : '');
    elseif (in_array($dt, IX_DT_NUM, true) && strlen($v) < 16 && preg_match('/^-?(0|[1-9][0-9]*)(\.[0-9]+)?$/', $v)) return '<c' . $st . '><v>' . $v . '</v></c>';
    if (mb_strlen($v, '8bit') > IX_CELDA_MAX) $v = mb_substr(ix_utf8($v), 0, IX_CELDA_MAX - 20) . ' …[cortado]';
    return '<c' . $st . ' t="inlineStr"><is><t xml:space="preserve">' . ix_xml($v) . '</t></is></c>';
}

// ───────────────────────── ZIP propio (sin extensiones; guardado o deflate; sin ZIP64) ─────────────────────────
/** Comprime $partes (textos o ['archivo'=>ruta]) a $tmp. Devuelve [crc, tamaño comprimido, tamaño real, método]. */
function ix_zip_preparar(array $partes, string $tmp, bool $deflate): array {
    $o = fopen($tmp, 'wb'); if (!$o) throw new IxError('no se pudo escribir en la carpeta de intercambio');
    $h = hash_init('crc32b'); $u = 0; $dc = $deflate ? deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]) : null;
    $pon = function (string $b) use ($o, $h, &$u, $dc) { if ($b === '') return; hash_update($h, $b); $u += strlen($b); fwrite($o, $dc ? deflate_add($dc, $b, ZLIB_NO_FLUSH) : $b); };
    foreach ($partes as $p) {
        if (is_string($p)) { $pon($p); continue; }
        $i = fopen($p['archivo'], 'rb'); if (!$i) throw new IxError('falta un archivo del paquete');
        while (!feof($i)) { $b = fread($i, 1048576); if ($b === false) break; $pon($b); }
        fclose($i);
    }
    if ($dc) fwrite($o, deflate_add($dc, '', ZLIB_FINISH));
    fclose($o); clearstatcache(true, $tmp);
    return [hexdec(hash_final($h)), (int)filesize($tmp), $u, $deflate ? 8 : 0];
}
/** Agrega una entrada al final de $zip (abierto en 'ab'/'cb'). $ents acumula el directorio. */
function ix_zip_agregar($zh, array &$ents, string $nombre, string $tmp, array $info): void {
    [$crc, $cs, $us, $met] = $info;
    $off = (int)ftell($zh); if ($off === 0) { fseek($zh, 0, SEEK_END); $off = (int)ftell($zh); }
    if ($off + $cs + 100 > IX_ZIP_MAX || $us > 0xFFFFFFFE) throw new IxError('el paquete supera los 4 GB: exportá el historial crudo por separado');
    $t = getdate(); $dt = (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday']; $tm = ($t['hours'] << 11) | ($t['minutes'] << 5) | ($t['seconds'] >> 1);
    fwrite($zh, pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $met, $tm, $dt, $crc, $cs, $us, strlen($nombre), 0) . $nombre);
    $i = fopen($tmp, 'rb'); stream_copy_to_stream($i, $zh); fclose($i);
    $ents[] = [$nombre, $crc, $cs, $us, $met, $off, $tm, $dt];
}
function ix_zip_cerrar($zh, array $ents): void {
    if (count($ents) > 65000) throw new IxError('demasiados archivos para un .zip');
    fseek($zh, 0, SEEK_END); $ini = (int)ftell($zh); $n = 0;
    foreach ($ents as [$nombre, $crc, $cs, $us, $met, $off, $tm, $dt]) {
        $b = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $met, $tm, $dt, $crc, $cs, $us, strlen($nombre), 0, 0, 0, 0, 0, $off) . $nombre;
        fwrite($zh, $b); $n += strlen($b);
    }
    fwrite($zh, pack('VvvvvVVv', 0x06054b50, 0, 0, count($ents), count($ents), $n, $ini, 0));
}
/** Directorio de un .zip: nombre → [método, crc, comprimido, real, desplazamiento del encabezado local]. */
function ix_zip_dir(string $zip): array {
    $h = fopen($zip, 'rb'); if (!$h) throw new IxError('no se pudo abrir el paquete');
    $tam = (int)filesize($zip); $cola = min($tam, 66000); fseek($h, $tam - $cola); $b = (string)fread($h, $cola);
    $p = strrpos($b, "PK\x05\x06"); if ($p === false) { fclose($h); throw new IxError('el archivo no es un .zip completo'); }
    $e = unpack('vdisco/vdisco2/vn1/vn/Vtam/Voff', substr($b, $p + 4, 16));
    if ($e['n'] === 0xFFFF || $e['off'] === 0xFFFFFFFF) { fclose($h); throw new IxError('el .zip usa ZIP64 (más de 4 GB): no se admite'); }
    fseek($h, $e['off']); $d = (string)fread($h, $e['tam']); fclose($h);
    $o = []; $i = 0;
    for ($k = 0; $k < $e['n']; $k++) {
        if (substr($d, $i, 4) !== "PK\x01\x02") throw new IxError('directorio del .zip dañado');
        $c = unpack('vver/vnec/vflag/vmet/vtm/vdt/Vcrc/Vcs/Vus/vnl/vxl/vcl/vdisk/vint/Vext/Voff', substr($d, $i + 4, 42));
        $nombre = substr($d, $i + 46, $c['nl']);
        $o[$nombre] = [$c['met'], $c['crc'], $c['cs'], $c['us'], $c['off']];
        $i += 46 + $c['nl'] + $c['xl'] + $c['cl'];
    }
    return $o;
}
/** Recorre el contenido de una entrada; $f(bloque) por cada trozo ya descomprimido. Verifica el CRC. */
function ix_zip_leer(string $zip, array $ent, callable $f): void {
    [$met, $crc, $cs, $us, $off] = $ent;
    if ($met !== 0 && $met !== 8) throw new IxError('método de compresión no admitido en el .zip');
    $h = fopen($zip, 'rb'); fseek($h, $off); $l = (string)fread($h, 30);
    if (substr($l, 0, 4) !== "PK\x03\x04") { fclose($h); throw new IxError('entrada del .zip dañada'); }
    $x = unpack('vnl/vxl', substr($l, 26, 4)); fseek($h, $off + 30 + $x['nl'] + $x['xl']);
    $ic = $met === 8 ? inflate_init(ZLIB_ENCODING_RAW) : null; $hc = hash_init('crc32b'); $falta = $cs;
    while ($falta > 0) {
        $b = fread($h, (int)min(1048576, $falta)); if ($b === false || $b === '') break; $falta -= strlen($b);
        $s = $ic ? inflate_add($ic, $b, ZLIB_NO_FLUSH) : $b;
        if ($s !== '' && $s !== false) { hash_update($hc, $s); $f($s); }
    }
    fclose($h);
    if ($falta > 0 || hexdec(hash_final($hc)) !== $crc) throw new IxError('una parte del paquete llegó dañada (CRC)');
}
function ix_zip_extraer(string $zip, array $ent, string $dest): void {
    $o = fopen($dest, 'wb'); if (!$o) throw new IxError('no se pudo escribir en la carpeta de intercambio');
    try { ix_zip_leer($zip, $ent, function (string $b) use ($o) { fwrite($o, $b); }); } finally { fclose($o); }
}
function ix_zip_texto(string $zip, array $ent, int $max = 30000000): string {
    if ($ent[3] > $max) throw new IxError('archivo demasiado grande dentro del paquete');
    $t = ''; ix_zip_leer($zip, $ent, function (string $b) use (&$t) { $t .= $b; }); return $t;
}

// ───────────────────────── EXPORTAR ─────────────────────────
/**
 * $opt: crudo (bool: incluye tablas «pesada»), solo (lista «base.tabla» para exportar solo esas, p. ej. el respaldo previo a importar),
 *       etiqueta (texto libre). Devuelve el id del paquete.
 */
function ix_exp_iniciar(array $con, array $opt, string $quien, string $motivo = 'exportación'): string {
    $solo = isset($opt['solo']) && is_array($opt['solo']) ? array_flip(array_map('strval', $opt['solo'])) : null;
    $crudo = !empty($opt['crudo']);
    $tablas = []; $bases = [];
    foreach ($con as $k => $p) {
        if (!preg_match('/^[a-z0-9_]{1,20}$/', (string)$k)) continue;
        $esq = ix_esquema($p);
        $bases[$k] = ['nombre' => ix_base_nombre($p), 'motor' => (string)$p->query('SELECT VERSION()')->fetchColumn(), 'vistas' => [], 'omitidas' => []];
        foreach ($esq as $t => $x) {
            if ($solo !== null && !isset($solo[$k . '.' . $t])) continue;
            if ($x['tipo'] === 'vista') { $bases[$k]['vistas'][] = $t; continue; }
            if ($x['clase'] === 'sensible') { $bases[$k]['omitidas'][] = ['tabla' => $t, 'motivo' => 'claves o tokens: no viaja']; continue; }
            if ($x['clase'] === 'cola' && $solo === null) { $bases[$k]['omitidas'][] = ['tabla' => $t, 'motivo' => 'cola de copias hacia Google: solo sirve en este servidor']; continue; }
            if ($x['clase'] === 'pesada' && !$crudo && $solo === null) { $bases[$k]['omitidas'][] = ['tabla' => $t, 'motivo' => 'historial crudo o registro: se exporta marcando «incluir historial crudo»', 'filas' => $x['filas']]; continue; }
            if (!$x['cols']) continue;
            // un token que además es clave (primaria o única) no se puede dejar vacío: viaja su SHA-256 recortado, que sigue siendo único y no sirve como token
            $malo = false;
            foreach ($x['cols'] as &$c) {
                $c['hash'] = 0;
                if ($c['sens'] && ($c['uniq'] || in_array($c['n'], $x['pk'], true))) {
                    $len = preg_match('/^(?:var)?char\((\d+)\)/i', (string)$c['tipo'], $mm) ? min(64, (int)$mm[1]) : 0;
                    if ($len >= 16) { $c['hash'] = $len; $c['sens'] = false; } else $malo = true;
                }
            }
            unset($c);
            if ($malo) { $bases[$k]['omitidas'][] = ['tabla' => $t, 'motivo' => 'su clave es un token: no viaja']; continue; }
            $tablas[] = ['b' => $k, 't' => $t, 'clase' => $x['clase'], 'pk' => $x['pk'], 'coment' => $x['coment'],
                'cols' => array_map(fn($c) => ['n' => $c['n'], 'tipo' => $c['tipo'], 'dt' => $c['dt'], 'nulo' => $c['nulo'], 'clave' => $c['clave'], 'defecto' => $c['defecto'], 'extra' => $c['extra'], 'coment' => $c['coment'], 'gen' => $c['gen'], 'sens' => $c['sens'], 'hash' => $c['hash']], $x['cols']),
                'est' => $x['filas'], 'hechas' => 0, 'cur' => null, 'off' => 0, 'ini' => false, 'fin' => false, 'xlsx' => $x['clase'] !== 'pesada', 'xcortada' => false];
        }
    }
    if (!$tablas) throw new IxError('no hay tablas para exportar');
    $id = ix_id_nuevo('exp');
    ix_est_guardar($id, ['id' => $id, 'tipo' => 'exp', 'v' => IX_V, 'motivo' => $motivo, 'creado' => date('c'), 'por' => $quien, 'etiqueta' => mb_substr(trim((string)($opt['etiqueta'] ?? '')), 0, 80),
        'opciones' => ['claves' => false, 'crudo' => $crudo, 'solo' => $solo !== null], 'fase' => 'datos', 'i' => 0, 'bases' => $bases, 'tablas' => $tablas,
        'zip' => ['ents' => [], 'i' => 0, 'lista' => null], 'archivo' => null, 'bytes' => 0, 'filas' => 0, 'error' => null]);
    return $id;
}
function ix_gz_ruta(string $id, array $T): string { $d = ix_ruta($id) . '/p/datos/' . $T['b']; if (!is_dir($d)) mkdir($d, 0755, true); return $d . '/' . $T['t'] . '.sql.gz'; }
function ix_xml_ruta(string $id, array $T): string { $d = ix_ruta($id) . '/x/' . $T['b']; if (!is_dir($d)) mkdir($d, 0755, true); return $d . '/' . $T['t'] . '.xml'; }
/** Condición «después del cursor» para una clave primaria de varias columnas (forma que usa el índice). */
function ix_despues(array $pk, array $cur): array {
    $or = []; $par = [];
    for ($i = 0; $i < count($pk); $i++) {
        $and = [];
        for ($j = 0; $j < $i; $j++) { $and[] = ix_q($pk[$j]) . ' = ?'; $par[] = $cur[$j]; }
        $and[] = ix_q($pk[$i]) . ' > ?'; $par[] = $cur[$i];
        $or[] = '(' . implode(' AND ', $and) . ')';
    }
    return ['(' . implode(' OR ', $or) . ')', $par];
}
function ix_cur_guardar(array $v): array { return array_map(fn($x) => is_string($x) && !mb_check_encoding($x, 'UTF-8') ? ['b64' => base64_encode($x)] : $x, $v); }
function ix_cur_leer(array $v): array { return array_map(fn($x) => is_array($x) ? base64_decode((string)$x['b64']) : $x, $v); }

/** Un paso de la exportación: trabaja hasta $seg segundos y devuelve el avance. */
function ix_exp_paso(string $id, array $con, float $seg = 8.0): array {
    $E = ix_est_leer($id); if (($E['tipo'] ?? '') !== 'exp') throw new IxError('ese paquete no es una exportación');
    $t0 = microtime(true); $dir = ix_ruta($id);
    $lock = fopen($dir . '/paso.lock', 'c'); if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return ix_exp_resumen($E) + ['ocupado' => true];
    try {
        $una = true;
        while ($E['fase'] !== 'listo' && ($una || microtime(true) - $t0 < $seg)) {
            $una = false;
            if ($E['fase'] === 'datos') {
                if ($E['i'] >= count($E['tablas'])) { $E['fase'] = 'estructura'; continue; }
                $T = &$E['tablas'][$E['i']];
                if (!isset($con[$T['b']])) throw new IxError('no hay conexión con la base «' . $T['b'] . '»');
                ix_exp_tabla($id, $E, $T, $con[$T['b']], $t0, $seg);
                if ($T['fin']) $E['i']++;
                unset($T);
            } elseif ($E['fase'] === 'estructura') {
                ix_exp_estructura($id, $E, $con); $E['fase'] = 'xlsx'; $E['i'] = 0;
            } elseif ($E['fase'] === 'xlsx') {
                $ks = array_keys($E['bases']);
                if ($E['i'] >= count($ks)) { $E['fase'] = 'zip'; $E['i'] = 0; continue; }
                ix_exp_xlsx($id, $E, $ks[$E['i']]); $E['i']++;
            } elseif ($E['fase'] === 'zip') {
                ix_exp_zip($id, $E, $t0, $seg);
            }
            ix_est_guardar($id, $E);
        }
    } catch (Throwable $e) {
        $E['error'] = mb_substr($e->getMessage(), 0, 300); ix_est_guardar($id, $E); throw $e;
    } finally { flock($lock, LOCK_UN); fclose($lock); }
    ix_est_guardar($id, $E);
    return ix_exp_resumen($E);
}
function ix_exp_resumen(array $E): array {
    $tot = 0; $he = 0; $nt = count($E['tablas']); $li = 0; $act = null;
    foreach ($E['tablas'] as $T) { $tot += max($T['est'], $T['hechas']); $he += $T['hechas']; if ($T['fin']) $li++; elseif ($act === null) $act = $T['b'] . '.' . $T['t']; }
    return ['ok' => true, 'id' => $E['id'], 'fase' => $E['fase'], 'tablas' => $nt, 'tablas_listas' => $li, 'filas' => $he, 'filas_estimadas' => $tot, 'actual' => $E['fase'] === 'datos' ? $act : null,
            'archivo' => $E['archivo'], 'bytes' => $E['bytes'], 'creado' => $E['creado'], 'por' => $E['por'], 'etiqueta' => $E['etiqueta'], 'opciones' => $E['opciones'], 'motivo' => $E['motivo'], 'error' => $E['error']];
}
function ix_exp_tabla(string $id, array &$E, array &$T, PDO $p, float $t0, float $seg): void {
    $p->exec('SET NAMES utf8mb4'); $p->exec("SET time_zone = '+00:00'");
    $gz = gzopen(ix_gz_ruta($id, $T), 'ab6'); if (!$gz) throw new IxError('no se pudo escribir el archivo de datos');
    $xf = $T['xlsx'] && !$T['xcortada'] ? fopen(ix_xml_ruta($id, $T), 'ab') : null;
    $sql = array_values(array_filter($T['cols'], fn($c) => !$c['gen'] && !$c['sens']));          // columnas que van al .sql
    $xls = array_values(array_filter($T['cols'], fn($c) => !$c['sens']));                        // columnas que van al Excel
    try {
        if (!$T['ini']) {
            $crea = (string)($p->query('SHOW CREATE TABLE ' . ix_q($T['t']))->fetch(PDO::FETCH_NUM)[1] ?? '');
            $crea = preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', (string)preg_replace('/\s*\n\s*/', ' ', $crea), 1);
            gzwrite($gz, '-- ' . IX_FORMATO . ' · ' . ix_sistema() . ' ' . ix_version() . ' · ' . gmdate('Y-m-d\TH:i:s\Z') . "\n-- TABLA " . $T['b'] . '.' . $T['t'] . "\n"
                . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '+00:00';\n" . $crea . ";\n");
            if ($xf) fwrite($xf, '<row>' . implode('', array_map(fn($c) => ix_celda($c['n'], 'varchar', 1), $xls)) . '</row>');
            $T['ini'] = true;
        }
        $sel = 'SELECT ' . implode(', ', array_map(fn($c) => ix_q($c['n']), $T['cols'])) . ' FROM ' . ix_q($T['t']);
        $pre = 'INSERT INTO ' . ix_q($T['t']) . ' (' . implode(',', array_map(fn($c) => ix_q($c['n']), $sql)) . ') VALUES ';
        $pk = $T['pk']; $ipk = []; foreach ($pk as $k) foreach ($T['cols'] as $i => $c) if ($c['n'] === $k) $ipk[] = $i;
        $isql = []; $ixls = []; $ihash = []; foreach ($T['cols'] as $i => $c) { if (!$c['gen'] && !$c['sens']) $isql[] = $i; if (!$c['sens']) $ixls[] = $i; if (!empty($c['hash'])) $ihash[$i] = (int)$c['hash']; }
        while (true) {
            if ($pk) {
                if ($T['cur'] === null) $st = $p->query($sel . ' ORDER BY ' . implode(', ', array_map(__NAMESPACE__ . '\\ix_q', $pk)) . ' LIMIT ' . IX_LOTE);
                else { [$w, $par] = ix_despues($pk, ix_cur_leer($T['cur'])); $st = $p->prepare($sel . ' WHERE ' . $w . ' ORDER BY ' . implode(', ', array_map(__NAMESPACE__ . '\\ix_q', $pk)) . ' LIMIT ' . IX_LOTE); $st->execute($par); }
            } else $st = $p->query($sel . ' LIMIT ' . IX_LOTE . ' OFFSET ' . (int)$T['off']);
            $rs = $st->fetchAll(PDO::FETCH_NUM); $st->closeCursor();
            if (!$rs) { $T['fin'] = true; break; }
            $buf = ''; $nb = 0; $xb = ''; $ult = end($rs);
            foreach ($rs as $r) {
                foreach ($ihash as $i => $len) if ($r[$i] !== null) $r[$i] = substr(hash('sha256', (string)$r[$i]), 0, $len);
                $vals = []; foreach ($isql as $i) $vals[] = ix_lit($r[$i], $T['cols'][$i]['dt']);
                $buf .= ($nb ? ',' : $pre) . '(' . implode(',', $vals) . ')'; $nb++;
                if ($nb >= IX_FILAS_SENT || strlen($buf) >= IX_BYTES_SENT) { gzwrite($gz, $buf . ";\n"); $buf = ''; $nb = 0; }
                if ($xf) {
                    if ($T['hechas'] >= IX_XLSX_MAX) { $T['xcortada'] = true; fclose($xf); $xf = null; }
                    else { $xb .= '<row>'; foreach ($ixls as $i) $xb .= ix_celda($r[$i], $T['cols'][$i]['dt']); $xb .= '</row>'; }
                }
                $T['hechas']++;
            }
            if ($nb) gzwrite($gz, $buf . ";\n");
            if ($xf && $xb !== '') fwrite($xf, $xb);
            if ($pk) $T['cur'] = ix_cur_guardar(array_map(fn($i) => $ult[$i], $ipk)); else $T['off'] += count($rs);
            if (count($rs) < IX_LOTE) { $T['fin'] = true; break; }
            if (microtime(true) - $t0 >= $seg) break;
        }
    } finally { gzclose($gz); if ($xf) fclose($xf); }
    if ($T['fin']) {
        $f = ix_gz_ruta($id, $T); clearstatcache(true, $f);
        $T['sha256'] = hash_file('sha256', $f); $T['bytes'] = (int)filesize($f); $E['filas'] += $T['hechas'];
    }
}
function ix_exp_estructura(string $id, array &$E, array $con): void {
    $d = ix_ruta($id) . '/p/estructura'; if (!is_dir($d)) mkdir($d, 0755, true);
    foreach ($E['bases'] as $k => &$B) {
        $p = $con[$k]; $s = '-- ' . IX_FORMATO . ' · estructura de la base «' . $k . '» (' . $B['nombre'] . ') · ' . gmdate('Y-m-d\TH:i:s\Z') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n";
        foreach ($E['tablas'] as $T) if ($T['b'] === $k)
            $s .= preg_replace('/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', (string)($p->query('SHOW CREATE TABLE ' . ix_q($T['t']))->fetch(PDO::FETCH_NUM)[1] ?? ''), 1) . ";\n\n";
        foreach ($B['vistas'] as $v) {
            try {
                $c = (string)($p->query('SHOW CREATE VIEW ' . ix_q($v))->fetch(PDO::FETCH_NUM)[1] ?? '');
                $c = (string)preg_replace('/^CREATE .*? VIEW /s', 'CREATE OR REPLACE VIEW ', $c, 1);
                $s .= $c . ";\n\n";
            } catch (Throwable $e) { $s .= '-- vista ' . $v . ": no se pudo leer su definición\n\n"; }
        }
        file_put_contents($d . '/' . $k . '.sql', $s);
    }
    unset($B);
}
/** Arma xlsx/<base>.xlsx con Índice, Estructura y una hoja por tabla. */
function ix_exp_xlsx(string $id, array &$E, string $k): void {
    $dir = ix_ruta($id); $d = $dir . '/p/xlsx'; if (!is_dir($d)) mkdir($d, 0755, true);
    if (!is_dir($dir . '/x')) mkdir($dir . '/x', 0755, true);
    $hojas = []; $usados = [];
    $nom = function (string $t) use (&$usados): string {
        $b = mb_substr((string)preg_replace('/[\[\]:*?\/\\\\]/', '_', $t), 0, 31); $n = $b; $i = 2;
        while (isset($usados[mb_strtolower($n)])) { $suf = '~' . $i++; $n = mb_substr($b, 0, 31 - strlen($suf)) . $suf; }
        $usados[mb_strtolower($n)] = true; return $n;
    };
    $usados['índice'] = $usados['estructura'] = true;
    $fila = fn(array $v, int $st = 0) => '<row>' . implode('', array_map(fn($x) => ix_celda($x, 'varchar', $st), $v)) . '</row>';
    $ind = $fila(['Tabla', 'Hoja', 'Clase', 'Filas', 'Columnas', 'Clave primaria', 'Archivo de datos', 'Nota'], 1);
    $est = $fila(['Tabla', 'Columna', 'Tipo', 'Admite nulo', 'Clave', 'Valor por defecto', 'Extra', 'Comentario', 'Va en el paquete'], 1);
    foreach ($E['tablas'] as $i => $T) {
        if ($T['b'] !== $k) continue;
        $h = null; $nota = '';
        if ($T['xlsx']) { $h = $nom($T['t']); $hojas[] = [$h, ix_xml_ruta($id, $T)]; if ($T['xcortada']) $nota = 'La hoja trae las primeras ' . IX_XLSX_MAX . ' filas; completa en el .sql.gz'; }
        else $nota = 'Tabla pesada: solo en el .sql.gz';
        $E['tablas'][$i]['hoja'] = $h;
        $ind .= '<row>' . ix_celda($T['t'], 'varchar') . ix_celda($h ?? '', 'varchar') . ix_celda($T['clase'], 'varchar') . ix_celda($T['hechas'], 'int') . ix_celda(count($T['cols']), 'int')
              . ix_celda(implode(', ', $T['pk']), 'varchar') . ix_celda('datos/' . $k . '/' . $T['t'] . '.sql.gz', 'varchar') . ix_celda($nota, 'varchar') . '</row>';
        foreach ($T['cols'] as $c) $est .= $fila([$T['t'], $c['n'], $c['tipo'], $c['nulo'] ? 'sí' : 'no', $c['clave'], $c['defecto'] ?? '', $c['extra'], $c['coment'], $c['sens'] ? 'no (clave o token)' : ($c['gen'] ? 'solo en Excel (columna calculada)' : (!empty($c['hash']) ? 'cifrada (token que es clave)' : 'sí'))]);
    }
    foreach ($E['bases'][$k]['omitidas'] as $o) $ind .= $fila([$o['tabla'], '', 'no exportada', '', '', '', '', $o['motivo']]);
    foreach ($E['bases'][$k]['vistas'] as $v) $ind .= $fila([$v, '', 'vista', '', '', '', 'estructura/' . $k . '.sql', 'Vista: solo su definición']);
    $cab = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $h1 = $cab . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/><sheetData>';
    $h2 = '</sheetData></worksheet>';
    $todas = array_merge([['Índice', null, $ind], ['Estructura', null, $est]], array_map(fn($x) => [$x[0], $x[1], null], $hojas));
    $ct = $cab . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $wb = $cab . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    $rl = $cab . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    foreach ($todas as $i => $x) {
        $n = $i + 1;
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $wb .= '<sheet name="' . ix_xml($x[0]) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $rl .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
    }
    $ne = count($todas) + 1;
    $ct .= '</Types>'; $wb .= '</sheets></workbook>';
    $rl .= '<Relationship Id="rId' . $ne . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    $sty = $cab . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
         . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1565C0"/><bgColor indexed="64"/></patternFill></fill></fills>'
         . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
         . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs></styleSheet>';
    $rels = $cab . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
    $dest = $d . '/' . $k . '.xlsx'; @unlink($dest);
    $zh = fopen($dest, 'wb'); $ents = []; $tmp = $dir . '/x/_tmp.bin';
    $pon = function (string $nombre, array $partes) use ($zh, &$ents, $tmp) { ix_zip_agregar($zh, $ents, $nombre, $tmp, ix_zip_preparar($partes, $tmp, true)); };
    $pon('[Content_Types].xml', [$ct]); $pon('_rels/.rels', [$rels]); $pon('xl/workbook.xml', [$wb]); $pon('xl/_rels/workbook.xml.rels', [$rl]); $pon('xl/styles.xml', [$sty]);
    foreach ($todas as $i => $x) $pon('xl/worksheets/sheet' . ($i + 1) . '.xml', $x[1] === null ? [$h1, $x[2], $h2] : (is_file($x[1]) ? [$h1, ['archivo' => $x[1]], $h2] : [$h1, $h2]));
    ix_zip_cerrar($zh, $ents); fclose($zh); @unlink($tmp);
    ix_borrar_arbol($dir . '/x/' . $k);
}
function ix_manifiesto(array $E): array {
    $bases = [];
    foreach ($E['bases'] as $k => $B) $bases[$k] = ['nombre' => $B['nombre'], 'motor' => $B['motor'], 'estructura' => 'estructura/' . $k . '.sql', 'xlsx' => 'xlsx/' . $k . '.xlsx', 'vistas' => $B['vistas'], 'omitidas' => $B['omitidas'], 'tablas' => []];
    foreach ($E['tablas'] as $T)
        $bases[$T['b']]['tablas'][$T['t']] = ['clase' => $T['clase'], 'filas' => $T['hechas'], 'clave_primaria' => $T['pk'], 'archivo' => 'datos/' . $T['b'] . '/' . $T['t'] . '.sql.gz', 'sha256' => $T['sha256'] ?? null, 'bytes' => $T['bytes'] ?? 0,
            'hoja' => $T['hoja'] ?? null, 'comentario' => $T['coment'],
            'columnas' => array_map(fn($c) => ['nombre' => $c['n'], 'tipo' => $c['tipo'], 'nulo' => $c['nulo'], 'clave' => $c['clave'], 'defecto' => $c['defecto'], 'extra' => $c['extra'],
                'en_sql' => !$c['gen'] && !$c['sens'], 'transformada' => !empty($c['hash']) ? 'sha256' : null,
                'motivo' => $c['sens'] ? 'clave o token: no viaja' : ($c['gen'] ? 'columna calculada' : (!empty($c['hash']) ? 'token que es clave: viaja su SHA-256 recortado' : null))], $T['cols'])];
    return ['formato' => IX_FORMATO, 'generado' => gmdate('Y-m-d\TH:i:s\Z'), 'paquete' => $E['id'], 'etiqueta' => $E['etiqueta'], 'motivo' => $E['motivo'],
        'origen' => ['sistema' => ix_sistema(), 'version' => ix_version(), 'por' => $E['por'], 'nodo' => $E['nodo'] ?? null],
        'opciones' => ['claves' => false, 'historial_crudo' => $E['opciones']['crudo'], 'parcial' => $E['opciones']['solo']],
        'sql' => ['charset' => 'utf8mb4', 'time_zone' => '+00:00', 'sql_mode' => 'NO_AUTO_VALUE_ON_ZERO', 'una_sentencia_por_linea' => true, 'forma' => 'INSERT INTO `tabla` (`col`,…) VALUES (…),(…);',
                  'consistencia' => 'cada tabla se lee por su clave primaria; el paquete no es una foto de un único instante'],
        'totales' => ['tablas' => count($E['tablas']), 'filas' => $E['filas']], 'bases' => $bases];
}
function ix_leeme(array $E): string {
    return "PAQUETE DE INTERCAMBIO · formato " . IX_FORMATO . "\r\nGenerado por " . ix_sistema() . " " . ix_version() . " el " . date('d/m/Y H:i') . " · paquete " . $E['id'] . "\r\n\r\n"
        . "QUÉ TRAE\r\n  manifest.json            índice del paquete: bases, tablas, columnas, filas y SHA-256 de cada archivo\r\n  estructura/<base>.sql    CREATE TABLE y CREATE VIEW de cada base\r\n"
        . "  datos/<base>/<tabla>.sql.gz   los datos de cada tabla (MySQL comprimido)\r\n  xlsx/<base>.xlsx         la misma base en Excel (Índice, Estructura y una hoja por tabla)\r\n\r\n"
        . "NO TRAE claves de ingreso, tokens ni secretos. Las tablas y columnas que quedaron afuera están en manifest.json.\r\n\r\n"
        . "CÓMO SE IMPORTA\r\n  · Desde la pantalla del sistema: Configuración › Intercambio › Importar, y elegir este .zip.\r\n"
        . "  · A mano, en una base MySQL o MariaDB vacía (una base por carpeta de datos/):\r\n      mysql BASE < estructura/<base>.sql      (en MariaDB anterior a 11.4: cambiar antes utf8mb4_0900_ai_ci por utf8mb4_unicode_ci)\r\n      zcat datos/<base>/*.sql.gz | mysql --default-character-set=utf8mb4 BASE\r\n\r\n"
        . "Cada línea que empieza con INSERT INTO es una sentencia completa. Las fechas TIMESTAMP están en UTC (el archivo fija time_zone '+00:00').\r\n";
}
/** Arma el .zip final por pasos (las partes ya comprimidas se guardan sin recomprimir). */
function ix_exp_zip(string $id, array &$E, float $t0, float $seg): void {
    $dir = ix_ruta($id); $p = $dir . '/p';
    if ($E['zip']['lista'] === null) {
        file_put_contents($p . '/manifest.json', json_encode(ix_manifiesto($E), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
        file_put_contents($p . '/LEEME.txt', ix_leeme($E));
        $l = ['manifest.json', 'LEEME.txt'];
        if (is_file($p . '/traduccion.json')) $l[] = 'traduccion.json';
        foreach (array_keys($E['bases']) as $k) { $l[] = 'estructura/' . $k . '.sql'; if (is_file($p . '/xlsx/' . $k . '.xlsx')) $l[] = 'xlsx/' . $k . '.xlsx'; }
        foreach ($E['tablas'] as $T) $l[] = 'datos/' . $T['b'] . '/' . $T['t'] . '.sql.gz';
        $E['zip'] = ['ents' => [], 'i' => 0, 'lista' => $l];
        $E['archivo'] = 'intercambio_' . preg_replace('/[^A-Za-z0-9]+/', '', ix_sistema()) . '_' . substr($id, 4, 15) . (($E['motivo'] ?? '') !== 'exportación' && ($E['sufijo'] ?? '') !== '' ? '_' . $E['sufijo'] : '') . ($E['opciones']['solo'] ? '_parcial' : ($E['opciones']['crudo'] ? '_con-crudo' : '')) . '.zip';
        @unlink($dir . '/' . $E['archivo']);
    }
    $zf = $dir . '/' . $E['archivo']; $zh = fopen($zf, 'cb'); fseek($zh, 0, SEEK_END); $tmp = $dir . '/_zip.tmp';
    try {
        while ($E['zip']['i'] < count($E['zip']['lista'])) {
            $n = $E['zip']['lista'][$E['zip']['i']];
            $defl = !preg_match('/\.(gz|xlsx)$/', $n);
            if ($defl) { $info = ix_zip_preparar([['archivo' => $p . '/' . $n]], $tmp, true); ix_zip_agregar($zh, $E['zip']['ents'], $n, $tmp, $info); }
            else { $f = $p . '/' . $n; ix_zip_agregar($zh, $E['zip']['ents'], $n, $f, [hexdec(hash_file('crc32b', $f)), (int)filesize($f), (int)filesize($f), 0]); }
            $E['zip']['i']++;
            if (microtime(true) - $t0 >= $seg) { fflush($zh); break; }
        }
        if ($E['zip']['i'] >= count($E['zip']['lista'])) {
            ix_zip_cerrar($zh, $E['zip']['ents']); fflush($zh);
            $E['fase'] = 'listo'; $E['zip']['ents'] = [];
        }
    } finally { fclose($zh); @unlink($tmp); }
    if ($E['fase'] === 'listo') {
        clearstatcache(true, $zf); $E['bytes'] = (int)filesize($zf); $E['sha256'] = hash_file('sha256', $zf); $E['terminado'] = date('c');
        $E['resumen'] = array_map(fn($T) => [$T['b'], $T['t'], $T['clase'], $T['hechas']], $E['tablas']);
        ix_borrar_arbol($p); ix_borrar_arbol($dir . '/x');
        foreach ($E['tablas'] as &$T) { $T['cols'] = []; } unset($T);              // el estado queda liviano; el detalle está en el manifiesto
    }
}
/** Paquetes guardados en el servidor (exportaciones y subidas), del más nuevo al más viejo. */
function ix_listar(): array {
    $o = [];
    foreach (scandir(ix_dir(), SCANDIR_SORT_DESCENDING) ?: [] as $x) {
        if (!ix_id_ok($x)) continue;
        try { $E = ix_est_leer($x); } catch (Throwable $e) { continue; }
        if ($E['tipo'] === 'exp') $o[] = ix_exp_resumen($E);
        else $o[] = ['ok' => true, 'id' => $E['id'], 'tipo' => 'imp', 'fase' => $E['fase'], 'creado' => $E['creado'], 'por' => $E['por'], 'archivo' => $E['nombre'] ?? null, 'bytes' => $E['bytes'] ?? 0, 'origen' => $E['origen'] ?? null];
    }
    return $o;
}

// ───────────────────────── IMPORTAR ─────────────────────────
function ix_imp_subir(?string $id, string $bin, string $nombre, string $quien): array {
    if ($id === null) {
        $id = ix_id_nuevo('imp');
        ix_est_guardar($id, ['id' => $id, 'tipo' => 'imp', 'v' => IX_V, 'creado' => date('c'), 'por' => $quien, 'nombre' => mb_substr(basename($nombre), 0, 120), 'fase' => 'subiendo', 'bytes' => 0, 'error' => null]);
    }
    $E = ix_est_leer($id); if ($E['tipo'] !== 'imp' || $E['fase'] !== 'subiendo') throw new IxError('ese paquete ya se terminó de subir');
    $f = ix_ruta($id) . '/entrada.zip';
    if ($E['bytes'] + strlen($bin) > IX_SUBIDA_MAX) throw new IxError('el paquete supera el tamaño admitido');
    if (file_put_contents($f, $bin, FILE_APPEND | LOCK_EX) === false) throw new IxError('no se pudo guardar la parte (¿disco lleno?)');
    $E['bytes'] += strlen($bin); ix_est_guardar($id, $E);
    return ['ok' => true, 'id' => $id, 'bytes' => $E['bytes']];
}
/** Termina la subida: lee el manifiesto y deja armada la lista de archivos a verificar. */
function ix_imp_abrir(string $id): array {
    $E = ix_est_leer($id); if ($E['tipo'] !== 'imp') throw new IxError('ese paquete no es una importación');
    $zip = ix_ruta($id) . '/entrada.zip'; $dir = ix_zip_dir($zip);
    if (!isset($dir['manifest.json'])) throw new IxError('el .zip no tiene manifest.json: no es un paquete de intercambio');
    $M = json_decode(ix_zip_texto($zip, $dir['manifest.json']), true);
    if (!is_array($M) || ($M['formato'] ?? '') !== IX_FORMATO) throw new IxError('formato de paquete no reconocido (se esperaba ' . IX_FORMATO . ')');
    $ver = [];
    foreach ((array)($M['bases'] ?? []) as $k => $B) {
        if (!preg_match('/^[a-z0-9_]{1,20}$/', (string)$k)) throw new IxError('nombre de base inválido en el manifiesto');
        foreach ((array)($B['tablas'] ?? []) as $t => $X) {
            if (!ix_nombre_ok((string)$t)) throw new IxError('nombre de tabla inválido en el manifiesto');
            $a = (string)($X['archivo'] ?? '');
            if ($a !== 'datos/' . $k . '/' . $t . '.sql.gz') throw new IxError('ruta de datos inesperada en el manifiesto');
            $ver[] = ['b' => $k, 't' => $t, 'a' => $a, 'sha' => (string)($X['sha256'] ?? ''), 'ok' => null];
        }
    }
    file_put_contents(ix_ruta($id) . '/manifest.json', json_encode($M, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $E['fase'] = 'verificando'; $E['origen'] = ($M['origen']['sistema'] ?? '?') . ' ' . ($M['origen']['version'] ?? '') . ' · ' . ($M['generado'] ?? ''); $E['ver'] = $ver; $E['i'] = 0; $E['informe'] = null;
    $E['sha256'] = null; ix_est_guardar($id, $E);
    return ['ok' => true, 'id' => $id, 'fase' => $E['fase'], 'archivos' => count($ver)];
}
function ix_imp_manifiesto(string $id): array { $M = json_decode((string)@file_get_contents(ix_ruta($id) . '/manifest.json'), true); if (!is_array($M)) throw new IxError('falta el manifiesto: volvé a subir el paquete'); return $M; }
/** Verifica por pasos el SHA-256 de cada archivo de datos y, al terminar, compara el paquete con las bases de acá. */
function ix_imp_verificar(string $id, float $seg = 8.0): array {
    $E = ix_est_leer($id); if ($E['tipo'] !== 'imp') throw new IxError('ese paquete no es una importación');
    if ($E['fase'] === 'subiendo') throw new IxError('falta terminar de subir el paquete');
    $t0 = microtime(true); $zip = ix_ruta($id) . '/entrada.zip';
    if ($E['fase'] === 'verificando') {
        $dir = ix_zip_dir($zip);
        $una = true;
        while ($E['i'] < count($E['ver']) && ($una || microtime(true) - $t0 < $seg)) {
            $una = false;
            $V = &$E['ver'][$E['i']];
            if (!isset($dir[$V['a']])) $V['ok'] = false;
            else { $h = hash_init('sha256'); try { ix_zip_leer($zip, $dir[$V['a']], function (string $b) use ($h) { hash_update($h, $b); }); $V['ok'] = $V['sha'] !== '' && hash_equals($V['sha'], hash_final($h)); } catch (IxError $e) { $V['ok'] = false; } }
            unset($V); $E['i']++;
        }
        if ($E['i'] >= count($E['ver'])) { $E['informe'] = ix_imp_resumen($id, $E); $E['fase'] = 'verificado'; }
        ix_est_guardar($id, $E);
    }
    return ['ok' => true, 'id' => $id, 'fase' => $E['fase'], 'hechos' => $E['i'], 'archivos' => count($E['ver']), 'origen' => $E['origen'], 'informe' => $E['informe']];
}
