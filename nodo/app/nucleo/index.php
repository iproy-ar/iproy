<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
/**
 * Núcleo iProy · API del nodo (/api/*). Toda la API es JSON. Mapa:
 *
 *  públicas   GET  /api                       producto, versión, protocolo, módulos
 *             GET  /api/fuente                dónde obtener el código fuente (AGPL-3.0 §13)
 *             GET  /api/colmena/identidad     identidad pública del nodo (claves y huella)
 *             POST /api/colmena/sobre         entrada de sobres de otros nodos (autenticados por firma)
 *  sesión     POST /api/sesion {usuario, clave} · GET /api/sesion · DELETE /api/sesion · POST /api/sesion/clave
 *  proc       GET  /api/proc/{sistema|modulos|tareas|bus|diario|vinculos|capacidades|rpc} · POST /api/proc/diario/verificar
 *  qr         GET  /api/qr?texto=   SVG del código QR (ola 3c)
 *  módulos    POST /api/modulos/{id}/{activar|desactivar} · GET|PUT /api/modulos/{id}/config · GET /api/modulos/{id}/ui.js
 *             POST /api/tareas/{modulo:tarea}/ejecutar
 *  bus        GET  /api/bus/eventos?desde=&tema= · POST /api/bus/publicar {tema, datos}
 *  usuarios   GET|POST /api/usuarios · PUT /api/usuarios/{u} · POST /api/usuarios/{u}/token {dias} · POST /api/usuarios/{u}/clave-temporal
 *  recuperar  GET /api/recuperar/opciones · POST /api/recuperar/{codigo|email|enlace} (públicas) · GET|POST /api/sesion/codigos
 *             GET|PUT /api/config/correo · POST /api/config/correo/prueba {para}   (1.6.0)
 *  PIM        /api/pim/{ruta FHIR}            la API PIM con el rol del usuario (en el mismo proceso)
 *  colmena    GET /api/colmena/vinculos · POST /api/colmena/vincular {destino} · POST /api/colmena/vinculos/{par}/{aceptar|revocar|rol|ping}
 *             POST /api/colmena/rpc {par, metodo, ruta, cuerpo, esperar} · GET /api/colmena/rpc/{id} · POST /api/colmena/evento {par, tema, datos}
 *             GET /api/colmena/cola · POST /api/colmena/cola/reintentar · DELETE /api/colmena/cola/{id}   cola de salida (1.6.3)
 *             GET|PUT /api/colmena/config {hub:{url,activo,codigo}, url_publica, malla:{hub_propio, modo}} · POST /api/colmena/hub/{registrar|buzon}
 *             GET /api/colmena/malla · POST /api/colmena/malla/sondear    malla (1.7.0): hub propio, hubs alcanzados y caminos por vínculo
 *  hub propio GET|POST /colmena-hub/index.php?r=…    el mismo protocolo del hub central, para los nodos con vínculo activo (lib/malla.php)
 *  apariencia GET /api/apariencia (pública: logo, institución, fondo del ingreso) · GET /api/apariencia/imagen/{archivo}
 *             GET /api/perfil · PUT /api/perfil {nombre, vista, fondo, opacidad, recientes, widgets_ocultos} · POST /api/perfil/fondo (imagen cruda)
 *             POST /api/sesion/config {clave} (2 h) · GET|PUT /api/config/apariencia · POST /api/config/imagen/{logo|fondo_login|fondo_tablero}
 *  catálogos  GET /api/catalogos[?valores=a,b] · GET /api/catalogos/{k}[?padre=&todos=1] · POST /api/catalogos/{k} {texto, padre, sigla}
 *             PUT /api/catalogos/{k}/{codigo} {texto, sigla, orden, activo}   listas desplegables editables (1.6.0)
 *  actualiz.  GET /api/actualizacion · POST /api/actualizacion/{buscar|bajar|subir|aplicar|volver} · DELETE /api/actualizacion/paquete
 *             PUT /api/actualizacion/config {revisar_auto}   versión nueva sobre lo instalado (1.7.0; lib/actualizacion.php)
 *             POST /api/actualizacion/{revisar|permiso}   1.8.1: permisos antes de actualizar y pedido de los que faltan (UAC / pkexec)
 *  módulos    /api/m/{modulo}/{ruta}          rutas propias de cada módulo (rutas.php)
 *  internas   POST /api/nucleo/{arranque|tick|usuario}   solo el lanzador (127.0.0.1 + token del worker)
 */
declare(strict_types=1);

namespace Nucleo;

require __DIR__ . '/lib/nucleo.php';
cargar();

