<!-- SPDX-License-Identifier: CC-BY-SA-4.0 -->
# Intercambio de datos: el paquete «pim-intercambio/1»

Cómo un sistema de mantenimiento le pasa **todas** sus bases a otro, en los dos sentidos, con un solo archivo. Lo implementa el módulo `intercambio` (iProy 1.8.0, Configuración › Intercambio). El formato no es de iProy: cualquier sistema puede escribirlo y leerlo, y el código de este repositorio no sabe nada del sistema que está del otro lado.

Versión 1 del formato · 09-12-2026.

## 1. Qué es

Un único archivo `.zip` (sin ZIP64: hasta 4 GB). Trae los datos en dos formas equivalentes (MySQL comprimido y planilla), la estructura y un manifiesto que describe todo.

```
manifest.json                    índice del paquete (obligatorio)
LEEME.txt                        instrucciones para restaurarlo a mano
estructura/<base>.sql            CREATE TABLE / CREATE VIEW de la base
datos/<base>/<tabla>.sql.gz      datos de UNA tabla (gzip; puede tener varios miembros gzip concatenados)
xlsx/<base>.xlsx                 la misma base en planilla: «Índice», «Estructura» y una hoja por tabla
traduccion.json                  (opcional) cómo leer esas tablas en el modelo PIM y qué acepta de vuelta el sistema que exportó
```

`<base>` es una clave corta en minúsculas (`[a-z0-9_]{1,20}`), no el nombre real de la base. Un nodo iProy exporta dos: `nodo` (núcleo y módulos) y `pim` (Servidor PIM). Los nombres de tabla y columna cumplen `[A-Za-z0-9_$]{1,64}`.

## 2. Reglas de los archivos de datos

Están pensadas para que quien importa NO tenga que interpretar SQL.

1. Cada línea que empieza con `INSERT INTO ` es una sentencia completa (los saltos de línea de los textos van escapados como `\n`).
2. Forma fija: ``INSERT INTO `tabla` (`col1`,`col2`,…) VALUES (…),(…);`` La lista de columnas es siempre la misma dentro de un archivo y coincide con las columnas del manifiesto que tienen `en_sql: true`, en ese orden.
3. Valores admitidos, y ningún otro: `NULL` · número (`-12`, `3.50`, `1.0E+25`) · binario `0xHEX` · texto entre comillas simples con escape de barra (`\\`, `\'`, `\0`, `\n`, `\r`, `\Z`). No se usa `''` para la comilla.
4. Hasta 200 filas o unos 128 KB por sentencia.
5. Antes de los INSERT van, una por línea: dos comentarios (`-- pim-intercambio/1 …` y `-- TABLA base.tabla`), `SET NAMES utf8mb4;`, `SET FOREIGN_KEY_CHECKS = 0;`, `SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';`, `SET time_zone = '+00:00';` y el `CREATE TABLE IF NOT EXISTS …;` de la tabla en UNA línea.
6. Codificación utf8mb4. Las columnas `TIMESTAMP` están en UTC; `DATETIME` y `DATE` van tal cual están guardadas.
7. Las columnas calculadas (GENERATED) no van en el `.sql` (sí en la planilla).

Quien lee rechaza cualquier línea `INSERT` que no cumpla 2 y 3 (`ix_valores_ok` en `nodo/modulos/intercambio/formato.php`): un paquete no puede traer otra cosa que datos.

## 3. Manifiesto

```json
{
  "formato": "pim-intercambio/1",
  "generado": "2026-12-09T22:14:21Z",
  "paquete": "exp-20261209-191355-13eb0c",
  "origen": { "sistema": "SistemaOrigen", "version": "3.2", "por": "…" },
  "opciones": { "claves": false, "historial_crudo": false, "parcial": false },
  "sql": { "charset": "utf8mb4", "time_zone": "+00:00", "sql_mode": "NO_AUTO_VALUE_ON_ZERO", "una_sentencia_por_linea": true },
  "totales": { "tablas": 7, "filas": 18 },
  "bases": {
    "ot": {
      "nombre": "…", "motor": "10.11.6-MariaDB",
      "estructura": "estructura/ot.sql", "xlsx": "xlsx/ot.xlsx",
      "vistas": [],
      "omitidas": [ { "tabla": "sesion_tokens", "motivo": "…" } ],
      "tablas": {
        "pedidos": {
          "clase": "normal", "filas": 4, "clave_primaria": ["nro"],
          "archivo": "datos/ot/pedidos.sql.gz", "sha256": "…", "bytes": 512, "hoja": "pedidos",
          "columnas": [ { "nombre": "nro", "tipo": "int(11)", "nulo": false, "clave": "PRI", "defecto": null, "extra": "", "en_sql": true, "transformada": null, "motivo": null } ]
        }
      }
    }
  }
}
```

