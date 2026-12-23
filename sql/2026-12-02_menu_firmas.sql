-- =====================================================================
-- Mueve "Firma" (firmas/configuracion) del grupo "Configuracion" al grupo
-- "Config. Gestión" y lo renombra a "Firmantes".
-- Requiere 2026-12-02_menu_configuracion_telegram.sql (crea el grupo).
-- Los usuarios deben volver a iniciar sesión para ver el menú actualizado.
-- =====================================================================

UPDATE han_relations r
JOIN han_views v ON v.id = r.vistas_id
JOIN han_gruop g ON g.title LIKE 'Config. Gesti%'
SET r.group_id = g.id, r.updated_at = CURDATE()
WHERE v.url = 'firmas/configuracion';

-- han_views.title es varchar(20)
UPDATE han_views
SET title = 'Firmantes', updated_at = CURDATE()
WHERE url = 'firmas/configuracion';
