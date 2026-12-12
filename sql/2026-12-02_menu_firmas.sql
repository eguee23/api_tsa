-- =====================================================================
-- Mueve "Firma" (firmas/configuracion) del grupo "Configuracion" al grupo
-- "Config. Gestión" y lo renombra a "Firmantes".
-- Requiere 2026-12-02_menu_configuracion_telegram.sql (crea el grupo).
-- Los usuarios deben volver a iniciar sesión para ver el menú actualizado.
-- =====================================================================

SET @grupo_config := (SELECT id FROM han_gruop WHERE title = 'Config. Gestión' LIMIT 1);
SET @vista_firmas := (SELECT id FROM han_views WHERE url = 'firmas/configuracion' LIMIT 1);

UPDATE han_relations
SET group_id = @grupo_config, updated_at = CURDATE()
WHERE vistas_id = @vista_firmas
  AND @grupo_config IS NOT NULL;

-- han_views.title es varchar(20)
UPDATE han_views
SET title = 'Firmantes', updated_at = CURDATE()
WHERE id = @vista_firmas;
