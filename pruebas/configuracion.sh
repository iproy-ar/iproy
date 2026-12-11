#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
# Prueba de Configuración (iProy 1.8.1 parte 20) sobre UN nodo iniciado con pim, reportes, auditoria, requerimientos, notificaciones,
# paneles y widgets: Empresas (núcleo), Correos de servicios (requerimientos 1.5.0 + notificaciones 1.2.0) y Permisos por perfil (paneles 2.2.0).
#   bash pruebas/configuracion.sh <carpeta-nodo>
# Crea usuarios ficticios (prefijo cf), un perfil, dos áreas de paneles con un panel cada una, una regla de aviso y una solicitud de prueba. Al terminar desactiva
# los usuarios y borra el perfil, las áreas, los paneles y la regla; los correos de servicios vuelven a como estaban. Lo que NO se puede borrar y queda:
# la empresa de prueba «CF-<n>» (queda como histórica, sin áreas de auditoría) y la solicitud de prueba en el Servidor PIM.
set -u
D="$(cd "$1" && pwd)"; env="$(ls "$D"/data/*.env | grep -v secrets | head -1)"; P="$(basename "$env" .env | tr a-z A-Z)"
set -a; . "$env"; . "$D/data/secrets.env"; set +a; eval "PORT=\$${P}_PUERTO TOK=\$${P}_TICK_TOKEN"
B="http://127.0.0.1:$PORT/api"; T=$(mktemp -d)
A() { curl -s -m 90 -X "$1" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "$B/$2"; }
AC() { curl -s -o /dev/null -w '%{http_code}' -m 90 -X "$1" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "$B/$2"; }
# U <cookie> <método> <ruta> [cuerpo]   ·   UC: lo mismo, pero devuelve el código HTTP
U() { curl -s -m 90 -b "$T/$1" -c "$T/$1" -X "$2" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${4:+-d "$4"} "$B/$3"; }
UC() { curl -s -o /dev/null -w '%{http_code}' -m 90 -b "$T/$1" -c "$T/$1" -X "$2" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${4:+-d "$4"} "$B/$3"; }
OK=0; MAL=0; ver() { if [[ "$2" == *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:400}"; MAL=$((MAL+1)); fi; }
js() { python3 -c "import sys,json; d=json.load(sys.stdin); print($1)" 2>/dev/null; }
S=$RANDOM; CL="Cf-$(head -c 30 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 16)"; EMP="CF-$S"; PF="cf_perfil_$S"; ORG="CF-AREA-$S"
AA=""; AB=""; RG=""; LOC=""; DEF0=""; COR0=""
limpiar() {
  for x in ad so ci; do A PUT "usuarios/cf$x$S" '{"activo":0,"perfil":""}' >/dev/null; done
  A PUT "m/requerimientos/usuarios/cfso$S/servicio" '{"local_id":"","local_nombre":""}' >/dev/null
  for x in ${PA:-} ${PB:-}; do A POST "m/paneles/paneles/$x/borrar" '{}' >/dev/null; done
  [[ -n "$AA" ]] && A POST "m/paneles/areas/$AA/borrar" '{}' >/dev/null; [[ -n "$AB" ]] && A POST "m/paneles/areas/$AB/borrar" '{}' >/dev/null
  [[ -n "$RG" ]] && A POST "m/notificaciones/reglas/$RG/borrar" '{}' >/dev/null
  if [[ -n "$LOC" ]]; then A PUT "m/requerimientos/correos/$LOC" "{\"email\":\"$COR0\",\"servicio\":\"${SRV:-servicio}\"}" >/dev/null; A PUT "m/requerimientos/correos/%2A" "{\"email\":\"$DEF0\"}" >/dev/null; fi
  A POST "m/widgets/perfiles/$PF/borrar" >/dev/null
  rm -rf "$T"; }
trap limpiar EXIT
alta() { A POST nucleo/usuario "{\"usuario\":\"cf$1$S\",\"nombre\":\"Prueba cf $1\",\"rol\":\"$2\",\"clave\":\"$CL\"${3:+,\"organizacion\":\"$3\"}${4:+,\"email\":\"$4\"}}" >/dev/null
         U "$1" POST sesion "{\"usuario\":\"cf$1$S\",\"clave\":\"$CL\"}" >/dev/null; }
alta ad AD; alta so SO "$ORG" "cfso$S@prueba.invalid"; alta ci CI

echo "1) Empresas (núcleo): el directorio PIM con rubro, orden, notas y áreas de auditoría"
ver "sin confirmar la contraseña, Configuración no abre (428)" "$(UC ad GET config/empresas)" '428'
U ad POST sesion/config "{\"clave\":\"$CL\"}" >/dev/null
R=$(U ad GET config/empresas)
ver "la lista trae su forma" "$(printf '%s' "$R" | js "sorted(k for k in d if k != 'ok')")" "['ambitos_abiertos', 'ambitos_def', 'con_ordenes', 'empresas', 'rubros', 'sin_registrar']"
ver "las áreas de auditoría son los dos paneles" "$(printf '%s' "$R" | js "sorted(d['ambitos_def'])")" "['equipo', 'instalacion']"
ver "avisa de la empresa que usa un usuario y no está en el directorio" "$(printf '%s' "$R" | js "[x['usuarios'] for x in d['sin_registrar'] if x['codigo'] == '$ORG']")" '[1]'
ver "código con espacios → 422" "$(UC ad POST config/empresas '{"codigo":"con espacio","nombre":"x"}')" '422'
R=$(U ad POST config/empresas "{\"codigo\":\"$EMP\",\"nombre\":\"Empresa de prueba $S\",\"rubro\":\"Ascensores\",\"orden\":7,\"notas\":\"Contrato 12\",\"ambitos\":[\"instalacion\"],\"activa\":true}")
E() { printf '%s' "$1" | js "[(e['nombre'], e['rubro'], e['orden'], e['notas'], e['ambitos'], e['activa'], e['tipo']) for e in d['empresas'] if e['codigo'] == '$EMP']"; }
ver "alta: queda con sus datos" "$(E "$R")" "[('Empresa de prueba $S', 'Ascensores', 7, 'Contrato 12', ['instalacion'], True, 'empresa')]"
ID=$(printf '%s' "$R" | js "[e['id'] for e in d['empresas'] if e['codigo'] == '$EMP'][0]")
ver "la Organization existe en el Servidor PIM" "$(A GET "pim/Organization/$ID" | js "(d['name'], d['active'])")" "('Empresa de prueba $S', True)"
ver "el panel «Auditoría Mant» la tiene entre sus empresas" "$(A GET m/auditoria/areas/instalacion | js "'$ID' in d['empresas']")" 'True'
ver "repetir el código → 409" "$(UC ad POST config/empresas "{\"codigo\":\"$EMP\",\"nombre\":\"otra\"}")" '409'
ver "guardar lo mismo no cambia nada" "$(U ad PUT "config/empresas/$EMP" '{"rubro":"Ascensores","orden":7}' | js "d['mensaje']")" 'Sin cambios.'
R=$(U ad PUT "config/empresas/$EMP" "{\"nombre\":\"Empresa $S (ex)\",\"activa\":false,\"ambitos\":[\"instalacion\",\"equipo\"]}")
ver "cambio: nombre, histórica y dos áreas; lo demás se conserva" "$(E "$R")" "[('Empresa $S (ex)', 'Ascensores', 7, 'Contrato 12', ['instalacion', 'equipo'], False, 'empresa')]"
ver "el cambio llegó al Servidor PIM" "$(A GET "pim/Organization/$ID" | js "(d['name'], d['active'])")" "('Empresa $S (ex)', False)"
ver "la lista corta (para los desplegables) la da como inactiva" "$(U ci GET empresas | js "[e['activa'] for e in d['empresas'] if e['codigo'] == '$EMP']")" '[False]'
ver "una histórica no se ofrece al elegir la empresa de un usuario" "$(A GET usuarios | js "[o for o in d['organizaciones'] if o['codigo'] == '$EMP']")" '[]'
ver "el historial tiene el alta y el cambio" "$(U ad GET "config/empresas/historial?codigo=$EMP" | js "[(x['accion'], x['por']) for x in d['historial']]")" "[('cambio', 'cfad$S'), ('alta', 'cfad$S')]"
R=$(U ad PUT "config/empresas/$EMP" '{"ambitos":[]}')
ver "quitar las áreas de auditoría" "$(E "$R" | grep -c "\[\], False") $(A GET m/auditoria/areas/equipo | js "'$ID' in d['empresas']")" '1 False'
ver "empresa inexistente → 404" "$(UC ad PUT "config/empresas/NO-EXISTE-$S" '{"nombre":"x"}')" '404'
ver "un usuario común no entra a Configuración › Empresas (403)" "$(UC ci GET config/empresas) $(UC ci POST config/empresas '{"codigo":"XX-1","nombre":"x"}')" '403 403'

echo "2) Correos de servicios (requerimientos) y el destinatario {servicio} (notificaciones)"
R=$(A GET m/requerimientos/correos)
ver "la lista trae su forma" "$(printf '%s' "$R" | js "(sorted(k for k in d if k != 'ok'), sorted(d['filas'][0]))")" "(['avisa', 'defecto', 'filas'], ['automatico', 'baja', 'codigo', 'email', 'local_id', 'modificado', 'modificado_por', 'origen', 'servicio', 'usuarios'])"
DEF0=$(printf '%s' "$R" | js "d['defecto']")
LOC=$(printf '%s' "$R" | js "[f['local_id'] for f in d['filas'] if not f['baja'] and f['usuarios'] == 0][0]"); SRV=$(printf '%s' "$R" | js "[f['servicio'] for f in d['filas'] if f['local_id'] == '$LOC'][0]")
COR0=$(printf '%s' "$R" | js "[f['email'] if f['origen'] == 'configurado' else '' for f in d['filas'] if f['local_id'] == '$LOC'][0]")
F() { A GET m/requerimientos/correos | js "[(f['email'], f['origen']) for f in d['filas'] if f['local_id'] == '$LOC']"; }
A PUT "m/requerimientos/correos/$LOC" '{"email":""}' >/dev/null; A PUT "m/requerimientos/correos/%2A" '{"email":""}' >/dev/null
ver "sin nada cargado, el servicio no tiene correo" "$(F)" "[('', 'ninguno')]"
ver "correo inválido → 422" "$(AC PUT "m/requerimientos/correos/$LOC" "{\"email\":\"no-es-correo\",\"servicio\":\"$SRV\"}")" '422'
ver "correo por defecto" "$(A PUT "m/requerimientos/correos/%2A" "{\"email\":\"Defecto$S@prueba.invalid\"}" | js "(d['email'], d['origen'])") $(F)" "('defecto$S@prueba.invalid', 'defecto') [('defecto$S@prueba.invalid', 'defecto')]"
A PUT "m/requerimientos/usuarios/cfso$S/servicio" "{\"local_id\":\"$LOC\",\"local_nombre\":\"$SRV\"}" >/dev/null
ver "con un usuario del servicio que tiene correo, se deduce de él" "$(F)" "[('cfso$S@prueba.invalid', 'usuarios')]"
ver "cargado acá gana" "$(A PUT "m/requerimientos/correos/$LOC" "{\"email\":\"servicio$S@prueba.invalid\",\"servicio\":\"$SRV\"}" | js "(d['email'], d['origen'])")" "('servicio$S@prueba.invalid', 'configurado')"
ver "y muestra cuál sería el automático" "$(A GET m/requerimientos/correos | js "[f['automatico'] for f in d['filas'] if f['local_id'] == '$LOC']")" "['cfso$S@prueba.invalid']"
ver "{servicio} solo vale para el canal correo" "$(AC POST m/notificaciones/reglas "{\"nombre\":\"CF-$S tg\",\"tema\":\"pim/ServiceRequest/create\",\"canal\":\"telegram\",\"destino\":\"{servicio}\"}")" '422'
OTRAS=$(A GET m/notificaciones/reglas | python3 -c "import sys,json; print(' '.join(str(r['id']) for r in json.load(sys.stdin)['reglas'] if r['activa']))" 2>/dev/null)
A POST tareas/pim:vigia/ejecutar >/dev/null; A POST nucleo/tick >/dev/null
RG=$(A POST m/notificaciones/reglas "{\"nombre\":\"CF-$S al servicio\",\"tema\":\"pim/ServiceRequest/create\",\"canal\":\"correo\",\"destino\":\"{servicio}, jefe$S@prueba.invalid\"}" | js "d['regla']['id']")
ver "la regla con {servicio} se acepta" "$RG" "$RG"; [[ -z "$RG" ]] && RG=""
ver "la pantalla sabe que ya hay una regla que avisa al servicio" "$(A GET m/requerimientos/correos | js "d['avisa']")" 'True'
A POST pim/ServiceRequest "{\"resourceType\":\"ServiceRequest\",\"status\":\"active\",\"intent\":\"order\",\"subject\":{\"reference\":\"Location/$LOC\",\"display\":\"$SRV\"},\"code\":{\"text\":\"Prueba CF $S\"},\"note\":[{\"text\":\"Pedido de prueba de configuración\"}]}" >/dev/null
sleep 1; A POST tareas/pim:vigia/ejecutar >/dev/null; A POST nucleo/tick >/dev/null; A POST nucleo/tick >/dev/null
ver "una solicitud del servicio avisa a su correo y a los demás destinatarios" "$(A GET "m/notificaciones/envios?regla=$RG" | js "sorted(e['destino'] for e in d['envios'])")" "['jefe$S@prueba.invalid', 'servicio$S@prueba.invalid']"
ver "quitar el correo cargado vuelve al automático" "$(A PUT "m/requerimientos/correos/$LOC" '{"email":""}' | js "(d['email'], d['origen'])")" "('cfso$S@prueba.invalid', 'usuarios')"
ver "un usuario común no ve ni cambia los correos (403)" "$(UC ci GET m/requerimientos/correos) $(UC ci PUT "m/requerimientos/correos/$LOC" '{"email":"a@b.invalid","servicio":"x"}')" '403 403'

echo "3) Paneles IoT: permisos por perfil (la matriz)"
A POST m/widgets/perfiles "{\"id\":\"$PF\",\"nombre\":\"Perfil cf $S\",\"widgets\":[\"paneles\"]}" >/dev/null
A PUT "usuarios/cfci$S" "{\"perfil\":\"$PF\"}" >/dev/null; A PUT "usuarios/cfso$S" "{\"perfil\":\"$PF\"}" >/dev/null
AA=$(A POST m/paneles/areas "{\"clave\":\"cfa$S\",\"nombre\":\"Área A cf $S\"}" | js "d['area']['id']"); AB=$(A POST m/paneles/areas "{\"clave\":\"cfb$S\",\"nombre\":\"Área B cf $S\"}" | js "d['area']['id']")
PA=$(A POST m/paneles/paneles "{\"nombre\":\"Panel A cf $S\",\"area\":\"cfa$S\"}" | js "d['panel']['id']"); PB=$(A POST m/paneles/paneles "{\"nombre\":\"Panel B cf $S\",\"area\":\"cfb$S\"}" | js "d['panel']['id']")
R=$(A GET m/paneles/permisos)
ver "la matriz trae su forma" "$(printf '%s' "$R" | js "sorted(k for k in d if k != 'ok')")" "['areas', 'con_perfiles', 'filas', 'perfiles', 'usuarios']"
ver "un área nueva está abierta a todos" "$(printf '%s' "$R" | js "[(a['abierta'], a['otras']) for a in d['areas'] if a['id'] in ($AA, $AB)]")" '[(True, 0), (True, 0)]'
ver "el perfil figura con su acceso a Paneles IoT y sus usuarios por empresa" "$(printf '%s' "$R" | js "([p['tiene_paneles'] for p in d['perfiles'] if p['id'] == '$PF'], sorted((u['organizacion'], u['n']) for u in d['usuarios'] if u['perfil'] == '$PF'))")" "([True], [('', 1), ('$ORG', 1)])"
OTRASAB=$(printf '%s' "$R" | js "','.join(str(a['id']) for a in d['areas'] if a['abierta'] and a['id'] not in ($AA, $AB))")
FILAS0=$(printf '%s' "$R" | python3 -c "import sys,json; print(json.dumps(json.load(sys.stdin)['filas']))")
G() { A PUT m/paneles/permisos "{\"filas\":$(python3 -c "import json,sys; print(json.dumps(json.loads(sys.argv[1]) + json.loads(sys.argv[2])))" "$FILAS0" "$1"),\"abiertas\":[$2${OTRASAB:+${2:+,}$OTRASAB}]}"; }
RA() { A GET m/paneles/areas | js "[a['reglas'] for a in d['areas'] if a['id'] == $1][0]"; }
R=$(G "[{\"perfil\":\"$PF\",\"organizacion\":\"\",\"areas\":[$AA]}]" "$AB")
ver "marcar una celda escribe la regla del perfil en esa área y deja la otra abierta" "$(printf '%s' "$R" | js "d['cambiadas']") $(RA "$AA") $(RA "$AB")" "1 [{'perfil': '$PF'}] []"
ver "guardar lo mismo no cambia nada" "$(G "[{\"perfil\":\"$PF\",\"organizacion\":\"\",\"areas\":[$AA]}]" "$AB" | js "d['cambiadas']")" '0'
ver "con perfil: el usuario ve el área A" "$(U ci GET m/paneles/portada | js "sorted(a['clave'] for a in d['areas'] if a['clave'] in ('cfa$S', 'cfb$S'))")" "['cfa$S', 'cfb$S']"
R=$(G "[{\"perfil\":\"$PF\",\"organizacion\":\"$ORG\",\"areas\":[$AA]}]" "$AB")
ver "fila por perfil y empresa: regla con las dos condiciones" "$(RA "$AA")" "[{'perfil': '$PF', 'organizacion': '$ORG'}]"
ver "el del perfil sin esa empresa ya no ve el área A" "$(U ci GET m/paneles/portada | js "sorted(a['clave'] for a in d['areas'] if a['clave'] in ('cfa$S', 'cfb$S'))")" "['cfb$S']"
A PUT "m/paneles/areas/$AA" "{\"reglas\":[{\"perfil\":\"$PF\",\"organizacion\":\"$ORG\"},{\"rol\":\"GM\"}]}" >/dev/null
ver "una regla por rol no entra en la matriz: se cuenta aparte" "$(A GET m/paneles/permisos | js "[(a['abierta'], a['otras']) for a in d['areas'] if a['id'] == $AA]")" '[(False, 1)]'
G "[]" "$AB" >/dev/null
ver "sacar la fila conserva la regla por rol" "$(RA "$AA")" "[{'rol': 'GM'}]"
A PUT "m/paneles/areas/$AA" '{"reglas":[]}' >/dev/null; G "[]" "$AB" >/dev/null
ver "«solo marcados» sin nadie marcado: queda cerrada (regla del administrador), no abierta a todos" "$(RA "$AA") $(A GET m/paneles/permisos | js "[(a['abierta'], a['otras']) for a in d['areas'] if a['id'] == $AA]")" "[{'rol': 'AD'}] [(False, 0)]"
ver "cerrada: el usuario común no la ve" "$(U ci GET m/paneles/portada | js "[a['clave'] for a in d['areas'] if a['clave'] == 'cfa$S']")" '[]'
G "[]" "$AA,$AB" >/dev/null
ver "«la ven todos» borra las reglas" "$(RA "$AA")" '[]'
ver "perfil desconocido → 422" "$(AC PUT m/paneles/permisos '{"filas":[{"perfil":"no-existe","areas":[]}]}')" '422'
ver "área desconocida → 422" "$(AC PUT m/paneles/permisos "{\"filas\":[{\"perfil\":\"$PF\",\"areas\":[99999999]}]}")" '422'
ver "fila repetida → 422" "$(AC PUT m/paneles/permisos "{\"filas\":[{\"perfil\":\"$PF\",\"areas\":[]},{\"perfil\":\"$PF\",\"areas\":[]}]}")" '422'
ver "los cambios quedan en el diario" "$(A GET 'proc/diario?n=60')" 'panel.area.permisos'
ver "un usuario común no ve ni cambia la matriz (403)" "$(UC ci GET m/paneles/permisos) $(UC ci PUT m/paneles/permisos '{"filas":[]}')" '403 403'

echo; echo "Resultado: $OK bien, $MAL mal"; [[ $MAL -eq 0 ]]
