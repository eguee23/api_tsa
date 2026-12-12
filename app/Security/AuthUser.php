<?php

namespace App\Security;

use App\Models\Usuario;

/**
 * Obtiene el usuario autenticado a partir del JWT validado por
 * Tuupola\Middleware\JwtAuthentication (atributo "token" del request).
 * El token guarda el email en el claim "jti".
 *
 * Usar SIEMPRE este helper en lugar de confiar en id_user / id_usuario
 * enviados por el cliente.
 */
class AuthUser
{
    private static $cache = [];

    public static function fromRequest($request)
    {
        $token = $request->getAttribute("token");

        if (is_object($token)) {
            $token = (array) $token;
        }

        if (!is_array($token) || empty($token["jti"])) {
            return null;
        }

        $email = $token["jti"];

        if (!array_key_exists($email, self::$cache)) {
            self::$cache[$email] = Usuario::where("email", "=", $email)->first();
        }

        return self::$cache[$email];
    }

    public static function isTecnico($usuario)
    {
        return $usuario && $usuario->role === "TECNICO_ST";
    }
}
