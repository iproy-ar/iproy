<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
declare(strict_types=1);

use Nucleo\Fallo;
use function Modulos\DashGraficas\{catalogo, serie, origenes, tableros, crear, guardar, duplicar, borrar, del_inicio, red};

return [
    ['GET', '/catalogo', 'dash_graficas.ver', fn(array $c) => catalogo((array) $c['usuario'])],
    ['GET', '/serie', 'dash_graficas.ver', fn(array $c) => ['serie' => serie((string) ($c['query']['ind'] ?? ''), (int) ($c['query']['meses'] ?? 12),
        origenes((string) ($c['query']['origen'] ?? 'local'), (array) $c['usuario']), (array) $c['usuario'], (array) $c['cfg'])]],
    ['GET', '/tableros', 'dash_graficas.ver', fn(array $c) => ['tableros' => tableros((array) $c['usuario'])]],
    ['POST', '/tableros', 'dash_graficas.ver', fn(array $c) => ['_http' => 201, 'tablero' => crear((array) $c['usuario'], (array) $c['cuerpo'])]],
    ['PUT', '/tableros/{id}', 'dash_graficas.ver', fn(array $c) => ['tablero' => guardar((int) $c['params']['id'], (array) $c['cuerpo'], (array) $c['usuario'])]],
    ['POST', '/tableros/{id}/duplicar', 'dash_graficas.ver', fn(array $c) => ['_http' => 201, 'tablero' => duplicar((int) $c['params']['id'], (array) $c['usuario'])]],
    ['DELETE', '/tableros/{id}', 'dash_graficas.ver', fn(array $c) => (borrar((int) $c['params']['id'], (array) $c['usuario']) ?? []) + ['ok' => true]],
    ['GET', '/inicio', 'dash_graficas.ver', fn(array $c) => ['items' => del_inicio((array) $c['usuario'])]],
    ['GET', '/red', 'dash_graficas.red', fn(array $c) => ['nodos' => red((array) $c['usuario'], (array) $c['cfg'], ($c['query']['renovar'] ?? '') === '1')]],
];
