<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Módulo intercambio · rutas bajo /api/m/intercambio/ (solo el administrador del nodo)
declare(strict_types=1);

use Nucleo\Fallo;
use function Modulos\Intercambio\{estado, subir, abrir, verificar, detalle, traducir, tomar_control, exportar, exportar_vuelta, paso, descargar, quitar};

$id = fn(array $c): string => preg_match('/^(exp|imp)-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$/', (string) ($c['params']['id'] ?? ($c['cuerpo']['id'] ?? ''))) ? (string) ($c['params']['id'] ?? $c['cuerpo']['id']) : throw new Fallo(422, 'Identificador de paquete inválido');

return [
    ['GET', '/estado', 'intercambio.usar', fn(array $c) => estado()],
    // traer un paquete: por partes (el núcleo acepta cuerpos de hasta 2 MB), abrir, verificar y traducir paso por paso
    ['POST', '/subir', 'intercambio.usar', fn(array $c) => subir((array) $c['cuerpo'], (array) $c['usuario'])],
    ['POST', '/abrir', 'intercambio.usar', fn(array $c) => abrir($id($c))],
    ['POST', '/verificar', 'intercambio.usar', fn(array $c) => verificar($id($c))],
    ['GET', '/paquete/{id}', 'intercambio.usar', fn(array $c) => ['paquete' => detalle($id($c))]],
    ['POST', '/traducir', 'intercambio.usar', fn(array $c) => traducir($id($c), (int) ($c['cuerpo']['paso'] ?? -1), !empty($c['cuerpo']['simular']), max(0, (int) ($c['cuerpo']['desde'] ?? 0)), (array) $c['usuario'])],
    ['POST', '/control', 'intercambio.usar', fn(array $c) => tomar_control((string) ($c['cuerpo']['cuales'] ?? ''), !empty($c['cuerpo']['simular']))],
    // exportar el nodo, el paquete de vuelta y la descarga
    ['POST', '/exportar', 'intercambio.usar', fn(array $c) => exportar((array) $c['cuerpo'], (array) $c['usuario'])],
    ['POST', '/vuelta', 'intercambio.usar', fn(array $c) => exportar_vuelta((string) ($c['cuerpo']['sistema'] ?? ''), (array) $c['usuario'])],
    ['POST', '/paso', 'intercambio.usar', fn(array $c) => paso($id($c))],
    ['GET', '/descargar/{id}', 'intercambio.usar', fn(array $c) => descargar($id($c))],
    ['POST', '/quitar', 'intercambio.usar', fn(array $c) => quitar($id($c))],
];
