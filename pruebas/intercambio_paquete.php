<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
/**
 * Apoyo de pruebas/intercambio.sh: arma un paquete «pim-intercambio/1» de un sistema de origen inventado, con el mismo motor del
 * módulo (formato.php), a partir de una base temporal, y le agrega su traduccion.json.
 *   php intercambio_paquete.php <socket> <clave-root> <base> <carpeta-de-trabajo> <traduccion.json> <nombre-del-sistema> → imprime la ruta del .zip
 */
declare(strict_types=1);
[, $sock, $clave, $base, $dir, $trad, $sistema] = $argv;
putenv('IPROY_IX_DIR=' . $dir);
require dirname(__DIR__) . '/nodo/modulos/intercambio/formato.php';
use function Modulos\Intercambio\{ix_exp_iniciar, ix_exp_paso, ix_ruta};
$GLOBALS['ix_sistema'] = $sistema; $GLOBALS['ix_version'] = '3.2';
$con = fn() => ['ot' => new PDO("mysql:unix_socket={$sock};dbname={$base};charset=utf8mb4", 'root', $clave, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false])];
$id = ix_exp_iniciar($con(), ['etiqueta' => 'prueba'], 'prueba');
mkdir(ix_ruta($id) . '/p', 0700, true); copy($trad, ix_ruta($id) . '/p/traduccion.json');
do { $r = ix_exp_paso($id, $con(), 0.0); } while ($r['fase'] !== 'listo');   // 0 s por paso: una página por vez, para ejercitar la reanudación
echo ix_ruta($id) . '/' . $r['archivo'], "\n";
