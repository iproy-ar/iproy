-- SPDX-License-Identifier: AGPL-3.0-or-later
-- SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
-- 1.1.0: copia local de la lista de lugares, instalaciones y equipos de cada nodo vinculado (para elegir sin saber los nombres).
CREATE TABLE IF NOT EXISTS red_catalogo (
  par VARCHAR(16) NOT NULL,
  ref VARCHAR(100) NOT NULL,
  tipo VARCHAR(16) NOT NULL COMMENT 'lugar | sistema | activo | equipo-medico',
  nombre VARCHAR(200) NOT NULL,
  codigo VARCHAR(80) NULL,
  lugar VARCHAR(200) NULL,
  lugar_ref VARCHAR(100) NULL,
  buscable VARCHAR(600) NOT NULL COMMENT 'nombre, código y lugar en minúsculas y sin acentos',
  tanda INT NOT NULL DEFAULT 0,
  PRIMARY KEY (par, ref), KEY k_lugar (par, lugar_ref), KEY k_tipo (par, tipo, nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS red_catalogo_estado (
  par VARCHAR(16) NOT NULL PRIMARY KEY,
  estado VARCHAR(12) NOT NULL DEFAULT 'vacio' COMMENT 'vacio | bajando | listo | error',
  modo VARCHAR(10) NOT NULL DEFAULT 'catalogo' COMMENT 'catalogo ($catalogo) | fhir (búsqueda paginada, nodos anteriores)',
  fase VARCHAR(10) NOT NULL DEFAULT 'Location',
  tanda INT NOT NULL DEFAULT 0,
  desde INT NOT NULL DEFAULT 0,
  total INT NULL,
  lugares INT NULL,
  equipos INT NULL,
  rpc CHAR(26) NULL,
  error VARCHAR(300) NULL,
  iniciado DATETIME NULL,
  terminado DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
