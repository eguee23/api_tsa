-- =====================================================================
-- 1) MENÚ: agrupa Peligros, Generalidades, Config. Empresa y Lista Vehiculo
--    en un único grupo "Config. Gestión" y agrega "Notificaciones".
--    Los usuarios deben cerrar sesión y volver a entrar: el menú se guarda
--    en localStorage al hacer login.
-- =====================================================================

-- han_gruop.title es varchar(15): 'Config. Gestión' cabe exacto.
INSERT INTO han_gruop (title, icono, created_at, updated_at)
SELECT 'Config. Gestión', 'mdi mdi-settings', CURDATE(), CURDATE()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM han_gruop WHERE title = 'Config. Gestión');

-- Sin variables @: cada sentencia funciona aunque se ejecute sola.
-- LIKE tolera que la tilde de "Gestión" se haya guardado con otra codificación.
-- Mover las vistas existentes (para todos los roles que ya las tenían)
UPDATE han_relations r
JOIN han_views v ON v.id = r.vistas_id
JOIN han_gruop g ON g.title LIKE 'Config. Gesti%'
SET r.group_id = g.id, r.updated_at = CURDATE()
WHERE v.url IN ('peligros', 'generalidades', 'config-empresa', 'vehiculo/list');

-- Nueva vista: panel de notificaciones Telegram
INSERT INTO han_views (title, url, created_at, updated_at)
SELECT 'Notificaciones', 'notificaciones-telegram', CURDATE(), CURDATE()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM han_views WHERE url = 'notificaciones-telegram');

-- Solo ADMIN_ADMIN (el backend también restringe estos endpoints a ese rol)
INSERT INTO han_relations (roles_role, group_id, vistas_id, active, created_at, updated_at)
SELECT 'ADMIN_ADMIN', g.id, v.id, 'Y', CURDATE(), CURDATE()
FROM han_gruop g
JOIN han_views v ON v.url = 'notificaciones-telegram'
WHERE g.title LIKE 'Config. Gesti%'
  AND NOT EXISTS (SELECT 1 FROM han_relations r WHERE r.roles_role = 'ADMIN_ADMIN' AND r.vistas_id = v.id)
LIMIT 1;

-- =====================================================================
-- 2) TELEGRAM
-- =====================================================================

-- Bot por empresa
CREATE TABLE IF NOT EXISTS han_sg_telegram_config (
    id               INT(11)      NOT NULL AUTO_INCREMENT,
    id_empresa       INT(11)      NOT NULL,
    bot_token        VARCHAR(100) DEFAULT NULL,
    bot_username     VARCHAR(64)  DEFAULT NULL,
    activo           TINYINT(1)   NOT NULL DEFAULT 0,
    plantilla        TEXT         DEFAULT NULL,
    last_update_id   BIGINT       NOT NULL DEFAULT 0,
    created_at       DATETIME     DEFAULT NULL,
    updated_at       DATETIME     DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_telegram_config_empresa (id_empresa)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Vínculo usuario <-> chat de Telegram
CREATE TABLE IF NOT EXISTS han_sg_telegram_usuarios (
    id                  INT(11)     NOT NULL AUTO_INCREMENT,
    id_user             INT(11)     NOT NULL,
    chat_id             BIGINT      DEFAULT NULL,
    telegram_username   VARCHAR(64) DEFAULT NULL,
    telegram_nombre     VARCHAR(128) DEFAULT NULL,
    codigo_vinculacion  VARCHAR(32) DEFAULT NULL,
    codigo_expira       DATETIME    DEFAULT NULL,
    vinculado_at        DATETIME    DEFAULT NULL,
    created_at          DATETIME    DEFAULT NULL,
    updated_at          DATETIME    DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_telegram_usuario (id_user),
    KEY idx_telegram_codigo (codigo_vinculacion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Historial de envíos (nunca guarda el código de firma)
CREATE TABLE IF NOT EXISTS han_sg_telegram_log (
    id          INT(11)      NOT NULL AUTO_INCREMENT,
    id_empresa  INT(11)      NOT NULL,
    id_user     INT(11)      DEFAULT NULL,
    tipo        VARCHAR(30)  NOT NULL,           -- token_firma | prueba | vinculacion
    id_permiso  INT(11)      DEFAULT NULL,
    estado      VARCHAR(10)  NOT NULL,           -- enviado | error
    detalle     VARCHAR(255) DEFAULT NULL,
    created_at  DATETIME     DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_telegram_log_empresa_fecha (id_empresa, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
