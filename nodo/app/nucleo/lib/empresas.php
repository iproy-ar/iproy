<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
/**
 * Configuración › Empresas (1.8.1). Empresas y áreas que ejecutan órdenes.
 *   · La empresa es una Organization del directorio PIM: código (no cambia), nombre y activa viven ahí y se escriben por su API.
 *   · «Histórica» = Organization inactiva: no se ofrece para asignar órdenes ni para elegir en Usuarios, pero sigue en los reportes.
 *   · El núcleo guarda lo que PIM no lleva (rubro, orden, notas) en nucleo_empresa. Cada cambio queda en el diario.
 *   · Áreas de auditoría: si está el módulo «auditoria», acá se marca en qué paneles trabaja cada empresa (puede ser más de uno).
 *   · Cantidad de órdenes y última: de la copia de consulta del módulo «reportes», si está.
 */
declare(strict_types=1);

namespace Nucleo;

const RX_EMPRESA = '/^[A-Za-z0-9._-]{2,40}$/';

function empresa_ns(): string {
    $pc = json_decode((string) @file_get_contents(dirname(dir_datos()) . '/pim/config.json'), true) ?: [];
    $ns = rtrim((string) ($pc['ns'] ?? 'https://iproy.com.ar/fhir'), '/');
    return $ns === 'https://iproy.com.ar/pim' ? 'https://iproy.com.ar/fhir' : $ns;
}
/** Organizations del directorio que no son el organismo. → [codigo => fila] */
function empresas_pim(): array {
    $r = pim('GET', 'Organization?_count=500', null, ['rol' => 'GM', 'timeout' => 10]);
    if (($r['http'] ?? 0) >= 400) throw new Fallo(502, 'El Servidor PIM no entregó el directorio de empresas');
    $l = [];
    foreach ((array) ($r['cuerpo']['entry'] ?? []) as $e) {
        $o = (array) ($e['resource'] ?? []);
        if (array_filter((array) ($o['meta']['profile'] ?? []), fn($p) => str_ends_with((string) $p, 'pim-organismo'))) continue;
        $cod = '';
        foreach ((array) ($o['identifier'] ?? []) as $i) if (str_ends_with((string) ($i['system'] ?? ''), '/sid/empresa')) $cod = (string) ($i['value'] ?? '');
        if ($cod === '') continue;
        $tipo = 'empresa';
        foreach ((array) ($o['type'] ?? []) as $t) foreach ((array) ($t['coding'] ?? []) as $c) if (($c['code'] ?? '') === 'dept') $tipo = 'area';
        $l[$cod] = ['id' => (string) ($o['id'] ?? ''), 'codigo' => $cod, 'nombre' => (string) ($o['name'] ?? $cod), 'activa' => ($o['active'] ?? true) !== false, 'tipo' => $tipo,
            'version' => (int) ($o['meta']['versionId'] ?? 1), '_res' => $o];
    }
    return $l;
}
/** Paneles de auditoría y las empresas marcadas en cada uno (módulo «auditoria»). → [def, [panel => [org_id…]]] */
function empresas_ambitos(): array {
    if (!modulo('auditoria')) return [[], []];
    incluir('auditoria');
    $def = \Modulos\Auditoria\PANELES; $m = [];
    foreach (array_keys($def) as $p) $m[$p] = \Modulos\Auditoria\areas($p);
    return [$def, $m];
}
/** Lista corta para los desplegables de cualquier pantalla (sin notas ni conteos). */
function empresas_corta(): array {
    $x = [];
    try { foreach (filas('SELECT codigo, rubro, orden FROM nucleo_empresa') as $r) $x[$r['codigo']] = $r; } catch (\Throwable) { /* migración pendiente */ }
    $l = array_map(fn($e) => ['id' => $e['id'], 'codigo' => $e['codigo'], 'nombre' => $e['nombre'], 'activa' => $e['activa'], 'tipo' => $e['tipo'],
        'rubro' => (string) ($x[$e['codigo']]['rubro'] ?? ''), 'orden' => (int) ($x[$e['codigo']]['orden'] ?? 100)], array_values(empresas_pim()));
    usort($l, fn($a, $b) => [$b['activa'], $a['orden'], mb_strtolower($a['nombre'])] <=> [$a['activa'], $b['orden'], mb_strtolower($b['nombre'])]);
    return $l;
}
function empresas_lista(): array {
    $pim = empresas_pim();
    $x = []; foreach (filas('SELECT * FROM nucleo_empresa') as $r) $x[$r['codigo']] = $r;
    [$def, $amb] = empresas_ambitos();
    $cnt = [];
    if (modulo('reportes')) try { foreach (filas('SELECT org_id, COUNT(*) n, MAX(creada) u FROM rep_orden WHERE org_id IS NOT NULL GROUP BY org_id') as $r) $cnt[$r['org_id']] = $r; } catch (\Throwable) { }
    $us = [];
    foreach (filas("SELECT organizacion o, COUNT(*) n FROM nucleo_usuario WHERE organizacion IS NOT NULL AND organizacion <> '' AND activo = 1 GROUP BY organizacion") as $r) $us[(string) $r['o']] = (int) $r['n'];
    $l = [];
    foreach ($pim as $cod => $e) {
        $l[] = ['id' => $e['id'], 'codigo' => $cod, 'nombre' => $e['nombre'], 'activa' => $e['activa'], 'tipo' => $e['tipo'],
            'rubro' => (string) ($x[$cod]['rubro'] ?? ''), 'orden' => (int) ($x[$cod]['orden'] ?? 100), 'notas' => (string) ($x[$cod]['notas'] ?? ''),
            'ambitos' => array_values(array_filter(array_keys($def), fn($p) => in_array($e['id'], $amb[$p], true))),
            'ordenes' => (int) ($cnt[$e['id']]['n'] ?? 0), 'ultima' => isset($cnt[$e['id']]['u']) ? substr((string) $cnt[$e['id']]['u'], 0, 10) : null, 'usuarios' => $us[$cod] ?? 0,
            'modificado' => $x[$cod]['modificado'] ?? null, 'por' => $x[$cod]['modificado_por'] ?? null];
        unset($us[$cod]);
    }
    usort($l, fn($a, $b) => [$b['activa'], $a['orden'], mb_strtolower($a['nombre'])] <=> [$a['activa'], $b['orden'], mb_strtolower($b['nombre'])]);
    $sin = []; foreach ($us as $cod => $n) $sin[] = ['codigo' => $cod, 'usuarios' => $n];
    $rubros = array_values(array_unique(array_filter(array_column($l, 'rubro'), 'strlen'))); sort($rubros, SORT_LOCALE_STRING);
    return ['empresas' => $l, 'rubros' => $rubros, 'sin_registrar' => $sin, 'ambitos_def' => (object) $def,
        'ambitos_abiertos' => array_values(array_filter(array_keys($def), fn($p) => !$amb[$p])), 'con_ordenes' => (bool) modulo('reportes')];
}
function empresa_txt(mixed $v, int $max): string { return mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $v)), 0, $max); }