- `sha256` es el del archivo `.sql.gz` tal como está dentro del zip. Quien importa lo verifica antes de tocar nada.
- `clase`: `normal` · `pesada` (historial crudo de sensores y registros; solo viaja si se pide) · `cola` y `sensible` no viajan y figuran en `omitidas`.
- `en_sql: false` con `motivo`: la columna no viaja (clave, token, secreto o columna calculada).
- `transformada: "sha256"`: la columna es un token que además es clave primaria o única; viaja su SHA-256 recortado al largo de la columna. Sigue siendo única pero no sirve como token.

## 4. Qué no viaja nunca

Claves de ingreso, sales, tokens, secretos y claves privadas, por nombre de tabla y por nombre de columna. En un nodo iProy quedan afuera, entre otras, `nucleo_recuperacion`, `nucleo_malla_hub`, las colas (`nucleo_salida`, buzones del hub, cola de RPC) y la columna `clave_hash` de `nucleo_usuario`. Consecuencia: después de traer usuarios de otro sistema, cada persona define su clave la primera vez.

## 5. La traducción (`traduccion.json`)

El paquete lleva las tablas **tal como están en el origen**. Para que el nodo pueda trabajar con esos datos hace falta decir qué tabla es qué. Eso lo escribe **el sistema que exporta** (que es el que conoce sus tablas), y por eso el módulo no nombra a ningún otro sistema.

```json
{
  "version": 1,
  "sistema": "SistemaOrigen",
  "pasos": [
    { "destino": "servicios", "titulo": "Sectores", "tabla": "ot.sectores", "campos": { "nombre": "nombre" } },
    { "destino": "ordenes", "titulo": "Pedidos", "tabla": "ot.pedidos", "crear_faltantes": true,
      "campos": { "numero": "nro", "alta": "fecha", "estado": "situacion", "servicio": "sector", "detalle": "texto" },
      "unir": [ { "tabla": "ot.aparatos", "clave": "id", "desde": "aparato_id", "traer": { "equipo": "etiqueta" } } ],
      "valores": { "estado": { "terminado": "Finalizado", "frenado": "Atención" } },
      "filtro": { "anulado": "0" }, "fijos": { "tipo": "correctivo" } }
  ],
  "vuelta": {
    "ordenes": { "tabla": "ot.pedidos", "clave": { "nro": "numero" },
      "campos": { "situacion": "estado", "inicio": "inicio", "cierre": "fin" },
      "valores": { "situacion": { "en-ejecucion": "En curso", "finalizada": "Terminado" } } }
  }
}
```

Cada **paso** carga un destino del nodo leyendo una tabla del paquete:

| Clave | Qué dice |
|---|---|
| `destino` | `servicios`, `empresas`, `equipos`, `sistemas`, `ordenes`, `tareas_pmp`, `planes` (los del módulo `migracion`, con sus mismos campos) y `proveedores`, `insumos`, `usuarios` (propios de `intercambio`) |
| `tabla` | `<base>.<tabla>` del paquete |
| `campos` | campo del destino ← columna de la tabla. Una lista toma la primera columna con dato; `{"juntar": ["nombre", "apellido"], "con": " "}` las une |
| `unir` | trae campos de otra tabla del paquete por una clave (`desde` → `clave`) |
| `filtro` | solo las filas cuya columna vale eso |
| `fijos` | campos con un valor fijo |
| `valores` | valor del origen → valor que entiende el nodo (sin distinguir mayúsculas ni acentos). Lo que no figura pasa por las tablas de equivalencias de Configuración › Migración |
| `crear_faltantes` | crea el servicio o la empresa que la fila nombra y todavía no existe |

Un destino que el nodo no conoce no impide abrir el paquete: ese paso queda sin ofrecer. El orden de los pasos importa (primero servicios y empresas, después equipos e instalaciones, al final órdenes y preventivos).

