<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
declare(strict_types=1);

/*
 * 2.4.0 · Árbol editable y criticidad por rama, como el SMP del sistema anterior.
 *  - El árbol es sistema › ubicación › equipo. Sistema y ubicación son texto de las tareas (pmp_tarea); el equipo es un activo de PIM
 *    (su nombre se cambia en Inventario, acá solo se mueve de rama).
 *  - Una rama sin preventivos vive en pmp_nodo hasta que se le cargan tareas o se la quita.
 *  - IRU (índice de riesgo de la rama) = F + R + M + A. F función 1–10; R sale de la categoría NFPA 99 (1→5, 2→4, 3→2, 4→1);
 *    M mantenimiento 1–5; A antecedentes −2…+2. Banda A ≥ 18, B 14–17, C 10–13, D < 10; con redundancia N+1 o 2N baja una banda.
 *    Cada rama hereda el IRU de la rama de arriba más cercana que lo tenga.
 */
namespace Modulos\Preventivos;

use Nucleo\Fallo;
use function Nucleo\{q, fila, filas, asentar, pdo};

const SEP_RUTA = "\x1f";
const SIN_RAMA = ['Sin sistema', 'Sin ubicación', 'Sin equipo'];
const NIVELES = ['sistema', 'ubicación', 'equipo'];
const IRU_R = [1 => 5, 2 => 4, 3 => 2, 4 => 1];
const IRU_PRIORIDAD = ['A' => 'inmediata', 'B' => 'lo antes posible', 'C' => 'urgente', 'D' => 'rutina'];
const SQL_EQUIPO = "COALESCE(NULLIF(activo_nombre, ''), NULLIF(activo_codigo, ''))";

function ruta_limpia(mixed $r, int $min, int $max): array {
    if (!is_array($r)) throw new Fallo(422, 'Falta la rama');
    $o = [];
    foreach (array_values($r) as $x) { if (!is_string($x) && !is_numeric($x)) throw new Fallo(422, 'Rama inválida'); $x = trim((string) $x); if ($x === '' || mb_strlen($x) > 200 || str_contains($x, SEP_RUTA)) throw new Fallo(422, 'Rama inválida'); $o[] = $x; }
    if (count($o) < $min || count($o) > $max) throw new Fallo(422, 'Esa rama no admite este cambio');
    return $o;
}
function ruta_clave(array $r): string { return sha1(implode(SEP_RUTA, $r)); }
function ruta_txt(array $r): string { return implode(' › ', $r); }
function ruta_empieza(array $r, array $pref): bool { return count($r) >= count($pref) && array_slice($r, 0, count($pref)) === $pref; }
function nombre_igual(string $a, string $b): bool { return mb_strtolower(trim($a)) === mb_strtolower(trim($b)); }

/** Condición SQL de las tareas que cuelgan de una rama (comparación exacta, como la arma la pantalla). */
function ruta_where(array $r): array {
    $w = []; $a = [];
    foreach ($r as $i => $v) {
        $col = [0 => 'sistema', 1 => 'ubicacion'][$i] ?? null;
        if ($col !== null) { if ($v === SIN_RAMA[$i]) $w[] = "($col IS NULL OR $col = '')"; else { $w[] = "$col = ? COLLATE utf8mb4_bin"; $a[] = $v; } }
        elseif ($v === SIN_RAMA[2]) $w[] = SQL_EQUIPO . ' IS NULL';
        else { $w[] = SQL_EQUIPO . ' = ? COLLATE utf8mb4_bin'; $a[] = $v; }
    }
    return [$w ? implode(' AND ', $w) : '1 = 1', $a];
}
function ruta_tareas(array $r): int { [$w, $a] = ruta_where($r); return (int) fila("SELECT COUNT(*) n FROM pmp_tarea WHERE $w", $a)['n']; }

