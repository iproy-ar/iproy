<?php
/**
 * iProy · Servidor PIM v1.1 · operaciones REST (lectura, búsqueda, alta, modificación, transición, historial) · 02-11-2026
 * Perfiles de integración implementados (PIM 0.9.4, Tabla 9-4) y transacciones (Tabla 9-3):
 *   PIM-INV  también ITI-90 (mCSD) para Organization y Location; ITI-91 con _history?_since
 *   PIM-REG  operación Device/$refes y rol RE
 *   PIM-EQM  lo traduce el módulo «mem» (PCD-15 → Device + DeviceMetric + Observation) usando esta API
 *   PIM-INV  Organization, Location, Device: leer, buscar; GM además da de alta y modifica (If-Match)
 *   PIM-SOL  POST ServiceRequest → crea la Task (orden) y la devuelve enlazada
 *   PIM-OT   Task: leer, buscar, PUT con If-Match y operación $transicion con la máquina de estados (Tabla 9-2)
 *   PIM-RSG  RiskAssessment (IRU explicado) y Group; la prioridad de la orden sale del IRU del activo
 *   PIM-TEL  POST Observation (o Bundle batch); fuera de rango → solicitud + orden automáticas
 *   PIM-FED  _history (por recurso y ?_since) y Provenance con huella encadenada
 */
declare(strict_types=1);

namespace IproyPim;

const RECURSOS = [
    'Organization'   => ['tabla' => 'pim_organizacion', 'fhir' => 'IproyPim\org_fhir',  'alta' => ['GM'],       'modif' => ['GM']],
    'Location'       => ['tabla' => 'pim_local',        'fhir' => 'IproyPim\loc_fhir',  'alta' => ['GM'],       'modif' => ['GM']],
    'Device'         => ['tabla' => 'pim_activo',       'fhir' => 'IproyPim\dev_fhir',  'alta' => ['GM'],       'modif' => ['GM']],
    'ServiceRequest' => ['tabla' => 'pim_solicitud',    'fhir' => 'IproyPim\sr_fhir',   'alta' => ['GM', 'SO'], 'modif' => []],
    'Task'           => ['tabla' => 'pim_orden',        'fhir' => 'IproyPim\task_fhir', 'alta' => [],           'modif' => ['GM', 'EJ']],
    'Observation'    => ['tabla' => 'pim_observacion',  'fhir' => 'IproyPim\obs_fhir',  'alta' => ['GM', 'FT'], 'modif' => []],
    'DeviceMetric'   => ['tabla' => 'pim_punto',        'fhir' => 'IproyPim\dm_fhir',   'alta' => [],           'modif' => []],
    'RiskAssessment' => ['tabla' => null, 'fhir' => null, 'alta' => [], 'modif' => []],
    'Group'          => ['tabla' => null, 'fhir' => null, 'alta' => [], 'modif' => []],
    'Provenance'     => ['tabla' => null, 'fhir' => null, 'alta' => [], 'modif' => []],
];

function cuerpo_json(): array {
    $raw = (string) file_get_contents('php://input');
    if (strlen($raw) > 1048576) throw new Fallo(413, 'too-costly', 'El cuerpo supera 1 MB');
    $j = json_decode($raw, true);
    if (!is_array($j)) throw new Fallo(400, 'structure', 'El cuerpo debe ser JSON FHIR válido');
    return normalizar_ns($j);
}
/** Interoperabilidad entre nodos con distinto espacio de nombres (p. ej. iproy.com.ar ↔ iproy.com.ar, Paso 105):
 *  toda URL que empiece con un ns_alias (extensiones, perfiles, CodeSystems, sid) se lee como si fuera del ns propio. */
function normalizar_ns(array $j): array {
    $propio = cfg()['ns']; $alias = array_values(array_filter(cfg()['ns_alias'], fn($a) => $a !== '' && $a !== $propio));
    $pref = $propio . '/StructureDefinition/';
    array_walk_recursive($j, function (&$v) use ($propio, $alias, $pref) {
        if (!is_string($v)) return;
        foreach ($alias as $a) if (str_starts_with($v, $a . '/')) { $v = $propio . substr($v, strlen($a)); break; }
        if (str_starts_with($v, $pref) && isset(ALIAS_SD[$n = substr($v, strlen($pref))])) $v = $pref . ALIAS_SD[$n];   // ids de la 0.9.1 y de la 1.0
    });
    return $j;
}
function exigir_rol(array $cli, array $roles, string $que): void {
    if (!in_array($cli['rol'], $roles, true)) throw new Fallo(403, 'forbidden', "El rol {$cli['rol']} no puede $que (roles permitidos: " . implode(', ', $roles) . ')');
}
/** Organización del cliente Ejecutor (empresa o área): solo ve y opera sus órdenes. */
function org_de_cliente(array $cli): ?string {
    if ($cli['rol'] !== 'EJ') return null;
    $cod = (string) ($cli['organizacion'] ?? '');
    $q = pdo()->prepare("SELECT id FROM pim_organizacion WHERE codigo = ? AND tipo IN ('empresa','area')"); $q->execute([$cod]);
    $id = $q->fetchColumn();
    if (!$id) throw new Fallo(403, 'forbidden', 'El cliente Ejecutor no tiene una organización válida asignada');
    return (string) $id;
}
function fila(string $tabla, string $id, bool $bloquear = false): ?array {
    $q = pdo()->prepare("SELECT * FROM $tabla WHERE id = ?" . ($bloquear ? ' FOR UPDATE' : '')); $q->execute([$id]);
    return $q->fetch() ?: null;
}
function cab_version(array $res): array {
    $c = [];
    if (isset($res['meta']['versionId'])) $c['ETag'] = 'W/"' . $res['meta']['versionId'] . '"';
    if (isset($res['meta']['lastUpdated'])) $c['Last-Modified'] = gmdate('D, d M Y H:i:s', strtotime($res['meta']['lastUpdated'])) . ' GMT';
    return $c;
}
function if_match(): ?int {
    $h = trim((string) ($_SERVER['HTTP_IF_MATCH'] ?? ''));
    if ($h === '') return null;
    if (!preg_match('/^(?:W\/)?"?(\d+)"?$/', $h, $m)) throw new Fallo(400, 'invalid', 'If-Match debe ser W/"<versión>"');
    return (int) $m[1];
}

// ================================================================== lectura
function leer(string $tipo, string $id, ?string $vid = null): never {
    $cli = exigir($tipo, 'r');
    if (!es_id($id)) throw new Fallo(400, 'invalid', 'ID con formato inválido');
    if ($vid !== null) {                                                       // vread
        $q = pdo()->prepare('SELECT contenido FROM pim_version WHERE recurso = ? AND id = ? AND version = ?'); $q->execute([$tipo, $id, (int) $vid]);
        $c = $q->fetchColumn(); if (!$c || !ej_ve($cli, $tipo, $id)) throw new Fallo(404, 'not-found', "$tipo/$id/_history/$vid no existe");
        $GLOBALS['iproy_pim_audit']['n'] = 1;
        responder(200, json_decode($c, true));
    }
    $res = match ($tipo) {
        'RiskAssessment' => ($a = fila('pim_activo', preg_replace('/-iru$/', '', $id))) ? riesgo_fhir($a) : null,
        'Group' => ($a = fila('pim_activo', preg_replace('/-g$/', '', $id))) ? grupo_fhir($a) : null,
        'Provenance' => null,
        'Location' => $id === estab_id() ? estab_fhir() : (($r = fila('pim_local', $id)) ? loc_fhir($r) : null),
        'DeviceMetric' => (function () use ($id) { completar_ids_punto(); return ($r = fila('pim_punto', $id)) ? dm_fhir($r) : null; })(),
        default => ($r = fila(RECURSOS[$tipo]['tabla'], $id)) ? (RECURSOS[$tipo]['fhir'])($r) : null,
    };
    if (!$res) throw new Fallo(404, 'not-found', "$tipo/$id no existe");
    restringir_ej($cli, $tipo, $res);
    $GLOBALS['iproy_pim_audit']['n'] = 1;
    responder(200, $res, MIME, cab_version($res));
}
/** El Ejecutor solo lee las órdenes de su organización y, desde la 1.6.2, las solicitudes que las originaron. */
function restringir_ej(array $cli, string $tipo, array $res): void {
    if (!ej_ve($cli, $tipo, (string) $res['id'])) throw new Fallo(404, 'not-found', "$tipo/{$res['id']} no existe");
}
function ej_ve(array $cli, string $tipo, string $id): bool {
    if ($cli['rol'] !== 'EJ' || !in_array($tipo, ['Task', 'ServiceRequest'], true)) return true;
    $q = pdo()->prepare('SELECT 1 FROM pim_orden WHERE ' . ($tipo === 'Task' ? 'id' : 'solicitud_id') . ' = ? AND responsable_id = ? LIMIT 1'); $q->execute([$id, org_de_cliente($cli)]);
    return (bool) $q->fetchColumn();
}

// ================================================================== búsqueda
const PARAMS = [
    'Organization'   => ['_id' => 'id', 'identifier' => 'codigo', 'name' => 'nombre', 'type' => 'tipo', 'partof' => 'parte_de', 'active' => 'activo'],
    'Location'       => ['_id' => 'id', 'identifier' => 'codigo', 'name' => 'nombre', 'status' => 'estado', 'partof' => 'parte_de',
                         'organization' => 'organization', 'type' => 'loc_tipo'],
    'Device'         => ['_id' => 'id', 'identifier' => 'codigo', 'device-name' => 'nombre', 'location' => 'local_id', 'type' => 'tipo_codigo',
                         'status' => 'estado', 'parent' => 'padre_id', 'manufacturer' => 'fabricante', 'categoria-alcance' => 'alcance'],
    'ServiceRequest' => ['_id' => 'id', 'identifier' => 'numero', 'status' => 'estado', 'priority' => 'prioridad', 'subject' => 'subject', 'authored' => 'autoria'],
    'Task'           => ['_id' => 'id', 'identifier' => 'numero', 'status' => 'estado', 'business-status' => 'estado_negocio', 'owner' => 'responsable_id',
                         'priority' => 'prioridad', 'location' => 'local_id', 'focus' => 'activo_id', 'based-on' => 'solicitud_id',
                         'authored-on' => 'autoria', 'modified' => 'actualizado', '_lastUpdated' => 'actualizado', 'code' => 'categoria_codigo',
                         'decision-prioridad' => 'decision_prioridad'],
    'Observation'    => ['_id' => 'id', 'device' => 'activo_id', 'code' => 'punto', 'date' => 'instante', 'interpretation' => 'interpretacion'],
    'DeviceMetric'   => ['_id' => 'id'],
];
const FECHAS = ['autoria', 'actualizado', 'instante'];
const REFERENCIAS = ['parte_de' => ['Organization', 'Location'], 'organization' => 'Organization', 'local_id' => 'Location', 'padre_id' => 'Device', 'responsable_id' => 'Organization',
                     'activo_id' => 'Device', 'solicitud_id' => 'ServiceRequest'];

