<?php

namespace App\Controllers;

use App\Models\SGGeneralidades;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;

/**
 * Generalidades: listas de verificación del permiso (EPP, EPCC, herramientas,
 * condición actual) y de la inspección preoperacional (motocicleta, camioneta).
 *
 * - La empresa sale de la sesión.
 * - Se crean ACTIVAS (antes quedaban con estado 0 y no aparecían en los permisos).
 * - No se borran: se desactivan, para no romper el histórico de permisos.
 * - El tipo no se cambia al editar: movería respuestas antiguas a otra lista.
 */
class SGGeneralidadesController
{
	const TIPOS = [
		"EPP" => "Elementos de protección personal",
		"EPCC" => "Protección contra caídas",
		"Herramientas" => "Herramientas",
		"Condición Actual" => "Condición actual del trabajador",
		"MOTOCICLETA" => "Inspección de motocicleta",
		"CAMIONETA" => "Inspección de camioneta"
	];

	protected $customResponse;

	public function __construct()
	{
		$this->customResponse = new CustomResponse();
	}

	/** GET /seguridad/generalidades/catalogo */
	public function catalogo(Request $request , Response $response)
	{
		$usuario = AuthUser::fromRequest($request);
		if(!$usuario)
		{
			return $this->customResponse->is401Response($response , "Sesión no válida");
		}

		$todas = SGGeneralidades::where("id_empresa" , "=" , $usuario->id_empresa)
					->orderBy("item")
					->orderBy("nombre")
					->get()
					->groupBy("tipo");

		// Tipos conocidos primero (en orden), luego cualquier otro que exista en BD
		$tipos = array_keys(self::TIPOS);
		foreach($todas->keys() as $t)
		{
			if(!in_array($t , $tipos , true)) { $tipos[] = $t; }
		}

		$resultado = array_map(function($tipo) use ($todas) {
			$lista = $todas->get($tipo , collect());
			return [
				"tipo" => $tipo,
				"descripcion" => isset(self::TIPOS[$tipo]) ? self::TIPOS[$tipo] : $tipo,
				"total" => $lista->count(),
				"activas" => $lista->where("estado" , 1)->count(),
				"items" => $lista->pluck("item")->filter()->unique()->sort()->values(),
				"generalidades" => $lista->map(function($g) {
					return [
						"id_generalidades" => (int) $g->id_generalidades,
						"nombre" => $g->nombre,
						"item" => $g->item,
						"activo" => (int) $g->estado === 1
					];
				})->values()
			];
		} , $tipos);

		return $this->customResponse->is200Response($response , [
			"puede_editar" => $this->puedeEditar($usuario),
			"tipos" => $resultado
		]);
	}

	/** POST /seguridad/generalidades/save { nombre , tipo , item } */
	public function save(Request $request , Response $response)
	{
		if(!($usuario = $this->editor($request)))
		{
			return $this->customResponse->is400Response($response , "No tiene permiso para modificar el catálogo");
		}

		$nombre = $this->limpiar(CustomRequestHandler::getParam($request , "nombre"));
		$item = $this->limpiar(CustomRequestHandler::getParam($request , "item"));
		$tipo = trim((string) CustomRequestHandler::getParam($request , "tipo"));

		if(!array_key_exists($tipo , self::TIPOS))
		{
			return $this->customResponse->is400Response($response , "Seleccione un tipo válido");
		}
		$item = $this->normalizarItem($tipo , $item);
		if($error = $this->validar($tipo , $nombre , $item))
		{
			return $this->customResponse->is400Response($response , $error);
		}
		if($this->existe($usuario->id_empresa , $tipo , $nombre , $item))
		{
			return $this->customResponse->is400Response($response , "Ya existe en esa lista y grupo");
		}

		$g = SGGeneralidades::create([
			"nombre" => $nombre,
			"tipo" => $tipo,
			"item" => $item,
			"id_empresa" => $usuario->id_empresa,
			"estado" => 1
		]);

		return $this->customResponse->is200Response($response , ["id_generalidades" => (int) $g->id_generalidades]);
	}

	/** PATCH /seguridad/generalidades/{id} { nombre , item } */
	public function update(Request $request , Response $response , $args)
	{
		if(!($usuario = $this->editor($request)))
		{
			return $this->customResponse->is400Response($response , "No tiene permiso para modificar el catálogo");
		}

		$g = $this->deEmpresa(CustomRequestHandler::routeId($args) , $usuario->id_empresa);
		if(!$g)
		{
			return $this->customResponse->is404Response($response , "No encontrada");
		}

		$nombre = $this->limpiar(CustomRequestHandler::getParam($request , "nombre"));
		$item = $this->limpiar(CustomRequestHandler::getParam($request , "item"));

		$item = $this->normalizarItem($g->tipo , $item);
		if($error = $this->validar($g->tipo , $nombre , $item))
		{
			return $this->customResponse->is400Response($response , $error);
		}
		if($this->existe($usuario->id_empresa , $g->tipo , $nombre , $item , $g->id_generalidades))
		{
			return $this->customResponse->is400Response($response , "Ya existe en esa lista y grupo");
		}

		SGGeneralidades::where("id_generalidades" , "=" , $g->id_generalidades)->update([
			"nombre" => $nombre,
			"item" => $item
		]);

		return $this->customResponse->is200Response($response , "actualizado");
	}

