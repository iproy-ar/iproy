#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
# iProy 1.8.1 · perfiles y roles como el sistema anterior, sobre UN nodo iniciado con los módulos stock y widgets:
#   datos sensibles (costos) ocultos a quien no tiene «datos.costos», permisos que suma o quita un perfil, empresa/área de lista
#   y «Ver como» del administrador (solo lectura).
#   bash pruebas/perfiles.sh <carpeta-nodo>
# Crea usuarios ficticios (prefijo pf) y dos perfiles de prueba; al terminar desactiva los usuarios y borra los perfiles.
set -u
D="$(cd "$1" && pwd)"; env="$(ls "$D"/data/*.env | grep -v secrets | head -1)"; P="$(basename "$env" .env | tr a-z A-Z)"
set -a; . "$env"; . "$D/data/secrets.env"; set +a; eval "PORT=\$${P}_PUERTO TOK=\$${P}_TICK_TOKEN"
R="http://127.0.0.1:$PORT"; B="$R/api"; T=$(mktemp -d)
A() { curl -s -m 60 -X "$1" -H "X-$P-Tick: $TOK" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${3:+-d "$3"} "$B/$2"; }
# U <cookie> <método> <ruta> [cuerpo] [ver-como]
U() { curl -s -m 60 -b "$T/$1" -c "$T/$1" -X "$2" -H 'X-Nucleo: 1' -H 'Content-Type: application/json' ${5:+-H "X-Ver-Como: $5"} ${4:+-d "$4"} "$B/$3"; }
UH() { curl -s -m 60 -D - -o /dev/null -b "$T/$1" -c "$T/$1" -X "$2" -H 'X-Nucleo: 1' "$B/$3"; }
OK=0; MAL=0; ver() { if [[ "$2" == *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:400}"; MAL=$((MAL+1)); fi; }
no()  { if [[ "$2" != *"$3"* ]]; then echo "  ✔ $1"; OK=$((OK+1)); else echo "  ✘ $1 → ${2:0:400}"; MAL=$((MAL+1)); fi; }
S=$RANDOM; CL="Pf-$(head -c 30 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 16)"; PF="pf_panol_$S"; PB="pf_srv_$S"
alta() { A POST nucleo/usuario "{\"usuario\":\"pf$1$S\",\"nombre\":\"Prueba $1\",\"rol\":\"$2\",\"clave\":\"$CL\"${3:+,\"organizacion\":\"$3\"}}" >/dev/null
         U "$1" POST sesion "{\"usuario\":\"pf$1$S\",\"clave\":\"$CL\"}" >/dev/null; }
limpiar() { for x in ad gm ci ej so; do A PUT "usuarios/pf$x$S" '{"activo":0,"cap_extra":[],"cap_bloqueadas":[],"perfil":""}' >/dev/null; done
            A POST "m/widgets/perfiles/$PF/borrar" >/dev/null; A POST "m/widgets/perfiles/$PB/borrar" >/dev/null; }
trap limpiar EXIT

alta ad AD; alta gm GM; alta ci CI; alta ej EJ "EMP-PF$S"; alta so SO
COD=$(A POST m/stock/insumos '{"categoria":"ELE","subcategoria":"ELE-CAB","descripcion":"Cable prueba perfiles '"$S"'","unidad":"m","minimo":50,"precio":1234.5,"existencia_inicial":10}' | python3 -c "import sys,json; print(json.load(sys.stdin)['insumo']['id'])")
A POST m/stock/movimientos "{\"tipo\":\"egreso\",\"motivo\":\"CONSUMO\",\"lineas\":[{\"insumo\":$COD,\"cantidad\":2}]}" >/dev/null

echo "1) Costos: los ve el gestor, no la consulta"
ver "el gestor ve el precio del insumo" "$(U gm GET "m/stock/insumos/$COD")" '"precio":'
G=$(U ci GET "m/stock/insumos/$COD")
ver "la consulta ve el insumo y su existencia" "$G" '"existencia":'
no  "…pero sin el precio" "$G" '"precio"'
ver "la respuesta avisa cuántos campos se ocultaron" "$(UH ci GET "m/stock/insumos/$COD")" 'X-Nucleo-Ocultos'
no  "resumen del pañol sin el valor del stock" "$(U ci GET m/stock/resumen)" '"valor"'
G=$(U ci GET m/stock/analitica); no "reposición sin precio" "$G" '"precio"'; no "…ni valor anual" "$G" '"valor12"'; no "…ni valor a reponer" "$G" '"valor_reponer"'
ver "tendencias en valor → se responden en cantidades" "$(U ci GET 'm/stock/tendencias?metrica=valor')" '"metrica":"cant"'
ver "el gestor sí pide tendencias en valor" "$(U gm GET 'm/stock/tendencias?metrica=valor')" '"metrica":"valor"'
G=$(U ci GET m/stock/reportes/graficos); no "gráficos sin importes" "$G" '"importe"'; no "…ni ingresos en dinero" "$G" '"kpis":{"ingresos"'; ver "…y lo dicen" "$G" '"sin_costos":true'
G=$(U ci GET m/stock/reportes/inventario); no "reporte de inventario sin columna Precio" "$G" '"Precio"'; no "…ni Valor" "$G" '"Valor"'; ver "…pero con el stock" "$G" '"Stock"'
ver "la sesión dice qué está oculto" "$(U ci GET sesion)" '"ocultos":["datos.costos"]'
ver "al gestor no le oculta nada" "$(U gm GET sesion)" '"ocultos":[]'
ver "un técnico sin costos no carga precios" "$(U ej POST m/stock/movimientos "{\"tipo\":\"ingreso\",\"origen\":\"COMPRA\",\"lineas\":[{\"insumo\":$COD,\"cantidad\":1,\"precio\":99}]}")" 'datos-sensibles'
ver "…pero sí el ingreso sin precio" "$(U ej POST m/stock/movimientos "{\"tipo\":\"ingreso\",\"origen\":\"COMPRA\",\"lineas\":[{\"insumo\":$COD,\"cantidad\":1}]}")" '"ok":true'
ver "…y el precio del insumo no cambió" "$(U gm GET "m/stock/insumos/$COD")" '"precio":"1234.50"'
ver "«datos.costos» figura entre las capacidades del nodo" "$(A GET 'proc/capacidades')" '"datos.costos"'

echo "2) Perfiles que suman o quitan permisos"
ver "crear perfil «Pañol» que suma costos y movimientos" "$(A POST m/widgets/perfiles "{\"id\":\"$PF\",\"nombre\":\"Pañol $S\",\"widgets\":[],\"cap_extra\":[\"datos.costos\",\"stock.mover\"]}")" '"ok":true'
ver "un perfil no regala funciones del administrador" "$(A PUT "m/widgets/perfiles/$PF" '{"cap_extra":["usuarios.admin"]}')" 'depende del rol'
ver "asignar el perfil desde Usuarios" "$(A PUT "usuarios/pfci$S" "{\"perfil\":\"$PF\"}")" "\"perfil\":\"$PF\""
ver "con el perfil, la consulta ve el precio" "$(U ci GET "m/stock/insumos/$COD")" '"precio":'
ver "…y puede mover stock" "$(U ci GET sesion)" '"stock.mover"'
ver "la sesión trae el perfil" "$(U ci GET sesion)" "\"perfil\":{\"id\":\"$PF\""
A PUT "usuarios/pfci$S" '{"cap_bloqueadas":["datos.costos"]}' >/dev/null
no  "lo propio de la persona gana al perfil (bloqueo)" "$(U ci GET "m/stock/insumos/$COD")" '"precio"'
A PUT "usuarios/pfci$S" '{"cap_bloqueadas":[]}' >/dev/null
ver "perfil «Servicio» que quita el stock" "$(A POST m/widgets/perfiles "{\"id\":\"$PB\",\"nombre\":\"Servicio $S\",\"widgets\":[],\"cap_bloqueadas\":[\"stock.ver\",\"datos.costos\"]}")" '"ok":true'
A PUT "usuarios/pfgm$S" "{\"perfil\":\"$PB\"}" >/dev/null
ver "el gestor con perfil Servicio ya no entra al pañol" "$(U gm GET m/stock/insumos)" '"ok":false'
ver "…ni ve costos en ningún lado" "$(U gm GET sesion)" '"ocultos":["datos.costos"]'
A PUT "usuarios/pfgm$S" '{"perfil":""}' >/dev/null
ver "sin perfil vuelve a lo de su rol" "$(U gm GET m/stock/insumos)" '"precio"'
ver "al administrador un perfil no le quita nada" "$(A PUT "usuarios/pfad$S" "{\"perfil\":\"$PB\"}" >/dev/null; U ad GET m/stock/insumos)" '"precio"'
A PUT "usuarios/pfad$S" '{"perfil":""}' >/dev/null
G=$(A GET usuarios); ver "Usuarios trae los perfiles para elegir" "$G" "\"id\":\"$PF\""; ver "…y las empresas/áreas" "$G" "EMP-PF$S"; ver "…y el perfil de cada uno" "$G" "\"perfil\":\"$PF\""

echo "3) Ver como (solo lectura, solo el administrador)"
G=$(U ad GET sesion '' "u:pfci$S")
ver "el admin ve la sesión como la consulta" "$G" "\"usuario\":\"pfci$S\""; ver "…con su perfil" "$G" "\"perfil\":{\"id\":\"$PF\""; ver "…y quién mira" "$G" "\"real\":{\"usuario\":\"pfad$S\""
ver "como la persona: lo que ella ve (con su perfil, el precio)" "$(U ad GET "m/stock/insumos/$COD" '' "u:pfci$S")" '"precio"'
no  "como un rol Consulta sin perfil: sin precio" "$(U ad GET "m/stock/insumos/$COD" '' 'r:CI')" '"precio"'
ver "como perfil Pañol + rol Consulta: con precio" "$(U ad GET "m/stock/insumos/$COD" '' "p:$PF;r:CI")" '"precio"'
ver "como Solicitante: no entra al pañol" "$(U ad GET m/stock/insumos '' 'r:SO')" '"ok":false'
ver "como el técnico: su empresa" "$(U ad GET sesion '' "u:pfej$S")" "\"organizacion\":\"EMP-PF$S\""
ver "no deja guardar nada" "$(U ad POST m/stock/movimientos "{\"tipo\":\"egreso\",\"motivo\":\"CONSUMO\",\"lineas\":[{\"insumo\":$COD,\"cantidad\":1}]}" "u:pfgm$S")" '"codigo":"ver-como"'
ver "…ni cambiar usuarios" "$(U ad PUT "usuarios/pfso$S" '{"nombre":"x"}' 'r:AD')" '"codigo":"ver-como"'
ver "persona inexistente → 404" "$(U ad GET sesion '' 'u:no-existe-pf')" 'no existe el usuario'
ver "perfil inexistente → 404" "$(U ad GET sesion '' 'p:no_existe')" 'no existe el perfil'
ver "opciones de Ver como para el admin" "$(U ad GET ver-como/opciones)" '"perfiles"'
ver "…también mientras mira como otro" "$(U ad GET ver-como/opciones '' "u:pfci$S")" '"usuarios"'
ver "un no administrador no puede pedirlas" "$(U gm GET ver-como/opciones)" '"ok":false'
G=$(U gm GET sesion '' "u:pfad$S"); ver "a un no administrador la cabecera no le sirve" "$G" "\"usuario\":\"pfgm$S\""; ver "…queda como él mismo" "$G" '"ver_como":null'
ver "queda en el diario firmado, a nombre del admin" "$(A GET 'proc/diario?n=40')" 'usuario.ver_como'
echo; echo "perfiles: $OK bien, $MAL mal"; [[ $MAL -eq 0 ]]