function params(): array {
    $q = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) file_get_contents('php://input') : (string) ($_SERVER['QUERY_STRING'] ?? '');
    $l = [];
    foreach (explode('&', $q) as $par) { if ($par === '') continue; [$k, $v] = array_pad(explode('=', $par, 2), 2, ''); $l[] = [urldecode($k), urldecode($v)]; }
    return $l;
}

function buscar(string $tipo): never {
    $cli = exigir($tipo, 's');
    $ps = params();
    $max = (int) cfg()['max_count']; $count = (int) cfg()['count_def']; $offset = 0; $soloTotal = false; $sinTotal = false; $sort = null; $usados = [];
    $w = []; $a = [];
    if ($tipo === 'RiskAssessment' || $tipo === 'Provenance' || $tipo === 'Group') { buscar_especial($tipo, $ps, $cli); }
    if ($tipo === 'DeviceMetric') buscar_puntos($ps);
    $estab = $tipo === 'Location' ? incluir_establecimiento($ps) : false;
    foreach ($ps as [$k, $v]) {
        [$nombre, $mod] = array_pad(explode(':', $k, 2), 2, null);
        switch ($nombre) {
            case '_count': $count = max(0, min($max, (int) $v)); $usados[] = [$k, $v]; continue 2;
            case '_offset': $offset = max(0, (int) $v); continue 2;
            case '_summary': if ($v === 'count') { $soloTotal = true; $usados[] = [$k, $v]; } continue 2;
            case '_total': if ($v === 'none') { $sinTotal = true; $usados[] = [$k, $v]; } continue 2;
            case '_sort': $sort = $v; $usados[] = [$k, $v]; continue 2;
            case '_format': continue 2;
        }
        $col = PARAMS[$tipo][$nombre] ?? null;
        if ($col === null) continue;                                           // parámetro no soportado: se ignora (lenient)
        if ($mod !== null && !in_array($mod, ['exact', 'contains'], true) && !($mod === 'text' && $col === 'loc_tipo')) throw new Fallo(400, 'not-supported', "Modificador no soportado: $k");
        $usados[] = [$k, $v];
        $c = [];
        foreach (explode(',', $v) as $uno) {
            if (in_array($col, FECHAS, true)) {
                $f = fecha_param($uno);
                if ($f[0] === 'BETWEEN') { $c[] = "$col BETWEEN ? AND ?"; $a[] = $f[1]; $a[] = $f[2]; } else { $c[] = "$col {$f[0]} ?"; $a[] = $f[1]; }
            } elseif ($col === 'subject') {
                $t = tipo_ref($uno); $id = ref_id($uno, ['Location', 'Device'], 'subject');
                $c[] = $t === 'Device' ? 'activo_id = ?' : 'local_id = ?'; $a[] = $id;
            } elseif ($tipo === 'Observation' && $nombre === 'device' && tipo_ref($uno) === 'DeviceMetric') {
                completar_ids_punto(); $q0 = pdo()->prepare('SELECT activo_id, punto FROM pim_punto WHERE id = ?'); $q0->execute([ref_id($uno, 'DeviceMetric', 'device')]);
                $pp = $q0->fetch(); $c[] = $pp ? '(activo_id = ? AND punto = ?)' : '1 = 0'; if ($pp) { $a[] = $pp['activo_id']; $a[] = $pp['punto']; }
            } elseif ($col === 'organization') {                                // todos los locales son del organismo del nodo
                $c[] = ref_id($uno, 'Organization', $nombre) === org_organismo_id() ? '1 = 1' : '1 = 0';
            } elseif ($col === 'parte_de' && $tipo === 'Location' && ref_id($uno, 'Location', $nombre) === estab_id()) {
                $c[] = 'parte_de IS NULL';                                          // hijos directos del establecimiento
            } elseif (isset(REFERENCIAS[$col])) {
                $c[] = "$col = ?"; $a[] = ref_id($uno, REFERENCIAS[$col], $nombre);
            } elseif ($col === 'loc_tipo') {                                      // type: facility → solo el establecimiento; los locales llevan el tipo como texto
                // 1.6.2: la forma FHIR es type:text=Local; el texto sin modificador se sigue aceptando si no trae system (un token con system busca un código)
                [$sys, $val] = token($uno);
                $tf = ($mod === 'text' || $sys === null) ? array_search(mb_strtolower($val), array_map('mb_strtolower', TIPO_FISICO_ES), true) : false;
                $c[] = $tf !== false ? 'tipo_fisico = ?' : '1 = 0'; if ($tf !== false) $a[] = $tf;
            } elseif ($col === 'alcance') {
                $x = strtoupper($uno); $cods = array_keys(SISTEMA_ALCANCE, $x, true);
                $c[] = '(categoria_alcance = ?' . ($x === 'A' ? " OR (categoria_alcance IS NULL AND clase = 'equipo-medico')" : '')
                     . ($cods ? " OR (categoria_alcance IS NULL AND clase = 'sistema' AND tipo_codigo IN (" . implode(',', array_fill(0, count($cods), '?')) . '))' : '') . ')';
                $a[] = $x; array_push($a, ...$cods);
            } elseif ($col === 'activo') {
                $c[] = 'activo = ?'; $a[] = $uno === 'false' ? 0 : 1;
            } elseif ($nombre === 'identifier') {
                [$sys, $val] = token($uno);
                $colId = $tipo === 'Device' && $sys !== null ? (es_sistema($sys, 'eui64') ? 'eui64' : (es_sistema($sys, 'anmat-pm') ? 'anmat_pm' : $col)) : $col;
                if ($tipo === 'Device' && $colId === $col && con_sigla($val) !== $val) { $c[] = "($colId = ? OR $colId = ?)"; $a[] = $val; $a[] = con_sigla($val); }   // se encuentra con o sin la sigla del establecimiento
                else { $c[] = "$colId = ?"; $a[] = $colId === 'eui64' ? strtoupper($val) : $val; }
            } elseif (in_array($nombre, ['business-status', 'code', 'type', 'interpretation'], true) && !in_array($tipo, ['Organization', 'Location'], true)) {
                [, $val] = token($uno); $c[] = "$col = ?"; $a[] = $val;
            } elseif (in_array($nombre, ['name', 'device-name', 'manufacturer'], true)) {
                if ($mod === 'exact') { $c[] = "$col = ?"; $a[] = $uno; }
                else { $c[] = "$col LIKE ?"; $a[] = ($mod === 'contains' ? '%' : '') . addcslashes($uno, '%_') . '%'; }
            } elseif ($nombre === 'type' && $tipo === 'Organization') {
                [, $val] = token($uno); $c[] = 'tipo = ?'; $a[] = ['prov' => 'organismo', 'facility' => 'organismo', 'dept' => 'area', 'bus' => 'empresa'][$val] ?? $val;
            } else { $c[] = "$col = ?"; $a[] = $uno; }
        }
        if ($c) $w[] = '(' . implode(' OR ', $c) . ')';
    }
    if ($tipo === 'Task' && ($o = org_de_cliente($cli))) { $w[] = 'responsable_id = ?'; $a[] = $o; }
    if ($tipo === 'ServiceRequest' && ($o = org_de_cliente($cli))) { $w[] = 'id IN (SELECT solicitud_id FROM pim_orden WHERE responsable_id = ?)'; $a[] = $o; }
    $tabla = RECURSOS[$tipo]['tabla'];
    $where = $w ? ' WHERE ' . implode(' AND ', $w) : '';
    $q = pdo()->prepare("SELECT COUNT(*) FROM $tabla$where"); $q->execute($a);
    $total = (int) $q->fetchColumn();
    $lista = [];
    if (!$soloTotal && $count > 0) {
        $colFecha = ['Task' => 'autoria', 'ServiceRequest' => 'autoria', 'Observation' => 'instante'][$tipo] ?? 'actualizado';
        $orden = match ($sort) { '_lastUpdated' => 'actualizado ASC, id ASC', '-_lastUpdated' => 'actualizado DESC, id DESC',
            'date', 'authored-on', 'authored' => "$colFecha ASC, id ASC", default => ($colFecha === 'actualizado' ? 'id ASC' : "$colFecha DESC, id DESC") };
        if ($tipo === 'Observation' && $sort === null) $orden = 'instante DESC, id DESC';
        $q = pdo()->prepare("SELECT * FROM $tabla$where ORDER BY $orden LIMIT $count OFFSET $offset"); $q->execute($a);
        $lista = array_map(RECURSOS[$tipo]['fhir'], $q->fetchAll());
    }
    if ($estab) { $total++; if (!$soloTotal && $offset === 0 && $count > 0) array_unshift($lista, estab_fhir()); }
    bundle_busqueda($tipo, $lista, $total, $usados, $count, $offset, $soloTotal, $sinTotal);
}
function bundle_busqueda(string $tipo, array $lista, int $total, array $usados, int $count, int $offset, bool $soloTotal, bool $sinTotal): never {
    $GLOBALS['iproy_pim_audit']['n'] = count($lista);
    $url = base() . '/' . $tipo;
    $qs = fn(array $x) => $url . '?' . implode('&', array_map(fn($p) => rawurlencode($p[0]) . '=' . rawurlencode($p[1]), array_merge($usados, $x)));
    $links = [['relation' => 'self', 'url' => $qs($offset ? [['_offset', (string) $offset]] : [])]];
    if (!$soloTotal && $offset + $count < $total) $links[] = ['relation' => 'next', 'url' => $qs([['_offset', (string) ($offset + $count)]])];
    if (!$soloTotal && $offset > 0) $links[] = ['relation' => 'previous', 'url' => $qs([['_offset', (string) max(0, $offset - $count)]])];
    $b = ['resourceType' => 'Bundle', 'id' => bin2hex(random_bytes(8)), 'meta' => ['lastUpdated' => date('c')], 'type' => 'searchset'];
    if (!$sinTotal || $soloTotal) $b['total'] = $total;
    $b['link'] = $links;
    // en FHIR un arreglo vacío no es válido: sin resultados, «entry» se omite (1.6.2)
    if (!$soloTotal && $lista) $b['entry'] = array_map(fn($r) => ['fullUrl' => base() . '/' . $r['resourceType'] . '/' . $r['id'], 'resource' => $r, 'search' => ['mode' => 'match']], $lista);
    responder(200, $b);
}
/** ¿La búsqueda de Location alcanza al establecimiento (pim-establecimiento, mCSD FacilityLocation)? Sí si no filtra o si filtra por él. */
function incluir_establecimiento(array $ps): bool {
    $o = cfg()['organismo']; $ok = true;
    foreach ($ps as [$k, $v]) {
        [$n, $m] = array_pad(explode(':', $k, 2), 2, null);
        $ok = $ok && match ($n) {
            '_count', '_offset', '_summary', '_total', '_sort', '_format' => true,
            '_id' => in_array(estab_id(), explode(',', $v), true),
            'identifier' => in_array($o['codigo'], array_map(fn($x) => token($x)[1], explode(',', $v)), true),
            'type' => $m !== 'text' && array_filter(explode(',', $v), 'IproyPim\\es_tipo_establecimiento'),
            'status' => in_array('active', explode(',', $v), true),
            'organization' => ref_id($v, 'Organization', 'organization') === org_organismo_id(),
            'name' => $m === 'exact' ? $v === $o['nombre'] : str_contains(normalizar($o['nombre']), normalizar($v)),
            default => false };
    }
    return $ok;
}
/** ¿El token de Location?type nombra al establecimiento? facility (IHE mCSD) u HOSP (v3-RoleCode), con su system o sin system. */
function es_tipo_establecimiento(string $x): bool {
    [$sys, $cod] = token($x);
    return ($cod === 'facility' && in_array($sys, [null, MCSD_TIPOS], true)) || ($cod === 'HOSP' && in_array($sys, [null, 'http://terminology.hl7.org/CodeSystem/v3-RoleCode'], true));
}
/** DeviceMetric?source=Device/x · type=<código> · identifier=<activo>/<punto> · _id */
function buscar_puntos(array $ps): never {
    completar_ids_punto();
    $w = []; $a = []; $count = (int) cfg()['count_def']; $offset = 0; $usados = [];
    foreach ($ps as [$k, $v]) {
        $n = explode(':', $k)[0];
        match ($n) {
            '_count' => $count = max(0, min((int) cfg()['max_count'], (int) $v)), '_offset' => $offset = max(0, (int) $v),
            '_id' => [$w[] = 'id = ?', $a[] = $v],
            'source' => [$w[] = 'activo_id = ?', $a[] = ref_id($v, 'Device', 'source')],
            'type' => [$w[] = 'punto = ?', $a[] = token($v)[1]],
            'identifier' => (function () use ($v, &$w, &$a) { [$cod, $pt] = array_pad(explode('/', token($v)[1], 2), 2, '');
                $w[] = 'punto = ? AND activo_id IN (SELECT id FROM pim_activo WHERE codigo = ?)'; $a[] = $pt; $a[] = $cod; })(),
            default => null };
        if (!str_starts_with($n, '_') || $n === '_id') $usados[] = [$k, $v];
    }
    $where = $w ? ' WHERE ' . implode(' AND ', $w) : '';
    $q = pdo()->prepare("SELECT COUNT(*) FROM pim_punto$where"); $q->execute($a); $total = (int) $q->fetchColumn();
    $q = pdo()->prepare("SELECT * FROM pim_punto$where ORDER BY activo_id, punto LIMIT $count OFFSET $offset"); $q->execute($a);
    bundle_busqueda('DeviceMetric', array_map('IproyPim\dm_fhir', $q->fetchAll()), $total, $usados, $count, $offset, false, false);
}
/** PIM-REG (PIM-9): Device/$refes — los cinco datos mínimos del REFES (Res. SGS 532/2026) de cada PMA y lo que falta. */
function op_refes(?string $id): never {
    $cli = exigir('Device', $id ? 'r' : 's');
    exigir_rol($cli, ['GM', 'RE', 'CI'], 'consultar los datos del REFES');
    $completos = $_GET['completos'] ?? null;
    $w = ["clase = 'equipo-medico'"]; $a = [];
    if ($id) { $w[] = 'id = ?'; $a[] = $id; }
    $q = pdo()->prepare('SELECT * FROM pim_activo WHERE ' . implode(' AND ', $w) . ' ORDER BY codigo LIMIT 5000'); $q->execute($a);
    $par = []; $n = 0; $nc = 0;
    foreach ($q->fetchAll() as $r) {
        $falta = [];
        if (!$r['fabricante']) $falta[] = 'marca';
        if (!$r['modelo']) $falta[] = 'modelo';
        if (!$r['fecha_fabricacion'] && !$r['puesta_en_marcha']) $falta[] = 'fecha de fabricación o de puesta en marcha';
        if (!$r['pertenencia']) $falta[] = 'pertenencia';
        if (!$r['anmat_pm']) $falta[] = 'n.º de producto ANMAT';
        $ok = !$falta; $n++; if ($ok) $nc++;
        if ($completos === 'true' && !$ok || $completos === 'false' && $ok) continue;
        $par[] = ['name' => 'pma', 'part' => array_values(quitar_nulos([
            ['name' => 'device', 'valueReference' => dev_ref($r['id'], $r['nombre'])],
            ['name' => 'codigo', 'valueString' => $r['codigo']],
            $r['fabricante'] ? ['name' => 'marca', 'valueString' => $r['fabricante']] : null,
            $r['modelo'] ? ['name' => 'modelo', 'valueString' => $r['modelo']] : null,
            $r['fecha_fabricacion'] ? ['name' => 'fechaFabricacion', 'valueDate' => $r['fecha_fabricacion']] : null,
            $r['puesta_en_marcha'] ? ['name' => 'puestaEnMarcha', 'valueDate' => $r['puesta_en_marcha']] : null,
            $r['pertenencia'] ? ['name' => 'pertenencia', 'valueCoding' => coding(cs('pim-valores'), $r['pertenencia'])] : null,
            $r['anmat_pm'] ? ['name' => 'anmatPM', 'valueString' => $r['anmat_pm']] : null,
            ['name' => 'completo', 'valueBoolean' => $ok],
            ...array_map(fn($x) => ['name' => 'falta', 'valueString' => $x], $falta)]))];
    }
    if ($id && !$n) throw new Fallo(404, 'not-found', "Device/$id no es un producto médico activo");
    $GLOBALS['iproy_pim_audit']['n'] = count($par);
    if (($_GET['_format'] ?? '') === 'csv') {                                   // archivo de carga mientras no haya interfaz con SISA
        $col = ['codigo', 'marca', 'modelo', 'fechaFabricacion', 'puestaEnMarcha', 'pertenencia', 'anmatPM', 'completo'];
        $txt = "\xEF\xBB\xBF" . implode(';', array_merge($col, ['falta'])) . "\r\n";
        foreach ($par as $x) {
            $v = []; $f = [];
            foreach ($x['part'] as $pp) { if ($pp['name'] === 'falta') { $f[] = $pp['valueString']; continue; }
                $v[$pp['name']] = $pp['valueString'] ?? $pp['valueDate'] ?? ($pp['valueCoding']['code'] ?? (isset($pp['valueBoolean']) ? ($pp['valueBoolean'] ? 'si' : 'no') : '')); }
            $txt .= implode(';', array_map(fn($c) => '"' . str_replace('"', '""', (string) ($v[$c] ?? '')) . '"', $col)) . ';"' . implode(', ', $f) . "\"\r\n";
        }
        http_response_code(200); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="refes_pma.csv"'); header('Cache-Control: no-store');
        echo $txt; auditar(200); exit;
    }
    responder(200, ['resourceType' => 'Parameters', 'parameter' => array_merge([
        ['name' => 'total', 'valueInteger' => $n], ['name' => 'completos', 'valueInteger' => $nc],
        ['name' => 'norma', 'valueString' => 'Res. SGS 532/2026: marca, modelo, fecha de fabricación o puesta en marcha, pertenencia y n.º de producto ANMAT']], $par)]);
}
/**
 * 1.8.1 · Device/$catalogo: lista compacta de lugares (Location) y equipos e instalaciones (Device) activos, para que otro nodo de la
 * colmena pueda elegirlos de una lista sin saber cómo se llaman acá. Primero los lugares, después los equipos; ?_offset y ?_count (hasta 1000).
 * Cada item: ref, tipo (lugar | sistema | activo | equipo-medico), nombre, codigo y, si tiene, lugar (nombre) y lugarRef.
 * Roles: los que pueden buscar Device (GM, EJ, SO, CI); no publica descripciones ni datos de órdenes.
 */
