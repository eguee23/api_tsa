<?php

namespace App\Controllers;

use App\Models\SGPermiso;
use App\Models\SGPermisoVehiculo;
use App\Models\SGPermisoEmpleado;
use App\Models\SGGeneralidades;
use App\Models\SGVehiculos;
use App\Models\SGVehiculosGeneralidades;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use App\Security\PermisoGuard;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Respect\Validation\Validator as v;
use App\Validation\Validator;
use Illuminate\Database\QueryException;



class SGPermisosVehiculoController
{
	const ITEM_TRAILER = "Inspección de trailer";

	protected $validator;

	protected $permisoVehiculo;

	protected $customResponse;

	protected $generalidades;

	protected $vehiculoGeneralidades;

	public function __construct()
	{
		$this->validator = new Validator();

		$this->permisoVehiculo = new SGPermisoVehiculo();

		$this->customResponse = new CustomResponse();

		$this->generalidades = new SGGeneralidades();

		$this->vehiculoGeneralidades = new SGVehiculosGeneralidades();
	}

	/* ====================================================================
	 * PANEL DE INSPECCIÓN — todo lo que necesita la pantalla en 1 llamada
	 * ==================================================================== */

	/**
	 * ENDPOINT POST /permisosVehiculos/panel  { permiso_id }
	 * Devuelve: permiso, si es editable, vehículos del permiso con su inspección
	 * completa, conductores posibles (integrantes) y vehículos de la empresa
	 * (con su último kilometraje) para el selector. 5 consultas en total.
	 */
	public function panel(Request $request , Response $response)
	{
		$usuario = AuthUser::fromRequest($request);

		if(!$usuario)
		{
			return $this->customResponse->is400Response($response , "Usuario no autenticado");
		}

		$permiso = SGPermiso::where("id_permiso" , "=" , (int) CustomRequestHandler::getParam($request , "permiso_id"))
					->where("id_empresa" , "=" , $usuario->id_empresa)
					->first();

		if(!$permiso)
		{
			return $this->customResponse->is404Response($response , "Permiso no encontrado");
		}

		$editable = !is_string(PermisoGuard::editable($usuario , $permiso->id_permiso));

		// 1) vehículos activos del permiso
		$vehiculos = $this->permisoVehiculo->selectRaw("
						han_sg_permisos_vehiculos.permiso_vehiculo_id,
						han_sg_permisos_vehiculos.vehiculo_id,
						han_sg_permisos_vehiculos.conductor_id,
						han_sg_permisos_vehiculos.kilometro,
						han_sg_vehiculos.vehiculo_placa,
						han_sg_vehiculos.vehiculo_tipo,
						han_sg_vehiculos.vehiculo_nombre_tarjeta,
						han_sg_vehiculos.vehiculo_color,
						users.user as conductor")
					->join("han_sg_vehiculos" , "han_sg_vehiculos.vehiculo_id" , "=" , "han_sg_permisos_vehiculos.vehiculo_id")
					->leftJoin("users" , "users.id" , "=" , "han_sg_permisos_vehiculos.conductor_id")
					->where("han_sg_permisos_vehiculos.permiso_id" , "=" , $permiso->id_permiso)
					->where("han_sg_permisos_vehiculos.estado" , "=" , 1)
					->orderBy("han_sg_permisos_vehiculos.permiso_vehiculo_id")
					->get();

		// 2) inspección de TODOS esos vehículos en una sola consulta
		$items = collect();
		if($vehiculos->count() > 0)
		{
			$items = $this->vehiculoGeneralidades->selectRaw("
						han_sg_vehiculos_generalidades.vehiculo_generalidades_id,
						han_sg_vehiculos_generalidades.permiso_vehiculo_id,
						han_sg_vehiculos_generalidades.inspeccion,
						han_sg_generalidades.nombre,
						han_sg_generalidades.item")
					->join("han_sg_generalidades" , "han_sg_generalidades.id_generalidades" , "=" , "han_sg_vehiculos_generalidades.generalidades_id")
					->whereIn("han_sg_vehiculos_generalidades.permiso_vehiculo_id" , $vehiculos->pluck("permiso_vehiculo_id")->all())
					->orderBy("han_sg_generalidades.item")
					->orderBy("han_sg_generalidades.id_generalidades")
					->get()
					->groupBy("permiso_vehiculo_id");
		}

		$listaVehiculos = [];
		foreach($vehiculos as $v)
		{
			$inspeccion = [];
			foreach(($items[$v->permiso_vehiculo_id] ?? []) as $i)
			{
				$inspeccion[] = [
					"id" => (int) $i->vehiculo_generalidades_id,
					"nombre" => $i->nombre,
					"categoria" => $i->item ?: "Otros",
					"inspeccion" => $i->inspeccion
				];
			}

			$listaVehiculos[] = [
				"permiso_vehiculo_id" => (int) $v->permiso_vehiculo_id,
				"vehiculo_id" => (int) $v->vehiculo_id,
				"placa" => $v->vehiculo_placa,
				"tipo" => $v->vehiculo_tipo,
				"tarjeta" => $v->vehiculo_nombre_tarjeta,
				"color" => $v->vehiculo_color,
				"conductor_id" => $v->conductor_id ? (int) $v->conductor_id : null,
				"conductor" => $v->conductor,
				"kilometro" => $v->kilometro !== null ? (float) $v->kilometro : null,
				"inspeccion" => $inspeccion
			];
		}

		$result = new \stdClass();
		$result->permiso = [
			"id_permiso" => (int) $permiso->id_permiso,
			"prefijo" => $permiso->prefijo,
			"indicativo" => $permiso->indicativo,
			"estado" => (int) $permiso->estado,
			"lugar_de_trabajo" => $permiso->lugar_de_trabajo
		];
		$result->editable = $editable;
		$result->vehiculos = $listaVehiculos;

		if($editable)
		{
			// 3) conductores posibles: integrantes del permiso
			$result->conductores = SGPermisoEmpleado::selectRaw("users.id , users.user")
							->join("users" , "users.id" , "=" , "han_sg_permisos_empleados.id_user")
							->where("han_sg_permisos_empleados.id_permiso_trabajo" , "=" , $permiso->id_permiso)
							->orderBy("users.user")
							->get();

			// 4) vehículos de la empresa + 5) último kilometraje registrado de cada uno
			$ultimos = $this->permisoVehiculo->selectRaw("vehiculo_id , MAX(kilometro) as ultimo_km")
							->where("estado" , "=" , 1)
							->groupBy("vehiculo_id")
							->pluck("ultimo_km" , "vehiculo_id");

			$result->flota = SGVehiculos::selectRaw("vehiculo_id , vehiculo_placa , vehiculo_tipo , vehiculo_color , vehiculo_cilindraje")
							->where("id_empresa" , "=" , $permiso->id_empresa)
							->orderBy("vehiculo_placa")
							->get()
							->map(function($f) use ($ultimos) {
								$f->ultimo_km = isset($ultimos[$f->vehiculo_id]) ? (float) $ultimos[$f->vehiculo_id] : null;
								return $f;
							});
		}
		else
		{
			$result->conductores = [];
			$result->flota = [];
		}

		return $this->customResponse->is200Response($response , $result);
	}

	/**
	 * ENDPOINT POST /permisosVehiculos/inspeccion/guardar
	 * { permiso_vehiculo_id, items: [ { id, inspeccion: "Bueno"|"Malo"|"Na"|null } ] }
	 * Guarda todos los cambios con máximo 4 UPDATE.
	 */
	public function guardarInspeccion(Request $request , Response $response)
	{
		$acceso = PermisoGuard::editableVehiculo(AuthUser::fromRequest($request) , CustomRequestHandler::getParam($request , "permiso_vehiculo_id"));

		if(is_string($acceso))
		{
			return $this->customResponse->is400Response($response , $acceso);
		}

		list($vehiculo , $permiso) = $acceso;

		$items = CustomRequestHandler::getParam($request , "items");

		if(!is_array($items) || count($items) == 0)
		{
			return $this->customResponse->is400Response($response , "No hay cambios para guardar");
		}

		// Ítems de este vehículo con su categoría (1 consulta)
		$propios = [];
		$filas = $this->vehiculoGeneralidades->selectRaw("han_sg_vehiculos_generalidades.vehiculo_generalidades_id , han_sg_generalidades.item")
					->join("han_sg_generalidades" , "han_sg_generalidades.id_generalidades" , "=" , "han_sg_vehiculos_generalidades.generalidades_id")
					->where("han_sg_vehiculos_generalidades.permiso_vehiculo_id" , "=" , $vehiculo->permiso_vehiculo_id)
					->get();
		foreach($filas as $f)
		{
			$propios[(int) $f->vehiculo_generalidades_id] = $f->item;
		}

		$grupos = ["Bueno" => [] , "Malo" => [] , "Na" => [] , "ninguno" => []];

		foreach($items as $item)
		{
			$item = (array) $item;
			$id = isset($item["id"]) ? (int) $item["id"] : 0;
			$valor = array_key_exists("inspeccion" , $item) ? $item["inspeccion"] : null;

			if(!array_key_exists($id , $propios))
			{
				return $this->customResponse->is400Response($response , "Hay ítems que no pertenecen a este vehículo");
			}
			if($valor !== null && !in_array($valor , ["Bueno" , "Malo" , "Na"] , true))
			{
				return $this->customResponse->is400Response($response , "Valor de inspección inválido");
			}
			// "No aplica" solo existe para la inspección de trailer
			if($valor === "Na" && $propios[$id] !== self::ITEM_TRAILER)
			{
				return $this->customResponse->is400Response($response , "'No aplica' solo se permite en la inspección de trailer");
			}

			$grupos[$valor === null ? "ninguno" : $valor][] = $id;
		}

		$hoy = date("Y-m-d");
		foreach($grupos as $clave => $ids)
		{
			if(count($ids) == 0) { continue; }

			$this->vehiculoGeneralidades
				->where("permiso_vehiculo_id" , "=" , $vehiculo->permiso_vehiculo_id)
				->whereIn("vehiculo_generalidades_id" , $ids)
				->update([
					"inspeccion" => $clave == "ninguno" ? null : $clave,
					"updated_at" => $hoy
				]);
		}

		return $this->customResponse->is200Response($response , ["guardados" => count($items)]);
	}

	/**
	 * ENDPOINT save  { permiso_id, vehiculo_id, conductor_id, kilometraje }
	 * El tipo y la empresa se toman del vehículo en la base de datos.
	 */
	public function save(Request $request , Response $response)
	{
		$this->validator->validate($request , [
			"permiso_id" => v::notEmpty(),
			"vehiculo_id" => v::notEmpty(),
			"conductor_id" => v::notEmpty(),
			"kilometraje" => v::notEmpty()
		]);

		if ($this->validator->failed()) {
			return $this->customResponse->is400Response($response , $this->validator->errors);
		}

		$permiso = PermisoGuard::editable(AuthUser::fromRequest($request) , CustomRequestHandler::getParam($request , "permiso_id"));

		if(is_string($permiso))
		{
			return $this->customResponse->is400Response($response , $permiso);
		}

		$kilometraje = CustomRequestHandler::getParam($request , "kilometraje");
		if(!is_numeric($kilometraje) || $kilometraje <= 0)
		{
			return $this->customResponse->is400Response($response , "El kilometraje debe ser mayor que cero");
		}

		$vehiculo = SGVehiculos::where("vehiculo_id" , "=" , (int) CustomRequestHandler::getParam($request , "vehiculo_id"))
						->where("id_empresa" , "=" , $permiso->id_empresa)
						->first();

		if(!$vehiculo)
		{
			return $this->customResponse->is400Response($response , "El vehículo no pertenece a la empresa");
		}

		$conductor_id = (int) CustomRequestHandler::getParam($request , "conductor_id");
		$esIntegrante = SGPermisoEmpleado::where("id_permiso_trabajo" , "=" , $permiso->id_permiso)
							->where("id_user" , "=" , $conductor_id)
							->count();

		if($esIntegrante == 0)
		{
			return $this->customResponse->is400Response($response , "El conductor debe ser integrante del permiso");
		}

		$repetido = $this->permisoVehiculo
						->where("permiso_id" , "=" , $permiso->id_permiso)
						->where("vehiculo_id" , "=" , $vehiculo->vehiculo_id)
						->where("estado" , "=" , 1)
						->count();

		if($repetido > 0)
		{
			return $this->customResponse->is400Response($response , "El vehículo ".$vehiculo->vehiculo_placa." ya está en este permiso");
		}

		$generalidades = $this->generalidades
							->where("id_empresa" , "=" , $permiso->id_empresa)
							->where("tipo" , "=" , $vehiculo->vehiculo_tipo)
							->where("estado" , "=" , 1)
							->pluck("id_generalidades")
							->all();

		if(count($generalidades) == 0)
		{
			return $this->customResponse->is400Response($response , "No hay inspección configurada para vehículos tipo ".$vehiculo->vehiculo_tipo);
		}

		try{
			$insert = $this->permisoVehiculo->create([
				"permiso_id" => $permiso->id_permiso,
				"vehiculo_id" => $vehiculo->vehiculo_id,
				"conductor_id" => $conductor_id,
				"estado" => 1,
				"kilometro" => $kilometraje,
				"observaciones" => ""
			]);

			$id = $insert->id;
			$hoy = date("Y-m-d");

			// Un solo INSERT para todos los ítems de inspección
			$this->vehiculoGeneralidades->insert(array_map(function($idGen) use ($id , $hoy) {
				return [
					"permiso_vehiculo_id" => $id,
					"generalidades_id" => $idGen,
					"created_at" => $hoy,
					"updated_at" => $hoy
				];
			} , $generalidades));

			return $this->customResponse->is200Response($response , ["permiso_vehiculo_id" => $id]);

		}catch(QueryException $e)
		{
			return $this->customResponse->is400Response($response , "No se pudo agregar el vehículo");
		}
	}

	public function getGeneralidades($tipo , $idempresa)
	{
		return $this->generalidades->where("id_empresa" , "=" , $idempresa)->where("tipo" , "=" , $tipo)->where("estado" , "=" , 1)->get();
	}

	/**
	 * ENDPOINT GET findByPermiso (se mantiene por compatibilidad)
	 */
	public function findByPermiso(Request $request , Response $response , $id)
	{
		$usuario = AuthUser::fromRequest($request);

		$query = $this->permisoVehiculo->selectRaw("han_sg_permisos_vehiculos.* , han_sg_vehiculos.*, users.user")
			->join("han_sg_vehiculos" , "han_sg_vehiculos.vehiculo_id" , "=" ,"han_sg_permisos_vehiculos.vehiculo_id")
			->leftjoin("users", "han_sg_permisos_vehiculos.conductor_id" ,"=", "users.id")
			->where("han_sg_permisos_vehiculos.permiso_id" , "=" , CustomRequestHandler::routeId($id))
			->where("han_sg_permisos_vehiculos.estado" , "=" , "1");

		if($usuario)
		{
			$query->where("han_sg_vehiculos.id_empresa" , "=" , $usuario->id_empresa);
		}

		return $this->customResponse->is200Response($response , $query->get());
	}

	/**
	 * ENDPOINT DELETE: desactiva el vehículo del permiso (no lo borra)*/
	public function delete(Request $request , Response $response ,  $id)
	{
		$acceso = PermisoGuard::editableVehiculo(AuthUser::fromRequest($request) , CustomRequestHandler::routeId($id));

		if(is_string($acceso))
		{
			return $this->customResponse->is400Response($response , $acceso);
		}

		$this->permisoVehiculo
			->where("permiso_vehiculo_id" , "=" , $acceso[0]->permiso_vehiculo_id)
			->update(["estado" => 0]);

		return $this->customResponse->is200Response($response , "eliminado");
	}

	/**
	 * ENDPOINT PATCH actualizando conductor, observaciones*/
	public function updated(Request $request , Response $response , $id)
	{
		$acceso = PermisoGuard::editableVehiculo(AuthUser::fromRequest($request) , CustomRequestHandler::routeId($id));

		if(is_string($acceso))
		{
			return $this->customResponse->is400Response($response , $acceso);
		}

		list($vehiculo , $permiso) = $acceso;

		$conductor_id = (int) CustomRequestHandler::getParam($request , "conductor_id");
		if($conductor_id)
		{
			$esIntegrante = SGPermisoEmpleado::where("id_permiso_trabajo" , "=" , $permiso->id_permiso)
								->where("id_user" , "=" , $conductor_id)
								->count();
			if($esIntegrante == 0)
			{
				return $this->customResponse->is400Response($response , "El conductor debe ser integrante del permiso");
			}
		}

		$this->permisoVehiculo->where("permiso_vehiculo_id" , "=" , $vehiculo->permiso_vehiculo_id)->update([
			"observaciones" => (string) CustomRequestHandler::getParam($request , "observaciones" , ""),
			"conductor_id" => $conductor_id ?: $vehiculo->conductor_id,
		]);

		return $this->customResponse->is200Response($response , "actualizado");
	}

}