Qué hace el nodo con cada paso:

- **Simular** no escribe nada y dice cuántos entrarían, cuántos cambiarían, los errores fila por fila y los valores sin equivalencia.
- **Cargar** es repetible: lo que ya está igual no se toca, lo que cambió en el origen se actualiza, nada se duplica.
- Servicios, empresas, equipos, instalaciones, órdenes y preventivos los carga el Servidor PIM con las mismas validaciones del módulo `migracion` (una orden con cierre anterior al alta, por ejemplo, no entra y queda en el informe).
- **Insumos** conservan el código del origen; se crean las categorías, subcategorías y marcas que falten, y la existencia se lleva al valor del origen con un comprobante de ajuste (el libro de movimientos cierra).
- **Usuarios** entran por su correo, con una clave al azar y «cambiar la clave al entrar». Los que ya existen no se tocan.

## 6. Solo lectura, tomar el control y paquete de vuelta

Lo traído queda marcado como de otro sistema y es de **solo lectura**: ese sistema sigue siendo el dueño y cada carga nueva lo actualiza. Sirve para trabajar un tiempo con los dos a la vez sin que se pisen.

Cuando el nodo pasa a ser el lugar de trabajo, el administrador **toma el control** (de las órdenes abiertas o de todas). Desde ahí se atienden y se cierran en el nodo, y una carga posterior ya no las pisa. No se puede deshacer.

El **paquete de vuelta** lleva al sistema de origen las órdenes suyas que alguien cambió en el nodo, con la tabla, las columnas y los valores que ese sistema dijo aceptar en `vuelta`. Es un paquete del mismo formato, que el otro sistema importa en modo «actualizar» por clave primaria. Las órdenes que nacieron en el nodo no van (no tienen número en el otro sistema).

## 7. Exportar el nodo

Configuración › Intercambio › Exportar arma el paquete con las bases `nodo` y `pim`, por pasos (se puede cerrar la página y seguir después). Sirve para análisis, para llevar los datos a otro sistema y como copia legible. **No reemplaza al respaldo** del lanzador: para restaurar un nodo iProy en otro equipo se usa `respaldo` / `restaurar`, que sí lleva claves y vínculos.

## 8. Entre MySQL 8 y MariaDB

Los datos son portables tal cual. La estructura puede nombrar intercalaciones que el otro motor no conoce: al crear en MariaDB se cambia `utf8mb4_0900_*` por `utf8mb4_unicode_ci`, y al crear en MySQL `utf8mb4_uca1400_*` por `utf8mb4_unicode_ci`.

## 9. Límites conocidos

- No es una foto de un único instante: cada tabla se lee por su clave primaria mientras el sistema sigue en uso. Si hace falta coherencia exacta entre tablas, exportar en un momento sin carga.
- La vuelta cubre órdenes (estado, fechas, tipo, prioridad y empresa). Insumos, preventivos y usuarios viajan en un solo sentido por ahora.
- El nodo no aplica un paquete «tabla por tabla» sobre sus propias bases: siempre pasa por la traducción y por el Servidor PIM.

## 10. API

Todo bajo `/api/m/intercambio`, solo para el administrador (capacidad `intercambio.usar`).

| Método y ruta | Qué hace |
|---|---|
| `GET /estado` | formato, bases del nodo, paquetes y sistemas que dijeron qué aceptan de vuelta |
| `POST /subir` | sube un paquete en partes (`id`, `nombre`, `b64`) |
| `POST /abrir` · `POST /verificar` | lee el manifiesto y verifica el SHA-256 de cada archivo (por pasos) |
| `GET /paquete/{id}` | qué trae y qué pasos ofrece |
| `POST /traducir` | simula o carga un paso (`paso`, `simular`, `desde`) |
| `POST /control` | toma el control de las órdenes traídas (`cuales`: `abiertas` o `todas`) |
| `POST /exportar` · `POST /paso` | exporta las bases del nodo, por pasos |
| `POST /vuelta` | arma el paquete de vuelta para un sistema |
| `GET /descargar/{id}` · `POST /quitar` | descarga o quita un paquete |

Prueba: `bash pruebas/intercambio.sh <nodo>` (68 comprobaciones con un sistema de origen inventado).
