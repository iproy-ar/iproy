<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Reportes 1.7.0 · «Informes»: datos del informe quincenal y del trimestral (equivalen a informes.js del sistema anterior), sobre la copia de consulta
// (rep_orden, rep_org). El servidor entrega los números ya calculados; la pantalla arma el Word con el membrete del nodo y, si el módulo de stock está
// activo, le agrega la solicitud de compra que calcula «Pedir Insumos».
declare(strict_types=1);

namespace Modulos\Reportes;

use Nucleo\Fallo;
use function Nucleo\{filas};

const MESES_TXT = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
const PESO_PRIORIDAD = ['stat' => 3.0, 'asap' => 2.0, 'urgent' => 1.0, 'routine' => 0.5];

/** Períodos que se pueden informar: 6 quincenas cerradas (1–15 y 16–fin de mes), los 3 últimos meses completos y los trimestres calendario cerrados. */
function periodos_informe(?string $hoy = null): array {
    $h = new \DateTimeImmutable($hoy ?? date('Y-m-d')); $q = []; $t = [];
    $x = (int) $h->format('j') > 15 ? $h->modify('first day of this month') : $h->modify('first day of last month')->modify('+15 days');
    for ($i = 0; $i < 6; $i++) {
        $p = (int) $x->format('j') === 1; $fin = $p ? $x->modify('+14 days') : $x->modify('last day of this month');
        $q[] = ['desde' => $x->format('Y-m-d'), 'hasta' => $fin->format('Y-m-d'), 'txt' => ($p ? '1 al 15' : '16 al ' . $fin->format('j')) . ' de ' . MESES_TXT[(int) $x->format('n')] . ' de ' . $x->format('Y')];
        $x = $p ? $x->modify('first day of last month')->modify('+15 days') : $x->modify('first day of this month');
    }
    $m1 = $h->modify('first day of this month');
    $a = $m1->modify('-3 months'); $b = $m1->modify('-1 day');
    $t[] = ['desde' => $a->format('Y-m-d'), 'hasta' => $b->format('Y-m-d'), 'txt' => 'Últimos 3 meses completos (' . MESES_TXT[(int) $a->format('n')] . ' a ' . MESES_TXT[(int) $b->format('n')] . ' de ' . $b->format('Y') . ')'];
    $tr = $m1->modify('-' . (((int) $m1->format('n') - 1) % 3) . ' months');   // primer mes del trimestre calendario en curso
    for ($i = 0; $i < 4; $i++) {
        $tr = $tr->modify('-3 months'); $f = $tr->modify('+3 months')->modify('-1 day');
        $t[] = ['desde' => $tr->format('Y-m-d'), 'hasta' => $f->format('Y-m-d'), 'txt' => (intdiv((int) $tr->format('n') - 1, 3) + 1) . '.º trimestre de ' . $tr->format('Y') . ' (' . MESES_TXT[(int) $tr->format('n')] . ' a ' . MESES_TXT[(int) $f->format('n')] . ')'];
    }
    return ['hoy' => $h->format('Y-m-d'), 'quincenal' => $q, 'trimestral' => $t];
}

/** Recta por mínimos cuadrados de una serie pareja (t = 0, 1, 2…): ordenada, pendiente, R², desvío del residuo y pronóstico del paso siguiente con su intervalo al 95 %. */
function recta(array $y): array {
    $n = count($y); if ($n < 3) return ['n' => $n, 'media' => $n ? round(array_sum($y) / $n, 2) : 0.0, 'b0' => null, 'b1' => null, 'r2' => null, 'sig' => null, 'lo' => null, 'hi' => null];
    $mx = ($n - 1) / 2; $my = array_sum($y) / $n; $sxx = 0.0; $sxy = 0.0; $syy = 0.0;
    foreach ($y as $i => $v) { $sxx += ($i - $mx) ** 2; $sxy += ($i - $mx) * ($v - $my); $syy += ($v - $my) ** 2; }
    $b1 = $sxy / $sxx; $b0 = $my - $b1 * $mx; $sse = max(0.0, $syy - $b1 * $sxy); $s = sqrt($sse / ($n - 2));
    $f = $b0 + $b1 * $n; $e = 2.0 * $s * sqrt(1 + 1 / $n + ($n - $mx) ** 2 / $sxx);   // t ≈ 2 (series de 12 semanas o más)
    return ['n' => $n, 'media' => round($my, 2), 'b0' => round($b0, 3), 'b1' => round($b1, 3), 'r2' => $syy > 0 ? round(1 - $sse / $syy, 3) : 0.0, 's' => round($s, 3),
        'sig' => round(max(0.0, $f), 1), 'lo' => round(max(0.0, $f - $e), 1), 'hi' => round($f + $e, 1), 'var' => $n > 1 ? round($syy / ($n - 1), 3) : 0.0];
}

