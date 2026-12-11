<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
/**
 * Dash-gráficas 1.0.0 (paridad con «Informes › Dash-gráficas» del sistema anterior, más la colmena).
 *
 *   dg_tablero  tableros de cada persona: lista de gráficos {ind, meses, tipo, tam, titulo, origen[], inicio}; se pueden compartir
 *               en solo lectura con roles (quien los ve los puede copiar).
 *   dg_resumen  resultado de Task/$resumen del Servidor PIM, por origen (local o el ID de un nodo vinculado) y período.
 *
 * Origen de los datos: «local» es el Servidor PIM de este nodo, consultado con el rol de quien mira. Cualquier otro origen es un nodo
 * de la colmena, consultado por RPC con el rol que ese nodo le dio a este (CI alcanza: solo lee agregados, sin textos ni personas).
 * Elegir otro nodo, comparar nodos y la vista «Red de nodos» exigen la capacidad dash_graficas.red, exclusiva del auditor central (AC):
 * el administrador no la tiene por serlo. Cada consulta nueva a otro nodo se asienta en el diario firmado.
 */
declare(strict_types=1);

namespace Modulos\DashGraficas;

use Nucleo\Fallo;
use function Nucleo\{q, fila, filas, valor, asentar, puede, pim, rol_pim, rpc, rpc_estado, vinculo, vigente, nodo};

const MESES_OK = [6, 12, 24];
const MES_TXT = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
const TIPOS = ['barras' => 'Barras', 'lineas' => 'Líneas', 'area' => 'Áreas', 'apiladas' => 'Barras apiladas', 'hbarras' => 'Barras horizontales', 'anillo' => 'Anillo', 'tabla' => 'Tabla'];
/** id → [título, grupo, unidad, tipo por defecto, descripción, mensual (sí) o foto de hoy / último mes (no)] · mismos ids que el sistema anterior */
const CATALOGO = [
    'ord_realizadas' => ['Trabajos realizados', 'Órdenes de mantenimiento', 'órdenes', 'barras', 'Órdenes finalizadas por mes (fecha de fin)', true],
    'ord_flujo'      => ['Ingresadas vs finalizadas', 'Órdenes de mantenimiento', 'órdenes', 'lineas', 'Órdenes que entraron y que se finalizaron cada mes', true],
    'ord_ingresadas' => ['Órdenes ingresadas', 'Órdenes de mantenimiento', 'órdenes', 'barras', 'Pedidos que entraron cada mes', true],
    'ord_backlog'    => ['Backlog al cierre del mes', 'Órdenes de mantenimiento', 'órdenes', 'area', 'Órdenes abiertas el último día de cada mes (sin rechazadas ni anuladas)', true],
    'ord_cierre'     => ['Días para cerrar una orden', 'Órdenes de mantenimiento', 'días', 'lineas', 'Promedio de días entre el pedido y el fin y % cerradas el mismo día, por mes de cierre', true],
    'ord_prevcorr'   => ['Preventivos vs correctivos', 'Órdenes de mantenimiento', 'órdenes', 'lineas', 'Finalizadas por mes según el tipo de mantenimiento: correctivo, preventivo, otro y sin dato', true],
    'ord_pctprev'    => ['% de preventivos', 'Órdenes de mantenimiento', '%', 'lineas', 'Preventivos sobre las finalizadas con tipo de mantenimiento cargado, por mes', true],
    'ord_cert'       => ['Certificación: tareas realizadas', 'Órdenes de mantenimiento', 'órdenes', 'hbarras', 'Clasificación de las realizadas del último mes cerrado (pedidas y terminadas en ese mes), por categoría', false],
    'ord_estado'     => ['Órdenes abiertas por estado', 'Situación de hoy', 'órdenes', 'anillo', 'Órdenes abiertas hoy, por estado de la orden (PIM)', false],
    'ord_prioridad'  => ['Órdenes abiertas por prioridad', 'Situación de hoy', 'órdenes', 'anillo', 'Órdenes abiertas hoy, por prioridad', false],
    'ord_lugar'      => ['Órdenes abiertas por lugar', 'Situación de hoy', 'órdenes', 'hbarras', 'Los 15 lugares con más órdenes abiertas hoy', false],
    'inv_clase'      => ['Inventario activo', 'Inventario', 'activos', 'anillo', 'Instalaciones, equipos médicos y otros activos en servicio', false],
];
const SUGERIDO = [['ind' => 'ord_realizadas', 'meses' => 12, 'tipo' => 'barras', 'tam' => 2], ['ind' => 'ord_cert', 'meses' => 12, 'tipo' => 'hbarras', 'tam' => 1],
                  ['ind' => 'ord_prevcorr', 'meses' => 12, 'tipo' => 'lineas', 'tam' => 2], ['ind' => 'ord_backlog', 'meses' => 12, 'tipo' => 'area', 'tam' => 1]];
