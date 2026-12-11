-- SPDX-License-Identifier: AGPL-3.0-or-later
-- Plugin «Servicios generales» · pedidos (traslados y suministros, movilidades, limpieza)
CREATE TABLE IF NOT EXISTS sg_pedido (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  numero VARCHAR(20) NOT NULL,
  tipo VARCHAR(4) NOT NULL,
  servicio VARCHAR(120) NOT NULL DEFAULT '',
  solicitante VARCHAR(120) NOT NULL DEFAULT '',
  usuario VARCHAR(60) NOT NULL DEFAULT '',
  categoria VARCHAR(120) NOT NULL DEFAULT '',
  destino VARCHAR(160) NOT NULL DEFAULT '',
  traslado VARCHAR(60) NOT NULL DEFAULT '',
  dato VARCHAR(250) NOT NULL DEFAULT '',
  detalle TEXT NULL,
  para DATETIME NULL,
  estado VARCHAR(20) NOT NULL DEFAULT 'Solicitado',
  nota VARCHAR(500) NOT NULL DEFAULT '',
  gestor VARCHAR(60) NOT NULL DEFAULT '',
  creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY sg_pedido_numero (numero),
  KEY sg_pedido_estado (estado, creado),
  KEY sg_pedido_usuario (usuario, creado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
