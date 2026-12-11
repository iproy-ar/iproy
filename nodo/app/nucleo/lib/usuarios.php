<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
/**
 * Usuarios, sesiones y capacidades. Un rol (AD GM EJ SO FT CI, los mismos de PIM más el administrador del nodo)
 * otorga capacidades; cada módulo declara las suyas en su manifiesto ("capacidades": {"preventivos.editar": ["GM"]}).
 * AD tiene todas. La sesión es una cookie firmada (HMAC-SHA256) HttpOnly + SameSite=Strict; las escrituras exigen
 * además el encabezado X-Nucleo (un sitio ajeno no puede enviarlo sin CORS). Contraseñas: Argon2id.
 */
declare(strict_types=1);

namespace Nucleo;

const CAPACIDADES_NUCLEO = [
    'sistema.ver' => ['GM'], 'sistema.admin' => [], 'modulos.admin' => [], 'usuarios.admin' => [],
    'bus.leer' => ['GM'], 'bus.publicar' => ['FT'], 'colmena.ver' => ['GM', 'AC'], 'colmena.usar' => ['GM'], 'colmena.admin' => [],
    'pim.usar' => ['GM', 'EJ', 'SO', 'FT', 'CI', 'AC'],
    // 1.8.1 (perfiles y roles): datos sensibles. Quien no la tiene no recibe esos campos en ninguna respuesta (ver ocultar_sensibles()).
    'datos.costos' => ['GM'],
];
/**
 * 1.8.1: campos sensibles por capacidad. Los del núcleo se quitan de TODA respuesta JSON a quien no tiene la capacidad; cada módulo suma
 * los suyos en modulo.json ("sensibles": {"datos.costos": ["valor", …]}), que se quitan solo de las respuestas de SUS rutas
 * (una palabra como «valor» es dinero en el pañol pero una medición en telemetría).
 */
const SENSIBLES_NUCLEO = [
    'datos.costos' => ['precio', 'precios', 'costo', 'costos', 'importe', 'importes', 'monto', 'montos', 'precio_unitario', 'valor_reponer', 'presupuesto'],
];
/** 1.8.1: rol de la app → rol con que opera en el Servidor PIM propio. AD es gestor; AC (auditor central) solo consulta. */
/** Rol PIM con el que la app opera en el Servidor PIM en nombre del usuario. */
function rol_pim(string $rol): string { return match ($rol) { 'AD' => 'GM', 'AC' => 'CI', default => $rol }; }

function capacidades(): array {
    $c = CAPACIDADES_NUCLEO + CAPACIDADES_CATALOGOS;
    foreach (activos() as $m) foreach ((array) $m['capacidades'] as $cap => $roles) $c[$cap] = array_values(array_unique(array_merge($c[$cap] ?? [], (array) $roles)));
    return $c;
}
/**
 * 1.8.1: perfil del usuario (módulo «widgets»: qué accesos ve) y lo que el perfil le suma o le quita a su rol. Sin el módulo, sin perfil.
 * En «Ver como» por perfil, el usuario simulado trae el perfil en «_perfil».
 */