function op_catalogo(): never {
    $cli = exigir('Device', 's');
    exigir_rol($cli, ['GM', 'EJ', 'SO', 'CI'], 'consultar el catálogo de equipos y lugares');
    $count = max(1, min(1000, (int) ($_GET['_count'] ?? 500))); $offset = max(0, (int) ($_GET['_offset'] ?? 0));
    $nl = (int) pdo()->query("SELECT COUNT(*) FROM pim_local WHERE estado = 'active'")->fetchColumn();
    $nd = (int) pdo()->query("SELECT COUNT(*) FROM pim_activo WHERE estado = 'active'")->fetchColumn();
    $items = [];
    if ($offset < $nl) {
        $q = pdo()->prepare("SELECT l.id, l.codigo, l.nombre, l.parte_de, p.nombre AS padre FROM pim_local l LEFT JOIN pim_local p ON p.id = l.parte_de
                             WHERE l.estado = 'active' ORDER BY l.nombre, l.id LIMIT $count OFFSET $offset");
        $q->execute();
        foreach ($q->fetchAll() as $r) $items[] = ['Location/' . $r['id'], 'lugar', $r['nombre'], $r['codigo'], $r['padre'], $r['parte_de'] ? 'Location/' . $r['parte_de'] : null];
    }
    $resta = $count - count($items);
    if ($resta > 0) {
        $o2 = max(0, $offset - $nl);
        $q = pdo()->prepare("SELECT a.id, a.clase, a.codigo, a.nombre, a.local_id, l.nombre AS lugar FROM pim_activo a LEFT JOIN pim_local l ON l.id = a.local_id
                             WHERE a.estado = 'active' ORDER BY a.nombre, a.id LIMIT $resta OFFSET $o2");
        $q->execute();
        foreach ($q->fetchAll() as $r) $items[] = ['Device/' . $r['id'], $r['clase'], $r['nombre'], $r['codigo'], $r['lugar'], $r['local_id'] ? 'Location/' . $r['local_id'] : null];
    }
    $GLOBALS['iproy_pim_audit']['n'] = count($items);
    $par = [['name' => 'total', 'valueInteger' => $nl + $nd], ['name' => 'lugares', 'valueInteger' => $nl], ['name' => 'equipos', 'valueInteger' => $nd],
            ['name' => 'offset', 'valueInteger' => $offset]];
    foreach ($items as [$ref, $tipo, $nom, $cod, $lug, $lref])
        $par[] = ['name' => 'item', 'part' => array_values(array_filter([['name' => 'ref', 'valueString' => $ref], ['name' => 'tipo', 'valueCode' => $tipo],
            ['name' => 'nombre', 'valueString' => (string) $nom], $cod !== null && $cod !== '' ? ['name' => 'codigo', 'valueString' => (string) $cod] : null,
            $lug ? ['name' => 'lugar', 'valueString' => (string) $lug] : null, $lref ? ['name' => 'lugarRef', 'valueString' => $lref] : null]))];
    responder(200, ['resourceType' => 'Parameters', 'parameter' => $par]);
}

/**
 * 1.8.1 · Task/$resumen?meses=12&parcial=true: indicadores agregados de las órdenes del nodo, sin textos ni personas, para el panel
 * Dash-gráficas de este nodo y para la auditoría de otro nodo de la colmena (mismo cálculo en los dos casos).
 *   mes (uno por mes, del más viejo al más nuevo; los últimos «meses» CERRADOS y, con parcial=true, el mes en curso marcado):
 *     ingresadas (por fecha de alta) · realizadas (finalizadas o conformadas, por fecha de fin) · backlog (abiertas el último día del mes,
 *     sin rechazadas ni anuladas) · cierre-dias (promedio entre alta y fin, por mes de fin) · cierre-mismo-dia (% cerradas el día del pedido)
 *     · preventivo / correctivo / otro / sin-dato (realizadas por tipo de mantenimiento, EN 13306)
 *   cert: realizadas del último mes cerrado por categoría (las preventivas van juntas) · por-estado, por-prioridad, por-lugar: órdenes
 *   abiertas hoy · inventario: activos activos por clase · lugares. Un cliente Ejecutor solo cuenta las órdenes de su organización.
 */
const FIN_ORDEN = ['finalizada', 'conformada'];
const CERRADAS = ['finalizada', 'conformada', 'rechazada', 'anulada'];
function op_resumen(): never {
    $cli = exigir('Task', 's');
    $meses = in_array((int) ($_GET['meses'] ?? 12), [3, 6, 12, 24, 36], true) ? (int) $_GET['meses'] : 12;
    $parcial = ($_GET['parcial'] ?? 'true') !== 'false';
    $m0 = (new \DateTimeImmutable('first day of this month'))->setTime(0, 0);
    $lista = []; for ($i = $meses; $i >= 1; $i--) $lista[] = $m0->modify("-$i month")->format('Y-m');
    if ($parcial) $lista[] = $m0->format('Y-m');
    $ini = $lista[0] . '-01 00:00:00'; $finR = $parcial ? date('Y-m-d H:i:s') : $m0->format('Y-m-d H:i:s');
    $org = org_de_cliente($cli);
    $q = function (string $sql, array $x = []) { $s = pdo()->prepare($sql); $s->execute($x); return $s->fetchAll(); };
    $en = fn(array $l) => "'" . implode("','", $l) . "'";
    $wo = $org ? ' AND o.responsable_id = ?' : ''; $ao = $org ? [$org] : [];
    // una sola lectura: todo lo que estuvo vivo en el período (para el backlog) o se creó o cerró en él
    $filas = $q("SELECT o.autoria, COALESCE(o.fin, IF(o.estado_negocio IN (" . $en(FIN_ORDEN) . "), o.actualizado, NULL)) fin, o.estado_negocio e, o.tipo_mantenimiento t,
                        COALESCE(NULLIF(o.categoria_texto, ''), o.categoria_codigo) c
                 FROM pim_orden o WHERE o.estado_negocio NOT IN ('rechazada','anulada') AND o.autoria < ? AND (o.fin IS NULL OR o.fin >= ?)$wo", array_merge([$finR, $ini], $ao));
    $M = []; foreach ($lista as $ym) $M[$ym] = ['ingresadas' => 0, 'realizadas' => 0, 'backlog' => 0, 'dias' => 0.0, 'mismo' => 0, 'preventivo' => 0, 'correctivo' => 0, 'otro' => 0, 'sin-dato' => 0];
    $finMes = []; foreach ($lista as $ym) $finMes[$ym] = date('Y-m-d H:i:s', min(strtotime("$ym-01 +1 month"), time()));
    $ultCerrado = $m0->modify('-1 month')->format('Y-m'); $cert = [];
    foreach ($filas as $r) {
        $ya = substr((string) $r['autoria'], 0, 7); $fin = $r['fin'] ? (string) $r['fin'] : null; $hecha = in_array($r['e'], FIN_ORDEN, true) && $fin;
        if (isset($M[$ya])) $M[$ya]['ingresadas']++;
        if ($hecha && isset($M[$yf = substr($fin, 0, 7)])) {
            $x = &$M[$yf]; $x['realizadas']++; $d = max(0, (strtotime($fin) - strtotime((string) $r['autoria'])) / 86400); $x['dias'] += $d;
            if (substr($fin, 0, 10) === substr((string) $r['autoria'], 0, 10)) $x['mismo']++;
            $t = (string) $r['t']; $x[$t === '' ? 'sin-dato' : (str_starts_with($t, 'preventivo') ? 'preventivo' : (str_starts_with($t, 'correctivo') ? 'correctivo' : 'otro'))]++; unset($x);
            if ($yf === $ultCerrado && $ya === $ultCerrado) { $k = str_starts_with((string) $r['t'], 'preventivo') ? 'Mantenimientos preventivos' : ((string) $r['c'] !== '' ? (string) $r['c'] : 'Sin categoría'); $cert[$k] = ($cert[$k] ?? 0) + 1; }
        }
        foreach ($finMes as $ym => $corte) if ((string) $r['autoria'] < $corte && (!$hecha || $fin >= $corte)) $M[$ym]['backlog']++;
    }
    arsort($cert);
    $par = [['name' => 'generado', 'valueDateTime' => date('c')], ['name' => 'meses', 'valueInteger' => $meses]];
    if ($parcial) $par[] = ['name' => 'parcial', 'valueString' => $m0->format('Y-m') . ' al ' . date('d/m')];
    foreach ($M as $ym => $x) $par[] = ['name' => 'mes', 'part' => [
        ['name' => 'clave', 'valueString' => $ym], ['name' => 'ingresadas', 'valueInteger' => $x['ingresadas']], ['name' => 'realizadas', 'valueInteger' => $x['realizadas']],
        ['name' => 'backlog', 'valueInteger' => $x['backlog']], ['name' => 'cierre-dias', 'valueDecimal' => $x['realizadas'] ? round($x['dias'] / $x['realizadas'], 1) : 0],
        ['name' => 'cierre-mismo-dia', 'valueDecimal' => $x['realizadas'] ? round($x['mismo'] * 100 / $x['realizadas'], 1) : 0],
        ['name' => 'preventivo', 'valueInteger' => $x['preventivo']], ['name' => 'correctivo', 'valueInteger' => $x['correctivo']],
        ['name' => 'otro', 'valueInteger' => $x['otro']], ['name' => 'sin-dato', 'valueInteger' => $x['sin-dato']]]];
    $grupo = fn(string $nombre, array $l) => array_map(fn($k, $n) => ['name' => $nombre, 'part' => [['name' => 'clave', 'valueString' => (string) $k], ['name' => 'n', 'valueInteger' => (int) $n]]], array_keys($l), array_values($l));
    $col = fn(array $f) => array_column($f, 'n', 'k');
    $abiertas = "o.estado_negocio NOT IN (" . $en(CERRADAS) . ")$wo";
    $par = array_merge($par, $grupo('cert', array_slice($cert, 0, 12, true)),
        $grupo('por-estado', $col($q("SELECT o.estado_negocio k, COUNT(*) n FROM pim_orden o WHERE $abiertas GROUP BY k ORDER BY n DESC", $ao))),
        $grupo('por-prioridad', $col($q("SELECT o.prioridad k, COUNT(*) n FROM pim_orden o WHERE $abiertas GROUP BY k ORDER BY n DESC", $ao))),
        $grupo('por-lugar', $col($q("SELECT COALESCE(l.nombre, la.nombre, 'Sin lugar') k, COUNT(*) n FROM pim_orden o LEFT JOIN pim_local l ON l.id = o.local_id
                LEFT JOIN pim_activo d ON d.id = o.activo_id LEFT JOIN pim_local la ON la.id = d.local_id WHERE $abiertas GROUP BY k ORDER BY n DESC LIMIT 15", $ao))),
        $grupo('inventario', $col($q("SELECT clase k, COUNT(*) n FROM pim_activo WHERE estado = 'active' GROUP BY clase ORDER BY n DESC"))),
        [['name' => 'ultimo-cerrado', 'valueString' => $ultCerrado],
         ['name' => 'lugares', 'valueInteger' => (int) pdo()->query("SELECT COUNT(*) FROM pim_local WHERE estado = 'active'")->fetchColumn()]]);
    $GLOBALS['iproy_pim_audit']['n'] = count($filas);
    responder(200, ['resourceType' => 'Parameters', 'parameter' => $par]);
}
/** RiskAssessment?subject=Group/x-g · RiskAssessment?banda=A · Provenance?target=Task/x · Group?member=Device/x */
function buscar_especial(string $tipo, array $ps, array $cli): never {
    $f = []; foreach ($ps as [$k, $v]) $f[explode(':', $k)[0]] = $v;
    $count = max(0, min((int) cfg()['max_count'], (int) ($f['_count'] ?? cfg()['count_def']))); $offset = max(0, (int) ($f['_offset'] ?? 0));
    $lista = [];
    if ($tipo === 'Provenance') {
        if (empty($f['target'])) throw new Fallo(400, 'required', 'Provenance exige el parámetro target=<Tipo>/<id>');
        $t = tipo_ref($f['target']) ?? 'Task'; $id = ref_id($f['target'], array_keys(RECURSOS), 'target');
        if (!ej_ve($cli, $t, $id)) throw new Fallo(404, 'not-found', 'No existe');
        $q = pdo()->prepare('SELECT recurso, id, version, accion, cliente, ts, motivo, huella FROM pim_version WHERE recurso = ? AND id = ? ORDER BY version'); $q->execute([$t, $id]);
        $lista = array_map(fn($v) => quitar_nulos(prov_fhir($v)), $q->fetchAll());
    } else {
        $w = ["(iru_f IS NOT NULL AND iru_m IS NOT NULL AND (iru_r IS NOT NULL OR categoria_riesgo IS NOT NULL))"]; $a = [];
        $suj = $f['subject'] ?? ($f['member'] ?? null);
        if ($suj) { $w[] = 'id = ?'; $a[] = preg_replace('/-(g|iru)$/', '', ref_id($suj, ['Group', 'Device'], 'subject')); }
        if (!empty($f['_id'])) { $w[] = 'id = ?'; $a[] = preg_replace('/-(g|iru)$/', '', $f['_id']); }
        $q = pdo()->prepare('SELECT * FROM pim_activo WHERE ' . implode(' AND ', $w) . ' ORDER BY codigo'); $q->execute($a);
        foreach ($q->fetchAll() as $r) {
            $x = $tipo === 'Group' ? grupo_fhir($r) : riesgo_fhir($r);
            if ($x && (empty($f['banda']) || ($tipo === 'RiskAssessment' && iru($r)['banda'] === $f['banda']))) $lista[] = $x;
        }
    }
    $total = count($lista);
    bundle_busqueda($tipo, array_slice($lista, $offset, $count), $total, [], $count, $offset, false, false);
}

// ================================================================== alta (POST)
function crear(string $tipo, ?array $j = null, bool $responder = true): array {
    $cli = exigir($tipo, 'c');
    exigir_rol($cli, RECURSOS[$tipo]['alta'] ?: ['-'], "dar de alta $tipo");
    $j ??= cuerpo_json();
    $p = pdo();
    $p->beginTransaction();
    try {
        $extra = [];
        switch ($tipo) {
            case 'Organization': $f = org_desde($j); $id = ulid(); insertar('pim_organizacion', ['id' => $id] + $f); $res = org_fhir(fila('pim_organizacion', $id)); break;
            case 'Location':     $f = loc_desde($j); $id = ulid(); insertar('pim_local', ['id' => $id] + $f); $res = loc_fhir(fila('pim_local', $id)); break;
            case 'Device':       $f = dev_desde($j); $pts = $f['_puntos'] ?? []; if (isset($f['_origen'])) $f['origen'] = $f['_origen']; unset($f['_puntos'], $f['_origen']);
                                 $id = ulid(); insertar('pim_activo', ['id' => $id] + $f);
                                 guardar_puntos($id, $pts); $res = dev_fhir(fila('pim_activo', $id)); break;
            case 'ServiceRequest': [$res, $task] = alta_solicitud(sr_desde($j), $cli); $extra = ['X-PIM-Task' => 'Task/' . $task['id']]; break;
            case 'Observation':  $res = alta_observacion(obs_desde($j), $cli); break;
            default: throw new Fallo(405, 'not-supported', "No se da de alta $tipo por la API");
        }
        if (in_array($tipo, ['Organization', 'Location', 'Device'], true)) guardar_version($tipo, $res['id'], 1, 'create', $cli['id'], $res);
        $p->commit();
    } catch (\PDOException $e) {
        $p->rollBack();
        if (($e->errorInfo[1] ?? 0) === 1062) throw new Fallo(409, 'duplicate', $tipo === 'Device' ? 'Ya existe un activo con ese código' : ($tipo === 'Location' ? 'Ya existe una ubicación con ese código' : 'Ya existe un recurso con ese identificador'));
        throw $e;
    } catch (\Throwable $e) { if ($p->inTransaction()) $p->rollBack(); throw $e; }
    if (!$responder) return $res;
    responder(201, $res, MIME, ['Location' => base() . "/$tipo/{$res['id']}" . (isset($res['meta']['versionId']) ? "/_history/{$res['meta']['versionId']}" : '')] + cab_version($res) + $extra);
}
/** Puntos de medición del activo (rango aceptable para PIM-TEL). Reemplaza la lista; devuelve true si cambió. */
function guardar_puntos(string $activo, array $pts): bool {
    $q = pdo()->prepare("SELECT punto, unidad, minimo, maximo, genera_orden FROM pim_punto WHERE activo_id = ? AND origen = 'pim' ORDER BY punto"); $q->execute([$activo]);
    $norm = fn(array $l) => json_encode(array_map(fn($p) => [$p['punto'], $p['unidad'], $p['minimo'] === null ? null : (float) $p['minimo'], $p['maximo'] === null ? null : (float) $p['maximo'], (int) $p['genera_orden']],
        (function ($l) { usort($l, fn($a, $b) => strcmp($a['punto'], $b['punto'])); return $l; })($l)));
    if ($norm($q->fetchAll()) === $norm($pts)) return false;
    pdo()->prepare("DELETE FROM pim_punto WHERE activo_id = ? AND origen = 'pim'")->execute([$activo]);
    $i = pdo()->prepare("INSERT INTO pim_punto (id, activo_id, punto, unidad, minimo, maximo, genera_orden, origen) VALUES (?,?,?,?,?,?,?,'pim')
        ON DUPLICATE KEY UPDATE unidad = VALUES(unidad), minimo = VALUES(minimo), maximo = VALUES(maximo), genera_orden = VALUES(genera_orden), origen = 'pim'");
    foreach ($pts as $p) $i->execute([dm_id($activo, $p['punto']), $activo, $p['punto'], $p['unidad'], $p['minimo'], $p['maximo'], $p['genera_orden']]);
    return true;
}
function insertar(string $tabla, array $f): void {
    $c = array_keys($f);
    pdo()->prepare("INSERT INTO $tabla (`" . implode('`,`', $c) . '`) VALUES (' . implode(',', array_fill(0, count($c), '?')) . ')')->execute(array_values($f));
}

/** PIM-SOL: la solicitud crea su orden. Prioridad: la pedida o, si no, la banda IRU del activo. */
function alta_solicitud(array $f, array $cli): array {
    if ($f['activo_id'] && ($ax = fila('pim_activo', $f['activo_id'])) && $ax['estado'] !== 'active')
        throw new Fallo(422, 'business-rule', "El activo {$ax['codigo']} «{$ax['nombre']}» está fuera de circulación" . ($ax['estado_motivo'] ? " ({$ax['estado_motivo']})" : '') . ': no admite pedidos nuevos', 'ServiceRequest.subject');
    $nodo = nodo_id();
    $idS = ulid();
    $numS = $nodo . '-SOL-' . str_pad((string) numero_nuevo('sol-' . $nodo), 6, '0', STR_PAD_LEFT);
    $prio = $f['prioridad'];
    $motivoPrio = null; $sug = null; $fund = null;
    if ($f['activo_id'] && ($a = fila('pim_activo', $f['activo_id'])) && ($i = iru($a, $f['estado_declarado']))) {
        // la sugerencia del IRU se guarda siempre (1.4.0): así se mide si el auditor la acepta, la cambia o la rechaza
        $sug = banda_prioridad()[$i['banda']];
        $fund = mb_substr('IRU = F ' . $i['F'] . ' + R ' . $i['R'] . ' + M ' . $i['M'] . ' + A ' . $i['A'] . ' = ' . $i['total'] . ' · banda ' . $i['banda_base'] . ($i['ajuste'] ? ' → ' . $i['banda'] . ' (' . $i['ajuste'] . ')' : ''), 0, 160);
        if ($prio === null) { $prio = $sug; $motivoPrio = 'Prioridad por IRU: banda ' . $i['banda'] . ' (' . $i['total'] . ')'; }
    }
    $prio ??= 'routine';
    insertar('pim_solicitud', ['id' => $idS, 'numero' => $numS, 'prioridad' => $prio, 'categoria_codigo' => $f['categoria_codigo'], 'categoria_texto' => $f['categoria_texto'],
        'descripcion' => $f['descripcion'], 'local_id' => $f['local_id'], 'activo_id' => $f['activo_id'], 'estado_declarado' => $f['estado_declarado'],
        'solicitante' => $f['solicitante'], 'cliente' => $cli['id'], 'observacion_id' => $f['observacion_id'] ?? null]);
    $sr = sr_fhir(fila('pim_solicitud', $idS));
    guardar_version('ServiceRequest', $idS, 1, 'create', $cli['id'], $sr);
    $resp = null;
    if (($d = (string) cfg()['responsable_defecto']) !== '') { $q = pdo()->prepare("SELECT id FROM pim_organizacion WHERE codigo = ?"); $q->execute([$d]); $resp = $q->fetchColumn() ?: null; }
    $idT = ulid();
    insertar('pim_orden', ['id' => $idT, 'numero' => $nodo . '-' . str_pad((string) numero_nuevo('ot-' . $nodo), 6, '0', STR_PAD_LEFT),
        'solicitud_id' => $idS, 'activo_id' => $f['activo_id'], 'local_id' => $f['local_id'], 'responsable_id' => $resp,
        'estado' => 'requested', 'estado_negocio' => 'solicitada', 'motivo_estado' => $motivoPrio, 'prioridad' => $prio,
        'prioridad_sugerida' => $sug, 'sugerencia_fundamento' => $fund,
        'categoria_codigo' => $f['categoria_codigo'], 'categoria_texto' => $f['categoria_texto'], 'descripcion' => $f['descripcion']]);
    $task = task_fhir(fila('pim_orden', $idT));
    if (!empty($f['observacion_id'])) {                                        // Task.reasonReference → la medición que la originó
        pdo()->prepare('UPDATE pim_observacion SET orden_id = ? WHERE id = ? AND orden_id IS NULL')->execute([$idT, $f['observacion_id']]);
        $task = task_fhir(fila('pim_orden', $idT));
    }
    guardar_version('Task', $idT, 1, 'create', $cli['id'], $task, 'Alta desde ServiceRequest/' . $idS);
    $sr = sr_fhir(fila('pim_solicitud', $idS));                                // ahora con la extensión pim-orden-generada
    return [$sr, $task];
}

/** PIM-TEL: guarda la medición; si sale del rango (del punto configurado o del referenceRange) genera solicitud + orden. */
function alta_observacion(array $f, array $cli): array {
    $q = pdo()->prepare('SELECT * FROM pim_punto WHERE activo_id = ? AND punto = ?'); $q->execute([$f['activo_id'], $f['punto']]);
    $pt = $q->fetch() ?: null;
    if (!$pt) {                                                                // el punto aparece con su primera medición (DeviceMetric automático)
        $mdc = ctype_digit($f['punto']) || str_starts_with($f['punto'], 'MDCX');
        pdo()->prepare('INSERT IGNORE INTO pim_punto (id, activo_id, punto, unidad, genera_orden, origen) VALUES (?,?,?,?,?,?)')
            ->execute([dm_id($f['activo_id'], $f['punto']), $f['activo_id'], $f['punto'], $f['unidad'] ?: '1', $mdc ? 0 : 1, $f['origen'] === 'mem-dmc' ? 'mem-dmc' : 'auto']);
    }
    $interp = null; $min = null; $max = null;
    if ($f['valor_tipo'] === 'q') {
        $min = $f['minimo'] ?? ($pt['minimo'] ?? null); $max = $f['maximo'] ?? ($pt['maximo'] ?? null);
        if ($min !== null || $max !== null) $interp = ($min !== null && $f['valor'] < (float) $min) ? 'L' : (($max !== null && $f['valor'] > (float) $max) ? 'H' : 'N');
    }
    $id = ulid();
    insertar('pim_observacion', ['id' => $id, 'activo_id' => $f['activo_id'], 'punto' => $f['punto'], 'valor' => $f['valor'], 'unidad' => $f['unidad'],
        'valor_tipo' => $f['valor_tipo'], 'valor_texto' => $f['valor_texto'], 'origen' => $f['origen'],
        'instante' => $f['instante'], 'interpretacion' => $interp, 'minimo' => $min, 'maximo' => $max, 'cliente' => $cli['id']]);
    if (in_array($interp, ['H', 'L'], true) && cfg()['regla_telemetria'] && (int) ($pt['genera_orden'] ?? 1) === 1) {
        $cat = 'TEL-' . $f['punto'];
        $q = pdo()->prepare("SELECT id FROM pim_orden WHERE activo_id = ? AND categoria_codigo = ? AND estado NOT IN ('completed','rejected','cancelled') LIMIT 1");
        $q->execute([$f['activo_id'], $cat]);
        $abierta = $q->fetchColumn();
        if (!$abierta && (fila('pim_activo', $f['activo_id'])['estado'] ?? 'active') !== 'active') $abierta = null;   // fuera de circulación: la medición se guarda, sin orden
        elseif (!$abierta) {
            $a = fila('pim_activo', $f['activo_id']);
            [, $task] = alta_solicitud(['prioridad' => null, 'categoria_codigo' => $cat, 'categoria_texto' => 'Medición fuera de rango · ' . $f['punto'],
                'descripcion' => sprintf('Medición fuera de rango en %s: %s = %s %s (rango %s–%s) el %s', $a['nombre'], $f['punto'], rtrim(rtrim(number_format($f['valor'], 4, '.', ''), '0'), '.'),
                    $f['unidad'], $min ?? '—', $max ?? '—', $f['instante']),
                'local_id' => $a['local_id'], 'activo_id' => $a['id'], 'estado_declarado' => 'degradado', 'solicitante' => 'Telemetría (' . $cli['id'] . ')',
                'observacion_id' => $id], $cli);
            $abierta = $task['id'];
        }
        if ($abierta) pdo()->prepare('UPDATE pim_observacion SET orden_id = ? WHERE id = ?')->execute([$abierta, $id]);
    }
    return obs_fhir(fila('pim_observacion', $id));
}

/** Bundle batch (POST /pim/r4): ServiceRequest y Observation; desde la 1.7.0 también alta y modificación de Device, Location y Organization.
 *  Cada entrada es independiente (si una falla, las demás siguen). */
function lote(): never {
    $j = cuerpo_json();
    if (($j['resourceType'] ?? '') !== 'Bundle' || ($j['type'] ?? '') !== 'batch') throw new Fallo(422, 'invalid', 'Se esperaba un Bundle de tipo batch');
    $ent = (array) ($j['entry'] ?? []);
    if (count($ent) > 500) throw new Fallo(413, 'too-costly', 'Máximo 500 entradas por lote');
    $out = [];
    foreach ($ent as $e) {
        $r = $e['resource'] ?? null; $t = $r['resourceType'] ?? '';
        try {
            $m = (string) ($e['request']['method'] ?? '');
            if ($m === 'PUT' && in_array($t, ['Device', 'Location', 'Organization'], true)) {   // 1.7.0: inventario por planilla
                $id = (string) ($r['id'] ?? ''); if (($e['request']['url'] ?? '') !== "$t/$id") throw new Fallo(400, 'invalid', 'request.url debe ser <Tipo>/<id> del recurso');
                $cli = exigir($t, 'u'); exigir_rol($cli, RECURSOS[$t]['modif'] ?: ['-'], "modificar $t");
                preg_match('/^(W\/)?"?(\d+)"?$/', (string) ($e['request']['ifMatch'] ?? ''), $v) ?: throw new Fallo(428, 'required', 'Cada PUT del lote lleva request.ifMatch (W/"<versión>")');
                $res = actualizar_recurso($t, $id, $r, (int) $v[2], $cli, !empty($e['request']['adoptar']));
                $out[] = ['resource' => $res, 'response' => ['status' => '200 OK', 'location' => "$t/$id/_history/" . ($res['meta']['versionId'] ?? '')]];
                continue;
            }
            if ($m !== 'POST' || !in_array($t, ['Observation', 'ServiceRequest', 'Device', 'Location', 'Organization'], true))
                throw new Fallo(422, 'not-supported', 'El lote admite POST de Observation, ServiceRequest, Device, Location y Organization, y PUT de Device, Location y Organization');
            $res = crear($t, $r, false);
            $out[] = ['resource' => $res, 'response' => ['status' => '201 Created', 'location' => "$t/{$res['id']}"]];
        } catch (Fallo $f) {
            $out[] = ['response' => ['status' => $f->http . ' ' . $f->tipo, 'outcome' => oo($f->tipo, $f->getMessage(), 'error', $f->expresion)]];
        }
    }
    $GLOBALS['iproy_pim_audit']['n'] = count($out);
    responder(200, ['resourceType' => 'Bundle', 'id' => bin2hex(random_bytes(8)), 'type' => 'batch-response'] + ($out ? ['entry' => $out] : []));
}

// ================================================================== modificación (PUT con If-Match)
function actualizar(string $tipo, string $id): never {
    $cli = exigir($tipo, 'u');
    exigir_rol($cli, RECURSOS[$tipo]['modif'] ?: ['-'], "modificar $tipo");
    $j = cuerpo_json();
    if (($j['resourceType'] ?? '') !== $tipo || ($j['id'] ?? '') !== $id) throw new Fallo(400, 'invalid', 'resourceType e id del cuerpo deben coincidir con la URL');
    $ver = if_match() ?? throw new Fallo(428, 'required', 'PIM exige If-Match: W/"<versión>" para modificar (control de concurrencia)');
    $res = actualizar_recurso($tipo, $id, $j, $ver, $cli, strtolower((string) ($_SERVER['HTTP_X_PIM_ADOPTAR'] ?? '')) === 'si');
    responder(200, $res, MIME, cab_version($res));
}
/** Aplica un PUT (también desde un lote). $adoptar: un registro traído de otro sistema pasa a gestionarse en este nodo (1.7.0). */
function actualizar_recurso(string $tipo, string $id, array $j, int $ver, array $cli, bool $adoptar = false): array {
    $p = pdo(); $p->beginTransaction();
    try {
        $tabla = RECURSOS[$tipo]['tabla'];
        $r = fila($tabla, $id, true) ?? throw new Fallo(404, 'not-found', "$tipo/$id no existe");
        $adoptado = false;
        if ($adoptar && in_array($tipo, ['Device', 'Location'], true) && ($r['origen'] ?? 'pim') === 'legado') { $adoptado = true; $r['origen'] = 'pim'; }
        solo_lectura_legado($tipo, $r);
        if ((int) $r['version'] !== $ver) throw new Fallo(412, 'conflict', "La versión actual es {$r['version']}: releé el recurso antes de modificarlo");
        $motivo = null;
        if ($tipo === 'Task') {
            [$set, $motivo] = task_cambios($j, $r, $cli);
        } else {
            $f = match ($tipo) { 'Organization' => org_desde($j), 'Location' => loc_desde($j), 'Device' => dev_desde($j) };
            $pts = $f['_puntos'] ?? null; unset($f['_puntos'], $f['_origen']);
            if ($tipo === 'Device' && $pts !== null && guardar_puntos($id, $pts)) $f['actualizado'] = (new \DateTimeImmutable('now', new \DateTimeZone('-03:00')))->format('Y-m-d H:i:s.v');
            $set = array_diff_assoc(array_map(fn($x) => $x === null ? null : (string) $x, $f), array_map(fn($x) => $x === null ? null : (string) $x, array_intersect_key($r, $f)));
            $set = array_intersect_key($f, $set);
            if ($tipo === 'Location' && array_key_exists('parte_de', $set) && $set['parte_de'] !== null) sin_ciclo_local($id, (string) $set['parte_de']);
            if ($tipo === 'Device') [$set, $motivo] = cambios_activo($r, $set);
        }
        if ($adoptado) { $set['origen'] = 'pim'; $set['origen_huella'] = null; $motivo = trim('Pasa a gestionarse en este nodo (antes venía de una carga). ' . ($motivo ?? '')); }
        if (!$set) { $p->rollBack(); return (RECURSOS[$tipo]['fhir'])($r); }
        aplicar_cambios($tabla, $id, $set);
        $res = (RECURSOS[$tipo]['fhir'])(fila($tabla, $id));
        guardar_version($tipo, $id, (int) $res['meta']['versionId'], 'update', $cli['id'], $res, $motivo);
        $p->commit();
    } catch (\PDOException $e) {
        if ($p->inTransaction()) $p->rollBack();
        if (($e->errorInfo[1] ?? 0) === 1062) throw new Fallo(409, 'duplicate', $tipo === 'Device' ? 'Ya existe otro activo con ese código' : 'Ya existe otro recurso con ese identificador');
        throw $e;
    } catch (\Throwable $e) { if ($p->inTransaction()) $p->rollBack(); throw $e; }
    return $res;
}
/** Reglas al modificar un activo (1.7.0): sacarlo de servicio exige motivo; se anota la fecha; el historial dice qué cambió. */
function cambios_activo(array $r, array $set): array {
    $motivo = [];
    if (array_key_exists('estado', $set)) {
        if ($set['estado'] !== 'active') {
            if (trim((string) ($set['estado_motivo'] ?? $r['estado_motivo'] ?? '')) === '')
                throw new Fallo(422, 'required', 'Para dejar un activo fuera de circulación hay que indicar el motivo (Device.statusReason.text)', 'Device.statusReason');
            $motivo[] = (MOTIVOS_ESTADO[$set['estado_tipo'] ?? $r['estado_tipo'] ?? ''] ?? 'Fuera de servicio') . ': ' . ($set['estado_motivo'] ?? $r['estado_motivo']);
        } else $motivo[] = 'Vuelve a estar en servicio';
        $set['estado_fecha'] = (new \DateTimeImmutable('now', new \DateTimeZone('-03:00')))->format('Y-m-d H:i:s');
    } elseif ($r['estado'] !== 'active') {
        // fuera de circulación se corrige el motivo, pero no se pierde la fecha
        foreach (['estado_tipo', 'estado_motivo'] as $k) if (array_key_exists($k, $set) && $set[$k] === null) unset($set[$k]);
    }
    if (array_key_exists('codigo', $set)) $motivo[] = "Código {$r['codigo']} → {$set['codigo']}";
    if (array_key_exists('nombre', $set)) $motivo[] = 'Nombre corregido';
    if (array_key_exists('local_id', $set)) $motivo[] = 'Cambio de ubicación';
    return [$set, $motivo ? implode(' · ', $motivo) : null];
}
/** Una ubicación no puede quedar dentro de sí misma ni de una que depende de ella. */
function sin_ciclo_local(string $id, string $padre): void {
    $q = pdo()->prepare('SELECT parte_de FROM pim_local WHERE id = ?'); $x = $padre; $n = 0;
    while ($x !== null && $x !== '' && $n++ < 50) {
        if ($x === $id) throw new Fallo(422, 'business-rule', 'Una ubicación no puede quedar dentro de sí misma ni de una que depende de ella', 'Location.partOf');
        $q->execute([$x]); $x = $q->fetchColumn() ?: null;
    }
}
/** Los registros importados de iProy se gestionan en iProy (fuente de verdad, D-M3): en PIM son de solo lectura. */
function solo_lectura_legado(string $tipo, array $r): void {
    if (($r['origen'] ?? 'pim') === 'legado' && cfg()['legado_solo_lectura'])
        throw new Fallo(409, 'business-rule', "$tipo/{$r['id']} viene de iProy y se gestiona allí (el servidor PIM lo refleja en solo lectura). Las altas nuevas por PIM sí se modifican aquí.");
}
function aplicar_cambios(string $tabla, string $id, array $set): void {
    $s = []; $v = [];
    foreach ($set as $c => $x) { $s[] = "`$c` = ?"; $v[] = $x; }
    $v[] = $id;
    pdo()->prepare("UPDATE $tabla SET " . implode(', ', $s) . ', version = version + 1 WHERE id = ?')->execute($v);
}

/** Qué cambió en una Task enviada por PUT: estado (con la máquina de estados), responsable, prioridad, tipo, falla, notas. */
function task_cambios(array $j, array $r, array $cli): array {
    sin_pacientes($j);
    foreach (['basedOn', 'focus', 'authoredOn', 'location'] as $inm) {
        $antes = task_fhir($r)[$inm] ?? null; $ahora = $j[$inm] ?? null;
        if (json_encode($antes['reference'] ?? $antes) !== json_encode($ahora['reference'] ?? ($ahora[0]['reference'] ?? $ahora)) && !($inm === 'basedOn' && json_encode($antes) === json_encode($ahora)))
            if ($ahora !== null && $antes !== null && json_encode($antes) !== json_encode($ahora)) throw new Fallo(422, 'business-rule', "Task.$inm no se puede modificar", "Task.$inm");
    }
    $nuevoEstado = (string) ($j['businessStatus']['coding'][0]['code'] ?? $r['estado_negocio']);
    $params = ['estado' => $nuevoEstado, 'motivo' => $j['statusReason']['text'] ?? null,
        'responsable' => $j['owner']['reference'] ?? null, 'prioridad' => $j['priority'] ?? null,
        'tipoMantenimiento' => null, 'modoFalla' => null, 'nota' => null];
    foreach ((array) ($j['extension'] ?? []) as $e) {
        if (($e['url'] ?? '') === sd('pim-decision-prioridad')) foreach ((array) ($e['extension'] ?? []) as $x) {
            if (($x['url'] ?? '') === 'decision' && ($x['valueCoding']['code'] ?? '') !== 'pendiente' && ($x['valueCoding']['code'] ?? null) !== ($r['decision_prioridad'] ?? null)) $params['decisionPrioridad'] = $x['valueCoding']['code'] ?? null;
            if (($x['url'] ?? '') === 'motivo' && ($x['valueString'] ?? null) !== ($r['decision_motivo'] ?? null)) $params['motivoPrioridad'] = $x['valueString'] ?? null;
        }
        if (($e['url'] ?? '') === sd('pim-tipo-mantenimiento')) $params['tipoMantenimiento'] = $e['valueCoding']['code'] ?? null;
        if (($e['url'] ?? '') === sd('pim-modo-falla')) $params['modoFalla'] = $e['valueCoding']['code'] ?? null;
    }
    $notasAntes = count(task_fhir($r)['note'] ?? []);
    $notas = array_slice((array) ($j['note'] ?? []), $notasAntes);         // solo se agregan notas (nunca se borran)
    return transicion_set($r, $params, $cli, array_map(fn($n) => (string) ($n['text'] ?? ''), $notas));
}

/** Núcleo de PIM-OT: valida la transición (Tabla 9-2), el rol y los datos obligatorios; devuelve [set, motivo]. */
function transicion_set(array $r, array $p, array $cli, array $notas = []): array {
    $set = []; $motivo = null;
    $ej = $cli['rol'] === 'EJ';
    if ($ej && $r['responsable_id'] !== org_de_cliente($cli)) throw new Fallo(404, 'not-found', "Task/{$r['id']} no existe");
    $de = $r['estado_negocio']; $a = (string) ($p['estado'] ?? $de);
    if ($a !== $de) {
        if (!isset(ESTADOS_ORDEN[$a])) throw new Fallo(422, 'code-invalid', "Estado desconocido: $a. Válidos: " . implode(', ', array_keys(ESTADOS_ORDEN)), 'Task.businessStatus');
        $quien = TRANSICIONES[$de][$a] ?? null;
        if ($quien === null) throw new Fallo(422, 'business-rule', "Transición no permitida: $de → $a. Desde «{$de}» se puede pasar a: " . (implode(', ', array_keys(TRANSICIONES[$de])) ?: 'ningún estado (terminal)'), 'Task.businessStatus');
        if ($quien === 'GM' && $cli['rol'] !== 'GM') throw new Fallo(403, 'forbidden', "Solo el Gestor de Mantenimiento puede pasar la orden a «{$a}»");
        if ($quien === 'EJ' && !in_array($cli['rol'], ['EJ', 'GM'], true)) throw new Fallo(403, 'forbidden', "Solo el Ejecutor o el Gestor pueden pasar la orden a «{$a}»");
        $motivo = trim((string) ($p['motivo'] ?? ''));
        if (in_array($a, CON_MOTIVO, true) && $motivo === '') throw new Fallo(422, 'required', "Pasar a «{$a}» exige un motivo (statusReason)", 'Task.statusReason');
        if ($a === 'asignada' && !$r['responsable_id'] && empty($p['responsable'])) throw new Fallo(422, 'required', 'Para asignar hace falta el responsable (owner = Organization)', 'Task.owner');
        $tipoM = $p['tipoMantenimiento'] ?? $r['tipo_mantenimiento'];
        if ($a === 'finalizada' && str_starts_with((string) $tipoM, 'correctivo') && !($p['modoFalla'] ?? $r['modo_falla']))
            throw new Fallo(422, 'required', 'Una orden correctiva se finaliza con el modo de falla (extensión pim-modo-falla, ISO 14224)', 'Task.extension');
        $set['estado_negocio'] = $a; $set['estado'] = ESTADOS_ORDEN[$a]; $set['motivo_estado'] = $motivo !== '' ? mb_substr($motivo, 0, 255) : null;
        if ($a === 'en-ejecucion' && !$r['inicio']) $set['inicio'] = (new \DateTimeImmutable('now', new \DateTimeZone('-03:00')))->format('Y-m-d H:i:s.v');
        if ($a === 'finalizada') $set['fin'] = (new \DateTimeImmutable('now', new \DateTimeZone('-03:00')))->format('Y-m-d H:i:s.v');
        if ($a === 'en-ejecucion' && $de === 'finalizada') $set['fin'] = null;
    }
    if (!empty($p['responsable'])) {
        $o = ref_id((string) $p['responsable'], 'Organization', 'Task.owner');
        if ($o !== $r['responsable_id']) {
            if ($cli['rol'] !== 'GM') throw new Fallo(403, 'forbidden', 'Solo el Gestor de Mantenimiento cambia el responsable');
            if (!existe('pim_organizacion', $o)) throw new Fallo(422, 'not-found', 'Organization inexistente', 'Task.owner');
            $set['responsable_id'] = $o;
        }
    }
    if (!empty($p['prioridad']) && $p['prioridad'] !== $r['prioridad']) {
        if (!in_array($p['prioridad'], PRIORIDADES, true)) throw new Fallo(422, 'code-invalid', 'priority: routine | urgent | asap | stat', 'Task.priority');
        if ($cli['rol'] !== 'GM') throw new Fallo(403, 'forbidden', 'Solo el Gestor de Mantenimiento cambia la prioridad');
        $set['prioridad'] = $p['prioridad'];
    }
    $set += decision_prioridad($r, $p, $set, $cli, $de, $a);
    if (!empty($p['tipoMantenimiento']) && $p['tipoMantenimiento'] !== $r['tipo_mantenimiento']) {
        if (!in_array($p['tipoMantenimiento'], TIPOS_MANT, true)) throw new Fallo(422, 'code-invalid', 'Tipo de mantenimiento: ' . implode(' | ', TIPOS_MANT));
        $set['tipo_mantenimiento'] = $p['tipoMantenimiento'];
    }
    if (!empty($p['modoFalla']) && $p['modoFalla'] !== $r['modo_falla']) {
        if (!preg_match('/^[A-Z]{3}$/', (string) $p['modoFalla'])) throw new Fallo(422, 'code-invalid', 'Modo de falla: código de 3 letras de ISO 14224 (p. ej. FTS, ELP, VIB, OHE)');
        $set['modo_falla'] = $p['modoFalla'];
    }
    foreach ($notas as $n) {
        $n = trim($n); if ($n === '') continue;
        pdo()->prepare('INSERT INTO pim_nota (orden_id, texto, autor) VALUES (?,?,?)')->execute([$r['id'], mb_substr($n, 0, 1000), $cli['id']]);
        $set['actualizado'] = (new \DateTimeImmutable('now', new \DateTimeZone('-03:00')))->format('Y-m-d H:i:s.v');   // la nota también es un cambio (nueva versión)
    }
    return [$set, $motivo ?: ($notas ? 'Nota agregada' : null)];
}

/**
 * Decisión del auditor sobre la prioridad sugerida por el IRU (1.4.0, human-in-the-loop):
 *  - explícita: parámetro decisionPrioridad = aceptada | cambiada | rechazada (+ motivoPrioridad, obligatorio salvo «aceptada»);
 *  - al cambiar la prioridad: aceptada si queda igual a la sugerida; si no, cambiada (exige motivo);
 *  - implícita: la primera vez que el Gestor saca la orden de «solicitada» o «en-revisión» sin decidir, se registra si mantuvo la sugerida.
 */
const DECISIONES = ['aceptada', 'cambiada', 'rechazada'];
function decision_prioridad(array $r, array $p, array $set, array $cli, string $de, string $a): array {
    $exp = $p['decisionPrioridad'] ?? null; $mot = trim((string) ($p['motivoPrioridad'] ?? ''));
    $sug = $r['prioridad_sugerida'] ?? null;
    if ($exp !== null && $exp !== '') {
        if ($cli['rol'] !== 'GM') throw new Fallo(403, 'forbidden', 'Solo el Gestor de Mantenimiento decide sobre la prioridad sugerida');
        if ($sug === null) throw new Fallo(422, 'business-rule', 'La orden no tiene prioridad sugerida: el activo no tiene IRU cargado');
        if (!in_array($exp, DECISIONES, true)) throw new Fallo(422, 'code-invalid', 'decisionPrioridad: ' . implode(' | ', DECISIONES));
        $dec = $exp;
    } elseif ($sug !== null && isset($set['prioridad'])) $dec = $set['prioridad'] === $sug ? 'aceptada' : 'cambiada';
    elseif ($sug !== null && ($r['decision_prioridad'] ?? null) === null && $cli['rol'] === 'GM' && $a !== $de && in_array($de, ['solicitada', 'en-revision'], true)) {
        $dec = $r['prioridad'] === $sug ? 'aceptada' : 'cambiada';
        $mot = $mot !== '' ? $mot : ($dec === 'aceptada' ? 'Implícita: se mantuvo la prioridad sugerida' : 'Implícita: se mantuvo la prioridad del solicitante');
    } else return [];
    if ($dec !== 'aceptada' && $mot === '') throw new Fallo(422, 'required', "Una prioridad sugerida «{$dec}» exige el motivo (motivoPrioridad)", 'Task.extension');
    return ['decision_prioridad' => $dec, 'decision_motivo' => $mot !== '' ? mb_substr($mot, 0, 255) : null, 'decision_autor' => mb_substr((string) $cli['id'], 0, 80),
            'decision_ts' => (new \DateTimeImmutable('now', new \DateTimeZone('-03:00')))->format('Y-m-d H:i:s.v')];
}

/** POST /Task/{id}/$transicion con Parameters (estado, motivo, responsable, prioridad, tipoMantenimiento, modoFalla, nota).
 *  If-Match es obligatorio, igual que en PUT (1.6.2): 428 si falta, 412 si la versión no es la actual. */
function op_transicion(string $id): never {
    $cli = exigir('Task', 'u');
    exigir_rol($cli, ['GM', 'EJ'], 'cambiar el estado de una orden');
    $j = cuerpo_json();
    if (($j['resourceType'] ?? '') !== 'Parameters') throw new Fallo(422, 'invalid', 'Se esperaba un recurso Parameters');
    $p = []; $notas = [];
    foreach ((array) ($j['parameter'] ?? []) as $x) {
        $n = (string) ($x['name'] ?? '');
        $v = $x['valueCode'] ?? $x['valueString'] ?? ($x['valueReference']['reference'] ?? null);
        if ($n === 'nota') $notas[] = (string) $v; elseif ($n !== '') $p[$n] = $v;
    }
    $ver = if_match() ?? throw new Fallo(428, 'required', 'PIM exige If-Match: W/"<versión>" para cambiar el estado de una orden (control de concurrencia)');
    $db = pdo(); $db->beginTransaction();
    try {
        $r = fila('pim_orden', $id, true) ?? throw new Fallo(404, 'not-found', "Task/$id no existe");
        solo_lectura_legado('Task', $r);
        if ((int) $r['version'] !== $ver) throw new Fallo(412, 'conflict', "La versión actual es {$r['version']}: releé la orden antes de cambiarla");
        [$set, $motivo] = transicion_set($r, $p, $cli, $notas);
        if ($set) {
            aplicar_cambios('pim_orden', $id, $set);
            $res = task_fhir(fila('pim_orden', $id));
            guardar_version('Task', $id, (int) $res['meta']['versionId'], 'update', $cli['id'], $res, $motivo);
            if (in_array($set['estado_negocio'] ?? '', ['conformada', 'rechazada', 'anulada'], true) && $r['solicitud_id']) {
                $nuevo = ($set['estado_negocio'] === 'conformada') ? 'completed' : 'revoked';
                $db->prepare('UPDATE pim_solicitud SET estado = ?, version = version + 1 WHERE id = ?')->execute([$nuevo, $r['solicitud_id']]);
                $s = fila('pim_solicitud', $r['solicitud_id']);
                guardar_version('ServiceRequest', $s['id'], (int) $s['version'], 'update', $cli['id'], sr_fhir($s), 'Orden ' . $set['estado_negocio']);
            }
        } else $res = task_fhir($r);
        $db->commit();
    } catch (\Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    responder(200, $res, MIME, cab_version($res));
}

// ================================================================== historial (PIM-FED)
function historial(string $tipo, ?string $id): never {
    $cli = exigir($tipo, 'r');
    $w = ['recurso = ?']; $a = [$tipo];
    if ($id !== null) { $w[] = 'id = ?'; $a[] = $id; }
    if (!empty($_GET['_since'])) { $f = fecha_param('ge' . preg_replace('/^(ge|gt)/', '', (string) $_GET['_since'])); $w[] = 'ts >= ?'; $a[] = $f[1]; }
    $count = max(1, min((int) cfg()['max_count'], (int) ($_GET['_count'] ?? cfg()['count_def'])));
    if ($tipo === 'Task' && ($o = org_de_cliente($cli))) { $w[] = 'id IN (SELECT id FROM pim_orden WHERE responsable_id = ?)'; $a[] = $o; }
    if ($tipo === 'ServiceRequest' && ($o = org_de_cliente($cli))) { $w[] = 'id IN (SELECT solicitud_id FROM pim_orden WHERE responsable_id = ?)'; $a[] = $o; }
    // 1.5.1 (L-405): orden ASCENDENTE y paginación real. Con `_since` el que sincroniza (PIM-8 / ITI-91) recibe los cambios más viejos
    // primero y, si hay más que `_count`, un `link next` con `_offset`: antes se devolvían los más nuevos y los viejos se perdían.
    $offset = max(0, (int) ($_GET['_offset'] ?? 0));
    $qt = pdo()->prepare('SELECT COUNT(*) FROM pim_version WHERE ' . implode(' AND ', $w)); $qt->execute($a); $total = (int) $qt->fetchColumn();
    // 1.6.2: desempate estable (ts, id, versión): dos cambios en el mismo milisegundo salen siempre en el mismo orden y ninguno se repite ni se pierde al paginar.
    // `_sort=-_lastUpdated` da el orden de FHIR R4 (el más nuevo primero); por defecto sigue el ascendente que necesita PIM-8.
    $desc = ($_GET['_sort'] ?? '') === '-_lastUpdated';
    $q = pdo()->prepare('SELECT * FROM pim_version WHERE ' . implode(' AND ', $w) . ' ORDER BY ' . ($desc ? 'ts DESC, id DESC, version DESC' : 'ts ASC, id ASC, version ASC') . " LIMIT $count OFFSET $offset"); $q->execute($a);
    $e = [];
    foreach ($q->fetchAll() as $v) $e[] = ['fullUrl' => base() . "/$tipo/{$v['id']}", 'resource' => json_decode($v['contenido'], true),
        'request' => ['method' => $v['accion'] === 'create' ? 'POST' : 'PUT', 'url' => "$tipo/{$v['id']}"],
        'response' => ['status' => $v['accion'] === 'create' ? '201 Created' : '200 OK', 'lastModified' => iso($v['ts'])]];
    $GLOBALS['iproy_pim_audit']['n'] = count($e);
    $propia = base() . "/$tipo" . ($id !== null ? "/$id" : '') . '/_history';
    $qs = array_filter(['_since' => $_GET['_since'] ?? null, '_count' => $count, '_sort' => $desc ? '-_lastUpdated' : null], fn($x) => $x !== null && $x !== '');
    $link = [['relation' => 'self', 'url' => $propia . '?' . http_build_query($qs + ['_offset' => $offset])]];
    if ($offset + count($e) < $total) $link[] = ['relation' => 'next', 'url' => $propia . '?' . http_build_query($qs + ['_offset' => $offset + $count])];
    responder(200, ['resourceType' => 'Bundle', 'id' => bin2hex(random_bytes(8)), 'type' => 'history', 'total' => $total, 'link' => $link] + ($e ? ['entry' => $e] : []));
}
