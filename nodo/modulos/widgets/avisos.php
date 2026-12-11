<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// 1.3.0 · Avisos del inicio y diseño del «Resumen» por perfil, como el Dashboard del sistema anterior.
//   · A todos: los avisos vigentes que les tocan (para todos, o para su perfil, su rol o su usuario); cada uno se marca «Entendido».
//   · Con «widgets.avisos»: publicar, editar y retirar avisos, y la bandeja con las alertas recibidas (publicar o descartar).
//   · Con «widgets.alertar»: enviar una alerta, que llega solo a la bandeja.
//   · Con «widgets.configurar»: qué tableros del Resumen no ve cada perfil.
declare(strict_types=1);

namespace Modulos\Widgets;

use Nucleo\Fallo;
use function Nucleo\{q, fila, filas, valor, pdo, asentar, puede};

const AV_DEST = ['todos', 'perfil', 'rol', 'usuario'];
const AV_NIVEL = ['info', 'importante'];

/** Perfil de quien mira (en «Ver como» por perfil, ese perfil). */
function perfil_actual(array $u): string {
    if (array_key_exists('_perfil', $u)) return (string) $u['_perfil'];
    return (string) (perfil_de((string) ($u['usuario'] ?? '')) ?? '');
}
function vista_aviso(array $a): array {
    return ['id' => (int) $a['id'], 'titulo' => $a['titulo'], 'texto' => $a['texto'], 'nivel' => $a['nivel'], 'dest_tipo' => $a['dest_tipo'], 'dest_valor' => $a['dest_valor'],
        'desde' => $a['desde'], 'hasta' => $a['hasta'], 'autor' => $a['autor'], 'autor_nombre' => $a['autor_nombre'] !== '' ? $a['autor_nombre'] : $a['autor'], 'estado' => $a['estado']];
}
/** Lo que ve una persona en la zona «Avisos» de su inicio. */
function avisos_mios(array $u): array {
    $us = (string) ($u['usuario'] ?? ''); $pf = perfil_actual($u); $rol = (string) ($u['rol'] ?? '');
    $l = filas("SELECT a.*, l.ts leido_ts FROM wid_aviso a LEFT JOIN wid_aviso_leido l ON l.aviso = a.id AND l.usuario = ?
        WHERE a.tipo = 'aviso' AND a.estado = 'publicado' AND (a.hasta IS NULL OR a.hasta >= CURDATE())
          AND (a.dest_tipo = 'todos' OR (a.dest_tipo = 'perfil' AND a.dest_valor = ?) OR (a.dest_tipo = 'rol' AND a.dest_valor = ?) OR (a.dest_tipo = 'usuario' AND a.dest_valor = ?))
        ORDER BY a.desde DESC LIMIT 100", [$us, $pf, $rol, $us]);
    $av = array_map(fn($a) => vista_aviso($a) + ['leido' => $a['leido_ts'] !== null], $l);
    $admin = puede('widgets.avisos', $u); $alerta = !$admin && puede('widgets.alertar', $u);
    return ['avisos' => $av, 'sin_leer' => count(array_filter($av, fn($a) => !$a['leido'])), 'admin' => $admin, 'puede_alertar' => $alerta,
        'pendientes' => $admin ? (int) valor("SELECT COUNT(*) FROM wid_aviso WHERE tipo = 'alerta' AND estado = 'pendiente'") : 0,
        'enviadas' => $alerta ? array_map(fn($a) => ['id' => (int) $a['id'], 'titulo' => $a['titulo'], 'estado' => $a['estado'], 'desde' => $a['desde']], filas("SELECT id, titulo, estado, desde FROM wid_aviso WHERE tipo = 'alerta' AND autor = ? ORDER BY desde DESC LIMIT 5", [$us])) : []];
}
/** Marca «Entendido» un aviso que le corresponde (o todos los que tiene sin leer). */
function aviso_leer(mixed $id, array $u): int {
    $us = (string) ($u['usuario'] ?? ''); $mios = array_column(avisos_mios($u)['avisos'], 'leido', 'id'); $n = 0;
    $ids = $id === 'todos' ? array_keys(array_filter($mios, fn($l) => !$l)) : [(int) $id];
    foreach ($ids as $i) {
        if (!array_key_exists($i, $mios)) throw new Fallo(404, 'No existe ese aviso');
        if ($mios[$i]) continue;
        q('INSERT IGNORE INTO wid_aviso_leido (aviso, usuario, ts) VALUES (?, ?, NOW())', [$i, $us]); $n++;
    }
    return $n;
}
function av_textos(array $d): array {
    $t = trim((string) ($d['titulo'] ?? '')); $x = trim((string) ($d['texto'] ?? ''));
    if ($t === '' || mb_strlen($t) > 140) throw new Fallo(422, 'Título: de 1 a 140 caracteres');
    if ($x === '' || mb_strlen($x) > 1500) throw new Fallo(422, 'Texto: de 1 a 1.500 caracteres');
    return [$t, $x];
}
/** Publica un aviso nuevo, cambia uno publicado o publica una alerta recibida (origen = id de la alerta). */
function aviso_guardar(?int $id, array $d, array $u): array {
    [$t, $x] = av_textos($d);
    $niv = (string) ($d['nivel'] ?? 'info'); if (!in_array($niv, AV_NIVEL, true)) throw new Fallo(422, 'Nivel: info o importante');
    $dt = (string) ($d['dest_tipo'] ?? 'todos'); if (!in_array($dt, AV_DEST, true)) throw new Fallo(422, 'Destinatario: todos, perfil, rol o usuario');
    $dv = $dt === 'todos' ? '' : trim((string) ($d['dest_valor'] ?? ''));
    if ($dt === 'perfil' && !fila('SELECT 1 FROM wid_perfil WHERE id = ?', [$dv])) throw new Fallo(422, 'Ese perfil no existe');
    if ($dt === 'rol' && !preg_match('/^[A-Z]{2}$/', $dv)) throw new Fallo(422, 'Rol no válido');
    if ($dt === 'usuario' && !fila('SELECT 1 FROM nucleo_usuario WHERE usuario = ?', [$dv])) throw new Fallo(422, 'Ese usuario no existe');
    $h = trim((string) ($d['hasta'] ?? '')); $h = $h === '' ? null : $h;
    if ($h !== null && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $h) || strtotime($h) === false)) throw new Fallo(422, 'Vencimiento: una fecha');
    $us = (string) ($u['usuario'] ?? '?');
    if ($id === null) {
        $or = isset($d['origen']) && $d['origen'] !== '' && $d['origen'] !== null ? (int) $d['origen'] : null;
        if ($or !== null && !fila("SELECT 1 FROM wid_aviso WHERE id = ? AND tipo = 'alerta' AND estado = 'pendiente'", [$or])) throw new Fallo(404, 'Esa alerta ya no está pendiente');
        q("INSERT INTO wid_aviso (tipo, estado, titulo, texto, nivel, dest_tipo, dest_valor, desde, hasta, autor, autor_nombre, origen) VALUES ('aviso', 'publicado', ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?)",
            [$t, $x, $niv, $dt, $dv, $h, $us, (string) ($u['nombre'] ?? ''), $or]);
        $id = (int) pdo()->lastInsertId();
        if ($or !== null) q("UPDATE wid_aviso SET estado = 'atendida', modificado = NOW(), modificado_por = ? WHERE id = ?", [$us, $or]);
        asentar('aviso.publicado', ['titulo' => $t, 'para' => $dt . ($dv !== '' ? ':' . $dv : ''), 'nivel' => $niv], (string) $id);
    } else {
        if (!fila("SELECT 1 FROM wid_aviso WHERE id = ? AND tipo = 'aviso' AND estado = 'publicado'", [$id])) throw new Fallo(404, 'No existe ese aviso');
        q('UPDATE wid_aviso SET titulo = ?, texto = ?, nivel = ?, dest_tipo = ?, dest_valor = ?, hasta = ?, modificado = NOW(), modificado_por = ? WHERE id = ?', [$t, $x, $niv, $dt, $dv, $h, $us, $id]);
        asentar('aviso.cambiado', ['titulo' => $t], (string) $id);
    }
    return vista_aviso(fila('SELECT * FROM wid_aviso WHERE id = ?', [$id]));
}
function aviso_retirar(int $id, array $u): void {
    if (!fila("SELECT 1 FROM wid_aviso WHERE id = ? AND tipo = 'aviso' AND estado = 'publicado'", [$id])) throw new Fallo(404, 'No existe ese aviso');
    q("UPDATE wid_aviso SET estado = 'retirado', modificado = NOW(), modificado_por = ? WHERE id = ?", [(string) ($u['usuario'] ?? '?'), $id]);
    asentar('aviso.retirado', [], (string) $id);
}
/** Alerta para quien administra los avisos: no la ve nadie más hasta que la publique. Hasta 5 pendientes por persona. */
function alerta_enviar(array $d, array $u): array {
    [$t, $x] = av_textos($d); $us = (string) ($u['usuario'] ?? '?');
    if ((int) valor("SELECT COUNT(*) FROM wid_aviso WHERE tipo = 'alerta' AND estado = 'pendiente' AND autor = ?", [$us]) >= 5) throw new Fallo(429, 'Ya tenés 5 alertas sin atender: esperá a que las vean');
    q("INSERT INTO wid_aviso (tipo, estado, titulo, texto, desde, autor, autor_nombre) VALUES ('alerta', 'pendiente', ?, ?, NOW(), ?, ?)", [$t, $x, $us, (string) ($u['nombre'] ?? '')]);
    $id = (int) pdo()->lastInsertId(); asentar('aviso.alerta', ['titulo' => $t], (string) $id);
    return ['id' => $id, 'titulo' => $t, 'estado' => 'pendiente'];
}
function alerta_descartar(int $id, array $u): void {
    if (!fila("SELECT 1 FROM wid_aviso WHERE id = ? AND tipo = 'alerta' AND estado = 'pendiente'", [$id])) throw new Fallo(404, 'Esa alerta ya no está pendiente');
    q("UPDATE wid_aviso SET estado = 'descartada', modificado = NOW(), modificado_por = ? WHERE id = ?", [(string) ($u['usuario'] ?? '?'), $id]);
    asentar('aviso.alerta_descartada', [], (string) $id);
}
/** Bandeja de quien administra los avisos: alertas pendientes, avisos publicados con sus lecturas y las listas para elegir destinatario. */
function avisos_bandeja(): array {
    $lec = array_column(filas('SELECT aviso, COUNT(*) n FROM wid_aviso_leido GROUP BY aviso'), 'n', 'aviso');
    return ['pendientes' => array_map(fn($a) => vista_aviso($a), filas("SELECT * FROM wid_aviso WHERE tipo = 'alerta' AND estado = 'pendiente' ORDER BY desde DESC LIMIT 100")),
        'publicados' => array_map(fn($a) => vista_aviso($a) + ['lecturas' => (int) ($lec[$a['id']] ?? 0), 'vencido' => $a['hasta'] !== null && $a['hasta'] < date('Y-m-d')], filas("SELECT * FROM wid_aviso WHERE tipo = 'aviso' AND estado = 'publicado' ORDER BY desde DESC LIMIT 200")),
        'listas' => ['perfiles' => filas('SELECT id, nombre FROM wid_perfil WHERE activo = 1 ORDER BY nombre'), 'roles' => array_column(filas('SELECT DISTINCT rol FROM nucleo_usuario WHERE activo = 1 ORDER BY rol'), 'rol'),
            'usuarios' => filas('SELECT usuario, nombre FROM nucleo_usuario WHERE activo = 1 ORDER BY nombre LIMIT 500')]];
}

