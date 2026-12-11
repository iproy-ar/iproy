#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
# 1.8.1 · Consultar datos de otros nodos: lista de equipos y lugares del otro nodo (pedidos_red 1.1.0), Device/$catalogo, Task/$resumen,
# Dash-gráficas y el rol «auditor central» (AC), el único que ve datos de otros nodos.
#   bash pruebas/red_datos.sh <carpeta-nodo-A> <carpeta-nodo-B>
# A y B tienen que estar vinculados (activo; correr antes pruebas/colmena.sh). Deja el rol que B le daba a A como estaba.
set -u
A_DIR="$1"; B_DIR="$2"
cargar() { local d="$1" env; env="$(ls "$d"/data/*.env | grep -v secrets | head -1)"; local P; P="$(basename "$env" .env | tr a-z A-Z)"
  set -a; . "$env"; . "$d/data/secrets.env"; set +a; eval "echo \"$P \$${P}_PUERTO \$${P}_TICK_TOKEN\""; }
read -r PA PORT_A TOK_A <<< "$(cargar "$A_DIR")"; read -r PB PORT_B TOK_B <<< "$(cargar "$B_DIR")"
A() { curl -s -m 120 -X "$1" -H "X-$PA-Tick: $TOK_A" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "http://127.0.0.1:$PORT_A/api/$2"; }
B() { curl -s -m 120 -X "$1" -H "X-$PB-Tick: $TOK_B" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "http://127.0.0.1:$PORT_B/api/$2"; }
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
# sesión de una persona de A: C <usuario> <método> <ruta> [cuerpo]
C() { local u="$1"; shift; curl -s -m 120 -b "$T/$u" -c "$T/$u" -X "$1" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "http://127.0.0.1:$PORT_A/api/$2"; }
OK=0; MAL=0; ver() { if [[ "$2" == *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:400}"; MAL=$((MAL+1)); fi; }
js() { python3 -c "import sys,json; d=json.load(sys.stdin); print($1)" 2>/dev/null; }
campo() { grep -o "\"$1\":\"[^\"]*\"" | head -1 | cut -d'"' -f4; }
SIS() { python3 -c "import json;print(json.load(open('$(dirname "$0")/../nodo/conf/pim-guia/CodeSystem-pim-sistema.json'))['concept'][0]['code'])"; }
S=$RANDOM; NS=https://iproy.com.ar/fhir; R=m/pedidos_red; D=m/dash_graficas
IA=$(A GET colmena/identidad | campo node_id); IB=$(B GET colmena/identidad | campo node_id)
echo "Nodo A: $IA (:$PORT_A) · Nodo B: $IB (:$PORT_B)"
ROL0=$(B GET colmena/vinculos | js "[v['rol_pim'] for v in d['vinculos'] if v['par']=='$IA'][0]")
[[ -n "$ROL0" ]] || { echo "  ✘ A y B no están vinculados: corré antes pruebas/colmena.sh"; exit 1; }
B POST colmena/vinculos/$IA/rol '{"rol":"SO"}' >/dev/null

echo "1) En B: un lugar con un equipo médico y una instalación"
LOC=$(B POST pim/Location "{\"resourceType\":\"Location\",\"identifier\":[{\"system\":\"$NS/sid/local\",\"value\":\"LOC-AUT-$S\"}],\"name\":\"Sala de Autoclaves $S\",\"status\":\"active\"}" | js "d['id']")
ver "Location creada en B" "$LOC" ""
B POST pim/Device "{\"resourceType\":\"Device\",\"meta\":{\"profile\":[\"$NS/StructureDefinition/pim-pma\"]},\"identifier\":[{\"system\":\"$NS/sid/activo\",\"value\":\"PMA-AUT-$S\"}],\"deviceName\":[{\"name\":\"Autoclave Tuttnauer $S\",\"type\":\"user-friendly-name\"}],\"status\":\"active\",\"location\":{\"reference\":\"Location/$LOC\"}}" >/dev/null
B POST pim/Device "{\"resourceType\":\"Device\",\"meta\":{\"profile\":[\"$NS/StructureDefinition/pim-sistema\"]},\"type\":{\"coding\":[{\"system\":\"$NS/CodeSystem/pim-sistema\",\"code\":\"$(SIS)\"}]},\"identifier\":[{\"system\":\"$NS/sid/activo\",\"value\":\"INS-TS-$S\"}],\"deviceName\":[{\"name\":\"Tablero seccional TS-$S\",\"type\":\"user-friendly-name\"}],\"status\":\"active\",\"location\":{\"reference\":\"Location/$LOC\"}}" >/dev/null
ver "Device/\$catalogo en B: lugares y equipos con su clase" "$(B GET "pim/Device/\$catalogo?_count=1000" | js "sorted(set(p2['valueCode'] for p in d['parameter'] if p['name']=='item' for p2 in p['part'] if p2['name']=='tipo'))")" "'lugar'"
ver "Task/\$resumen en B: meses, abiertas por estado e inventario" "$(B GET "pim/Task/\$resumen?meses=6" | js "(len([p for p in d['parameter'] if p['name']=='mes']), any(p['name']=='inventario' for p in d['parameter']))")" "(7, True)"
ver "Task/\$resumen sin parcial: solo meses cerrados" "$(B GET "pim/Task/\$resumen?meses=6&parcial=false" | js "len([p for p in d['parameter'] if p['name']=='mes'])")" "6"

echo "2) Personas en A"
CL="Pr-$(head -c 12 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 12)"
for u in "so:SO" "gm:GM" "ci:CI" "ac:AC" "ad:AD"; do A POST nucleo/usuario "{\"usuario\":\"${u%%:*}$S\",\"nombre\":\"Prueba ${u##*:}\",\"rol\":\"${u##*:}\",\"clave\":\"$CL\"}" >/dev/null
  C ${u%%:*} POST sesion "{\"usuario\":\"${u%%:*}$S\",\"clave\":\"$CL\"}" >/dev/null; done
ver "existe el rol AC (auditor central)" "$(A GET usuarios | js "d['roles'].get('AC','')")" "Auditor central"

echo "3) Pedir a otro nodo: la lista de B en A"
CAT=$(C so POST $R/catalogo/actualizar "{\"par\":\"$IB\"}")
ver "trae la lista de B (Device/\$catalogo)" "$(printf '%s' "$CAT" | js "(d['catalogo']['estado'], d['catalogo']['elementos'] >= 3)")" "('listo', True)"
ver "«autoclave» encuentra la sala, el equipo y lo que está en la sala (en cualquier parte del nombre o del lugar)" "$(C so GET "$R/catalogo?par=$IB&q=autoclave+$S" | js "sorted(x['clase'] for x in d['resultados'])")" "['equipo médico', 'instalación', 'lugar']"
ver "sin acentos ni mayúsculas: «AUTOCLAVÉ»" "$(C so GET "$R/catalogo?par=$IB&q=AUTOCLAV%C3%89+$S" | js "d['coincidencias']")" "3"
ver "por código" "$(C so GET "$R/catalogo?par=$IB&q=INS-TS-$S" | js "[x['clase'] for x in d['resultados']]")" "['instalación']"
ver "el texto con el trabajo («sala de autoclaves: limpieza profunda») igual encuentra la sala" "$(C so GET "$R/catalogo?par=$IB&q=sala+de+autoclaves+$S%3A+limpieza+profunda" | js "(d['parcial'], d['resultados'][0]['nombre'])")" "(True, 'Sala de Autoclaves $S')"
ver "filtro por lugar: lo que hay en la sala" "$(C so GET "$R/catalogo?par=$IB&lugar=Location/$LOC" | js "d['coincidencias']")" "3"
ver "filtro por clase: instalaciones" "$(C so GET "$R/catalogo?par=$IB&q=$S&tipo=sistema" | js "[x['codigo'] for x in d['resultados']]")" "['INS-TS-$S']"
ver "lugares de B con cuántos equipos tienen" "$(C so GET "$R/lugares?par=$IB" | js "[x['equipos'] for x in d['lugares'] if x['ref']=='Location/$LOC']")" "[2]"
ver "búsqueda en vivo por una parte del nombre («clave»)" "$(C so GET "$R/buscar?par=$IB&q=clave+$S" | js "sorted(x['tipo'] for x in d['resultados'])")" "['equipo', 'lugar']"
REF=$(C so GET "$R/catalogo?par=$IB&q=PMA-AUT-$S" | js "d['resultados'][0]['ref']")
P1=$(C so POST $R/pedidos "{\"par\":\"$IB\",\"activo\":\"$REF\",\"activo_nombre\":\"Autoclave Tuttnauer $S\",\"detalle\":\"Limpieza profunda de la cámara ($S)\",\"prioridad\":\"urgent\"}")
ver "pedido con el equipo elegido de la lista" "$(printf '%s' "$P1" | js "d['pedido']['estado']")" "solicitada"
ver "últimas órdenes del equipo en B" "$(C so GET "$R/historial?par=$IB&ref=$REF" | js "len(d['ordenes'])")" "1"
ver "el usuario de consulta (CI) no trae listas" "$(C ci POST $R/catalogo/actualizar "{\"par\":\"$IB\"}")" "no tiene la capacidad"

echo "4) Dash-gráficas en A"
B POST colmena/vinculos/$IA/rol '{"rol":"CI"}' >/dev/null
ver "GM: catálogo sin otros nodos" "$(C gm GET $D/catalogo | js "(d['auditor'], len(d['nodos']), len(d['indicadores']))")" "(False, 0, 12)"
ver "GM: «Mi tablero» con los 4 gráficos sugeridos" "$(C gm GET $D/tableros | js "(d['tableros'][0]['nombre'], len(d['tableros'][0]['items']))")" "('Mi tablero', 4)"
ver "GM: serie de este nodo (trabajos realizados, 12 meses + el mes en curso)" "$(C gm GET "$D/serie?ind=ord_realizadas&meses=12&origen=local" | js "(len(d['serie']['x']), d['serie']['x'][-1][-1])")" "(13, '*')"
ver "GM: no puede pedir datos de otro nodo" "$(C gm GET "$D/serie?ind=ord_realizadas&origen=$IB")" "Solo el auditor central"
ver "AD: tampoco (la capacidad es exclusiva del auditor central)" "$(C ad GET "$D/serie?ind=ord_realizadas&origen=$IB")" "Solo el auditor central"
ver "AD: no ve la «Red de nodos»" "$(C ad GET $D/red)" "no tiene la capacidad"
ver "AC: catálogo con el nodo B" "$(C ac GET $D/catalogo | js "(d['auditor'], [n['id'] for n in d['nodos']])")" "(True, ['$IB'])"
ver "AC: abiertas por estado en B (por la colmena)" "$(C ac GET "$D/serie?ind=ord_estado&origen=$IB" | js "(d['serie']['origenes'][0]['error'], sum(d['serie']['series'][0]['v']) >= 1)")" "(None, True)"
ver "AC: comparar A y B en el mismo gráfico (una serie por nodo)" "$(C ac GET "$D/serie?ind=ord_ingresadas&meses=6&origen=local,$IB" | js "[s['nodo'] for s in d['serie']['series']]")" "['local', '$IB']"
ver "AC: Red de nodos con los indicadores de A y B" "$(C ac GET $D/red | js "[(n['id'], n['kpi'] is not None) for n in d['nodos']]")" "('$IB', True)"
TB=$(C ac GET $D/tableros | js "d['tableros'][0]['id']")
ver "AC: guarda un gráfico de B en su tablero" "$(C ac PUT $D/tableros/$TB "{\"items\":[{\"ind\":\"ord_backlog\",\"meses\":6,\"tipo\":\"area\",\"origen\":[\"$IB\"],\"inicio\":true}]}" | js "d['tablero']['items'][0]['origen']")" "['$IB']"
ver "GM: no puede guardar un gráfico de otro nodo" "$(C gm PUT $D/tableros/$(C gm GET $D/tableros | js "d['tableros'][0]['id']") "{\"items\":[{\"ind\":\"ord_backlog\",\"origen\":[\"$IB\"]}]}")" "Solo el auditor central"
TG=$(C gm GET $D/tableros | js "d['tableros'][0]['id']")
ver "GM comparte su tablero con Consulta" "$(C gm PUT $D/tableros/$TG '{"roles":["CI"]}' | js "d['tablero']['roles']")" "['CI']"
ver "CI lo ve en solo lectura" "$(C ci GET $D/tableros | js "[(t['propio'], len(t['items'])) for t in d['tableros'] if t['id']==$TG]")" "[(False, 4)]"
ver "CI no lo puede cambiar" "$(C ci PUT $D/tableros/$TG '{"nombre":"x"}')" "copialo"
ver "CI no puede compartir" "$(C ci PUT $D/tableros/$(C ci GET $D/tableros | js "[t['id'] for t in d['tableros'] if t['propio']][0]") '{"roles":["GM"]}')" "Compartir tableros"
ver "inicio del AC: el gráfico marcado" "$(C ac GET $D/inicio | js "len(d['items'])")" "1"
ver "diario de A registra las consultas del auditor a B" "$(A GET "proc/diario?n=200" | js "sorted(set(x['tipo'] for x in d['diario'] if x['tipo'].startswith(('dash_graficas','pedidos_red'))))")" "dash_graficas.consulta_red"
ver "AD con el permiso dado a propósito sí ve a B" "$(A PUT usuarios/ad$S '{"cap_extra":["dash_graficas.red"]}' >/dev/null; C ad GET "$D/serie?ind=inv_clase&origen=$IB" | js "d['serie']['origenes'][0]['origen']")" "$IB"

B POST colmena/vinculos/$IA/rol "{\"rol\":\"$ROL0\"}" >/dev/null
echo; echo "red_datos: $OK bien, $MAL mal"; [[ $MAL -eq 0 ]]
