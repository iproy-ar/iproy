<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// 2.1.0 · Las vistas comunes de cada panel, como la barra de los Paneles IoT del sistema anterior: Tendencias, Alarmas, Registros,
// Estadística y Equipo. Todo sale del historial propio del módulo (pan_serie, pan_hora, pan_evento, pan_punto): solo lectura.
declare(strict_types=1);

namespace Modulos\Paneles;

use Nucleo\Fallo;
use function Nucleo\{fila, filas, valor};

const MAX_SENALES = 40;

/** Señales de un panel, todas con la misma forma. En «tarjetas» y «energía» son sus ítems; en los demás, las de sus equipos. */
function senales_panel(array $p, array $cfg): array {
    $tipo = (string) ($p['tipo'] ?? 'tarjetas'); $v = vista_dec($p); $r = [];
    $it = items((int) $p['id'], $cfg, false);
    if ($it && in_array($tipo, ['tarjetas', 'energia'], true)) {
        foreach ($it as $i) $r[] = ['clave' => $i['activo_id'] . '|' . $i['punto'], 'activo_id' => $i['activo_id'], 'punto' => $i['punto'], 'codigo' => (string) ($i['codigo'] ?? ''), 'equipo' => (string) ($i['equipo'] ?? ''),
            'nombre' => (string) $i['titulo'], 'unidad' => $i['unidad'], 'minimo' => $i['minimo'], 'maximo' => $i['maximo'], 'dec' => $i['decimales'], 'valor' => $i['valor'], 'ts' => $i['ts'], 'estado' => $i['estado']];
    } else {
        $etq = (array) ($v['etiquetas'] ?? []); $nom = (array) ($v['nombres'] ?? []); $tar = (array) ($v['tarjeta'] ?? []);
        $pt = puntos_panel($v, $cfg);
        if ($tar) usort($pt, fn($a, $b) => [in_array($a['punto'], $tar, true) ? 0 : 1, $a['codigo'], $a['punto']] <=> [in_array($b['punto'], $tar, true) ? 0 : 1, $b['codigo'], $b['punto']]);
        foreach ($pt as $q) {
            $eq = (string) ($nom[$q['codigo']] ?? ($q['equipo'] ?: $q['codigo']));
            $r[] = ['clave' => $q['activo_id'] . '|' . $q['punto'], 'activo_id' => $q['activo_id'], 'punto' => $q['punto'], 'codigo' => (string) $q['codigo'], 'equipo' => $eq,
                'nombre' => $eq . ' · ' . (string) ($etq[$q['punto']] ?? ($q['etiqueta'] ?: $q['punto'])), 'unidad' => (string) $q['unidad'], 'minimo' => $q['minimo'], 'maximo' => $q['maximo'], 'dec' => 1,
                'valor' => $q['ts'] !== null ? (float) $q['valor'] : null, 'ts' => $q['ts'], 'estado' => $q['estado']];
        }
    }
    return $r;
}
/** Las señales pedidas con p=clave,clave (solo las del panel); sin pedir, las primeras $def. */
function senales_pedidas(array $todas, array $g, int $def, int $max): array {
    $ped = array_values(array_filter(array_map('trim', explode(',', (string) ($g['p'] ?? '')))));
    if (!$ped) return array_slice($todas, 0, $def);
    if (count($ped) > $max) throw new Fallo(422, "Hasta $max señales por vez");
    $idx = []; foreach ($todas as $s) $idx[$s['clave']] = $s;
    $r = []; foreach ($ped as $c) { if (!isset($idx[$c])) throw new Fallo(403, "La señal {$c} no es de este panel"); $r[$c] = $idx[$c]; }
    return array_values($r);
}
function fuera_de(array $s, float $v): int { return $s['maximo'] !== null && $v > $s['maximo'] ? 1 : ($s['minimo'] !== null && $v < $s['minimo'] ? -1 : 0); }