function perfil_usuario(array $u): ?array {
    $usr = (string) ($u['usuario'] ?? '');
    $k = array_key_exists('_perfil', $u) ? '#' . (string) $u['_perfil'] : $usr;
    if (array_key_exists($k, $GLOBALS['nucleo_cache']['perfil'] ?? [])) return $GLOBALS['nucleo_cache']['perfil'][$k];
    $r = null;
    if (modulo('widgets') && ($u['_perfil'] ?? null) !== '') {
        try {
            $r = array_key_exists('_perfil', $u)
                ? fila('SELECT id, nombre, activo, cap_extra, cap_bloqueadas FROM wid_perfil WHERE id = ?', [(string) $u['_perfil']])
                : fila('SELECT p.id, p.nombre, p.activo, p.cap_extra, p.cap_bloqueadas FROM wid_usuario x JOIN wid_perfil p ON p.id = x.perfil WHERE x.usuario = ?', [$usr]);
        } catch (\Throwable) { $r = null; }   // base todavía sin la migración 002 de widgets
    }
    $l = fn($v) => array_values(array_filter(explode(',', (string) $v)));
    if ($r) $r = ['id' => (string) $r['id'], 'nombre' => (string) $r['nombre'], 'activo' => (bool) (int) $r['activo'],
        'extra' => (int) $r['activo'] ? $l($r['cap_extra'] ?? '') : [], 'bloqueadas' => (int) $r['activo'] ? $l($r['cap_bloqueadas'] ?? '') : []];
    return $GLOBALS['nucleo_cache']['perfil'][$k] = $r;
}
/** Permisos propios de un usuario (1.7.0): lo que se le suma y lo que se le quita respecto de su rol. Se leen de la base en cada pedido. */
function permisos_propios(string $usuario): array {
    if (!isset($GLOBALS['nucleo_cache']['perm'][$usuario])) {
        try { $r = fila('SELECT cap_extra, cap_bloqueadas FROM nucleo_usuario WHERE usuario = ?', [$usuario]); } catch (\Throwable) { $r = null; }   // base todavía sin la migración 006
        $l = fn($v) => array_values(array_filter(explode(',', (string) $v)));
        $GLOBALS['nucleo_cache']['perm'][$usuario] = ['extra' => $l($r['cap_extra'] ?? ''), 'bloqueadas' => $l($r['cap_bloqueadas'] ?? '')];
    }
    return $GLOBALS['nucleo_cache']['perm'][$usuario];
}
/** Capacidades que se pueden dar «de más» a una persona: nunca las reservadas al administrador (sin roles) ni las pim.*, que el Servidor PIM decide por el rol. */
function concedible(string $cap): bool {
    $r = capacidades()[$cap] ?? null;
    if ($r === null || str_starts_with($cap, 'pim.')) return false;
    return $r !== [] || in_array($cap, concedibles(), true);
}
/** 1.8.1: capacidades que por defecto tiene solo el administrador (sin roles) pero que él puede habilitar a un perfil o a una persona:
 *  modulo.json "concedibles": ["widgets.flotar"]. Nunca las del núcleo (sistema.admin, usuarios.admin…), que no se delegan. */
function concedibles(): array {
    $l = [];
    foreach (activos() as $m) foreach ((array) ($m['concedibles'] ?? []) as $cap) if (isset($m['capacidades'][$cap])) $l[] = (string) $cap;
    return array_values(array_unique($l));
}
function validar_caps(mixed $v, bool $extra): string {
    $l = array_values(array_unique(array_filter(array_map('trim', is_array($v) ? $v : explode(',', (string) $v)))));
    foreach ($l as $c) {
        if (!isset(capacidades()[$c])) throw new Fallo(422, "No existe la capacidad «{$c}»");
        if ($extra && !concedible($c)) throw new Fallo(422, "«{$c}» no se puede dar a una persona: depende del rol");
    }
    return implode(',', $l);
}
/** 1.8.1: capacidades «exclusivas» de un rol (modulo.json "exclusivas"): el administrador NO las tiene por serlo; solo quien tiene
 *  ese rol o a quien se le dio la capacidad a propósito (permisos propios). P. ej. ver los datos de otros nodos = solo el auditor central. */
function exclusivas(): array {
    $l = [];
    foreach (activos() as $m) foreach ((array) ($m['exclusivas'] ?? []) as $cap) $l[] = (string) $cap;
    return array_values(array_unique($l));
}
/**
 * ¿Puede? Orden (1.8.1): lo propio de la persona gana (bloqueo antes que extra), después lo de su perfil (ídem) y por último su rol.
 * El administrador tiene todo salvo las «exclusivas»; un perfil no le quita nada (sí sus permisos propios, a propósito, en «datos.*»).
 */
