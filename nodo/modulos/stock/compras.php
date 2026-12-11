<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Stock 1.5.0 · «Previsión de compras» (equivale a compras_prev.js y lib_compras.php del sistema anterior): qué comprar el mes que viene y en el
// trimestre, con estadística probabilística e inferencial, y cómo repartirlo entre el corto plazo (caja chica), las compras planificadas y lo que
// excede el presupuesto.
//   1. Serie de consumo mensual en MESES COMPLETOS (del primer mes entero con movimientos al último mes cerrado; hasta 60).
//   2. Clase de demanda (Syntetos-Boylan con ADI y CV²): suave, errática, intermitente, irregular.
//   3. Media pronosticada: Croston-SBA (intermitente o irregular) o suavizado exponencial simple (α = 0,2).
//   4. Distribución de la demanda: binomial negativa por momentos (si hay sobredispersión) o Poisson; cuantiles y P(faltante) exactos (CDF),
//      y Monte Carlo con semilla fija para el gasto total del mes y del trimestre.
//   5. Inferencia: IC 95 % de la media mensual (t de Student), tendencia de Mann-Kendall (α = 0,05) y calibración con origen rodante.
//   6. Plan: necesidad = cuantil(nivel) + mínimo − disponible al empezar el mes (existencia + lo que está en pedido − consumo de lo que queda del
//      mes); prioridad por probabilidad de faltante (× 2 si un pedido pendiente de ese insumo está atado a una orden de trabajo), atenuada por el
//      tamaño de la compra; reparto voraz: primero corto plazo, después planificadas, y lo que no entra queda como excedente. El saldo de
//      planificadas pasa al mes siguiente dentro del trimestre; si sobra, se propone refuerzo (cobertura del trimestre al 95 % o 99 %) y anticipo
//      (consumo de 3 meses más, solo en insumos de consumo regular).
//   7. Precios: precio del insumo (o el último de ingreso) × (1 + inflación mensual)^mes.
// Solo lee el stock. Los topes, la inflación y el nivel por defecto son de cada institución: se guardan en la configuración del módulo.
declare(strict_types=1);

namespace Modulos\Stock;

use Nucleo\Fallo;
use function Nucleo\{filas, cfg_modulo, asentar};

const CP_ALFA = 0.2;
const CP_SIMS = 1000;
const CP_SEMILLA = 20261130;
const CP_NIVELES = [0.5, 0.7, 0.8, 0.85, 0.9, 0.95, 0.99];
const CP_T95 = [1 => 12.706, 4.303, 3.182, 2.776, 2.571, 2.447, 2.365, 2.306, 2.262, 2.228, 2.201, 2.179, 2.160, 2.145, 2.131,
    2.120, 2.110, 2.101, 2.093, 2.086, 2.080, 2.074, 2.069, 2.064, 2.060, 2.056, 2.052, 2.048, 2.045, 2.042];

