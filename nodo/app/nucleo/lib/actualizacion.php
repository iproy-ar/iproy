<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
/**
 * Actualizar sobre lo instalado (1.7.0), como una aplicación que baja su versión nueva y sigue andando:
 *  - el paquete se busca en GitHub (la última versión publicada) o se sube a mano (.zip del código, en partes);
 *  - el administrador toca «Actualizar ahora»: el lanzador del nodo hace un respaldo de la base, detiene el sistema, cambia solo el código
 *    (incubar.php actualizar: data/, runtime/ y descargas/ no se tocan), lo vuelve a iniciar (las migraciones de la base corren solas) y,
 *    si no arranca, vuelve solo a la versión anterior;
 *  - «Volver a la versión anterior» deja el código de antes (los datos siguen siendo los de ahora: las migraciones solo agregan).
 * Todo queda en data/actualizaciones/ y en el diario firmado.
 * 1.8.1 (actualizar desde la misma pantalla):
 *  - lo bajado de GitHub se compara con el SHA256SUMS.txt del mismo Release: si no coincide se borra y no se instala;
 *    un paquete sin esa verificación (subido a mano o el zipball de GitHub) pide confirmación expresa;
 *  - «Revisar permisos» comprueba, antes de tocar nada, que el usuario del nodo pueda escribir en la carpeta del producto y en la de al lado
 *    (ahí quedan el código anterior y la incubación), el espacio libre, el lanzador y el respaldo; lo que falta se pide desde la pantalla:
 *    en Windows con el aviso de permisos de Windows (UAC), en Linux con pkexec si hay escritorio o con el comando exacto para copiar;
 *  - el lanzador se inicia FUERA de la carpeta del producto: en Windows un proceso con su carpeta de trabajo dentro de app\ impedía renombrarla.
 */
declare(strict_types=1);

namespace Nucleo;

require_once __DIR__ . '/paquete.php';

const ACT_REPO = 'iproy-ar/iproy';
const ACT_HOSTS = ['api.github.com', 'github.com', 'codeload.github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com'];
const ACT_PARTE_MAX = 4 * 1048576;

function act_dir(string $sub = ''): string {
    $d = raiz() . '/data/actualizaciones' . ($sub !== '' ? "/$sub" : '');
    if (!is_dir($d)) @mkdir($d, 0700, true);
    return $d;
}
function act_json(string $nombre, ?array $nuevo = null): array {
    $f = act_dir() . "/$nombre.json";
    if ($nuevo !== null) { escribir_json($f, $nuevo); return $nuevo; }
    return leer_json($f);
}
function act_config(): array { return act_json('config') + ['repositorio' => ACT_REPO, 'revisar_auto' => true]; }
/** Nombre del lanzador (<Producto>-Control) y su carpeta: la de arriba del producto, donde arranca el proceso que cambia el código. */
function act_afuera(): string { return dirname(raiz()); }
/** El lanzador que hace el trabajo con el sistema detenido (<Producto>-Control.sh o .ps1). */
function act_lanzador(): ?string {
    $n = producto()['nombre'] ?? 'iProy';
    $f = raiz() . '/' . $n . (PHP_OS_FAMILY === 'Windows' ? '-Control.ps1' : '-Control.sh');
    return is_file($f) && is_file(raiz() . '/tools/actualizar.php') ? $f : null;
}

/** Todo lo que muestra la pantalla «Actualizaciones». */
function act_estado(): array {
    $inst = paq_instalado(raiz());
    $paq = act_json('paquete'); if ($paq && !is_file((string) ($paq['archivo'] ?? ''))) $paq = [];
    if ($paq) $paq['comparacion'] = paq_comparar($inst, $paq);
    $disp = act_json('disponible');
    if ($disp && !empty($disp['version'])) $disp['es_nueva'] = version_compare((string) $disp['version'], $inst['base'], '>');
    $hist = array_slice(array_reverse(act_json('historial')), 0, 20);
    $anteriores = array_values(array_filter(glob(raiz() . '.codigo-anterior-*') ?: [], 'is_dir')); usort($anteriores, fn($x, $y) => filemtime($y) <=> filemtime($x) ?: strcmp($y, $x));
    return ['instalado' => $inst, 'paquete' => $paq ?: null, 'disponible' => $disp ?: null, 'historial' => $hist, 'curso' => act_json('estado') ?: null,
            'pedido' => act_json('pedido') ?: null, 'lanzador' => act_lanzador() !== null, 'repositorio' => act_config()['repositorio'], 'revisar_auto' => (bool) act_config()['revisar_auto'],
            'puede_volver' => (bool) $anteriores, 'anterior' => $anteriores ? basename($anteriores[0]) : null, 'sistema' => PHP_OS_FAMILY,
            'revision' => act_json('revision') ?: null, 'permiso' => act_json('permiso') ?: null];
}