function puede(string $cap, ?array $u = null): bool {
    $u ??= $GLOBALS['nucleo_usuario'] ?? null;
    if (!$u) return false;
    $p = array_key_exists('_perfil', $u) ? ['extra' => [], 'bloqueadas' => []] : permisos_propios((string) ($u['usuario'] ?? ''));
    if ($u['rol'] === 'AD') {
        if (str_starts_with($cap, 'datos.') && in_array($cap, $p['bloqueadas'], true)) return false;
        return !in_array($cap, exclusivas(), true) || (in_array($cap, $p['extra'], true) && concedible($cap));
    }
    if (in_array($cap, $p['bloqueadas'], true)) return false;
    if (in_array($cap, $p['extra'], true) && concedible($cap)) return true;
    if ($pf = perfil_usuario($u)) {
        if (in_array($cap, $pf['bloqueadas'], true)) return false;
        if (in_array($cap, $pf['extra'], true) && concedible($cap)) return true;
    }
    return in_array($u['rol'], capacidades()[$cap] ?? [], true);
}
/** Capacidades efectivas de un usuario (las que figuran en la sesión). */
function capacidades_de(array $u): array { return array_keys(array_filter(capacidades(), fn($roles, $cap) => puede($cap, $u), ARRAY_FILTER_USE_BOTH)); }

// ---------------------------------------------------------------- datos sensibles (1.8.1)
/** Campos sensibles que van con cada capacidad: los del núcleo más los del módulo cuya ruta responde. */
function sensibles(?string $modulo = null): array {
    $s = SENSIBLES_NUCLEO;
    if ($modulo !== null && ($m = modulo($modulo))) foreach ((array) ($m['sensibles'] ?? []) as $cap => $claves) $s[$cap] = array_values(array_unique(array_merge($s[$cap] ?? [], (array) $claves)));
    return $s;
}
/** Capacidades «datos.*» que este usuario NO tiene (la app oculta esas columnas y botones). */
function ocultos(?array $u = null): array {
    $u ??= $GLOBALS['nucleo_usuario'] ?? null;
    return $u ? array_values(array_filter(array_keys(SENSIBLES_NUCLEO), fn($c) => !puede($c, $u))) : [];
}
/** Quita, a cualquier profundidad, las claves sensibles que el usuario no puede ver. Cuenta lo quitado en $n. */
function ocultar_sensibles(mixed $d, array $claves, int &$n = 0): mixed {
    if (!is_array($d)) return $d;
    foreach ($d as $k => $v) {
        if (is_string($k) && isset($claves[$k])) { unset($d[$k]); $n++; continue; }
        if (is_array($v)) $d[$k] = ocultar_sensibles($v, $claves, $n);
    }
    return $d;
}
/** Filtro de salida: lo llama responder() con todo lo que va a devolver. */
function filtrar_respuesta(array $datos): array {
    $u = $GLOBALS['nucleo_usuario'] ?? null;
    if (!$u) return $datos;
    $claves = [];
    foreach (sensibles($GLOBALS['nucleo_modulo_actual'] ?? null) as $cap => $l) if (!puede($cap, $u)) foreach ($l as $k) $claves[$k] = true;
    if (!$claves) return $datos;
    $n = 0; $datos = ocultar_sensibles($datos, $claves, $n);
    if ($n && !headers_sent()) header('X-Nucleo-Ocultos: ' . $n);
    return $datos;
}
function exigir(string $cap): array {
    $u = $GLOBALS['nucleo_usuario'] ?? null;
    if (!$u) throw new Fallo(401, 'Ingresá con tu usuario');
    if (!puede($cap, $u)) throw new Fallo(403, "Tu rol ({$u['rol']}) no tiene la capacidad «{$cap}»");
    return $u;
}