/** Todas las ramas que existen: las que salen de las tareas (también las dadas de baja) y las vacías. */
function arbol_ramas(): array {
    $o = [];
    foreach (filas('SELECT DISTINCT sistema, ubicacion, ' . SQL_EQUIPO . ' equipo FROM pmp_tarea') as $t) {
        $r = [(string) ($t['sistema'] ?? '') !== '' ? $t['sistema'] : SIN_RAMA[0], (string) ($t['ubicacion'] ?? '') !== '' ? $t['ubicacion'] : SIN_RAMA[1], (string) ($t['equipo'] ?? '') !== '' ? $t['equipo'] : SIN_RAMA[2]];
        for ($i = 1; $i <= 3; $i++) { $p = array_slice($r, 0, $i); $o[ruta_clave($p)] = $p; }
    }
    foreach (nodos_vacios() as $p) for ($i = 1; $i <= count($p); $i++) { $x = array_slice($p, 0, $i); $o[ruta_clave($x)] = $x; }
    return $o;
}
function arbol_hijos(array $padre, ?array $ramas = null): array {
    $o = []; foreach ($ramas ?? arbol_ramas() as $r) if (count($r) === count($padre) + 1 && ruta_empieza($r, $padre)) $o[] = $r[count($padre)];
    return $o;
}
function nodos_vacios(): array { return array_map(fn($x) => explode(SEP_RUTA, (string) $x['ruta']), filas('SELECT ruta FROM pmp_nodo ORDER BY ruta')); }

// ------------------------------------------------------------------ IRU y criticidad
function iru_calc(array $x): array {
    $nf = (int) $x['nfpa']; $tot = (int) $x['f'] + IRU_R[$nf] + (int) $x['m'] + (int) $x['a'];
    $b = $tot >= 18 ? 'A' : ($tot >= 14 ? 'B' : ($tot >= 10 ? 'C' : 'D'));
    $red = (string) ($x['red'] ?? ''); $fin = $red !== '' && $b !== 'D' ? chr(ord($b) + 1) : $b;
    return ['r' => IRU_R[$nf], 'total' => $tot, 'banda_base' => $b, 'banda' => $fin, 'prioridad' => IRU_PRIORIDAD[$fin]];
}
function iru_lista(): array {
    return array_map(function ($x) { $x = ['ruta' => explode(SEP_RUTA, (string) $x['ruta']), 'f' => (int) $x['f'], 'm' => (int) $x['m'], 'a' => (int) $x['a'], 'nfpa' => (int) $x['nfpa'], 'red' => (string) ($x['red'] ?? ''),
        'por' => $x['por'], 'actualizado' => substr((string) $x['actualizado'], 0, 16)]; return $x + iru_calc($x); }, filas('SELECT * FROM pmp_iru ORDER BY ruta'));
}
function iru_guardar(array $c, array $u): array {
    $r = ruta_limpia($c['ruta'] ?? null, 1, 3); $k = ruta_clave($r);
    $ramas = arbol_ramas(); if (!isset($ramas[$k])) throw new Fallo(404, 'No existe esa rama del árbol');
    $ant = fila('SELECT f, m, a, nfpa, red FROM pmp_iru WHERE clave = ?', [$k]);
    if (!empty($c['borrar'])) {
        if (!$ant) throw new Fallo(404, 'Esa rama no tiene IRU propio');
        q('DELETE FROM pmp_iru WHERE clave = ?', [$k]); asentar('pmp.arbol', ['accion' => 'iru_quitado', 'ruta' => $r, 'antes' => $ant], $k);
        return ['ok' => true, 'iru' => iru_lista()];
    }
    $n = fn(string $kk, int $min, int $max, string $t) => (is_numeric($c[$kk] ?? null) && (int) $c[$kk] == $c[$kk] && (int) $c[$kk] >= $min && (int) $c[$kk] <= $max) ? (int) $c[$kk] : throw new Fallo(422, "$t: de $min a $max");
    $d = ['f' => $n('f', 1, 10, 'Función (F)'), 'm' => $n('m', 1, 5, 'Mantenimiento (M)'), 'a' => $n('a', -2, 2, 'Antecedentes (A)'), 'nfpa' => $n('nfpa', 1, 4, 'Categoría NFPA 99')];
    $red = strtoupper(trim((string) ($c['red'] ?? ''))); if (!in_array($red, ['', 'N+1', '2N'], true)) throw new Fallo(422, 'Redundancia: ninguna, N+1 o 2N');
    $d['red'] = $red === '' ? null : $red; $quien = (string) ($u['usuario'] ?? $u['nombre'] ?? '');
    q('INSERT INTO pmp_iru (clave, ruta, f, m, a, nfpa, red, por, actualizado) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
       ON DUPLICATE KEY UPDATE f = VALUES(f), m = VALUES(m), a = VALUES(a), nfpa = VALUES(nfpa), red = VALUES(red), por = VALUES(por), actualizado = NOW()',
      [$k, implode(SEP_RUTA, $r), $d['f'], $d['m'], $d['a'], $d['nfpa'], $d['red'], mb_substr($quien, 0, 60)]);
    asentar('pmp.arbol', ['accion' => 'iru', 'ruta' => $r, 'antes' => $ant, 'despues' => $d + iru_calc($d)], $k);
    return ['ok' => true, 'iru' => iru_lista()];
}

