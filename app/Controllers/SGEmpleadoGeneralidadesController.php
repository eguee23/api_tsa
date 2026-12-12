<?php

namespace App\Controllers;

use App\Models\SGEmpleadoGeneralidades;
use App\Models\SGGeneralidades;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Respect\Validation\Validator as v;
use App\Validation\Validator;
use App\Models\SGPermiso;
use App\Models\SGPermisoEmpleado;
use App\Security\AuthUser;



class SGEmpleadoGeneralidadesController
{

	protected $customResponse;

	protected $sgEmpleadoGeneralidades;

	protected $validator;

	protected $generalidades;

	public function __construct()
	{
		$this->customResponse = new CustomResponse();

		$this->sgEmpleadoGeneralidades = new SGEmpleadoGeneralidades();

		$this->validator = new Validator();

		$this->generalidades = new SGGeneralidades();
	}

	/*
	*ENDPOINT POST 
	*/
	public function create(Request $request , Response $response)
	{
		$this->validator->validate($request , [
			"empleado_id" => v::notEmpty(),
			"permiso_id" => v::notEmpty(),
			"tipo" => v::notEmpty(),
			"id_empresa" => v::notEmpty()
		]);

		if($this->validator->failed())
		{
			$responseMessage = $this->validator->errors;

			return $this->customResponse->is400Response($response , $responseMessage);
		}
		// El empleado sale del token, nunca del body
		$usuario = AuthUser::fromRequest($request);
		if(!$usuario)
		{
			return $this->customResponse->is400Response($response , "Usuario no autenticado");
		}
		$empleado = $usuario->id;

		$permiso = CustomRequestHandler::getParam($request  , "permiso_id");

		$getGeneralidadesEmpresa = $this->getListGeneralidades(CustomRequestHandler::getParam($request , "id_empresa") , CustomRequestHandler::getParam($request , "tipo"));

		#create el tipo
		foreach($getGeneralidadesEmpresa as $item)
		{
			$this->sgEmpleadoGeneralidades->create([
				"empleado_id" => $empleado,
				"permiso_id" => $permiso,
				"generalidades_id" => $item->id_generalidades
			]);
		}

		$responseMessage = "creado";

		$this->customResponse->is200Response($response , $responseMessage);
		

	}