// ---------------------------------------------------------------- sesión
function clave_sesion(): string { return hash_hmac('sha256', 'nucleo-sesion', (string) (\nodo_cfg()['session_secret'] ?? '')); }
/** Huella corta de la contraseña: si la contraseña cambia (o se recupera), las sesiones anteriores dejan de valer (1.6.0). */
function huella_clave(?string $hash): ?string { return $hash ? substr(hash('sha256', $hash), 0, 12) : null; }
function emitir_token(array $u, int $segundos): string {
    $d = ['u' => $u['usuario'], 'r' => $u['rol'], 'exp' => time() + $segundos, 'n' => bin2hex(random_bytes(6))];
    if (!empty($u['clave_hash'])) $d['k'] = huella_clave($u['clave_hash']);
    $p = b64u(json_encode($d));
    return $p . '.' . b64u(hash_hmac('sha256', $p, clave_sesion(), true));
}
function leer_token(string $t): ?array {
    if (!preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/', $t, $m)) return null;
    if (!hash_equals(b64u(hash_hmac('sha256', $m[1], clave_sesion(), true)), $m[2])) return null;
    $p = json_decode(b64u_dec($m[1]), true);
    if (!is_array($p) || ($p['exp'] ?? 0) < time()) return null;
    $u = fila('SELECT usuario, nombre, rol, organizacion, cambiar_clave, clave_hash FROM nucleo_usuario WHERE usuario = ? AND activo = 1', [$p['u'] ?? '']);
    if (!$u || $u['rol'] !== $p['r']) return null;         // si le cambiaron el rol, la sesión vieja ya no vale
    if (isset($p['k']) && !hash_equals((string) huella_clave($u['clave_hash']), (string) $p['k'])) return null;   // cambió la contraseña
    unset($u['clave_hash']); return $u;
}
/** Identifica al que llama: lanzador (tick), token Bearer de integración o cookie de sesión. */
function autenticar(): ?array {
    if (es_tick()) return $GLOBALS['nucleo_usuario'] = ['usuario' => 'sistema', 'nombre' => 'Lanzador del nodo', 'rol' => 'AD', 'organizacion' => null];
    $h = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (str_starts_with($h, 'Bearer ') && ($u = leer_token(substr($h, 7)))) return $GLOBALS['nucleo_usuario'] = $u + ['via' => 'token'];
    $c = (string) ($_COOKIE['nucleo_s'] ?? '');
    if ($c !== '' && ($u = leer_token($c))) {
        $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($m !== 'GET' && $m !== 'HEAD' && ($_SERVER['HTTP_X_NUCLEO'] ?? '') !== '1') throw new Fallo(403, 'Pedido sin el encabezado X-Nucleo (protección CSRF)');
        return $GLOBALS['nucleo_usuario'] = ver_como($u + ['via' => 'sesion']);
    }
    return null;
}

// ---------------------------------------------------------------- «Ver como» (1.8.1, como ver_como.js del sistema anterior)
/**
 * El administrador mira el sistema como otra persona, o como una combinación de perfil, rol y empresa/área, en SOLO LECTURA.
 * La app manda la cabecera X-Ver-Como: «u:<usuario>» o «p:<perfil>;r:<rol>;a:<organización>» (cualquiera de las tres).
 * Sin rol de administrador (real, con sesión) la cabecera se ignora. Mientras dura, el servidor contesta con las capacidades,
 * el perfil y los datos sensibles del objetivo, y rechaza toda escritura (403 «ver-como»), salvo salir y armar documentos.
 */
function ver_como_spec(string $h): array {
    $s = [];
    foreach (explode(';', $h) as $par) {
        [$k, $v] = array_pad(explode(':', $par, 2), 2, '');
        $k = trim($k); $v = trim($v);
        if ($v !== '' && in_array($k, ['u', 'p', 'r', 'a'], true)) $s[$k] = mb_substr($v, 0, 80);
    }
    return $s;
}
function ver_como(array $real): array {
    $h = trim((string) ($_SERVER['HTTP_X_VER_COMO'] ?? ''));
    if ($h === '' || ($real['rol'] ?? '') !== 'AD') return $real;
    $s = ver_como_spec($h);
    if (!$s) throw new Fallo(422, 'Ver como: elegí una persona, o un perfil, un rol o una empresa/área', 'ver-como');
    $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $ruta = rtrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');
    $libre = in_array("$m $ruta", ['DELETE /api/sesion', 'POST /api/sesion', 'POST /api/docx', 'POST /api/m/reportes/docx'], true);
    if (!in_array($m, ['GET', 'HEAD'], true) && !$libre)
        throw new Fallo(403, 'Estás en «Ver como»: es solo para mirar. Salí de «Ver como» para guardar cambios.', 'ver-como');
    if (isset($s['u'])) {
        $o = fila('SELECT usuario, nombre, rol, organizacion FROM nucleo_usuario WHERE usuario = ?', [$s['u']]) ?? throw new Fallo(404, "Ver como: no existe el usuario «{$s['u']}»", 'ver-como');
        $s = ['u' => $o['usuario']];
    } else {
        $rol = $s['r'] ?? 'CI';
        if (!isset(ROLES[$rol])) throw new Fallo(422, 'Ver como: rol ' . implode(' | ', array_keys(ROLES)), 'ver-como');
        $o = ['usuario' => 'ver-como', 'nombre' => 'Ver como', 'rol' => $rol, 'organizacion' => $s['a'] ?? null];
        if (isset($s['p'])) {
            $ok = modulo('widgets') ? fila('SELECT id FROM wid_perfil WHERE id = ?', [$s['p']]) : null;
            if (!$ok) throw new Fallo(404, "Ver como: no existe el perfil «{$s['p']}»", 'ver-como');
            $o['_perfil'] = $s['p'];
        } else $o['_perfil'] = '';   // simulado sin perfil: no hereda nada de la base
    }
    return $o + ['cambiar_clave' => 0, 'via' => $real['via'] ?? 'sesion',
        '_real' => ['usuario' => (string) $real['usuario'], 'nombre' => (string) ($real['nombre'] ?? $real['usuario'])], '_ver_como' => $s];
}
/** Opciones para armar el «Ver como» (solo el administrador real). */
function ver_como_opciones(): array {
    $pf = []; $us = [];
    $conPerfil = modulo('widgets') !== null;
    try { if ($conPerfil) $pf = filas('SELECT id AS codigo, nombre, color, activo FROM wid_perfil ORDER BY nombre'); } catch (\Throwable) { $pf = []; }
    $sql = $conPerfil ? 'SELECT u.usuario, u.nombre, u.rol, u.organizacion, u.activo, x.perfil FROM nucleo_usuario u LEFT JOIN wid_usuario x ON x.usuario = u.usuario ORDER BY u.nombre'
                      : 'SELECT usuario, nombre, rol, organizacion, activo, NULL AS perfil FROM nucleo_usuario ORDER BY nombre';
    try { $us = filas($sql); } catch (\Throwable) { $us = filas('SELECT usuario, nombre, rol, organizacion, activo, NULL AS perfil FROM nucleo_usuario ORDER BY nombre'); }
    $areas = array_values(array_unique(array_filter(array_column($us, 'organizacion'))));
    sort($areas);
    return ['usuarios' => $us, 'perfiles' => $pf, 'roles' => ROLES, 'areas' => $areas];
}
function ingresar(string $usuario, string $clave): array {
    $u = fila('SELECT * FROM nucleo_usuario WHERE usuario = ?', [$usuario]);
    if ($u && $u['bloqueado_hasta'] && strtotime($u['bloqueado_hasta']) > time()) throw new Fallo(429, 'Usuario bloqueado unos minutos por intentos fallidos');
    if (!$u || !$u['activo'] || !password_verify($clave, $u['clave_hash'])) {
        if ($u) q('UPDATE nucleo_usuario SET intentos = intentos + 1, bloqueado_hasta = IF(intentos + 1 >= 5, DATE_ADD(NOW(), INTERVAL 5 MINUTE), NULL) WHERE usuario = ?', [$usuario]);
        usleep(random_int(200000, 400000));
        throw new Fallo(401, 'Usuario o contraseña incorrectos');
    }
    // 1.6.0: clave temporal del administrador → vence a las 72 h y obliga a cambiarla al entrar
    if ((int) ($u['cambiar_clave'] ?? 0) && $u['clave_vence'] && strtotime((string) $u['clave_vence']) < time())
        throw new Fallo(401, 'La contraseña temporal venció: pedile otra al administrador', 'clave-temporal-vencida');
    q('UPDATE nucleo_usuario SET intentos = 0, bloqueado_hasta = NULL, ultimo_ingreso = NOW() WHERE usuario = ?', [$usuario]);
    if (password_needs_rehash($u['clave_hash'], PASSWORD_ARGON2ID)) q('UPDATE nucleo_usuario SET clave_hash = ? WHERE usuario = ?', [password_hash($clave, PASSWORD_ARGON2ID), $usuario]);
    fijar_sesion($u);
    $GLOBALS['nucleo_usuario'] = $u;
    asentar('usuario.ingreso', [], $usuario, $usuario);
    return ['usuario' => $u['usuario'], 'nombre' => $u['nombre'], 'rol' => $u['rol'], 'cambiar_clave' => (bool) (int) ($u['cambiar_clave'] ?? 0)];
}
function fijar_sesion(array $u): void {
    $seguro = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off';
    setcookie('nucleo_s', emitir_token($u, 8 * 3600), ['expires' => time() + 8 * 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => $seguro]);
}
function salir(): void { setcookie('nucleo_s', '', ['expires' => 1, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict']); }

// ---------------------------------------------------------------- alta y cambios
function validar_clave(string $c): void {
    if (mb_strlen($c) < 10) throw new Fallo(422, 'La contraseña debe tener al menos 10 caracteres');
}
/**
 * Garantiza que la organización de un Ejecutor exista en el directorio PIM (pim-empresa), para que aparezca como
 * «Responsable» al asignar una orden. Sin código, se arma uno a partir del usuario (EJ-ANA-PEREZ) con el nombre visible.
 */
function organizacion_ejecutor(string $usuario, string $nombre, string $codigo): string {
    $codigo = trim($codigo);
    if ($codigo === '') $codigo = 'EJ-' . strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '-', sin_tildes($usuario)), '-'));
    if (!preg_match('/^[A-Za-z0-9._-]{2,40}$/', $codigo)) throw new Fallo(422, 'Organización: código de 2 a 40 caracteres (letras, números, . _ -)');
    $r = pim('GET', 'Organization?identifier=' . rawurlencode($codigo) . '&_count=1', null, ['rol' => 'GM']);
    if (!empty($r['cuerpo']['entry'])) return $codigo;
    $pc = json_decode((string) @file_get_contents(dirname(dir_datos()) . '/pim/config.json'), true) ?: [];
    $ns = rtrim((string) ($pc['ns'] ?? 'https://iproy.com.ar/fhir'), '/'); if ($ns === 'https://iproy.com.ar/pim') $ns = 'https://iproy.com.ar/fhir';
    $c = pim('POST', 'Organization', ['resourceType' => 'Organization', 'identifier' => [['system' => $ns . '/sid/empresa', 'value' => $codigo]],
        'name' => mb_substr(trim($nombre) !== '' ? trim($nombre) : $codigo, 0, 120), 'active' => true,
        'type' => [['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/organization-type', 'code' => 'bus']]]]], ['rol' => 'GM']);
    if ($c['http'] >= 400) throw new Fallo(502, 'No se pudo crear la organización del Ejecutor en el PIM: ' . ($c['cuerpo']['issue'][0]['diagnostics'] ?? "HTTP {$c['http']}"));
    asentar('usuario.organizacion', ['codigo' => $codigo, 'organization' => $c['cuerpo']['id'] ?? null], $usuario);
    return $codigo;
}

