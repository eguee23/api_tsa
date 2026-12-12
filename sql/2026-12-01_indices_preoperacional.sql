-- Índices para acelerar el preoperacional y el avance de permisos.
-- han_sg_empleados_generalidades tiene ~680 mil filas y solo clave primaria:
-- cada consulta por (empleado, permiso) recorre la tabla completa.
-- Ejecutar en horario de baja carga (MyISAM bloquea la tabla mientras crea el índice).

ALTER TABLE han_sg_empleados_generalidades
  ADD INDEX idx_emp_gen_permiso_empleado (permiso_id, empleado_id);

ALTER TABLE han_sg_permisos_empleados
  ADD INDEX idx_perm_emp_permiso_user (id_permiso_trabajo, id_user);

ALTER TABLE han_sg_generalidades
  ADD INDEX idx_generalidades_empresa_tipo (id_empresa, tipo, estado);

-- Inspección de vehículos (permisoInspeccion)
ALTER TABLE han_sg_permisos_vehiculos
  ADD INDEX idx_perm_veh_permiso_estado (permiso_id, estado),
  ADD INDEX idx_perm_veh_vehiculo_estado (vehiculo_id, estado);

ALTER TABLE han_sg_vehiculos_generalidades
  ADD INDEX idx_veh_gen_permiso_vehiculo (permiso_vehiculo_id);