// ------------------------------------------------------------------------------------------------ diseño del Resumen por perfil
/** Tableros del Resumen que no ve el perfil de quien mira (el administrador ve todos). */
function inicio_ocultos_de(array $u): array {
    if (($u['rol'] ?? '') === 'AD' && !array_key_exists('_perfil', $u)) return [];
    $pf = perfil_actual($u); if ($pf === '') return [];
    return json_decode((string) (valor('SELECT inicio FROM wid_perfil WHERE id = ? AND activo = 1', [$pf]) ?? ''), true) ?: [];
}
function inicio_guardar(string $perfil, array $d, array $u): array {
    if (!fila('SELECT 1 FROM wid_perfil WHERE id = ?', [$perfil])) throw new Fallo(404, 'No existe ese perfil');
    $l = array_slice(array_values(array_unique(array_filter(array_map('strval', (array) ($d['ocultos'] ?? [])), fn($x) => (bool) preg_match('/^[a-z0-9_.-]{1,60}$/', $x)))), 0, 60);
    q('UPDATE wid_perfil SET inicio = ?, modificado = NOW(), modificado_por = ? WHERE id = ?', [$l ? json_encode($l) : null, (string) ($u['usuario'] ?? '?'), $perfil]);
    asentar('perfil.inicio', ['ocultos' => $l], $perfil);
    return $l;
}
function inicio_perfiles(): array {
    return array_map(fn($p) => ['id' => $p['id'], 'nombre' => $p['nombre'], 'activo' => (int) $p['activo'], 'ocultos' => json_decode((string) ($p['inicio'] ?? ''), true) ?: []], filas('SELECT id, nombre, activo, inicio FROM wid_perfil ORDER BY nombre'));
}
