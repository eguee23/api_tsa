-- Límite de intentos para el código de recuperación de contraseña.
ALTER TABLE users
  ADD COLUMN token_intentos TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER token_pw;