function guardar_usuario(array $d, bool $nuevo): array {
    $u = (string) ($d['usuario'] ?? '');
    if (!preg_match('/^[a-z0-9._-]{3,60}$/', $u)) throw new Fallo(422, 'usuario: 3-60 caracteres (minúsculas, números, . _ -)');
    $rol = (string) ($d['rol'] ?? '');
    if ($nuevo || isset($d['rol'])) if (!isset(ROLES[$rol])) throw new Fallo(422, 'rol: ' . implode(' | ', array_keys(ROLES)));
    // 1.6.0: un Ejecutor queda siempre en la lista de responsables de las órdenes: su organización se crea en el PIM si no existe
    $rolEfectivo = $rol ?: (string) (valor('SELECT rol FROM nucleo_usuario WHERE usuario = ?', [$u]) ?? '');
    if ($rolEfectivo === 'EJ' && ($nuevo || array_key_exists('organizacion', $d) || isset($d['rol'])))
        $d['organizacion'] = organizacion_ejecutor($u, (string) ($d['nombre'] ?? (valor('SELECT nombre FROM nucleo_usuario WHERE usuario = ?', [$u]) ?? $u)),
            (string) ($d['organizacion'] ?? (valor('SELECT organizacion FROM nucleo_usuario WHERE usuario = ?', [$u]) ?? '')));
    if ($nuevo) {
        if (fila('SELECT 1 FROM nucleo_usuario WHERE usuario = ?', [$u])) throw new Fallo(409, "Ya existe el usuario $u");
        validar_clave((string) ($d['clave'] ?? ''));
        q('INSERT INTO nucleo_usuario (usuario, nombre, rol, organizacion, clave_hash, email, cambiar_clave) VALUES (?,?,?,?,?,?,?)',
          [$u, mb_substr(trim((string) ($d['nombre'] ?? $u)), 0, 120), $rol, ($d['organizacion'] ?? '') ?: null, password_hash((string) $d['clave'], PASSWORD_ARGON2ID),
           email_valido($d['email'] ?? null), !empty($d['cambiar_clave']) ? 1 : 0]);
        asentar('usuario.alta', ['rol' => $rol], $u);
    } else {
        $act = fila('SELECT * FROM nucleo_usuario WHERE usuario = ?', [$u]) ?? throw new Fallo(404, "No existe $u");
        $set = []; $a = [];
        foreach (['nombre', 'rol', 'organizacion'] as $k) if (array_key_exists($k, $d)) { $set[] = "$k = ?"; $a[] = $d[$k] === '' ? null : $d[$k]; }
        if (array_key_exists('email', $d)) { $set[] = 'email = ?'; $a[] = email_valido($d['email']); }
        if (array_key_exists('activo', $d)) { $set[] = 'activo = ?'; $a[] = $d['activo'] ? 1 : 0; }
        if (array_key_exists('cap_extra', $d)) { $set[] = 'cap_extra = ?'; $a[] = validar_caps($d['cap_extra'], true) ?: null; }
        if (array_key_exists('cap_bloqueadas', $d)) { $set[] = 'cap_bloqueadas = ?'; $a[] = validar_caps($d['cap_bloqueadas'], false) ?: null; }
        unset($GLOBALS['nucleo_cache']['perm'][$u]);
        if (!empty($d['clave'])) { validar_clave((string) $d['clave']); $set[] = 'clave_hash = ?'; $a[] = password_hash((string) $d['clave'], PASSWORD_ARGON2ID); $set[] = 'intentos = 0, bloqueado_hasta = NULL, cambiar_clave = 0, clave_vence = NULL'; }
        if ($set) { $a[] = $u; q('UPDATE nucleo_usuario SET ' . implode(', ', $set) . ' WHERE usuario = ?', $a); }
        asentar('usuario.cambio', array_diff_key($d, ['clave' => 1]) + (!empty($d['clave']) ? ['clave' => 'cambiada'] : []), $u);
    }
    if (array_key_exists('perfil', $d)) perfil_asignar($u, trim((string) ($d['perfil'] ?? '')));   // 1.8.1
    $r = fila('SELECT usuario, nombre, rol, organizacion, email, activo, cambiar_clave, ultimo_ingreso, creado, cap_extra, cap_bloqueadas FROM nucleo_usuario WHERE usuario = ?', [$u]);
    if ($r && modulo('widgets')) { try { $r['perfil'] = valor('SELECT perfil FROM wid_usuario WHERE usuario = ?', [$u]); } catch (\Throwable) { /* sin la tabla */ } }
    return $r;
}
/**
 * 1.8.1: lista de usuarios para «Configuración › Usuarios», con su perfil (módulo widgets) y las listas para elegir
 * perfil y empresa/área (como «Empresa / área» del editor de usuarios del sistema anterior: de la lista, o una nueva).
 */