const ESTADOS = ['solicitada' => 'Solicitada', 'en-revision' => 'En revisión', 'asignada' => 'Asignada', 'aceptada' => 'Aceptada', 'lista' => 'Lista', 'en-ejecucion' => 'En ejecución', 'en-espera' => 'En espera'];
const PRIORIDADES = ['routine' => 'Normal', 'urgent' => 'Urgente', 'asap' => 'Lo antes posible', 'stat' => 'Inmediata'];
const CLASES = ['sistema' => 'Instalaciones', 'equipo-medico' => 'Equipos médicos', 'activo' => 'Otros activos'];

function es_auditor(?array $u = null): bool { return puede('dash_graficas.red', $u); }
/** Fecha con zona horaria (el navegador puede estar en otra zona que el nodo). */
function iso(?string $t): ?string { return $t ? date('c', strtotime($t)) : null; }
function etq(string $ym): string { return MES_TXT[(int) substr($ym, 5, 2) - 1] . '-' . substr($ym, 2, 2); }

// ------------------------------------------------------------------------------------------------ orígenes
/** Nodos vinculados que el auditor puede consultar (activos y vigentes). */
function nodos_red(): array {
    return array_values(array_map(fn($v) => ['id' => $v['par'], 'nombre' => $v['nombre'] ?: $v['par'], 'via' => $v['via'], 'ultimo_contacto' => iso($v['ultimo_contacto']), 'rol' => $v['rol_pim'] ?? null],
        array_filter(filas("SELECT * FROM nucleo_vinculo WHERE estado = 'activo' ORDER BY nombre"), fn($v) => vigente($v))));
}
function nombre_origen(string $o): string {
    if ($o === 'local') { $n = nodo(); return 'Este nodo' . ($n['id'] ? " ({$n['id']})" : ''); }
    $v = vinculo($o); return ($v['nombre'] ?? '') ?: $o;
}
/** Valida la lista de orígenes de un gráfico: solo el auditor central puede poner otros nodos. */
function origenes(mixed $l, array $u): array {
    $l = array_values(array_unique(array_filter(array_map(fn($x) => strtoupper(trim((string) $x)) === 'LOCAL' ? 'local' : strtoupper(trim((string) $x)), is_array($l) ? $l : explode(',', (string) $l)))));
    if (!$l) $l = ['local'];
    if (count($l) > 8) throw new Fallo(422, 'Hasta 8 orígenes en un gráfico');
    foreach ($l as $o) if ($o !== 'local') {
        if (!es_auditor($u)) throw new Fallo(403, 'Solo el auditor central puede ver datos de otros nodos');
        $v = vinculo($o); if (!$v || !vigente($v)) throw new Fallo(404, "No hay un vínculo activo con el nodo $o");
    }
    return $l;
}

