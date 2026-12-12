<?php


namespace App\Controllers;



use \Firebase\JWT\JWT;

class GenerateTokenController
{
    const HORAS_SESION = 12;
    const MINUTOS_RESET = 10;

    /**
     * Token de sesión. "rem" indica si el usuario pidió mantener la sesión
     * (para renovar la cookie con la misma persistencia).
     */
    public static function generateToken($email , $remember = false)
    {
        $now = time();

        $payload = [
          "jti" => $email,
          "iat" => $now,
          "exp" => $now + self::HORAS_SESION * 3600,
          "rem" => (bool) $remember
        ];

        return JWT::encode($payload , SECRET_PASSWORD , "HS256");
    }

    public static function decodeToken($token)
    {
      return JWT::decode($token, SECRET_PASSWORD, array("HS256"));
    }

    /**
     * Token de un solo propósito para cambiar la contraseña tras validar el código.
     * Se firma con otra clave: NO sirve como token de sesión en el resto del API.
     * "pwh" amarra el token a la contraseña actual: al cambiarla, deja de servir (un solo uso).
     */
    public static function generateResetToken($email , $passwordHash)
    {
        $now = time();

        $payload = [
          "sub" => $email,
          "scope" => "password_reset",
          "pwh" => hash("sha256" , (string) $passwordHash),
          "iat" => $now,
          "exp" => $now + self::MINUTOS_RESET * 60
        ];

        return JWT::encode($payload , self::resetSecret() , "HS256");
    }

    /** @return object|null */
    public static function decodeResetToken($token)
    {
      try {
        $data = JWT::decode((string) $token , self::resetSecret() , array("HS256"));
      } catch (\Exception $e) {
        return null;
      }

      return (isset($data->scope) && $data->scope === "password_reset") ? $data : null;
    }

    private static function resetSecret()
    {
      return hash_hmac("sha256" , "password_reset" , SECRET_PASSWORD);
    }
}

?>
