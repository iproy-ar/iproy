<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
declare(strict_types=1);

namespace Modulos\PedidosRed;

use Nucleo\Fallo;
use function Nucleo\{q, fila, filas, valor, asentar, pdo, rpc, rpc_estado, vinculo, vigente, nodo};

const PRIORIDADES = ['routine' => 'Normal', 'urgent' => 'Urgente', 'asap' => 'Lo antes posible', 'stat' => 'Inmediata'];
/** Estados PIM de la orden que ya no cambian: el seguimiento deja de consultar. */
const FINALES = ['finalizada', 'cerrada', 'rechazada', 'anulada', 'cancelada'];

/** Vínculos activos de la colmena a los que se les puede pedir (este nodo no sabe qué rol le dio el otro: si no es SO, el otro responde 403). */
function nodos(): array {
    return array_map(fn($v) => ['par' => $v['par'], 'nombre' => $v['nombre'], 'via' => $v['via'], 'ultimo_contacto' => $v['ultimo_contacto']],
        array_values(array_filter(filas("SELECT * FROM nucleo_vinculo WHERE estado = 'activo' ORDER BY nombre"), fn($v) => vigente($v))));
}
function exigir_par(string $par): array {
    $v = vinculo($par) ?? throw new Fallo(404, "No hay vínculo con $par");
    if (!vigente($v)) throw new Fallo(409, "El vínculo con {$v['par']} no está activo");
    return $v;
}
/** Texto del error que devolvió el otro nodo, en castellano llano. */
function motivo_remoto(array $r): string {
    $c = $r['respuesta']['cuerpo'] ?? [];
    $d = $c['issue'][0]['diagnostics'] ?? ($c['error'] ?? ($c['mensaje'] ?? ''));
    if ((int) ($r['http'] ?? 0) === 403) return 'El otro nodo no le dio a este el rol SO (solicitante): pedile a su administrador que lo cambie en Colmena' . ($d ? " ($d)" : '');
    return $d !== '' ? (string) $d : 'HTTP ' . ($r['http'] ?? '?');
}

