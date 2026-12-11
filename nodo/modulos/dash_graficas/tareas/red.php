<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
/** Recoge las respuestas de otros nodos que llegaron por el hub y renueva los resúmenes de la red que usan los tableros. */
declare(strict_types=1);

return function (array $ctx): string {
    $r = \Modulos\DashGraficas\tarea_red($ctx['cfg'] ?? []);
    return "Dash-gráficas: {$r['renovados']} resúmenes de otros nodos al día" . ($r['esperando'] ? ", {$r['esperando']} esperando respuesta" : '');
};
