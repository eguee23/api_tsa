<?php

namespace App\Controllers;

use App\Models\SGClasificacion;
use App\Models\SGPeligros;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;

/**
 * Clasificaciones de peligro (GTC 45: Físico, Químico, Biológico...).
 * Son comunes a todas las empresas: solo ADMIN_ADMIN las crea o renombra.
 */
class SGClasificacionController
{
    protected $customResponse;

    public function __construct()
    {
        $this->customResponse = new CustomResponse();
    }

    /** POST /seguridad/clasificacion/save { nombre } */
    public function save(Request $request, Response $response)
    {
        if (!$this->esAdmin($request)) {
            return $this->customResponse->is400Response($response, "Solo el administrador puede crear clasificaciones");
        }

        $nombre = $this->limpiar(CustomRequestHandler::getParam($request, "nombre"));
        if ($error = $this->validar($nombre)) {
            return $this->customResponse->is400Response($response, $error);
        }

        $clasificacion = SGClasificacion::create(["nombre" => $nombre]);

        return $this->customResponse->is200Response($response, ["id_clasificacion" => (int) $clasificacion->id_clasificacion]);
    }

    /** PATCH /seguridad/clasificacion/{id} { nombre } */
    public function update(Request $request, Response $response, $args)
    {
        if (!$this->esAdmin($request)) {
            return $this->customResponse->is400Response($response, "Solo el administrador puede renombrar clasificaciones");
        }

        $id = CustomRequestHandler::routeId($args);
        $nombre = $this->limpiar(CustomRequestHandler::getParam($request, "nombre"));
        if ($error = $this->validar($nombre, $id)) {
            return $this->customResponse->is400Response($response, $error);
        }

        SGClasificacion::where("id_clasificacion", "=", $id)->update(["nombre" => $nombre]);

        return $this->customResponse->is200Response($response, "actualizado");
    }

    /** DELETE /seguridad/clasificacion/{id}  (solo si no tiene peligros) */
    public function delete(Request $request, Response $response, $args)
    {
        if (!$this->esAdmin($request)) {
            return $this->customResponse->is400Response($response, "Solo el administrador puede eliminar clasificaciones");
        }

        $id = CustomRequestHandler::routeId($args);
        if (SGPeligros::where("id_clasificacion", "=", $id)->exists()) {
            return $this->customResponse->is400Response($response, "La clasificación tiene peligros; muévalos o elimínelos primero");
        }

        SGClasificacion::where("id_clasificacion", "=", $id)->delete();

        return $this->customResponse->is200Response($response, "eliminado");
    }

    /** GET /seguridad/clasificacion/list */
    public function list(Request $request, Response $response)
    {
        return $this->customResponse->is200Response($response, SGClasificacion::orderBy("nombre")->get());
    }

    protected function validar($nombre, $excluir = 0)
    {
        if (mb_strlen($nombre) < 3 || mb_strlen($nombre) > 45) {
            return "El nombre debe tener entre 3 y 45 caracteres";
        }
        if (SGClasificacion::where("nombre", "=", $nombre)->where("id_clasificacion", "!=", $excluir)->exists()) {
            return "Ya existe una clasificación con ese nombre";
        }
        return null;
    }

    protected function esAdmin($request)
    {
        $usuario = AuthUser::fromRequest($request);
        return $usuario && $usuario->role === "ADMIN_ADMIN";
    }

    protected function limpiar($texto)
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $texto));
    }
}