function usuarios_lista(): array {
    $conW = modulo('widgets') !== null;
    $cols = 'u.usuario, u.nombre, u.rol, u.organizacion, u.email, u.activo, u.cambiar_clave, u.ultimo_ingreso, u.creado, u.cap_extra, u.cap_bloqueadas';
    try { $us = $conW ? filas("SELECT $cols, x.perfil FROM nucleo_usuario u LEFT JOIN wid_usuario x ON x.usuario = u.usuario ORDER BY u.usuario")
                      : filas("SELECT $cols, NULL AS perfil FROM nucleo_usuario u ORDER BY u.usuario"); }
    catch (\Throwable) { $us = filas("SELECT $cols, NULL AS perfil FROM nucleo_usuario u ORDER BY u.usuario"); }
    $pf = [];
    try { if ($conW) $pf = filas('SELECT id, nombre, color, activo, cap_extra, cap_bloqueadas FROM wid_perfil ORDER BY nombre'); } catch (\Throwable) { $pf = []; }
    return ['usuarios' => $us, 'roles' => ROLES, 'perfiles' => $pf, 'con_perfiles' => $conW, 'sin_perfil' => $conW ? (string) (cfg_modulo('widgets')['sin_perfil'] ?? 'nada') : 'rol', 'organizaciones' => organizaciones_elegibles(array_column($us, 'organizacion'))];
}
/** Empresas y áreas para elegir: las organizaciones del directorio PIM más las que ya usan los usuarios. */
function organizaciones_elegibles(array $enUso = []): array {
    $l = [];
    try {
        $r = pim('GET', 'Organization?_count=500', null, ['rol' => 'GM', 'timeout' => 8]);
        foreach ((array) ($r['cuerpo']['entry'] ?? []) as $e) {
            $o = $e['resource'] ?? []; $cod = '';
            foreach ((array) ($o['identifier'] ?? []) as $i) if (str_ends_with((string) ($i['system'] ?? ''), '/sid/empresa') || $cod === '') $cod = (string) ($i['value'] ?? $cod);
            if ($cod !== '' && ($o['active'] ?? true) !== false) $l[$cod] = ['codigo' => $cod, 'nombre' => (string) ($o['name'] ?? $cod)];
        }
    } catch (\Throwable) { /* sin PIM: solo las que ya están en uso */ }
    foreach ($enUso as $c) if ($c !== null && $c !== '' && !isset($l[$c])) $l[$c] = ['codigo' => (string) $c, 'nombre' => (string) $c];
    uasort($l, fn($a, $b) => strcasecmp($a['nombre'], $b['nombre']));
    return array_values($l);
}
/** 1.8.1: asigna (o quita, con '') el perfil de un usuario desde «Usuarios»; lo guarda el módulo widgets, dueño de los perfiles. */
function perfil_asignar(string $usuario, string $perfil): void {
    if (!modulo('widgets')) throw new Fallo(409, 'Para asignar perfiles hace falta el módulo «Widgets y tablero»');
    incluir('widgets');
    \Modulos\Widgets\asignar_perfil($usuario, $perfil, (array) ($GLOBALS['nucleo_usuario'] ?? []));
    unset($GLOBALS['nucleo_cache']['perfil'][$usuario]);
}
function email_valido(mixed $e): ?string {
    $e = trim((string) ($e ?? '')); if ($e === '') return null;
    if (mb_strlen($e) > 160 || !filter_var($e, FILTER_VALIDATE_EMAIL)) throw new Fallo(422, 'El correo electrónico no es válido');
    return mb_strtolower($e);
}