// ------------------------------------------------------------------------------------------------ resumen (Task/$resumen)
/** Parameters de Task/$resumen → arreglo simple. */
function leer_resumen(array $p): array {
    $d = ['meses' => [], 'cert' => [], 'por-estado' => [], 'por-prioridad' => [], 'por-lugar' => [], 'inventario' => [], 'parcial' => null, 'ultimo-cerrado' => null, 'lugares' => 0, 'generado' => null];
    foreach ((array) ($p['parameter'] ?? []) as $x) {
        $n = (string) ($x['name'] ?? '');
        if ($n === 'mes') { $m = []; foreach ((array) $x['part'] as $pp) $m[$pp['name']] = $pp['valueString'] ?? $pp['valueInteger'] ?? $pp['valueDecimal'] ?? null; $d['meses'][] = $m; }
        elseif (isset($x['part'])) { $k = ''; $v = 0; foreach ((array) $x['part'] as $pp) { if ($pp['name'] === 'clave') $k = (string) $pp['valueString']; if ($pp['name'] === 'n') $v = (int) $pp['valueInteger']; } if (array_key_exists($n, $d)) $d[$n][$k] = $v; }
        elseif (array_key_exists($n, $d) && !is_array($d[$n])) $d[$n] = $x['valueString'] ?? $x['valueInteger'] ?? $x['valueDateTime'] ?? null;
    }
    return $d;
}
function guardar_resumen(string $o, int $meses, array $f): void {
    q('INSERT INTO dg_resumen (origen, meses, datos, rpc, error, actualizado, pedido) VALUES (?,?,?,?,?,?,?)
       ON DUPLICATE KEY UPDATE datos = COALESCE(VALUES(datos), datos), rpc = VALUES(rpc), error = VALUES(error), actualizado = COALESCE(VALUES(actualizado), actualizado), pedido = COALESCE(VALUES(pedido), pedido)',
      [$o, $meses, isset($f['datos']) ? json_encode($f['datos'], JSON_UNESCAPED_UNICODE) : null, $f['rpc'] ?? null, $f['error'] ?? null, $f['actualizado'] ?? null, $f['pedido'] ?? null]);
}
/**
 * Resumen de un origen. Devuelve {datos|null, actualizado, pendiente, error}. Lo de otros nodos se guarda $red_min minutos: por el hub
 * la respuesta puede tardar, y mientras tanto se muestra lo último que llegó (con la fecha) y la tarea lo recoge.
 */
function resumen(string $o, int $meses, array $u, array $cfg, int $esperar = 15): array {
    if (!in_array($meses, MESES_OK, true)) $meses = 12;
    $ttl = 60 * max(1, (int) ($o === 'local' ? ($cfg['cache_min'] ?? 10) : ($cfg['red_cache_min'] ?? 30)));
    $c = fila('SELECT * FROM dg_resumen WHERE origen = ? AND meses = ?', [$o, $meses]);
    $fresco = $c && $c['actualizado'] && strtotime((string) $c['actualizado']) > time() - $ttl;
    $sal = fn(?array $c, bool $pend = false, ?string $err = null) => ['datos' => $c && $c['datos'] ? (is_array($c['datos']) ? $c['datos'] : json_decode((string) $c['datos'], true)) : null, 'actualizado' => iso($c['actualizado'] ?? null),
        'pendiente' => $pend, 'error' => $err ?? ($c['error'] ?? null)];
    if ($o === 'local') {
        if ($fresco) return $sal($c);
        $r = pim('GET', 'Task/$resumen?meses=' . $meses . '&parcial=true', null, ['rol' => rol_pim((string) $u['rol']), 'org' => $u['organizacion'] ?? null, 'exigir' => true]);
        $f = ['datos' => leer_resumen($r['cuerpo']), 'actualizado' => date('Y-m-d H:i:s'), 'error' => null];
        if (rol_pim((string) $u['rol']) !== 'EJ') guardar_resumen($o, $meses, $f);      // lo de un ejecutor (solo su empresa) no se guarda para los demás
        return $sal($f);
    }
    if ($fresco) return $sal($c);
    // ¿hay un pedido viajando?
    if ($c && $c['rpc']) {
        $r = rpc_estado((string) $c['rpc']);
        if ($r && $r['estado'] === 'respondido') return $sal(recibir($o, $meses, $r));
        if ($r && !in_array($r['estado'], ['vencido', 'anulado', 'error'], true) && strtotime((string) $c['pedido']) > time() - 600) return $sal($c, true);
    }
    try { $r = rpc($o, 'GET', 'Task/$resumen?meses=' . $meses . '&parcial=true', null, null, $esperar); }
    catch (\Throwable $e) { guardar_resumen($o, $meses, ['error' => mb_substr($e->getMessage(), 0, 300)]); return $sal(fila('SELECT * FROM dg_resumen WHERE origen = ? AND meses = ?', [$o, $meses]), false, $e->getMessage()); }
    asentar('dash_graficas.consulta_red', ['nodo' => $o, 'meses' => $meses, 'via' => $r['via'] ?? null], $o);
    if ($r['estado'] === 'respondido') return $sal(recibir($o, $meses, $r));
    guardar_resumen($o, $meses, ['rpc' => $r['id'], 'pedido' => date('Y-m-d H:i:s'), 'error' => $c['error'] ?? null]);
    return $sal(fila('SELECT * FROM dg_resumen WHERE origen = ? AND meses = ?', [$o, $meses]), true);
}
/** Guarda la respuesta de otro nodo (o el motivo por el que no respondió) y devuelve la fila. */
function recibir(string $o, int $meses, array $r): array {
    if ((int) $r['http'] >= 300) {
        $cu = (array) ($r['respuesta']['cuerpo'] ?? []); $d = $cu['issue'][0]['diagnostics'] ?? ($cu['mensaje'] ?? ($cu['error'] ?? ''));
        $msg = (int) $r['http'] === 403 ? 'Ese nodo no le dio a este un rol que pueda leer órdenes (alcanza CI, «Consulta»)' . ($d ? " ($d)" : '')
            : (in_array((int) $r['http'], [400, 404], true) ? 'Ese nodo tiene una versión de iProy anterior a la 1.8.1 (no ofrece Task/$resumen): hay que actualizarlo' : ($d ?: 'HTTP ' . $r['http']));
        guardar_resumen($o, $meses, ['error' => mb_substr($msg, 0, 300)]);
    } else guardar_resumen($o, $meses, ['datos' => leer_resumen((array) ($r['respuesta']['cuerpo'] ?? [])), 'actualizado' => date('Y-m-d H:i:s'), 'error' => null]);
    return fila('SELECT * FROM dg_resumen WHERE origen = ? AND meses = ?', [$o, $meses]) ?? [];
}

