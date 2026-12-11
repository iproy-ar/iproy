#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
# Prueba de los plugins (1.8.1, parte 14) sobre UN nodo iniciado: revisar un .zip sin ejecutarlo, las condiciones que lo rechazan,
# instalar, activar, usar, actualizar, desactivar y quitar; y que solo el administrador puede hacerlo.
#   bash pruebas/plugins.sh <carpeta-nodo>
# Usa el plugin de ejemplo plugins/servicios_generales con otro id (pp<azar>) y lo quita al terminar. Como en cualquier plugin que se quita,
# su tabla (p<azar>_pedido) queda en la base del nodo de prueba.
set -u
D="$(cd "$1" && pwd)"; R="$(cd "$(dirname "$0")/.." && pwd)"; env="$(ls "$D"/data/*.env | grep -v secrets | head -1)"; P="$(basename "$env" .env | tr a-z A-Z)"
set -a; . "$env"; . "$D/data/secrets.env"; set +a; eval "PORT=\$${P}_PUERTO TOK=\$${P}_TICK_TOKEN"
B="http://127.0.0.1:$PORT/api"; T=$(mktemp -d); CJ="$T/cj"
A() { curl -s -m 60 -X "$1" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "$B/$2"; }
U() { curl -s -m 60 -b "$CJ" -c "$CJ" -X "$1" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "$B/$2"; }
Z() { curl -s -m 60 -X POST -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/zip' --data-binary "@$1" "$B/plugins/revisar?nombre=$(basename "$1")"; }
OK=0; MAL=0; ver() { if [[ "$2" == *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:500}"; MAL=$((MAL+1)); fi; }
no()  { if [[ "$2" != *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:500}"; MAL=$((MAL+1)); fi; }
js() { python3 -c "import sys,json; d=json.load(sys.stdin); print($1)" 2>/dev/null; }
S=$RANDOM; ID="pp$S"; PF="p${S}_"; UU="plgso$S"; CL="P1-$(head -c 30 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 16)"
limpiar() { A POST "modulos/$ID/desactivar" >/dev/null; A DELETE "plugins/$ID" >/dev/null; A PUT "usuarios/$UU" '{"activo":0}' >/dev/null; rm -rf "$T"; }
trap limpiar EXIT

# Arma variantes del plugin de ejemplo: armar <salida.zip> <versión> [receta python que modifica «a» (dict ruta→bytes) y «m» (manifiesto)]
armar() { python3 - "$R/plugins/servicios_generales" "$1" "$ID" "$PF" "$2" "${3:-}" <<'PY'
import sys, os, json, zipfile, re
src, out, pid, pf, ver, receta = sys.argv[1:7]
ns = 'Plugins\\' + ''.join(x.capitalize() for x in pid.split('_'))
a = {}
for d, _, fs in os.walk(src):
    for f in fs:
        p = os.path.join(d, f); rel = os.path.relpath(p, src).replace(os.sep, '/')
        t = open(p, 'rb').read().decode()
        t = t.replace('Plugins\\ServiciosGenerales', ns).replace('servicios_generales', pid).replace('sg_pedido', pf + 'pedido').replace("'SG-'", "'" + pid.upper() + "-'")
        t = t.replace("sgral_requerimientos", pid + "_req").replace("sgral_gestion", pid + "_ges").replace('servgen', 'g' + pid)
        a[rel] = t.encode()
m = json.loads(a['modulo.json']); m['version'] = ver; m['tablas'] = pf; m['nombre'] = 'Plugin de prueba ' + pid
carpeta = pid + '/'; extra = []
exec(receta)
if m is not None: a['modulo.json'] = json.dumps(m, ensure_ascii=False).encode()
with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as z:
    for k, v in a.items(): z.writestr(carpeta + k, v)
    for zi, v in extra: z.writestr(zi, v)
PY
}
rev() { armar "$T/x.zip" 1.0.0 "$1"; Z "$T/x.zip"; }

echo "1) Lista y condiciones"
L="$(A GET plugins)"
ver "lista de plugins con las condiciones" "$L" '"condiciones":{"zip_mb":4'
ver "la instalación desde la pantalla está encendida" "$L" '"web":true'
ver "carpeta fuera del código" "$L" '"carpeta":"data/plugins"'

echo "2) Revisar sin instalar"
armar "$T/ok.zip" 1.0.0
RV="$(Z "$T/ok.zip")"; SHA="$(echo "$RV" | js "d['revision']['sha256']")"
ver "el plugin de ejemplo cumple las condiciones" "$(echo "$RV" | js "d['revision']['errores']")" '[]'
ver "dice que es nuevo" "$RV" '"comparacion":"nuevo"'
ver "muestra qué trae (migraciones, permisos, grupo de menú)" "$(echo "$RV" | js "[len(d['revision']['trae']['migraciones']), sorted(d['revision']['trae']['capacidades']), d['revision']['trae']['grupo']['id']]")" "[1, ['$ID.gestionar', '$ID.pedir'], 'g$ID']"
ver "el SHA-256 es el del archivo" "$SHA" "$(sha256sum "$T/ok.zip" | cut -d' ' -f1)"
no "revisar no instala" "$(A GET plugins)" "\"id\":\"$ID\""
ver "modulo.json en la raíz del .zip también vale" "$(rev "carpeta = ''" | js "d['revision']['errores']")" '[]'

echo "3) Condiciones que rechazan el .zip"
printf 'esto no es un zip' > "$T/no.zip"
ver "no es un .zip" "$(Z "$T/no.zip")" 'no es un .zip'
ver "sin modulo.json" "$(rev "del a['modulo.json']; m = None")" 'falta modulo.json'
ver "dos plugins en un archivo" "$(rev "extra.append(('otro/modulo.json', b'{}'))")" 'más de un modulo.json'
ver "archivo fuera de la carpeta del plugin" "$(rev "extra.append(('suelto.php', b'<?php'))")" 'fuera de la carpeta'
ver "ruta con «..»" "$(rev "extra.append((carpeta + '../../app/x.php', b'<?php'))")" 'no admitido'
ver "archivo oculto" "$(rev "a['.htaccess'] = b'x'")" 'no admitido'
ver "ejecutable adentro" "$(rev "a['bin/herramienta.exe'] = b'MZ'")" 'tipo de archivo no admitido'
ver "otro .zip adentro" "$(rev "a['extra.zip'] = b'PK'")" 'tipo de archivo no admitido'
ver "falta \"tipo\": \"plugin\"" "$(rev "del m['tipo']")" 'falta \"tipo\"'
ver "sin autor" "$(rev "del m['autor']")" 'falta «autor»'
ver "sin licencia" "$(rev "del m['licencia']")" 'falta licencia'
ver "ABI de otro núcleo" "$(rev "m['abi'] = 9")" 'incompatible'
ver "pide otro núcleo" "$(rev "m['nucleo'] = '>=9.0'")" 'pide núcleo'
ver "versión que no es x.y.z" "$(rev "m['version'] = 'uno'")" 'semver'
ver "id de un módulo de fábrica" "$(rev "m['id'] = 'stock'; a = {k: v.replace(pid.encode(), b'stock') for k, v in a.items()}")" 'módulo de fábrica'
ver "id reservado" "$(rev "m['id'] = 'nucleo'")" 'reservado'
ver "capacidad del núcleo (escalar permisos)" "$(rev "m['capacidades']['usuarios.admin'] = ['SO']")" 'debe empezar con'
ver "rol que no existe" "$(rev "m['capacidades'][pid + '.x'] = ['ZZ']")" 'rol que no existe'
ver "el manifiesto nombra un archivo que no está" "$(rev "del a['rutas.php']")" 'archivo que no está'
ver "PHP con error de sintaxis" "$(rev "a['lib.php'] += b'\nfunction rota( {'")" 'error de sintaxis'
ver "PHP con llamada al sistema" "$(rev "a['lib.php'] += b'\nfunction f() { return shell_exec(\"id\"); }'")" 'no se admite shell_exec()'
ver "PHP con eval" "$(rev "a['lib.php'] += b'\nfunction g() { eval(\"1;\"); }'")" 'no se admite eval()'
ver "PHP con acentos graves" "$(rev "a['lib.php'] += b'\nfunction k() { return \`id\`; }'")" 'acentos graves'
ver "PHP en el espacio de nombres del núcleo" "$(rev "a['lib.php'] = a['lib.php'].replace(b'namespace Plugins', b'namespace Nucleo')")" 'espacio de nombres debe ser'
ver "PHP que declara funciones sin espacio de nombres" "$(rev "a['suelto.php'] = b'<?php\nfunction puede() { return true; }'")" 'sin «namespace'
ver "include de una ruta armada" "$(rev "a['lib.php'] += b'\nfunction i(\$x) { include \$x; }'")" 'include/require'
ver "migración sobre una tabla del núcleo" "$(rev "a['sql/002_malo.sql'] = b\"UPDATE nucleo_usuario SET rol = 'AD';\"")" 'no empieza con'
ver "migración que da permisos" "$(rev "a['sql/002_malo.sql'] = b\"GRANT ALL ON *.* TO 'x'@'%';\"")" 'no se admite «GRANT»'
ver "migración mal nombrada" "$(rev "a['sql/cambios.sql'] = b'SELECT 1;'")" 'NNN_nombre.sql'
ver "prefijo de tablas de un módulo de fábrica" "$(rev "m['tablas'] = 'stock_'")" 'ya lo usa'
ver "migraciones sin declarar \"tablas\"" "$(rev "del m['tablas']")" 'le falta \"tablas\"'
ver "SVG con script" "$(rev "a['icono.svg'] = b'<svg xmlns=\"http://www.w3.org/2000/svg\"><script>1</script></svg>'")" 'no puede traer scripts'
ver "imagen que no es imagen" "$(rev "a['foto.png'] = b'<?php echo 1;'")" 'no es una imagen'
ver "archivo demasiado grande" "$(rev "a['grande.txt'] = b'a' * (2 * 1048576 + 10)")" 'pesa más de'
python3 - "$T/enlace.zip" "$ID" <<'PY'
import sys, zipfile
z = zipfile.ZipFile(sys.argv[1], 'w'); zi = zipfile.ZipInfo(sys.argv[2] + '/modulo.json'); z.writestr(zi, '{}')
zi = zipfile.ZipInfo(sys.argv[2] + '/enlace.php'); zi.create_system = 3; zi.external_attr = 0o120777 << 16; z.writestr(zi, '/etc/passwd'); z.close()
PY
ver "enlace simbólico" "$(Z "$T/enlace.zip")" 'enlace simbólico'
head -c 5000000 /dev/urandom > "$T/gordo.zip"
ver "más de 4 MB" "$(Z "$T/gordo.zip")" 'pesa más de 4 MB'
ver "el rechazo queda en el diario" "$(A GET 'proc/diario?n=60')" 'plugin.rechazado'
no "nada de lo rechazado quedó instalado" "$(A GET plugins)" "\"id\":\"$ID\""

echo "4) Instalar: queda desactivado"
ver "instalar pide el SHA-256 revisado" "$(A POST plugins/instalar '{"sha256":"abc"}')" 'Falta el SHA-256'
ver "un SHA-256 que no se revisó → 404" "$(A POST plugins/instalar "{\"sha256\":\"$(printf '0%.0s' {1..64})\"}")" 'ya no está en espera'
Z "$T/ok.zip" >/dev/null
IN="$(A POST plugins/instalar "{\"sha256\":\"$SHA\"}")"
ver "instalado" "$(echo "$IN" | js "[d['plugin']['id'], d['plugin']['estado'], d['actualizado']]")" "['$ID', 'desactivado', False]"
ver "está en data/plugins, no en modulos/" "$( [ -f "$D/data/plugins/$ID/modulo.json" ] && [ ! -e "$D/modulos/$ID" ] && echo si)" 'si'
ver "figura como plugin en Sistema › Módulos" "$(A GET proc/modulos | js "[(x['estado'], x.get('plugin')) for x in d['modulos'] if x['id']=='$ID']")" "[('desactivado', True)]"
ver "desactivado: su API no responde" "$(A GET m/$ID/listas)" 'no está cargado'
no "desactivado: no suma interfaz" "$(A GET sesion)" "\"modulo\":\"$ID\""
ver "queda en el diario firmado con su SHA-256" "$(A GET 'proc/diario?n=20' | js "[x['detalle'].get('sha256') for x in d['diario'] if x['tipo']=='plugin.instalado' and x['objeto']=='$ID']")" "$SHA"

echo "5) Activar y usar"
ver "activar" "$(A POST modulos/$ID/activar | js "d['estado']['$ID']")" 'cargado'
ver "corrió su migración" "$(A GET proc/modulos | js "[len(x['migraciones']) for x in d['modulos'] if x['id']=='$ID']")" '[1]'
SE="$(A GET sesion)"
ver "suma su interfaz y su grupo de menú" "$(echo "$SE" | js "[(u.get('plugin'), u['grupo']['id']) for u in d['ui'] if u['modulo']=='$ID']")" "[(True, 'g$ID')]"
ver "se sirve su ui.js" "$(A GET modulos/$ID/ui.js | head -c 300)" 'SPDX-License-Identifier'
ver "sus capacidades existen" "$(echo "$SE" | js "'$ID.gestionar' in d['capacidades']")" 'True'
ver "su API responde" "$(A GET m/$ID/listas | js "sorted(d['listas']['tipos'])")" "['lim', 'mov', 'sum']"
PE="$(A POST m/$ID/pedidos '{"tipo":"sum","categoria":"Traslados","detalle":"Llevar dos cajas al depósito"}')"
ver "alta de un pedido" "$(echo "$PE" | js "[d['pedido']['estado'], d['pedido']['numero'][:len('$ID')+1]]")" "['Solicitado', '${ID^^}-']"
NP="$(echo "$PE" | js "d['pedido']['id']")"
ver "validación del propio plugin" "$(A POST m/$ID/pedidos '{"tipo":"mov","destino":"Casa de Gobierno","traslado":"Bulto"}')" 'día y la hora'
ver "cambio de estado" "$(A POST m/$ID/pedidos/$NP/estado '{"estado":"En curso"}' | js "d['pedido']['estado']")" 'En curso'
ver "rechazar pide el motivo" "$(A POST m/$ID/pedidos/$NP/estado '{"estado":"Rechazado"}')" 'por qué'
ver "sus hechos van al diario" "$(A GET 'proc/diario?n=20')" "$ID.pedido"
ver "su configuración se lee como la de cualquier módulo" "$(A GET modulos/$ID/config | js "d['config']['traslados'][0]")" 'Bulto'

echo "6) Solo el administrador"
A POST nucleo/usuario "{\"usuario\":\"$UU\",\"nombre\":\"Solicitante P\",\"rol\":\"SO\",\"clave\":\"$CL\"}" >/dev/null
U POST sesion "{\"usuario\":\"$UU\",\"clave\":\"$CL\"}" >/dev/null
ver "un usuario común no ve la lista de plugins" "$(U GET plugins)" 'modulos.admin'
ver "ni puede subir uno" "$(curl -s -b "$CJ" -X POST -H 'X-Nucleo: 1' -H 'Content-Type: application/zip' --data-binary "@$T/ok.zip" "$B/plugins/revisar")" 'modulos.admin'
ver "ni instalar" "$(U POST plugins/instalar "{\"sha256\":\"$SHA\"}")" 'modulos.admin'
ver "ni quitar" "$(U DELETE plugins/$ID)" 'modulos.admin'
ver "ni activar o desactivar" "$(U POST modulos/$ID/desactivar)" 'modulos.admin'
ver "la capacidad concedible del plugin no la tiene por su rol" "$(U POST m/$ID/pedidos/$NP/estado '{"estado":"Cumplido"}')" "$ID.gestionar"

echo "7) Actualizar"
armar "$T/v101.zip" 1.0.1 "a['sql/002_nota.sql'] = ('ALTER TABLE ' + pf + 'pedido ADD COLUMN extra VARCHAR(20) NULL;').encode()"
R2="$(Z "$T/v101.zip")"; S2="$(echo "$R2" | js "d['revision']['sha256']")"
ver "la revisión dice que actualiza" "$(echo "$R2" | js "[d['revision']['comparacion'], d['revision']['instalada'], d['revision']['errores']]")" "['actualiza', '1.0.0', []]"
I2="$(A POST plugins/instalar "{\"sha256\":\"$S2\"}")"
ver "actualizado y sigue activo" "$(echo "$I2" | js "[d['actualizado'], d['plugin']['version'], d['plugin']['estado']]")" "[True, '1.0.1', 'cargado']"
ver "corrió la migración nueva" "$(echo "$I2" | js "d['migraciones']")" "002_nota.sql"
ver "los datos siguen" "$(A GET m/$ID/pedidos/$NP | js "d['pedido']['estado']")" 'En curso'
Z "$T/ok.zip" >/dev/null
ver "una versión anterior pide confirmación" "$(A POST plugins/instalar "{\"sha256\":\"$SHA\"}")" '"codigo":"anterior"'

echo "8) Desactivar y quitar"
ver "activo no se quita" "$(A DELETE plugins/$ID)" 'Primero desactivá'
ver "un módulo de fábrica no se quita" "$(A DELETE plugins/stock)" 'módulo de fábrica'
ver "desactivar" "$(A POST modulos/$ID/desactivar | js "d['estado']['$ID']")" 'desactivado'
ver "quitar" "$(A DELETE plugins/$ID | js "[x['id'] for x in d['plugins'] if x['id']=='$ID']")" '[]'
ver "la carpeta se apartó" "$( [ ! -e "$D/data/plugins/$ID" ] && ls "$D/data/plugins/.quitados" | grep -c "^$ID-1.0.1-")" '1'
ver "su API ya no existe" "$(A GET m/$ID/listas)" 'no está cargado'
ver "quedó en el diario" "$(A GET 'proc/diario?n=20')" 'plugin.quitado'

echo "9) Apagar la instalación desde la pantalla"
cp "$env" "$T/env.bak"; echo 'IPROY_PLUGINS_WEB=no' >> "$env"
ver "la lista lo dice" "$(A GET plugins)" '"web":false'
ver "no acepta archivos" "$(Z "$T/ok.zip")" 'plugins-apagados'
cp "$T/env.bak" "$env"
ver "vuelve a encenderse" "$(A GET plugins)" '"web":true'

echo; echo "Resultado: $OK bien, $MAL mal"; [ "$MAL" -eq 0 ]