// ---------------------------------------------------------------- GitHub: la última versión publicada
function act_get(string $url, ?string $archivo = null, int $timeout = 20): array {
    for ($i = 0; $i < 6; $i++) {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !in_array($host, ACT_HOSTS, true)) throw new Fallo(422, "Las actualizaciones se bajan solo de GitHub; «{$host}» no está en la lista");
        $ch = http_ch('GET', $url, null, ['User-Agent' => 'iProy-actualizador', 'Accept' => $archivo ? '*/*' : 'application/vnd.github+json'], $timeout);
        if ($archivo === null) { $r = http_leer($ch, curl_exec($ch)); curl_close($ch); }
        else {
            $fh = fopen($archivo, 'w'); $cab = []; $n = 0;
            curl_setopt_array($ch, [CURLOPT_HEADER => false, CURLOPT_RETURNTRANSFER => false, CURLOPT_FILE => $fh, CURLOPT_TIMEOUT => 300,
                CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$cab) { if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $cab[strtolower(trim($k))] = trim($v); } return strlen($l); },
                CURLOPT_WRITEFUNCTION => function ($c, $d) use ($fh, &$n) { $n += strlen($d); return $n > PAQ_MAX ? 0 : fwrite($fh, $d); }]);
            $ok = curl_exec($ch); $r = ['http' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'cab' => $cab, 'cuerpo' => '', 'error' => $ok ? null : curl_error($ch)];
            curl_close($ch); fclose($fh);
        }
        if ($r['http'] >= 300 && $r['http'] < 400 && !empty($r['cab']['location'])) { $url = $r['cab']['location']; continue; }
        if ($r['error']) throw new Fallo(502, 'No se pudo llegar a GitHub: ' . $r['error'] . '. Sin Internet, subí el paquete .zip a mano.');
        if ($r['http'] === 404) throw new Fallo(404, 'Todavía no hay una versión publicada en GitHub');
        if ($r['http'] >= 400) throw new Fallo(502, "GitHub respondió HTTP {$r['http']}");
        return $r;
    }
    throw new Fallo(502, 'Demasiadas redirecciones');
}
/** Pregunta a GitHub cuál es la última versión publicada y la guarda (no baja nada). */
function act_buscar(): array {
    $repo = act_config()['repositorio'];
    if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) throw new Fallo(422, 'Repositorio inválido');
    $j = json_decode(act_get("https://api.github.com/repos/$repo/releases/latest")['cuerpo'], true);
    if (!is_array($j) || empty($j['tag_name'])) throw new Fallo(502, 'GitHub no devolvió la versión');
    $zip = null;   // un .zip adjunto a la versión (si lo hay) manda; si no, el código fuente que arma GitHub
    // solo el .zip del código (<Producto>-<versión>-codigo-<compilación>.zip); el instalador de Windows, que también es un .zip, no sirve para actualizar.
    // Sin ese archivo adjunto se usa el .zip que arma GitHub con la etiqueta (zipball), que trae lo mismo.
    $zipNombre = null; $sumas = null;
    foreach ((array) ($j['assets'] ?? []) as $a) {
        $n = (string) ($a['name'] ?? '');
        if (!$zip && preg_match('/codigo[^\/]*\.zip$/i', $n)) { $zip = $a['browser_download_url']; $zipNombre = $n; }
        if (!$sumas && preg_match('/^sha256sums(\.txt)?$/i', $n)) $sumas = (string) $a['browser_download_url'];   // 1.8.1: las sumas del Release
    }
    $d = ['version' => ltrim((string) $j['tag_name'], 'vV'), 'tag' => (string) $j['tag_name'], 'nombre' => (string) ($j['name'] ?? ''), 'fecha' => (string) ($j['published_at'] ?? ''),
          'notas' => mb_substr((string) ($j['body'] ?? ''), 0, 4000), 'url' => (string) ($j['html_url'] ?? ''), 'zip' => $zip ?: (string) ($j['zipball_url'] ?? ''),
          'zip_nombre' => $zipNombre, 'sumas' => $sumas, 'verificable' => (bool) ($zip && $sumas), 'revisado' => date('c')];
    act_json('disponible', $d);
    return $d;
}
/** Una vez por día, desde el tick (sin Internet no pasa nada). */
function act_revisar_diario(): ?string {
    $c = act_config(); if (empty($c['revisar_auto'])) return null;
    $e = estado('nucleo_actualizacion'); if (($e['ts'] ?? 0) > time() - 86400) return null;
    estado('nucleo_actualizacion', ['ts' => time()]);
    try { $d = act_buscar(); return 'GitHub: ' . $d['version']; } catch (\Throwable $x) { return 'sin respuesta de GitHub'; }
}
function act_bajar(): array {
    $d = act_buscar();   // 1.8.1: siempre lo último (y las sumas del mismo Release), no lo que quedó guardado de otro día
    if (empty($d['zip'])) throw new Fallo(404, 'La versión publicada no trae el código');
    $f = act_dir('paquetes') . '/iproy-' . preg_replace('/[^0-9A-Za-z.-]/', '', $d['tag']) . '.zip';
    act_get($d['zip'], $f);
    $ver = act_verificar_sumas($d, $f);   // si no coincide, borra el archivo y corta
    return act_registrar($f, 'GitHub ' . $d['tag'], $ver);
}
/**
 * 1.8.1: compara el .zip bajado con la línea «<sha256>  <archivo>» del SHA256SUMS.txt del mismo Release.
 * Sin SHA256SUMS (versiones viejas o zipball) devuelve verificado=false y la pantalla pide confirmarlo; si NO coincide, no se instala.
 */
