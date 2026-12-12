<?php

namespace App\Controllers;

use App\Models\SGClasificacion;
use App\Models\SGControles;
use App\Models\SGPeligros;
use App\Models\SGPermisosPeligros;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Respect\Validation\Validator as v;
use App\Validation\Validator;

/**
 * Catálogo de peligros por empresa. La empresa SIEMPRE sale de la sesión.
 * Un peligro ya usado en permisos no se borra: se desactiva (los permisos
 * antiguos lo siguen mostrando, los nuevos ya no lo ofrecen).
 */
class SGPeligroController
{
    const ROLES_EDICION = ["ADMIN_ADMIN", "ADMIN_ST"];

    protected $customResponse;

    protected $validator;

    public function __construct()
    {
        $this->customResponse = new CustomResponse();

        $this->validator = new Validator();
    }

    /**
     * GET /seguridad/peligro/catalogo
     * Clasificaciones con sus peligros (activos e inactivos), controles y uso.
     */
    public function catalogo(Request $request, Response $response)
    {
        $usuario = AuthUser::fromRequest($request);
        if (!$usuario) {
            return $this->customResponse->is401Response($response, "Sesión no válida");
        }

        $peligros = SGPeligros::where("id_empresa", "=", $usuario->id_empresa)
            ->orderBy("nombre")
            ->get();

        $ids = $peligros->pluck("id_peligro")->all();

        $controles = $ids ? SGControles::whereIn("id_peligro", $ids)->orderBy("id_control")->get()->groupBy("id_peligro") : collect();

        $usos = $ids ? SGPermisosPeligros::selectRaw("peligro_id, COUNT(*) as total")
            ->whereIn("peligro_id", $ids)
            ->groupBy("peligro_id")
            ->pluck("total", "peligro_id") : collect();

        $porClasificacion = $peligros->groupBy("id_clasificacion");

        $catalogo = SGClasificacion::orderBy("nombre")->get()->map(function ($c) use ($porClasificacion, $controles, $usos) {
            $lista = $porClasificacion->get($c->id_clasificacion, collect())->map(function ($p) use ($controles, $usos) {
                return [
                    "id_peligro" => (int) $p->id_peligro,
                    "nombre" => $p->nombre,
                    "consecuencias" => $p->consecuencias,
                    "id_clasificacion" => (int) $p->id_clasificacion,
                    "activo" => $p->activo === null ? true : (bool) $p->activo,   // null: columna aún no migrada
                    "usos" => (int) $usos->get($p->id_peligro, 0),
                    "controles" => $controles->get($p->id_peligro, collect())->map(function ($ctl) {
                        return ["id_control" => (int) $ctl->id_control, "nombre" => $ctl->nombre];
                    })->values()
                ];
            })->values();

            return [
                "id_clasificacion" => (int) $c->id_clasificacion,
                "nombre" => $c->nombre,
                "peligros" => $lista
            ];
        })->values();

        return $this->customResponse->is200Response($response, [
            "puede_editar" => $this->puedeEditar($usuario),
            "clasificaciones" => $catalogo
        ]);
    }

    /** POST /seguridad/peligro/save { nombre, consecuencias, id_clasificacion } */
    public function save(Request $request, Response $response)
    {
        if (!($usuario = $this->editor($request))) {
            return $this->customResponse->is400Response($response, "No tiene permiso para modificar el catálogo");
        }

        if ($error = $this->validar($request)) {
            return $this->customResponse->is400Response($response, $error);
        }

        $nombre = $this->limpiar(CustomRequestHandler::getParam($request, "nombre"));
        $idClasificacion = (int) CustomRequestHandler::getParam($request, "id_clasificacion");

        if ($this->existeNombre($usuario->id_empresa, $idClasificacion, $nombre)) {
            return $this->customResponse->is400Response($response, "Ya existe un peligro con ese nombre en la clasificación");
        }

        $peligro = SGPeligros::create([
            "nombre" => $nombre,
            "consecuencias" => trim((string) CustomRequestHandler::getParam($request, "consecuencias")),
            "id_empresa" => $usuario->id_empresa,
            "id_clasificacion" => $idClasificacion,
            "activo" => 1
        ]);

        return $this->customResponse->is200Response($response, ["id_peligro" => (int) $peligro->id_peligro]);
    }

    /** PATCH /seguridad/peligro/{id} { nombre, consecuencias, id_clasificacion } */
    public function update(Request $request, Response $response, $args)
    {
        if (!($usuario = $this->editor($request))) {
            return $this->customResponse->is400Response($response, "No tiene permiso para modificar el catálogo");
        }

        $peligro = $this->peligroDeEmpresa(CustomRequestHandler::routeId($args), $usuario->id_empresa);
        if (!$peligro) {
            return $this->customResponse->is404Response($response, "Peligro no encontrado");
        }

        if ($error = $this->validar($request)) {
            return $this->customResponse->is400Response($response, $error);
        }

        $nombre = $this->limpiar(CustomRequestHandler::getParam($request, "nombre"));
        $idClasificacion = (int) CustomRequestHandler::getParam($request, "id_clasificacion");

        if ($this->existeNombre($usuario->id_empresa, $idClasificacion, $nombre, $peligro->id_peligro)) {
            return $this->customResponse->is400Response($response, "Ya existe un peligro con ese nombre en la clasificación");
        }

        SGPeligros::where("id_peligro", "=", $peligro->id_peligro)->update([
            "nombre" => $nombre,
            "consecuencias" => trim((string) CustomRequestHandler::getParam($request, "consecuencias")),
            "id_clasificacion" => $idClasificacion
        ]);

        return $this->customResponse->is200Response($response, "actualizado");
    }

