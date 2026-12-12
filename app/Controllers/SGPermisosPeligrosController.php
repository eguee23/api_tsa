<?php

namespace App\Controllers;

use App\Models\SGPermisosPeligros;
use App\Models\SGControles;
use App\Models\SGPeligros;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use App\Security\PermisoGuard;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Respect\Validation\Validator as v;
use App\Validation\Validator;
use Illuminate\Database\Capsule\Manager as DB;



class SGPermisosPeligrosController
{

	protected $validator;

	protected $sgPermisosPeligros;

	protected $customResponse;

	protected $sgControles;

	protected $sgPeligros;

	public function __construct()
	{
		$this->validator = new Validator();

		$this->sgPermisosPeligros = new SGPermisosPeligros();

		$this->customResponse = new CustomResponse();

		$this->sgControles = new SGControles();

		$this->sgPeligros = new SGPeligros();
	}

	/**
	 * ENDPOINT POST guarda los peligros del permiso de trabajo
	 * { permiso_id, peligros: [id, id, ...] }   (varios en una sola llamada)
	 * { permiso_id, peligro_id }                (compatibilidad: uno solo)
	 * El usuario sale del token, nunca del body.
	 */
	public function save(Request $request , Response $response)
	{
		$this->validator->validate($request , [
			"permiso_id" => v::notEmpty(),
		]);

		if ($this->validator->failed()) {
			return $this->customResponse->is400Response($response , $this->validator->errors);
		}

		$usuario = AuthUser::fromRequest($request);
		$permiso = PermisoGuard::editable($usuario , CustomRequestHandler::getParam($request , "permiso_id"));

		if (is_string($permiso)) {
			return $this->customResponse->is400Response($response , $permiso);
		}

		$ids = CustomRequestHandler::getParam($request , "peligros");
		if (!is_array($ids)) {
			$uno = CustomRequestHandler::getParam($request , "peligro_id");
			$ids = $uno ? [$uno] : [];
		}
		$ids = array_values(array_unique(array_filter(array_map("intval" , $ids))));

		if (count($ids) == 0) {
			return $this->customResponse->is400Response($response , "Seleccione al menos un peligro");
		}

		// Solo peligros de la empresa del permiso
		$validos = $this->sgPeligros
						->whereIn("id_peligro" , $ids)
						->where("id_empresa" , "=" , $permiso->id_empresa)
						->pluck("id_peligro")
						->map(function($v){ return (int) $v; })
						->all();

		if (count($validos) != count($ids)) {
			return $this->customResponse->is400Response($response , "Hay peligros que no pertenecen a la empresa");
		}

		// Los que ya estaban se ignoran (no es error)
		$existentes = $this->sgPermisosPeligros
						->where("permiso_id" , "=" , $permiso->id_permiso)
						->whereIn("peligro_id" , $ids)
						->pluck("peligro_id")
						->map(function($v){ return (int) $v; })
						->all();

		$nuevos = array_values(array_diff($ids , $existentes));

		if (count($nuevos) > 0) {
			$ahora = date("Y-m-d H:i:s");
			$filas = array_map(function($idPeligro) use ($usuario , $permiso , $ahora) {
				return [
					"usuario_id" => $usuario->id,
					"permiso_id" => $permiso->id_permiso,
					"peligro_id" => $idPeligro,
					"created_at" => $ahora,
					"updated_at" => $ahora
				];
			} , $nuevos);

			DB::connection()->transaction(function() use ($filas) {
				$this->sgPermisosPeligros->insert($filas);
			});
		}

		return $this->customResponse->is200Response($response , ["agregados" => count($nuevos)]);
	}

	/**
	 * function valida si ya fue cargado el peligro en el permiso de trabajo*/
	public function verifyExist($permiso , $peligro)
	{
		return $this->sgPermisosPeligros
					->where("permiso_id" , "=" , $permiso)
					->where("peligro_id" , "=" , $peligro)
					->count() > 0;
	}

	/**
	 * ENDPOINT DELETE eliminar */
	public function delete(Request $request , Response $response , $id)
	{
		$registro = $this->sgPermisosPeligros->where("permiso_peligro_id" , "=" , CustomRequestHandler::routeId($id))->first();

		if (!$registro) {
			return $this->customResponse->is400Response($response , "El peligro no existe en el permiso");
		}

		$permiso = PermisoGuard::editable(AuthUser::fromRequest($request) , $registro->permiso_id);

		if (is_string($permiso)) {
			return $this->customResponse->is400Response($response , $permiso);
		}

		$this->sgPermisosPeligros->where("permiso_peligro_id" , "=" , CustomRequestHandler::routeId($id))->delete();

		return $this->customResponse->is200Response($response , "eliminado");
	}

	/**
	 * ENDPOINT GET listar por permiso (con sus controles)*/
	public function listByPermiso(Request $request , Response  $response , $id)
	{
		$usuario = AuthUser::fromRequest($request);

		$query = $this->sgPermisosPeligros->selectRaw(
								"han_sg_permisos_peligros.permiso_peligro_id,
								han_sg_permisos_peligros.peligro_id,
								peligros.nombre as peligro_nombre,
								peligros.consecuencias as peligro_consecuencias,
								clasificacion.nombre as clasificacion_nombre"
								)->join("han_sg_peligros as peligros" , "peligros.id_peligro" , "=" , "han_sg_permisos_peligros.peligro_id" )
								->join("han_sg_clasificacion as clasificacion" , "clasificacion.id_clasificacion", "=", "peligros.id_clasificacion")
								->join("han_sg_permiso_trabajo as pt" , "pt.id_permiso" , "=" , "han_sg_permisos_peligros.permiso_id")
								->where("han_sg_permisos_peligros.permiso_id" , "=" , CustomRequestHandler::routeId($id));

		// Solo permisos de la empresa del usuario
		if ($usuario) {
			$query->where("pt.id_empresa" , "=" , $usuario->id_empresa);
		}

		$lista = $query->orderBy("clasificacion.nombre")->orderBy("peligros.nombre")->get();

		// Todos los controles en UNA consulta (antes era una por peligro)
		$controles = $this->sgControles
						->whereIn("id_peligro" , $lista->pluck("peligro_id")->all())
						->get()
						->groupBy("id_peligro");

		$responseMessage = array();

		foreach($lista as $item)
		{
			$responseMessage[] = [
				"peligro_nombre" => $item->peligro_nombre,
				"permiso_peligro_id" => $item->permiso_peligro_id,
				"peligro_id" => $item->peligro_id,
				"clasificacion_nombre" => $item->clasificacion_nombre,
				"peligro_consecuencias" => $item->peligro_consecuencias,
				"controles" => isset($controles[$item->peligro_id]) ? $controles[$item->peligro_id]->values() : []
			];
		}

		return $this->customResponse->is200Response($response , $responseMessage);
	}

	/**
	 * Controles de un peligro */
	public function controles($peligro_id)
	{
		return $this->sgControles->where("id_peligro" , "=" , $peligro_id)->get();
	}


}

?>
