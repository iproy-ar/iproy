<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
/**
 * Módulo intercambio · paquetes «pim-intercambio/1» en el nodo.
 *
 *   traer:    paquete de otro sistema ──▶ verificar (SHA-256) ──▶ traducción (traduccion.json del paquete) ──▶ Servidor PIM y módulos
 *   exportar: bases del nodo (núcleo + módulos, y la del Servidor PIM en solo lectura) ──▶ paquete .zip (MySQL comprimido + planillas)
 *   volver:   lo que cambió en este nodo sobre órdenes traídas ──▶ paquete para el sistema de origen (según su «vuelta»)
 *
 * La traducción no vive en el código: la trae el paquete. Cada paso nombra una tabla del paquete, un destino del nodo y de qué columna
 * sale cada dato. Servicios, empresas, equipos, sistemas, órdenes y plan preventivo se cargan con el módulo «migracion» (mismas
 * equivalencias, simulación y carga repetible por el Servidor PIM); proveedores, insumos y usuarios los carga este módulo.
 * Nada se borra, todo se puede repetir y nunca entran claves: los usuarios traídos nacen con una clave al azar que nadie conoce
 * y con «cambiar la clave al entrar»; el administrador les pone una o cada uno usa «Olvidé mi contraseña».
 */
declare(strict_types=1);

namespace Modulos\Intercambio;

use Nucleo\Fallo;
use function Nucleo\{q, fila, filas, valor, pdo, asentar, producto, nodo, incluir, cfg_modulo, catalogo_agregar, catalogo_existe_valor, guardar_usuario};

require_once __DIR__ . '/formato.php';

const DESTINOS_MIGRACION = ['servicios', 'empresas', 'equipos', 'sistemas', 'ordenes', 'tareas_pmp', 'semanas_pmp', 'planes'];
const DESTINOS_PROPIOS = ['proveedores' => 'stock', 'insumos' => 'stock', 'usuarios' => null];
const PAGINA = 4000;          // filas del origen por pedido en las tablas largas

function preparar(): void { $GLOBALS['ix_sistema'] = (string) producto()['nombre']; $GLOBALS['ix_version'] = (string) producto()['version']; }
/** Envuelve los errores del formato en un Fallo que la pantalla muestra tal cual. */
function seguro(callable $f): mixed {
    preparar();
    try { return $f(); } catch (IxError $e) { throw new Fallo(422, $e->getMessage()); }
}
function norm(string $s): string {
    $s = mb_strtolower(trim($s)); return (string) preg_replace('/\s+/', ' ', strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']));
}

// ---------------------------------------------------------------- conexiones para exportar (sesiones aparte y de solo lectura)
function conexiones(): array {
    $c = \nodo_cfg(); $o = [];
    $nuevo = function (string $base, string $u, string $p) use ($c): \PDO {
        $x = new \PDO('mysql:host=' . $c['db_host'] . ';dbname=' . $base . ';charset=utf8mb4', $u, $p, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 5, \PDO::ATTR_EMULATE_PREPARES => false]);
        $x->exec('SET SESSION TRANSACTION READ ONLY'); return $x; };
    $o['nodo'] = $nuevo('iproy', (string) $c['db_user'], (string) $c['db_pass']);
    $f = \Nucleo\raiz() . '/data/php/pim.php'; $v = is_file($f) ? (require $f) : [];
    if (!empty($v['db_pass'])) { try { $o['pim'] = $nuevo('iproy_pim', (string) $v['db_user'], (string) $v['db_pass']); } catch (\Throwable) { } }
    return $o;
}

// ---------------------------------------------------------------- leer las filas de una tabla del paquete
/** Valores de una sentencia INSERT del formato → filas (listas). El llamador ya comprobó la forma con ix_valores_ok. */
function ix_filas_linea(string $s, int $i): array {
    static $esc = ['0' => "\0", 'n' => "\n", 'r' => "\r", 'Z' => "\x1a"];
    $n = strlen($s); $o = [];
    while ($i < $n && $s[$i] === '(') {
        $i++; $r = [];
        while (true) {
            if ($s[$i] === "'") {
                $i++; $b = '';
                while (true) {
                    $k = strcspn($s, "'\\", $i); $b .= substr($s, $i, $k); $i += $k;
                    if ($s[$i] === '\\') { $ch = $s[$i + 1]; $b .= $esc[$ch] ?? $ch; $i += 2; continue; }
                    $i++; break;
                }
                $r[] = $b;
            } else {
                $k = strcspn($s, ',)', $i); $v = substr($s, $i, $k); $i += $k;
                $r[] = $v === 'NULL' ? null : (str_starts_with($v, '0x') ? (string) hex2bin(substr($v, 2)) : $v);
            }
            if ($s[$i] === ',') { $i++; continue; }
            $i++; break;
        }
        $o[] = $r;
        if ($i < $n && $s[$i] === ',') $i++;
    }
    return $o;
}
/** Recorre una tabla del paquete («base.tabla») fila por fila, como arreglos asociativos. */
function filas_paquete(string $id, string $bt): \Generator {
    $M = ix_imp_manifiesto($id); [$b, $t] = array_pad(explode('.', $bt, 2), 2, '');
    $X = $M['bases'][$b]['tablas'][$t] ?? throw new IxError("el paquete no trae la tabla «{$bt}»");
    $dir = ix_ruta($id) . '/t'; if (!is_dir($dir)) mkdir($dir, 0700, true);
    $gzf = $dir . '/' . $b . '__' . $t . '.sql.gz';
    if (!is_file($gzf)) { $zip = ix_ruta($id) . '/entrada.zip'; $zd = ix_zip_dir($zip); ix_zip_extraer($zip, $zd[$X['archivo']] ?? throw new IxError('falta un archivo del paquete'), $gzf . '.tmp'); rename($gzf . '.tmp', $gzf); }
    $cols = array_values(array_map(fn($c) => (string) $c['nombre'], array_filter((array) $X['columnas'], fn($c) => !empty($c['en_sql']))));
    $pre = 'INSERT INTO ' . ix_q($t) . ' (' . implode(',', array_map(__NAMESPACE__ . '\ix_q', $cols)) . ') VALUES ';
    $gz = gzopen($gzf, 'rb'); if (!$gz) throw new IxError('no se pudo leer el archivo de datos');
    try {
        while (($l = gzgets($gz, 33554432)) !== false) {
            if (!str_starts_with($l, 'INSERT INTO ')) continue;
            $l = rtrim($l, "\r\n");
            if (!str_starts_with($l, $pre) || !ix_valores_ok($l, strlen($pre))) throw new IxError("una sentencia de «{$t}» no tiene la forma del formato");
            foreach (ix_filas_linea($l, strlen($pre)) as $r) yield array_combine($cols, $r);
        }
    } finally { gzclose($gz); }
}

