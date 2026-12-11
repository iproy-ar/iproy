-- SPDX-License-Identifier: AGPL-3.0-or-later
-- SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
-- Widgets 1.1.0 (iProy 1.8.1, perfiles y roles como el sistema anterior): además de qué widgets ve, el perfil suma o quita capacidades
-- respecto del rol (p. ej. «Pañol» suma stock.mover; «Servicio» quita datos.costos). Lo propio de cada persona sigue ganando.
ALTER TABLE wid_perfil
  ADD COLUMN IF NOT EXISTS cap_extra TEXT NULL,
  ADD COLUMN IF NOT EXISTS cap_bloqueadas TEXT NULL;