function act_verificar_sumas(array $d, string $archivo): array {
    $sha = hash_file('sha256', $archivo);
    if (empty($d['sumas']) || empty($d['zip_nombre'])) return ['verificado' => false, 'sha256' => $sha, 'motivo' => 'El Release ' . ($d['tag'] ?? '') . ' no trae SHA256SUMS.txt con el .zip del código'];
    $txt = act_get((string) $d['sumas'])['cuerpo'];
    $esperado = null;
    foreach (preg_split('/\R/', $txt) as $l) if (preg_match('/^([0-9a-f]{64})\s+\*?(\S.*)$/i', trim($l), $m) && basename(trim($m[2])) === $d['zip_nombre']) { $esperado = strtolower($m[1]); break; }
    if ($esperado === null) { @unlink($archivo); throw new Fallo(422, "SHA256SUMS.txt del Release no menciona {$d['zip_nombre']}: no se instala"); }
    if (!hash_equals($esperado, $sha)) { @unlink($archivo); throw new Fallo(422, "El archivo bajado NO coincide con SHA256SUMS.txt (esperado " . substr($esperado, 0, 16) . '…, bajado ' . substr($sha, 0, 16) . '…). Se borró: volvé a intentar; si se repite, avisá al proyecto.'); }
    return ['verificado' => true, 'sha256' => $sha, 'fuente' => 'SHA256SUMS.txt del Release ' . $d['tag'], 'archivo_release' => $d['zip_nombre']];
}