// ───────────────────────── estadística ─────────────────────────
function cp_media(array $v): float { return $v ? array_sum($v) / count($v) : 0.0; }
function cp_var(array $v): float {
    $n = count($v); if ($n < 2) return 0.0;
    $m = cp_media($v); $s = 0.0; foreach ($v as $x) $s += ($x - $m) ** 2; return $s / ($n - 1);
}
function cp_clase(array $v): array {
    $n = count($v); $pos = array_values(array_filter($v, fn($x) => $x > 0)); $k = count($pos);
    $adi = $k ? $n / $k : INF; $cv2 = 0.0;
    if ($k >= 2) { $mp = cp_media($pos); $cv2 = $mp > 0 ? cp_var($pos) / ($mp * $mp) : 0.0; }
    $c = $k === 0 ? 'sin_consumo' : ($adi < 1.32 ? ($cv2 < 0.49 ? 'suave' : 'erratica') : ($cv2 < 0.49 ? 'intermitente' : 'irregular'));
    return ['clase' => $c, 'adi' => is_finite($adi) ? round($adi, 3) : null, 'cv2' => round($cv2, 3), 'con_consumo' => $k];
}
/** Media pronosticada: Croston-SBA para intermitente o irregular; si no, suavizado exponencial simple. */
function cp_pronostico(array $v, ?string $clase = null): float {
    $n = count($v); if (!$n) return 0.0;
    $clase ??= cp_clase($v)['clase'];
    if ($clase === 'sin_consumo') return 0.0;
    $a = CP_ALFA;
    if ($clase === 'intermitente' || $clase === 'irregular') {
        $i0 = 0; while ($v[$i0] <= 0) $i0++;
        $pos = array_values(array_filter($v, fn($x) => $x > 0));
        $z = cp_media($pos); $p = $n / count($pos); $q = 0;   // inicio con los promedios de la muestra: con poca historia el inicio clásico sobreestima
        for ($i = $i0 + 1; $i < $n; $i++) { $q++; if ($v[$i] > 0) { $z = $a * $v[$i] + (1 - $a) * $z; $p = $a * $q + (1 - $a) * $p; $q = 0; } }
        return max(0.0, (1 - $a / 2) * $z / $p);
    }
    $k = min(3, $n); $niv = cp_media(array_slice($v, 0, $k));
    for ($i = $k; $i < $n; $i++) $niv = $a * $v[$i] + (1 - $a) * $niv;
    return max(0.0, $niv);
}
function cp_ic95(array $v): array {
    $n = count($v); if (!$n) return [0.0, 0.0];
    $m = cp_media($v); if ($n === 1) return [max(0.0, $m), max(0.0, $m)];
    $t = ($n - 1) <= 30 ? CP_T95[$n - 1] : 1.96; $e = $t * sqrt(cp_var($v)) / sqrt($n);
    return [max(0.0, $m - $e), max(0.0, $m + $e)];
}
function cp_mann_kendall(array $v): array {
    $n = count($v); if ($n < 4) return ['tendencia' => 'pocos datos', 'p' => null, 's' => null];
    $s = 0; for ($i = 0; $i < $n - 1; $i++) for ($j = $i + 1; $j < $n; $j++) $s += ($v[$j] <=> $v[$i]);
    $var = $n * ($n - 1) * (2 * $n + 5) / 18.0;
    $z = $s > 0 ? ($s - 1) / sqrt($var) : ($s < 0 ? ($s + 1) / sqrt($var) : 0.0);
    $p = cp_erfc(abs($z) / M_SQRT2);
    return ['tendencia' => $p < 0.05 ? ($s > 0 ? 'sube' : 'baja') : 'sin tendencia', 'p' => round($p, 4), 's' => $s];
}
/** erfc (Numerical Recipes, error < 1,2e-7). */
function cp_erfc(float $x): float {
    $z = abs($x); $t = 1 / (1 + 0.5 * $z);
    $r = $t * exp(-$z * $z - 1.26551223 + $t * (1.00002368 + $t * (0.37409196 + $t * (0.09678418 + $t * (-0.18628806 + $t * (0.27886807
        + $t * (-1.13520398 + $t * (1.48851587 + $t * (-0.82215223 + $t * 0.17087277)))))))));
    return $x >= 0 ? $r : 2 - $r;
}
/** Distribución de la demanda de $meses meses: ['cero'] | ['pois', λ] | ['nb', r, p] (binomial negativa por momentos). */
function cp_dist(float $m, float $s2, int $meses): array {
    if ($m <= 0) return ['cero'];
    if ($s2 <= $m * 1.05) return ['pois', $m * $meses];
    $r = $m * $m / ($s2 - $m); return ['nb', $r * $meses, $r / ($r + $m)];
}
/** CDF exacta en 0..kmax. */
function cp_cdf(array $D, int $kmax): array {
    if ($D[0] === 'cero') return array_fill(0, $kmax + 1, 1.0);
    $o = []; $acc = 0.0;
    if ($D[0] === 'pois') {
        $lam = $D[1]; $pk = exp(-$lam);
        if ($pk == 0.0) { for ($k = 0; $k <= $kmax; $k++) $o[] = 0.5 * cp_erfc(-($k + 0.5 - $lam) / sqrt(2 * $lam)); return $o; }
        for ($k = 0; $k <= $kmax; $k++) { $acc += $pk; $o[] = min(1.0, $acc); $pk *= $lam / ($k + 1); }
        return $o;
    }
    [, $r, $p] = $D; $pk = $p ** $r;
    if ($pk == 0.0) { $mu = $r * (1 - $p) / $p; $va = $mu / $p; for ($k = 0; $k <= $kmax; $k++) $o[] = 0.5 * cp_erfc(-($k + 0.5 - $mu) / sqrt(2 * $va)); return $o; }
    for ($k = 0; $k <= $kmax; $k++) { $acc += $pk; $o[] = min(1.0, $acc); $pk *= ($k + $r) / ($k + 1) * (1 - $p); }
    return $o;
}
function cp_cuantil(array $D, float $q): int {
    if ($D[0] === 'cero') return 0;
    for ($k = 64; ; $k *= 4) {
        $c = cp_cdf($D, $k);
        foreach ($c as $i => $x) if ($x >= $q - 1e-12) return $i;
        if ($k >= 200000) return $k;
    }
}
function cp_prob_mayor(array $D, float $x): float {
    if ($D[0] === 'cero') return 0.0;
    $k = (int) floor($x); if ($k < 0) return 1.0;
    $c = cp_cdf($D, $k); return max(0.0, 1.0 - $c[$k]);
}
// ── muestreo (Monte Carlo del gasto total) ──
function cp_unif(): float { return (mt_rand() + 0.5) / (mt_getrandmax() + 1.0); }
function cp_normal(): float { return sqrt(-2 * log(cp_unif())) * cos(2 * M_PI * cp_unif()); }
function cp_gamma(float $k): float {   // Marsaglia-Tsang, escala 1
    if ($k < 1) return cp_gamma($k + 1) * cp_unif() ** (1 / $k);
    $d = $k - 1 / 3; $c = 1 / sqrt(9 * $d);
    while (true) { do { $x = cp_normal(); $v = 1 + $c * $x; } while ($v <= 0); $v = $v ** 3; $u = cp_unif();
        if ($u < 1 - 0.0331 * $x ** 4 || log($u) < 0.5 * $x * $x + $d * (1 - $v + log($v))) return $d * $v; }
}
function cp_poisson(float $lam): float {
    if ($lam <= 0) return 0.0;
    if ($lam >= 30) return max(0.0, round($lam + sqrt($lam) * cp_normal()));
    $L = exp(-$lam); $k = 0; $p = 1.0; while (true) { $p *= cp_unif(); if ($p <= $L) return (float) $k; $k++; }
}
function cp_muestra(array $D): float {
    if ($D[0] === 'cero') return 0.0;
    if ($D[0] === 'pois') return cp_poisson($D[1]);
    return cp_poisson(cp_gamma($D[1]) * (1 - $D[2]) / $D[2]);
}
function cp_pct(array $x, float $q): float {
    sort($x); $n = count($x); if (!$n) return 0.0; if ($n === 1) return (float) $x[0];
    $h = ($n - 1) * $q; $b = (int) floor($h); $a = min($b + 1, $n - 1); return $x[$b] + ($h - $b) * ($x[$a] - $x[$b]);
}
function cp_mes(string $ym, int $d): string { return (new \DateTimeImmutable($ym . '-01'))->modify(($d >= 0 ? '+' : '') . $d . ' month')->format('Y-m'); }

