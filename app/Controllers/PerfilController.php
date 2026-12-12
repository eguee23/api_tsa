<?php

namespace App\Controllers;

use App\Models\SGDetalleFirmas;
use App\Models\SGDocumentos;
use App\Models\SGEmpresa;
use App\Models\SGFirma;
use App\Models\SGVehiculos;
use App\Models\Usuario;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use App\Services\LlaveFirma;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Exception;

/**
 * Perfil del usuario de la sesión: /usuarios/me/*
 * Todos los endpoints actúan SOLO sobre el usuario autenticado (nunca reciben un id).
 */
class PerfilController
{
    const RUTA_AVATARES = "/home/internet/public_html/apps/Files/profile";
    const MAX_AVATAR = 2097152; // 2 MB
    const TIPOS_IMAGEN = ["image/jpeg" => "jpg", "image/png" => "png", "image/webp" => "webp"];

    const ROLES = [
        "ADMIN_ADMIN" => "Administrador general",
        "ADMIN_ST" => "Administrador SST",
        "ADMIN_SG" => "Administrador de gestión",
        "TECNICO_ST" => "Técnico",
        "DEFAULT" => "Usuario",
        "DEFAULT_AR" => "Usuario de archivo"
    ];

    const CARGOS_FIRMA = ["aprobo" => "Aprobó", "revisostt" => "Revisión SST", "coordaltura" => "Coordinador de alturas"];

    protected $customResponse;

    public function __construct()
    {
        $this->customResponse = new CustomResponse();
    }

    /** GET /usuarios/me */
    public function me(Request $request, Response $response)
    {
        $u = AuthUser::fromRequest($request);
        if (!$u) {
            return $this->customResponse->is401Response($response, "Sesión no válida");
        }

        $empresa = $u->id_empresa ? SGEmpresa::select("razon_social")->where("id_empresa", "=", $u->id_empresa)->first() : null;
        $datos = DB::table("datos_personales")->select("tipo_documento", "documento", "cargo", "celular")
                    ->where("id_user", "=", $u->id)->first();

        return $this->customResponse->is200Response($response, [
            "usuario" => [
                "id" => (int) $u->id,
                "user" => $u->user,
                "email" => $u->email,
                "role" => $u->role,
                "rol" => isset(self::ROLES[$u->role]) ? self::ROLES[$u->role] : $u->role,
                "url_img" => $u->url_img,
                "empresa" => $empresa ? $empresa->razon_social : null,
                "creado" => $u->created_at ? (string) $u->created_at : null,
                "ultimo_ingreso" => $u->last_login
            ],
            "datos_personales" => $datos,
            "firma" => $this->firma($u),
            "vehiculos" => $this->vehiculos($u),
            "telegram" => (new SGTelegramController())->estadoPropio($u)
        ]);
    }

    /** PATCH /usuarios/me/password {actual, nueva} */
    public function cambiarPassword(Request $request, Response $response)
    {
        $u = AuthUser::fromRequest($request);
        if (!$u) {
            return $this->customResponse->is401Response($response, "Sesión no válida");
        }

        $actual = (string) CustomRequestHandler::getParam($request, "actual");
        $nueva = (string) CustomRequestHandler::getParam($request, "nueva");

        $hash = Usuario::where("id", "=", $u->id)->value("password");
        if (!$hash || !password_verify($actual, $hash)) {
            return $this->customResponse->is400Response($response, "La contraseña actual no es correcta");
        }

        $error = self::validarPassword($nueva, $u->email, $u->user);
        if ($error) {
            return $this->customResponse->is400Response($response, $error);
        }
        if (password_verify($nueva, $hash)) {
            return $this->customResponse->is400Response($response, "La nueva contraseña debe ser distinta de la actual");
        }

        Usuario::where("id", "=", $u->id)->update(["password" => password_hash($nueva, PASSWORD_DEFAULT)]);

        return $this->customResponse->is200Response($response, "Contraseña actualizada");
    }

