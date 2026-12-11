#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
# Prueba del árbol editable y la criticidad por rama de Preventivos (iProy 1.8.1 parte 21, preventivos 2.4.0) sobre UN nodo iniciado con pim y preventivos
# que tenga al menos una tarea preventiva cargada (de ahí toma un equipo real).
#   bash pruebas/arbol.sh <carpeta-nodo>
# Crea dos usuarios ficticios (prefijo ar), ramas «ZT-<n>…» y dos tareas de prueba. Al terminar desactiva los usuarios, quita las ramas vacías y los IRU
# de prueba. Lo que NO se puede borrar y queda: las dos tareas de prueba, dadas de baja (no generan órdenes ni se ven en el mapa).
set -u
D="$(cd "$1" && pwd)"; env="$(ls "$D"/data/*.env | grep -v secrets | head -1)"; P="$(basename "$env" .env | tr a-z A-Z)"
set -a; . "$env"; . "$D/data/secrets.env"; set +a; eval "PORT=\$${P}_PUERTO TOK=\$${P}_TICK_TOKEN"
B="http://127.0.0.1:$PORT/api"; T=$(mktemp -d)
A() { curl -s -m 90 -X "$1" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "$B/$2"; }
U() { curl -s -m 90 -b "$T/$1" -c "$T/$1" -X "$2" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${4:+-d "$4"} "$B/$3"; }
UC() { curl -s -o /dev/null -w '%{http_code}' -m 90 -b "$T/$1" -c "$T/$1" -X "$2" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${4:+-d "$4"} "$B/$3"; }
OK=0; MAL=0; ver() { if [[ "$2" == *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:400}"; MAL=$((MAL+1)); fi; }
js() { python3 -c "import sys,json; d=json.load(sys.stdin); print($1)" 2>/dev/null; }
S=$RANDOM; CL="Ar-$(head -c 30 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 16)"; Z="ZT-$S"; Z2="ZU-$S"; Z3="ZV-$S"; T1=""; T2=""
AR="m/preventivos/pmp/arbol"; IR="m/preventivos/pmp/iru"; MAPA="m/preventivos/pmp/mapa?anio=$(date +%Y)"
limpiar() {
  for t in $T1 $T2; do A PUT "m/preventivos/pmp/tareas/$t" '{"activa":false}' >/dev/null; done
  for r in "[\"$Z\"]" "[\"$Z2\"]" "[\"$Z3\"]"; do A PUT "$IR" "{\"ruta\":$r,\"borrar\":true}" >/dev/null; done
  for r in "[\"$Z3\",\"Otra\"]" "[\"$Z\"]" "[\"$Z2\"]"; do A POST "$AR" "{\"accion\":\"quitar\",\"ruta\":$r}" >/dev/null; done
  for x in gm ci; do A PUT "usuarios/ar$x$S" '{"activo":0}' >/dev/null; done
  rm -rf "$T"; }
trap limpiar EXIT
alta() { A POST nucleo/usuario "{\"usuario\":\"ar$1$S\",\"nombre\":\"Prueba ar $1\",\"rol\":\"$2\",\"clave\":\"$CL\"}" >/dev/null; U "$1" POST sesion "{\"usuario\":\"ar$1$S\",\"clave\":\"$CL\"}" >/dev/null; }
alta gm GM; alta ci CI
nodos() { U gm GET "$MAPA" | js "[n for n in d['nodos'] if n[0][:2] in ('ZT','ZU','ZV') and n[0].endswith('-$S')]"; }
iru() { U gm GET "$MAPA" | js "[(x['ruta'], x['total'], x['banda_base'], x['banda'], x['prioridad']) for x in d['iru'] if x['ruta'][0].endswith('-$S')]"; }
tareas() { U gm GET "$MAPA" | js "sorted((t['sistema'], t['ubicacion']) for t in d['tareas'] if t['id'] in ($T1, $T2))"; }

echo "1) Ramas vacías: agregar sistema y ubicación"
R=$(U gm GET "$MAPA"); ACT=$(printf '%s' "$R" | js "d['tareas'][0]['activo_id']")
ver "el mapa trae los IRU y las ramas vacías" "$(printf '%s' "$R" | js "isinstance(d['iru'], list) and isinstance(d['nodos'], list)")" 'True'
[[ -z "$ACT" ]] && { echo "  ✘ el nodo no tiene ninguna tarea preventiva: no hay equipo para probar"; exit 1; }
ver "agrega un sistema" "$(U gm POST "$AR" "{\"accion\":\"agregar\",\"ruta\":[],\"nombre\":\"  $Z \"}" | js "(d['accion'], d['ruta'])")" "('agrego', ['$Z'])"
ver "queda como rama vacía" "$(nodos)" "[['$Z']]"
ver "repetido en el nivel (aunque cambien las mayúsculas) → 409" "$(UC gm POST "$AR" "{\"accion\":\"agregar\",\"ruta\":[],\"nombre\":\"zt-$S\"}")" '409'
ver "«Sin sistema» no se puede usar de nombre → 422" "$(UC gm POST "$AR" '{"accion":"agregar","ruta":[],"nombre":"sin sistema"}')" '422'
ver "nombre vacío → 422" "$(UC gm POST "$AR" '{"accion":"agregar","ruta":[],"nombre":"  "}')" '422'
ver "igual que la rama que la contiene → 422" "$(UC gm POST "$AR" "{\"accion\":\"agregar\",\"ruta\":[\"$Z\"],\"nombre\":\"$Z\"}")" '422'
ver "agrega una ubicación adentro" "$(U gm POST "$AR" "{\"accion\":\"agregar\",\"ruta\":[\"$Z\"],\"nombre\":\"Ala\"}" | js "d['ruta']")" "['$Z', 'Ala']"
ver "la de arriba ya no figura como vacía (vive por la de adentro)" "$(nodos)" "[['$Z', 'Ala']]"
ver "adentro de una ubicación no se agrega a mano (el equipo llega con su preventivo) → 422" "$(UC gm POST "$AR" "{\"accion\":\"agregar\",\"ruta\":[\"$Z\",\"Ala\"],\"nombre\":\"x\"}")" '422'
ver "adentro de una rama que no existe → 404" "$(UC gm POST "$AR" '{"accion":"agregar","ruta":["no existe 9z"],"nombre":"x"}')" '404'
ver "acción desconocida → 422" "$(UC gm POST "$AR" '{"accion":"pintar","ruta":[]}')" '422'

echo "2) Renombrar"
T1=$(U gm POST m/preventivos/pmp/tareas "{\"activo\":\"$ACT\",\"sistema\":\"$Z\",\"ubicacion\":\"Ala\",\"preventivo\":\"Prueba árbol 1 $S\",\"frecuencia\":\"M\"}" | js "d['tarea']['id']")
R=$(U gm POST m/preventivos/pmp/tareas "{\"activo\":\"$ACT\",\"sistema\":\"$Z\",\"ubicacion\":\"Ala\",\"preventivo\":\"Prueba árbol 2 $S\",\"frecuencia\":\"T\"}")
T2=$(printf '%s' "$R" | js "d['tarea']['id']"); EQ=$(printf '%s' "$R" | js "d['tarea']['activo_nombre'] or d['tarea']['activo_codigo']")
EQJ=$(printf '%s' "$EQ" | python3 -c "import sys,json; print(json.dumps(sys.stdin.read()))")
ver "dos tareas de prueba en la rama" "$(tareas)" "[('$Z', 'Ala'), ('$Z', 'Ala')]"
ver "renombra la ubicación y cambia sus tareas" "$(U gm POST "$AR" "{\"accion\":\"renombrar\",\"ruta\":[\"$Z\",\"Ala\"],\"nombre\":\"Ala Norte\"}" | js "(d['accion'], d['tareas'])") $(tareas)" "('renombro', 2) [('$Z', 'Ala Norte'), ('$Z', 'Ala Norte')]"
ver "con tareas, la rama deja de estar entre las vacías" "$(nodos)" '[]'
A PUT "$IR" "{\"ruta\":[\"$Z\"],\"f\":8,\"nfpa\":1,\"m\":4,\"a\":1}" >/dev/null
ver "renombra el sistema; el IRU lo sigue" "$(U gm POST "$AR" "{\"accion\":\"renombrar\",\"ruta\":[\"$Z\"],\"nombre\":\"$Z2\"}" | js "d['tareas']") $(tareas) $(iru)" "2 [('$Z2', 'Ala Norte'), ('$Z2', 'Ala Norte')] [(['$Z2'], 18, 'A', 'A', 'inmediata')]"
ver "el mismo nombre → 422" "$(UC gm POST "$AR" "{\"accion\":\"renombrar\",\"ruta\":[\"$Z2\"],\"nombre\":\"$Z2\"}")" '422'
ver "el equipo no se renombra acá (es del Inventario) → 422" "$(UC gm POST "$AR" "{\"accion\":\"renombrar\",\"ruta\":[\"$Z2\",\"Ala Norte\",$EQJ],\"nombre\":\"otro\"}")" '422'
ver "rama que no existe → 404" "$(UC gm POST "$AR" "{\"accion\":\"renombrar\",\"ruta\":[\"$Z\"],\"nombre\":\"x\"}")" '404'

echo "3) Criticidad: IRU = F + R + M + A"
ver "F 8 + R 5 (NFPA 1) + M 4 + A 1 = 18 → banda A" "$(iru)" "[(['$Z2'], 18, 'A', 'A', 'inmediata')]"
ver "con N+1 baja a B" "$(U gm PUT "$IR" "{\"ruta\":[\"$Z2\"],\"f\":8,\"nfpa\":1,\"m\":4,\"a\":1,\"red\":\"n+1\"}" | js "[(x['banda_base'], x['banda'], x['red'], x['prioridad']) for x in d['iru'] if x['ruta'] == ['$Z2']]")" "[('A', 'B', 'N+1', 'lo antes posible')]"
ver "IRU propio en la ubicación: F 3 + R 1 (NFPA 4) + M 2 + A −2 = 4 → D, y 2N no baja de D" "$(U gm PUT "$IR" "{\"ruta\":[\"$Z2\",\"Ala Norte\"],\"f\":3,\"nfpa\":4,\"m\":2,\"a\":-2,\"red\":\"2N\"}" | js "[(x['total'], x['banda_base'], x['banda']) for x in d['iru'] if x['ruta'] == ['$Z2', 'Ala Norte']]")" "[(4, 'D', 'D')]"
ver "bordes de banda: 14 es B y 13 es C" "$(U gm PUT "$IR" "{\"ruta\":[\"$Z2\",\"Ala Norte\"],\"f\":7,\"nfpa\":3,\"m\":5,\"a\":0}" | js "[x['banda'] for x in d['iru'] if x['ruta'] == ['$Z2', 'Ala Norte']]") $(U gm PUT "$IR" "{\"ruta\":[\"$Z2\",\"Ala Norte\"],\"f\":6,\"nfpa\":3,\"m\":5,\"a\":0}" | js "[x['banda'] for x in d['iru'] if x['ruta'] == ['$Z2', 'Ala Norte']]")" "['B'] ['C']"
ver "F fuera de 1–10 → 422" "$(UC gm PUT "$IR" "{\"ruta\":[\"$Z2\"],\"f\":11,\"nfpa\":1,\"m\":4,\"a\":1}")" '422'
ver "NFPA fuera de 1–4 → 422" "$(UC gm PUT "$IR" "{\"ruta\":[\"$Z2\"],\"f\":5,\"nfpa\":5,\"m\":4,\"a\":1}")" '422'
ver "A fuera de −2…+2 → 422" "$(UC gm PUT "$IR" "{\"ruta\":[\"$Z2\"],\"f\":5,\"nfpa\":2,\"m\":4,\"a\":3}")" '422'
ver "redundancia desconocida → 422" "$(UC gm PUT "$IR" "{\"ruta\":[\"$Z2\"],\"f\":5,\"nfpa\":2,\"m\":4,\"a\":0,\"red\":\"3N\"}")" '422'
ver "rama que no existe → 404" "$(UC gm PUT "$IR" '{"ruta":["no existe 9z"],"f":5,"nfpa":2,"m":4,"a":0}')" '404'
ver "quita el IRU de la ubicación (vuelve a heredar)" "$(U gm PUT "$IR" "{\"ruta\":[\"$Z2\",\"Ala Norte\"],\"borrar\":true}" | js "[x['ruta'] for x in d['iru'] if x['ruta'][0] == '$Z2']")" "[['$Z2']]"
ver "quitar uno que no tiene → 404" "$(UC gm PUT "$IR" "{\"ruta\":[\"$Z2\",\"Ala Norte\"],\"borrar\":true}")" '404'

echo "4) Mover"
U gm POST "$AR" "{\"accion\":\"agregar\",\"ruta\":[],\"nombre\":\"$Z3\"}" >/dev/null
ver "un sistema no se mueve → 422" "$(UC gm POST "$AR" "{\"accion\":\"mover\",\"ruta\":[\"$Z2\"],\"destino\":[\"$Z3\"]}")" '422'
ver "a donde ya está → 422" "$(UC gm POST "$AR" "{\"accion\":\"mover\",\"ruta\":[\"$Z2\",\"Ala Norte\"],\"destino\":[\"$Z2\"]}")" '422'
ver "una ubicación no va adentro de otra ubicación → 422" "$(UC gm POST "$AR" "{\"accion\":\"mover\",\"ruta\":[\"$Z2\",\"Ala Norte\"],\"destino\":[\"$Z2\",\"Ala Norte\"]}")" '422'
ver "destino que no existe → 404" "$(UC gm POST "$AR" "{\"accion\":\"mover\",\"ruta\":[\"$Z2\",\"Ala Norte\"],\"destino\":[\"no existe 9z\"]}")" '404'
A PUT "$IR" "{\"ruta\":[\"$Z2\",\"Ala Norte\"],\"f\":9,\"nfpa\":1,\"m\":5,\"a\":2}" >/dev/null
ver "mueve la ubicación con todo lo de adentro" "$(U gm POST "$AR" "{\"accion\":\"mover\",\"ruta\":[\"$Z2\",\"Ala Norte\"],\"destino\":[\"$Z3\"]}" | js "(d['accion'], d['tareas'])") $(tareas)" "('movio', 2) [('$Z3', 'Ala Norte'), ('$Z3', 'Ala Norte')]"
ver "el IRU de la ubicación viajó con ella y el del sistema de origen se quedó" "$(iru)" "[(['$Z2'], 18, 'A', 'B', 'lo antes posible'), (['$Z3', 'Ala Norte'], 21, 'A', 'A', 'inmediata')]"
ver "el sistema de origen queda vacío (no desaparece) y el de destino deja de estarlo" "$(nodos)" "[['$Z2']]"
U gm POST "$AR" "{\"accion\":\"agregar\",\"ruta\":[\"$Z2\"],\"nombre\":\"Ala Norte\"}" >/dev/null
ver "si el destino ya tiene una ubicación con ese nombre → 409" "$(UC gm POST "$AR" "{\"accion\":\"mover\",\"ruta\":[\"$Z3\",\"Ala Norte\"],\"destino\":[\"$Z2\"]}")" '409'
U gm POST "$AR" "{\"accion\":\"quitar\",\"ruta\":[\"$Z2\",\"Ala Norte\"]}" >/dev/null
U gm POST "$AR" "{\"accion\":\"agregar\",\"ruta\":[\"$Z3\"],\"nombre\":\"Otra\"}" >/dev/null
ver "mueve el equipo a otra ubicación" "$(U gm POST "$AR" "{\"accion\":\"mover\",\"ruta\":[\"$Z3\",\"Ala Norte\",$EQJ],\"destino\":[\"$Z3\",\"Otra\"]}" | js "d['tareas']") $(tareas)" "2 [('$Z3', 'Otra'), ('$Z3', 'Otra')]"
ver "la ubicación que dejó queda vacía y la que lo recibió ya no" "$(nodos)" "[['$Z2'], ['$Z3', 'Ala Norte']]"
ver "un equipo no va directo adentro de un sistema → 422" "$(UC gm POST "$AR" "{\"accion\":\"mover\",\"ruta\":[\"$Z3\",\"Otra\",$EQJ],\"destino\":[\"$Z2\"]}")" '422'

echo "5) Quitar"
ver "con preventivos no se quita → 409" "$(UC gm POST "$AR" "{\"accion\":\"quitar\",\"ruta\":[\"$Z3\"]}") $(UC gm POST "$AR" "{\"accion\":\"quitar\",\"ruta\":[\"$Z3\",\"Otra\"]}")" '409 409'
ver "quita la ubicación vacía, con su IRU" "$(U gm POST "$AR" "{\"accion\":\"quitar\",\"ruta\":[\"$Z3\",\"Ala Norte\"]}" | js "d['accion']") $(nodos) $(iru)" "quito [['$Z2']] [(['$Z2'], 18, 'A', 'B', 'lo antes posible')]"
ver "quita el sistema vacío, con su IRU" "$(U gm POST "$AR" "{\"accion\":\"quitar\",\"ruta\":[\"$Z2\"]}" | js "d['accion']") $(nodos) $(iru)" "quito [] []"
ver "quitar una que ya no está → 404" "$(UC gm POST "$AR" "{\"accion\":\"quitar\",\"ruta\":[\"$Z2\"]}")" '404'
for t in $T1 $T2; do U gm PUT "m/preventivos/pmp/tareas/$t" '{"activa":false}' >/dev/null; done
ver "con las tareas dadas de baja la rama sigue sin poder quitarse (no se pierden de vista) → 409" "$(UC gm POST "$AR" "{\"accion\":\"quitar\",\"ruta\":[\"$Z3\"]}")" '409'

echo "6) Cambios del árbol y permisos"
H=$(U gm GET "$AR/historial")
ver "el historial trae agregó, renombró, movió, quitó y los IRU" "$(printf '%s' "$H" | js "sorted(set(x['accion'] for x in d['cambios'] if x['ruta'][0].endswith('-$S')))")" "['agrego', 'iru', 'iru_quitado', 'movio', 'quito', 'renombro']"
ver "con quién y cuándo" "$(printf '%s' "$H" | js "[(x['por'], len(x['ts'])) for x in d['cambios'] if x['ruta'][0].endswith('-$S')][0]")" "('argm$S', 16)"
ver "quien solo consulta ve el mapa (200) pero no cambia el árbol, ni el IRU, ni ve el historial (403)" "$(UC ci GET "$MAPA") $(UC ci POST "$AR" '{"accion":"agregar","ruta":[],"nombre":"x"}') $(UC ci PUT "$IR" "{\"ruta\":[\"$Z3\"],\"f\":5,\"nfpa\":2,\"m\":3,\"a\":0}") $(UC ci GET "$AR/historial")" '200 403 403 403'

echo; echo "Resultado: $OK bien, $MAL mal"; [[ $MAL -eq 0 ]]
