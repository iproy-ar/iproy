-- SPDX-License-Identifier: AGPL-3.0-or-later
-- SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
-- Requerimientos 1.5.0 (iProy 1.8.1): correo de cada servicio (Location PIM), para que el aviso de un pedido vaya al servicio que lo hizo.
-- La fila con local_id = '*' guarda el correo por defecto (el que se usa cuando un servicio no tiene correo propio ni se puede deducir).
CREATE TABLE IF NOT EXISTS req_servicio_correo (
  local_id VARCHAR(64) NOT NULL PRIMARY KEY,
  nombre VARCHAR(160) NOT NULL DEFAULT '',
  email VARCHAR(160) NOT NULL,
  modificado DATETIME NULL, modificado_por VARCHAR(60) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
