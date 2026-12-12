-- Peligros: permitir desactivar (en vez de borrar) los que ya se usaron en permisos.
-- El listado que usan los permisos solo muestra activos.
ALTER TABLE han_sg_peligros
  ADD COLUMN activo TINYINT(1) NOT NULL DEFAULT 1 AFTER id_clasificacion,
  ADD INDEX idx_peligros_empresa_clasif (id_empresa, id_clasificacion, activo);

ALTER TABLE han_sg_controles
  ADD INDEX idx_controles_peligro (id_peligro);

-- Para contar en qué permisos se usó cada peligro
ALTER TABLE han_sg_permisos_peligros
  ADD INDEX idx_perm_pel_peligro (peligro_id);

-- Documentos de vehículos (SOAT / tecnomecánica) por vehículo
ALTER TABLE han_sg_documentos
  ADD INDEX idx_documentos_ref_tipo (referencia_id, documento_tipo);

-- Reportes de kilometraje por vehículo y fecha
ALTER TABLE han_sg_permisos_vehiculos
  ADD INDEX idx_perm_veh_vehiculo_fecha (vehiculo_id, created_at);