// ---------------------------------------------------------------- subir el .zip a mano (en partes: el núcleo admite cuerpos de pocos MB)
function act_subir_parte(string $id, int $parte, int $total, string $nombre): array {
    if (!preg_match('/^[a-z0-9]{8,32}$/', $id) || $parte < 1 || $total < 1 || $parte > $total || $total > 40) throw new Fallo(422, 'Parte inválida');
    $raw = (string) file_get_contents('php://input', false, null, 0, ACT_PARTE_MAX + 1);
    if ($raw === '' || strlen($raw) > ACT_PARTE_MAX) throw new Fallo(413, 'Cada parte llega con hasta 4 MB');
    $f = act_dir('subidas') . "/$id.part";
    if ($parte === 1) @unlink($f);
    elseif (!is_file($f) || (int) (act_json("subida-$id")['parte'] ?? 0) !== $parte - 1) throw new Fallo(409, 'Faltó una parte: volvé a subir el archivo');
    file_put_contents($f, $raw, FILE_APPEND); act_json("subida-$id", ['parte' => $parte]);
    if (filesize($f) > PAQ_MAX) { @unlink($f); throw new Fallo(413, 'El paquete es demasiado grande'); }
    if ($parte < $total) return ['parte' => $parte, 'total' => $total];
    @unlink(act_dir() . "/subida-$id.json");
    $dest = act_dir('paquetes') . '/' . (preg_replace('/[^0-9A-Za-z._-]/', '_', basename($nombre)) ?: 'paquete.zip');
    if (!str_ends_with(strtolower($dest), '.zip')) $dest .= '.zip';
    rename($f, $dest);
    return act_registrar($dest, 'archivo ' . basename($nombre), ['verificado' => false, 'motivo' => 'Subido a mano: no se pudo comparar con el SHA256SUMS de un Release']);
}
/** Revisa el paquete y lo deja listo para instalar (uno solo a la vez: el anterior se borra). */
function act_registrar(string $archivo, string $origen, array $verificacion = []): array {
    try { $p = paq_inspeccionar($archivo); } catch (\RuntimeException $e) { @unlink($archivo); throw new Fallo(422, $e->getMessage()); }
    $viejo = (string) (act_json('paquete')['archivo'] ?? '');
    if ($viejo !== '' && $viejo !== $archivo) @unlink($viejo);
    $p += ['archivo' => $archivo, 'nombre' => basename($archivo), 'origen' => $origen, 'recibido' => date('c'), 'verificacion' => $verificacion ?: ['verificado' => false]];
    act_json('paquete', $p);
    return $p + ['comparacion' => paq_comparar(paq_instalado(raiz()), $p)];
}
function act_descartar(): void { $p = act_json('paquete'); if (!empty($p['archivo'])) @unlink((string) $p['archivo']); @unlink(act_dir() . '/paquete.json'); }