    /** PATCH /usuarios/me/contacto {celular} */
    public function contacto(Request $request, Response $response)
    {
        $u = AuthUser::fromRequest($request);
        if (!$u) {
            return $this->customResponse->is401Response($response, "Sesión no válida");
        }

        $celular = preg_replace("/[\s\-()]/", "", (string) CustomRequestHandler::getParam($request, "celular"));
        if (!preg_match("/^\+?\d{7,15}$/", $celular)) {
            return $this->customResponse->is400Response($response, "Celular no válido (7 a 15 dígitos)");
        }

        $existe = DB::table("datos_personales")->where("id_user", "=", $u->id)->exists();
        if (!$existe) {
            return $this->customResponse->is400Response($response, "Sus datos personales aún no están registrados. Pida al administrador que los cree.");
        }

        DB::table("datos_personales")->where("id_user", "=", $u->id)->update(["celular" => $celular]);
        return $this->customResponse->is200Response($response, ["celular" => $celular]);
    }

    /** POST /usuarios/me/imagen  (multipart: img) */
    public function imagen(Request $request, Response $response)
    {
        $u = AuthUser::fromRequest($request);
        if (!$u) {
            return $this->customResponse->is401Response($response, "Sesión no válida");
        }

        $archivos = $request->getUploadedFiles();
        $resultado = self::guardarAvatar(isset($archivos["img"]) ? $archivos["img"] : null, (int) $u->id);
        if (isset($resultado["error"])) {
            return $this->customResponse->is400Response($response, $resultado["error"]);
        }
        return $this->customResponse->is200Response($response, $resultado);
    }

    /** POST /usuarios/me/llave: genera la llave de firma solo si no tiene */
    public function llave(Request $request, Response $response)
    {
        $u = AuthUser::fromRequest($request);
        if (!$u) {
            return $this->customResponse->is401Response($response, "Sesión no válida");
        }

        $error = LlaveFirma::generar((int) $u->id);
        if ($error) {
            return $this->customResponse->is400Response($response, $error);
        }
        return $this->customResponse->is200Response($response, $this->firma(Usuario::where("id", "=", $u->id)->first()));
    }

    /** POST /usuarios/me/telegram/{accion}  accion: enlace | comprobar | desvincular */
    public function telegram(Request $request, Response $response, $args)
    {
        $u = AuthUser::fromRequest($request);
        if (!$u) {
            return $this->customResponse->is401Response($response, "Sesión no válida");
        }

        $telegram = new SGTelegramController();
        $accion = is_array($args) && isset($args["accion"]) ? $args["accion"] : "";

        switch ($accion) {
            case "enlace":      $r = $telegram->enlacePropio($u); break;
            case "comprobar":   $r = $telegram->comprobarPropio($u); break;
            case "desvincular": $r = $telegram->desvincularPropio($u); break;
            default:            return $this->customResponse->is404Response($response, "Acción no válida");
        }

        if (isset($r["error"])) {
            return $this->customResponse->is400Response($response, $r["error"]);
        }
        return $this->customResponse->is200Response($response, $r);
    }

    // ------------------------------------------------------------------ compartidos

    /**
     * Valida y guarda un avatar. El tipo se determina por el CONTENIDO del archivo
     * (no por el nombre que envía el navegador): evita subir scripts al servidor.
     * @return array ["url_img" => nombre] o ["error" => mensaje]
     */
    public static function guardarAvatar($archivo, $idUser)
    {
        if (!$archivo || $archivo->getError() !== UPLOAD_ERR_OK) {
            return ["error" => "No se recibió la imagen"];
        }
        if ($archivo->getSize() > self::MAX_AVATAR) {
            return ["error" => "La imagen supera 2 MB"];
        }

        $tmp = $archivo->getStream()->getMetadata("uri");
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if (!isset(self::TIPOS_IMAGEN[$mime]) || @getimagesize($tmp) === false) {
            return ["error" => "Formato no permitido: use JPG, PNG o WEBP"];
        }

        if (!is_dir(self::RUTA_AVATARES) && !@mkdir(self::RUTA_AVATARES, 0755, true)) {
            return ["error" => "No se pudo guardar la imagen en el servidor"];
        }

        $nombre = bin2hex(random_bytes(8)) . "." . self::TIPOS_IMAGEN[$mime];
        $archivo->moveTo(self::RUTA_AVATARES . "/" . $nombre);

        $anterior = Usuario::where("id", "=", $idUser)->value("url_img");
        Usuario::where("id", "=", $idUser)->update(["url_img" => $nombre]);

        // Solo se borran avatares generados por este sistema (nombre hexadecimal)
        if ($anterior && preg_match("/^[a-f0-9]{16}\.[a-z]{3,4}$/", $anterior) && is_file(self::RUTA_AVATARES . "/" . $anterior)) {
            @unlink(self::RUTA_AVATARES . "/" . $anterior);
        }

        return ["url_img" => $nombre];
    }