// ------------------------------------------------------------------ árbol editable
function nombre_rama(mixed $n, array $padre, array $hermanos): string {
    $n = trim(preg_replace('/\s+/u', ' ', (string) $n));
    if ($n === '' || mb_strlen($n) > 120 || str_contains($n, SEP_RUTA)) throw new Fallo(422, 'El nombre va de 1 a 120 letras');
    foreach (SIN_RAMA as $s) if (nombre_igual($n, $s)) throw new Fallo(422, "«{$s}» es el nombre de las que no tienen dato: elegí otro");
    if ($padre && nombre_igual($n, $padre[count($padre) - 1])) throw new Fallo(422, 'No puede llamarse igual que la rama que la contiene');
    foreach ($hermanos as $x) if (nombre_igual($n, $x)) throw new Fallo(409, "Ya hay «{$x}» en ese nivel (puede tener solo preventivos dados de baja)");
    return $n;
}
/** Cambia el prefijo de las ramas vacías y de los IRU cuando una rama cambia de nombre o de lugar. */
function ramas_reubicar(array $de, array $a): void {
    foreach (['pmp_nodo', 'pmp_iru'] as $tb) foreach (filas("SELECT clave, ruta FROM $tb") as $x) {
        $r = explode(SEP_RUTA, (string) $x['ruta']); if (!ruta_empieza($r, $de)) continue;
        $n = [...$a, ...array_slice($r, count($de))]; $kn = ruta_clave($n);
        if (fila("SELECT 1 FROM $tb WHERE clave = ?", [$kn])) q("DELETE FROM $tb WHERE clave = ?", [$x['clave']]);   // el destino ya tenía el suyo: queda el del destino
        else q("UPDATE $tb SET clave = ?, ruta = ? WHERE clave = ?", [$kn, implode(SEP_RUTA, $n), $x['clave']]);
    }
}
/** Una rama deja de ser «vacía» cuando ella o algo de adentro ya tiene tareas (o sigue viva por una rama vacía de más abajo). */
function nodos_limpiar(): void {
    $vs = nodos_vacios();
    foreach ($vs as $r) { $otra = false; foreach ($vs as $o) if (count($o) > count($r) && ruta_empieza($o, $r)) { $otra = true; break; }
        if ($otra || ruta_tareas($r) > 0) q('DELETE FROM pmp_nodo WHERE clave = ?', [ruta_clave($r)]); }
}
function arbol_cambiar(array $c, array $u): array {
    $ac = (string) ($c['accion'] ?? ''); $ramas = arbol_ramas(); $quien = mb_substr((string) ($u['usuario'] ?? $u['nombre'] ?? ''), 0, 60);
    $existe = fn(array $r) => isset($ramas[ruta_clave($r)]) ? $r : throw new Fallo(404, 'No existe la rama «' . ruta_txt($r) . '»');
    $pdo = pdo(); $pdo->beginTransaction();
    try {
        if ($ac === 'agregar') {
            $p = ruta_limpia($c['ruta'] ?? [], 0, 1); if ($p) $existe($p);   // adentro de un sistema va una ubicación; el equipo llega con su primer preventivo
            $n = nombre_rama($c['nombre'] ?? '', $p, arbol_hijos($p, $ramas)); $r = [...$p, $n];
            q('INSERT INTO pmp_nodo (clave, ruta, por) VALUES (?, ?, ?)', [ruta_clave($r), implode(SEP_RUTA, $r), $quien]);
            $det = ['accion' => 'agrego', 'ruta' => $r];
        } elseif ($ac === 'renombrar') {
            $r = $existe(ruta_limpia($c['ruta'] ?? null, 1, 3));
            if (count($r) === 3) throw new Fallo(422, 'El nombre del equipo se cambia en Inventario; acá podés moverlo de rama');
            $p = array_slice($r, 0, -1); $viejo = $r[count($r) - 1];
            $n = nombre_rama($c['nombre'] ?? '', $p, array_filter(arbol_hijos($p, $ramas), fn($x) => $x !== $viejo));
            if ($n === $viejo) throw new Fallo(422, 'Es el mismo nombre');
            [$w, $a] = ruta_where($r); $col = count($r) === 1 ? 'sistema' : 'ubicacion';
            $t = q("UPDATE pmp_tarea SET $col = ?, modificado = NOW() WHERE $w", [$n, ...$a])->rowCount();
            ramas_reubicar($r, [...$p, $n]);
            $det = ['accion' => 'renombro', 'ruta' => $r, 'nombre' => $n, 'tareas' => $t];
        } elseif ($ac === 'mover') {
            $r = $existe(ruta_limpia($c['ruta'] ?? null, 2, 3)); $d = $existe(ruta_limpia($c['destino'] ?? null, 1, 2));
            if (count($d) !== count($r) - 1) throw new Fallo(422, count($r) === 2 ? 'Una ubicación se mueve adentro de un sistema' : 'Un equipo se mueve adentro de una ubicación');
            if (array_slice($r, 0, -1) === $d) throw new Fallo(422, 'Ya está en esa rama');
            foreach ($d as $i => $x) if ($x === SIN_RAMA[$i]) throw new Fallo(422, "No se puede mover adentro de «{$x}»: primero ponele nombre a esa rama");
            $n = $r[count($r) - 1];
            if (count($r) === 2 && array_filter(arbol_hijos($d, $ramas), fn($x) => nombre_igual($x, $n)))
                throw new Fallo(409, "«{$d[0]}» ya tiene una ubicación «{$n}»");
            if (nombre_igual($n, $d[count($d) - 1])) throw new Fallo(422, 'No puede quedar adentro de una rama con su mismo nombre');
            [$w, $a] = ruta_where($r);
            $t = count($r) === 2 ? q("UPDATE pmp_tarea SET sistema = ?, modificado = NOW() WHERE $w", [$d[0], ...$a])->rowCount()
                                 : q("UPDATE pmp_tarea SET sistema = ?, ubicacion = ?, modificado = NOW() WHERE $w", [$d[0], $d[1], ...$a])->rowCount();
            ramas_reubicar($r, [...$d, $n]);
            if (!$t && !fila('SELECT 1 FROM pmp_nodo WHERE clave = ?', [ruta_clave([...$d, $n])])) q('INSERT INTO pmp_nodo (clave, ruta, por) VALUES (?, ?, ?)', [ruta_clave([...$d, $n]), implode(SEP_RUTA, [...$d, $n]), $quien]);
            $p = array_slice($r, 0, -1);   // la rama de origen no desaparece por quedar vacía: se quita a mano
            if (ruta_tareas($p) === 0 && !array_filter(nodos_vacios(), fn($x) => ruta_empieza($x, $p))) q('INSERT IGNORE INTO pmp_nodo (clave, ruta, por) VALUES (?, ?, ?)', [ruta_clave($p), implode(SEP_RUTA, $p), $quien]);
            $det = ['accion' => 'movio', 'ruta' => $r, 'destino' => $d, 'tareas' => $t];
        } elseif ($ac === 'quitar') {
            $r = $existe(ruta_limpia($c['ruta'] ?? null, 1, 3));
            if (ruta_tareas($r) > 0) throw new Fallo(409, 'Esa rama tiene preventivos (también cuentan los dados de baja): movelos o cambiales la rama antes de quitarla');
            foreach (['pmp_nodo', 'pmp_iru'] as $tb) foreach (filas("SELECT clave, ruta FROM $tb") as $x) if (ruta_empieza(explode(SEP_RUTA, (string) $x['ruta']), $r)) q("DELETE FROM $tb WHERE clave = ?", [$x['clave']]);
            $p = array_slice($r, 0, -1);
            if ($p && ruta_tareas($p) === 0 && !array_filter(nodos_vacios(), fn($x) => ruta_empieza($x, $p))) q('INSERT IGNORE INTO pmp_nodo (clave, ruta, por) VALUES (?, ?, ?)', [ruta_clave($p), implode(SEP_RUTA, $p), $quien]);
            $det = ['accion' => 'quito', 'ruta' => $r];
        } else throw new Fallo(422, 'accion: agregar, renombrar, mover o quitar');
        nodos_limpiar();
        $pdo->commit();
    } catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    asentar('pmp.arbol', $det, ruta_clave($det['ruta']));
    return ['ok' => true] + $det + ['nodos' => nodos_vacios(), 'iru' => iru_lista()];
}
function arbol_historial(): array {
    return array_map(function ($x) { $d = json_decode((string) $x['detalle'], true) ?: [];
        return ['ts' => substr((string) $x['ts'], 0, 16), 'por' => $x['actor']] + $d; }, filas("SELECT ts, actor, detalle FROM nucleo_diario WHERE tipo = 'pmp.arbol' ORDER BY id DESC LIMIT 200"));
}