	/** PATCH /seguridad/generalidades/{id}/estado { activo } */
	public function estado(Request $request , Response $response , $args)
	{
		if(!($usuario = $this->editor($request)))
		{
			return $this->customResponse->is400Response($response , "No tiene permiso para modificar el catálogo");
		}

		$g = $this->deEmpresa(CustomRequestHandler::routeId($args) , $usuario->id_empresa);
		if(!$g)
		{
			return $this->customResponse->is404Response($response , "No encontrada");
		}

		$activo = filter_var(CustomRequestHandler::getParam($request , "activo" , false) , FILTER_VALIDATE_BOOLEAN);

		// Las preguntas de condición actual son obligatorias: no dejar la lista vacía
		if(!$activo && $g->tipo === "Condición Actual")
		{
			$restantes = SGGeneralidades::where("id_empresa" , "=" , $usuario->id_empresa)
							->where("tipo" , "=" , $g->tipo)
							->where("estado" , "=" , 1)
							->where("id_generalidades" , "!=" , $g->id_generalidades)
							->count();
			if($restantes === 0)
			{
				return $this->customResponse->is400Response($response , "Debe quedar al menos una pregunta de condición actual activa");
			}
		}

		SGGeneralidades::where("id_generalidades" , "=" , $g->id_generalidades)->update(["estado" => $activo ? 1 : 0]);

		return $this->customResponse->is200Response($response , $activo ? "activada" : "desactivada");
	}

	/** GET /seguridad/generalidades/disct/{id}  (compatibilidad; ignora el id y usa la sesión) */
	public function tipoDisct(Request $request , Response $response , $args)
	{
		$usuario = AuthUser::fromRequest($request);

		$getDistTipo = SGGeneralidades::selectRaw("DISTINCT tipo")
							->where("id_empresa" , "=" , $usuario ? $usuario->id_empresa : 0)
							->get();

		return $this->customResponse->is200Response($response , $getDistTipo);
	}

	/** POST /seguridad/generalidades/findByTipo { tipo }  (compatibilidad) */
	public function findByTipo(Request $request , Response $response)
	{
		$usuario = AuthUser::fromRequest($request);

		$getFindByTipo = SGGeneralidades::where("tipo" , "=" , (string) CustomRequestHandler::getParam($request , "tipo"))
								->where("id_empresa" , "=" , $usuario ? $usuario->id_empresa : 0)
								->get();

		return $this->customResponse->is200Response($response , $getFindByTipo);
	}

	// ---------------------------------------------------------------- helpers

	/** Tipos cuya inspección se agrupa por "item" (sección del formulario preoperacional) */
	const TIPOS_CON_GRUPO = ["MOTOCICLETA" , "CAMIONETA"];

	/**
	 * Condición Actual: el permiso solo carga las de item "Preguntas".
	 * EPP / EPCC / Herramientas: el grupo es opcional (null).
	 */
	protected function normalizarItem($tipo , $item)
	{
		if($tipo === "Condición Actual") { return "Preguntas"; }
		return $item === "" ? null : $item;
	}

	protected function validar($tipo , $nombre , $item)
	{
		if(mb_strlen($nombre) < 2 || mb_strlen($nombre) > 75)
		{
			return "El nombre debe tener entre 2 y 75 caracteres";
		}
		if(in_array($tipo , self::TIPOS_CON_GRUPO , true) && mb_strlen((string) $item) < 2)
		{
			return "Indique la sección de la inspección (p. ej. Luces, Seguridad)";
		}
		if($item !== null && mb_strlen($item) > 45)
		{
			return "El grupo debe tener máximo 45 caracteres";
		}
		return null;
	}

	protected function existe($idEmpresa , $tipo , $nombre , $item , $excluir = 0)
	{
		return SGGeneralidades::where("id_empresa" , "=" , $idEmpresa)
			->where("tipo" , "=" , $tipo)
			->where("nombre" , "=" , $nombre)
			->where(function($q) use ($item) {
				$item === null ? $q->whereNull("item") : $q->where("item" , "=" , $item);
			})
			->where("id_generalidades" , "!=" , $excluir)
			->exists();
	}

	protected function deEmpresa($id , $idEmpresa)
	{
		return SGGeneralidades::where("id_generalidades" , "=" , (int) $id)->where("id_empresa" , "=" , $idEmpresa)->first();
	}

	protected function puedeEditar($usuario)
	{
		return $usuario && in_array($usuario->role , SGPeligroController::ROLES_EDICION , true);
	}

	protected function editor($request)
	{
		$usuario = AuthUser::fromRequest($request);
		return $this->puedeEditar($usuario) ? $usuario : null;
	}

	protected function limpiar($texto)
	{
		return trim(preg_replace('/\s+/u' , ' ' , (string) $texto));
	}
}

?>
