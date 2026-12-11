-- SPDX-License-Identifier: AGPL-3.0-or-later
-- SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
-- Dash-gráficas: tableros de cada persona y resúmenes de órdenes ya calculados (de este nodo y de otros nodos de la colmena).
CREATE TABLE IF NOT EXISTS dg_tablero (
  id INT AUTO_INCREMENT PRIMARY KEY,
  usuario VARCHAR(60) NOT NULL,
  nombre VARCHAR(80) NOT NULL,
  orden INT NOT NULL DEFAULT 0,
  items MEDIUMTEXT NOT NULL COMMENT 'JSON: [{ind, meses, tipo, tam, titulo, origen: [local | ID de nodo…], inicio}]',
  roles VARCHAR(60) NULL COMMENT 'compartido en solo lectura con estos roles (CSV)',
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  modificado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_usuario (usuario, orden)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS dg_resumen (
  origen VARCHAR(16) NOT NULL COMMENT 'local o el ID del nodo vinculado',
  meses TINYINT NOT NULL,
  datos MEDIUMTEXT NULL,
  rpc CHAR(26) NULL COMMENT 'pedido a otro nodo que todavía viaja',
  error VARCHAR(300) NULL,
  actualizado DATETIME NULL,
  pedido DATETIME NULL,
  PRIMARY KEY (origen, meses)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
