#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
# Prueba del módulo intercambio 1.0.0 sobre UN nodo iniciado (con migracion, stock y preventivos): paquete de un sistema de origen
# inventado (se arma con el propio motor del formato desde una base temporal), subida en partes, verificación por SHA-256, paquete
# dañado, traducción simulada y cargada (repetible), solo lectura de lo traído, tomar el control, paquete de vuelta y exportación del nodo.
#   bash pruebas/intercambio.sh <carpeta-nodo>
# Necesita php con pdo_mysql (o PHP="<nodo>/runtime/linux-x64/frankenphp php-cli"), curl, python3, unzip y el cliente mariadb.
# Lo que carga queda en el nodo con un sufijo propio de cada corrida (el Servidor PIM no borra recursos); la base temporal se borra.
set -u
D="$(cd "$1" && pwd)"; AQUI="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"; env="$(ls "$D"/data/*.env | grep -v secrets | head -1)"; P="$(basename "$env" .env | tr a-z A-Z)"
set -a; . "$env"; . "$D/data/secrets.env"; set +a; eval "PORT=\$${P}_PUERTO TOK=\$${P}_TICK_TOKEN ROOT=\$${P}_DB_ROOT_PASS"
B="http://127.0.0.1:$PORT/api"; T=$(mktemp -d); CJ="$T/cj"; SOCK="$(grep -m1 '^socket=' "$D/data/my.cnf" | cut -d= -f2)"; PHPB="${PHP:-php}"
A() { curl -s -m 600 -X "$1" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${4:+-H "$4"} ${3:+-d "$3"} "$B/$2"; }
AF() { curl -s -m 600 -X "$1" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' --data-binary "@$3" "$B/$2"; }
U() { curl -s -m 60 -b "$CJ" -c "$CJ" -X "$1" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "$B/$2"; }
SQL() { mariadb --socket="$SOCK" -uroot -p"$ROOT" -N -e "$1" 2>/dev/null; }
OK=0; MAL=0; ver() { if [[ "$2" == *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:500}"; MAL=$((MAL+1)); fi; }
no()  { if [[ "$2" != *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:400}"; MAL=$((MAL+1)); fi; }
js() { python3 -c "import sys,json; d=json.load(sys.stdin); print($1)" 2>/dev/null; }
R=$RANDOM; GM="ixgm$R"; CL="X1-$(head -c 30 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 16)"; DBO="ix_origen_$R"; M=m/intercambio; SECRETO="SECRETO${R}XYZ"; SG="$(printf 'I%04X' $R | tr 0-9 G-P)"
trap 'A PUT "usuarios/$GM" "{\"activo\":0}" >/dev/null; for u in $(SQL "SELECT usuario FROM iproy.nucleo_usuario WHERE email LIKE \"%@ix$R.example\""); do A PUT "usuarios/$u" "{\"activo\":0}" >/dev/null; done; SQL "DROP DATABASE IF EXISTS $DBO"; for i in ${IDS:-}; do A POST $M/quitar "{\"id\":\"$i\"}" >/dev/null; done; rm -rf "$T"' EXIT
A POST nucleo/usuario "{\"usuario\":\"$GM\",\"nombre\":\"Gestor Ix\",\"rol\":\"GM\",\"clave\":\"$CL\"}" >/dev/null; U POST sesion "{\"usuario\":\"$GM\",\"clave\":\"$CL\"}" >/dev/null
# sube un archivo en partes de 700 KB y devuelve el id del paquete
subir() { python3 - "$1" "$B" "$P" "$TOK" <<'PY'
import sys, json, base64, urllib.request
f, b, p, tok = sys.argv[1:5]; d = open(f, 'rb').read(); ident = ''
for i in range(0, max(1, len(d)), 700000):
    q = urllib.request.Request(b + '/m/intercambio/subir', method='POST', data=json.dumps({'id': ident, 'nombre': f.split('/')[-1], 'b64': base64.b64encode(d[i:i+700000]).decode()}).encode(), headers={f'X-{p}-Tick': tok, 'X-Nucleo': '1', 'Content-Type': 'application/json'})
    try: r = json.loads(urllib.request.urlopen(q, timeout=120).read())
    except urllib.error.HTTPError as e: print(e.read().decode()[:300]); sys.exit()
    ident = r['id']
print(ident)
PY
}
verificar() { local r; while :; do r="$(A POST $M/verificar "{\"id\":\"$1\"}")"; [[ "$r" == *'"fase":"verificado"'* || "$r" != *'"ok":true'* ]] && break; done; echo "$r"; }
traducir() { local d=0 r; while :; do r="$(A POST $M/traducir "{\"id\":\"$1\",\"paso\":$2,\"simular\":$3,\"desde\":$d}")"; d="$(echo "$r" | js "d['sigue']")"; [[ "$d" =~ ^[0-9]+$ ]] || break; done; echo "$r"; }

echo "1) Permisos y estado"
ver "solo el administrador entra (un gestor no)" "$(U GET $M/estado)" '"ok":false'
E="$(A GET $M/estado)"
ver "dice el formato y las bases del nodo (núcleo y Servidor PIM)" "$(echo "$E" | js "(d['formato'], sorted(d['bases']))")" "('pim-intercambio/1', ['nodo', 'pim'])"
ver "identificador de paquete inválido → 422" "$(A POST $M/abrir '{"id":"../../etc"}')" 'inválido'

echo "2) Paquete de un sistema de origen (base temporal, armado con el motor del formato)"
SQL "CREATE DATABASE $DBO CHARACTER SET utf8mb4; USE $DBO;
  CREATE TABLE sectores (id INT PRIMARY KEY, nombre VARCHAR(80));
  CREATE TABLE contratistas (cod VARCHAR(20) PRIMARY KEY, razon VARCHAR(80), activa TINYINT);
  CREATE TABLE aparatos (id INT PRIMARY KEY, etiqueta VARCHAR(30), nombre VARCHAR(80), sector_id INT, marca VARCHAR(40), clase VARCHAR(4), nota BLOB NULL);
  CREATE TABLE pedidos (nro INT PRIMARY KEY, fecha DATETIME, situacion VARCHAR(20), sector VARCHAR(80), texto TEXT, contratista VARCHAR(20), inicio DATETIME NULL, cierre DATETIME NULL, urgencia CHAR(1), aparato_id INT NULL);
  CREATE TABLE deposito (codigo VARCHAR(30) PRIMARY KEY, rubro VARCHAR(40), subrubro VARCHAR(40), detalle VARCHAR(120), fabricante VARCHAR(40), medida VARCHAR(20), hay DECIMAL(10,2), minimo DECIMAL(10,2), precio DECIMAL(12,2));
  CREATE TABLE vendedores (id INT PRIMARY KEY, nombre VARCHAR(80), correo VARCHAR(80));
  CREATE TABLE personas (correo VARCHAR(80) PRIMARY KEY, nombre VARCHAR(40), apellido VARCHAR(40), perfil VARCHAR(20), password_hash VARCHAR(80), estado VARCHAR(10));
  CREATE TABLE sesion_tokens (t VARCHAR(40) PRIMARY KEY, de VARCHAR(80));
  INSERT INTO sectores VALUES (1, 'Guardia Ix $R'), (2, 'Terapia Ix $R');
  INSERT INTO contratistas VALUES ('IXA$R', 'Contratista A $R', 1), ('IXB$R', 'Contratista B $R', 0);
  INSERT INTO aparatos VALUES (1, 'IXE-$R-1', 'Monitor ''de prueba''', 1, 'Acme', 'A', 0x00FF10), (2, 'IXE-$R-2', 'Respirador', 9, NULL, 'C', NULL);
  INSERT INTO pedidos VALUES (9${R}1, '2026-03-01 08:00:00', 'Terminado', 'Guardia Ix $R', 'Línea 1\nLínea 2; con ''comillas'' y \\\\ barra', 'IXA$R', '2026-03-01 09:00:00', '2026-03-02 10:00:00', 'A', 1),
    (9${R}2, '2026-03-05 08:00:00', 'Frenado', 'Terapia Ix $R', 'Falta repuesto 🔧', 'IXA$R', NULL, NULL, 'C', NULL),
    (9${R}3, '2026-03-06 08:00:00', 'Inventado', 'Guardia Ix $R', 'Estado sin equivalencia', 'IXB$R', NULL, NULL, 'D', NULL),
    (9${R}4, '2026-03-07 08:00:00', 'Terminado', 'Guardia Ix $R', 'Cierre antes del alta', 'IXA$R', NULL, '2026-03-01 08:00:00', 'B', NULL);
  INSERT INTO deposito VALUES ('7${R}1-$SG-TOR', 'Rubro Ix $R', 'Tornillos', 'Tornillo 6 mm', 'Acme Ix $R', 'UNIDAD', 40, 10, 12.5), ('7${R}2-$SG-CAB', 'Rubro Ix $R', 'Cables', 'Cable 2,5 mm', NULL, 'METROS', 15.5, 0, 800), ('7${R}3-$SG-TOR', 'Rubro Ix $R', 'Tornillos', 'Tornillo 8 mm', 'Acme Ix $R', 'UNIDAD', 0, 5, NULL);
  INSERT INTO vendedores VALUES (1, 'Ferretería Ix $R', 'ventas@ix$R.example');
  INSERT INTO personas VALUES ('jefa@ix$R.example', 'Ana', 'Pérez', 'gestion', '$SECRETO', 'activo'), ('tec@ix$R.example', 'Luis', 'Gómez', 'tecnico', '$SECRETO', 'activo'), ('raro@ix$R.example', 'Sin', 'Rol', 'otro', '$SECRETO', 'activo'), ('baja@ix$R.example', 'Ex', 'Usuario', 'gestion', '$SECRETO', 'baja');
  INSERT INTO sesion_tokens VALUES ('$SECRETO', 'jefa@ix$R.example');"
cat > "$T/trad.json" <<JSON
{"version":1,"sistema":"SistemaOrigen$R","pasos":[
 {"destino":"servicios","titulo":"Sectores","tabla":"ot.sectores","campos":{"nombre":"nombre"}},
 {"destino":"empresas","titulo":"Contratistas","tabla":"ot.contratistas","campos":{"codigo":"cod","nombre":"razon","activo":"activa"},"fijos":{"tipo":"empresa"}},
 {"destino":"equipos","titulo":"Aparatos","tabla":"ot.aparatos","campos":{"codigo":"etiqueta","nombre":"nombre","fabricante":"marca","riesgo":"clase"},"unir":[{"tabla":"ot.sectores","clave":"id","desde":"sector_id","traer":{"servicio":"nombre"}}]},
 {"destino":"ordenes","titulo":"Pedidos","tabla":"ot.pedidos","crear_faltantes":true,"campos":{"numero":"nro","alta":"fecha","estado":"situacion","servicio":"sector","detalle":"texto","empresa":"contratista","inicio":"inicio","fin":"cierre","prioridad":"urgencia"},
  "unir":[{"tabla":"ot.aparatos","clave":"id","desde":"aparato_id","traer":{"equipo":"etiqueta"}}],"valores":{"estado":{"terminado":"Finalizado","frenado":"Atención"}}},
 {"destino":"proveedores","titulo":"Vendedores","tabla":"ot.vendedores","campos":{"nombre":"nombre","email":"correo"}},
 {"destino":"insumos","titulo":"Depósito","tabla":"ot.deposito","campos":{"codigo":"codigo","categoria":"rubro","subcategoria":"subrubro","descripcion":"detalle","marca":"fabricante","unidad":"medida","existencia":"hay","minimo":"minimo","precio":"precio"},"valores":{"unidad":{"unidad":"u","metros":"m"}}},
 {"destino":"usuarios","titulo":"Personas","tabla":"ot.personas","filtro":{"estado":"activo"},"campos":{"email":"correo","nombre":{"juntar":["nombre","apellido"],"con":" "},"rol":"perfil"},"valores":{"rol":{"gestion":"GM","tecnico":"SO"}}},
 {"destino":"hologramas","titulo":"Destino que este nodo no conoce","tabla":"ot.sectores","campos":{"nombre":"nombre"}}],
 "vuelta":{"ordenes":{"tabla":"ot.pedidos","clave":{"nro":"numero"},"campos":{"situacion":"estado","inicio":"inicio","cierre":"fin","urgencia":"prioridad"},
  "valores":{"situacion":{"en-ejecucion":"En curso","finalizada":"Terminado","en-espera":"Frenado"},"urgencia":{"stat":"A","asap":"B","urgent":"C","routine":"D"}}}}}
JSON
ZIP="$($PHPB "$AQUI/intercambio_paquete.php" "$SOCK" "$ROOT" "$DBO" "$T/origen" "$T/trad.json" "SistemaOrigen$R" 2>&1 | tail -1)"
ver "el motor arma el paquete (por pasos de una página)" "$(unzip -tq "$ZIP" 2>&1 | tail -1)" 'No errors'
ver "trae manifiesto, estructura, datos por tabla, planilla y traducción" "$(unzip -Z1 "$ZIP" | grep -v '^datos/' | sort | tr '\n' ' ')" 'LEEME.txt estructura/ot.sql manifest.json traduccion.json xlsx/ot.xlsx'
MAN="$(unzip -p "$ZIP" manifest.json)"
ver "la tabla de tokens no viaja" "$(echo "$MAN" | js "[o['tabla'] for o in d['bases']['ot']['omitidas']]")" "['sesion_tokens']"
ver "la columna de la clave no viaja y el manifiesto lo dice" "$(echo "$MAN" | js "[(c['nombre'], c['en_sql']) for c in d['bases']['ot']['tablas']['personas']['columnas'] if not c['en_sql']]")" "[('password_hash', False)]"
no "ningún secreto dentro del paquete" "$( (for f in $(unzip -Z1 "$ZIP" | grep 'sql.gz$'); do unzip -p "$ZIP" "$f" | zcat; done; unzip -p "$ZIP" xlsx/ot.xlsx | strings; echo "$MAN") | grep -c "$SECRETO")" '1'
ver "cada INSERT es una sola línea, aunque el texto tenga saltos" "$(unzip -p "$ZIP" datos/ot/pedidos.sql.gz | zcat | grep -c '^INSERT INTO ')/$(unzip -p "$ZIP" datos/ot/pedidos.sql.gz | zcat | grep -vc '^\(INSERT INTO \|-- \|SET \|CREATE TABLE \)')" '1/0'

echo "3) Subir en partes, abrir y verificar"
ID="$(subir "$ZIP")"; IDS="$ID"
ver "la subida devuelve el identificador" "$ID" 'imp-'
ver "verificar antes de abrir → 422" "$(A POST $M/verificar "{\"id\":\"$ID\"}")" 'falta terminar de subir'
ver "abrir lee el manifiesto y guarda la traducción" "$(A POST $M/abrir "{\"id\":\"$ID\"}" | js "(d['fase'], d['archivos'], d['traduccion'])")" "('verificando', 7, True)"
V="$(verificar "$ID")"
ver "verificado: 7 archivos, ninguno dañado, 18 filas" "$(echo "$V" | js "(d['fase'], d['hechos'], d['informe']['dañadas'], d['informe']['filas'], d['origen'].split(' · ')[0])")" "('verificado', 7, 0, 18, 'SistemaOrigen$R 3.2')"
PQ="$(A GET $M/paquete/$ID)"
ver "ofrece los pasos de la traducción; el destino desconocido queda marcado" "$(echo "$PQ" | js "[(p['destino'], p['conocido']) for p in d['paquete']['pasos']][-2:]")" "[('usuarios', True), ('hologramas', False)]"
ver "recuerda qué acepta de vuelta ese sistema" "$(A GET $M/estado | js "[o['sistema'] for o in d['origenes']]")" "SistemaOrigen$R"
printf 'esto no es un zip' > "$T/no.zip"; IDN="$(subir "$T/no.zip")"; IDS="$IDS $IDN"
ver "un archivo que no es un paquete → 422" "$(A POST $M/abrir "{\"id\":\"$IDN\"}")" 'no es un .zip'
python3 - "$ZIP" "$T/roto.zip" <<'PY'
import sys, zipfile
a = zipfile.ZipFile(sys.argv[1]); b = zipfile.ZipFile(sys.argv[2], 'w')
for i in a.infolist():
    d = a.read(i)
    if i.filename == 'datos/ot/sectores.sql.gz': d = d[:-1] + bytes([d[-1] ^ 1])
    b.writestr(i, d, compress_type=i.compress_type)
b.close()
PY
IDR="$(subir "$T/roto.zip")"; IDS="$IDS $IDR"; A POST $M/abrir "{\"id\":\"$IDR\"}" >/dev/null
ver "un archivo de datos alterado se detecta por su SHA-256" "$(verificar "$IDR" | js "d['informe']['dañadas']")" '1'
ver "y el paquete dañado no se carga" "$(A POST $M/traducir "{\"id\":\"$IDR\",\"paso\":0,\"simular\":true}")" 'archivos dañados'

echo "4) Traducción: simular, cargar y repetir"
ver "simular servicios no escribe" "$(traducir $ID 0 true | js "(d['simulada'], d['cuenta']['nuevo'])")" '(True, 2)'
ver "no quedó nada en PIM" "$(U GET "pim/Location?name=Guardia%20Ix%20$R" | js "d.get('total', len(d.get('entry', [])))")" '0'
ver "cargar servicios: 2 nuevos" "$(traducir $ID 0 false | js "d['cuenta']['nuevo']")" '2'
ver "empresas: 2 nuevas" "$(traducir $ID 1 false | js "d['cuenta']['nuevo']")" '2'
RE="$(traducir $ID 2 false)"
ver "equipos: 2 nuevos" "$(echo "$RE" | js "d['cuenta']['nuevo']")" '2'
ver "el que nombra un sector que no existe entra sin ubicación" "$(U GET "pim/Device?identifier=IXE-$R-2" | js "'location' in d['entry'][0]['resource']")" 'False'
ver "el equipo quedó en su servicio, por la unión de tablas" "$(U GET "pim/Device?identifier=IXE-$R-1" | js "(d['entry'][0]['resource']['location']['display'], d['entry'][0]['resource']['deviceName'][0]['name'])")" "('Guardia Ix $R', \"Monitor 'de prueba'\")"
RO="$(traducir $ID 3 false)"
ver "órdenes: 2 entran y 2 no (estado sin equivalencia y cierre anterior al alta)" "$(echo "$RO" | js "(d['cuenta']['nuevo'], d['cuenta']['error'])")" '(2, 2)'
ver "informa el estado sin equivalencia" "$(echo "$RO" | js "d['sin_equivalencia']['estado']")" "'Inventado': 1"
T1="$(U GET "pim/Task?identifier=9${R}1")"; TID="$(echo "$T1" | js "d['entry'][0]['resource']['id']")"
ver "la orden terminada quedó finalizada, con su equipo" "$(echo "$T1" | js "(d['entry'][0]['resource']['businessStatus']['coding'][0]['code'], d['entry'][0]['resource'].get('focus', {}).get('display', d['entry'][0]['resource'].get('focus', {}).get('reference', ''))[:3] != '')")" "('finalizada', True)"
ver "el texto con saltos, comillas y barra llegó entero" "$(SQL "SELECT descripcion FROM iproy_pim.pim_orden WHERE numero = '9${R}1'")" "con 'comillas' y \\\\ barra"
ver "repetir no duplica: las 2 quedan iguales" "$(traducir $ID 3 false | js "(d['cuenta']['nuevo'], d['cuenta']['igual'])")" '(0, 2)'
ver "proveedores: 1 nuevo" "$(traducir $ID 4 false | js "d['cuenta']['nuevo']")" '1'
RI="$(traducir $ID 5 true)"
ver "insumos simulados: 3 nuevos, listas que se crearían y existencias que suben" "$(echo "$RI" | js "(d['cuenta']['nuevo'], sorted(d['listas_nuevas']), d['ajustes']['suben'], d['ajustes']['comprobantes'])")" "(3, ['fabricante', 'stock_categoria', 'stock_subcategoria'], 2, 0)"
ver "y no escribió ninguno" "$(SQL "SELECT COUNT(*) FROM iproy.stock_insumo WHERE codigo LIKE '7${R}%'")" '0'
RI="$(traducir $ID 5 false)"
ver "insumos cargados con un comprobante de ajuste" "$(echo "$RI" | js "(d['cuenta']['nuevo'], d['ajustes']['comprobantes'])")" '(3, 1)'
ver "conservan su código, la existencia del origen y la unidad traducida" "$(SQL "SELECT CONCAT(codigo, '|', CAST(existencia AS DOUBLE), '|', unidad) FROM iproy.stock_insumo WHERE codigo LIKE '7${R}%' ORDER BY codigo" | tr '\n' ' ')" "7${R}1-$SG-TOR|40|u 7${R}2-$SG-CAB|15.5|m 7${R}3-$SG-TOR|0|u"
ver "la sigla de la categoría sale del código del origen" "$(SQL "SELECT sigla FROM iproy.nucleo_catalogo_valor WHERE catalogo = 'stock_categoria' AND texto = 'Rubro Ix $R'")" "$SG"
ver "repetir insumos: iguales y sin comprobantes" "$(traducir $ID 5 false | js "(d['cuenta']['igual'], d['ajustes']['comprobantes'])")" '(3, 0)'
SQL "UPDATE $DBO.deposito SET hay = 25 WHERE codigo = '7${R}1-$SG-TOR'" ; ZIP2="$($PHPB "$AQUI/intercambio_paquete.php" "$SOCK" "$ROOT" "$DBO" "$T/origen2" "$T/trad.json" "SistemaOrigen$R" 2>&1 | tail -1)"; ID2="$(subir "$ZIP2")"; IDS="$IDS $ID2"; A POST $M/abrir "{\"id\":\"$ID2\"}" >/dev/null; verificar "$ID2" >/dev/null
ver "un paquete nuevo con menos existencia: baja con un egreso de ajuste" "$(traducir $ID2 5 false | js "(d['cuenta']['cambio'], d['ajustes']['bajan'])")" '(1, 1)'
ver "la existencia quedó como en el origen" "$(SQL "SELECT CAST(existencia AS DOUBLE) FROM iproy.stock_insumo WHERE codigo = '7${R}1-$SG-TOR'")" '25'
RU="$(traducir $ID 6 false)"
ver "usuarios: 2 nuevos y 1 sin rol equivalente (el dado de baja ni se lee)" "$(echo "$RU" | js "(d['cuenta']['nuevo'], d['cuenta']['error'], sorted(u['rol'] for u in d['usuarios']))")" "(2, 1, ['GM', 'SO'])"
ver "nacen con «cambiar la clave» y con el nombre unido" "$(SQL "SELECT CONCAT(nombre, '|', rol, '|', cambiar_clave) FROM iproy.nucleo_usuario WHERE email = 'jefa@ix$R.example'")" 'Ana Pérez|GM|1'
ver "nadie entra con la clave del otro sistema" "$(curl -s -m 20 -X POST -H 'X-Nucleo: 1' -H 'Content-Type: application/json' -d "{\"usuario\":\"jefa\",\"clave\":\"$SECRETO\"}" "$B/sesion")" '"ok":false'
ver "repetir usuarios no duplica" "$(traducir $ID 6 false | js "(d['cuenta']['nuevo'], d['cuenta']['igual'])")" '(0, 2)'
ver "destino que el nodo no conoce → 422" "$(A POST $M/traducir "{\"id\":\"$ID\",\"paso\":7,\"simular\":true}")" 'no conoce'
ver "paso que no existe → 422" "$(A POST $M/traducir "{\"id\":\"$ID\",\"paso\":99,\"simular\":true}")" 'no existe ese paso'

echo "5) Solo lectura, tomar el control y paquete de vuelta"
T2="$(U GET "pim/Task?identifier=9${R}2")"; TID2="$(echo "$T2" | js "d['entry'][0]['resource']['id']")"; V2="$(echo "$T2" | js "d['entry'][0]['resource']['meta']['versionId']")"
TR() { A POST "pim/Task/$1/\$transicion" "{\"resourceType\":\"Parameters\",\"parameter\":[{\"name\":\"estado\",\"valueCode\":\"$2\"},{\"name\":\"motivo\",\"valueString\":\"prueba\"}]}" "If-Match: W/\"$3\""; }
ver "lo traído es de solo lectura mientras el otro sistema es el dueño" "$(TR "$TID2" en-ejecucion "$V2")" 'solo lectura'
ver "el paquete de vuelta sale vacío: nadie cambió nada acá" "$(A POST $M/vuelta '{"sistema":"sistemaorigen'$R'"}' | js "d['ordenes']")" '0'
ver "simular «tomar el control» cuenta las abiertas sin tocar" "$(A POST $M/control '{"cuales":"abiertas","simular":true}' | js "d['quedan'] >= 1 and d['adoptadas'] == 0")" 'True'
while :; do C="$(A POST $M/control '{"cuales":"abiertas","simular":false}')"; [[ "$(echo "$C" | js "d['quedan']")" == 0 || "$C" != *'"ok":true'* ]] && break; done
ver "tomar el control de las abiertas" "$(echo "$C" | js "d['quedan']")" '0'
ver "la terminada sigue siendo del otro sistema" "$(SQL "SELECT origen FROM iproy_pim.pim_orden WHERE numero = '9${R}1'")" 'legado'
V2="$(U GET "pim/Task/$TID2" | js "d['meta']['versionId']")"
ver "ahora se puede trabajar la orden abierta" "$(TR "$TID2" en-ejecucion "$V2" | js "d['businessStatus']['coding'][0]['code']")" 'en-ejecucion'
ver "una carga posterior ya no la pisa (propia del nodo)" "$(traducir $ID 3 false | js "(d['cuenta']['propio'], d['cuenta']['igual'])")" '(1, 1)'
VU="$(A POST $M/vuelta '{"sistema":"sistemaorigen'$R'"}')"; IDV="$(echo "$VU" | js "d['id']")"; IDS="$IDS $IDV"
ver "el paquete de vuelta trae solo la orden que cambió acá" "$(echo "$VU" | js "(d['ordenes'], d['sin_equivalencia'])")" '(1, 0)'
curl -s -o "$T/vuelta.zip" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' "$B/$M/descargar/$IDV"
ver "con la tabla, las columnas y los valores que el otro sistema dijo aceptar" "$(unzip -p "$T/vuelta.zip" datos/ot/pedidos.sql.gz | zcat | grep '^INSERT')" "INSERT INTO \`pedidos\` (\`nro\`,\`situacion\`,\`inicio\`,\`cierre\`,\`urgencia\`) VALUES (9${R}2,'En curso',"
ver "y es un paquete del mismo formato" "$(unzip -p "$T/vuelta.zip" manifest.json | js "(d['formato'], d['motivo'], d['bases']['ot']['tablas']['pedidos']['clave_primaria'])")" "('pim-intercambio/1', 'vuelta', ['nro'])"
ver "sistema que no dijo qué acepta → 422" "$(A POST $M/vuelta '{"sistema":"desconocido"}')" 'no dijo qué acepta'

echo "6) Exportar el nodo"
IDE="$(A POST $M/exportar '{"etiqueta":"prueba '$R'"}' | js "d['id']")"; IDS="$IDS $IDE"
while :; do X="$(A POST $M/paso "{\"id\":\"$IDE\"}")"; [[ "$X" == *'"fase":"listo"'* || "$X" != *'"ok":true'* ]] && break; done
ver "la exportación termina por pasos" "$(echo "$X" | js "(d['fase'], d['tablas'] == d['tablas_listas'], d['filas'] > 100)")" "('listo', True, True)"
ver "un gestor no descarga" "$(U GET $M/descargar/$IDE)" '"ok":false'
curl -s -o "$T/nodo.zip" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' "$B/$M/descargar/$IDE"
ver "el .zip descargado está entero" "$(unzip -tq "$T/nodo.zip" 2>&1 | tail -1)" 'No errors'
MN="$(unzip -p "$T/nodo.zip" manifest.json)"
ver "trae las dos bases, con el origen y el nodo" "$(echo "$MN" | js "(sorted(d['bases']), d['origen']['sistema'] != '', d['origen']['nodo'] != '')")" "(['nodo', 'pim'], True, True)"
ver "la clave de los usuarios no viaja" "$(echo "$MN" | js "[c['nombre'] for c in d['bases']['nodo']['tablas']['nucleo_usuario']['columnas'] if not c['en_sql']]")" "['clave_hash']"
ver "las colas y las tablas con secretos quedan afuera" "$(echo "$MN" | js "set(['nucleo_recuperacion', 'nucleo_salida', 'nucleo_malla_hub']) <= set(o['tabla'] for o in d['bases']['nodo']['omitidas'])")" 'True'
no "ningún hash de clave en el paquete" "$(for f in $(unzip -Z1 "$T/nodo.zip" | grep 'sql.gz$'); do unzip -p "$T/nodo.zip" "$f" | zcat; done | grep -c 'argon2')" '1'
ver "las filas de una tabla coinciden con la base" "$(echo "$MN" | js "d['bases']['nodo']['tablas']['stock_insumo']['filas']")" "$(SQL 'SELECT COUNT(*) FROM iproy.stock_insumo')"
ver "el SHA-256 del manifiesto coincide con el archivo" "$(echo "$MN" | js "d['bases']['pim']['tablas']['pim_orden']['sha256']")" "$(unzip -p "$T/nodo.zip" datos/pim/pim_orden.sql.gz | sha256sum | cut -d' ' -f1)"
ver "la planilla de la base abre y tiene Índice y Estructura" "$(unzip -p "$T/nodo.zip" xlsx/pim.xlsx > "$T/pim.xlsx"; python3 -c "
import zipfile,re; z=zipfile.ZipFile('$T/pim.xlsx'); print(re.findall(r'<sheet name=\"([^\"]+)\"', z.read('xl/workbook.xml').decode())[:2])")" "['Índice', 'Estructura']"
ver "quitar un paquete" "$(A POST $M/quitar "{\"id\":\"$IDE\"}" | js "d['quitado']")" "$IDE"
ver "ya no se puede descargar" "$(A GET $M/descargar/$IDE)" '"ok":false'

echo; echo "intercambio: $OK bien, $MAL mal"; [[ $MAL -eq 0 ]]