/** Minúsculas y sin acentos (para buscar «autoclave» en «Sala de Autoclaves»). */
function plano(string $s): string {
    $s = mb_strtolower(trim($s));
    if (class_exists('Normalizer') && is_string($n = \Normalizer::normalize($s, \Normalizer::FORM_D))) return (string) preg_replace('/\p{Mn}+/u', '', $n);
    return strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u']);
}
/** Palabras de una búsqueda (sin las cortas que no ayudan: «de», «la»…). Con «sala de autoclaves: limpieza» quedan sala, autoclaves, limpieza. */
function palabras(string $q): array {
    $l = preg_split('/[^\p{L}\p{N}\-\.\/]+/u', plano($q), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return array_values(array_unique(array_filter($l, fn($w) => mb_strlen($w) >= 3 || preg_match('/\d/', $w))));
}
function item_de_recurso(array $x): ?array {
    $t = $x['resourceType'] ?? ''; if (!in_array($t, ['Device', 'Location'], true) || in_array($x['status'] ?? '', ['inactive', 'entered-in-error', 'suspended'], true)) return null;
    $perf = implode(' ', (array) ($x['meta']['profile'] ?? []));
    $tipo = $t === 'Location' ? 'lugar' : (str_contains($perf, 'pim-sistema') ? 'sistema' : (str_contains($perf, 'pim-pma') ? 'equipo-medico' : 'activo'));
    $lug = $t === 'Location' ? ($x['partOf'] ?? []) : ($x['location'] ?? []);
    return ['ref' => "$t/" . ($x['id'] ?? ''), 'tipo' => $tipo, 'nombre' => (string) ($x['deviceName'][0]['name'] ?? ($x['name'] ?? '')), 'codigo' => $x['identifier'][0]['value'] ?? null,
            'lugar' => $lug['display'] ?? null, 'lugar_ref' => $lug['reference'] ?? null];
}
/** Clase para mostrar: lugar, instalación, equipo médico u otro activo. */
const TIPOS_ITEM = ['lugar' => 'lugar', 'sistema' => 'instalación', 'equipo-medico' => 'equipo médico', 'activo' => 'activo'];
/** Para la respuesta: tipo «equipo» o «lugar» (como en 1.0.0), clase_cod (lugar | sistema | activo | equipo-medico) y clase en palabras. */
function con_texto(array $i): array { $c = $i['tipo']; return ['tipo' => $c === 'lugar' ? 'lugar' : 'equipo', 'clase_cod' => $c, 'clase' => TIPOS_ITEM[$c] ?? $c] + $i; }

/**
 * Busca equipos e instalaciones EN VIVO en el otro nodo: el texto puede estar en cualquier parte del nombre (1.1.0: antes solo el
 * comienzo) y se busca cada palabra; quedan los que tienen todas. Se usa cuando todavía no se trajo la lista del nodo.
 */
function buscar(string $par, string $q): array {
    exigir_par($par); $q = trim($q); if (mb_strlen($q) < 2) throw new Fallo(422, 'Escribí al menos 2 letras del nombre o del código');
    $pal = palabras($q) ?: [plano($q)]; usort($pal, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));   // la palabra más larga filtra mejor en el otro nodo
    $l = []; $err = null;
    foreach (['Device?device-name:contains=' . rawurlencode($pal[0]) . '&_count=60', 'Device?identifier=' . rawurlencode($q) . '&_count=10', 'Location?name:contains=' . rawurlencode($pal[0]) . '&_count=40'] as $ruta) {
        $r = rpc($par, 'GET', $ruta, null, null, 25);
        if ($r['estado'] !== 'respondido') { $err = $r['estado'] === 'en-cola' ? 'No hay camino al otro nodo ahora: el pedido quedó en la cola de salida' : 'El otro nodo todavía no respondió (hub): probá de nuevo en unos segundos'; break; }
        if ((int) $r['http'] >= 300) { $err = motivo_remoto($r); break; }
        foreach ($r['respuesta']['cuerpo']['entry'] ?? [] as $e) {
            $i = item_de_recurso((array) ($e['resource'] ?? [])); if (!$i || isset($l[$i['ref']])) continue;
            $txt = plano($i['nombre'] . ' ' . ($i['codigo'] ?? '') . ' ' . ($i['lugar'] ?? ''));
            if (!str_contains($ruta, 'identifier=') && array_filter($pal, fn($w) => !str_contains($txt, $w))) continue;
            $l[$i['ref']] = con_texto($i);
        }
    }
    if ($err && !$l) throw new Fallo(502, $err);
    return array_values($l);
}

