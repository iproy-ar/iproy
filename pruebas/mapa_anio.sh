#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
# Prueba del Mapa del año de Preventivos (preventivos 2.3.0) sobre UN nodo iniciado: GET m/preventivos/pmp/mapa devuelve cada tarea activa con el
# estado de cada semana programada (h hecha, n no se hizo, x no aplica, a atrasada, p programada), que es lo que pintan las solapas Mapa del año,
# Calendario, Indicadores, Lista y Realizados. También la Rutina diaria (un día tildado de una semanal la deja hecha con esa fecha).
#   bash pruebas/mapa_anio.sh <carpeta-nodo>
# Usa el año en curso (el estado depende de la semana de hoy) y deja las tareas de prueba desactivadas al terminar.
set -u
D="$(cd "$1" && pwd)"; env="$(ls "$D"/data/*.env | grep -v secrets | head -1)"; P="$(basename "$env" .env | tr a-z A-Z)"
set -a; . "$env"; . "$D/data/secrets.env"; set +a; eval "PORT=\$${P}_PUERTO TOK=\$${P}_TICK_TOKEN"
B="http://127.0.0.1:$PORT/api"
A() { curl -s -m 120 -X "$1" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "$B/$2"; }
OK=0; MAL=0; ver() { if [[ "$2" == *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:400}"; MAL=$((MAL+1)); fi; }
js() { python3 -c "import sys,json; d=json.load(sys.stdin); print($1)" 2>/dev/null; }
S=$RANDOM; NS=https://iproy.com.ar/fhir; M=m/preventivos/pmp

echo "1) Forma de la respuesta"
R0=$(A GET "$M/mapa"); Y=$(printf '%s' "$R0" | js "d['anio']"); W=$(printf '%s' "$R0" | js "d['actual']"); N=$(printf '%s' "$R0" | js "d['semanas']")
ver "sin año responde con el año en curso y su semana" "$(printf '%s' "$R0" | js "(d['anio'] == $(date +%Y), 1 <= d['actual'] <= d['semanas'], d['semanas'] in (53, 54), len(d['meses']) == d['semanas'], d['hoy'])")" "(True, True, True, True, '$(date +%F)')"
ver "trae el rango de la semana actual" "$(printf '%s' "$R0" | js "d['semana_desde'] <= d['hoy'] <= d['semana_hasta']")" "True"
ver "otro año no tiene semana actual" "$(A GET "$M/mapa?anio=$((Y+3))" | js "(d['anio'], d['actual'])")" "($((Y+3)), None)"
ver "año fuera de rango → 422" "$(curl -s -o /dev/null -w '%{http_code}' -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' "$B/$M/mapa?anio=1800")" "422"
ver "sin sesión → 401" "$(curl -s -o /dev/null -w '%{http_code}' -H 'X-Nucleo: 1' "$B/$M/mapa")" "401"

echo "2) Estados por semana"
A POST pim/Device "{\"resourceType\":\"Device\",\"identifier\":[{\"system\":\"$NS/sid/activo\",\"value\":\"MA-EQ-$S\"}],\"deviceName\":[{\"name\":\"Equipo MA $S\",\"type\":\"user-friendly-name\"}],\"status\":\"active\"}" >/dev/null
tar() { A POST $M/tareas "{\"activo\":\"MA-EQ-$S\",\"sistema\":\"Sistema MA $S\",\"ubicacion\":\"Sala MA\",\"parte\":\"$1\",\"preventivo\":\"$2\",\"frecuencia\":\"$3\"}" | js "d['tarea']['id']"; }
T1=$(tar "Parte uno" "Tarea hecha" "M"); T2=$(tar "Parte dos" "Tarea que no se hizo" "M"); T3=$(tar "Parte tres" "Tarea que no aplica" "M"); T4=$(tar "Parte cuatro" "Tarea atrasada" "M"); T5=$(tar "Rutina" "Tarea semanal" "SM")
cel() { A GET "$M/mapa?anio=$Y" | js "sorted([c[1], c[2]] for c in d['celdas'] if c[0] == $1)"; }
ver "una tarea nueva sale en el mapa sin celdas" "$(A GET "$M/mapa?anio=$Y" | js "([t['preventivo'] for t in d['tareas'] if t['id'] == $T1], [c for c in d['celdas'] if c[0] == $T1])")" "(['Tarea hecha'], [])"
if [ "$W" -gt 1 ]; then PW=$((W-1))
  for t in $T1 $T2 $T3 $T4; do A POST "$M/tareas/$t/semana" "{\"anio\":$Y,\"semana\":$PW}" >/dev/null; done
  A POST "$M/tareas/$T4/semana" "{\"anio\":$Y,\"semana\":$W}" >/dev/null
  ver "semana pasada sin orden → atrasada; la actual → programada" "$(cel $T4)" "[[$PW, 'a'], [$W, 'p']]"
  A POST "$M/semana/generar" "{\"anio\":$Y,\"semana\":$PW}" >/dev/null
  SW=$(A GET "$M/semana?anio=$Y&semana=$PW"); OG=$(printf '%s' "$SW" | js "[e['orden_id'] for e in d['equipos'] if e['activo_codigo'] and e['activo_codigo'].endswith('MA-EQ-$S')][0]")
  FR=$(printf '%s' "$SW" | js "d['desde']")
  ver "con la orden generada y sin resolver sigue atrasada y trae el número de orden" "$(A GET "$M/mapa?anio=$Y" | js "[(c[2], bool(c[6])) for c in d['celdas'] if c[0] == $T1]")" "[('a', True)]"
  A PUT "$M/ordenes/$OG" "{\"tareas\":[{\"tarea_id\":$T1,\"resultado\":\"hecha\",\"fecha_real\":\"$FR\"},{\"tarea_id\":$T2,\"resultado\":\"no_hecha\",\"nota\":\"Sin repuesto\"},{\"tarea_id\":$T3,\"resultado\":\"no_aplica\"}]}" >/dev/null
  ver "hecha → h con su fecha real" "$(A GET "$M/mapa?anio=$Y" | js "[(c[2], c[3]) for c in d['celdas'] if c[0] == $T1]")" "[('h', '$FR')]"
  ver "no se hizo → n con el motivo" "$(A GET "$M/mapa?anio=$Y" | js "[(c[2], c[5]) for c in d['celdas'] if c[0] == $T2]")" "[('n', 'Sin repuesto')]"
  ver "no aplica → x" "$(cel $T3)" "[[$PW, 'x']]"
  ver "la pendiente de la misma orden queda atrasada" "$(cel $T4)" "[[$PW, 'a'], [$W, 'p']]"
  ver "hechos por mes cuenta la hecha" "$(A GET "$M/mapa?anio=$Y" | js "[x[1:] for x in d['hechos_mes'] if x[0] == $T1]")" "[['${FR:0:7}', 1]]"
else echo "  (primera semana del año: no hay semana pasada para probar atrasos)"; fi

echo "3) Rutina diaria: una semanal se resuelve tildando un día"
A POST "$M/tareas/$T5/semana" "{\"anio\":$Y,\"semana\":$W}" >/dev/null; A POST "$M/semana/generar" "{\"anio\":$Y,\"semana\":$W}" >/dev/null
OW=$(A GET "$M/semana?anio=$Y&semana=$W" | js "[e['orden_id'] for e in d['equipos'] if e['activo_codigo'] and e['activo_codigo'].endswith('MA-EQ-$S')][0]")
ver "tildar hoy la deja hecha con esa fecha" "$(A PUT "$M/ordenes/$OW" "{\"tareas\":[{\"tarea_id\":$T5,\"resultado\":\"hecha\",\"fecha_real\":\"$(date +%F)\"}]}" | js "d['cambios']")$(cel $T5)" "1[[$W, 'h']]"
ver "destildar la vuelve a pendiente (programada)" "$(A PUT "$M/ordenes/$OW" "{\"tareas\":[{\"tarea_id\":$T5,\"resultado\":\"pendiente\"}]}" | js "d['cambios']")$(cel $T5)" "1[[$W, 'p']]"

echo "4) Una tarea dada de baja sale del mapa"
A PUT "$M/tareas/$T1" '{"activa":false}' >/dev/null
ver "ni la tarea ni sus celdas" "$(A GET "$M/mapa?anio=$Y" | js "([t['id'] for t in d['tareas'] if t['id'] == $T1], [c for c in d['celdas'] if c[0] == $T1])")" "([], [])"
for t in $T2 $T3 $T4 $T5; do A PUT "$M/tareas/$t" '{"activa":false}' >/dev/null; done
echo; echo "mapa_anio: $OK bien, $MAL mal"; [ "$MAL" -eq 0 ]