// ───────────────────────── datos ─────────────────────────
/** Parámetros: los de la consulta, o los guardados en la configuración del módulo, o los de fábrica. */
function cp_parametros(array $q = []): array {
    $c = cfg_modulo('stock');
    $p = ['nivel' => (float) ($c['compras_nivel'] ?? 0.8), 'tope' => (float) ($c['compras_tope'] ?? 3000000), 'plan' => (float) ($c['compras_plan'] ?? 4500000), 'inflacion' => (float) ($c['compras_inflacion'] ?? 0.022)];
    $num = fn($k) => isset($q[$k]) && $q[$k] !== '' && is_numeric($q[$k]) ? (float) $q[$k] : null;
    if (($v = $num('nivel')) !== null && in_array(round($v, 2), CP_NIVELES, true)) $p['nivel'] = round($v, 2);
    if (($v = $num('tope')) !== null && $v >= 0 && $v <= 1e11) $p['tope'] = $v;
    if (($v = $num('plan')) !== null && $v >= 0 && $v <= 1e11) $p['plan'] = $v;
    if (($v = $num('inflacion')) !== null && $v >= -0.05 && $v <= 0.3) $p['inflacion'] = $v;
    if (!in_array(round($p['nivel'], 2), CP_NIVELES, true)) $p['nivel'] = 0.8;
    return $p;
}
function cp_guardar_parametros(array $d): array {
    $p = cp_parametros($d); $c = cfg_modulo('stock');
    foreach (['nivel', 'tope', 'plan', 'inflacion'] as $k) { if (isset($d[$k]) && is_numeric($d[$k]) && abs($p[$k] - (float) $d[$k]) > 1e-9) throw new Fallo(422, 'Valor fuera de rango: ' . $k); $c['compras_' . $k] = $p[$k]; }
    cfg_modulo('stock', $c); asentar('stock.compras.parametros', $p);
    return $p;
}
/** Lee insumos y movimientos. $hoy permite fijar la fecha en las pruebas. */
function cp_datos(?\DateTimeImmutable $hoy = null): array {
    $hoy ??= new \DateTimeImmutable('today');
    $items = []; $porId = [];
    foreach (filas('SELECT id, codigo, categoria, subcategoria, descripcion, unidad, existencia, minimo, precio FROM stock_insumo WHERE activo = 1 ORDER BY codigo') as $r) {
        $c = (string) $r['codigo']; $porId[(int) $r['id']] = $c;
        $items[$c] = ['codigo' => $c, 'cat' => (string) $r['categoria'], 'sub' => (string) $r['subcategoria'], 'desc' => (string) $r['descripcion'], 'pres' => (string) $r['unidad'],
            'stock' => max(0.0, (float) $r['existencia']), 'minimo' => (float) $r['minimo'] > 0 ? (float) $r['minimo'] : null, 'precio' => $r['precio'] !== null && (float) $r['precio'] > 0 ? (float) $r['precio'] : null, 'pedido' => 0.0, 'critico' => false, 'frenadas' => 0];
    }
    $egr = []; $ing = []; $precios = []; $ult = []; $fmin = null; $fmax = null;
    $ph = implode(',', array_fill(0, count(MOTIVOS_CONSUMO), '?'));
    foreach (filas("SELECT tipo, insumo_id, cantidad, precio, fecha FROM stock_movimiento WHERE (tipo = 'ingreso' OR (tipo = 'egreso' AND motivo IN ($ph))) ORDER BY fecha, id", MOTIVOS_CONSUMO) as $r) {
        $c = $porId[(int) $r['insumo_id']] ?? null; if ($c === null) continue;
        $f = substr((string) $r['fecha'], 0, 10); $m = substr($f, 0, 7); $q = (float) $r['cantidad'];
        if ($fmin === null || $f < $fmin) $fmin = $f; if ($fmax === null || $f > $fmax) $fmax = $f;
        if ($r['tipo'] === 'egreso') $egr[$c][$m] = ($egr[$c][$m] ?? 0) + $q;
        else { $ing[$c][$m] = ($ing[$c][$m] ?? 0) + $q; if ($r['precio'] !== null && (float) $r['precio'] > 0) { $precios[$c][] = [$m, (float) $r['precio']]; $ult[$c] = (float) $r['precio']; } }
    }
    $hasta = $hoy->modify('first day of this month')->modify('-1 month')->format('Y-m');
    $desde = $fmin === null ? $hasta : (substr($fmin, 8, 2) === '01' ? substr($fmin, 0, 7) : cp_mes(substr($fmin, 0, 7), 1));
    if ($desde < cp_mes($hasta, -59)) $desde = cp_mes($hasta, -59);
    $meses = []; for ($m = $desde; $m <= $hasta && count($meses) < 60; $m = cp_mes($m, 1)) $meses[] = $m;
    // lo que está en pedido (llega) y los insumos que alguna orden de trabajo espera (pedido pendiente atado a una orden)
    $ordenes = [];
    foreach (filas("SELECT l.insumo_id, GREATEST(l.cantidad - l.recibido, 0) q, p.orden FROM stock_pedido_linea l JOIN stock_pedido p ON p.id = l.pedido_id WHERE p.estado IN ('Solicitado', 'Recibido parcial')") as $r) {
        $c = $porId[(int) $r['insumo_id']] ?? null; if ($c === null || (float) $r['q'] <= 0) continue;
        $items[$c]['pedido'] += (float) $r['q'];
        if (($r['orden'] ?? '') !== '' && $r['orden'] !== null) { $items[$c]['critico'] = true; $items[$c]['_ord'][(string) $r['orden']] = 1; $ordenes[(string) $r['orden']] = 1; }
    }
    foreach ($items as $c => &$it) {
        $it['frenadas'] = count($it['_ord'] ?? []); unset($it['_ord']);
        $it['serie'] = array_map(fn($m) => (float) ($egr[$c][$m] ?? 0), $meses);
        $it['precio'] ??= $ult[$c] ?? null;
    }
    unset($it);
    return ['hoy' => $hoy, 'meses' => $meses, 'items' => $items, 'egr' => $egr, 'ing' => $ing, 'precios' => $precios, 'mov_desde' => $fmin, 'mov_hasta' => $fmax, 'ord_frenadas' => count($ordenes)];
}
/** Inflación mensual estimada con los ingresos repetidos del mismo insumo en meses distintos (mediana de tasas). */
function cp_inflacion_interna(array $precios): array {
    $t = [];
    foreach ($precios as $l) {
        $pm = []; foreach ($l as [$m, $p]) $pm[$m] = $p; ksort($pm); $ks = array_keys($pm);
        for ($i = 1; $i < count($ks); $i++) {
            $d = (new \DateTimeImmutable($ks[$i - 1] . '-01'))->diff(new \DateTimeImmutable($ks[$i] . '-01')); $dm = $d->y * 12 + $d->m;
            if ($dm >= 1 && $pm[$ks[$i - 1]] > 0) { $r = ($pm[$ks[$i]] / $pm[$ks[$i - 1]]) ** (1 / $dm) - 1; if ($r > -0.5 && $r < 1) $t[] = $r; }
        }
    }
    if (count($t) < 5) return ['tasa' => null, 'pares' => count($t)];
    return ['tasa' => round(cp_pct($t, 0.5), 4), 'pares' => count($t), 'p25' => round(cp_pct($t, 0.25), 4), 'p75' => round(cp_pct($t, 0.75), 4)];
}

