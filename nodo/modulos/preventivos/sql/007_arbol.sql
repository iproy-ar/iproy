-- SPDX-License-Identifier: AGPL-3.0-or-later
-- SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
-- 2.4.0: árbol editable y criticidad por rama (como el SMP del sistema anterior).
-- pmp_nodo: ramas del árbol (sistema › ubicación › equipo) que todavía no tienen preventivos. clave = sha1 de la ruta; la ruta va unida con el carácter 31.
-- pmp_iru: índice de riesgo de una rama (IRU = F + R + M + A); las de abajo lo heredan. nfpa = categoría NFPA 99 (1 a 4); red = redundancia (N+1 o 2N).
CREATE TABLE IF NOT EXISTS pmp_nodo (
  clave CHAR(40) NOT NULL PRIMARY KEY,
  ruta VARCHAR(700) NOT NULL,
  por VARCHAR(60) NULL,
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pmp_iru (
  clave CHAR(40) NOT NULL PRIMARY KEY,
  ruta VARCHAR(700) NOT NULL,
  f TINYINT NOT NULL,
  m TINYINT NOT NULL,
  a TINYINT NOT NULL,
  nfpa TINYINT NOT NULL,
  red VARCHAR(4) NULL,
  por VARCHAR(60) NULL,
  actualizado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