// ---------------------------------------------------------------- aplicar y volver atrás: lo hace el lanzador, con el sistema detenido
function act_aplicar(array $o, array $u): array {
    $p = act_json('paquete'); if (empty($p['archivo']) || !is_file($p['archivo'])) throw new Fallo(404, 'Primero buscá la actualización o subí el paquete');
    $cmp = paq_comparar(paq_instalado(raiz()), $p);
    if ($cmp['tipo'] === 'incompatible' || $cmp['tipo'] === 'igual') throw new Fallo(409, $cmp['mensaje']);
    if ($cmp['tipo'] === 'anterior' && empty($o['forzar'])) throw new Fallo(409, $cmp['mensaje'] . '. Para instalarla igual, confirmá «Instalar una versión anterior».', 'anterior');
    if ($cmp['tipo'] === 'mayor' && empty($o['confirmar_mayor'])) throw new Fallo(409, $cmp['mensaje'], 'mayor');
    if (hash_file('sha256', $p['archivo']) !== $p['sha256']) throw new Fallo(409, 'El paquete cambió desde que se revisó: volvé a subirlo');
    if (empty($p['verificacion']['verificado']) && empty($o['sin_verificar'])) throw new Fallo(409, ($p['verificacion']['motivo'] ?? 'El paquete no está verificado') . '. Para instalarlo igual, confirmá «Instalar sin verificación».', 'sin-verificar');
    $rev = act_revisar(false);   // 1.8.1: nada se toca si falta un permiso
    if (!$rev['ok'] && empty($o['elevar'])) throw new Fallo(409, 'Faltan permisos para actualizar: ' . implode(' · ', array_map(fn($c) => $c['titulo'], array_filter($rev['comprobaciones'], fn($c) => !$c['ok'] && $c['grave']))), 'faltan-permisos');
    return act_lanzar(['accion' => 'aplicar', 'archivo' => $p['archivo'], 'sha256' => $p['sha256'], 'version' => $p['version'], 'compilacion' => $p['compilacion'], 'tipo' => $cmp['tipo'],
        'verificado' => !empty($p['verificacion']['verificado'])], $u, !empty($o['elevar']));
}
function act_volver(array $u, bool $elevar = false): array {
    if (!act_estado()['puede_volver']) throw new Fallo(404, 'No hay una versión anterior guardada');
    return act_lanzar(['accion' => 'volver'], $u, $elevar);
}
/** ¿Quedó trabado esperando el permiso de Windows o el lanzador nunca arrancó? (el paso sigue en «pedido» más de 90 s) */
function act_trabado(array $cur): bool { return ($cur['paso'] ?? '') === 'pedido' && ($cur['ts'] ?? 0) < time() - 90; }
function act_lanzar(array $pedido, array $u, bool $elevar = false): array {
    $l = act_lanzador(); if (!$l) throw new Fallo(501, 'Este nodo no tiene el lanzador con actualizaciones (instalá esta versión una vez a mano)');
    $cur = act_json('estado');
    if (!empty($cur['activo']) && ($cur['ts'] ?? 0) > time() - 900 && !act_trabado($cur)) throw new Fallo(409, 'Ya hay una actualización en curso');
    $pedido += ['por' => $u['usuario'] ?? null, 'fecha' => date('c'), 'desde' => paq_instalado(raiz()), 'elevado' => $elevar];
    act_json('pedido', $pedido);
    act_json('estado', ['activo' => true, 'paso' => 'pedido', 'mensaje' => $elevar ? 'Esperando el permiso de administrador…' : 'Preparando…', 'ts' => time(), 'accion' => $pedido['accion'], 'elevado' => $elevar]);
    asentar('actualizacion.' . $pedido['accion'], array_diff_key($pedido, ['archivo' => 1, 'desde' => 1]) + ['desde' => $pedido['desde']['base'] . ' ' . $pedido['desde']['compilacion']], null, $u['usuario'] ?? null);
    $arg = $pedido['accion'] === 'volver' ? 'volver' : 'pedido';
    if ($elevar) {
        // Windows: la actualización entera corre como administrador (al final devuelve los permisos al usuario del nodo).
        // Linux: como root solo se arreglan dueños y permisos; la actualización sigue con el usuario del nodo (si no, el código quedaría de root).
        $r = PHP_OS_FAMILY === 'Windows' ? act_elevar(['actualizar', $arg, 'elevado', act_usuario_so()], 'actualizar') : act_elevar(['permisos', act_usuario_so()], 'actualizar', ['actualizar', "--$arg"]);
        if (empty($r['pedido'])) { act_json('estado', ['activo' => false, 'paso' => 'fin', 'resultado' => 'error', 'mensaje' => 'Falta el permiso: ' . $r['mensaje'], 'ts' => time(), 'accion' => $pedido['accion']]); @unlink(act_dir() . '/pedido.json'); }
        return ['lanzado' => !empty($r['pedido']), 'accion' => $pedido['accion'], 'elevado' => true, 'permiso' => $r];
    }
    act_ejecutar_afuera($l, ['actualizar', PHP_OS_FAMILY === 'Windows' ? $arg : "--$arg"]);   // en PowerShell «--algo» se toma como nombre de parámetro
    return ['lanzado' => true, 'accion' => $pedido['accion']];
}
/**
 * Lanza <Producto>-Control en segundo plano con la carpeta de trabajo AFUERA del producto (1.8.1): el proceso que cambia el código no puede
 * tener su carpeta actual dentro de app\ (FrankenPHP atiende desde app\nucleo y el hijo lo heredaba), porque Windows no deja renombrar una
 * carpeta que es la carpeta actual de un proceso vivo.
 */