// ───────────────────────── plan ─────────────────────────
/** $o: nivel (0,5–0,99), tope (corto plazo, por mes), plan (planificadas, por mes), inflacion (mensual), sims. */
function cp_plan(array $D, array $o): array {
    $nivel = (float) $o['nivel']; $tope = (float) $o['tope']; $topeP = max(0.0, (float) $o['plan']); $inf = (float) $o['inflacion']; $sims = (int) ($o['sims'] ?? CP_SIMS);
    $hoy = $D['hoy']; $mesAct = $hoy->format('Y-m');
    $diasMes = (int) $hoy->format('t'); $resta = max(0, $diasMes - (int) $hoy->format('j')) / $diasMes;   // fracción del mes en curso que falta
    $M = [cp_mes($mesAct, 1), cp_mes($mesAct, 2), cp_mes($mesAct, 3)];
    $filas = []; $sinPrecio = []; $nH = count($D['meses']);
    foreach ($D['items'] as $c => $it) {
        $v = $it['serie']; $usa = array_sum($v) > 0; $bajoMin = $it['minimo'] !== null && $it['stock'] < $it['minimo'];
        if (!$usa && !$bajoMin) continue;
        $cl = cp_clase($v); $m = cp_pronostico($v, $cl['clase']); $s2 = cp_var($v);
        $ini = max(0.0, $it['stock'] + $it['pedido'] - $m * $resta);   // disponible esperado al empezar el mes que viene
        $min = $it['minimo'] ?? 0.0;
        $N = [0]; $Dk = [];
        for ($k = 1; $k <= 3; $k++) { $Dk[$k] = cp_dist($m, $s2, $k); $N[$k] = max($N[$k - 1], (int) ceil(max(0.0, cp_cuantil($Dk[$k], $nivel) + $min - $ini - 1e-9))); }
        $pf = cp_prob_mayor($Dk[1], $ini); $pf3 = cp_prob_mayor($Dk[3], $ini);
        $refU = max(0, (int) ceil(max(0.0, cp_cuantil($Dk[3], $nivel >= 0.95 ? 0.99 : 0.95) + $min - $ini - 1e-9)) - $N[3]);
        $antU = in_array($cl['clase'], ['suave', 'erratica'], true) ? (int) ceil(3 * $m - 1e-9) : 0;
        $ic = cp_ic95($v); $mk = cp_mann_kendall($v);
        $f = ['codigo' => $c, 'desc' => $it['desc'], 'cat' => $it['cat'], 'pres' => $it['pres'], 'critico' => $it['critico'], 'frenadas' => $it['frenadas'],
            'clase' => $cl['clase'], 'con_consumo' => $cl['con_consumo'], 'n' => $nH, 'media' => round(cp_media($v), 3), 'ic95' => [round($ic[0], 3), round($ic[1], 3)],
            'pron' => round($m, 3), 'tendencia' => $mk['tendencia'], 'p_tend' => $mk['p'],
            'stock' => $it['stock'], 'en_pedido' => $it['pedido'], 'stock_ini' => round($ini, 2), 'minimo' => $it['minimo'],
            'q1' => cp_cuantil($Dk[1], $nivel), 'q3' => cp_cuantil($Dk[3], $nivel),
            'pfalta' => round($pf, 4), 'pfalta3' => round($pf3, 4), 'precio' => $it['precio'],
            'nec' => [$N[1], $N[2] - $N[1], $N[3] - $N[2]], 'caja' => [0, 0, 0], 'plan' => [0, 0, 0], 'exp' => [0, 0, 0], 'ref' => [0, 0, 0], 'ant' => [0, 0, 0], 'orden' => [null, null, null], 'score' => [0, 0, 0],
            'ref_total' => $refU, 'ant_total' => $antU, '_ref' => $refU, '_ant' => $antU, '_D1' => $Dk[1], '_D3' => $Dk[3], '_ini' => $ini, '_min' => $min];
        if ($it['precio'] === null || $it['precio'] <= 0) { $f['precio'] = null; $sinPrecio[] = $f; continue; }
        $f['pp'] = [round($it['precio'] * (1 + $inf), 2), round($it['precio'] * (1 + $inf) ** 2, 2), round($it['precio'] * (1 + $inf) ** 3, 2)];
        $filas[] = $f;
    }
    // prioridad: P(faltante) × (2 si una orden lo espera) ÷ √(costo de la necesidad en cientos de miles), por mes
    $arr = 0.0;   // saldo de planificadas que pasa al mes siguiente
    $plan = function (int $k) use (&$filas, $tope, $topeP, &$arr): array {
        $orden = [];
        foreach ($filas as $i => $f) {
            $q = $f['nec'][$k]; $costo = $q * $f['pp'][$k];
            $pf = $k === 0 ? $f['pfalta'] : $f['pfalta3'];
            $sc = $q > 0 ? 100 * $pf * ($f['critico'] ? 2 : 1) / sqrt(max(1.0, $costo / 100000)) : -1;
            $filas[$i]['score'][$k] = round($sc, 4); $orden[] = [$i, $sc, $costo, $f['codigo']];
        }
        usort($orden, fn($a, $b) => [$b[1], $a[2], $a[3]] <=> [$a[1], $b[2], $b[3]]);
        $resto = $tope; $usado = 0.0; $nc = 0; $ne = 0; $exp = 0.0;
        foreach ($orden as $pos => [$i]) {
            $f = $filas[$i]; $q = $f['nec'][$k]; $pp = $f['pp'][$k];
            $cc = $q <= 0 ? 0 : ($q * $pp <= $resto + 1e-6 ? $q : min($q, (int) floor($resto / $pp)));
            $filas[$i]['caja'][$k] = $cc; $filas[$i]['exp'][$k] = $q - $cc; $filas[$i]['orden'][$k] = $q > 0 ? $pos + 1 : null;
            $resto -= $cc * $pp; $usado += $cc * $pp; if ($cc > 0) $nc++;
        }
        $recibido = $arr; $restoP = $topeP + $arr; $usadoP = 0.0; $np = 0;   // segunda pasada: compras planificadas
        foreach ($orden as [$i]) {
            $f = $filas[$i]; $r = $f['exp'][$k]; $pp = $f['pp'][$k];
            $pl = $r <= 0 ? 0 : ($r * $pp <= $restoP + 1e-6 ? $r : min($r, (int) floor($restoP / $pp)));
            $filas[$i]['plan'][$k] = $pl; $filas[$i]['exp'][$k] = $r - $pl;
            $restoP -= $pl * $pp; $usadoP += $pl * $pp; $exp += ($r - $pl) * $pp; if ($pl > 0) $np++; if ($r - $pl > 0) $ne++;
        }
        $gasto = ['_ref' => 0.0, '_ant' => 0.0]; $nx = ['_ref' => 0, '_ant' => 0];
        foreach (['_ref' => 'ref', '_ant' => 'ant'] as $pend => $dest) {   // con el saldo: refuerzo y después anticipo
            $ox = [];
            foreach ($filas as $i => $f) if ($f[$pend] > 0) $ox[] = [$i, $pend === '_ref' ? $f['pfalta3'] * ($f['critico'] ? 2 : 1) : $f['con_consumo'] * ($f['critico'] ? 2 : 1), $f[$pend] * $f['pp'][$k], $f['codigo']];
            usort($ox, fn($a, $b) => [$b[1], $a[2], $a[3]] <=> [$a[1], $b[2], $b[3]]);
            foreach ($ox as [$i]) {
                $u = $filas[$i][$pend]; $pp = $filas[$i]['pp'][$k];
                $c = $u * $pp <= $restoP + 1e-6 ? $u : min($u, (int) floor($restoP / $pp)); if ($c <= 0) continue;
                $filas[$i][$dest][$k] = $c; $filas[$i][$pend] -= $c; $restoP -= $c * $pp; $gasto[$pend] += $c * $pp; $nx[$pend]++;
            }
        }
        $necP = $usadoP; $usadoP += $gasto['_ref'] + $gasto['_ant'];
        $arr = max(0.0, $restoP);
        return ['mes' => $k + 1, 'necesario' => round($usado + $necP + $exp, 2), 'caja' => round($usado, 2), 'libre' => round(max(0.0, $resto), 2),
            'plan_nec' => round($necP, 2), 'refuerzo' => round($gasto['_ref'], 2), 'anticipo' => round($gasto['_ant'], 2), 'items_ref' => $nx['_ref'], 'items_ant' => $nx['_ant'],
            'planificada' => round($usadoP, 2), 'libre_plan' => round(max(0.0, $restoP), 2), 'arrastre' => round($recibido, 2), 'tope_plan' => round($topeP + $recibido, 2),
            'expediente' => round($exp, 2), 'items_caja' => $nc, 'items_plan' => $np, 'items_exp' => $ne];
    };
    $P = [$plan(0), $plan(1), $plan(2)];
    // Monte Carlo del gasto: demanda simulada × precio, con la inflación incierta (desvío 0,6 puntos)
    mt_srand(CP_SEMILLA);
    $g1 = []; $g3 = [];
    for ($s = 0; $s < $sims; $s++) {
        $pi = max(-0.01, $inf + 0.006 * cp_normal()); $t1 = 0.0; $t3 = 0.0;
        foreach ($filas as $f) {
            $d1 = cp_muestra($f['_D1']); $d3 = cp_muestra($f['_D3']);
            $x1 = $d1 + $f['_min'] - $f['_ini']; if ($x1 > 0) $t1 += $x1 * $f['precio'] * (1 + $pi);
            $x3 = $d3 + $f['_min'] - $f['_ini']; if ($x3 > 0) $t3 += $x3 * $f['precio'] * (1 + $pi) ** 2;
        }
        $g1[] = $t1; $g3[] = $t3;
    }
    $mc = function (array $g, float $tp, float $tt): array { $n = count($g); return ['p10' => round(cp_pct($g, 0.1)), 'p50' => round(cp_pct($g, 0.5)), 'p80' => round(cp_pct($g, 0.8)), 'p95' => round(cp_pct($g, 0.95)), 'media' => round(cp_media($g)),
        'p_supera' => $n ? round(count(array_filter($g, fn($x) => $x > $tp)) / $n, 4) : null, 'p_supera_total' => $n ? round(count(array_filter($g, fn($x) => $x > $tt)) / $n, 4) : null, 'hist' => cp_hist($g, $tt)]; };
    // inferencia sobre el consumo valorizado (meses completos, precio actual)
    $cons = array_fill(0, $nH, 0.0);
    foreach ($D['items'] as $it) if ($it['precio']) foreach ($it['serie'] as $i => $q) $cons[$i] += $q * $it['precio'];
    $icC = cp_ic95($cons); $mkC = cp_mann_kendall($cons);
    $out = array_map(function ($f) { unset($f['_D1'], $f['_D3'], $f['_ini'], $f['_min'], $f['_ref'], $f['_ant']); return $f; }, $filas);
    usort($out, fn($a, $b) => [$a['orden'][0] ?? 99999, -$a['pfalta']] <=> [$b['orden'][0] ?? 99999, -$b['pfalta']]);
    $sum = fn(string $k) => round($P[0][$k] + $P[1][$k] + $P[2][$k], 2);
    return [
        'parametros' => ['nivel' => $nivel, 'tope' => $tope, 'plan' => $topeP, 'presupuesto' => $tope + $topeP, 'inflacion' => $inf, 'sims' => $sims, 'semilla' => CP_SEMILLA, 'meses_plan' => $M,
            'historia' => ['desde' => $D['meses'][0] ?? null, 'hasta' => $D['meses'] ? end($D['meses']) : null, 'meses' => $nH], 'resta_mes' => round($resta, 3)],
        'mensual' => $P[0],
        'trimestral' => ['meses' => $P, 'necesario' => $sum('necesario'), 'caja' => $sum('caja'), 'expediente' => $sum('expediente'), 'tope' => $tope * 3, 'planificada' => $sum('planificada'), 'tope_plan' => $topeP * 3,
            'presupuesto' => ($tope + $topeP) * 3, 'libre' => $sum('libre'), 'libre_plan' => $P[2]['libre_plan'], 'plan_nec' => $sum('plan_nec'), 'refuerzo' => $sum('refuerzo'), 'anticipo' => $sum('anticipo')],
        'montecarlo' => ['mes' => $mc($g1, $tope, $tope + $topeP), 'trimestre' => $mc($g3, $tope * 3, ($tope + $topeP) * 3)],
        'inferencia' => ['consumo_mensual' => array_map(fn($m, $x) => [$m, round($x)], $D['meses'], $cons), 'media' => round(cp_media($cons)), 'ic95' => [round($icC[0]), round($icC[1])], 'tendencia' => $mkC,
            'ord_frenadas' => $D['ord_frenadas'], 'clases' => array_count_values(array_map(fn($f) => $f['clase'], $filas))],
        'calibracion' => cp_backtest($D, $nivel),
        'items' => $out,
        'sin_precio' => array_map(fn($f) => ['codigo' => $f['codigo'], 'desc' => $f['desc'], 'nec' => $f['nec']], $sinPrecio),
    ];
}
function cp_hist(array $g, float $tope): array {
    if (!$g) return []; $mx = max(max($g), $tope * 1.05, 1.0); $n = 24; $w = $mx / $n; $b = array_fill(0, $n, 0);
    foreach ($g as $x) $b[min($n - 1, (int) floor($x / max(1e-9, $w)))]++;
    return ['ancho' => round($w, 2), 'conteos' => $b];
}
/** Calibración con origen rodante: ¿el consumo real del mes t quedó ≤ al cuantil pedido, entrenando con los meses anteriores? */
function cp_backtest(array $D, float $nivel): array {
    $n = count($D['meses']); $ok = 0; $tot = 0; $err = 0.0; $porMes = [];
    for ($t = 3; $t < $n; $t++) {
        $okm = 0; $tm = 0; $pred = 0.0; $real = 0.0;
        foreach ($D['items'] as $it) {
            $tr = array_slice($it['serie'], 0, $t); if (array_sum($tr) <= 0) continue;
            $m = cp_pronostico($tr); $q = cp_cuantil(cp_dist($m, cp_var($tr), 1), $nivel); $x = $it['serie'][$t];
            $tm++; if ($x <= $q) $okm++; $err += abs($x - $m);
            if ($it['precio']) { $pred += $m * $it['precio']; $real += $x * $it['precio']; }
        }
        $ok += $okm; $tot += $tm;
        $porMes[] = ['mes' => $D['meses'][$t], 'pruebas' => $tm, 'cobertura' => $tm ? round($okm / $tm, 4) : null, 'gasto_prev' => round($pred), 'gasto_real' => round($real)];
    }
    return ['nivel' => $nivel, 'pruebas' => $tot, 'cobertura' => $tot ? round($ok / $tot, 4) : null, 'mae' => $tot ? round($err / $tot, 3) : null, 'por_mes' => array_slice($porMes, -12)];
}