/** Estadística del período por señal, tramos fuera de rango, huecos sin datos y resumen por día. */
function analisis(int $panel, array $g, ?array $u, array $cfg): array {
    $p = panel_visible($panel, $u); $todas = senales_panel($p, $cfg);
    $lista = array_map(fn($s) => ['clave' => $s['clave'], 'nombre' => $s['nombre'], 'unidad' => $s['unidad'], 'dec' => $s['dec'], 'minimo' => $s['minimo'], 'maximo' => $s['maximo']], $todas);
    if (!empty($g['lista'])) return ['panel' => $p['nombre'], 'senales' => count($todas), 'lista' => $lista];
    $sel = senales_pedidas($todas, $g, !empty($g['todas']) ? MAX_SENALES : 12, MAX_SENALES);
    [$d0, $d1] = rango($g, 168); $t0 = strtotime($d0); $t1 = min(strtotime($d1), time());
    $hueco = 60 * max(1, (int) ($cfg['sin_datos_min'] ?? 30)); $paso = null; $stats = []; $exc = []; $huecos = []; $dias = [];
    foreach ($sel as $s) {
        [$paso, $pu] = serie_punto($s['activo_id'], $s['punto'], $d0, $d1, $cfg, 1500);
        $tol = max($hueco, 2 * $paso); $e = estadistica($pu);
        $x = ['clave' => $s['clave'], 'nombre' => $s['nombre'], 'unidad' => $s['unidad'], 'dec' => $s['dec'], 'minimo' => $s['minimo'], 'maximo' => $s['maximo'],
            'min' => $e['min'] ?? null, 'min_ts' => $e['min_ts'] ?? null, 'max' => $e['max'] ?? null, 'max_ts' => $e['max_ts'] ?? null, 'prom' => $e['prom'] ?? null, 'lecturas' => $e['lecturas'] ?? 0,
            'fuera_s' => 0, 'fuera_pct' => 0.0, 'sin_dato_s' => 0, 'con_dato_s' => 0];
        $ant = null; $ab = null; $ex = [];
        $cerrar = function (?array &$ab, int $fin, bool $abierta) use (&$ex, $s) { if ($ab === null) return; $ex[] = ['clave' => $s['clave'], 'nombre' => $s['nombre'], 'unidad' => $s['unidad'], 'dec' => $s['dec'], 'inicio' => date('Y-m-d H:i:s', $ab['t']), 'fin' => date('Y-m-d H:i:s', $fin),
            'dur_s' => max(0, $fin - $ab['t']), 'signo' => $ab['sg'], 'pico' => $ab['pico'], 'limite' => $ab['sg'] > 0 ? $s['maximo'] : $s['minimo'], 'abierta' => $abierta]; $ab = null; };
        foreach ($pu as $q) {
            $t = strtotime($q['ts']);
            $de = $ant === null ? $t0 : $ant + $paso;
            if ($t - $de > $tol) { $x['sin_dato_s'] += $t - $de; $huecos[] = ['clave' => $s['clave'], 'nombre' => $s['nombre'], 'desde' => date('Y-m-d H:i:s', $de), 'hasta' => $q['ts'], 'dur_s' => $t - $de]; $cerrar($ab, $de, false); }
            $x['con_dato_s'] += $paso;
            $sg = fuera_de($s, $q['prom']) ?: ($s['maximo'] !== null && $q['max'] > $s['maximo'] && $paso <= 900 ? 1 : ($s['minimo'] !== null && $q['min'] < $s['minimo'] && $paso <= 900 ? -1 : 0));
            if ($sg) { $x['fuera_s'] += $paso; $pico = $sg > 0 ? $q['max'] : $q['min'];
                if ($ab !== null && $ab['sg'] !== $sg) $cerrar($ab, $t, false);
                if ($ab === null) $ab = ['t' => $t, 'sg' => $sg, 'pico' => $pico]; else $ab['pico'] = $sg > 0 ? max($ab['pico'], $pico) : min($ab['pico'], $pico);
            } else $cerrar($ab, $t, false);
            $d = substr($q['ts'], 0, 10); $c = &$dias[$d][$s['clave']];
            if ($c === null) $c = ['min' => $q['min'], 'max' => $q['max'], 's' => 0.0, 'n' => 0, 'fuera_s' => 0];
            $c['min'] = min($c['min'], $q['min']); $c['max'] = max($c['max'], $q['max']); $c['s'] += $q['prom'] * $q['n']; $c['n'] += $q['n']; if ($sg) $c['fuera_s'] += $paso; unset($c);
            $ant = $t;
        }
        $fin = $ant === null ? $t0 : $ant + $paso;
        if ($t1 - $fin > $tol) { $x['sin_dato_s'] += $t1 - $fin; $huecos[] = ['clave' => $s['clave'], 'nombre' => $s['nombre'], 'desde' => date('Y-m-d H:i:s', $fin), 'hasta' => date('Y-m-d H:i:s', $t1), 'dur_s' => $t1 - $fin, 'abierta' => true]; $cerrar($ab, $fin, false); }
        else $cerrar($ab, min($fin, $t1), true);
        // los tramos del mismo lado separados por uno o dos intervalos se cuentan como uno solo (la señal ronda el límite)
        $un = [];
        foreach ($ex as $e) { $k = count($un) - 1;
            if ($k >= 0 && $un[$k]['signo'] === $e['signo'] && strtotime($e['inicio']) - strtotime($un[$k]['fin']) <= 2 * $paso) { $un[$k]['fin'] = $e['fin']; $un[$k]['dur_s'] = strtotime($e['fin']) - strtotime($un[$k]['inicio']);
                $un[$k]['pico'] = $e['signo'] > 0 ? max($un[$k]['pico'], $e['pico']) : min($un[$k]['pico'], $e['pico']); $un[$k]['abierta'] = $e['abierta']; }
            else $un[] = $e; }
        foreach ($un as $e) $exc[] = $e + ['breve' => $e['dur_s'] <= $paso];
        $x['fuera_pct'] = $x['con_dato_s'] ? round(100 * $x['fuera_s'] / $x['con_dato_s'], 1) : 0.0;
        $stats[] = $x;
    }
    usort($exc, fn($a, $b) => strcmp($b['inicio'], $a['inicio'])); usort($huecos, fn($a, $b) => strcmp($b['desde'], $a['desde'])); ksort($dias);
    $pd = [];
    foreach ($dias as $d => $m) { $f = ['dia' => $d, 'fuera_s' => 0, 'v' => []]; foreach ($m as $k => $c) { $f['v'][$k] = ['min' => $c['min'], 'prom' => round($c['s'] / max(1, $c['n']), 3), 'max' => $c['max'], 'fuera_s' => $c['fuera_s']]; $f['fuera_s'] += $c['fuera_s']; } $pd[] = $f; }
    return ['panel' => $p['nombre'], 'desde' => $d0, 'hasta' => date('Y-m-d H:i:s', $t1), 'paso_s' => $paso, 'hueco_s' => $hueco, 'senales' => count($todas), 'lista' => $lista, 'stats' => $stats,
        'excursiones' => array_slice($exc, 0, 300), 'huecos' => array_slice($huecos, 0, 300), 'por_dia' => array_slice($pd, -400),
        'totales' => ['excursiones' => count($exc), 'huecos' => count($huecos), 'fuera_s' => array_sum(array_column($stats, 'fuera_s')), 'con_fuera' => count(array_filter($stats, fn($x) => $x['fuera_s'] > 0))]];
}