function act_ejecutar_afuera(string $l, array $args): void {
    $log = raiz() . '/data/logs/actualizacion.log'; @mkdir(dirname($log), 0755, true);
    $afuera = act_afuera();
    $a = implode(' ', array_map('escapeshellarg', $args));
    if (PHP_OS_FAMILY === 'Windows') {
        $cmd = 'cd /d ' . escapeshellarg($afuera) . ' && start "" /B powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File ' . escapeshellarg($l) . " $a >> " . escapeshellarg($log) . ' 2>&1';
        $h = popen($cmd, 'r'); if ($h) pclose($h);
    } else {
        $cmd = 'cd ' . escapeshellarg($afuera) . ' && ' . (is_executable('/usr/bin/setsid') || is_executable('/bin/setsid') ? 'setsid ' : '') . 'nohup bash ' . escapeshellarg($l) . " $a >> " . escapeshellarg($log) . ' 2>&1 < /dev/null &';
        exec($cmd);
    }
}
/** Usuario del sistema con el que corre el nodo (al que se le dan los permisos). */
function act_usuario_so(): string {
    if (PHP_OS_FAMILY === 'Windows') { $d = getenv('USERDOMAIN') ?: ''; $n = getenv('USERNAME') ?: get_current_user(); return ($d !== '' ? "$d\\" : '') . $n; }
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) { $p = posix_getpwuid(posix_geteuid()); if (!empty($p['name'])) return (string) $p['name']; }
    return (string) (getenv('USER') ?: get_current_user());
}
/**
 * Pide permiso de administrador para correr el lanzador con $args (1.8.1).
 * Windows: un PowerShell intermedio llama a Start-Process -Verb RunAs: aparece el aviso de Windows en el escritorio de quien inició el nodo.
 *          Si lo rechazan, queda anotado en permiso.json y, si era una actualización, se cierra como «no se tocó nada».
 * Linux:   pkexec (aviso gráfico de polkit) si hay escritorio; si no, devuelve el comando exacto para copiar en una terminal.
 */