/**
 * Curva de supervivencia de Kaplan–Meier del tiempo de resolución. $obs: [[días, 1 si se cerró | 0 si sigue abierta]].
 * Devuelve [[t, S(t)]] en cada día con cierres (S baja en escalón) y la mediana (primer t con S ≤ 0,5; null si no se alcanza).
 */
function kaplan_meier(array $obs): array {
    usort($obs, fn($a, $b) => $a[0] <=> $b[0]);
    $n = count($obs); $s = 1.0; $c = []; $i = 0; $med = null; $ev = 0;
    while ($i < $n) {
        $t = $obs[$i][0]; $d = 0; $k = 0;
        while ($i + $k < $n && $obs[$i + $k][0] === $t) { $d += $obs[$i + $k][1]; $k++; }
        if ($d > 0) { $s *= 1 - $d / ($n - $i); $c[] = [$t, round($s, 5)]; $ev += $d; if ($med === null && $s <= 0.5) $med = $t; }
        $i += $k;
    }
    return ['n' => $n, 'cierres' => $ev, 'curva' => $c, 'mediana' => $med];
}
function s_en(array $curva, float $t): float { $s = 1.0; foreach ($curva as [$x, $v]) { if ($x > $t) break; $s = $v; } return $s; }

/**
 * Datos del informe periódico. g: tipo (quincenal | trimestral), desde y hasta (AAAA-MM-DD). El backlog, los riesgos y los pronósticos son al momento del
 * pedido («corte»); la actividad es la del período. Ventanas: 26 semanas completas para la demanda semanal, 365 días para el tiempo de resolución,
 * 6 meses completos para la previsión por clase de sistema y 180 días para las fallas recurrentes.
 */
