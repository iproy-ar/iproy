<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
/** Plugin «Servicios generales»: pedidos de traslados y suministros, movilidades y limpieza. */
declare(strict_types=1);

namespace Plugins\ServiciosGenerales;

use Nucleo\Fallo;
use function Nucleo\{fila, filas, q, pdo, asentar, publicar, puede, texto_corto};

const TIPOS = ['sum' => 'Traslados y Suministros', 'mov' => 'Movilidades', 'lim' => 'Limpieza'];
const ESTADOS = ['Solicitado', 'En curso', 'Cumplido', 'Rechazado', 'Cancelado'];
const PASOS = ['Solicitado' => ['En curso', 'Cumplido', 'Rechazado'], 'En curso' => ['Cumplido', 'Rechazado', 'Solicitado'], 'Cumplido' => [], 'Rechazado' => ['Solicitado'], 'Cancelado' => []];

function listas(array $cfg): array {
    $t = array_filter(TIPOS, fn($k) => !empty($cfg['tipos'][$k]), ARRAY_FILTER_USE_KEY);
    return ['tipos' => $t, 'categorias' => array_values((array) ($cfg['categorias'] ?? [])), 'destinos' => array_values((array) ($cfg['destinos'] ?? [])),
        'traslados' => array_values((array) ($cfg['traslados'] ?? [])), 'estados' => ESTADOS, 'pasos' => PASOS];
}
function gestiona(?array $u): bool { return puede('servicios_generales.gestionar', $u); }

