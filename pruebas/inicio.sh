#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
# Prueba del inicio (widgets 1.3.0 y núcleo) sobre UN nodo iniciado: avisos (publicar, leer, cambiar, retirar), alertas (enviar, publicar,
# descartar), diseño del Resumen por perfil y accesos fijados o usados de cada persona.
# Crea avisos y alertas de prueba (título «PRUEBA inicio …») y los deja retirados o descartados; lo demás lo devuelve a como estaba.
#   bash pruebas/inicio.sh <carpeta-nodo>
set -u
D="$(cd "$1" && pwd)"; env="$(ls "$D"/data/*.env | grep -v secrets | head -1)"; P="$(basename "$env" .env | tr a-z A-Z)"
set -a; . "$env"; . "$D/data/secrets.env"; set +a; eval "PORT=\$${P}_PUERTO TOK=\$${P}_TICK_TOKEN"
B="http://127.0.0.1:$PORT/api"
A() { curl -s -m 60 -X "$1" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "$B/$2"; }
C() { curl -s -o /dev/null -w '%{http_code}' -m 60 -X "$1" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "$B/$2"; }
S() { curl -s -o /dev/null -w '%{http_code}' -m 20 -X "$1" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "$B/$2"; }
OK=0; MAL=0; ver() { if [[ "$2" == *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:400}"; MAL=$((MAL+1)); fi; }
js() { python3 -c "import sys,json; d=json.load(sys.stdin); print($1)" 2>/dev/null; }
M=m/widgets; T="PRUEBA inicio $(date +%s)"

echo "1) Avisos: publicar, leer, cambiar y retirar"
ver "la zona de avisos responde con su forma" "$(A GET "$M/avisos" | js "sorted(k for k in d if k != 'ok')")" "['admin', 'avisos', 'enviadas', 'pendientes', 'puede_alertar', 'sin_leer']"
N0=$(A GET "$M/avisos" | js "d['sin_leer']")
R=$(A POST "$M/avisos" "{\"titulo\":\"$T\",\"texto\":\"Texto de prueba\",\"nivel\":\"importante\",\"dest_tipo\":\"todos\"}")
ID=$(printf '%s' "$R" | js "d['aviso']['id']")
ver "publicar devuelve el aviso" "$(printf '%s' "$R" | js "(d['aviso']['titulo'], d['aviso']['nivel'], d['aviso']['dest_tipo'], d['aviso']['estado'])")" "('$T', 'importante', 'todos', 'publicado')"
ver "aparece sin leer para quien le toca" "$(A GET "$M/avisos" | js "([a['leido'] for a in d['avisos'] if a['id'] == $ID], d['sin_leer'] - $N0)")" "([False], 1)"
ver "«Entendido» lo marca leído" "$(A POST "$M/avisos/leer" "{\"id\":$ID}" | js "d['leidos']")" "1"
ver "marcarlo de nuevo no suma" "$(A POST "$M/avisos/leer" "{\"id\":$ID}" | js "d['leidos']")" "0"
ver "queda leído y baja el contador" "$(A GET "$M/avisos" | js "([a['leido'] for a in d['avisos'] if a['id'] == $ID], d['sin_leer'] - $N0)")" "([True], 0)"
ver "la bandeja cuenta la lectura" "$(A GET "$M/avisos/bandeja" | js "[(a['lecturas'], a['vencido']) for a in d['publicados'] if a['id'] == $ID]")" "[(1, False)]"
ver "cambiar el aviso (vencido ayer)" "$(A PUT "$M/avisos/$ID" "{\"titulo\":\"$T b\",\"texto\":\"Otro texto\",\"nivel\":\"info\",\"dest_tipo\":\"todos\",\"hasta\":\"$(date -d yesterday +%F)\"}" | js "(d['aviso']['titulo'], d['aviso']['nivel'], d['aviso']['hasta'])")" "('$T b', 'info', '$(date -d yesterday +%F)')"
ver "un aviso vencido ya no se muestra, pero sigue en la bandeja como vencido" "$(A GET "$M/avisos" | js "[a['id'] for a in d['avisos'] if a['id'] == $ID]") $(A GET "$M/avisos/bandeja" | js "[a['vencido'] for a in d['publicados'] if a['id'] == $ID]")" "[] [True]"
ver "un aviso para otro rol no le aparece a quien no lo tiene" "$(R2=$(A POST "$M/avisos" "{\"titulo\":\"$T rol\",\"texto\":\"x\",\"dest_tipo\":\"rol\",\"dest_valor\":\"ZZ\"}"); I2=$(printf '%s' "$R2" | js "d['aviso']['id']"); A GET "$M/avisos" | js "[a['id'] for a in d['avisos'] if a['id'] == $I2]"; A POST "$M/avisos/$I2/retirar" >/dev/null)" "[]"
ver "retirar el aviso" "$(A POST "$M/avisos/$ID/retirar" | js "d['retirado']")" "$ID"
ver "retirado: no está en la bandeja ni se puede cambiar" "$(A GET "$M/avisos/bandeja" | js "[a['id'] for a in d['publicados'] if a['id'] == $ID]") $(C PUT "$M/avisos/$ID" '{"titulo":"x","texto":"y"}')" "[] 404"

echo "2) Alertas: enviar, publicar y descartar"
RA=$(A POST "$M/avisos/alerta" "{\"titulo\":\"$T alerta\",\"texto\":\"Pasa algo\"}"); IA=$(printf '%s' "$RA" | js "d['alerta']['id']")
ver "la alerta queda pendiente en la bandeja y no se ve como aviso" "$(A GET "$M/avisos/bandeja" | js "[a['estado'] for a in d['pendientes'] if a['id'] == $IA]") $(A GET "$M/avisos" | js "[a['id'] for a in d['avisos'] if a['id'] == $IA]")" "['pendiente'] []"
RP=$(A POST "$M/avisos" "{\"titulo\":\"$T publicada\",\"texto\":\"Pasa algo\",\"dest_tipo\":\"todos\",\"origen\":$IA}"); IP=$(printf '%s' "$RP" | js "d['aviso']['id']")
ver "publicarla la saca de pendientes" "$(A GET "$M/avisos/bandeja" | js "([a['id'] for a in d['pendientes'] if a['id'] == $IA], [a['id'] for a in d['publicados'] if a['id'] == $IP])")" "([], [$IP])"
ver "no se puede publicar dos veces la misma alerta" "$(C POST "$M/avisos" "{\"titulo\":\"x\",\"texto\":\"y\",\"origen\":$IA}")" "404"
A POST "$M/avisos/$IP/retirar" >/dev/null
IB=$(A POST "$M/avisos/alerta" "{\"titulo\":\"$T alerta 2\",\"texto\":\"Otra\"}" | js "d['alerta']['id']")
ver "descartar una alerta" "$(A POST "$M/avisos/$IB/descartar" | js "d['descartada']") $(C POST "$M/avisos/$IB/descartar")" "$IB 404"

echo "3) Rechazos"
ver "sin título o sin texto: 422" "$(C POST "$M/avisos" '{"titulo":"","texto":"x"}')$(C POST "$M/avisos" '{"titulo":"x","texto":""}')$(C POST "$M/avisos/alerta" '{"titulo":"x"}')" "422422422"
ver "título de más de 140 caracteres: 422" "$(C POST "$M/avisos" "{\"titulo\":\"$(printf 'x%.0s' $(seq 141))\",\"texto\":\"x\"}")" "422"
ver "nivel, destinatario, perfil, usuario o fecha inválidos: 422" "$(C POST "$M/avisos" '{"titulo":"x","texto":"y","nivel":"urgente"}')$(C POST "$M/avisos" '{"titulo":"x","texto":"y","dest_tipo":"servicio"}')$(C POST "$M/avisos" '{"titulo":"x","texto":"y","dest_tipo":"perfil","dest_valor":"no-existe-zz"}')$(C POST "$M/avisos" '{"titulo":"x","texto":"y","dest_tipo":"usuario","dest_valor":"no.existe.zz"}')$(C POST "$M/avisos" '{"titulo":"x","texto":"y","hasta":"mañana"}')" "422422422422422"
ver "leer, cambiar, retirar o descartar algo que no existe: 404" "$(C POST "$M/avisos/leer" '{"id":99999999}')$(C PUT "$M/avisos/99999999" '{"titulo":"x","texto":"y"}')$(C POST "$M/avisos/99999999/retirar")$(C POST "$M/avisos/99999999/descartar")" "404404404404"
ver "sin sesión no entra a nada" "$(S GET "$M/avisos")$(S POST "$M/avisos" '{"titulo":"x","texto":"y"}')$(S GET "$M/avisos/bandeja")$(S POST "$M/avisos/alerta" '{"titulo":"x","texto":"y"}')$(S GET "$M/inicio")" "401401401401401"
MJ="$D/modulos/widgets/modulo.json"
ver "publicar avisos y enviar alertas son solo del administrador y concedibles" "$(python3 -c "import json; m=json.load(open('$MJ')); print(m['capacidades']['widgets.avisos'], m['capacidades']['widgets.alertar'], sorted(m['concedibles']))")" "[] [] ['widgets.alertar', 'widgets.avisos', 'widgets.flotar']"

echo "4) Diseño del Resumen por perfil"
I=$(A GET "$M/inicio")
ver "lista los perfiles con lo que cada uno no ve" "$(printf '%s' "$I" | js "all(set(p) == {'id', 'nombre', 'activo', 'ocultos'} and isinstance(p['ocultos'], list) for p in d['perfiles'])")" "True"
ver "el catálogo de quien ingresa trae su lista (el administrador ve todo)" "$(A GET "$M/catalogo" | js "d['inicio_ocultos']")" "[]"
ver "un perfil que no existe: 404" "$(C PUT "$M/inicio/no-existe-zz" '{"ocultos":[]}')" "404"
PF=$(printf '%s' "$I" | js "d['perfiles'][0]['id'] if d['perfiles'] else ''")
if [ -n "$PF" ]; then
  ANT=$(printf '%s' "$I" | js "json.dumps(d['perfiles'][0]['ocultos'])")
  ver "guarda la lista limpia (sin repetidos ni ids raros)" "$(A PUT "$M/inicio/$PF" '{"ocultos":["nucleo.nodo","nucleo.nodo","<b>","pim.ordenes"]}' | js "d['ocultos']")" "['nucleo.nodo', 'pim.ordenes']"
  ver "queda guardada" "$(A GET "$M/inicio" | js "[p['ocultos'] for p in d['perfiles'] if p['id'] == '$PF']")" "[['nucleo.nodo', 'pim.ordenes']]"
  ver "vuelve a como estaba" "$(A PUT "$M/inicio/$PF" "{\"ocultos\":$ANT}" | js "json.dumps(d['ocultos'])")" "$ANT"
else echo "  (no hay perfiles: se saltea guardar el diseño)"; fi

echo "5) Accesos fijados y usados de cada persona"
V0=$(A GET perfil)
ver "la vista trae fijados, usos y modo" "$(printf '%s' "$V0" | js "isinstance(d['vista']['fijados'], list) and isinstance(d['vista']['usos'], dict) and d['vista']['accesos_modo'] in (None, 'mios', 'todos')")" "True"
F0=$(printf '%s' "$V0" | js "json.dumps(d['vista']['fijados'])"); U0=$(printf '%s' "$V0" | js "json.dumps(d['vista']['usos'])"); M0=$(printf '%s' "$V0" | js "json.dumps(d['vista']['accesos_modo'])")
AH=$(date +%s)
V1=$(A PUT perfil "{\"fijados\":[\"preventivos\",\"preventivos\",\"<x>\",\"rpt_stock\"],\"usos\":{\"rpt_stock\":$AH,\"otro\":\"no\",\"futuro\":99999999999},\"accesos_modo\":\"cualquiera\"}")
ver "fijados sin repetidos ni ids raros" "$(printf '%s' "$V1" | js "d['vista']['fijados']")" "['preventivos', 'x', 'rpt_stock']"
ver "usos: solo números, y nunca en el futuro" "$(printf '%s' "$V1" | js "(sorted(d['vista']['usos']), d['vista']['usos']['rpt_stock'] == $AH, d['vista']['usos']['futuro'] <= $AH + 400)")" "(['futuro', 'rpt_stock'], True, True)"
ver "un modo desconocido queda en automático" "$(printf '%s' "$V1" | js "d['vista']['accesos_modo']")" "None"
ver "hasta 30 fijados" "$(A PUT perfil "{\"fijados\":[$(seq -s, 1 40 | sed 's/[0-9]*/"a&"/g')]}" | js "len(d['vista']['fijados'])")" "30"
ver "vuelve a como estaba" "$(A PUT perfil "{\"fijados\":$F0,\"usos\":$U0,\"accesos_modo\":$M0}" | js "(json.dumps(d['vista']['fijados']), json.dumps(d['vista']['accesos_modo']))")" "('$F0', '$M0')"

echo; echo "Inicio: $OK bien, $MAL mal"; [ "$MAL" = 0 ]
