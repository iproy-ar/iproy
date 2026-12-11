#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
# Prueba de las vistas comunes de los Paneles IoT (paneles 2.1.0) sobre UN nodo iniciado: estadística, tramos fuera de rango y huecos
# (m/paneles/analisis), registros guardados por páginas (m/paneles/registros) y equipos con su conexión (m/paneles/equipos).
# Usa el primer panel que tenga señales. No crea ni cambia nada: solo lee.
#   bash pruebas/paneles_vistas.sh <carpeta-nodo>
set -u
D="$(cd "$1" && pwd)"; env="$(ls "$D"/data/*.env | grep -v secrets | head -1)"; P="$(basename "$env" .env | tr a-z A-Z)"
set -a; . "$env"; . "$D/data/secrets.env"; set +a; eval "PORT=\$${P}_PUERTO TOK=\$${P}_TICK_TOKEN"
B="http://127.0.0.1:$PORT/api"
A() { curl -s -m 120 -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' "$B/$1"; }
C() { curl -s -o /dev/null -w '%{http_code}' -m 60 -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' "$B/$1"; }
S() { curl -s -o /dev/null -w '%{http_code}' -m 20 -H 'X-Nucleo: 1' "$B/$1"; }
OK=0; MAL=0; ver() { if [[ "$2" == *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:400}"; MAL=$((MAL+1)); fi; }
js() { python3 -c "import sys,json,datetime; d=json.load(sys.stdin); print($1)" 2>/dev/null; }
M=m/paneles

ID=""; for i in $(A "$M/paneles" | js "' '.join(str(p['id']) for p in d['paneles'] if p['tipo'] != 'eventos')"); do
  n=$(A "$M/analisis/$i?lista=1" | js "len(d['lista'])"); if [ "${n:-0}" -gt 0 ]; then ID=$i; break; fi; done
if [ -z "$ID" ]; then echo "No hay ningún panel con señales en este nodo: no se puede probar."; exit 1; fi
echo "Panel de prueba: $ID"

echo "1) Señales y estadística del período"
L=$(A "$M/analisis/$ID?lista=1")
ver "la lista trae todas las señales del panel" "$(printf '%s' "$L" | js "d['senales'] == len(d['lista']) and all(s['clave'].count('|') == 1 for s in d['lista']) and len({s['clave'] for s in d['lista']}) == len(d['lista'])")" "True"
R=$(A "$M/analisis/$ID?horas=168&todas=1")
ver "trae todas las secciones" "$(printf '%s' "$R" | js "sorted(k for k in d if k != 'ok')")" "['desde', 'excursiones', 'hasta', 'hueco_s', 'huecos', 'lista', 'panel', 'paso_s', 'por_dia', 'senales', 'stats', 'totales']"
ver "una fila de estadística por señal (hasta 40)" "$(printf '%s' "$R" | js "len(d['stats']) == min(40, d['senales']) and [s['clave'] for s in d['stats']] == [s['clave'] for s in d['lista']][:40]")" "True"
ver "mínima ≤ promedio ≤ máxima" "$(printf '%s' "$R" | js "all(s['min'] <= s['prom'] <= s['max'] for s in d['stats'] if s['lecturas'])")" "True"
ver "la mínima y la máxima caen dentro del período" "$(printf '%s' "$R" | js "all(d['desde'][:13] <= s['min_ts'][:13] and s['max_ts'] <= d['hasta'] for s in d['stats'] if s['lecturas'])")" "True"
ver "tiempo fuera de rango entre 0 y 100 % del tiempo con datos" "$(printf '%s' "$R" | js "all(0 <= s['fuera_s'] <= s['con_dato_s'] and 0 <= s['fuera_pct'] <= 100 for s in d['stats'])")" "True"
ver "sin rango no hay tiempo fuera de rango" "$(printf '%s' "$R" | js "all(s['fuera_s'] == 0 for s in d['stats'] if s['minimo'] is None and s['maximo'] is None)")" "True"
ver "tiempo con datos + sin datos no pasa mucho del período" "$(printf '%s' "$R" | js "all(s['con_dato_s'] + s['sin_dato_s'] <= 7 * 86400 + 2 * d['paso_s'] for s in d['stats'])")" "True"
ver "los totales salen de las filas" "$(printf '%s' "$R" | js "d['totales']['fuera_s'] == sum(s['fuera_s'] for s in d['stats']) and d['totales']['con_fuera'] == sum(1 for s in d['stats'] if s['fuera_s'] > 0) and d['totales']['excursiones'] >= len(d['excursiones']) and d['totales']['huecos'] >= len(d['huecos'])")" "True"

echo "2) Tramos fuera de rango y huecos"
ver "tramos: del más nuevo al más viejo, con duración y lado" "$(printf '%s' "$R" | js "[e['inicio'] for e in d['excursiones']] == sorted((e['inicio'] for e in d['excursiones']), reverse=True) and all(e['dur_s'] >= 0 and e['signo'] in (1, -1) and e['inicio'] <= e['fin'] for e in d['excursiones'])")" "True"
ver "cada tramo es de una señal con rango y su pico pasa el límite" "$(printf '%s' "$R" | js "all(e['limite'] is not None and (e['pico'] > e['limite'] if e['signo'] > 0 else e['pico'] < e['limite']) for e in d['excursiones']) and {e['clave'] for e in d['excursiones']} <= {s['clave'] for s in d['stats'] if s['fuera_s'] > 0}")" "True"
ver "tramos de una misma señal y lado no se pisan ni quedan pegados" "$(printf '%s' "$R" | js "all(datetime.datetime.fromisoformat(b['inicio']) - datetime.datetime.fromisoformat(a['fin']) > datetime.timedelta(seconds=2 * d['paso_s']) for k in {(e['clave'], e['signo']) for e in d['excursiones']} for l in [sorted((e for e in d['excursiones'] if (e['clave'], e['signo']) == k), key=lambda e: e['inicio'])] for a, b in zip(l, l[1:]))")" "True"
ver "huecos: más largos que el umbral y dentro del período" "$(printf '%s' "$R" | js "all(h['dur_s'] > d['hueco_s'] and h['desde'] < h['hasta'] <= d['hasta'] for h in d['huecos'])")" "True"
ver "el «sin datos» de cada señal es la suma de sus huecos" "$(printf '%s' "$R" | js "d['totales']['huecos'] > len(d['huecos']) or all(s['sin_dato_s'] == sum(h['dur_s'] for h in d['huecos'] if h['clave'] == s['clave']) for s in d['stats'])")" "True"
ver "por día: días seguidos en orden y mínima ≤ promedio ≤ máxima" "$(printf '%s' "$R" | js "[x['dia'] for x in d['por_dia']] == sorted(x['dia'] for x in d['por_dia']) and all(v['min'] <= v['prom'] <= v['max'] for x in d['por_dia'] for v in x['v'].values())")" "True"
ver "por día: el fuera de rango del día es la suma de sus señales" "$(printf '%s' "$R" | js "all(x['fuera_s'] == sum(v['fuera_s'] for v in x['v'].values()) for x in d['por_dia'])")" "True"
ver "por día: suma del fuera de rango = total del período" "$(printf '%s' "$R" | js "sum(x['fuera_s'] for x in d['por_dia']) == d['totales']['fuera_s']")" "True"
K1=$(printf '%s' "$L" | js "d['lista'][0]['clave']")
ver "pidiendo una señal devuelve solo esa" "$(A "$M/analisis/$ID?horas=24&p=$(python3 -c "import urllib.parse,sys; print(urllib.parse.quote(sys.argv[1]))" "$K1")" | js "[s['clave'] for s in d['stats']]")" "['$K1']"

echo "3) Registros guardados"
G=$(A "$M/registros/$ID?horas=168&por=20")
ver "hasta 20 filas, de la más nueva a la más vieja" "$(printf '%s' "$G" | js "0 < len(d['filas']) <= 20 and [f['ts'] for f in d['filas']] == sorted((f['ts'] for f in d['filas']), reverse=True) and d['total'] >= len(d['filas'])")" "True"
ver "una columna por señal (hasta 8 sin pedir)" "$(printf '%s' "$G" | js "len(d['columnas']) == min(8, d['senales']) and all(len(f['v']) == len(d['columnas']) for f in d['filas'])")" "True"
ver "la marca «fuera» coincide con los rangos de las columnas" "$(printf '%s' "$G" | js "all(f['fuera'] == any(v is not None and ((c['maximo'] is not None and v > c['maximo']) or (c['minimo'] is not None and v < c['minimo'])) for v, c in zip(f['v'], d['columnas'])) for f in d['filas'])")" "True"
G2=$(A "$M/registros/$ID?horas=168&por=20&pag=2")
ver "la página 2 sigue donde terminó la 1" "$(python3 -c "
import json,sys
a=json.loads(sys.argv[1]); b=json.loads(sys.argv[2])
print(a['total'] <= 20 or (b['pag'] == 2 and b['filas'][0]['ts'] < a['filas'][-1]['ts']))" "$G" "$G2")" "True"
GF=$(A "$M/registros/$ID?horas=168&por=500&fuera=1")
ver "«solo fuera de rango»: todas las filas están fuera y son menos que el total" "$(printf '%s' "$GF" | js "d['solo_fuera'] and all(f['fuera'] for f in d['filas']) and d['total'] <= $(printf '%s' "$G" | js "d['total']")")" "True"
ver "hay registros fuera de rango si y solo si hubo tiempo fuera de rango" "$(printf '%s' "$GF" | js "d['total'] > 0")" "$(A "$M/analisis/$ID?horas=168" | js "any(s['fuera_s'] > 0 for s in d['stats'][:8])")"

echo "4) Equipos"
E=$(A "$M/equipos/$ID")
ver "totales = lo que se lista" "$(printf '%s' "$E" | js "d['totales']['equipos'] == len(d['equipos']) and d['totales']['en_linea'] == sum(1 for e in d['equipos'] if e['en_linea']) and d['totales']['senales'] == sum(e['senales'] for e in d['equipos']) == $(printf '%s' "$L" | js "d['senales']")")" "True"
ver "cada equipo: sus señales, su cuenta por estado y su último contacto" "$(printf '%s' "$E" | js "all(e['senales'] == len(e['puntos']) == sum(e['cuenta'].values()) and (e['ultimo'] is None) == (e['segundos'] is None) for e in d['equipos'])")" "True"
ver "en línea = informó dentro del límite de «sin datos»" "$(printf '%s' "$E" | js "all(e['en_linea'] == (e['segundos'] is not None and e['segundos'] <= d['sin_datos_min'] * 60) for e in d['equipos'])")" "True"
ver "quien configura ve el identificador del activo y el punto" "$(printf '%s' "$E" | js "all('activo_id' in e and all('punto' in q for q in e['puntos']) for e in d['equipos'])")" "True"

echo "5) Rechazos"
ver "una señal que no es del panel da 403" "$(C "$M/analisis/$ID?p=NO-ES%7CNADA")" "403"
ver "lo mismo en los registros" "$(C "$M/registros/$ID?p=NO-ES%7CNADA")" "403"
ver "más de 12 columnas en los registros da 422" "$(C "$M/registros/$ID?p=a,b,c,d,e,f,g,h,i,j,k,l,m")" "422"
ver "un período de más de 400 días da 422" "$(C "$M/analisis/$ID?desde=2020-01-01&hasta=2026-01-01")" "422"
ver "un panel que no existe da 404 (análisis, registros y equipos)" "$(C "$M/analisis/999999")$(C "$M/registros/999999")$(C "$M/equipos/999999")" "404404404"
ver "sin sesión no entra (análisis, registros y equipos)" "$(S "$M/analisis/$ID")$(S "$M/registros/$ID")$(S "$M/equipos/$ID")" "401401401"

echo; echo "Vistas de paneles: $OK bien, $MAL mal"; [ "$MAL" = 0 ]
