#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
# Prueba de «Informes» (reportes 1.7.0) sobre UN nodo iniciado: los períodos que se ofrecen (quincenas y trimestres cerrados) y los datos del informe
# quincenal y del trimestral (m/reportes/informes/datos): forma, coherencia interna y coincidencia con la Auditoría. También los dos bloques nuevos del
# Word del núcleo (h3 y «fuerte»). No crea ni cambia nada: solo lee.
#   bash pruebas/informes.sh <carpeta-nodo>
set -u
D="$(cd "$1" && pwd)"; env="$(ls "$D"/data/*.env | grep -v secrets | head -1)"; P="$(basename "$env" .env | tr a-z A-Z)"
set -a; . "$env"; . "$D/data/secrets.env"; set +a; eval "PORT=\$${P}_PUERTO TOK=\$${P}_TICK_TOKEN"
B="http://127.0.0.1:$PORT/api"
A() { curl -s -m 120 -X "$1" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "$B/$2"; }
C() { curl -s -o /dev/null -w '%{http_code}' -m 60 -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' "$B/$1"; }
OK=0; MAL=0; ver() { if [[ "$2" == *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:400}"; MAL=$((MAL+1)); fi; }
js() { python3 -c "import sys,json,datetime; d=json.load(sys.stdin); print($1)" 2>/dev/null; }
M=m/reportes/informes

echo "1) Períodos que se ofrecen"
PE=$(A GET "$M/periodos")
ver "6 quincenas y 5 trimestres, con hoy" "$(printf '%s' "$PE" | js "(len(d['quincenal']), len(d['trimestral']), d['hoy'])")" "(6, 5, '$(date +%F)')"
ver "las quincenas están cerradas y van del 1 al 15 o del 16 a fin de mes" "$(printf '%s' "$PE" | js "all(q['hasta'] < d['hoy'] and q['desde'][8:] in ('01', '16') and (q['hasta'][8:] == '15') == (q['desde'][8:] == '01') for q in d['quincenal'])")" "True"
ver "las quincenas son seguidas (sin huecos)" "$(printf '%s' "$PE" | js "all((datetime.date.fromisoformat(a['desde']) - datetime.date.fromisoformat(b['hasta'])).days == 1 for a, b in zip(d['quincenal'], d['quincenal'][1:]))")" "True"
ver "los trimestres están cerrados y empiezan el día 1" "$(printf '%s' "$PE" | js "all(t['hasta'] < d['hoy'] and t['desde'][8:] == '01' for t in d['trimestral'])")" "True"
ver "los trimestres calendario empiezan en enero, abril, julio u octubre" "$(printf '%s' "$PE" | js "all(t['desde'][5:7] in ('01', '04', '07', '10') for t in d['trimestral'][1:])")" "True"
Q1=$(printf '%s' "$PE" | js "d['quincenal'][0]['desde']"); Q2=$(printf '%s' "$PE" | js "d['quincenal'][0]['hasta']")
T1=$(printf '%s' "$PE" | js "d['trimestral'][0]['desde']"); T2=$(printf '%s' "$PE" | js "d['trimestral'][0]['hasta']")

echo "2) Informe quincenal"
R=$(A GET "$M/datos?tipo=quincenal&desde=$Q1&hasta=$Q2")
ver "trae todas las secciones" "$(printf '%s' "$R" | js "sorted(k for k in d if k != 'ok')")" "['backlog', 'corte', 'criticas', 'desde', 'esperadas_30', 'familias', 'hasta', 'insumos', 'km', 'meses', 'ordenes', 'periodo', 'recurrentes', 'semanal', 'tipo']"
ver "sin parámetros es la última quincena cerrada" "$(A GET "$M/datos" | js "(d['tipo'], d['desde'], d['hasta'], d['corte'])")" "('quincenal', '$Q1', '$Q2', '$(date +%F)')"
ver "las nuevas coinciden con la Auditoría del mismo período" "$(printf '%s' "$R" | js "d['periodo']['nuevas']")" "$(A GET "m/reportes/auditoria?desde=$Q1&hasta=$Q2" | js "d['total']")"
ver "nuevas = suma por tipo = suma por servicio = suma por empresa = suma por estado" "$(printf '%s' "$R" | js "len({d['periodo']['nuevas']} | {sum(x[1] for x in d['periodo'][k]) for k in ('tipo', 'serv', 'emp', 'estado')})")" "1"
ver "cerradas = suma de cerradas por empresa" "$(printf '%s' "$R" | js "d['periodo']['cerradas'] == sum(x[1] for x in d['periodo']['cerr_emp'])")" "True"
ver "backlog = suma por antigüedad = por estado = por empresa = por servicio = por prioridad" "$(printf '%s' "$R" | js "len({d['backlog']['total'], sum(d['backlog']['bucket'].values())} | {sum(x[1] for x in d['backlog'][k]) for k in ('estado', 'emp', 'serv', 'pri')})")" "1"
ver "el backlog coincide con las abiertas de la Auditoría (últimos 4 años)" "$(printf '%s' "$R" | js "d['backlog']['total']")" "$(A GET "m/reportes/auditoria?desde=$(date -d "-4 years" +%F)&hasta=$(date +%F)" | js "d['resumen']['abiertas']")"
ver "áreas críticas: total ≤ backlog, más de 30 días ≤ total y esperadas ≤ total" "$(printf '%s' "$R" | js "d['criticas']['mas30'] <= d['criticas']['total'] <= d['backlog']['total'] and d['criticas']['esperadas'] <= d['criticas']['total'] and len(d['criticas']['top']) <= 10")" "True"
ver "áreas críticas ordenadas por índice de riesgo" "$(printf '%s' "$R" | js "[f['score'] for f in d['criticas']['filas']] == sorted((f['score'] for f in d['criticas']['filas']), reverse=True)")" "True"
ver "26 semanas de ingresos y cierres, y proyección de 8 con su banda" "$(printf '%s' "$R" | js "(len(d['semanal']['ingresadas']), len(d['semanal']['cerradas']), len(d['semanal']['proyeccion']), all(lo <= m <= hi for m, lo, hi in d['semanal']['proyeccion']))")" "(26, 26, 8, True)"
ver "la semana inicial es lunes" "$(printf '%s' "$R" | js "datetime.date.fromisoformat(d['semanal']['inicio']).weekday()")" "0"
ver "el saldo es la media de ingresos menos cierres" "$(printf '%s' "$R" | js "abs(d['semanal']['saldo'] - (sum(d['semanal']['ingresadas']) - sum(d['semanal']['cerradas'])) / 26) < 0.006")" "True"
ver "la curva de resolución no sube y va de 1 a 0" "$(printf '%s' "$R" | js "(lambda s: all(0 <= b <= a <= 1 for a, b in zip([1] + s, s)))([x[1] for x in d['km']['curva']]) and [d['km']['S'][k] for k in ('1', '7', '14', '30', '60', '90', '180')] == sorted((d['km']['S'][k] for k in d['km']['S']), reverse=True)")" "True"
ver "esperadas abiertas a 30 días ≤ backlog" "$(printf '%s' "$R" | js "0 <= d['esperadas_30'] <= d['backlog']['total']")" "True"
ver "previsión: 6 meses completos anteriores y los 2 próximos" "$(printf '%s' "$R" | js "(len(d['familias']['meses']), d['familias']['meses'][-1] < d['familias']['proximos'][0] < d['familias']['proximos'][1], all(len(f['serie']) == 6 and f['lo1'] <= f['f1'] <= f['hi1'] for f in d['familias']['filas']))")" "(6, True, True)"
ver "fallas recurrentes: 2 o más y probabilidades entre 0 y 1" "$(printf '%s' "$R" | js "all(x['n'] >= 2 and 0 <= x['p3'] <= x['p1'] <= 1 for x in d['recurrentes']['filas'])")" "True"
ver "el quincenal no trae mes a mes" "$(printf '%s' "$R" | js "d['meses']")" "[]"

echo "3) Informe trimestral"
R=$(A GET "$M/datos?tipo=trimestral&desde=$T1&hasta=$T2")
ver "trae 3 meses" "$(printf '%s' "$R" | js "(d['tipo'], len(d['meses']), d['meses'][0]['mes'], d['meses'][-1]['mes'])")" "('trimestral', 3, '${T1:0:7}', '${T2:0:7}')"
ver "los meses suman las nuevas y las cerradas del trimestre" "$(printf '%s' "$R" | js "(sum(m['nuevas'] for m in d['meses']) == d['periodo']['nuevas'], sum(m['cerradas'] for m in d['meses']) == d['periodo']['cerradas'])")" "(True, True)"
ver "cada mes: empresas suman sus nuevas y la tasa es cerradas / nuevas" "$(printf '%s' "$R" | js "all(sum(x[1] for x in m['emp']) == m['nuevas'] and (m['tasa'] is None or abs(m['tasa'] - m['cerradas'] / m['nuevas']) < 0.001) for m in d['meses'])")" "True"

echo "4) Límites"
ver "fecha mal escrita → 422" "$(C "$M/datos?desde=2026-13-40&hasta=2026-12-01")" "422"
ver "desde posterior a hasta → 422" "$(C "$M/datos?desde=$Q2&hasta=$Q1")" "422"
ver "quincenal de más de 31 días → 422" "$(C "$M/datos?tipo=quincenal&desde=$T1&hasta=$T2")" "422"
ver "trimestral de más de 100 días → 422" "$(C "$M/datos?tipo=trimestral&desde=2026-01-01&hasta=2026-06-30")" "422"
ver "sin sesión → 401" "$(curl -s -o /dev/null -w '%{http_code}' -H 'X-Nucleo: 1' "$B/$M/datos")" "401"
ver "la capacidad es exclusiva del administrador y concedible" "$(python3 -c "import json; m=json.load(open('$D/modulos/reportes/modulo.json')); print(m['capacidades']['reportes.informes'], 'reportes.informes' in m['concedibles'])")" "[] True"

echo "5) Word: subtítulo (h3) y arranque en negrita («fuerte»)"
W=$(A POST docx '{"archivo":"prueba_informes","modelo":{"titulo":"Prueba","bloques":[{"tipo":"h3","texto":"Subtítulo de prueba"},{"tipo":"p","fuerte":"Método.","texto":"Texto que sigue"}]}}')
ver "arma el .docx con los dos bloques" "$(printf '%s' "$W" | python3 -c "
import sys, json, base64, zipfile, io
d = json.load(sys.stdin); x = zipfile.ZipFile(io.BytesIO(base64.b64decode(d['base64']))).read('word/document.xml').decode()
print(d['nombre'], 'Subtítulo de prueba' in x, '<w:b/>' in x and 'Método. ' in x, 'Texto que sigue' in x)")" "prueba_informes.docx True True True"

echo; echo "informes: $OK bien, $MAL mal"; [ "$MAL" = 0 ]