function act_elevar(array $args, string $para, array $despues = []): array {
    $l = act_lanzador() ?? throw new Fallo(501, 'Este nodo no tiene el lanzador con actualizaciones');
    $D = act_dir(); $ts = time();
    act_json('permiso', ['resultado' => 'pedido', 'para' => $para, 'ts' => $ts]);
    if (PHP_OS_FAMILY === 'Windows') {
        $ps = act_elevar_ps($l, $args, $para, $D);
        file_put_contents("$D/elevar.ps1", "\xEF\xBB\xBF" . $ps);   // con BOM: PowerShell 5.1 lee bien las tildes
        act_ejecutar_ps("$D/elevar.ps1");
        return ['pedido' => true, 'como' => 'uac', 'mensaje' => 'Aceptá el aviso de Windows «¿Querés permitir que esta aplicación haga cambios?» en la PC del nodo'];
    }
    $cmd = 'bash ' . escapeshellarg($l) . ' ' . implode(' ', array_map('escapeshellarg', $args));
    $pk = trim((string) @shell_exec('command -v pkexec 2>/dev/null'));
    if ($pk !== '' && (getenv('DISPLAY') || getenv('WAYLAND_DISPLAY'))) {
        $fin = $para === 'actualizar' ? ' || ' . escapeshellarg(raiz() . '/runtime/linux-x64/frankenphp') . ' php-cli ' . escapeshellarg(raiz() . '/tools/actualizar.php') . ' terminar ' . escapeshellarg(raiz()) . " error 'No se concedió el permiso de administrador: no se tocó nada'" : '';
        $res = escapeshellarg("$D/permiso.json");
        $luego = $despues ? '; ' . (is_executable('/usr/bin/setsid') || is_executable('/bin/setsid') ? 'setsid ' : '') . 'bash ' . escapeshellarg($l) . ' ' . implode(' ', array_map('escapeshellarg', $despues)) : '';
        $sh = "if $pk $cmd; then printf '{\"resultado\":\"concedido\",\"para\":\"$para\",\"ts\":%s}' \"\$(date +%s)\" > $res$luego; else printf '{\"resultado\":\"rechazado\",\"para\":\"$para\",\"ts\":%s}' \"\$(date +%s)\" > $res; false; fi$fin";
        exec('cd ' . escapeshellarg(act_afuera()) . ' && nohup sh -c ' . escapeshellarg($sh) . ' >> ' . escapeshellarg(raiz() . '/data/logs/actualizacion.log') . ' 2>&1 < /dev/null &');
        return ['pedido' => true, 'como' => 'pkexec', 'mensaje' => 'Escribí la contraseña de administrador en el aviso del escritorio de la PC del nodo'];
    }
    act_json('permiso', ['resultado' => 'manual', 'para' => $para, 'ts' => $ts, 'comando' => "sudo $cmd"]);
    return ['pedido' => false, 'como' => 'comando', 'comando' => "sudo $cmd", 'mensaje' => 'Este equipo no tiene un escritorio para pedir la contraseña: copiá el comando en una terminal de la PC del nodo y después tocá «Revisar de nuevo»'];
}
/** El PowerShell intermedio que pide el permiso (UAC) y anota si lo concedieron o lo rechazaron. */
function act_elevar_ps(string $l, array $args, string $para, string $D): string {
        $q = fn(string $x) => "'" . str_replace("'", "''", $x) . "'";
        $fp = raiz() . '\runtime\win-x64\frankenphp\frankenphp.exe'; $h = raiz() . '\tools\actualizar.php';
        $comillas = fn(string $x) => preg_match('/[\s]/', $x) ? '"' . $x . '"' : $x;   // Start-Process une los argumentos con espacios: «Juan Pérez» o una carpeta con espacios van entre comillas
        $lista = implode(',', array_map($q, array_merge(['-NoProfile', '-ExecutionPolicy', 'Bypass', '-WindowStyle', 'Hidden', '-File', '"' . $l . '"'], array_map($comillas, $args))));
        return "\$ErrorActionPreference = 'Stop'\r\n\$f = " . $q("$D\\permiso.json") . "\r\n"
            . "try {\r\n  Start-Process -FilePath 'powershell.exe' -Verb RunAs -WorkingDirectory " . $q(act_afuera()) . " -ArgumentList @($lista)\r\n"
            . "  [IO.File]::WriteAllText(\$f, ('{\"resultado\":\"concedido\",\"para\":\"$para\",\"ts\":' + [DateTimeOffset]::UtcNow.ToUnixTimeSeconds() + '}'))\r\n"
            . "} catch {\r\n  [IO.File]::WriteAllText(\$f, ('{\"resultado\":\"rechazado\",\"para\":\"$para\",\"ts\":' + [DateTimeOffset]::UtcNow.ToUnixTimeSeconds() + '}'))\r\n"
            . ($para === 'actualizar' ? "  & " . $q($fp) . " php-cli " . $q($h) . " terminar " . $q(raiz()) . " error 'No se concedió el permiso de administrador: no se tocó nada'\r\n" : '')
            . "}\r\n";
}
function act_ejecutar_ps(string $ps1): void {
    $h = popen('cd /d ' . escapeshellarg(act_afuera()) . ' && start "" /B powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File ' . escapeshellarg($ps1), 'r'); if ($h) pclose($h);
}
/** «Pedir permiso» desde la pantalla: arregla dueños/permisos de la carpeta del producto y de la de al lado (comando «permisos» del lanzador). */
function act_pedir_permiso(): array { return act_elevar(['permisos', act_usuario_so()], 'permisos'); }

