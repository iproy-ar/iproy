<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
/** Mantiene al día la lista de lugares y equipos de cada nodo vinculado (una vez por día, o cuando alguien la pide). */
declare(strict_types=1);

return function (array $ctx): string {
    $r = \Modulos\PedidosRed\catalogo_tarea();
    return "catálogos de otros nodos: {$r['listos']} al día, {$r['bajando']} bajando" . ($r['errores'] ? ", {$r['errores']} con error" : '');
};
