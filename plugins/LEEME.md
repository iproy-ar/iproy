# Plugins de iProy

iProy sigue el estándar PIM: su núcleo es el mantenimiento del **equipamiento médico y de las instalaciones y edificios hospitalarios**.
Lo que no es de ese núcleo (por ejemplo, Servicios Generales) no se programa dentro de iProy: se suma como **plugin**, desde un archivo
`.zip` aparte, igual que en WordPress.

Un plugin es un módulo de iProy (mismo `modulo.json`, mismas rutas, interfaz, tareas y migraciones) que:

- se sube desde **Sistema › Plugins** (solo el administrador), se **revisa sin ejecutarlo**, se instala y queda **desactivado** hasta que el
  administrador lo activa;
- vive en `data/plugins/<id>/`, fuera del código: una actualización de iProy **no lo borra**;
- al activarse aparece en el menú con sus pantallas, y sus accesos se reparten por perfil como cualquier otro.

## Estructura del .zip

```
servicios_generales/          ← una sola carpeta (o los archivos directamente en la raíz del .zip)
  modulo.json                 ← obligatorio: el manifiesto
  lib.php                     ← funciones del plugin (namespace Plugins\ServiciosGenerales)
  rutas.php                   ← su API: queda en /api/m/<id>/…
  ui.js                       ← sus pantallas: Nucleo.pestana({...}) las pone en el menú
  sql/001_nombre.sql          ← migraciones, numeradas; corren una sola vez al activar
  LEEME.md
```

## modulo.json

```json
{
  "tipo": "plugin",
  "id": "servicios_generales",
  "nombre": "Servicios generales",
  "version": "1.0.0",
  "autor": "Quién lo hizo",
  "abi": 1,
  "nucleo": ">=1.8.1 <2.0",
  "estabilidad": "pruebas",
  "licencia": "AGPL-3.0-or-later",
  "descripcion": "Qué hace.",
  "tablas": "sg_",
  "lib": "lib.php",
  "rutas": "rutas.php",
  "ui": { "script": "ui.js", "orden": 60, "grupo": { "id": "servgen", "nombre": "Servicios generales", "color": "#00838f" } },
  "capacidades": { "servicios_generales.pedir": ["GM", "EJ", "SO"], "servicios_generales.gestionar": [] },
  "concedibles": ["servicios_generales.gestionar"],
  "config_defecto": {}
}
```

`ui.grupo` es opcional: crea un grupo propio en el menú. Sin él, las pantallas van al grupo que indiquen (`mant`, `panol`, `plan`, `moni`,
`red`, `adm`) o a «Otros módulos». Una capacidad con lista de roles vacía la tiene solo el administrador; si además figura en
`concedibles`, el administrador puede darla por perfil.

## Condiciones (con una sola que falle, no se instala)

1. Un `.zip` de hasta 4 MB (16 MB descomprimido, 2 MB por archivo, 300 archivos), sin contraseña y sin enlaces simbólicos.
2. `modulo.json` en la raíz o dentro de **una** sola carpeta; nada fuera de ella; un plugin por archivo.
3. Nombres simples (letras, números, punto, guion, guion bajo), sin archivos ocultos ni `..`.
4. Solo estos tipos: `php js json sql css md txt csv png jpg jpeg webp svg` (y LICENSE, LEEME, README, CHANGELOG sin extensión).
5. Manifiesto con `"tipo": "plugin"`, `id`, `nombre`, `descripcion`, `autor`, `version` x.y.z, `abi`, `nucleo`, `licencia` SPDX.
6. El `id` no puede ser el de un módulo de fábrica ni uno reservado.
7. Las capacidades empiezan con `<id>.` y nombran roles que existen: un plugin no cambia los permisos del núcleo.
8. El PHP no tiene errores de sintaxis, declara sus funciones en `namespace Plugins\<IdEnCamello>`, incluye otros archivos solo con
   `__DIR__ . '/archivo.php'` y no trae `eval`, comandos del sistema (`exec`, `shell_exec`, `system`, `proc_open`, acentos graves…) ni HTML suelto.
9. Las migraciones se llaman `sql/NNN_nombre.sql` y solo tocan tablas con el prefijo declarado en `"tablas"`, que no puede ser de otro
   módulo o plugin. No se admiten GRANT, usuarios, otras bases, vistas, disparadores ni procedimientos.
10. Los archivos que nombra el manifiesto existen; los SVG no traen scripts; las imágenes son imágenes.

En `ui.js`: los accesos (`Nucleo.pestana`) llevan un `id` propio —si ya existe uno igual, el del plugin se ignora— y los eventos se enganchan
con `addEventListener` (la política de seguridad de la app no ejecuta `onclick="…"` escrito en el HTML).

## Qué NO es esto

Las condiciones son una valla contra errores y abusos evidentes, **no un aislamiento**: un plugin activo ejecuta PHP en el nodo con los
mismos permisos que iProy y su `ui.js` corre en la sesión de quien lo usa. Se instalan solo plugins de alguien en quien la institución
confía. Para eso la revisión muestra el **SHA-256** del archivo (se compara con el que publica el autor) y cada instalación, actualización,
rechazo y retiro queda en el **diario firmado**. Con `IPROY_PLUGINS_WEB=no` en `data/iproy.env` se apaga la instalación desde la pantalla.

## Actualizar y quitar

- Subir un `.zip` con una versión mayor **actualiza**: conserva el estado y los datos, corre las migraciones nuevas y guarda la versión
  anterior en `data/plugins/.<id>.anterior/`.
- **Quitar** exige desactivarlo antes. Se aparta el código a `data/plugins/.quitados/`; sus tablas y su configuración quedan en la base,
  así que si se vuelve a instalar sigue donde estaba.
- El respaldo de la base no incluye `data/plugins/`: conviene guardar los `.zip` instalados.

## Armar el .zip

```
cd plugins && zip -r servicios_generales-1.0.0.zip servicios_generales
```

`plugins/servicios_generales/` es el plugin de ejemplo (y el primero real): «Req. Serv. Generales» y «Gestión Serv. Generales».