function informe_periodico(array $g, array $cfg): array {
    $tipo = ($g['tipo'] ?? 'quincenal') === 'trimestral' ? 'trimestral' : 'quincenal';
    $ok = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4));
    $P = periodos_informe();
    $d = $g['desde'] ?? $P[$tipo][0]['desde']; $h = $g['hasta'] ?? $P[$tipo][0]['hasta'];
    if (!$ok($d) || !$ok($h) || $d > $h) throw new Fallo(422, 'Período del informe: desde y hasta con formato AAAA-MM-DD');
    $dias = (int) round((strtotime($h) - strtotime($d)) / 86400) + 1;
    if ($dias > ($tipo === 'trimestral' ? 100 : 31)) throw new Fallo(422, $tipo === 'trimestral' ? 'El informe trimestral abarca hasta 100 días' : 'El informe quincenal abarca hasta 31 días');
    $d0 = "$d 00:00:00"; $d1 = "$h 23:59:59"; $ahora = time(); $hoy = date('Y-m-d');
    $N = nombres_tarea(); $crit = array_values(array_filter(array_map(fn($x) => trim((string) $x), (array) ($cfg['areas_criticas'] ?? AREAS_CRITICAS))));
    $esCrit = function (?string $lugar) use ($crit): bool { $l = mb_strtolower((string) $lugar); if ($l === '') return false; foreach ($crit as $c) if (mb_strpos($l, mb_strtolower($c)) !== false) return true; return false; };
    $ab = "'" . implode("','", ABIERTAS) . "'";
    $desde = min($d0, date('Y-m-d 00:00:00', $ahora - 400 * 86400));
    $O = filas("SELECT o.id, o.numero, o.estado, o.prioridad, o.tipo_mant, o.titulo, o.lugar, o.org_id, o.creada, o.fin, o.tarea, o.motivo, g.nombre org
        FROM rep_orden o LEFT JOIN rep_org g ON g.id = o.org_id WHERE o.creada >= ? OR o.estado IN ($ab) OR o.fin >= ? ORDER BY o.creada LIMIT 60000", [$desde, $desde]);
    $sum = function (array &$m, string $k, int $n = 1): void { $m[$k] = ($m[$k] ?? 0) + $n; };
    $orden = function (array $m, int $max = 12): array { arsort($m); $o = []; foreach ($m as $k => $v) $o[] = [(string) $k, $v]; if (count($o) > $max) { $r = array_slice($o, $max - 1); $o = array_slice($o, 0, $max - 1); $o[] = ['Otros (' . count($r) . ')', array_sum(array_column($r, 1))]; } return $o; };
    $emp = fn($o) => $o['org'] ?? 'Sin empresa asignada'; $srv = fn($o) => ($o['lugar'] ?? '') !== '' ? (string) $o['lugar'] : 'Sin servicio';
    $fam = fn($o) => ($o['tarea'] ?? '') !== '' ? ($N[$o['tarea']] ?? (string) $o['tarea']) : 'Sin clasificar';
    $term = fn($o) => in_array($o['estado'], TERMINADAS, true) && $o['fin'] !== null && $o['fin'] >= $o['creada'];
    $abierta = fn($o) => in_array($o['estado'], ABIERTAS, true);
    $ins = fn($o) => $o['estado'] === 'en-espera' && preg_match('/' . RE_INSUMOS . '/iu', (string) $o['motivo']) === 1;

    // ---- tiempo de resolución (Kaplan–Meier, órdenes de los últimos 365 días) y probabilidad de que cada pendiente siga abierta dentro de 30 días
    $v365 = date('Y-m-d H:i:s', $ahora - 365 * 86400); $obs = [];
    foreach ($O as $o) { if ($o['creada'] < $v365) continue;
        if ($term($o)) $obs[] = [(int) floor((strtotime($o['fin']) - strtotime($o['creada'])) / 86400), 1];
        elseif ($abierta($o)) $obs[] = [(int) floor(($ahora - strtotime($o['creada'])) / 86400), 0]; }
    $km = kaplan_meier($obs); $cur = $km['curva'];
    $km['S'] = []; foreach ([1, 7, 14, 30, 60, 90, 180] as $t) $km['S'][(string) $t] = round(s_en($cur, $t), 3);
    $p30 = function (int $edad) use ($cur): float { $a = s_en($cur, $edad); return $a > 0 ? min(1.0, s_en($cur, $edad + 30) / $a) : 1.0; };

    // ---- actividad del período
    $per = ['nuevas' => 0, 'cerradas' => 0, 'tipo' => [], 'serv' => [], 'emp' => [], 'cerr_emp' => [], 'estado' => [], 'finalizadas_de_nuevas' => 0];
    foreach ($O as $o) {
        if ($o['creada'] >= $d0 && $o['creada'] <= $d1) { $per['nuevas']++; $sum($per['tipo'], CLASES[clase($o['tipo_mant'])]); $sum($per['serv'], $srv($o)); $sum($per['emp'], $emp($o)); $sum($per['estado'], ESTADOS[$o['estado']] ?? $o['estado']);
            if (in_array($o['estado'], TERMINADAS, true)) $per['finalizadas_de_nuevas']++; }
        if ($term($o) && $o['fin'] >= $d0 && $o['fin'] <= $d1) { $per['cerradas']++; $sum($per['cerr_emp'], $emp($o)); }
    }
    foreach (['tipo', 'serv', 'emp', 'cerr_emp', 'estado'] as $k) $per[$k] = $orden($per[$k]);

    // ---- backlog al corte y áreas críticas
    $bl = ['total' => 0, 'bucket' => ['0–14 días' => 0, '15–30 días' => 0, 'Más de 30 días' => 0], 'estado' => [], 'emp' => [], 'serv' => [], 'pri' => []]; $ed = []; $esperado = 0.0;
    $cr = []; $blq = [];
    foreach ($O as $o) { if (!$abierta($o)) continue;
        $e = (int) floor(($ahora - strtotime($o['creada'])) / 86400); $ed[] = $e; $bl['total']++; $p = $p30($e); $esperado += $p;
        $bl['bucket'][$e <= 14 ? '0–14 días' : ($e <= 30 ? '15–30 días' : 'Más de 30 días')]++;
        $sum($bl['estado'], ESTADOS[$o['estado']] ?? $o['estado']); $sum($bl['emp'], $emp($o)); $sum($bl['serv'], $srv($o)); $sum($bl['pri'], PRIORIDADES[$o['prioridad']] ?? 'Sin prioridad');
        $f = ['o' => $o['numero'] ?: $o['id'], 'srv' => $srv($o), 'det' => mb_substr((string) $o['titulo'], 0, 160), 'pri' => PRIORIDADES[$o['prioridad']] ?? '', 'emp' => $emp($o), 'edad' => $e, 'p30' => round($p, 2)];
        if ($esCrit($o['lugar'])) { $f['score'] = round((PESO_PRIORIDAD[$o['prioridad']] ?? 0.5) * max(1, $e) * $p, 1); $cr[] = $f; }
        if ($ins($o)) $blq[] = $f + ['nota' => mb_substr((string) $o['motivo'], 0, 200), 'fam' => $fam($o)];
    }
    sort($ed); $ne = count($ed);
    $bl += ['media' => $ne ? round(array_sum($ed) / $ne, 1) : 0, 'mediana' => $ne ? (float) percentil($ed, 50) : 0, 'max' => $ne ? end($ed) : 0];
    foreach (['estado', 'emp', 'serv', 'pri'] as $k) $bl[$k] = $orden($bl[$k]);
    usort($cr, fn($a, $b) => $b['score'] <=> $a['score']); $cs = [];
    foreach ($cr as $f) { $cs[$f['srv']] ??= ['srv' => $f['srv'], 'n' => 0, 'mas30' => 0, 'esp' => 0.0]; $cs[$f['srv']]['n']++; $cs[$f['srv']]['mas30'] += (int) ($f['edad'] > 30); $cs[$f['srv']]['esp'] += $f['p30']; }
    usort($cs, fn($a, $b) => $b['n'] <=> $a['n']);
    $critico = ['areas' => $crit, 'total' => count($cr), 'mas30' => count(array_filter($cr, fn($f) => $f['edad'] > 30)), 'esperadas' => round(array_sum(array_column($cr, 'p30')), 1),
        'serv' => array_map(fn($x) => [$x['srv'], $x['n'], $x['mas30'], round($x['esp'], 1)], $cs), 'top' => array_slice($cr, 0, 10), 'filas' => array_slice($cr, 0, 300)];
    usort($blq, fn($a, $b) => $b['edad'] <=> $a['edad']);

    // ---- demanda y capacidad por semana (26 semanas completas, lunes a domingo), backlog proyectado a 8 semanas y ley de Little
    $lun = (new \DateTimeImmutable('monday this week'))->modify('-26 weeks'); $w0 = $lun->getTimestamp(); $NW = 26;
    $a = array_fill(0, $NW, 0); $c = array_fill(0, $NW, 0);
    foreach ($O as $o) {
        $k = intdiv(strtotime(substr($o['creada'], 0, 10)) - $w0, 7 * 86400); if (strtotime($o['creada']) >= $w0 && $k >= 0 && $k < $NW) $a[$k]++;
        if ($term($o)) { $k = intdiv(strtotime(substr($o['fin'], 0, 10)) - $w0, 7 * 86400); if (strtotime($o['fin']) >= $w0 && $k >= 0 && $k < $NW) $c[$k]++; }
    }
    $dif = array_map(fn($x, $y) => $x - $y, $a, $c); $dbar = array_sum($dif) / $NW; $sdd = sqrt(array_sum(array_map(fn($v) => ($v - $dbar) ** 2, $dif)) / ($NW - 1));
    $B0 = $bl['total']; $proj = []; for ($i = 1; $i <= 8; $i++) $proj[] = [(int) round(max(0, $B0 + $i * $dbar)), (int) round(max(0, $B0 + $i * $dbar - 1.96 * $sdd * sqrt($i))), (int) round($B0 + $i * $dbar + 1.96 * $sdd * sqrt($i))];
    $ra = recta($a); $rc = recta($c); $lam = array_sum($a) / $NW;
    $sem = ['inicio' => $lun->format('Y-m-d'), 'semanas' => $NW, 'ingresadas' => $a, 'cerradas' => $c, 'recta_ingresadas' => $ra, 'recta_cerradas' => $rc, 'saldo' => round($dbar, 2), 'desvio_saldo' => round($sdd, 2),
        'tasa_cierre' => array_sum($a) ? round(array_sum($c) / array_sum($a), 3) : null, 'dispersion' => $ra['media'] > 0 ? round(($ra['var'] ?? 0) / $ra['media'], 2) : null,
        'backlog' => $B0, 'proyeccion' => $proj, 'fin_proyeccion' => $lun->modify('+' . ($NW + 8) . ' weeks')->modify('-1 day')->format('Y-m-d'),
        'little' => $lam > 0 ? ['L' => $B0, 'lambda' => round($lam, 1), 'W' => (int) round(7 * $B0 / $lam)] : null];

    // ---- previsión por clase de sistema (6 meses completos) y fallas recurrentes (correctivos de 180 días)
    $m0 = new \DateTimeImmutable('first day of this month'); $M6 = []; for ($i = 6; $i >= 1; $i--) $M6[] = $m0->modify("-$i months")->format('Y-m');
    $fs = [];
    foreach ($O as $o) { $m = substr($o['creada'], 0, 7); if (($i = array_search($m, $M6, true)) === false) continue; $k = $fam($o); $fs[$k] ??= array_fill(0, 6, 0); $fs[$k][$i]++; }
    $fo = [];
    foreach ($fs as $k => $y) { $r = recta($y); $tr = $r['r2'] !== null && $r['r2'] >= 0.6 && abs((float) $r['b1']) >= 0.5;
        $f1 = $tr ? max(0.0, $r['b0'] + $r['b1'] * 6) : $r['media']; $f2 = $tr ? max(0.0, $r['b0'] + $r['b1'] * 7) : $r['media'];
        $fo[] = ['fam' => $k, 'serie' => $y, 'media' => $r['media'], 'pendiente' => $tr ? $r['b1'] : null, 'f1' => round($f1, 1), 'lo1' => (int) floor(max(0, $f1 - 1.645 * sqrt($f1))), 'hi1' => (int) ceil($f1 + 1.645 * sqrt($f1)), 'f2' => round($f2, 1)]; }
    usort($fo, fn($x, $y) => $y['media'] <=> $x['media']);
    $v180 = date('Y-m-d H:i:s', $ahora - 180 * 86400); $rec = [];
    foreach ($O as $o) { if ($o['creada'] < $v180 || clase($o['tipo_mant']) !== 'correctivo') continue; $k = $srv($o) . '|' . $fam($o); $rec[$k] = ($rec[$k] ?? 0) + 1; }
    arsort($rec); $ro = [];
    foreach (array_slice($rec, 0, 10, true) as $k => $n) { if ($n < 2) continue; [$s, $f] = explode('|', $k, 2); $l = $n * 30 / 180;
        $ro[] = ['srv' => $s, 'fam' => $f, 'n' => $n, 'lambda' => round($l, 2), 'p1' => round(1 - exp(-$l), 3), 'p3' => round(1 - exp(-$l) * (1 + $l + $l * $l / 2), 3), 'mtbf' => (int) round(180 / $n)]; }

    // ---- mes a mes (informe trimestral)
    $meses = [];
    if ($tipo === 'trimestral') foreach (meses_de($d, $h) as $m) {
        $fin = min((new \DateTimeImmutable("$m-01"))->modify('last day of this month')->format('Y-m-d') . ' 23:59:59', $d1); $ini = max("$m-01 00:00:00", $d0);
        $x = ['mes' => $m, 'nuevas' => 0, 'cerradas' => 0, 'backlog' => 0, 'preventivos' => 0, 'criticas' => 0, 'emp' => [], 'cerr_emp' => []]; $res = [];
        foreach ($O as $o) {
            if ($o['creada'] >= $ini && $o['creada'] <= $fin) { $x['nuevas']++; $sum($x['emp'], $emp($o)); $x['preventivos'] += (int) (clase($o['tipo_mant']) === 'preventivo'); $x['criticas'] += (int) $esCrit($o['lugar']); }
            if ($term($o) && $o['fin'] >= $ini && $o['fin'] <= $fin) { $x['cerradas']++; $sum($x['cerr_emp'], $emp($o)); $res[] = (strtotime($o['fin']) - strtotime($o['creada'])) / 86400; }
            if ($o['creada'] <= $fin && ($abierta($o) || ($term($o) && $o['fin'] > $fin))) $x['backlog']++;
        }
        $x['tasa'] = $x['nuevas'] ? round($x['cerradas'] / $x['nuevas'], 3) : null; $x['mediana_resolucion'] = percentil($res, 50); $x['emp'] = $orden($x['emp'], 8); $x['cerr_emp'] = $orden($x['cerr_emp'], 8);
        $meses[] = $x;
    }
    $prev = 0; $tot = 0; foreach ($O as $o) if ($o['creada'] >= $v180) { $tot++; $prev += (int) (clase($o['tipo_mant']) === 'preventivo'); }
    return ['tipo' => $tipo, 'desde' => $d, 'hasta' => $h, 'corte' => $hoy, 'ordenes' => count($O), 'periodo' => $per, 'backlog' => $bl, 'esperadas_30' => round($esperado, 1), 'criticas' => $critico,
        'semanal' => $sem, 'km' => $km, 'familias' => ['meses' => $M6, 'proximos' => [$m0->format('Y-m'), $m0->modify('+1 month')->format('Y-m')], 'filas' => array_slice($fo, 0, 14)],
        'recurrentes' => ['dias' => 180, 'filas' => $ro, 'preventivos' => $prev, 'total' => $tot], 'meses' => $meses,
        'insumos' => ['en_espera' => count($blq), 'filas' => array_slice($blq, 0, 200)]];
}