// ───────────────────────── lo que piden las rutas ─────────────────────────
function compras_plan(array $q): array {
    $D = cp_datos();
    return ['generado' => date('c'), 'guardados' => cp_parametros()] + cp_plan($D, cp_parametros($q)) + ['inflacion_interna' => cp_inflacion_interna($D['precios'])];
}
/** Serie mensual de un insumo y cuantiles 50/80/95 de 1 a 3 meses (para el gráfico del insumo). */
function compras_item(string $cod): array {
    $cod = trim($cod); if ($cod === '' || mb_strlen($cod) > 40) throw new Fallo(422, 'Código no válido');
    $D = cp_datos(); $it = $D['items'][$cod] ?? throw new Fallo(404, 'No existe ese insumo');
    $v = $it['serie']; $m = cp_pronostico($v); $s2 = cp_var($v); $q = [];
    for ($k = 1; $k <= 3; $k++) { $Dk = cp_dist($m, $s2, $k); $q[] = ['meses' => $k, 'mes' => cp_mes($D['hoy']->format('Y-m'), $k), 'p50' => cp_cuantil($Dk, 0.5), 'p80' => cp_cuantil($Dk, 0.8), 'p95' => cp_cuantil($Dk, 0.95)]; }
    return ['codigo' => $cod, 'desc' => $it['desc'], 'pres' => $it['pres'], 'meses' => $D['meses'], 'serie' => $v, 'clase' => cp_clase($v), 'pron' => round($m, 3), 'var' => round($s2, 3),
        'ic95' => array_map(fn($x) => round($x, 3), cp_ic95($v)), 'tendencia' => cp_mann_kendall($v), 'stock' => $it['stock'], 'minimo' => $it['minimo'], 'precio' => $it['precio'], 'futuro' => $q,
        'ingresos' => (object) ($D['ing'][$cod] ?? []), 'precios' => $D['precios'][$cod] ?? []];
}
