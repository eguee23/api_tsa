-- Índices para acelerar el listado de permisos (POST /seguridad/permiso/findByIdUsuarioActive).
-- Estas tablas solo tenían PRIMARY KEY, así que cada consulta por permiso recorría la tabla completa
-- (han_sg_empleados_generalidades ~680k filas, han_sg_vehiculos_generalidades ~255k, han_sg_permisos_peligros ~245k).
-- Ejecutar una sola vez por base de datos (local y producción).

-- han_sg_detalle_firma tiene fechas '0000-00-00' que el modo estricto rechaza al reconstruir la tabla.
SET SESSION sql_mode = '';

ALTER TABLE han_sg_empleados_generalidades ADD INDEX idx_eg_permiso (permiso_id, active, generalidades_id, empleado_id);
ALTER TABLE han_sg_permisos_peligros       ADD INDEX idx_pp_permiso (permiso_id);
ALTER TABLE han_sg_vehiculos_generalidades ADD INDEX idx_vg_permiso_vehiculo (permiso_vehiculo_id);
ALTER TABLE han_sg_permisos_vehiculos      ADD INDEX idx_pv_permiso (permiso_id);
ALTER TABLE han_sg_permisos_empleados      ADD INDEX idx_pe_permiso (id_permiso_trabajo), ADD INDEX idx_pe_user (id_user);
ALTER TABLE han_sg_detalle_firma           ADD INDEX idx_df_permiso (id_permiso);
ALTER TABLE han_sg_permiso_trabajo         ADD INDEX idx_pt_empresa_estado (id_empresa, estado, fecha_inicio);

-- Reporte de indicadores de permisos (GET /seguridad/reportes/permisos/indicadores): evaluación de aptitud.
ALTER TABLE han_sg_permiso_aptitud         ADD INDEX idx_pa_permiso (id_permiso);
ALTER TABLE han_sg_empleado_aptitud        ADD INDEX idx_ea_aptitud (id_permiso_aptitud, respuesta);
