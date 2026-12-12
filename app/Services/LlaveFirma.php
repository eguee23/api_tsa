<?php

namespace App\Services;

use App\Models\Usuario;

/**
 * Llave de firma electrónica de un usuario (RSA 2048).
 * La privada vive en el servidor (frmEOL/{id}/private_key1.pem) y es la que usan
 * SGDetalleFirmasController y SGPermisosEmpleadosController para firmar.
 * Nunca se devuelve al navegador ni se reemplaza una existente: hacerlo impediría
 * verificar lo que el usuario ya firmó.
 */
class LlaveFirma
{
    const RUTA = "/home/internet/public_html/apps/Files/usuarios/frmEOL/";

    /** Donde la carpeta no existe (ambiente local) se usa la llave pública guardada en BD */
    public static function tiene($idUser, $publicKey = null)
    {
        if (is_dir(self::RUTA)) {
            return file_exists(self::RUTA . (int) $idUser . "/private_key1.pem");
        }
        return !empty($publicKey);
    }

    /**
     * Genera la llave si el usuario no tiene.
     * @return string|null mensaje de error, o null si quedó generada
     */
    public static function generar($idUser)
    {
        $idUser = (int) $idUser;
        $usuario = Usuario::select("id", "public_key")->where("id", "=", $idUser)->first();
        if (!$usuario) {
            return "Usuario no encontrado";
        }
        if (self::tiene($idUser, $usuario->public_key)) {
            return "El usuario ya tiene llave de firma";
        }

        $ruta = self::RUTA . $idUser;
        if (!is_dir($ruta) && !@mkdir($ruta, 0750, true)) {
            return "No se pudo crear la carpeta de llaves en el servidor";
        }

        $par = openssl_pkey_new(["private_key_bits" => 2048, "private_key_type" => OPENSSL_KEYTYPE_RSA]);
        if (!$par) {
            return "No se pudo generar la llave";
        }
        openssl_pkey_export($par, $privada);
        $publica = openssl_pkey_get_details($par)["key"];

        file_put_contents($ruta . "/private_key1.pem", $privada);
        file_put_contents($ruta . "/public_key1.pem", $publica);
        @chmod($ruta . "/private_key1.pem", 0600);

        Usuario::where("id", "=", $idUser)->update(["private_key" => $privada, "public_key" => $publica]);
        return null;
    }

    /** Huella corta de la llave pública (para que el usuario la identifique sin ver el PEM) */
    public static function huella($publicKey)
    {
        if (empty($publicKey)) {
            return null;
        }
        $hex = strtoupper(substr(hash("sha256", preg_replace("/\s+/", "", $publicKey)), 0, 16));
        return implode(":", str_split($hex, 4));
    }
}