/** Registros guardados: una fila por momento y una columna por señal (hasta 12), de lo más nuevo a lo más viejo, por páginas. */
function registros(int $panel, array $g, ?array $u, array $cfg): array {
    $p = panel_visible($panel, $u); $todas = senales_panel($p, $cfg);
    $sel = senales_pedidas($todas, $g, 8, 12);
    [$d0, $d1] = rango($g, 24);
    $por = max(10, min(500, (int) ($g['por'] ?? 50))); $pag = max(1, min(100000, (int) ($g['pag'] ?? 1))); $fuera = !empty($g['fuera']) && $g['fuera'] !== '0';
    $base = ['panel' => $p['nombre'], 'desde' => $d0, 'hasta' => $d1, 'pag' => $pag, 'por' => $por, 'solo_fuera' => $fuera, 'senales' => count($todas),
        'columnas' => array_map(fn($s) => ['clave' => $s['clave'], 'nombre' => $s['nombre'], 'unidad' => $s['unidad'], 'dec' => $s['dec'], 'minimo' => $s['minimo'], 'maximo' => $s['maximo']], $sel)];
    if (!$sel) return $base + ['paso_s' => paso($cfg), 'total' => 0, 'filas' => []];
    $fino = strtotime($d0) >= time() - detalle_dias($cfg) * 86400; $tb = $fino ? 'pan_serie' : 'pan_hora';
    $w = []; $a = []; $wf = []; $af = [];
    foreach ($sel as $s) {
        $w[] = '(activo_id = ? AND punto = ?)'; array_push($a, $s['activo_id'], $s['punto']);
        if ($s['minimo'] !== null || $s['maximo'] !== null) { $c = []; $b = [$s['activo_id'], $s['punto']];
            if ($s['minimo'] !== null) { $c[] = 'suma / n < ?'; $b[] = $s['minimo']; } if ($s['maximo'] !== null) { $c[] = 'suma / n > ?'; $b[] = $s['maximo']; }
            $wf[] = '(activo_id = ? AND punto = ? AND (' . implode(' OR ', $c) . '))'; array_push($af, ...$b); }
    }
    if ($fuera && !$wf) return $base + ['paso_s' => $fino ? paso($cfg) : 3600, 'total' => 0, 'filas' => []];
    $cw = '(' . implode(' OR ', $fuera ? $wf : $w) . ') AND ts BETWEEN ? AND ?'; $ca = array_merge($fuera ? $af : $a, [$d0, $d1]);
    $total = (int) valor("SELECT COUNT(DISTINCT ts) FROM $tb WHERE $cw", $ca);
    $ts = array_column(filas("SELECT DISTINCT ts FROM $tb WHERE $cw ORDER BY ts DESC LIMIT $por OFFSET " . (($pag - 1) * $por), $ca), 'ts');
    $filas = [];
    if ($ts) {
        $m = []; foreach ($ts as $t) $m[$t] = array_fill(0, count($sel), null);
        $col = []; foreach ($sel as $i => $s) $col[$s['clave']] = $i;
        foreach (filas("SELECT ts, activo_id, punto, suma / n v FROM $tb WHERE (" . implode(' OR ', $w) . ') AND ts BETWEEN ? AND ?', array_merge($a, [min($ts), max($ts)])) as $q) {
            $k = $q['activo_id'] . '|' . $q['punto']; if (isset($m[$q['ts']], $col[$k])) $m[$q['ts']][$col[$k]] = round((float) $q['v'], 4);
        }
        foreach ($m as $t => $v) { $fu = false; foreach ($v as $i => $x) if ($x !== null && fuera_de($sel[$i], $x)) $fu = true; $filas[] = ['ts' => $t, 'v' => $v, 'fuera' => $fu]; }
    }
    return $base + ['paso_s' => $fino ? paso($cfg) : 3600, 'total' => $total, 'filas' => $filas];
}

