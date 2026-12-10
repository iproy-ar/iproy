-- SPDX-License-Identifier: AGPL-3.0-or-later
-- SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
-- De qué sistema vino cada orden traída por un paquete: el paquete de vuelta para un sistema lleva solo las suyas.
CREATE TABLE IF NOT EXISTS intercambio_orden (
  sistema VARCHAR(40) NOT NULL, numero VARCHAR(30) NOT NULL, cargado DATETIME NOT NULL,
  PRIMARY KEY (sistema, numero)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
