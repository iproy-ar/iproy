-- SPDX-License-Identifier: AGPL-3.0-or-later
-- SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
-- Widgets 1.3.0 (iProy 1.8.1): avisos del inicio, como la zona «Avisos» del Dashboard del sistema anterior. Un aviso lo publica quien
-- tiene «widgets.avisos» para todos, un perfil, un rol o un usuario; una alerta la envía quien tiene «widgets.alertar» y llega solo a la bandeja.
CREATE TABLE IF NOT EXISTS wid_aviso (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tipo VARCHAR(10) NOT NULL DEFAULT 'aviso', estado VARCHAR(12) NOT NULL DEFAULT 'publicado',
  titulo VARCHAR(140) NOT NULL, texto TEXT NOT NULL, nivel VARCHAR(12) NOT NULL DEFAULT 'info',
  dest_tipo VARCHAR(10) NOT NULL DEFAULT 'todos', dest_valor VARCHAR(190) NOT NULL DEFAULT '',
  desde DATETIME NOT NULL, hasta DATE NULL, autor VARCHAR(60) NOT NULL, autor_nombre VARCHAR(120) NOT NULL DEFAULT '',
  origen INT NULL, modificado DATETIME NULL, modificado_por VARCHAR(60) NULL,
  KEY k_estado (tipo, estado, desde)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS wid_aviso_leido (
  aviso INT NOT NULL, usuario VARCHAR(60) NOT NULL, ts DATETIME NOT NULL,
  PRIMARY KEY (aviso, usuario)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Diseño del inicio por perfil: los tableros del «Resumen» que ese perfil no ve (lista JSON de ids).
ALTER TABLE wid_perfil
  ADD COLUMN IF NOT EXISTS inicio TEXT NULL;