	/*
	*ENDPOINT POST 
	*/
	public function findByEmpleadoAndPermisoAndTipo(Request $request , Response $response)
	{
		$this->validator->validate($request , [
			"empleado_id" => v::notEmpty(),
			"permiso_id"	=> v::notEmpty(),
			"tipo" => v::notEmpty(),
		]);

		if($this->validator->failed())
		{
			$responseMessage = $this->validator->failed();

			return $this->customResponse->is400Response($response , $responseMessage);
		}

		$getListGeneralidadesEmpleado = $this->sgEmpleadoGeneralidades->selectRaw("
							han_sg_empleados_generalidades.empleado_generalidades_id ,
							han_sg_empleados_generalidades.active, 
							han_sg_empleados_generalidades.inspeccion,
							han_sg_generalidades.nombre")
		->join("han_sg_generalidades" , "han_sg_generalidades.id_generalidades" , "=" , "han_sg_empleados_generalidades.generalidades_id")
		->where(["han_sg_empleados_generalidades.empleado_id" => CustomRequestHandler::getParam($request , "empleado_id")])
		->where(["han_sg_empleados_generalidades.permiso_id" => CustomRequestHandler::getParam($request , "permiso_id")])
		->where(["han_sg_generalidades.tipo" => CustomRequestHandler::getParam($request , "tipo")])
		->get();

		$this->customResponse->is200Response($response , $getListGeneralidadesEmpleado);
	}

	/**
	 * buscar por EPPC null, buscar por EPP null
	 * POST*/
	public function findByEmpleadoPermisoTrabajoIsNotNull(Request $request , Response $response)
	{
			$this->validator->validate($request , [
			"empleado_id" => v::notEmpty(),
			"permiso_id"	=> v::notEmpty(),
			"tipo" => v::notEmpty(),
		]);

		if($this->validator->failed())
		{
			$responseMessage = $this->validator->failed();

			return $this->customResponse->is400Response($response , $responseMessage);
		}
		try{
			$getList = $this->sgEmpleadoGeneralidades->selectRaw("
							han_sg_empleados_generalidades.empleado_generalidades_id ,
							han_sg_empleados_generalidades.active, 
							han_sg_empleados_generalidades.inspeccion,
							han_sg_generalidades.nombre")->join("han_sg_generalidades" , "han_sg_generalidades.id_generalidades" , "=" , "han_sg_empleados_generalidades.generalidades_id")
		->where(["han_sg_empleados_generalidades.empleado_id" => CustomRequestHandler::getParam($request , "empleado_id")])
		->where(["han_sg_empleados_generalidades.permiso_id" => CustomRequestHandler::getParam($request , "permiso_id")])
		->where(["han_sg_generalidades.tipo" => CustomRequestHandler::getParam($request , "tipo")])
		->whereNotNull("han_sg_empleados_generalidades.inspeccion")
		->get();

		$this->customResponse->is200Response($response , $getList);


		}catch(Exception $e)
		{
			$this->customResponse->is400Response($response , $e->getMessage());
		}
	}
	/*
	*ENDPOINT PATCH 
	**/
	public function editActive(Request $request , Response $response , $id)
	{
		 $this->validator->validate($request , [
		 	"active" => v::notEmpty()
		 ]);

		 if ($this->validator->failed()) {
		 	
		 	$responseMessage = $this->validator->errors;

		 	return $this->customResponse->is400Response($response , $responseMessage);
		 }

		// Solo el dueño de la fila, con el permiso abierto
		$usuario = AuthUser::fromRequest($request);
		$fila = $this->sgEmpleadoGeneralidades->where("empleado_generalidades_id" , "=" , CustomRequestHandler::routeId($id))->first();

		if(!$usuario || !$fila || $fila->empleado_id != $usuario->id)
		{
			return $this->customResponse->is400Response($response , "Elemento no encontrado");
		}

		$acceso = $this->accesoPreoperacional($usuario , $fila->permiso_id);
		if(is_string($acceso) || $acceso->estado != 1)
		{
			return $this->customResponse->is400Response($response , is_string($acceso) ? $acceso : "El permiso no está abierto");
		}

		$this->sgEmpleadoGeneralidades->where("empleado_generalidades_id" , "=" , $fila->empleado_generalidades_id)->update([

			"active" => CustomRequestHandler::getParam($request , "active"),
			"inspeccion" => CustomRequestHandler::getParam($request , "inspeccion"),
		]);

		$responseMessage = "actualizado";

		$this->customResponse->is200Response($response , $responseMessage);
	}
	 

	/* ====================================================================
	 * PREOPERACIONAL (EPP / EPCC / Herramientas) — carga y guardado en bloque
	 * ==================================================================== */

	const TIPOS = ["EPP" , "EPCC" , "Herramientas"];

	/**
	 * ENDPOINT POST /empleadoGeneralidades/preoperacional  { permiso_id }
	 * Devuelve en UNA llamada las tres secciones del usuario autenticado.
	 * Si faltan filas (primera vez o ítems nuevos) las crea con un solo INSERT.
	 */
	public function preoperacional(Request $request , Response $response)
	{
		$usuario = AuthUser::fromRequest($request);
		$acceso = $this->accesoPreoperacional($usuario , CustomRequestHandler::getParam($request , "permiso_id"));

		if(is_string($acceso))
		{
			return $this->customResponse->is400Response($response , $acceso);
		}

		$permiso = $acceso;
		$editable = $permiso->estado == 1;

		$filas = $this->filasPreoperacional($usuario->id , $permiso->id_permiso);

		if($editable)
		{
			$tiene = $filas->pluck("generalidades_id")->map(function($v){ return (int) $v; })->all();

			$faltantes = $this->generalidades
							->where("id_empresa" , "=" , $permiso->id_empresa)
							->whereIn("tipo" , self::TIPOS)
							->where("estado" , "=" , 1)
							->whereNotIn("id_generalidades" , count($tiene) ? $tiene : [0])
							->pluck("id_generalidades")
							->all();

			if(count($faltantes) > 0)
			{
				$hoy = date("Y-m-d");
				$this->sgEmpleadoGeneralidades->insert(array_map(function($idGen) use ($usuario , $permiso , $hoy) {
					return [
						"empleado_id" => $usuario->id,
						"permiso_id" => $permiso->id_permiso,
						"generalidades_id" => $idGen,
						"active" => "N",
						"created_at" => $hoy,
						"updated_at" => $hoy
					];
				} , $faltantes));

				$filas = $this->filasPreoperacional($usuario->id , $permiso->id_permiso);
			}
		}

		$secciones = [];
		foreach(self::TIPOS as $tipo) { $secciones[$tipo] = []; }

		foreach($filas as $f)
		{
			$secciones[$f->tipo][] = [
				"id" => (int) $f->empleado_generalidades_id,
				"nombre" => $f->nombre,
				"inspeccion" => $f->active == "Y" ? $f->inspeccion : null,
				"no_aplica" => $this->esNoAplica($f->nombre)
			];
		}

		$result = new \stdClass();
		$result->editable = $editable;
		$result->secciones = $secciones;

		return $this->customResponse->is200Response($response , $result);
	}

	/**
	 * ENDPOINT POST /empleadoGeneralidades/preoperacional/guardar
	 * { permiso_id, items: [ { id, inspeccion: "Bueno" | "Malo" | null } ] }
	 * Guarda solo los cambios, con máximo 3 UPDATE sin importar cuántos ítems.
	 */
	public function guardarPreoperacional(Request $request , Response $response)
	{
		$usuario = AuthUser::fromRequest($request);
		$acceso = $this->accesoPreoperacional($usuario , CustomRequestHandler::getParam($request , "permiso_id"));

		if(is_string($acceso))
		{
			return $this->customResponse->is400Response($response , $acceso);
		}

		$permiso = $acceso;

		if($permiso->estado != 1)
		{
			return $this->customResponse->is400Response($response , "El permiso no está abierto");
		}

		$items = CustomRequestHandler::getParam($request , "items");

		if(!is_array($items) || count($items) == 0)
		{
			return $this->customResponse->is400Response($response , "No hay cambios para guardar");
		}

		// Estado actual del usuario en este permiso (una consulta)
		$actual = [];
		foreach($this->filasPreoperacional($usuario->id , $permiso->id_permiso) as $f)
		{
			$actual[(int) $f->empleado_generalidades_id] = [
				"tipo" => $f->tipo,
				"no_aplica" => $this->esNoAplica($f->nombre),
				"inspeccion" => $f->active == "Y" ? $f->inspeccion : null
			];
		}

		$cambios = [];
		foreach($items as $item)
		{
			$item = (array) $item;
			$id = isset($item["id"]) ? (int) $item["id"] : 0;
			$valor = array_key_exists("inspeccion" , $item) ? $item["inspeccion"] : null;

			if(!isset($actual[$id]))
			{
				return $this->customResponse->is400Response($response , "Hay elementos que no pertenecen a su preoperacional");
			}
			if($valor !== null && !in_array($valor , ["Bueno" , "Malo"] , true))
			{
				return $this->customResponse->is400Response($response , "Valor de inspección inválido");
			}
			if($actual[$id]["no_aplica"] && $valor === "Malo")
			{
				return $this->customResponse->is400Response($response , "'No aplica' no puede marcarse como Malo");
			}

			$cambios[$id] = $valor;
			$actual[$id]["inspeccion"] = $valor;
		}

		// Regla: en cada sección, "No aplica" excluye a los demás elementos
		foreach(self::TIPOS as $tipo)
		{
			$noAplica = false;
			$otros = 0;
			foreach($actual as $fila)
			{
				if($fila["tipo"] != $tipo || $fila["inspeccion"] === null) { continue; }
				if($fila["no_aplica"]) { $noAplica = true; } else { $otros++; }
			}
			if($noAplica && $otros > 0)
			{
				return $this->customResponse->is400Response($response , "En $tipo no puede marcar 'No aplica' junto con otros elementos");
			}
		}

		$grupos = ["Bueno" => [] , "Malo" => [] , "ninguno" => []];
		foreach($cambios as $id => $valor)
		{
			$grupos[$valor === null ? "ninguno" : $valor][] = $id;
		}

		$hoy = date("Y-m-d");
		foreach($grupos as $clave => $ids)
		{
			if(count($ids) == 0) { continue; }

			$this->sgEmpleadoGeneralidades
				->where("empleado_id" , "=" , $usuario->id)
				->where("permiso_id" , "=" , $permiso->id_permiso)
				->whereIn("empleado_generalidades_id" , $ids)
				->update([
					"active" => $clave == "ninguno" ? "N" : "Y",
					"inspeccion" => $clave == "ninguno" ? null : $clave,
					"updated_at" => $hoy
				]);
		}

		return $this->customResponse->is200Response($response , ["guardados" => count($cambios)]);
	}

	/**
	 * El permiso debe ser de la empresa del usuario y el usuario integrante del permiso.
	 * @return SGPermiso|string
	 */
	private function accesoPreoperacional($usuario , $permiso_id)
	{
		if(!$usuario)
		{
			return "Usuario no autenticado";
		}

		$permiso = SGPermiso::where("id_permiso" , "=" , (int) $permiso_id)
					->where("id_empresa" , "=" , $usuario->id_empresa)
					->first();

		if(!$permiso)
		{
			return "Permiso no encontrado";
		}

		$integrante = SGPermisoEmpleado::where("id_permiso_trabajo" , "=" , $permiso->id_permiso)
						->where("id_user" , "=" , $usuario->id)
						->count();

		if($integrante == 0)
		{
			return "No es integrante de este permiso";
		}

		return $permiso;
	}

	private function filasPreoperacional($empleado_id , $permiso_id)
	{
		return $this->sgEmpleadoGeneralidades->selectRaw("
					han_sg_empleados_generalidades.empleado_generalidades_id,
					han_sg_empleados_generalidades.generalidades_id,
					han_sg_empleados_generalidades.active,
					han_sg_empleados_generalidades.inspeccion,
					han_sg_generalidades.nombre,
					han_sg_generalidades.tipo")
				->join("han_sg_generalidades" , "han_sg_generalidades.id_generalidades" , "=" , "han_sg_empleados_generalidades.generalidades_id")
				->where("han_sg_empleados_generalidades.empleado_id" , "=" , $empleado_id)
				->where("han_sg_empleados_generalidades.permiso_id" , "=" , $permiso_id)
				->whereIn("han_sg_generalidades.tipo" , self::TIPOS)
				->orderBy("han_sg_generalidades.nombre")
				->get();
	}

	private function esNoAplica($nombre)
	{
		return strtolower(trim((string) $nombre)) === "no aplica";
	}

	public function getListGeneralidades($id_empresa , $tipo)
	{
		$getListGeneralidades = $this->generalidades
									->where("tipo" , "=" , $tipo)
									->where("id_empresa" , "=" , $id_empresa)
									->where("estado" , "=" , 1)
									->get();

		return $getListGeneralidades;
	}


	//

}