// ---------------------------------------------------------------- 1.1.0 · lista del otro nodo (para elegir sin saber los nombres)
const CAT_PAGINA = 400;      // items por pedido: entra holgado en un sobre del hub (512 kB)
const CAT_FHIR_PAGINA = 50;  // nodos sin Device/$catalogo: búsqueda FHIR paginada
const CAT_HORAS = 24;        // la lista se renueva sola una vez por día
function cat_estado(string $par): array {
    return fila('SELECT * FROM red_catalogo_estado WHERE par = ?', [$par]) ?? ['par' => $par, 'estado' => 'vacio', 'modo' => 'catalogo', 'fase' => 'Location', 'tanda' => 0, 'desde' => 0,
        'total' => null, 'lugares' => null, 'equipos' => null, 'rpc' => null, 'error' => null, 'iniciado' => null, 'terminado' => null];
}
function cat_guardar(array $e): void {
    $k = ['par', 'estado', 'modo', 'fase', 'tanda', 'desde', 'total', 'lugares', 'equipos', 'rpc', 'error', 'iniciado', 'terminado'];
    q('REPLACE INTO red_catalogo_estado (' . implode(',', $k) . ') VALUES (' . implode(',', array_fill(0, count($k), '?')) . ')', array_map(fn($c) => $e[$c] ?? null, $k));
}
function cat_publico(array $e): array {
    $n = (int) valor('SELECT COUNT(*) FROM red_catalogo WHERE par = ?', [$e['par']]);
    return ['estado' => $e['estado'], 'elementos' => $n, 'lugares' => (int) valor("SELECT COUNT(*) FROM red_catalogo WHERE par = ? AND tipo = 'lugar'", [$e['par']]),
            'bajados' => $e['estado'] === 'bajando' ? (int) valor('SELECT COUNT(*) FROM red_catalogo WHERE par = ? AND tanda = ?', [$e['par'], $e['tanda']]) : null,
            'total' => $e['total'] !== null ? (int) $e['total'] : null, 'error' => $e['error'],
            'actualizado' => $e['terminado'] ? date('c', strtotime((string) $e['terminado'])) : null, 'iniciado' => $e['iniciado'] ? date('c', strtotime((string) $e['iniciado'])) : null];
}
/** Empieza una tanda nueva. Si ya hay una en curso se respeta mientras sea reciente ($reciente s): la que pide una persona (20 s) descarta
 *  una tanda vieja que todavía espera una respuesta, para no terminar con lo que el otro nodo tenía minutos atrás. */