header('X-Content-Type-Options: nosniff');
try {
    $ruta = rtrim(rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH)), '/');
    $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $p = array_values(array_filter(explode('/', substr($ruta, strlen('/api'))), 'strlen'));
    $u = autenticar();
    $c = fn(string $k, $d = null) => cuerpo()[$k] ?? $d;
    $es = fn(string $metodo, string ...$partes) => $m === $metodo && count($p) === count($partes) && !array_filter($partes, fn($x, $i) => $x !== '*' && $x !== $p[$i], ARRAY_FILTER_USE_BOTH);

    // ---------------------------------------------------------------- públicas
    if ($p === [] && $m === 'GET') {
        $pr = producto();
        responder(200, ['producto' => $pr['nombre'], 'version' => $pr['version'], 'nucleo' => VERSION, 'abi' => ABI, 'protocolo' => PROTOCOLO,
            'nodo' => nodo()['id'], 'nombre' => nodo()['nombre'], 'licencia' => $pr['licencia'], 'fuente' => $pr['fuente'],
            'modulos' => array_map(fn($x) => ['id' => $x['id'], 'version' => $x['version'], 'estabilidad' => $x['estabilidad']], array_values(activos())),
            'contaminado' => (bool) contaminado()]);
    }
    if ($es('GET', 'fuente')) {
        $pr = producto();
        responder(200, ['licencia' => $pr['licencia'], 'fuente' => $pr['fuente'], 'version' => $pr['version'], 'base' => $pr['base'],
            'aviso' => 'Este programa es software libre (AGPL-3.0-or-later). Quien lo use por red tiene derecho a recibir el código fuente correspondiente, incluidas las modificaciones.']);
    }
    if ($es('GET', 'colmena', 'identidad')) { if (modo_red() === 'aislado') throw new Fallo(503, 'Este nodo está aislado de la colmena'); responder(200, identidad_publica()); }
    if ($es('GET', 'apariencia')) responder(200, ['ok' => true] + apariencia_publica());
    if ($es('GET', 'apariencia', 'imagen', '*')) servir_imagen($p[2]);
    // 1.8.1 (parte 13): hoja pública de un módulo, la que abre un código QR impreso (p. ej. un pedido de insumos): clave de 32 hexadecimales, solo lectura
    if ($es('GET', 'hoja', '*', '*')) servir_hoja($p[1], $p[2]);
    if ($es('POST', 'colmena', 'sobre')) {
        // 1.7.0 (malla): fuera del modo «malla» nada entra directo a este equipo (solo lo que el nodo va a buscar al hub central)
        if (modo_red() !== 'malla') throw new Fallo(503, modo_red() === 'aislado' ? 'Este nodo está aislado de la colmena' : 'Este nodo solo recibe por el hub central');
        $r = recibir_sobre(cuerpo(), 'lan');
        responder(200, ['ok' => true, 'sobre' => $r]);
    }

    // ---------------------------------------------------------------- internas (lanzador)
    if (($p[0] ?? '') === 'nucleo') {
        if (!es_tick()) throw new Fallo(403, 'Solo el lanzador del nodo');
        if ($es('POST', 'nucleo', 'arranque')) responder(200, ['ok' => true] + arrancar());
        if ($es('POST', 'nucleo', 'tick')) responder(200, ['ok' => true, 'hecho' => tick()]);
        if ($es('POST', 'nucleo', 'usuario')) responder(200, ['ok' => true, 'usuario' => guardar_usuario(cuerpo(), !fila('SELECT 1 FROM nucleo_usuario WHERE usuario = ?', [(string) $c('usuario', '')]))]);
    }

    // ---------------------------------------------------------------- sesión
    if ($es('POST', 'sesion')) responder(200, ['ok' => true] + ingresar((string) $c('usuario', ''), (string) $c('clave', '')));
    // recuperación de contraseña (1.6.0, públicas): código de un solo uso, enlace por correo o clave temporal del administrador
    if ($es('GET', 'recuperar', 'opciones')) responder(200, ['ok' => true] + recuperacion_opciones());
    if ($es('POST', 'recuperar', 'codigo')) responder(200, ['ok' => true] + recuperar_con_codigo((string) $c('usuario', ''), (string) $c('codigo', ''), (string) $c('nueva', '')));
    if ($es('POST', 'recuperar', 'email')) responder(200, ['ok' => true] + pedir_enlace((string) $c('usuario', '')));
    if ($es('POST', 'recuperar', 'enlace')) responder(200, ['ok' => true] + recuperar_con_enlace((string) $c('token', ''), (string) $c('nueva', '')));
    if ($es('DELETE', 'sesion')) { salir(); responder(200, ['ok' => true]); }
    if ($es('GET', 'sesion')) {
        if (!$u) responder(200, ['ok' => false, 'producto' => producto()['nombre'], 'nodo' => nodo()]);
        $caps = capacidades_de($u);
        // 1.8.1: perfil, datos sensibles ocultos y, en «Ver como», quién mira y a quién
        $pf = perfil_usuario($u); $vc = null;
        if (isset($u['_ver_como'])) {
            $vc = ['real' => $u['_real'], 'objetivo' => $u['_ver_como']];
            if ($es('GET', 'sesion')) asentar('usuario.ver_como', $u['_ver_como'], $u['usuario'], $u['_real']['usuario']);
        }
        $ui = [];
        foreach (activos() as $x) if (!empty($x['ui']['script'])) $ui[] = ['modulo' => $x['id'], 'version' => $x['version'] . '.' . (@hash_file('crc32b', $x['dir'] . '/' . $x['ui']['script']) ?: '0'), 'orden' => (int) ($x['ui']['orden'] ?? 50)] + (!empty($x['plugin']) ? ['plugin' => true] + (isset($x['ui']['grupo']) ? ['grupo' => $x['ui']['grupo']] : []) : []);
        usort($ui, fn($a, $b) => $a['orden'] <=> $b['orden']);
        responder(200, ['ok' => true, 'usuario' => array_intersect_key($u, array_flip(['usuario', 'nombre', 'rol', 'organizacion'])), 'rol_pim' => rol_pim($u['rol']), 'cambiar_clave' => (bool) (int) ($u['cambiar_clave'] ?? 0),
            'capacidades' => $caps, 'exclusivas' => exclusivas(), 'ui' => $ui, 'producto' => producto(), 'nodo' => nodo(), 'roles' => ROLES,
            'perfil' => $pf ? ['id' => $pf['id'], 'nombre' => $pf['nombre']] : null, 'ocultos' => ocultos($u), 'ver_como' => $vc]);
    }
    if ($es('POST', 'sesion', 'clave')) {
        $yo = exigir('pim.usar') + ['usuario' => ''];
        $h = valor('SELECT clave_hash FROM nucleo_usuario WHERE usuario = ?', [$yo['usuario']]);
        if (!$h || !password_verify((string) $c('actual', ''), (string) $h)) throw new Fallo(403, 'La contraseña actual no es correcta');
        if ((string) $c('nueva', '') === (string) $c('actual', '')) throw new Fallo(422, 'La contraseña nueva tiene que ser distinta de la actual');
        guardar_usuario(['usuario' => $yo['usuario'], 'clave' => (string) $c('nueva', '')], false);
        if (($yo['via'] ?? '') === 'sesion') fijar_sesion(fila('SELECT * FROM nucleo_usuario WHERE usuario = ?', [$yo['usuario']]));   // las demás sesiones quedan cerradas
        responder(200, ['ok' => true]);
    }
    // 1.6.0: con una clave temporal, lo único que se puede hacer es cambiarla (o salir)
    if ($u && (int) ($u['cambiar_clave'] ?? 0)) throw new Fallo(428, 'Antes de seguir, cambiá la contraseña temporal por una tuya', 'cambiar-clave');
    if (!$u) throw new Fallo(401, 'Ingresá con tu usuario');

    // ---------------------------------------------------------------- perfil propio y configuración de apariencia (1.2.0)
    if ($es('GET', 'sesion', 'codigos')) responder(200, ['ok' => true, 'codigos' => codigos_estado($u['usuario']), 'email' => valor('SELECT email FROM nucleo_usuario WHERE usuario = ?', [$u['usuario']])]);
    if ($es('POST', 'sesion', 'codigos')) responder(200, ['ok' => true, 'codigos' => generar_codigos($u['usuario'], (string) $c('actual', ''))]);
    // Ola 4: documento Word (.docx) a partir de un modelo simple (ver lib/docx.php); para cualquier usuario con sesión
    if ($es('POST', 'docx')) {
        responder(200, ['ok' => true, 'nombre' => nombre_archivo((string) $c('archivo', 'documento'), 'docx'), 'tipo' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'base64' => base64_encode(docx((array) $c('modelo', [])))]); }
    // ola 3c: código QR de un texto corto (enlaces que se imprimen o se mandan por correo), con sesión
    if ($es('GET', 'qr')) { $t = (string) ($_GET['texto'] ?? ''); if ($t === '' || strlen($t) > 213) throw new Fallo(422, 'texto: de 1 a 213 bytes'); responder(200, ['ok' => true, 'svg' => qr_svg($t, $t)]); }
    if ($es('GET', 'perfil')) responder(200, ['ok' => true, 'vista' => vista_usuario($u['usuario']), 'perfil' => perfil($u['usuario']), 'config_confirmada' => config_confirmada()]);
    if ($es('PUT', 'perfil')) {
        if (array_key_exists('email', cuerpo())) guardar_usuario(['usuario' => $u['usuario'], 'email' => $c('email')], false);
        if (($n = $c('nombre')) !== null) { $n = trim((string) $n); if ($n === '' || mb_strlen($n) > 120) throw new Fallo(422, 'Nombre visible: 1 a 120 caracteres'); guardar_usuario(['usuario' => $u['usuario'], 'nombre' => $n], false); }
        perfil($u['usuario'], array_intersect_key(cuerpo(), PERFIL_DEF));
        responder(200, ['ok' => true, 'vista' => vista_usuario($u['usuario'])]);
    }
    if ($es('POST', 'perfil', 'fondo')) {
        $img = guardar_imagen('fondo'); perfil($u['usuario'], ['fondo' => $img]); asentar('perfil.fondo', [], $u['usuario']);
        responder(201, ['ok' => true, 'vista' => vista_usuario($u['usuario'])]);
    }
    if ($es('POST', 'sesion', 'config')) responder(200, ['ok' => true] + confirmar_config((string) $c('clave', '')));
    if ($es('GET', 'config', 'correo')) { exigir_config(); responder(200, ['ok' => true, 'correo' => correo_publico()]); }
    if ($es('PUT', 'config', 'correo')) { exigir_config(); correo_cfg(cuerpo()); responder(200, ['ok' => true, 'correo' => correo_publico()]); }
    if ($es('POST', 'config', 'correo', 'prueba')) {
        exigir_config(); $para = email_valido($c('para')) ?? throw new Fallo(422, 'Indicá a qué correo mandar la prueba');
        enviar_correo($para, producto()['nombre'] . ' · prueba de correo', "Si te llegó este mensaje, el nodo " . nodo()['id'] . " puede enviar enlaces de recuperación de contraseña.\n");
        asentar('config.correo_prueba', ['ok' => true]); responder(200, ['ok' => true]);
    }
    // 1.8.1: Configuración › Empresas (directorio PIM + rubro, orden y notas del núcleo + áreas de auditoría)
    if ($es('GET', 'empresas')) responder(200, ['ok' => true, 'empresas' => empresas_corta()]);
    if ($es('GET', 'config', 'empresas')) { exigir_config(); responder(200, ['ok' => true] + empresas_lista()); }
    if ($es('GET', 'config', 'empresas', 'historial')) { exigir_config(); responder(200, ['ok' => true, 'historial' => empresas_historial((string) ($_GET['codigo'] ?? ''))]); }
    if ($es('POST', 'config', 'empresas')) { $ua = exigir_config(); responder(201, ['ok' => true] + empresa_guardar(cuerpo(), true, $ua)); }
    if ($es('PUT', 'config', 'empresas', '*')) { $ua = exigir_config(); responder(200, ['ok' => true] + empresa_guardar(['codigo' => rawurldecode($p[2])] + cuerpo(), false, $ua)); }
    if ($es('GET', 'config', 'apariencia')) { exigir_config(); responder(200, ['ok' => true, 'apariencia' => apariencia(), 'publica' => apariencia_publica(), 'temas' => array_values(array_filter(FONDOS))]); }
    if ($es('PUT', 'config', 'apariencia')) {
        exigir_config(); $d = cuerpo(); $cambio = [];
        foreach (['institucion' => 120, 'lema' => 160] as $k => $max) if (isset($d[$k])) $cambio[$k] = mb_substr(trim((string) $d[$k]), 0, $max);
        foreach (['fondo_login', 'fondo_tablero'] as $k) if (array_key_exists($k, $d)) $cambio[$k] = validar_fondo((string) $d[$k]);
        if (isset($d['opacidad'])) $cambio['opacidad'] = max(40, min(100, (int) $d['opacidad']));
        if (isset($d['saludo'])) $cambio['saludo'] = (bool) $d['saludo'];
        if (array_key_exists('colores', $d)) $cambio['colores'] = validar_colores($d['colores']);
        if (isset($d['vista'])) { if (!in_array($d['vista'], VISTAS, true)) throw new Fallo(422, 'vista: widgets | menu'); $cambio['vista'] = $d['vista']; }
        if (array_key_exists('logo', $d) && $d['logo'] === '') { borrar_imagen(apariencia()['logo']); $cambio['logo'] = ''; }
        if (isset($d['widgets']) && is_array($d['widgets'])) {
            $lim = fn($l) => array_slice(array_values(array_unique(array_map(fn($x) => preg_replace('/[^a-z0-9_.-]/', '', (string) $x), (array) $l))), 0, 40);
            $cambio['widgets'] = ['orden' => $lim($d['widgets']['orden'] ?? []), 'ocultos' => $lim($d['widgets']['ocultos'] ?? [])];
        }
        $antes = apariencia(); $a = apariencia($cambio);
        foreach (['fondo_login', 'fondo_tablero'] as $k) if (isset($cambio[$k]) && $antes[$k] !== $a[$k] && !in_array($antes[$k], [$a['fondo_login'], $a['fondo_tablero']], true)) borrar_imagen($antes[$k]);
        asentar('config.apariencia', array_keys($cambio));
        responder(200, ['ok' => true, 'apariencia' => $a, 'publica' => apariencia_publica()]);
    }
    if ($es('POST', 'config', 'imagen', '*')) {
        exigir_config(); $tipo = $p[2];
        if (!in_array($tipo, ['logo', 'fondo_login', 'fondo_tablero'], true)) throw new Fallo(404, 'Tipo de imagen: logo | fondo_login | fondo_tablero');
        $img = guardar_imagen($tipo === 'logo' ? 'logo' : 'fondo'); $antes = apariencia()[$tipo];
        $a = apariencia([$tipo => $img]);
        if (!in_array($antes, [$a['logo'], $a['fondo_login'], $a['fondo_tablero']], true)) borrar_imagen($antes);
        asentar('config.imagen', ['tipo' => $tipo]);
        responder(201, ['ok' => true, 'apariencia' => $a, 'publica' => apariencia_publica()]);
    }

    // ---------------------------------------------------------------- actualizaciones (1.7.0): una versión nueva sobre lo instalado, sin tocar los datos
    if ($es('GET', 'actualizacion')) { exigir('sistema.admin'); responder(200, ['ok' => true] + act_estado()); }
    if ($es('POST', 'actualizacion', 'buscar')) { exigir_config(); $d = act_buscar(); responder(200, ['ok' => true, 'encontrada' => $d] + act_estado()); }
    if ($es('POST', 'actualizacion', 'bajar')) { exigir_config(); act_bajar(); responder(200, ['ok' => true] + act_estado()); }
    if ($es('POST', 'actualizacion', 'subir')) {   // cuerpo crudo: una parte del .zip (?id=&parte=&total=&nombre=)
        exigir_config(); $r = act_subir_parte((string) ($_GET['id'] ?? ''), (int) ($_GET['parte'] ?? 0), (int) ($_GET['total'] ?? 0), (string) ($_GET['nombre'] ?? 'paquete.zip'));
        responder(200, ['ok' => true, 'subida' => $r] + (isset($r['sha256']) ? act_estado() : []));
    }
    if ($es('DELETE', 'actualizacion', 'paquete')) { exigir_config(); act_descartar(); responder(200, ['ok' => true] + act_estado()); }
    if ($es('POST', 'actualizacion', 'aplicar')) { $ua = exigir_config(); responder(202, ['ok' => true] + act_aplicar(cuerpo(), $ua)); }
    if ($es('POST', 'actualizacion', 'volver')) { $ua = exigir_config(); responder(202, ['ok' => true] + act_volver($ua, !empty(cuerpo()['elevar']))); }
    // 1.8.1: revisar permisos antes de tocar nada y pedir los que falten desde la misma pantalla
    if ($es('POST', 'actualizacion', 'revisar')) { exigir_config(); responder(200, ['ok' => true, 'revision' => act_revisar(!empty(cuerpo()['red']))] + act_estado()); }
    if ($es('POST', 'actualizacion', 'permiso')) { exigir_config(); $r = act_pedir_permiso(); asentar('actualizacion.permiso', ['como' => $r['como']], null, null); responder(202, ['ok' => true, 'permiso' => $r]); }
    if ($es('PUT', 'actualizacion', 'config')) {
        exigir_config(); $cf = act_config();
        if (array_key_exists('revisar_auto', cuerpo())) $cf['revisar_auto'] = (bool) $c('revisar_auto');
        act_json('config', $cf); responder(200, ['ok' => true] + act_estado());
    }

    // ---------------------------------------------------------------- PIM con el rol del usuario
    if (($p[0] ?? '') === 'pim') { exigir('pim.usar'); pim_proxy(implode('/', array_slice($p, 1)), $u); }

    // ---------------------------------------------------------------- proc
    if ($es('GET', 'proc', '*')) { exigir('sistema.ver'); responder(200, ['ok' => true, $p[1] => proc($p[1])]); }
    if ($es('POST', 'proc', 'diario', 'verificar')) { exigir('sistema.ver'); responder(200, verificar_diario()); }

    // ---------------------------------------------------------------- módulos y tareas
    if ($es('POST', 'modulos', '*', 'activar') || $es('POST', 'modulos', '*', 'desactivar')) {
        exigir('modulos.admin'); activar_modulo($p[1], $p[2] === 'activar');
        responder(200, ['ok' => true] + arrancar());
    }
    // 1.8.1 (parte 14): plugins = módulos que llegan en un .zip y viven en data/plugins/ (solo el administrador)
    if ($es('GET', 'plugins')) { exigir('modulos.admin'); responder(200, ['ok' => true] + plug_lista()); }
    if ($es('POST', 'plugins', 'revisar')) { exigir('modulos.admin'); responder(200, ['ok' => true, 'revision' => plug_recibir((string) ($_GET['nombre'] ?? 'plugin.zip'))]); }
    if ($es('POST', 'plugins', 'instalar')) { exigir('modulos.admin'); responder(201, ['ok' => true] + plug_instalar((string) $c('sha256', ''), cuerpo(), $u)); }
    if ($es('DELETE', 'plugins', '*')) { exigir('modulos.admin'); plug_quitar($p[1]); responder(200, ['ok' => true] + plug_lista()); }
    if ($es('GET', 'modulos', '*', 'config')) { exigir('modulos.admin'); responder(200, ['ok' => true, 'config' => cfg_modulo($p[1])]); }
    if ($es('PUT', 'modulos', '*', 'config')) {
        exigir('modulos.admin'); $cf = cuerpo()['config'] ?? throw new Fallo(422, 'Falta «config»');
        $r = cfg_modulo($p[1], (array) $cf); asentar('modulo.config', ['claves' => array_keys((array) $cf)], $p[1]);
        responder(200, ['ok' => true, 'config' => $r]);
    }
    if ($es('GET', 'modulos', '*', 'ui.js')) {
        $x = modulo($p[1]) ?? throw new Fallo(404, 'Módulo no cargado');
        $f = $x['dir'] . '/' . ($x['ui']['script'] ?? '-');
        if (empty($x['ui']['script']) || !is_file($f)) throw new Fallo(404, 'El módulo no tiene interfaz');
        header('Content-Type: text/javascript; charset=utf-8'); header('Cache-Control: no-cache');
        readfile($f); exit;
    }
    if ($es('POST', 'tareas', '*', 'ejecutar')) { exigir('sistema.admin'); responder(200, ['ok' => true, 'resultado' => ejecutar_ahora($p[1])]); }

    // ---------------------------------------------------------------- bus
    if ($es('GET', 'bus', 'eventos')) { exigir('bus.leer'); responder(200, ['ok' => true, 'eventos' => eventos((int) ($_GET['desde'] ?? 0), ($_GET['tema'] ?? '') ?: null, (int) ($_GET['n'] ?? 200))]); }
    if ($es('POST', 'bus', 'publicar')) {
        exigir('bus.publicar');
        $tema = (string) $c('tema', '');
        if (preg_match('#^(nucleo|colmena|pim)/#', $tema)) throw new Fallo(403, 'Los temas nucleo/, colmena/ y pim/ los publica solo el nodo');
        responder(201, ['ok' => true, 'id' => publicar($tema, (array) $c('datos', []), 'api:' . $u['usuario'])]);
    }

    // ---------------------------------------------------------------- usuarios
    if ($es('GET', 'usuarios')) { exigir('usuarios.admin'); responder(200, ['ok' => true] + usuarios_lista()); }
    // 1.8.1: «Ver como» (solo el administrador real; la app arma la cabecera X-Ver-Como con esto)
    if ($es('GET', 'ver-como', 'opciones')) {
        if (($u['_real'] ?? null) === null && $u['rol'] !== 'AD') throw new Fallo(403, '«Ver como» es solo del administrador del nodo');
        responder(200, ['ok' => true] + ver_como_opciones());
    }
    if ($es('POST', 'usuarios')) { exigir('usuarios.admin'); responder(201, ['ok' => true, 'usuario' => guardar_usuario(cuerpo(), true)]); }
    if ($es('PUT', 'usuarios', '*')) { exigir('usuarios.admin'); responder(200, ['ok' => true, 'usuario' => guardar_usuario(['usuario' => $p[1]] + cuerpo(), false)]); }
    if ($es('POST', 'usuarios', '*', 'clave-temporal')) responder(200, ['ok' => true] + clave_temporal($p[1]));
    if ($es('POST', 'usuarios', '*', 'token')) {
        exigir('usuarios.admin');
        $x = fila('SELECT * FROM nucleo_usuario WHERE usuario = ? AND activo = 1', [$p[1]]) ?? throw new Fallo(404, 'Usuario inexistente o inactivo');
        $dias = max(1, min(365, (int) $c('dias', 90)));
        asentar('usuario.token', ['dias' => $dias], $p[1]);
        responder(201, ['ok' => true, 'token' => emitir_token($x, $dias * 86400), 'vence' => date('c', time() + $dias * 86400),
            'aviso' => 'Guardalo ahora: no se vuelve a mostrar. Si cambia el rol del usuario, el token deja de valer.']);
    }

    // ---------------------------------------------------------------- colmena
    if ($es('GET', 'colmena', 'vinculos')) { exigir('colmena.ver'); responder(200, ['ok' => true, 'yo' => array_diff_key(identidad_publica(), ['pim_jwk' => 1]) + ['url' => url_propia()], 'vinculos' => proc('vinculos'), 'hub' => array_diff_key(cfg()['hub'], ['codigo' => 1]),
        'malla' => ['hub_propio' => !empty(malla_cfg()['hub_propio']), 'modo' => modo_red()]]); }
    if ($es('POST', 'colmena', 'vincular')) { exigir('colmena.admin'); responder(200, ['ok' => true] + vincular((string) $c('destino', ''), (string) $c('tipo', 'institucional'))); }
    if ($es('POST', 'colmena', 'vinculos', '*', 'aceptar')) { exigir('colmena.admin'); responder(200, ['ok' => true] + aceptar($p[2], (string) $c('rol', 'CI'), $c('vence'), $c('acta_sha'))); }
    if ($es('POST', 'colmena', 'vinculos', '*', 'revocar')) { exigir('colmena.admin'); responder(200, ['ok' => true] + revocar($p[2])); }
    if ($es('POST', 'colmena', 'vinculos', '*', 'rol')) { exigir('colmena.admin'); responder(200, ['ok' => true] + rol_par($p[2], (string) $c('rol', 'CI'))); }
    if ($es('POST', 'colmena', 'vinculos', '*', 'via')) {
        exigir('colmena.admin'); $via = (string) $c('via', 'auto');
        if (!in_array($via, ['auto', 'hub'], true)) throw new Fallo(422, 'via: auto (el camino más rápido que ande) | hub (nunca directo ni por su hub propio: solo por el hub central, el de otro nodo o un puente)');
        q('UPDATE nucleo_vinculo SET via = ? WHERE par = ?', [$via, strtoupper($p[2])]); asentar('colmena.via', ['via' => $via], strtoupper($p[2]));
        if ($via === 'hub') { q('UPDATE nucleo_vinculo SET url_ok = NULL WHERE par = ?', [strtoupper($p[2])]); q("DELETE FROM nucleo_ruta WHERE par = ? AND camino = 'directo'", [strtoupper($p[2])]); q('DELETE FROM nucleo_malla_hub WHERE clave = ?', [strtoupper($p[2])]); }
        malla_pendiente();
        responder(200, ['ok' => true, 'par' => strtoupper($p[2]), 'via' => $via]);
    }
    if ($es('POST', 'colmena', 'vinculos', '*', 'ping')) { exigir('colmena.ver'); responder(200, ['ok' => true] + ping_par($p[2])); }
    if ($es('POST', 'colmena', 'rpc')) {
        exigir('colmena.usar');
        $r = rpc((string) $c('par', ''), (string) $c('metodo', 'GET'), (string) $c('ruta', ''), $c('cuerpo'), $c('if_match'), (int) $c('esperar', 0));
        asentar('colmena.rpc', ['metodo' => $r['metodo'], 'ruta' => texto_corto($r['ruta'], 120), 'estado' => $r['estado'], 'http' => $r['http']], $r['par']);
        responder(200, ['ok' => true, 'rpc' => $r]);
    }
    if ($es('GET', 'colmena', 'rpc', '*')) { exigir('colmena.usar'); responder(200, ['ok' => true, 'rpc' => rpc_estado($p[2]) ?? throw new Fallo(404, 'RPC inexistente')]); }
    if ($es('GET', 'colmena', 'cola')) { exigir('colmena.ver'); $l = cola_lista(); responder(200, ['ok' => true, 'pendientes' => count($l), 'horas' => COLA_HORAS, 'cola' => $l]); }
    if ($es('POST', 'colmena', 'cola', 'reintentar')) { exigir('colmena.usar'); responder(200, ['ok' => true] + cola_drenar(null, true)); }
    if ($es('DELETE', 'colmena', 'cola', '*')) { exigir('colmena.admin'); responder(200, ['ok' => true] + cola_descartar($p[2])); }
    if ($es('POST', 'colmena', 'evento')) { exigir('colmena.usar'); responder(200, ['ok' => true] + evento_remoto((string) $c('par', ''), (string) $c('tema', ''), (array) $c('datos', []))); }
    if ($es('GET', 'colmena', 'config')) { exigir('colmena.admin'); $x = cfg(); responder(200, ['ok' => true, 'hub' => ['url' => $x['hub']['url'], 'activo' => $x['hub']['activo'], 'codigo' => $x['hub']['codigo'] !== '' ? '••••' : ''], 'url_publica' => $x['url_publica'], 'url_efectiva' => url_propia(),
        'malla' => ['hub_propio' => !empty($x['malla']['hub_propio']), 'modo' => modo_red(), 'cupo_espera' => (int) $x['malla']['cupo_espera']]]); }
    if ($es('PUT', 'colmena', 'config')) {
        exigir('colmena.admin');
        $cambio = [];
        if (is_array($h = $c('hub'))) {
            if (isset($h['url']) && $h['url'] !== '' && !preg_match('#^https?://[^\s]+$#', (string) $h['url'])) throw new Fallo(422, 'URL de hub inválida');
            $cambio['hub'] = array_intersect_key($h, ['url' => 1, 'activo' => 1, 'codigo' => 1]);
            if (isset($cambio['hub']['activo'])) $cambio['hub']['activo'] = (bool) $cambio['hub']['activo'];
        }
        if (($x = $c('url_publica')) !== null) $cambio['url_publica'] = rtrim((string) $x, '/');
        if ($cambio) {
            $antes = cfg()['hub']; cfg($cambio);
            // el registro en el hub central se vuelve a hacer solo si cambió la dirección o el código (no por encenderlo o apagarlo)
            if (isset($cambio['hub']) && (rtrim((string) cfg()['hub']['url'], '/') !== rtrim((string) $antes['url'], '/') || array_key_exists('codigo', $cambio['hub']))) estado('colmena_hub', []);
            malla_pendiente();
        }
        if (is_array($mm = $c('malla'))) malla_configurar($mm);   // interruptores de la malla: hub propio y modo de red
        if ($cambio) asentar('colmena.config', ['hub' => cfg()['hub']['url'], 'activo' => cfg()['hub']['activo'], 'url_publica' => cfg()['url_publica']]);
        responder(200, ['ok' => true, 'malla' => ['hub_propio' => !empty(malla_cfg()['hub_propio']), 'modo' => modo_red()]]);
    }
    if ($es('POST', 'colmena', 'hub', 'registrar')) { exigir('colmena.admin'); responder(200, ['ok' => true, 'hub' => hub_registrar()]); }
    if ($es('POST', 'colmena', 'hub', 'buzon')) { exigir('colmena.usar'); responder(200, ['ok' => true] + hub_buzon()); }
    // 1.7.0: «Probar camino» (hub, proxy, certificado, hora, registro, escucha y, con ?vinculos=1, un pedido de prueba a cada vínculo)
    if ($es('GET', 'colmena', 'malla')) { exigir('colmena.ver'); responder(200, ['ok' => true] + malla_estado()); }
    if ($es('POST', 'colmena', 'malla', 'sondear')) { exigir('colmena.usar'); $x = malla_sondear(true); $n = malla_medir(true); responder(200, ['ok' => true, 'sondeo' => $x, 'medidos' => $n] + malla_estado()); }
    if ($es('GET', 'colmena', 'diagnostico')) { exigir('colmena.usar'); responder(200, ['ok' => true] + colmena_diagnostico(($_GET['vinculos'] ?? '') === '1')); }

    // ---------------------------------------------------------------- catálogos: listas desplegables (1.6.0)
    if ($es('GET', 'catalogos')) {
        exigir('catalogos.ver');
        if (($v = trim((string) ($_GET['valores'] ?? ''))) !== '') {       // varias listas de una vez (formularios)
            $o = [];
            foreach (array_slice(array_unique(explode(',', $v)), 0, 20) as $k) { $o[$k] = ['def' => array_intersect_key(catalogo($k), array_flip(['clave', 'nombre', 'padre', 'permite_otro', 'con_sigla'])), 'valores' => catalogo_valores($k)]; }
            responder(200, ['ok' => true, 'listas' => $o, 'puede_agregar' => puede('catalogos.agregar'), 'puede_admin' => puede('catalogos.admin')]);
        }
        responder(200, ['ok' => true, 'catalogos' => catalogos_lista(), 'puede_admin' => puede('catalogos.admin')]);
    }
    if ($es('GET', 'catalogos', '*')) {
        exigir('catalogos.ver'); $todos = !empty($_GET['todos']);
        if ($todos) exigir('catalogos.admin');
        responder(200, ['ok' => true, 'catalogo' => catalogo($p[1]), 'valores' => catalogo_valores($p[1], $todos, isset($_GET['padre']) ? (string) $_GET['padre'] : null)]);
    }
    if ($es('POST', 'catalogos', '*')) {
        $adm = puede('catalogos.admin'); if (!$adm) exigir('catalogos.agregar');
        responder(201, ['ok' => true, 'valor' => catalogo_agregar($p[1], cuerpo(), $adm)]);
    }
    if ($es('PUT', 'catalogos', '*', '*')) { exigir('catalogos.admin'); responder(200, ['ok' => true, 'valor' => catalogo_cambiar($p[1], $p[2], cuerpo())]); }

    // ---------------------------------------------------------------- rutas de los módulos
    if (($p[0] ?? '') === 'm' && isset($p[1])) {
        $mod = modulo($p[1]) ?? throw new Fallo(404, "El módulo {$p[1]} no está cargado");
        if (empty($mod['rutas'])) throw new Fallo(404, "El módulo {$p[1]} no tiene API");
        incluir($mod['id']);
        $rutas = require $mod['dir'] . '/' . $mod['rutas'];
        $sub = '/' . implode('/', array_slice($p, 2));
        foreach ($rutas as [$rm, $patron, $cap, $fn]) {
            if ($rm !== $m) continue;
            $rx = '#^' . preg_replace('#\\\{([a-z_]+)\\\}#', '(?P<$1>[^/]+)', preg_quote($patron, '#')) . '$#';
            if (!preg_match($rx, $sub, $x)) continue;
            if ($cap) exigir($cap);
            $GLOBALS['nucleo_modulo_actual'] = $mod['id'];
            $r = $fn(ctx($mod['id'], ['params' => array_filter($x, 'is_string', ARRAY_FILTER_USE_KEY), 'cuerpo' => in_array($m, ['POST', 'PUT'], true) ? cuerpo() : [], 'query' => $_GET]));
            $http = (int) ($r['_http'] ?? 200); unset($r['_http']);
            responder($http, ['ok' => true] + $r);
        }
        throw new Fallo(404, "El módulo {$p[1]} no tiene $m $sub");
    }
    throw new Fallo(404, "No existe $m $ruta");
} catch (Fallo $e) {
    responder($e->http, ['ok' => false, 'error' => $e->getMessage(), 'codigo' => $e->codigo] + $e->extra);
} catch (\Throwable $e) {
    error_log('[nucleo] ' . $e);
    responder(500, ['ok' => false, 'error' => 'Error interno del núcleo: ' . $e->getMessage()]);
}