// ------------------------------------------------------------------------------------------------ series
/** Valores de un indicador para un resumen: ['x' => etiquetas, 'series' => [[n, valores]], 'cat' => bool]. */
function valores(string $ind, array $d): array {
    $M = $d['meses']; $nM = count($M); $x = array_map(fn($m, $i) => etq((string) $m['clave']) . ($d['parcial'] && $i === $nM - 1 ? '*' : ''), $M, array_keys($M));
    $col = fn(string $k) => array_map(fn($m) => (float) ($m[$k] ?? 0), $M);
    $cat = fn(array $l, array $nombres = []) => ['x' => array_map(fn($k) => $nombres[$k] ?? $k, array_keys($l)), 'series' => [['Cantidad', array_values($l)]], 'cat' => true];
    return match ($ind) {
        'ord_realizadas' => ['x' => $x, 'series' => [['Realizadas', $col('realizadas')]]],
        'ord_ingresadas' => ['x' => $x, 'series' => [['Ingresadas', $col('ingresadas')]]],
        'ord_flujo'      => ['x' => $x, 'series' => [['Ingresadas', $col('ingresadas')], ['Finalizadas', $col('realizadas')]]],
        'ord_backlog'    => ['x' => $x, 'series' => [['Abiertas al cierre', $col('backlog')]]],
        'ord_cierre'     => ['x' => $x, 'series' => [['Días promedio', $col('cierre-dias')], ['% cerradas el mismo día', $col('cierre-mismo-dia')]]],
        'ord_prevcorr'   => ['x' => $x, 'series' => [['Correctivo', $col('correctivo')], ['Preventivo', $col('preventivo')], ['Otro', $col('otro')], ['Sin dato', $col('sin-dato')]]],
        'ord_pctprev'    => ['x' => $x, 'series' => [['% preventivo', array_map(fn($m) => ($t = (int) $m['preventivo'] + (int) $m['correctivo'] + (int) $m['otro']) ? round((int) $m['preventivo'] * 100 / $t, 1) : 0, $M)]]],
        'ord_cert'       => $cat($d['cert']),
        'ord_estado'     => $cat($d['por-estado'], ESTADOS),
        'ord_prioridad'  => $cat($d['por-prioridad'], PRIORIDADES),
        'ord_lugar'      => $cat($d['por-lugar']),
        'inv_clase'      => $cat($d['inventario'], CLASES),
        default          => throw new Fallo(422, "Indicador desconocido: $ind"),
    };
}
/**
 * Serie de un gráfico. Con un origen, las series del indicador; con varios (auditor), una serie por nodo: la primera del indicador
 * en los mensuales, o la cantidad de cada categoría en los de foto. Devuelve también de qué nodo es cada dato y cuándo se leyó.
 */