function cat_empezar(string $par, int $reciente = 1800): array {
    $e = cat_estado($par);
    if ($e['estado'] === 'bajando' && $e['iniciado'] && strtotime((string) $e['iniciado']) > time() - $reciente) return $e;   // ya está bajando
    $e = array_merge($e, ['estado' => 'bajando', 'modo' => 'catalogo', 'fase' => 'Location', 'tanda' => (int) $e['tanda'] + 1, 'desde' => 0, 'total' => null, 'rpc' => null, 'error' => null, 'iniciado' => date('Y-m-d H:i:s')]);
    cat_guardar($e); return $e;
}
function cat_meter(string $par, int $tanda, array $items): void {
    foreach (array_chunk($items, 200) as $lote) {
        $v = []; $a = [];
        foreach ($lote as $i) { $v[] = '(?,?,?,?,?,?,?,?,?)';
            array_push($a, $par, mb_substr($i['ref'], 0, 100), $i['tipo'], mb_substr($i['nombre'] ?: $i['ref'], 0, 200), $i['codigo'] !== null ? mb_substr((string) $i['codigo'], 0, 80) : null,
                $i['lugar'] !== null ? mb_substr((string) $i['lugar'], 0, 200) : null, $i['lugar_ref'] !== null ? mb_substr((string) $i['lugar_ref'], 0, 100) : null,
                mb_substr(plano($i['nombre'] . ' ' . ($i['codigo'] ?? '') . ' ' . ($i['lugar'] ?? '') . ' ' . (TIPOS_ITEM[$i['tipo']] ?? '')), 0, 600), $tanda); }
        q('INSERT INTO red_catalogo (par, ref, tipo, nombre, codigo, lugar, lugar_ref, buscable, tanda) VALUES ' . implode(',', $v) . '
           ON DUPLICATE KEY UPDATE tipo = VALUES(tipo), nombre = VALUES(nombre), codigo = VALUES(codigo), lugar = VALUES(lugar), lugar_ref = VALUES(lugar_ref), buscable = VALUES(buscable), tanda = VALUES(tanda)', $a);
    }
}
/** Un paso: lee la respuesta del pedido anterior (si llegó), guarda lo recibido y manda el siguiente. Devuelve el estado. $esperar: segundos por pedido. */
function cat_paso(string $par, int $esperar = 0): array {
    $e = cat_estado($par); if ($e['estado'] !== 'bajando') return $e;
    $fin = function (array $e) use ($par): array {
        q('DELETE FROM red_catalogo WHERE par = ? AND tanda <> ?', [$par, $e['tanda']]);       // lo que el otro nodo ya no tiene
        $e = array_merge($e, ['estado' => 'listo', 'rpc' => null, 'terminado' => date('Y-m-d H:i:s')]); cat_guardar($e);
        asentar('pedidos_red.catalogo', ['par' => $par, 'elementos' => (int) valor('SELECT COUNT(*) FROM red_catalogo WHERE par = ?', [$par]), 'modo' => $e['modo']], $par);
        return $e; };
    if ($e['rpc']) {
        $r = rpc_estado((string) $e['rpc']);
        if (!$r || in_array($r['estado'], ['vencido', 'anulado', 'error'], true)) { $e['estado'] = 'error'; $e['error'] = 'El pedido de la lista no llegó al otro nodo (' . ($r['estado'] ?? 'perdido') . ')'; $e['rpc'] = null; cat_guardar($e); return $e; }
        if ($r['estado'] !== 'respondido') return $e;                                         // todavía viaja (hub o cola)
        $http = (int) $r['http']; $c = (array) ($r['respuesta']['cuerpo'] ?? []); $e['rpc'] = null;
        if ($http >= 300) {
            if ($e['modo'] === 'catalogo' && in_array($http, [400, 404], true)) { $e = array_merge($e, ['modo' => 'fhir', 'fase' => 'Location', 'desde' => 0]); }   // nodo anterior a 1.8.1
            else { $e['estado'] = 'error'; $e['error'] = mb_substr(motivo_remoto($r), 0, 300); cat_guardar($e); return $e; }
        } elseif ($e['modo'] === 'catalogo') {
            $items = []; $tot = null;
            foreach ((array) ($c['parameter'] ?? []) as $p) {
                if (($p['name'] ?? '') === 'total') $tot = (int) $p['valueInteger'];
                elseif (($p['name'] ?? '') === 'lugares') $e['lugares'] = (int) $p['valueInteger'];
                elseif (($p['name'] ?? '') === 'equipos') $e['equipos'] = (int) $p['valueInteger'];
                elseif (($p['name'] ?? '') === 'item') { $x = []; foreach ((array) $p['part'] as $pp) $x[$pp['name']] = $pp['valueString'] ?? ($pp['valueCode'] ?? null);
                    if (!empty($x['ref']) && preg_match('#^(Device|Location)/[A-Za-z0-9\-\.]{1,64}$#', (string) $x['ref']))
                        $items[] = ['ref' => $x['ref'], 'tipo' => isset(TIPOS_ITEM[$x['tipo'] ?? '']) ? $x['tipo'] : 'activo', 'nombre' => (string) ($x['nombre'] ?? ''), 'codigo' => $x['codigo'] ?? null, 'lugar' => $x['lugar'] ?? null, 'lugar_ref' => $x['lugarRef'] ?? null]; }
            }
            cat_meter($par, (int) $e['tanda'], $items); $e['total'] = $tot; $e['desde'] = (int) $e['desde'] + count($items);
            if (!$items || ($tot !== null && $e['desde'] >= $tot)) return $fin($e);
        } else {
            $items = []; foreach ((array) ($c['entry'] ?? []) as $x) if ($i = item_de_recurso((array) ($x['resource'] ?? []))) $items[] = $i;
            cat_meter($par, (int) $e['tanda'], $items);
            $sig = (bool) array_filter((array) ($c['link'] ?? []), fn($k) => ($k['relation'] ?? '') === 'next');
            if ($sig) $e['desde'] = (int) $e['desde'] + CAT_FHIR_PAGINA;
            elseif ($e['fase'] === 'Location') { $e['fase'] = 'Device'; $e['desde'] = 0; }
            else return $fin($e);
        }
    }
    $ruta = $e['modo'] === 'catalogo' ? 'Device/$catalogo?_count=' . CAT_PAGINA . '&_offset=' . (int) $e['desde']
        : ($e['fase'] === 'Location' ? 'Location?status=active' : 'Device?status=active') . '&_count=' . CAT_FHIR_PAGINA . '&_offset=' . (int) $e['desde'];
    try { $r = rpc($par, 'GET', $ruta, null, null, $esperar); $e['rpc'] = $r['id']; }
    catch (\Throwable $x) { $e['estado'] = 'error'; $e['error'] = mb_substr($x->getMessage(), 0, 300); }
    cat_guardar($e);
    return $e;
}
/** Baja la lista durante hasta $segundos (por la intranet alcanza para miles de items; por el hub sigue la tarea). */
function cat_bajar(string $par, int $segundos = 40, bool $empezar = false): array {
    exigir_par($par); $t0 = time();
    $e = $empezar ? cat_empezar($par, 20) : cat_estado($par);
    while ($e['estado'] === 'bajando' && time() - $t0 < $segundos) {
        $antes = [$e['rpc'], $e['desde'], $e['fase'], $e['modo']];
        $e = cat_paso($par, max(1, min(20, $segundos - (time() - $t0))));
        if ($e['estado'] === 'bajando' && $e['rpc'] && [$e['rpc'], $e['desde'], $e['fase'], $e['modo']] === $antes) break;   // sigue viajando: lo trae la tarea
    }
    return cat_publico(cat_estado($par));
}
/** Tarea: termina las listas a medio bajar y renueva una vez por día las de todos los vínculos activos. */
function catalogo_tarea(): array {
    $c = ['listos' => 0, 'bajando' => 0, 'errores' => 0]; $t0 = time();
    foreach (nodos() as $n) {
        if (time() - $t0 > 45) break;
        $e = cat_estado($n['par']);
        $vieja = !$e['terminado'] || strtotime((string) $e['terminado']) < time() - CAT_HORAS * 3600;
        $reintentar = $e['estado'] === 'error' && (!$e['iniciado'] || strtotime((string) $e['iniciado']) < time() - 6 * 3600);
        try { if ($e['estado'] !== 'bajando' && ($vieja && $e['estado'] !== 'error' || $reintentar)) cat_empezar($n['par']);
              $p = cat_estado($n['par'])['estado'] === 'bajando' ? cat_bajar($n['par'], 20) : cat_publico($e); }
        catch (\Throwable) { $c['errores']++; continue; }
        $c[$p['estado'] === 'listo' ? 'listos' : ($p['estado'] === 'error' ? 'errores' : 'bajando')]++;
    }
    return $c;
}
/** Busca en la lista guardada: cada palabra en cualquier parte del nombre, el código, el lugar o la clase. Filtros: lugar (ref) y tipo. */
function catalogo(string $par, string $q, string $lugar = '', string $tipo = '', int $limite = 60): array {
    $v = exigir_par($par); $limite = max(1, min(300, $limite));
    $w = ['par = ?']; $a = [$v['par']];
    foreach (palabras($q) ?: (mb_strlen(trim($q)) >= 1 ? [plano($q)] : []) as $p) { $w[] = 'buscable LIKE ?'; $a[] = '%' . addcslashes($p, '%_\\') . '%'; }
    if ($lugar !== '') { $w[] = '(lugar_ref = ? OR ref = ?)'; $a[] = $lugar; $a[] = $lugar; }
    if ($tipo !== '' && isset(TIPOS_ITEM[$tipo])) { $w[] = 'tipo = ?'; $a[] = $tipo; }
    $where = implode(' AND ', $w);
    $n = (int) valor("SELECT COUNT(*) FROM red_catalogo WHERE $where", $a);
    $l = filas("SELECT ref, tipo, nombre, codigo, lugar, lugar_ref FROM red_catalogo WHERE $where ORDER BY tipo = 'lugar' DESC, nombre LIMIT $limite", $a);
    $parcial = false;
    // nada tiene TODAS las palabras (p. ej. se escribió también el trabajo: «sala de autoclaves: limpieza profunda»): los que tienen más
    if (!$n && count($pal = palabras($q)) > 1) {
        $w2 = array_values(array_filter($w, fn($c) => $c !== 'buscable LIKE ?')); $a2 = [$v['par']];
        if ($lugar !== '') array_push($a2, $lugar, $lugar); if ($tipo !== '' && isset(TIPOS_ITEM[$tipo])) $a2[] = $tipo;
        $sc = implode(' + ', array_fill(0, count($pal), '(buscable LIKE ?)')); $ap = array_map(fn($p) => '%' . addcslashes($p, '%_\\') . '%', $pal);
        $wh = implode(' AND ', $w2);
        $n = (int) valor("SELECT COUNT(*) FROM red_catalogo WHERE $wh AND ($sc) > 0", array_merge($a2, $ap));
        $l = filas("SELECT ref, tipo, nombre, codigo, lugar, lugar_ref, ($sc) AS puntos FROM red_catalogo WHERE $wh AND ($sc) > 0 ORDER BY puntos DESC, tipo = 'lugar' DESC, nombre LIMIT $limite", array_merge($ap, $a2, $ap));
        $l = array_map(function ($x) { unset($x['puntos']); return $x; }, $l); $parcial = $n > 0;
    }
    return ['catalogo' => cat_publico(cat_estado($v['par'])), 'coincidencias' => $n, 'parcial' => $parcial, 'resultados' => array_map('Modulos\PedidosRed\con_texto', $l)];
}
/** Lugares del otro nodo con cuántos equipos e instalaciones tiene cada uno (para recorrer la lista por lugar). */
function lugares(string $par): array {
    $v = exigir_par($par);
    return filas("SELECT c.ref, c.nombre, c.codigo, c.lugar AS dentro_de, (SELECT COUNT(*) FROM red_catalogo d WHERE d.par = c.par AND d.lugar_ref = c.ref AND d.tipo <> 'lugar') AS equipos
                  FROM red_catalogo c WHERE c.par = ? AND c.tipo = 'lugar' ORDER BY c.nombre LIMIT 3000", [$v['par']]);
}
/** Últimas órdenes de un equipo o lugar en el otro nodo (consulta; con el rol que el otro nodo le dio a este). */
function historial(string $par, string $ref): array {
    exigir_par($par);
    if (!preg_match('#^(Device|Location)/[A-Za-z0-9\-\.]{1,64}$#', $ref)) throw new Fallo(422, 'Elegí un equipo o lugar del otro nodo');
    $r = rpc($par, 'GET', (str_starts_with($ref, 'Device/') ? 'Task?focus=' : 'Task?location=') . rawurlencode($ref) . '&_count=15&_sort=-_lastUpdated', null, null, 25);
    if ($r['estado'] !== 'respondido') throw new Fallo(502, 'El otro nodo todavía no respondió: probá de nuevo en unos segundos');
    if ((int) $r['http'] >= 300) throw new Fallo(502, motivo_remoto($r));
    asentar('pedidos_red.consulta', ['par' => $par, 'ref' => $ref], $par);
    return array_map(fn($e) => ['numero' => $e['resource']['identifier'][0]['value'] ?? '', 'estado' => $e['resource']['businessStatus']['coding'][0]['code'] ?? ($e['resource']['status'] ?? ''),
        'prioridad' => $e['resource']['priority'] ?? '', 'creada' => $e['resource']['authoredOn'] ?? null, 'que' => $e['resource']['code']['text'] ?? ($e['resource']['code']['coding'][0]['display'] ?? ''),
        'responsable' => $e['resource']['owner']['display'] ?? ''], (array) ($r['respuesta']['cuerpo']['entry'] ?? []));
}

/** Crea el pedido en el otro nodo (ServiceRequest; el Servidor PIM del otro lado genera la orden y devuelve su referencia). */
function pedir(array $c, array $u): array {
    $par = strtoupper(trim((string) ($c['par'] ?? ''))); $v = exigir_par($par);
    $ref = trim((string) ($c['activo'] ?? '')); if (!preg_match('#^(Device|Location)/[A-Za-z0-9\-\.]{1,64}$#', $ref)) throw new Fallo(422, 'Elegí el equipo o la instalación del otro nodo');
    $det = trim((string) ($c['detalle'] ?? '')); if (mb_strlen($det) < 5) throw new Fallo(422, 'Describí el trabajo (al menos 5 letras)');
    $pr = (string) ($c['prioridad'] ?? 'routine'); if (!isset(PRIORIDADES[$pr])) throw new Fallo(422, 'prioridad: ' . implode(' | ', array_keys(PRIORIDADES)));
    $yo = nodo(); $quien = trim((string) ($u['nombre'] ?? '')) ?: (string) ($u['usuario'] ?? '');
    $sr = ['resourceType' => 'ServiceRequest', 'status' => 'active', 'intent' => 'order', 'priority' => $pr, 'subject' => ['reference' => $ref],
           'code' => ['text' => mb_substr('Pedido de ' . (($yo['nombre'] ?? '') ?: $yo['id']) . " ($quien): " . $det, 0, 200)],   // el Servidor PIM del otro lado pone como solicitante a este nodo (cliente de la colmena); quién lo pidió va en el texto
           'requester' => ['display' => mb_substr(($yo['nombre'] ?? $yo['id']) . ' · ' . $quien, 0, 200)],
           'note' => [['text' => mb_substr($det . "\n\nPedido por la colmena desde el nodo {$yo['id']} (" . ($yo['nombre'] ?? '') . ") por $quien.", 0, 3800)]]];
    q('INSERT INTO red_pedido (par, par_nombre, activo_ref, activo_nombre, activo_codigo, detalle, prioridad, creado_por) VALUES (?,?,?,?,?,?,?,?)',
      [$par, $v['nombre'], $ref, mb_substr(trim((string) ($c['activo_nombre'] ?? '')), 0, 200) ?: null, mb_substr(trim((string) ($c['activo_codigo'] ?? '')), 0, 80) ?: null, mb_substr($det, 0, 2000), $pr, (string) ($u['usuario'] ?? '')]);
    $id = (int) pdo()->lastInsertId();
    try { $r = rpc($par, 'POST', 'ServiceRequest', $sr, null, 25); }
    catch (\Throwable $e) { q("UPDATE red_pedido SET estado = 'error', error = ? WHERE id = ?", [mb_substr($e->getMessage(), 0, 300), $id]); throw $e; }
    q('UPDATE red_pedido SET rpc_alta = ? WHERE id = ?', [$r['id'], $id]);
    asentar('pedidos_red.pedido', ['par' => $par, 'activo' => $ref, 'estado_rpc' => $r['estado']], (string) $id);
    return actualizar($id);
}

/** Pone al día un pedido: completa la orden con la respuesta del alta y consulta su estado en el otro nodo. $consultar = false solo lee lo que ya llegó. */
function actualizar(int $id, bool $consultar = true): array {
    $p = pedido($id);
    if (!$p['task_id'] && $p['rpc_alta']) {
        $r = rpc_estado($p['rpc_alta']);
        if ($r && $r['estado'] === 'respondido') {
            if ((int) $r['http'] >= 300) { q("UPDATE red_pedido SET estado = 'rechazado', error = ? WHERE id = ?", [mb_substr(motivo_remoto($r), 0, 300), $id]); return pedido($id); }
            $cab = array_change_key_case((array) ($r['respuesta']['cab'] ?? [])); $task = substr((string) ($cab['x-pim-task'] ?? ''), 5);
            q("UPDATE red_pedido SET sr_id = ?, task_id = ?, estado = 'solicitada', error = NULL WHERE id = ?", [(string) ($r['respuesta']['cuerpo']['id'] ?? '') ?: null, $task ?: null, $id]);
        } elseif ($r && in_array($r['estado'], ['vencido', 'anulado', 'error'], true)) { q("UPDATE red_pedido SET estado = 'error', error = ? WHERE id = ?", ['El pedido no llegó al otro nodo (' . $r['estado'] . ')', $id]); return pedido($id); }
        else { q('UPDATE red_pedido SET estado = ? WHERE id = ?', [$r && $r['estado'] === 'en-cola' ? 'en-cola' : ($r && $r['via'] === 'hub' ? 'por-hub' : 'enviando'), $id]); return pedido($id); }
        $p = pedido($id);
    }
    if (!$p['task_id']) return $p;
    // respuesta de la última consulta (por el hub llega después)
    if ($p['rpc_consulta'] && ($r = rpc_estado($p['rpc_consulta'])) && $r['estado'] === 'respondido' && (int) $r['http'] < 300) aplicar_task($id, (array) ($r['respuesta']['cuerpo'] ?? []));
    $p = pedido($id);
    if ($consultar && !in_array($p['estado'], FINALES, true)) {
        try { $r = rpc($p['par'], 'GET', 'Task/' . $p['task_id'], null, null, 15); q('UPDATE red_pedido SET rpc_consulta = ?, consultado = NOW() WHERE id = ?', [$r['id'], $id]);
              if ($r['estado'] === 'respondido' && (int) $r['http'] < 300) aplicar_task($id, (array) ($r['respuesta']['cuerpo'] ?? [])); }
        catch (\Throwable $e) { q('UPDATE red_pedido SET error = ? WHERE id = ?', [mb_substr('No se pudo consultar: ' . $e->getMessage(), 0, 300), $id]); }
    }
    return pedido($id);
}
function aplicar_task(int $id, array $t): void {
    if (($t['resourceType'] ?? '') !== 'Task') return;
    $est = (string) ($t['businessStatus']['coding'][0]['code'] ?? ($t['status'] ?? ''));
    q('UPDATE red_pedido SET numero = COALESCE(?, numero), estado = ?, motivo = ?, responsable = ?, error = NULL WHERE id = ?',
      [$t['identifier'][0]['value'] ?? null, $est ?: 'solicitada', mb_substr((string) ($t['statusReason']['text'] ?? ''), 0, 300) ?: null,
       mb_substr((string) ($t['owner']['display'] ?? ''), 0, 200) ?: null, $id]);
}
function pedido(int $id): array { return fila('SELECT * FROM red_pedido WHERE id = ?', [$id]) ?? throw new Fallo(404, 'No existe ese pedido'); }
function pedidos(array $g): array {
    $w = []; $a = [];
    if (($v = strtoupper(trim((string) ($g['par'] ?? '')))) !== '') { $w[] = 'par = ?'; $a[] = $v; }
    if (($g['abiertos'] ?? '') === '1') $w[] = "estado NOT IN ('" . implode("','", FINALES) . "','rechazado','error')";
    return filas('SELECT * FROM red_pedido' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY creado DESC, id DESC LIMIT 300', $a);
}
/** Tarea periódica: pone al día los pedidos abiertos (los finalizados ya no se consultan). */
function seguimiento(): array {
    $n = 0; $err = 0;
    foreach (filas("SELECT id FROM red_pedido WHERE estado NOT IN ('" . implode("','", FINALES) . "','rechazado','error') AND creado > DATE_SUB(NOW(), INTERVAL 180 DAY) ORDER BY consultado IS NOT NULL, consultado LIMIT 40") as $p) {
        try { actualizar((int) $p['id']); $n++; } catch (\Throwable) { $err++; }
    }
    return ['revisados' => $n, 'errores' => $err];
}