    /** null si la contraseña cumple la política, o el motivo */
    public static function validarPassword($password, $email = "", $nombre = "")
    {
        if (strlen($password) < 10) {
            return "La contraseña debe tener al menos 10 caracteres";
        }
        if (strlen($password) > 72) {
            return "La contraseña no puede superar 72 caracteres";
        }
        if (!preg_match("/[A-Za-z]/", $password) || !preg_match("/\d/", $password)) {
            return "La contraseña debe combinar letras y números";
        }
        $local = strtolower(strtok((string) $email, "@"));
        if ($local && strlen($local) >= 4 && stripos($password, $local) !== false) {
            return "La contraseña no puede contener su correo";
        }
        return null;
    }

    // ------------------------------------------------------------------ internos

    private function firma($u)
    {
        $firmas = SGFirma::select("id", "cargo")->where("id_user", "=", $u->id)->where("estado", "=", "ACTIVO")->get();
        $ids = $firmas->pluck("id")->all();

        $pendientes = $ids ? SGDetalleFirmas::whereIn("id_firma", $ids)
                            ->where(function ($q) { $q->whereNull("url_firma")->orWhere("url_firma", "=", ""); })
                            ->count() : 0;

        return [
            "tiene_llave" => LlaveFirma::tiene($u->id, $u->public_key),
            "huella" => LlaveFirma::huella($u->public_key),
            "cargos" => $firmas->map(function ($f) {
                return isset(self::CARGOS_FIRMA[$f->cargo]) ? self::CARGOS_FIRMA[$f->cargo] : $f->cargo;
            })->values()->all(),
            "pendientes" => $pendientes
        ];
    }

    private function vehiculos($u)
    {
        $lista = SGVehiculos::selectRaw("han_sg_vehiculos.vehiculo_id, han_sg_vehiculos.vehiculo_placa, han_sg_vehiculos.vehiculo_tipo,
                        han_sg_vehiculos.vehiculo_modelo, han_sg_vehiculos.vehiculo_color, han_marca.marca_nombre")
                    ->leftJoin("han_marca", "han_marca.id_marca", "=", "han_sg_vehiculos.id_marca")
                    ->where("han_sg_vehiculos.id_usuario", "=", $u->id)
                    ->where("han_sg_vehiculos.id_empresa", "=", $u->id_empresa)
                    ->orderBy("han_sg_vehiculos.vehiculo_placa")
                    ->get();

        $ids = $lista->pluck("vehiculo_id")->all();
        $docs = [];
        if ($ids) {
            $filas = SGDocumentos::selectRaw("referencia_id, documento_tipo, MAX(documento_fin) as fin")
                        ->whereIn("referencia_id", $ids)
                        ->whereIn("documento_tipo", ["SOAT", "TECNOMECANICA"])
                        ->groupBy("referencia_id", "documento_tipo")
                        ->get();
            foreach ($filas as $f) {
                $docs[(int) $f->referencia_id][$f->documento_tipo] = $f->fin;
            }
        }

        return $lista->map(function ($v) use ($docs) {
            $d = $v->toArray();
            $d["soat_vence"] = isset($docs[$v->vehiculo_id]["SOAT"]) ? $docs[$v->vehiculo_id]["SOAT"] : null;
            $d["tecno_vence"] = isset($docs[$v->vehiculo_id]["TECNOMECANICA"]) ? $docs[$v->vehiculo_id]["TECNOMECANICA"] : null;
            return $d;
        })->values()->all();
    }
}