function serie(string $ind, int $meses, array $orig, array $u, array $cfg): array {
    $c = CATALOGO[$ind] ?? throw new Fallo(422, "Indicador desconocido: $ind");
    $info = []; $vals = [];
    foreach ($orig as $o) {
        try { $r = resumen($o, $meses, $u, $cfg, count($orig) > 1 ? 8 : 15); } catch (Fallo $e) { $r = ['datos' => null, 'actualizado' => null, 'pendiente' => false, 'error' => $e->getMessage()]; }
        $info[] = ['origen' => $o, 'nombre' => nombre_origen($o), 'actualizado' => $r['actualizado'], 'pendiente' => $r['pendiente'], 'error' => $r['datos'] ? null : $r['error'], 'aviso' => $r['datos'] ? $r['error'] : null];
        if ($r['datos']) $vals[$o] = [valores($ind, $r['datos']), $r['datos']];
    }
    $out = ['id' => $ind, 'titulo' => $c[0], 'unidad' => $c[2], 'tipo' => $c[3], 'desc' => $c[4], 'mensual' => $c[5], 'origenes' => $info, 'x' => [], 'series' => [], 'sub' => ''];
    if (!$vals) return $out;
    [$v0, $d0] = reset($vals);
    if (count($orig) === 1) { $out['x'] = $v0['x']; $out['series'] = array_map(fn($s) => ['n' => $s[0], 'v' => $s[1]], $v0['series']); }
    elseif ($c[5]) { $out['x'] = $v0['x']; foreach ($vals as $o => [$v]) $out['series'][] = ['n' => nombre_origen($o), 'v' => $v['series'][0][1], 'nodo' => $o]; }
    else {
        $todas = []; foreach ($vals as [$v]) foreach ($v['x'] as $k) $todas[$k] = true;
        $out['x'] = array_keys($todas);
        foreach ($vals as $o => [$v]) { $m = array_combine($v['x'], $v['series'][0][1]) ?: []; $out['series'][] = ['n' => nombre_origen($o), 'v' => array_map(fn($k) => (float) ($m[$k] ?? 0), $out['x']), 'nodo' => $o]; }
        if ($out['tipo'] === 'anillo') $out['tipo'] = 'barras';
    }
    if ($c[5]) {
        $M = $d0['meses']; $ult = $d0['parcial'] ? $M[count($M) - 2]['clave'] ?? null : (end($M)['clave'] ?? null);
        $out['sub'] = "Últimos $meses meses" . ($ult ? ' · hasta ' . etq((string) $ult) : '') . ($d0['parcial'] ? ' · * ' . etq((string) end($M)['clave']) . ' en curso, al ' . date('d/m') : '');
    } elseif ($ind === 'ord_cert' && $d0['ultimo-cerrado']) $out['sub'] = 'Mes ' . etq((string) $d0['ultimo-cerrado']);
    else $out['sub'] = 'Hoy';
    return $out;
}
function catalogo(array $u): array {
    $l = []; foreach (CATALOGO as $id => $c) $l[] = ['id' => $id, 'titulo' => $c[0], 'grupo' => $c[1], 'unidad' => $c[2], 'tipo' => $c[3], 'desc' => $c[4], 'mensual' => $c[5]];
    return ['indicadores' => $l, 'tipos' => TIPOS, 'meses' => MESES_OK, 'auditor' => es_auditor($u), 'nodos' => es_auditor($u) ? nodos_red() : [], 'nodo' => nodo(),
            'compartir' => puede('dash_graficas.compartir', $u), 'roles' => array_diff_key(\Nucleo\ROLES, ['AD' => 1])];
}