// ---------------------------------------------------------------- revisar antes de tocar nada (1.8.1)
/** Prueba real de escritura: crear y borrar un archivo (is_writable miente con ACL de Windows y con carpetas de red). */
function act_puede_escribir(string $dir, bool $carpeta = false): bool {
    if (!is_dir($dir)) return false;
    $n = $dir . '/.iproy-prueba-' . bin2hex(random_bytes(3));
    if ($carpeta) { if (!@mkdir($n)) return false; $ok = @rename($n, "$n-r"); @rmdir($ok ? "$n-r" : $n); return $ok; }
    if (@file_put_contents($n, 'x') !== 1) return false; @unlink($n); return true;
}
/** Archivos del código que el usuario del nodo no puede reemplazar (dueño root en Linux, solo lectura en Windows). */
function act_no_escribibles(int $tope = 20000): array {
    $mal = []; $n = 0;
    foreach (['app', 'modulos', 'modulos.disponibles', 'tools', 'incubadora', 'conf'] as $d) {
        if (!is_dir(raiz() . "/$d")) continue;
        if (!is_writable(raiz() . "/$d")) $mal[] = $d;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(raiz() . "/$d", \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) { if (++$n > $tope || count($mal) >= 12) break 2; if (!is_writable($f->getPathname())) $mal[] = substr($f->getPathname(), strlen(raiz()) + 1); }
    }
    return $mal;
}
function act_revisar(bool $red = true): array {
    $C = [];
    $c = function (string $id, string $titulo, bool $ok, string $detalle, bool $grave = true, ?string $arreglo = null) use (&$C) { $C[] = compact('id', 'titulo', 'ok', 'detalle', 'grave', 'arreglo'); };
    $raiz = raiz(); $afuera = act_afuera(); $win = PHP_OS_FAMILY === 'Windows'; $yo = act_usuario_so();
    $c('lanzador', 'Lanzador con actualizaciones', act_lanzador() !== null, act_lanzador() ? basename((string) act_lanzador()) : 'Falta ' . (producto()['nombre'] ?? 'iProy') . ($win ? '-Control.ps1' : '-Control.sh') . ' o tools/actualizar.php: instalá esta versión una vez a mano');
    $c('escribir_producto', 'Escribir en la carpeta del producto', act_puede_escribir($raiz), $raiz, true, 'permiso');
    $c('escribir_afuera', 'Crear carpetas al lado del producto', act_puede_escribir($afuera, true), "$afuera (ahí quedan el código anterior para «volver atrás» y la copia de trabajo)", true, 'permiso');
    $mal = act_no_escribibles();
    $c('escribir_codigo', 'Reemplazar los archivos del código', !$mal, $mal ? 'No se pueden cambiar: ' . implode(', ', array_slice($mal, 0, 6)) . (count($mal) > 6 ? '…' : '') . ($win ? ' (solo lectura o de otro usuario)' : ' (de otro dueño: ¿se instaló con sudo?)') : 'app, módulos, herramientas e incubadora', true, 'permiso');
    $bk = $raiz . '/data/backups'; @mkdir($bk, 0700, true);
    $c('respaldo', 'Guardar el respaldo de la base', act_puede_escribir($bk), $bk, true, 'permiso');
    $libre = @disk_free_space($afuera); $hace = 600 * 1048576;
    $c('espacio', 'Espacio libre en el disco', $libre === false || $libre >= $hace, $libre === false ? 'no se pudo medir' : round($libre / 1073741824, 1) . ' GB libres (hacen falta unos 600 MB)');
    $c('curl', 'PHP con curl (para bajar de GitHub)', function_exists('curl_init'), function_exists('curl_init') ? 'sí' : 'sin curl: subí el .zip a mano', false);
    if ($win && preg_match('#^[A-Z]:\\\\Program Files#i', $raiz)) $c('carpeta_protegida', 'Carpeta protegida de Windows', false, 'El producto está dentro de «Program Files»: cada actualización va a pedir permiso de administrador', false, 'permiso');
    if ($red && function_exists('curl_init')) {
        try { $d = act_buscar(); $c('github', 'Llegar a GitHub', true, 'Última versión publicada: ' . $d['version'] . ($d['verificable'] ? ' (con SHA256SUMS)' : ' (sin SHA256SUMS: habrá que confirmar)'), false); }
        catch (\Throwable $x) { $c('github', 'Llegar a GitHub', false, $x->getMessage(), false); }
    }
    $ok = !array_filter($C, fn($x) => !$x['ok'] && $x['grave']);
    return act_json('revision', ['ok' => $ok, 'fecha' => date('c'), 'usuario_so' => $yo, 'sistema' => PHP_OS_FAMILY, 'comprobaciones' => $C]);
}
