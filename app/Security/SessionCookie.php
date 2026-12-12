<?php

namespace App\Security;

/**
 * Cookie de sesión con el JWT.
 *
 * HttpOnly  -> JavaScript (y por tanto un XSS) no puede leer el token.
 * SameSite  -> el navegador no la envía en peticiones iniciadas desde otros sitios (CSRF).
 * Secure    -> solo viaja por HTTPS (se omite en http://localhost para desarrollo).
 */
class SessionCookie
{
    const NAME = "hp_session";

    public static function set($request, $response, $jwt, $persistente, $exp)
    {
        $partes = [
            self::NAME . "=" . $jwt,
            "Path=/",
            "HttpOnly",
            "SameSite=Strict"
        ];

        // "Mantener mi sesión": cookie persistente; si no, se borra al cerrar el navegador
        if ($persistente) {
            $partes[] = "Max-Age=" . max(0, $exp - time());
            $partes[] = "Expires=" . gmdate("D, d M Y H:i:s", $exp) . " GMT";
        }

        if (self::esHttps($request)) {
            $partes[] = "Secure";
        }

        return $response->withAddedHeader("Set-Cookie", implode("; ", $partes));
    }

    public static function clear($request, $response)
    {
        $partes = [
            self::NAME . "=",
            "Path=/",
            "HttpOnly",
            "SameSite=Strict",
            "Max-Age=0",
            "Expires=Thu, 01 Jan 1970 00:00:00 GMT"
        ];

        if (self::esHttps($request)) {
            $partes[] = "Secure";
        }

        return $response->withAddedHeader("Set-Cookie", implode("; ", $partes));
    }

    public static function esHttps($request)
    {
        if ($request->getUri()->getScheme() === "https") {
            return true;
        }
        // Detrás de proxy / balanceador
        return strtolower($request->getHeaderLine("X-Forwarded-Proto")) === "https";
    }
}