// ------------------------------------------------------------------------------------------------ tableros
function item_valido(mixed $i, array $u): array {
    if (!is_array($i)) throw new Fallo(422, 'Gráfico inválido');
    $ind = (string) ($i['ind'] ?? ''); if (!isset(CATALOGO[$ind])) throw new Fallo(422, "Indicador desconocido: $ind");
    $tipo = (string) ($i['tipo'] ?? CATALOGO[$ind][3]); if (!isset(TIPOS[$tipo])) $tipo = CATALOGO[$ind][3];
    return ['ind' => $ind, 'meses' => in_array((int) ($i['meses'] ?? 12), MESES_OK, true) ? (int) $i['meses'] : 12, 'tipo' => $tipo, 'tam' => max(1, min(3, (int) ($i['tam'] ?? 1))),
            'titulo' => mb_substr(trim((string) ($i['titulo'] ?? '')), 0, 80), 'origen' => origenes($i['origen'] ?? ['local'], $u), 'inicio' => !empty($i['inicio'])];
}
function tablero_fila(array $t, array $u): array {
    $items = json_decode((string) $t['items'], true) ?: [];
    $propio = $t['usuario'] === $u['usuario'];
    // un tablero compartido con gráficos de otros nodos solo los muestra a quien puede verlos
    if (!$propio && !es_auditor($u)) $items = array_values(array_filter($items, fn($i) => ($i['origen'] ?? ['local']) === ['local']));
    return ['id' => (int) $t['id'], 'nombre' => $t['nombre'], 'propio' => $propio, 'de' => $propio ? null : $t['usuario'], 'roles' => array_values(array_filter(explode(',', (string) $t['roles']))), 'items' => $items, 'modificado' => $t['modificado']];
}
function tableros(array $u): array {
    $mios = filas('SELECT * FROM dg_tablero WHERE usuario = ? ORDER BY orden, id', [$u['usuario']]);
    if (!$mios) { crear($u, ['nombre' => 'Mi tablero', 'items' => SUGERIDO]); $mios = filas('SELECT * FROM dg_tablero WHERE usuario = ? ORDER BY orden, id', [$u['usuario']]); }
    $comp = filas("SELECT * FROM dg_tablero WHERE usuario <> ? AND roles IS NOT NULL AND roles <> '' AND FIND_IN_SET(?, roles) ORDER BY nombre", [$u['usuario'], $u['rol']]);
    return array_map(fn($t) => tablero_fila($t, $u), array_merge($mios, $comp));
}
function propio(int $id, array $u): array {
    $t = fila('SELECT * FROM dg_tablero WHERE id = ?', [$id]) ?? throw new Fallo(404, 'No existe ese tablero');
    if ($t['usuario'] !== $u['usuario']) throw new Fallo(403, 'Ese tablero es de otra persona: copialo para cambiarlo');
    return $t;
}
function crear(array $u, array $d): array {
    if ((int) valor('SELECT COUNT(*) FROM dg_tablero WHERE usuario = ?', [$u['usuario']]) >= 20) throw new Fallo(422, 'Hasta 20 tableros por persona');
    $nom = mb_substr(trim((string) ($d['nombre'] ?? '')), 0, 80) ?: 'Tablero nuevo';
    $items = array_slice(array_map(fn($i) => item_valido($i, $u), (array) ($d['items'] ?? [])), 0, 30);
    q('INSERT INTO dg_tablero (usuario, nombre, orden, items) VALUES (?,?,?,?)', [$u['usuario'], $nom, (int) valor('SELECT COALESCE(MAX(orden), 0) + 1 FROM dg_tablero WHERE usuario = ?', [$u['usuario']]), json_encode($items, JSON_UNESCAPED_UNICODE)]);
    return tablero_fila(fila('SELECT * FROM dg_tablero WHERE id = LAST_INSERT_ID()'), $u);
}
function guardar(int $id, array $d, array $u): array {
    $t = propio($id, $u); $set = []; $a = [];
    if (isset($d['nombre'])) { $set[] = 'nombre = ?'; $a[] = mb_substr(trim((string) $d['nombre']), 0, 80) ?: $t['nombre']; }
    if (isset($d['items'])) { $l = array_map(fn($i) => item_valido($i, $u), (array) $d['items']); if (count($l) > 30) throw new Fallo(422, 'Hasta 30 gráficos por tablero');
        $set[] = 'items = ?'; $a[] = json_encode($l, JSON_UNESCAPED_UNICODE); }
    if (array_key_exists('roles', $d)) {
        if (!puede('dash_graficas.compartir', $u)) throw new Fallo(403, 'Compartir tableros es del gestor de mantenimiento o del administrador');
        $r = array_values(array_intersect(array_map('strval', (array) $d['roles']), array_keys(array_diff_key(\Nucleo\ROLES, ['AD' => 1]))));
        $set[] = 'roles = ?'; $a[] = $r ? implode(',', $r) : null;
    }
    if (!$set) return tablero_fila($t, $u);
    $a[] = $id; q('UPDATE dg_tablero SET ' . implode(', ', $set) . ', modificado = NOW() WHERE id = ?', $a);
    return tablero_fila(fila('SELECT * FROM dg_tablero WHERE id = ?', [$id]), $u);
}
function duplicar(int $id, array $u): array {
    $t = fila('SELECT * FROM dg_tablero WHERE id = ?', [$id]) ?? throw new Fallo(404, 'No existe ese tablero');
    $vis = tablero_fila($t, $u);
    if (!$vis['propio'] && !array_intersect([$u['rol']], $vis['roles'])) throw new Fallo(403, 'No ves ese tablero');
    $items = array_values(array_filter($vis['items'], fn($i) => ($i['origen'] ?? ['local']) === ['local'] || es_auditor($u)));
    return crear($u, ['nombre' => mb_substr('Copia de ' . $t['nombre'], 0, 80), 'items' => $items]);
}
function borrar(int $id, array $u): void {
    propio($id, $u);
    if ((int) valor('SELECT COUNT(*) FROM dg_tablero WHERE usuario = ?', [$u['usuario']]) <= 1) throw new Fallo(422, 'Es tu único tablero: creá otro antes de borrarlo');
    q('DELETE FROM dg_tablero WHERE id = ?', [$id]);
}
/** Gráficos marcados «en el inicio» de los tableros propios (hasta 4). */
function del_inicio(array $u): array {
    $l = [];
    foreach (filas('SELECT items FROM dg_tablero WHERE usuario = ? ORDER BY orden, id', [$u['usuario']]) as $t)
        foreach (json_decode((string) $t['items'], true) ?: [] as $i) if (!empty($i['inicio']) && (($i['origen'] ?? ['local']) === ['local'] || es_auditor($u))) $l[] = $i;
    return array_slice($l, 0, 4);
}