// ---------------------------------------------------------------- traducción (la receta viene en el paquete)
function traduccion(string $id): ?array {
    $f = ix_ruta($id) . '/traduccion.json'; if (!is_file($f)) return null;
    $t = json_decode((string) file_get_contents($f), true);
    return is_array($t) && (int) ($t['version'] ?? 0) === 1 && is_array($t['pasos'] ?? null) ? $t : null;
}
/** Campo de la receta: «columna» | [primera no vacía, …] | {juntar: […], con: ' '}. */
function expr(array $r, mixed $e): string {
    if (is_string($e)) return trim((string) ($r[$e] ?? ''));
    if (is_array($e) && isset($e['juntar'])) return trim(implode((string) ($e['con'] ?? ' '), array_filter(array_map(fn($c) => trim((string) ($r[$c] ?? '')), (array) $e['juntar']), fn($v) => $v !== '')));
    if (is_array($e)) { foreach ($e as $c) { $v = trim((string) ($r[(string) $c] ?? '')); if ($v !== '') return $v; } }
    return '';
}
function paso_valido(array $p, bool $destino = true): void {
    $d = (string) ($p['destino'] ?? '');
    if ($destino && !in_array($d, DESTINOS_MIGRACION, true) && !array_key_exists($d, DESTINOS_PROPIOS)) throw new IxError("la traducción nombra un destino que este nodo no conoce: «{$d}»");
    foreach (array_merge([(string) ($p['tabla'] ?? '')], array_map(fn($u) => (string) ($u['tabla'] ?? ''), (array) ($p['unir'] ?? []))) as $t)
        if (!preg_match('/^[a-z0-9_]{1,20}\.[A-Za-z0-9_$]{1,64}$/', $t)) throw new IxError('la traducción nombra una tabla inválida');
    if (!is_array($p['campos'] ?? null) || !$p['campos']) throw new IxError('un paso de la traducción no dice qué columnas usar');
}
/** Tabla de búsqueda de un «unir»: valor de la clave → fila (solo las columnas que se traen). */
function indice_unir(string $id, array $u): array {
    static $m = [];
    $k = $id . '|' . json_encode($u); if (isset($m[$k])) return $m[$k];
    $cols = []; foreach ((array) $u['traer'] as $e) foreach ((array) (is_array($e) && isset($e['juntar']) ? $e['juntar'] : $e) as $c) $cols[(string) $c] = true;
    $o = [];
    foreach (filas_paquete($id, (string) $u['tabla']) as $r) { $kv = (string) ($r[(string) $u['clave']] ?? ''); if ($kv !== '' && !isset($o[$kv])) $o[$kv] = array_intersect_key($r, $cols); }
    return $m[$k] = $o;
}
/** Filas ya normalizadas de un paso: [columnas, filas, leídas del origen, ¿terminó?]. $desde y $cuantas cuentan filas del origen. */
function filas_paso(string $id, array $p, int $desde = 0, int $cuantas = PHP_INT_MAX): array {
    paso_valido($p);
    $unir = array_map(fn($u) => [$u, indice_unir($id, $u)], (array) ($p['unir'] ?? []));
    $val = []; foreach ((array) ($p['valores'] ?? []) as $campo => $mapa) foreach ((array) $mapa as $k => $v) $val[$campo][norm((string) $k)] = (string) $v;
    $cols = array_keys((array) $p['campos']); foreach ($unir as [$u]) foreach (array_keys((array) $u['traer']) as $c) if (!in_array($c, $cols, true)) $cols[] = $c;
    foreach (array_keys((array) ($p['fijos'] ?? [])) as $c) if (!in_array($c, $cols, true)) $cols[] = $c;
    $o = []; $n = 0; $fin = true;
    foreach (filas_paquete($id, (string) $p['tabla']) as $r) {
        $n++; if ($n <= $desde) continue;
        if ($n > $desde + $cuantas) { $fin = false; $n--; break; }
        foreach ((array) ($p['filtro'] ?? []) as $c => $v) if (!in_array((string) ($r[$c] ?? ''), array_map('strval', (array) $v), true)) continue 2;
        $f = ['_fila' => $n];
        foreach ((array) $p['campos'] as $campo => $e) $f[$campo] = expr($r, $e);
        // 1.1.0: «desde» puede nombrar un campo que trajo un «unir» anterior (cadena: semana › plan › activo)
        foreach ($unir as [$u, $ix]) { $x = $ix[(string) ($r[(string) $u['desde']] ?? $f[(string) $u['desde']] ?? '')] ?? null; foreach ((array) $u['traer'] as $campo => $e) $f[$campo] = $x ? expr($x, $e) : ($f[$campo] ?? ''); }
        foreach ((array) ($p['fijos'] ?? []) as $campo => $v) $f[$campo] = (string) $v;
        foreach ($val as $campo => $mapa) if (isset($f[$campo]) && isset($mapa[norm($f[$campo])])) $f[$campo] = $mapa[norm($f[$campo])];
        $o[] = $f;
    }
    return [$cols, $o, $n, $fin];
}
/** Origen «paquete» del módulo migracion: mismas columnas que campos tiene el destino. */
function origen_migracion(array $o): array {
    return seguro(function () use ($o) {
        $id = (string) ($o['paquete'] ?? ''); $t = traduccion($id) ?? throw new IxError('ese paquete no trae traducción');
        $p = $t['pasos'][(int) ($o['paso'] ?? -1)] ?? throw new IxError('no existe ese paso de la traducción');
        [$cols, $rs] = filas_paso($id, $p, (int) ($o['desde'] ?? 0), (int) ($o['cuantas'] ?? PHP_INT_MAX));
        return [$cols, array_map(fn($f) => array_map(fn($v) => (string) $v, $f), $rs)];
    });
}
/** Estado de un paquete traído: qué trae y qué pasos de traducción ofrece. */
function detalle(string $id): array {
    return seguro(function () use ($id) {
        $E = ix_est_leer($id); if ($E['tipo'] !== 'imp') throw new IxError('ese paquete no es una importación');
        $t = $E['fase'] === 'verificado' ? traduccion($id) : null; $pasos = [];
        foreach ((array) ($t['pasos'] ?? []) as $i => $p) {
            $d = (string) ($p['destino'] ?? ''); $mod = in_array($d, ['tareas_pmp', 'semanas_pmp', 'planes'], true) ? 'preventivos' : (DESTINOS_PROPIOS[$d] ?? null);
            $pasos[] = ['n' => $i, 'destino' => $d, 'titulo' => (string) ($p['titulo'] ?? $d), 'tabla' => (string) ($p['tabla'] ?? ''),
                'conocido' => in_array($d, DESTINOS_MIGRACION, true) || array_key_exists($d, DESTINOS_PROPIOS), 'falta_modulo' => $mod !== null && !\Nucleo\modulo($mod) ? $mod : null,
                'ultimo' => $E['trad'][(string) $i] ?? null];
        }
        return ['id' => $id, 'fase' => $E['fase'], 'nombre' => $E['nombre'] ?? '', 'origen' => $E['origen'] ?? null, 'sistema' => $E['sistema'] ?? null, 'bytes' => $E['bytes'] ?? 0, 'creado' => $E['creado'], 'por' => $E['por'],
                'informe' => $E['informe'] ?? null, 'pasos' => $pasos, 'vuelta' => !empty($t['vuelta'])];
    });
}
function ix_imp_resumen(string $id, array $E): array {
    $M = ix_imp_manifiesto($id); $bien = []; foreach ($E['ver'] as $V) $bien[$V['b'] . '.' . $V['t']] = (bool) $V['ok'];
    $ts = []; $mal = 0; $filas = 0;
    foreach ((array) $M['bases'] as $k => $B) foreach ((array) $B['tablas'] as $t => $X) { $ok = $bien[$k . '.' . $t] ?? false; if (!$ok) $mal++; $filas += (int) ($X['filas'] ?? 0);
        $ts[] = ['b' => $k, 't' => $t, 'clase' => (string) ($X['clase'] ?? 'normal'), 'filas' => (int) ($X['filas'] ?? 0), 'ok' => $ok]; }
    return ['tablas' => $ts, 'filas' => $filas, 'dañadas' => $mal, 'origen' => $M['origen'] ?? null, 'generado' => $M['generado'] ?? null];
}
/** Después de abrir: guarda la traducción del paquete (si la trae) y de qué sistema viene. */
function abrir(string $id): array {
    return seguro(function () use ($id) {
        $r = ix_imp_abrir($id); $zip = ix_ruta($id) . '/entrada.zip'; $zd = ix_zip_dir($zip);
        if (isset($zd['traduccion.json'])) {
            $t = json_decode(ix_zip_texto($zip, $zd['traduccion.json'], 2000000), true);
            if (is_array($t) && (int) ($t['version'] ?? 0) === 1) { foreach ((array) ($t['pasos'] ?? []) as $p) paso_valido((array) $p, false); file_put_contents(ix_ruta($id) . '/traduccion.json', json_encode($t, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
        }
        $E = ix_est_leer($id); $E['sistema'] = mb_substr((string) (ix_imp_manifiesto($id)['origen']['sistema'] ?? ''), 0, 60); ix_est_guardar($id, $E);
        return $r + ['traduccion' => is_file(ix_ruta($id) . '/traduccion.json')];
    });
}

/**
 * Corre (o simula) un paso de la traducción. Las tablas largas van por páginas: devuelve «sigue» con la fila del origen donde continuar.
 * La simulación no escribe nada. La carga se puede repetir: lo que no cambió no se vuelve a escribir.
 */
function traducir(string $id, int $n, bool $simular, int $desde, array $u): array {
    return seguro(function () use ($id, $n, $simular, $desde, $u) {
        @set_time_limit(900);
        $E = ix_est_leer($id); if ($E['tipo'] !== 'imp' || $E['fase'] !== 'verificado') throw new IxError('primero hay que verificar el paquete');
        if (!empty($E['informe']['dañadas'])) throw new IxError('el paquete tiene archivos dañados: no se traduce');
        $t = traduccion($id) ?? throw new IxError('ese paquete no trae traducción'); $p = $t['pasos'][$n] ?? throw new IxError('no existe ese paso');
        paso_valido($p); $d = (string) $p['destino']; $sigue = null;
        if (in_array($d, DESTINOS_MIGRACION, true)) {
            incluir('migracion');
            $campos = array_keys(\Modulos\Migracion\DESTINOS[$d]['campos']);
            // 1.8.1: si un paso anterior del mismo paquete ya cargó este destino (p. ej. Servicios y Ubicaciones), este solo agrega lo que falta: no se pisan entre sí
            $soloNuevos = !empty($p['solo_nuevos']) || (bool) array_filter(array_slice($t['pasos'], 0, $n), fn($q) => ($q['destino'] ?? '') === $d);
            [$b0, $t0] = explode('.', (string) $p['tabla'], 2); $total = (int) (ix_imp_manifiesto($id)['bases'][$b0]['tablas'][$t0]['filas'] ?? 0);
            $leidas = min($desde + PAGINA, $total); $fin = $leidas >= $total;
            $cols = array_keys((array) $p['campos']); foreach ((array) ($p['unir'] ?? []) as $un) foreach (array_keys((array) $un['traer']) as $c) $cols[] = $c; foreach (array_keys((array) ($p['fijos'] ?? [])) as $c) $cols[] = $c;
            $mapa = []; foreach ($campos as $c) if (in_array($c, $cols, true)) $mapa[$c] = $c;
            $res = \Modulos\Migracion\cargar(['tipo' => 'paquete', 'paquete' => $id, 'paso' => $n, 'desde' => $desde, 'cuantas' => PAGINA, 'nombre' => ($E['sistema'] ?? '') . ' · ' . ($p['titulo'] ?? $d)],
                $d, $mapa, $simular, !empty($p['crear_faltantes']), $u, cfg_modulo('migracion'), ['agrupar' => true, 'habilitar' => false, 'solo_nuevos' => $soloNuevos]);
            if (!$fin) $sigue = $leidas;
            if ($d === 'ordenes' && !$simular && ($ks = clave_sistema((string) ($E['sistema'] ?? ''))) !== '') {
                $ns = []; foreach (filas_paso($id, $p, $desde, PAGINA)[1] as $f) if (($f['numero'] ?? '') !== '') $ns[] = substr((string) $f['numero'], 0, 30);
                foreach (array_chunk($ns, 500) as $ch) q('INSERT IGNORE INTO intercambio_orden (sistema, numero, cargado) VALUES ' . implode(',', array_fill(0, count($ch), '(?, ?, NOW())')), array_merge(...array_map(fn($x) => [$ks, $x], $ch)));
            }
            $r = ['cuenta' => $res['cuenta'], 'errores' => array_slice((array) $res['errores'], 0, 20), 'sin_equivalencia' => $res['sin_equivalencia'] ?? [], 'filas' => (int) $res['filas'], 'previos' => $res['previos'] ?? []];
        } else {
            [, $rs, $leidas, $fin] = filas_paso($id, $p, $desde, PAGINA); if (!$fin) $sigue = $leidas;
            $r = match ($d) { 'proveedores' => cargar_proveedores($rs, $simular), 'insumos' => cargar_insumos($rs, $simular, (string) ($E['sistema'] ?? 'otro sistema')), 'usuarios' => cargar_usuarios($rs, $simular) };
            $r += ['errores' => [], 'sin_equivalencia' => [], 'filas' => count($rs), 'previos' => []];
        }
        // acumulado del paso (varias páginas) para mostrar el total
        $E = ix_est_leer($id); $k = (string) $n; $ac = $desde > 0 && isset($E['trad'][$k]) && !empty($E['trad'][$k]['parcial']) && (bool) $E['trad'][$k]['simulada'] === $simular ? $E['trad'][$k] : ['cuenta' => [], 'filas' => 0];
        foreach ((array) $r['cuenta'] as $c => $v) if (is_numeric($v)) $ac['cuenta'][$c] = ($ac['cuenta'][$c] ?? 0) + $v;
        $E['trad'][$k] = ['cuenta' => $ac['cuenta'], 'filas' => $ac['filas'] + $r['filas'], 'simulada' => $simular, 'cuando' => date('c'), 'por' => (string) ($u['usuario'] ?? ''), 'parcial' => $sigue !== null];
        ix_est_guardar($id, $E);
        if (!$simular && $sigue === null) asentar('intercambio.traduccion', ['paquete' => $id, 'destino' => $d, 'cuenta' => $E['trad'][$k]['cuenta']], $id);
        return $r + ['paso' => $n, 'destino' => $d, 'simulada' => $simular, 'sigue' => $sigue, 'total' => $E['trad'][$k]];
    });
}

/**
 * Tomar el control: lo traído de otro sistema queda de solo lectura (ese sistema sigue siendo el dueño). Cuando este nodo pasa a ser
 * el lugar de trabajo, las órdenes traídas se adoptan: se pueden atender y cerrar acá, y una carga posterior ya no las pisa.
 * Una tanda por pedido; la pantalla repite hasta que no queden.
 */
function tomar_control(string $cuales, bool $simular): array {
    incluir('migracion');
    $r = \Modulos\Migracion\pim_admin(['accion' => 'adoptar', 'cuales' => $cuales, 'simular' => $simular], 300);
    if (!$simular && (int) $r['adoptadas'] > 0 && (int) $r['quedan'] === 0) asentar('intercambio.control', ['cuales' => $cuales]);
    return ['cuales' => $cuales, 'simulada' => $simular, 'adoptadas' => (int) $r['adoptadas'], 'quedan' => (int) $r['quedan']];
}

// ---------------------------------------------------------------- destinos propios: proveedores, insumos y usuarios
function cargar_proveedores(array $rs, bool $simular): array {
    incluir('stock'); $c = ['nuevo' => 0, 'cambio' => 0, 'igual' => 0, 'error' => 0];
    foreach ($rs as $f) {
        $nom = mb_substr(trim((string) ($f['nombre'] ?? '')), 0, 160); if ($nom === '') { $c['error']++; continue; }
        $d = ['especialidad' => mb_substr((string) ($f['especialidad'] ?? ''), 0, 60) ?: null, 'contacto' => mb_substr((string) ($f['contacto'] ?? ''), 0, 120) ?: null, 'email' => mb_substr((string) ($f['email'] ?? ''), 0, 160) ?: null,
              'telefono' => mb_substr((string) ($f['telefono'] ?? ''), 0, 60) ?: null, 'direccion' => mb_substr((string) ($f['direccion'] ?? ''), 0, 200) ?: null,
              'activo' => (int) !in_array(norm((string) ($f['activo'] ?? '1')), ['0', 'no', 'false', 'inactivo', 'baja'], true)];
        $ya = fila('SELECT * FROM stock_proveedor WHERE nombre = ?', [$nom]);
        if (!$ya) { $c['nuevo']++; if (!$simular) q('INSERT INTO stock_proveedor (nombre, especialidad, contacto, email, telefono, direccion, activo) VALUES (?,?,?,?,?,?,?)', [$nom, ...array_values($d)]); continue; }
        $dif = array_filter($d, fn($v, $k) => (string) ($ya[$k] ?? '') !== (string) ($v ?? ''), ARRAY_FILTER_USE_BOTH);
        if (!$dif) { $c['igual']++; continue; }
        $c['cambio']++; if (!$simular) q('UPDATE stock_proveedor SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($dif))) . ' WHERE id = ?', [...array_values($dif), $ya['id']]);
    }
    return ['cuenta' => $c];
}
/** Código del valor de una lista por su texto; lo da de alta si falta (en la simulación solo lo cuenta). */
function valor_lista(string $cat, string $texto, ?string $padre, ?string $sigla, bool $simular, array &$nuevos): ?string {
    static $m = [];
    $texto = mb_substr(trim((string) preg_replace('/\s+/', ' ', $texto)), 0, 160); if (mb_strlen($texto) < 2) return null;
    $k = $cat . '|' . ($padre ?? '') . '|' . mb_strtolower($texto); if (isset($m[$k])) return $m[$k];
    $c = valor('SELECT codigo FROM nucleo_catalogo_valor WHERE catalogo = ? AND (LOWER(texto) = LOWER(?) OR codigo = ?) AND (padre_codigo <=> ?) LIMIT 1', [$cat, $texto, $texto, $padre]);
    if ($c !== null) return $m[$k] = (string) $c;
    $nuevos[$cat] = ($nuevos[$cat] ?? 0) + 1;
    if ($simular) return $m[$k] = '~' . $texto;
    $d = ['texto' => $texto] + ($padre !== null ? ['padre' => $padre] : []);
    if ($sigla !== null && preg_match('/^[A-Z0-9]{2,6}$/', $sigla) && !valor('SELECT 1 FROM nucleo_catalogo_valor WHERE catalogo = ? AND sigla = ? AND (padre_codigo <=> ?)', [$cat, $sigla, $padre])) $d['sigla'] = $sigla;
    return $m[$k] = (string) catalogo_agregar($cat, $d, true)['codigo'];
}
/**
 * Insumos del pañol: conserva el código del origen, crea las categorías, subcategorías y marcas que falten y lleva la existencia
 * al valor del origen con un comprobante de ajuste (así el libro de movimientos cierra). Repetir la carga solo ajusta la diferencia.
 */
function cargar_insumos(array $rs, bool $simular, string $sistema): array {
    incluir('stock'); $c = ['nuevo' => 0, 'cambio' => 0, 'igual' => 0, 'error' => 0]; $nuevos = []; $err = []; $sube = []; $baja = [];
    $num = fn($v) => is_numeric($v = str_replace(',', '.', trim((string) $v))) ? round((float) $v, 3) : null;
    foreach ($rs as $f) {
        try {
            $cod = mb_substr(trim((string) ($f['codigo'] ?? '')), 0, 40); if ($cod === '') throw new IxError('falta el código');
            $sg = preg_match('/^\d+-([A-Za-z0-9]{2,6})-([A-Za-z0-9]{2,6})$/', $cod, $mm) ? [strtoupper($mm[1]), strtoupper($mm[2])] : [null, null];
            $cat = valor_lista('stock_categoria', (string) ($f['categoria'] ?? '') ?: 'Sin categoría', null, $sg[0], $simular, $nuevos) ?? throw new IxError('categoría inválida');
            $sub = valor_lista('stock_subcategoria', (string) ($f['subcategoria'] ?? '') ?: 'General', $cat, $sg[1], $simular, $nuevos) ?? throw new IxError('subcategoría inválida');
            $marca = trim((string) ($f['marca'] ?? '')) !== '' ? valor_lista('fabricante', (string) $f['marca'], null, null, $simular, $nuevos) : null;
            $un = trim((string) ($f['unidad'] ?? '')); if ($un === '' || !catalogo_existe_valor('unidad', $un)) $un = 'u';
            $d = ['categoria' => $cat, 'subcategoria' => $sub, 'descripcion' => mb_substr(trim((string) ($f['descripcion'] ?? '')) ?: $cod, 0, 200), 'marca' => $marca, 'unidad' => $un,
                  'minimo' => max(0.0, $num($f['minimo'] ?? '') ?? 0.0), 'precio' => ($pp = $num($f['precio'] ?? '')) !== null && $pp > 0 ? round($pp, 2) : null];
            $ex = max(0.0, $num($f['existencia'] ?? '') ?? 0.0);
            $ya = fila('SELECT * FROM stock_insumo WHERE codigo = ?', [$cod]);
            if (!$ya) {
                $c['nuevo']++;
                if (!$simular) { q('INSERT INTO stock_insumo (codigo, categoria, subcategoria, descripcion, marca, unidad, minimo, precio) VALUES (?,?,?,?,?,?,?,?)', [$cod, ...array_values($d)]); $ya = ['id' => (int) pdo()->lastInsertId(), 'existencia' => 0]; }
                else $ya = ['id' => 0, 'existencia' => 0];
            } else {
                $dif = array_filter(array_diff_key($d, ['categoria' => 1, 'subcategoria' => 1]), fn($v, $k) => ($v === null ? '' : (is_float($v) ? number_format($v, 3, '.', '') : (string) $v)) !== ($ya[$k] === null ? '' : (is_float($v) ? number_format((float) $ya[$k], 3, '.', '') : (string) $ya[$k])), ARRAY_FILTER_USE_BOTH);
                $delta0 = round($ex - (float) $ya['existencia'], 3);
                if (!$dif && abs($delta0) < 0.0005) { $c['igual']++; continue; }
                $c['cambio']++;
                if ($dif && !$simular) q('UPDATE stock_insumo SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($dif))) . ' WHERE id = ?', [...array_values($dif), $ya['id']]);
            }
            $delta = round($ex - (float) $ya['existencia'], 3);
            if ($delta > 0) $sube[] = ['insumo' => (int) $ya['id'], 'cantidad' => $delta, 'precio' => $d['precio']]; elseif ($delta < 0) $baja[] = ['insumo' => (int) $ya['id'], 'cantidad' => -$delta];
        } catch (IxError | Fallo $e) { $c['error']++; if (count($err) < 20) $err[] = ['fila' => (int) ($f['_fila'] ?? 0), 'motivo' => $e->getMessage()]; }
    }
    $comp = 0;
    if (!$simular) {
        $obs = mb_substr('Existencia traída de ' . $sistema . ' (paquete de intercambio)', 0, 400);
        foreach (array_chunk($sube, 100) as $l) { \Modulos\Stock\mover(['tipo' => 'ingreso', 'origen' => 'AJUSTE', 'observacion' => $obs, 'lineas' => $l]); $comp++; }
        $mot = valor("SELECT codigo FROM nucleo_catalogo_valor WHERE catalogo = 'stock_motivo_egreso' AND activo = 1 AND codigo IN ('AJUSTE','BAJA','OTRO') ORDER BY FIELD(codigo,'AJUSTE','BAJA','OTRO') LIMIT 1");
        if ($baja && $mot !== null) foreach (array_chunk($baja, 100) as $l) { \Modulos\Stock\mover(['tipo' => 'egreso', 'motivo' => (string) $mot, 'observacion' => $obs, 'lineas' => $l]); $comp++; }
    }
    return ['cuenta' => $c, 'errores' => $err, 'listas_nuevas' => $nuevos, 'ajustes' => ['suben' => count($sube), 'bajan' => count($baja), 'comprobantes' => $comp]];
}
/** Usuarios sin clave: los que no existen (por correo) se crean con una clave al azar y «cambiar la clave al entrar». Los que existen no se tocan. */
function cargar_usuarios(array $rs, bool $simular): array {
    $c = ['nuevo' => 0, 'cambio' => 0, 'igual' => 0, 'error' => 0]; $err = []; $creados = [];
    foreach ($rs as $f) {
        $email = mb_strtolower(trim((string) ($f['email'] ?? ''))); $rol = strtoupper(trim((string) ($f['rol'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $c['error']++; if (count($err) < 20) $err[] = ['fila' => (int) ($f['_fila'] ?? 0), 'motivo' => 'correo inválido']; continue; }
        if (!isset(\Nucleo\ROLES[$rol])) { $c['error']++; if (count($err) < 20) $err[] = ['fila' => (int) ($f['_fila'] ?? 0), 'motivo' => 'su perfil no tiene un rol equivalente en este nodo']; continue; }
        if (fila('SELECT 1 FROM nucleo_usuario WHERE email = ?', [$email])) { $c['igual']++; continue; }
        $base = substr((string) preg_replace('/[^a-z0-9._-]+/', '.', strstr($email, '@', true)), 0, 50); $base = trim($base, '.-_'); if (strlen($base) < 3) $base = 'usuario.' . $base;
        $us = $base; $i = 2; while (fila('SELECT 1 FROM nucleo_usuario WHERE usuario = ?', [$us]) || isset($creados[$us])) $us = $base . $i++;
        $c['nuevo']++; $creados[$us] = ['usuario' => $us, 'nombre' => mb_substr(trim((string) ($f['nombre'] ?? '')) ?: $us, 0, 120), 'rol' => $rol];
        if ($simular) continue;
        try {
            $org = strtoupper(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', \Nucleo\sin_tildes((string) ($f['organizacion'] ?? ''))), '-'));
            guardar_usuario(['usuario' => $us, 'nombre' => $creados[$us]['nombre'], 'rol' => $rol, 'email' => $email, 'clave' => \Nucleo\b64u(random_bytes(24)) . 'a1A', 'cambiar_clave' => 1]
                + ($rol === 'EJ' && strlen($org) >= 2 ? ['organizacion' => substr($org, 0, 40)] : []), true);
        } catch (\Throwable $e) { $c['nuevo']--; $c['error']++; unset($creados[$us]); if (count($err) < 20) $err[] = ['fila' => (int) ($f['_fila'] ?? 0), 'motivo' => mb_substr($e->getMessage(), 0, 160)]; }
    }
    return ['cuenta' => $c, 'errores' => $err, 'usuarios' => array_values($creados)];
}

// ---------------------------------------------------------------- exportar el nodo y el paquete de vuelta
function exportar(array $d, array $u): array {
    return seguro(function () use ($d, $u) {
        $id = ix_exp_iniciar(conexiones(), ['crudo' => !empty($d['crudo']), 'etiqueta' => (string) ($d['etiqueta'] ?? '')], (string) ($u['usuario'] ?? ''));
        $E = ix_est_leer($id); $E['nodo'] = nodo()['id']; ix_est_guardar($id, $E);
        asentar('intercambio.exportacion', ['crudo' => !empty($d['crudo'])], $id);
        return ['id' => $id];
    });
}
function paso(string $id): array { return seguro(fn() => ix_exp_paso($id, conexiones(), 6.0)); }
/** Sistemas de los que se trajo un paquete con «vuelta» (lo que aceptan de regreso). */
function clave_sistema(string $s): string { return substr(strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '', $s)), 0, 40); }
function origenes(): array {
    $o = [];
    foreach (glob(ix_dir() . '/origen_*.json') ?: [] as $f) { $j = json_decode((string) file_get_contents($f), true); if (is_array($j) && !empty($j['vuelta'])) $o[] = ['clave' => substr(basename($f, '.json'), 7), 'sistema' => (string) $j['sistema'], 'guardado' => (string) ($j['guardado'] ?? ''), 'que' => array_keys((array) $j['vuelta'])]; }
    return $o;
}
function recordar_origen(string $id): void {
    $t = traduccion($id); $E = ix_est_leer($id); $s = (string) ($E['sistema'] ?? '');
    if (!$t || empty($t['vuelta']) || $s === '') return;
    $k = clave_sistema($s); if ($k === '') return;
    file_put_contents(ix_dir() . '/origen_' . $k . '.json', json_encode(['sistema' => $s, 'guardado' => date('c'), 'paquete' => $id, 'vuelta' => $t['vuelta']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
/**
 * Paquete de vuelta: las órdenes traídas de ese sistema que ALGUIEN cambió en este nodo (no la propia carga), con las columnas y
 * los valores que ese sistema dijo aceptar. El otro sistema lo importa en modo «actualizar»; las órdenes nacidas acá no van
 * (no tienen número en el otro sistema).
 */
function exportar_vuelta(string $clave, array $u): array {
    return seguro(function () use ($clave, $u) {
        if (!preg_match('/^[a-z0-9]{1,40}$/', $clave)) throw new IxError('sistema inválido');
        $O = json_decode((string) @file_get_contents(ix_dir() . '/origen_' . $clave . '.json'), true); $V = $O['vuelta']['ordenes'] ?? null;
        if (!is_array($V)) throw new IxError('ese sistema no dijo qué acepta de vuelta');
        if (!preg_match('/^([a-z0-9_]{1,20})\.([A-Za-z0-9_$]{1,64})$/', (string) ($V['tabla'] ?? ''), $m)) throw new IxError('la vuelta nombra una tabla inválida');
        [$base, $tabla] = [$m[1], $m[2]]; $P = conexiones()['pim'] ?? throw new IxError('no se pudo leer la base del Servidor PIM');
        $logico = ['numero' => 'CAST(o.legado_id AS CHAR)', 'estado' => 'o.estado_negocio', 'inicio' => 'o.inicio', 'fin' => 'o.fin', 'tipo_mantenimiento' => 'o.tipo_mantenimiento', 'prioridad' => 'o.prioridad',
                   'empresa' => 'g.codigo', 'motivo' => 'o.motivo_estado', 'categoria' => 'o.categoria_texto', 'detalle' => 'o.descripcion'];
        $cols = []; foreach (array_merge((array) $V['clave'], (array) $V['campos']) as $col => $lg) { if (!ix_nombre_ok((string) $col) || !isset($logico[(string) $lg])) throw new IxError('la vuelta nombra un dato que este nodo no tiene'); $cols[(string) $col] = (string) $lg; }
        $claves = array_keys((array) $V['clave']); if (!$claves) throw new IxError('la vuelta no dice cuál es la clave');
        $val = []; foreach ((array) ($V['valores'] ?? []) as $col => $mapa) foreach ((array) $mapa as $k => $v) $val[$col][(string) $k] = (string) $v;
        $sel = []; foreach ($cols as $col => $lg) $sel[] = $logico[$lg] . ' AS ' . ix_q($col);
        $rs = $P->query('SELECT ' . implode(', ', $sel) . " FROM pim_orden o LEFT JOIN pim_organizacion g ON g.id = o.responsable_id WHERE o.legado_id IS NOT NULL
            AND EXISTS (SELECT 1 FROM pim_version v WHERE v.recurso = 'Task' AND v.id = o.id AND v.cliente NOT IN ('migrador', 'importador-iproy')) ORDER BY o.legado_id")->fetchAll(\PDO::FETCH_ASSOC);
        $suyas = array_flip(array_map('strval', array_column(filas('SELECT numero FROM intercambio_orden WHERE sistema = ?', [$clave]), 'numero')));
        $rs = array_values(array_filter($rs, fn($r) => isset($suyas[(string) $r[$claves[0]]])));
        $id = ix_id_nuevo('exp'); $dir = ix_ruta($id); mkdir($dir . '/p/datos/' . $base, 0700, true);
        $gzf = $dir . '/p/datos/' . $base . '/' . $tabla . '.sql.gz'; $gz = gzopen($gzf, 'wb6');
        gzwrite($gz, '-- ' . IX_FORMATO . ' · ' . ix_sistema() . ' ' . ix_version() . ' · ' . gmdate('Y-m-d\TH:i:s\Z') . "\n-- TABLA " . $base . '.' . $tabla . " (vuelta: solo lo que cambió en este nodo)\nSET NAMES utf8mb4;\nSET time_zone = '+00:00';\n");
        $pre = 'INSERT INTO ' . ix_q($tabla) . ' (' . implode(',', array_map(__NAMESPACE__ . '\ix_q', array_keys($cols))) . ') VALUES '; $n = 0; $sin = 0; $buf = [];
        foreach ($rs as $r) {
            foreach ($val as $col => $mapa) if (array_key_exists($col, $r) && $r[$col] !== null) { if (!isset($mapa[(string) $r[$col]])) { if (in_array($col, ['estado'], true) || $cols[$col] === 'estado') { $sin++; continue 2; } $r[$col] = null; } else $r[$col] = $mapa[(string) $r[$col]]; }
            foreach ($cols as $col => $lg) if (in_array($lg, ['inicio', 'fin'], true) && $r[$col] !== null) $r[$col] = substr((string) $r[$col], 0, 19);
            $buf[] = '(' . implode(',', array_map(fn($col) => ix_lit($r[$col], in_array($col, $claves, true) && ctype_digit((string) $r[$col]) ? 'int' : 'varchar'), array_keys($cols))) . ')'; $n++;
            if (count($buf) >= 200) { gzwrite($gz, $pre . implode(',', $buf) . ";\n"); $buf = []; }
        }
        if ($buf) gzwrite($gz, $pre . implode(',', $buf) . ";\n");
        gzclose($gz);
        $E = ['id' => $id, 'tipo' => 'exp', 'v' => IX_V, 'motivo' => 'vuelta', 'creado' => date('c'), 'por' => (string) ($u['usuario'] ?? ''), 'etiqueta' => 'Vuelta para ' . $O['sistema'], 'nodo' => nodo()['id'], 'sufijo' => 'vuelta',
            'opciones' => ['claves' => false, 'crudo' => false, 'solo' => false], 'fase' => 'zip', 'i' => 0, 'filas' => $n, 'error' => null, 'archivo' => null, 'bytes' => 0,
            'bases' => [$base => ['nombre' => $base, 'motor' => (string) $P->query('SELECT VERSION()')->fetchColumn(), 'vistas' => [], 'omitidas' => []]],
            'tablas' => [['b' => $base, 't' => $tabla, 'clase' => 'normal', 'pk' => $claves, 'coment' => 'Vuelta: órdenes cambiadas en ' . ix_sistema(), 'est' => $n, 'hechas' => $n, 'cur' => null, 'off' => 0, 'ini' => true, 'fin' => true, 'xlsx' => false, 'xcortada' => false,
                'sha256' => hash_file('sha256', $gzf), 'bytes' => (int) filesize($gzf),
                'cols' => array_map(fn($col) => ['n' => $col, 'tipo' => in_array($col, $claves, true) ? 'int unsigned' : 'varchar(255)', 'dt' => 'varchar', 'nulo' => !in_array($col, $claves, true), 'clave' => in_array($col, $claves, true) ? 'PRI' : '', 'defecto' => null, 'extra' => '', 'coment' => '', 'gen' => false, 'sens' => false, 'hash' => 0], array_keys($cols))]],
            'zip' => ['ents' => [], 'i' => 0, 'lista' => null]];
        mkdir($dir . '/p/estructura', 0700, true); file_put_contents($dir . '/p/estructura/' . $base . '.sql', '-- ' . IX_FORMATO . " · paquete de vuelta: no trae estructura (las tablas ya existen en el sistema de destino)\n");
        ix_est_guardar($id, $E);
        do { $r = ix_exp_paso($id, [], 20.0); } while ($r['fase'] !== 'listo');
        asentar('intercambio.vuelta', ['sistema' => $O['sistema'], 'ordenes' => $n, 'sin_equivalencia' => $sin], $id);
        return ['id' => $id, 'ordenes' => $n, 'sin_equivalencia' => $sin, 'archivo' => $r['archivo'], 'bytes' => $r['bytes']];
    });
}
/** Entrega el .zip de un paquete exportado (la ruta ya comprobó el permiso). */
function descargar(string $id): never {
    preparar();
    try { $E = ix_est_leer($id); } catch (IxError $e) { throw new Fallo(404, $e->getMessage()); }
    $f = ix_ruta($id) . '/' . basename((string) ($E['archivo'] ?? ''));
    if ($E['tipo'] !== 'exp' || $E['fase'] !== 'listo' || !is_file($f)) throw new Fallo(404, 'El paquete no está listo');
    asentar('intercambio.descarga', [], $id);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/zip'); header('Content-Length: ' . filesize($f)); header('Content-Disposition: attachment; filename="' . basename($f) . '"'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
    readfile($f); exit;
}
function quitar(string $id): array {
    return seguro(function () use ($id) { ix_est_leer($id); ix_borrar_arbol(ix_ruta($id)); asentar('intercambio.quitado', [], $id); return ['quitado' => $id]; });
}
function subir(array $c, array $u): array {
    return seguro(function () use ($c, $u) {
        $bin = base64_decode((string) ($c['b64'] ?? ''), true); if ($bin === false || $bin === '') throw new IxError('la parte llegó vacía o dañada');
        $id = (string) ($c['id'] ?? '');
        return ix_imp_subir($id === '' ? null : $id, $bin, (string) ($c['nombre'] ?? 'paquete.zip'), (string) ($u['usuario'] ?? ''));
    });
}
function verificar(string $id): array {
    return seguro(function () use ($id) { $r = ix_imp_verificar($id, 6.0); if ($r['fase'] === 'verificado') recordar_origen($id); return $r; });
}
function estado(): array {
    return seguro(fn() => ['paquetes' => ix_listar(), 'origenes' => origenes(), 'formato' => IX_FORMATO,
        'bases' => array_map(fn($B) => ['nombre' => $B['nombre'], 'tablas' => count($B['tablas']), 'filas' => array_sum(array_column($B['tablas'], 'filas')), 'bytes' => array_sum(array_column($B['tablas'], 'bytes')),
            'fuera' => count(array_filter($B['tablas'], fn($t) => $t['clase'] !== 'normal'))], ix_inventario(conexiones()))]);
}
