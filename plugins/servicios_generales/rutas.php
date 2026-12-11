<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
declare(strict_types=1);

use function Plugins\ServiciosGenerales\{listas, lista, pedido, crear, cambiar_estado, cancelar, resumen, gestiona};

return [
    ['GET', '/listas', 'servicios_generales.pedir', fn(array $c) => ['listas' => listas($c['cfg']), 'gestiona' => gestiona($c['usuario'])]],
    ['GET', '/pedidos', 'servicios_generales.pedir', fn(array $c) => ['pedidos' => lista($c['query'], $c['usuario'])]],
    ['GET', '/pedidos/{id}', 'servicios_generales.pedir', fn(array $c) => ['pedido' => pedido((int) $c['params']['id'], $c['usuario'])]],
    ['POST', '/pedidos', 'servicios_generales.pedir', fn(array $c) => ['_http' => 201, 'pedido' => crear($c['cuerpo'], $c['cfg'], $c['usuario'])]],
    ['POST', '/pedidos/{id}/cancelar', 'servicios_generales.pedir', fn(array $c) => ['pedido' => cancelar((int) $c['params']['id'], $c['usuario'])]],
    ['POST', '/pedidos/{id}/estado', 'servicios_generales.gestionar', fn(array $c) => ['pedido' => cambiar_estado((int) $c['params']['id'], $c['cuerpo'], $c['usuario'])]],
    ['GET', '/resumen', 'servicios_generales.gestionar', fn(array $c) => ['resumen' => resumen($c['usuario'])]],
];