function empresa_guardar(array $d, bool $nueva, array $u): array {
    $cod = trim((string) ($d['codigo'] ?? ''));
    if (!preg_match(RX_EMPRESA, $cod)) throw new Fallo(422, 'Código: de 2 a 40 caracteres (letras, números, punto, guion y guion bajo), sin espacios');
    $pim = empresas_pim(); $ya = $pim[$cod] ?? null;
    if ($nueva && $ya) throw new Fallo(409, "Ya existe una empresa con el código «{$cod}»");
    if (!$nueva && !$ya) throw new Fallo(404, "No existe la empresa «{$cod}»");
    $x = fila('SELECT rubro, orden, notas FROM nucleo_empresa WHERE codigo = ?', [$cod]) ?? ['rubro' => '', 'orden' => 100, 'notas' => ''];
    [$def, $amb] = empresas_ambitos();
    $antes = $ya ? ['nombre' => $ya['nombre'], 'activa' => $ya['activa'], 'rubro' => (string) $x['rubro'], 'orden' => (int) $x['orden'], 'notas' => (string) $x['notas'],
        'ambitos' => array_values(array_filter(array_keys($def), fn($p) => in_array($ya['id'], $amb[$p], true)))] : null;
    $nombre = empresa_txt($d['nombre'] ?? ($ya['nombre'] ?? ''), 120) ?: $cod;
    $activa = array_key_exists('activa', $d) ? (bool) $d['activa'] : ($ya['activa'] ?? true);
    $tipo = $ya['tipo'] ?? ((string) ($d['tipo'] ?? 'empresa') === 'area' ? 'area' : 'empresa');
    $desp = ['nombre' => $nombre, 'activa' => $activa,
        'rubro' => array_key_exists('rubro', $d) ? empresa_txt($d['rubro'], 60) : (string) $x['rubro'],
        'orden' => array_key_exists('orden', $d) ? max(0, min(9999, (int) $d['orden'])) : (int) $x['orden'],
        'notas' => array_key_exists('notas', $d) ? empresa_txt($d['notas'], 300) : (string) $x['notas'],
        'ambitos' => array_key_exists('ambitos', $d) && $def ? array_values(array_filter(array_keys($def), fn($p) => in_array($p, (array) $d['ambitos'], true))) : ($antes['ambitos'] ?? [])];
    if ($antes !== null && $antes == $desp) return ['mensaje' => 'Sin cambios.'] + empresas_lista();

    // 1) el directorio PIM: alta, o cambio de nombre / activa
    if (!$ya) {
        $c = pim('POST', 'Organization', ['resourceType' => 'Organization', 'identifier' => [['system' => empresa_ns() . '/sid/empresa', 'value' => $cod]], 'name' => $nombre, 'active' => $activa,
            'type' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/organization-type', 'code' => $tipo === 'area' ? 'dept' : 'bus']]]]], ['rol' => 'GM']);
        if ($c['http'] >= 400) throw new Fallo(502, 'El Servidor PIM no aceptó la empresa: ' . ($c['cuerpo']['issue'][0]['diagnostics'] ?? "HTTP {$c['http']}"));
        $id = (string) ($c['cuerpo']['id'] ?? '');
    } else {
        $id = $ya['id'];
        if ($ya['nombre'] !== $nombre || $ya['activa'] !== $activa) {
            $res = $ya['_res']; unset($res['meta']); $res['name'] = $nombre; $res['active'] = $activa;
            $c = pim('PUT', 'Organization/' . $id, $res, ['rol' => 'GM', 'if_match' => 'W/"' . $ya['version'] . '"']);
            if ($c['http'] >= 400) throw new Fallo($c['http'] === 412 ? 409 : 502, 'El Servidor PIM no aceptó el cambio: ' . ($c['cuerpo']['issue'][0]['diagnostics'] ?? "HTTP {$c['http']}"));
        }
    }
    // 2) lo propio del núcleo
    q('INSERT INTO nucleo_empresa (codigo, rubro, orden, notas, modificado, modificado_por) VALUES (?,?,?,?,NOW(),?)
       ON DUPLICATE KEY UPDATE rubro = VALUES(rubro), orden = VALUES(orden), notas = VALUES(notas), modificado = VALUES(modificado), modificado_por = VALUES(modificado_por)',
      [$cod, $desp['rubro'], $desp['orden'], $desp['notas'], (string) ($u['usuario'] ?? '?')]);
    // 3) áreas de auditoría (cada panel guarda su lista de empresas)
    if ($def && $id !== '' && $desp['ambitos'] !== ($antes['ambitos'] ?? [])) {
        foreach (array_keys($def) as $p) {
            $tiene = in_array($id, $amb[$p], true); $quiere = in_array($p, $desp['ambitos'], true);
            if ($tiene !== $quiere) \Modulos\Auditoria\guardar_areas($p, $quiere ? [...$amb[$p], $id] : array_values(array_diff($amb[$p], [$id])), $u);
        }
    }
    asentar('empresa.guardada', ['accion' => $antes ? 'cambio' : 'alta', 'antes' => $antes, 'despues' => $desp], $cod);
    return ['mensaje' => ($antes ? 'Guardado: ' : 'Registrada: ') . $nombre . ($activa ? '' : ' (histórica)')] + empresas_lista();
}
function empresas_historial(string $cod = ''): array {
    $r = $cod !== '' ? filas("SELECT ts, actor, objeto, detalle FROM nucleo_diario WHERE tipo = 'empresa.guardada' AND objeto = ? ORDER BY id DESC LIMIT 50", [$cod])
                     : filas("SELECT ts, actor, objeto, detalle FROM nucleo_diario WHERE tipo = 'empresa.guardada' ORDER BY id DESC LIMIT 50");
    return array_map(function ($x) { $d = json_decode((string) $x['detalle'], true) ?: [];
        return ['ts' => substr((string) $x['ts'], 0, 16), 'codigo' => $x['objeto'], 'por' => $x['actor'], 'accion' => $d['accion'] ?? 'cambio', 'antes' => $d['antes'] ?? null, 'despues' => $d['despues'] ?? null]; }, $r);
}
