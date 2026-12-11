<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Stock 1.4.0 · hoja pública del pedido (la abre el código QR): el núcleo la sirve en GET /api/hoja/stock/<clave>.
declare(strict_types=1);

return fn(string $clave): ?string => \Modulos\Stock\hoja_publica($clave);
