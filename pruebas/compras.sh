#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
# Prueba de «Previsión de compras» (stock 1.5.0) sobre UN nodo iniciado: forma del plan (m/stock/compras/plan), coherencia de las cuentas
# (necesario = corto plazo + planificada + excede, topes, arrastre, precios con inflación), efecto de los parámetros, detalle de un insumo
# y rechazos. No cambia datos: el único PUT vuelve a guardar los mismos valores que ya estaban.
#   bash pruebas/compras.sh <carpeta-nodo>
set -u
D="$(cd "$1" && pwd)"; env="$(ls "$D"/data/*.env | grep -v secrets | head -1)"; P="$(basename "$env" .env | tr a-z A-Z)"
set -a; . "$env"; . "$D/data/secrets.env"; set +a; eval "PORT=\$${P}_PUERTO TOK=\$${P}_TICK_TOKEN"
B="http://127.0.0.1:$PORT/api"
A() { curl -s -m 120 -X "$1" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "$B/$2"; }
C() { curl -s -o /dev/null -w '%{http_code}' -m 60 -X "${3:-GET}" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${2:+-d "$2"} "$B/$1"; }
OK=0; MAL=0; ver() { if [[ "$2" == *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:400}"; MAL=$((MAL+1)); fi; }
js() { python3 -c "import sys,json,datetime; d=json.load(sys.stdin); print($1)" 2>/dev/null; }
M=m/stock/compras

echo "1) Forma del plan"
R=$(A GET "$M/plan")
ver "trae todas las secciones" "$(printf '%s' "$R" | js "sorted(k for k in d if k != 'ok')")" "['calibracion', 'generado', 'guardados', 'inferencia', 'inflacion_interna', 'items', 'mensual', 'montecarlo', 'parametros', 'sin_precio', 'trimestral']"
ver "planifica los tres meses que siguen al actual" "$(printf '%s' "$R" | js "d['parametros']['meses_plan'] == [(lambda t: '%04d-%02d' % (t // 12, t % 12 + 1))(datetime.date.today().year * 12 + datetime.date.today().month - 1 + k) for k in (1, 2, 3)]")" "True"
ver "la historia son meses completos y termina el mes pasado" "$(printf '%s' "$R" | js "d['parametros']['historia']['hasta'] < datetime.date.today().strftime('%Y-%m') and 0 <= d['parametros']['historia']['meses'] <= 60")" "True"
ver "presupuesto = corto plazo + planificadas" "$(printf '%s' "$R" | js "abs(d['parametros']['presupuesto'] - d['parametros']['tope'] - d['parametros']['plan']) < 0.01")" "True"
ver "sin parámetros usa los valores guardados" "$(printf '%s' "$R" | js "all(abs(d['parametros'][k] - d['guardados'][k]) < 1e-9 for k in ('nivel', 'tope', 'plan', 'inflacion'))")" "True"
ver "cada insumo trae sus tres meses de cada reparto" "$(printf '%s' "$R" | js "all(len(i[k]) == 3 for i in d['items'] for k in ('nec', 'caja', 'plan', 'exp', 'ref', 'ant', 'pp'))")" "True"
ver "ningún código repetido" "$(printf '%s' "$R" | js "len({i['codigo'] for i in d['items']}) == len(d['items'])")" "True"

echo "2) Coherencia de las cuentas"
ver "por insumo y mes: necesario = corto plazo + planificada + excede" "$(printf '%s' "$R" | js "all(i['nec'][k] == i['caja'][k] + i['plan'][k] + i['exp'][k] for i in d['items'] for k in range(3))")" "True"
ver "cantidades enteras y no negativas" "$(printf '%s' "$R" | js "all(isinstance(x, int) and x >= 0 for i in d['items'] for k in ('nec', 'caja', 'plan', 'exp', 'ref', 'ant') for x in i[k])")" "True"
ver "probabilidades entre 0 y 1, y a tres meses no baja" "$(printf '%s' "$R" | js "all(0 <= i['pfalta'] <= 1 and 0 <= i['pfalta3'] <= 1 and i['pfalta3'] >= i['pfalta'] - 0.02 for i in d['items'])")" "True"
ver "el cuantil a tres meses no es menor que el de un mes" "$(printf '%s' "$R" | js "all(i['q3'] >= i['q1'] for i in d['items'])")" "True"
ver "precio proyectado = precio × (1 + inflación)^mes" "$(printf '%s' "$R" | js "all(abs(i['pp'][k] - i['precio'] * (1 + d['parametros']['inflacion']) ** (k + 1)) < 0.011 for i in d['items'] if i['precio'] for k in range(3))")" "True"
ver "mes que viene: el corto plazo no pasa su tope" "$(printf '%s' "$R" | js "d['mensual']['caja'] <= d['parametros']['tope'] + 0.01 and abs(d['mensual']['libre'] - (d['parametros']['tope'] - d['mensual']['caja'])) < 0.02")" "True"
ver "mes que viene: necesario = corto plazo + planificada necesaria + excede" "$(printf '%s' "$R" | js "abs(d['mensual']['necesario'] - d['mensual']['caja'] - d['mensual']['plan_nec'] - d['mensual']['expediente']) < 0.05")" "True"
ver "mes que viene: planificada = necesaria + refuerzo + anticipo y no pasa su tope" "$(printf '%s' "$R" | js "abs(d['mensual']['planificada'] - d['mensual']['plan_nec'] - d['mensual']['refuerzo'] - d['mensual']['anticipo']) < 0.05 and d['mensual']['planificada'] <= d['mensual']['tope_plan'] + 0.01")" "True"
ver "el necesario del mes es la suma de los insumos a precio proyectado" "$(printf '%s' "$R" | js "abs(d['mensual']['necesario'] - sum(i['nec'][0] * i['pp'][0] for i in d['items'] if i['precio'])) < 1")" "True"
ver "el corto plazo del mes es la suma de los insumos" "$(printf '%s' "$R" | js "abs(d['mensual']['caja'] - sum(i['caja'][0] * i['pp'][0] for i in d['items'] if i['precio'])) < 1")" "True"
ver "cuenta de insumos por reparto" "$(printf '%s' "$R" | js "(d['mensual']['items_caja'], d['mensual']['items_plan'], d['mensual']['items_exp']) == tuple(sum(1 for i in d['items'] if i[k][0] > 0) for k in ('caja', 'plan', 'exp'))")" "True"
ver "trimestre: tres meses y totales = suma de los meses" "$(printf '%s' "$R" | js "len(d['trimestral']['meses']) == 3 and all(abs(d['trimestral'][k] - sum(m[k] for m in d['trimestral']['meses'])) < 0.1 for k in ('necesario', 'caja', 'expediente', 'planificada', 'refuerzo', 'anticipo'))")" "True"
ver "trimestre: el primer mes es el mensual y el tope es tres veces el del mes" "$(printf '%s' "$R" | js "d['trimestral']['meses'][0] == d['mensual'] and abs(d['trimestral']['tope'] - 3 * d['parametros']['tope']) < 0.01 and abs(d['trimestral']['tope_plan'] - 3 * d['parametros']['plan']) < 0.01")" "True"
ver "trimestre: lo no usado de planificadas pasa al mes siguiente" "$(printf '%s' "$R" | js "all(abs(b['arrastre'] - a['libre_plan']) < 0.02 and abs(b['tope_plan'] - d['parametros']['plan'] - b['arrastre']) < 0.02 for a, b in zip(d['trimestral']['meses'], d['trimestral']['meses'][1:]))")" "True"
ver "simulación: percentiles ordenados y 1.000 corridas en el histograma" "$(printf '%s' "$R" | js "all(d['montecarlo'][h]['p10'] <= d['montecarlo'][h]['p50'] <= d['montecarlo'][h]['p80'] <= d['montecarlo'][h]['p95'] and sum(d['montecarlo'][h]['hist']['conteos']) == d['parametros']['sims'] and 0 <= d['montecarlo'][h]['p_supera'] <= 1 for h in ('mes', 'trimestre'))")" "True"
ver "la misma semilla da el mismo resultado" "$(A GET "$M/plan" | js "d['montecarlo']['mes']['p50']")" "$(printf '%s' "$R" | js "d['montecarlo']['mes']['p50']")"
ver "consumo valorizado: un valor por mes de historia" "$(printf '%s' "$R" | js "len(d['inferencia']['consumo_mensual']) == d['parametros']['historia']['meses'] and sum(d['inferencia']['clases'].values()) == len(d['items'])")" "True"
ver "calibración: cobertura entre 0 y 1" "$(printf '%s' "$R" | js "d['calibracion']['pruebas'] == 0 or 0 <= d['calibracion']['cobertura'] <= 1")" "True"

echo "3) Parámetros"
R2=$(A GET "$M/plan?nivel=0.95&tope=1000&plan=2000&inflacion=0.05")
ver "toma los valores pedidos sin guardarlos" "$(printf '%s' "$R2" | js "(d['parametros']['nivel'], d['parametros']['tope'], d['parametros']['plan'], d['parametros']['inflacion'], d['guardados'] == $(printf '%s' "$R" | js "d['guardados']"))")" "(0.95, 1000.0, 2000.0, 0.05, True)"
ver "con más nivel de servicio no se compra menos (cuenta)" "$(python3 -c "print($(printf '%s' "$R2" | js "sum(i['nec'][0] for i in d['items'])") >= $(printf '%s' "$R" | js "sum(i['nec'][0] for i in d['items'])"))")" "True"
ver "con tope chico el corto plazo no lo pasa y el resto va a planificadas o excede" "$(printf '%s' "$R2" | js "d['mensual']['caja'] <= 1000.01 and d['mensual']['planificada'] <= d['mensual']['tope_plan'] + 0.01 and abs(d['mensual']['necesario'] - d['mensual']['caja'] - d['mensual']['plan_nec'] - d['mensual']['expediente']) < 0.05")" "True"
ver "un nivel que no existe no se toma" "$(A GET "$M/plan?nivel=0.6" | js "d['parametros']['nivel'] == d['guardados']['nivel']")" "True"
ver "una inflación fuera de rango no se toma" "$(A GET "$M/plan?inflacion=9" | js "d['parametros']['inflacion'] == d['guardados']['inflacion']")" "True"
G=$(printf '%s' "$R" | js "json.dumps(d['guardados'])")
ver "guardar los mismos valores los devuelve iguales" "$(A PUT "$M/parametros" "$G" | js "d['parametros'] == $(printf '%s' "$R" | js "d['guardados']")")" "True"
ver "guardar un valor fuera de rango se rechaza" "$(C "$M/parametros" '{"inflacion":9}' PUT)" "422"
ver "guardar un nivel que no existe se rechaza" "$(C "$M/parametros" '{"nivel":0.6}' PUT)" "422"
ver "después del rechazo siguen los valores de antes" "$(A GET "$M/plan" | js "d['guardados'] == $(printf '%s' "$R" | js "d['guardados']")")" "True"

echo "4) Detalle de un insumo y rechazos"
COD=$(printf '%s' "$R" | js "d['items'][0]['codigo'] if d['items'] else ''")
if [ -n "$COD" ]; then
  I=$(A GET "$M/item?codigo=$COD")
  ver "trae la serie con un valor por mes y tres meses por delante" "$(printf '%s' "$I" | js "(d['item']['codigo'], len(d['item']['serie']) == len(d['item']['meses']), len(d['item']['futuro']), all(f['p50'] <= f['p80'] <= f['p95'] for f in d['item']['futuro']))")" "('$COD', True, 3, True)"
  ver "el pronóstico coincide con el del plan" "$(printf '%s' "$I" | js "round(d['item']['pron'], 2)")" "$(printf '%s' "$R" | js "round(d['items'][0]['pron'], 2)")"
else echo "  (no hay insumos: se saltea el detalle)"; fi
ver "un código que no existe da 404" "$(C "$M/item?codigo=NO-EXISTE-XYZ")" "404"
ver "sin código da 422" "$(C "$M/item")" "422"
ver "sin sesión no entra al plan" "$(curl -s -o /dev/null -w '%{http_code}' -m 20 -H 'X-Nucleo: 1' "$B/$M/plan")" "401"
ver "sin sesión no entra al detalle" "$(curl -s -o /dev/null -w '%{http_code}' -m 20 -H 'X-Nucleo: 1' "$B/$M/item?codigo=x")" "401"
ver "sin sesión no guarda parámetros" "$(curl -s -o /dev/null -w '%{http_code}' -m 20 -X PUT -H 'X-Nucleo: 1' -H 'Content-Type: application/json' -d '{}' "$B/$M/parametros")" "401"
MJ="$D/modulos/stock/modulo.json"
ver "la solicitud de compra queda solo para el administrador y es concedible" "$(python3 -c "import json; m=json.load(open('$MJ')); print(m['capacidades']['stock.solicitud'], 'stock.solicitud' in m['concedibles'], m['capacidades']['stock.compras'])")" "[] True ['GM']"

echo; echo "Previsión de compras: $OK bien, $MAL mal"; [ "$MAL" = 0 ]