function pedido(int $id, ?array $u): array {
    $p = fila('SELECT * FROM sg_pedido WHERE id = ?', [$id]) ?? throw new Fallo(404, 'No existe ese pedido');
    if (!gestiona($u) && $p['usuario'] !== ($u['usuario'] ?? '')) throw new Fallo(404, 'No existe ese pedido');
    return $p;
}
function lista(array $f, ?array $u): array {
    $w = ['1=1']; $a = [];
    if (!gestiona($u) || !empty($f['mios'])) { $w[] = 'usuario = ?'; $a[] = (string) ($u['usuario'] ?? ''); }
    foreach (['tipo', 'estado'] as $k) if (!empty($f[$k])) { $w[] = "$k = ?"; $a[] = (string) $f[$k]; }
    if (!empty($f['desde']) && preg_match('/^\d{4}-\d\d-\d\d$/', (string) $f['desde'])) { $w[] = 'creado >= ?'; $a[] = $f['desde'] . ' 00:00:00'; }
    if (!empty($f['hasta']) && preg_match('/^\d{4}-\d\d-\d\d$/', (string) $f['hasta'])) { $w[] = 'creado <= ?'; $a[] = $f['hasta'] . ' 23:59:59'; }
    return filas('SELECT * FROM sg_pedido WHERE ' . implode(' AND ', $w) . ' ORDER BY id DESC LIMIT 1000', $a);
}
function crear(array $d, array $cfg, ?array $u): array {
    $L = listas($cfg); $tipo = (string) ($d['tipo'] ?? '');
    if (!isset($L['tipos'][$tipo])) throw new Fallo(422, 'Elegí qué necesitás: ' . implode(', ', $L['tipos']));
    $t = fn(string $k, int $n) => texto_corto(trim((string) ($d[$k] ?? '')), $n);
    $f = ['tipo' => $tipo, 'servicio' => $t('servicio', 120) ?: (string) ($u['organizacion'] ?? ''), 'solicitante' => (string) ($u['nombre'] ?? $u['usuario'] ?? ''), 'usuario' => (string) ($u['usuario'] ?? ''),
        'categoria' => '', 'destino' => '', 'traslado' => '', 'dato' => $t('dato', 250), 'detalle' => $t('detalle', 2000), 'para' => null];
    if ($tipo === 'sum') {
        $f['categoria'] = $t('categoria', 120);
        if (!in_array($f['categoria'], $L['categorias'], true)) throw new Fallo(422, 'Elegí la categoría del pedido');
    }
    if ($tipo === 'mov') {
        $f['destino'] = $t('destino', 160); $f['traslado'] = $t('traslado', 60);
        if (!in_array($f['destino'], $L['destinos'], true)) throw new Fallo(422, 'Elegí el destino');
        if (!in_array($f['traslado'], $L['traslados'], true)) throw new Fallo(422, 'Elegí qué se traslada');
        $para = str_replace('T', ' ', (string) ($d['para'] ?? ''));
        if (!preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d/', $para) || strtotime($para) === false) throw new Fallo(422, 'Indicá el día y la hora de la movilidad');
        if (strtotime($para) < time() - 3600) throw new Fallo(422, 'La movilidad no puede ser para una fecha pasada');
        $f['para'] = date('Y-m-d H:i:s', strtotime($para));
    }
    if ($tipo !== 'mov' && $f['detalle'] === '') throw new Fallo(422, 'Contá qué necesitás en «Detalle»');
    pdo()->beginTransaction();
    try {
        q('INSERT INTO sg_pedido (numero, ' . implode(',', array_keys($f)) . ') VALUES (?,' . implode(',', array_fill(0, count($f), '?')) . ')', ['tmp-' . bin2hex(random_bytes(6)), ...array_values($f)]);
        $id = (int) pdo()->lastInsertId(); $num = 'SG-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
        q('UPDATE sg_pedido SET numero = ? WHERE id = ?', [$num, $id]);
        pdo()->commit();
    } catch (\Throwable $e) { pdo()->rollBack(); throw $e; }
    asentar('servicios_generales.pedido', ['tipo' => $tipo, 'servicio' => $f['servicio']], $num);
    publicar('servicios_generales/pedido', ['id' => $id, 'numero' => $num, 'tipo' => $tipo, 'tipo_texto' => TIPOS[$tipo], 'servicio' => $f['servicio'], 'solicitante' => $f['solicitante'], 'detalle' => $f['detalle']], 'servicios_generales');
    return pedido($id, $u);
}
function cambiar_estado(int $id, array $d, ?array $u): array {
    $p = pedido($id, $u); $e = (string) ($d['estado'] ?? '');
    if (!in_array($e, PASOS[$p['estado']] ?? [], true)) throw new Fallo(409, "De «{$p['estado']}» no se pasa a «{$e}»");
    $nota = texto_corto(trim((string) ($d['nota'] ?? '')), 500);
    if ($e === 'Rechazado' && $nota === '') throw new Fallo(422, 'Para rechazar un pedido hay que decir por qué');
    q('UPDATE sg_pedido SET estado = ?, nota = ?, gestor = ?, actualizado = NOW() WHERE id = ?', [$e, $nota, (string) ($u['usuario'] ?? ''), $id]);
    asentar('servicios_generales.estado', ['de' => $p['estado'], 'a' => $e, 'nota' => $nota], $p['numero']);
    publicar('servicios_generales/estado', ['id' => $id, 'numero' => $p['numero'], 'estado' => $e, 'nota' => $nota], 'servicios_generales');
    return pedido($id, $u);
}
function cancelar(int $id, ?array $u): array {
    $p = pedido($id, $u);
    if ($p['usuario'] !== ($u['usuario'] ?? '')) throw new Fallo(403, 'Solo quien hizo el pedido puede cancelarlo');
    if ($p['estado'] !== 'Solicitado') throw new Fallo(409, 'El pedido ya está en gestión: pedile a Servicios Generales que lo rechace');
    q("UPDATE sg_pedido SET estado = 'Cancelado', actualizado = NOW() WHERE id = ?", [$id]);
    asentar('servicios_generales.estado', ['de' => 'Solicitado', 'a' => 'Cancelado'], $p['numero']);
    return pedido($id, $u);
}
function resumen(?array $u): array {
    $r = ['Solicitado' => 0, 'En curso' => 0];
    foreach (filas("SELECT estado, COUNT(*) AS n FROM sg_pedido WHERE estado IN ('Solicitado','En curso') GROUP BY estado") as $f) $r[$f['estado']] = (int) $f['n'];
    $r['movilidades'] = filas("SELECT id, numero, destino, traslado, para, servicio, estado FROM sg_pedido WHERE tipo = 'mov' AND estado IN ('Solicitado','En curso') AND para >= CURDATE() ORDER BY para LIMIT 5");
    return $r;
}
