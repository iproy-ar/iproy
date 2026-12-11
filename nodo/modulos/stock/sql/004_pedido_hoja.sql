-- SPDX-License-Identifier: AGPL-3.0-or-later
-- SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
-- Stock 1.4.0 · clave propia de cada pedido para la hoja que abre su código QR (sin usuario ni contraseña; sin precios).
-- La clave se crea la primera vez que se lee el pedido (32 hexadecimales al azar).
ALTER TABLE stock_pedido ADD COLUMN IF NOT EXISTS clave CHAR(32) NULL;
ALTER TABLE stock_pedido ADD UNIQUE KEY IF NOT EXISTS u_clave (clave);
