-- SPDX-License-Identifier: AGPL-3.0-or-later
-- SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
-- Núcleo iProy 1.8.1 · Configuración › Empresas. Migración 008.
-- La empresa o área es una Organization del directorio PIM (ahí viven el código, el nombre y si está activa).
-- Acá se guarda solo lo que PIM no lleva: el rubro que atiende, el orden en las listas y las notas. Los cambios quedan en el diario.
CREATE TABLE IF NOT EXISTS nucleo_empresa (
  codigo VARCHAR(60) NOT NULL PRIMARY KEY,
  rubro VARCHAR(60) NOT NULL DEFAULT '',
  orden INT NOT NULL DEFAULT 100,
  notas VARCHAR(300) NOT NULL DEFAULT '',
  modificado DATETIME NULL,
  modificado_por VARCHAR(60) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