// ------------------------------------------------------------------------------------------------ red de nodos (auditor central)
/** Una fila por nodo (este y cada vinculado) con los indicadores principales de los últimos 12 meses. */
function red(array $u, array $cfg, bool $renovar = false): array {
    if (!es_auditor($u)) throw new Fallo(403, 'Solo el auditor central ve los datos de otros nodos');
    if ($renovar) q("UPDATE dg_resumen SET actualizado = NULL WHERE origen <> 'local' AND meses = 12");
    $l = [];
    foreach (array_merge([['id' => 'local', 'nombre' => nombre_origen('local'), 'via' => null, 'ultimo_contacto' => null, 'rol' => null]], nodos_red()) as $n) {
        try { $r = resumen($n['id'], 12, $u, $cfg, 6); } catch (\Throwable $e) { $r = ['datos' => null, 'actualizado' => null, 'pendiente' => false, 'error' => $e->getMessage()]; }
        $f = $n + ['actualizado' => $r['actualizado'], 'pendiente' => $r['pendiente'], 'error' => $r['datos'] ? null : $r['error'], 'kpi' => null];
        if ($d = $r['datos']) {
            $M = $d['meses']; $cerr = $d['parcial'] ? array_slice($M, 0, -1) : $M; $um = end($cerr) ?: [];
            $s = fn(string $k) => array_sum(array_map(fn($m) => (float) ($m[$k] ?? 0), $cerr));
            $tp = $s('preventivo') + $s('correctivo') + $s('otro');
            $f['kpi'] = ['abiertas' => array_sum($d['por-estado']), 'urgentes' => ($d['por-prioridad']['urgent'] ?? 0) + ($d['por-prioridad']['asap'] ?? 0) + ($d['por-prioridad']['stat'] ?? 0),
                'mes' => isset($um['clave']) ? etq((string) $um['clave']) : '', 'ingresadas_mes' => (int) ($um['ingresadas'] ?? 0), 'realizadas_mes' => (int) ($um['realizadas'] ?? 0),
                'backlog' => (int) ($um['backlog'] ?? 0), 'realizadas_12' => (int) $s('realizadas'), 'pct_prev' => $tp ? round($s('preventivo') * 100 / $tp, 1) : null,
                'dias_cierre' => ($rz = $s('realizadas')) ? round(array_sum(array_map(fn($m) => (float) $m['cierre-dias'] * (int) $m['realizadas'], $cerr)) / $rz, 1) : null,
                'activos' => array_sum($d['inventario']), 'lugares' => (int) $d['lugares']];
        }
        $l[] = $f;
    }
    return $l;
}
/** Tarea: recoge respuestas que llegaron por el hub y renueva los resúmenes de otros nodos que algún tablero usa. */
function tarea_red(array $cfg): array {
    $c = ['renovados' => 0, 'esperando' => 0]; $t0 = time();
    foreach (filas("SELECT * FROM dg_resumen WHERE origen <> 'local' AND rpc IS NOT NULL") as $f) {
        $r = rpc_estado((string) $f['rpc']);
        if ($r && $r['estado'] === 'respondido') { recibir($f['origen'], (int) $f['meses'], $r); $c['renovados']++; }
        elseif ($r && !in_array($r['estado'], ['vencido', 'anulado', 'error'], true)) $c['esperando']++;
        else guardar_resumen($f['origen'], (int) $f['meses'], ['error' => 'El pedido no llegó al otro nodo']);
    }
    // qué orígenes usan los tableros (solo los de auditores siguen siendo válidos)
    $usados = [];
    foreach (filas('SELECT items FROM dg_tablero') as $t) foreach (json_decode((string) $t['items'], true) ?: [] as $i) foreach ((array) ($i['origen'] ?? []) as $o) if ($o !== 'local') $usados["$o|" . (int) ($i['meses'] ?? 12)] = true;
    foreach (array_keys($usados) as $k) {
        if (time() - $t0 > 40) break;
        [$o, $m] = explode('|', $k); $v = vinculo($o); if (!$v || !vigente($v)) continue;
        $f = fila('SELECT * FROM dg_resumen WHERE origen = ? AND meses = ?', [$o, (int) $m]);
        if ($f && ($f['rpc'] || ($f['actualizado'] && strtotime((string) $f['actualizado']) > time() - 60 * (int) ($cfg['red_cache_min'] ?? 30)))) continue;
        try { $r = rpc($o, 'GET', 'Task/$resumen?meses=' . (int) $m . '&parcial=true', null, null, 10);
            asentar('dash_graficas.consulta_red', ['nodo' => $o, 'meses' => (int) $m, 'via' => $r['via'] ?? null, 'tarea' => true], $o, 'sistema');
            if ($r['estado'] === 'respondido') { recibir($o, (int) $m, $r); $c['renovados']++; } else { guardar_resumen($o, (int) $m, ['rpc' => $r['id'], 'pedido' => date('Y-m-d H:i:s')]); $c['esperando']++; } }
        catch (\Throwable $e) { guardar_resumen($o, (int) $m, ['error' => mb_substr($e->getMessage(), 0, 300)]); }
    }
    return $c;
}