/** Equipos del panel: último contacto, señales, alarmas activas y eventos de 30 días. Quien configura ve además cada señal con su identificador. */
function equipos_panel(int $panel, ?array $u, array $cfg, bool $config): array {
    $p = panel_visible($panel, $u); $sen = senales_panel($p, $cfg); $lim = 60 * max(1, (int) ($cfg['sin_datos_min'] ?? 30)); $r = [];
    foreach ($sen as $s) {
        $k = $s['codigo'] !== '' ? $s['codigo'] : $s['activo_id'];
        $e = &$r[$k]; if ($e === null) $e = ['codigo' => $s['codigo'], 'equipo' => $s['equipo'] !== '' ? $s['equipo'] : $k, 'senales' => 0, 'ultimo' => null, 'primero' => null, 'cuenta' => ['ok' => 0, 'fuera' => 0, 'alarma' => 0, 'sin-datos' => 0], 'puntos' => [], 'activo_id' => $s['activo_id']];
        $e['senales']++; $e['cuenta'][$s['estado']]++;
        if ($s['ts'] !== null) { if ($e['ultimo'] === null || $s['ts'] > $e['ultimo']) $e['ultimo'] = $s['ts']; if ($e['primero'] === null || $s['ts'] < $e['primero']) $e['primero'] = $s['ts']; }
        $e['puntos'][] = ['punto' => $s['punto'], 'nombre' => $s['nombre'], 'valor' => $s['valor'], 'unidad' => $s['unidad'], 'ts' => $s['ts'], 'estado' => $s['estado'], 'minimo' => $s['minimo'], 'maximo' => $s['maximo']];
        unset($e);
    }
    $l = [];
    foreach ($r as $e) {
        $e['segundos'] = $e['ultimo'] !== null ? max(0, time() - strtotime($e['ultimo'])) : null;
        $e['en_linea'] = $e['segundos'] !== null && $e['segundos'] <= $lim;
        $e['alarmas_activas'] = $e['codigo'] !== '' ? (int) valor("SELECT COUNT(*) FROM pan_evento WHERE activo = ? AND nivel = 'alarma' AND fin IS NULL", [$e['codigo']]) : 0;
        $ev = $e['codigo'] !== '' ? fila("SELECT COUNT(*) n, MAX(ts) ultimo FROM pan_evento WHERE activo = ? AND ts > NOW() - INTERVAL 30 DAY", [$e['codigo']]) : null;
        $e['eventos_30'] = (int) ($ev['n'] ?? 0); $e['ultimo_evento'] = $ev['ultimo'] ?? null;
        $e['lecturas_24h'] = (int) valor('SELECT COALESCE(SUM(n), 0) FROM pan_serie WHERE activo_id = ? AND ts > NOW() - INTERVAL 24 HOUR', [$e['activo_id']]);
        $e['desde'] = valor('SELECT MIN(ts) FROM pan_hora WHERE activo_id = ?', [$e['activo_id']]) ?: valor('SELECT MIN(ts) FROM pan_serie WHERE activo_id = ?', [$e['activo_id']]);
        if (!$config) { unset($e['activo_id']); $e['puntos'] = array_map(fn($q) => ['nombre' => $q['nombre'], 'valor' => $q['valor'], 'unidad' => $q['unidad'], 'ts' => $q['ts'], 'estado' => $q['estado']], $e['puntos']); }
        $l[] = $e;
    }
    return ['panel' => $p['nombre'], 'sin_datos_min' => (int) ($lim / 60), 'paso_s' => paso($cfg), 'detalle_dias' => detalle_dias($cfg), 'equipos' => $l,
        'totales' => ['equipos' => count($l), 'en_linea' => count(array_filter($l, fn($e) => $e['en_linea'])), 'senales' => count($sen)]];
}