    /** PATCH /seguridad/peligro/{id}/estado { activo } */
    public function estado(Request $request, Response $response, $args)
    {
        if (!($usuario = $this->editor($request))) {
            return $this->customResponse->is400Response($response, "No tiene permiso para modificar el catálogo");
        }

        $peligro = $this->peligroDeEmpresa(CustomRequestHandler::routeId($args), $usuario->id_empresa);
        if (!$peligro) {
            return $this->customResponse->is404Response($response, "Peligro no encontrado");
        }

        $activo = filter_var(CustomRequestHandler::getParam($request, "activo", false), FILTER_VALIDATE_BOOLEAN);
        SGPeligros::where("id_peligro", "=", $peligro->id_peligro)->update(["activo" => $activo ? 1 : 0]);

        return $this->customResponse->is200Response($response, $activo ? "activado" : "desactivado");
    }

    /** DELETE /seguridad/peligro/deleteById/{id}  (solo si nunca se usó en un permiso) */
    public function deleteById(Request $request, Response $response, $args)
    {
        if (!($usuario = $this->editor($request))) {
            return $this->customResponse->is400Response($response, "No tiene permiso para modificar el catálogo");
        }

        $peligro = $this->peligroDeEmpresa(CustomRequestHandler::routeId($args), $usuario->id_empresa);
        if (!$peligro) {
            return $this->customResponse->is404Response($response, "Peligro no encontrado");
        }

        $usos = SGPermisosPeligros::where("peligro_id", "=", $peligro->id_peligro)->count();
        if ($usos > 0) {
            return $this->customResponse->is400Response($response, "Este peligro está en " . $usos . " permiso(s). Desactívelo en lugar de eliminarlo.");
        }

        SGControles::where("id_peligro", "=", $peligro->id_peligro)->delete();
        SGPeligros::where("id_peligro", "=", $peligro->id_peligro)->delete();

        return $this->customResponse->is200Response($response, "eliminado");
    }

    /**
     * POST /seguridad/peligro/list { id_clasificacion }
     * Lo usa el permiso de trabajo: solo peligros ACTIVOS de la empresa de la sesión.
     */
    public function list(Request $request, Response $response)
    {
        $usuario = AuthUser::fromRequest($request);
        if (!$usuario) {
            return $this->customResponse->is401Response($response, "Sesión no válida");
        }

        $this->validator->validate($request, [
            "id_clasificacion" => v::notEmpty()
        ]);

        if ($this->validator->failed()) {
            return $this->customResponse->is400Response($response, $this->validator->errors);
        }

        $getList = SGPeligros::selectRaw("han_sg_peligros.id_peligro,
                                    han_sg_peligros.nombre,
                                    han_sg_peligros.consecuencias,
                                    han_sg_peligros.id_empresa,
                                    han_sg_peligros.id_clasificacion,
                                    han_sg_clasificacion.nombre as nombreClasificacion")
            ->leftjoin("han_sg_clasificacion", "han_sg_clasificacion.id_clasificacion", "=", "han_sg_peligros.id_clasificacion")
            ->where("han_sg_peligros.id_clasificacion", "=", (int) CustomRequestHandler::getParam($request, "id_clasificacion"))
            ->where("han_sg_peligros.id_empresa", "=", $usuario->id_empresa)
            ->where("han_sg_peligros.activo", "=", 1)
            ->orderBy("han_sg_peligros.nombre")
            ->get();

        return $this->customResponse->is200Response($response, $getList);
    }

    // ------------------------------------------------------------------ helpers

    protected function validar($request)
    {
        $nombre = $this->limpiar(CustomRequestHandler::getParam($request, "nombre"));
        $consecuencias = trim((string) CustomRequestHandler::getParam($request, "consecuencias"));
        $idClasificacion = (int) CustomRequestHandler::getParam($request, "id_clasificacion");

        if (mb_strlen($nombre) < 3 || mb_strlen($nombre) > 75) {
            return "El nombre debe tener entre 3 y 75 caracteres";
        }
        if ($consecuencias === "" || mb_strlen($consecuencias) > 500) {
            return "Describa las consecuencias (máximo 500 caracteres)";
        }
        if (!$idClasificacion || !SGClasificacion::where("id_clasificacion", "=", $idClasificacion)->exists()) {
            return "Seleccione una clasificación válida";
        }
        return null;
    }

    protected function existeNombre($idEmpresa, $idClasificacion, $nombre, $excluir = 0)
    {
        return SGPeligros::where("id_empresa", "=", $idEmpresa)
            ->where("id_clasificacion", "=", $idClasificacion)
            ->where("nombre", "=", $nombre)
            ->where("id_peligro", "!=", $excluir)
            ->exists();
    }

    protected function peligroDeEmpresa($id, $idEmpresa)
    {
        return SGPeligros::where("id_peligro", "=", (int) $id)->where("id_empresa", "=", $idEmpresa)->first();
    }

    protected function puedeEditar($usuario)
    {
        return $usuario && in_array($usuario->role, self::ROLES_EDICION, true);
    }

    protected function editor($request)
    {
        $usuario = AuthUser::fromRequest($request);
        return $this->puedeEditar($usuario) ? $usuario : null;
    }

    protected function limpiar($texto)
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $texto));
    }
}
