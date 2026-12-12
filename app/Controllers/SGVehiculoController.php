<?php


namespace App\Controllers;

use App\Models\SGDocumentos;
use App\Models\SGPermisoVehiculo;
use App\Models\SGVehiculos;
use App\Models\Usuario;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use App\Services\Kilometraje;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Exception;

/**
 * Vehículos de la empresa. La empresa SIEMPRE sale de la sesión
 * (los {id} de empresa que aún envía el front se ignoran).
 */
class SGVehiculoController
{
	const TIPOS = ["MOTOCICLETA" , "CAMIONETA"];
	const DOCUMENTOS = ["SOAT" , "TECNOMECANICA"];
	const DIAS_POR_VENCER = 30;

	protected $customResponse;

	public function __construct()
	{
		$this->customResponse = new CustomResponse();
	}

	/** POST /seguridad/vehiculo/save */
	public function save(Request $request , Response $response)
	{
		$usuario = AuthUser::fromRequest($request);
		if(!$usuario)
		{
			return $this->customResponse->is401Response($response , "Sesión no válida");
		}

		$datos = $this->datos($request);
		if($error = $this->validar($datos , $usuario->id_empresa))
		{
			return $this->customResponse->is400Response($response , $error);
		}

		if($this->placaExist($datos["vehiculo_placa"]))
		{
			return $this->customResponse->is400Response($response , "La placa ".$datos["vehiculo_placa"]." ya está registrada");
		}

		$datos["id_empresa"] = $usuario->id_empresa;
		$datos["fecha"] = date("Y-m-d");
		SGVehiculos::create($datos);

		return $this->customResponse->is200Response($response , "creado");
	}

	/** PATCH /seguridad/vehiculo/updated/{id} */
	public function updated(Request $request , Response $response , $args)
	{
		$usuario = AuthUser::fromRequest($request);
		$vehiculo = $usuario ? $this->deEmpresa(CustomRequestHandler::routeId($args) , $usuario->id_empresa) : null;
		if(!$vehiculo)
		{
			return $this->customResponse->is404Response($response , "Vehículo no encontrado");
		}

		$datos = $this->datos($request);
		if($error = $this->validar($datos , $usuario->id_empresa))
		{
			return $this->customResponse->is400Response($response , $error);
		}

		// Antes se rechazaba siempre porque la placa "ya existía" (era la del mismo vehículo)
		if($this->placaExist($datos["vehiculo_placa"] , $vehiculo->vehiculo_id))
		{
			return $this->customResponse->is400Response($response , "La placa ".$datos["vehiculo_placa"]." ya está registrada en otro vehículo");
		}

		SGVehiculos::where("vehiculo_id" , "=" , $vehiculo->vehiculo_id)->update($datos);

		return $this->customResponse->is200Response($response , "Actualizado");
	}

	/** GET /seguridad/vehiculo/listFindByIdUsuario/{id} */
	public function listFindByIdUsuario(Request $request , Response $response , $args)
	{
		$usuario = AuthUser::fromRequest($request);

		$lista = SGVehiculos::where("id_usuario" , "=" , CustomRequestHandler::routeId($args))
					->where("id_empresa" , "=" , $usuario ? $usuario->id_empresa : 0)
					->get();

		return $this->customResponse->is200Response($response , $lista);
	}

	/** GET /seguridad/vehiculo/findById/{id}  (arreglo, por compatibilidad con el formulario) */
	public function findById(Request $request , Response $response , $args)
	{
		$usuario = AuthUser::fromRequest($request);
		$vehiculo = $usuario ? $this->deEmpresa(CustomRequestHandler::routeId($args) , $usuario->id_empresa) : null;

		return $this->customResponse->is200Response($response , $vehiculo ? [$vehiculo] : []);
	}

	/**
	 * GET /seguridad/vehiculo/listFindByEmpresa/{id}
	 * Flota de la empresa con estado de documentos y último uso.
	 */
	public function listFindByEmpresa(Request $request , Response $response)
	{
		$usuario = AuthUser::fromRequest($request);
		if(!$usuario)
		{
			return $this->customResponse->is401Response($response , "Sesión no válida");
		}

		$vehiculos = SGVehiculos::selectRaw("han_sg_vehiculos.vehiculo_id ,
												han_sg_vehiculos.vehiculo_nombre_tarjeta,
												han_sg_vehiculos.vehiculo_color,
												han_sg_vehiculos.vehiculo_placa,
												han_sg_vehiculos.vehiculo_tipo,
												han_sg_vehiculos.vehiculo_modelo,
												han_sg_vehiculos.vehiculo_cilindraje,
												han_sg_vehiculos.id_usuario,
												han_marca.marca_nombre,
												users.user")
							->leftJoin("han_marca" , "han_marca.id_marca" , "=" , "han_sg_vehiculos.id_marca")
							->leftJoin("users" , "users.id" , "=" , "han_sg_vehiculos.id_usuario")
							->where("han_sg_vehiculos.id_empresa" , "=" , $usuario->id_empresa)
							->orderBy("han_sg_vehiculos.vehiculo_placa")
							->get();

		$ids = $vehiculos->pluck("vehiculo_id")->all();

		$documentos = $this->documentosVigentes($ids);
		$uso = $this->ultimoUso($ids);

		// Odómetro actual: última lectura confiable (descarta errores de digitación)
		$odometros = Kilometraje::lecturaPrevia($ids , date("Y-m-d" , strtotime("+1 day")) ,
						$vehiculos->pluck("vehiculo_tipo" , "vehiculo_id")->all());

		$lista = $vehiculos->map(function($v) use ($documentos , $uso , $odometros) {
			$datos = $v->toArray();
			$datos["documentos"] = [];
			foreach(self::DOCUMENTOS as $tipo)
			{
				$fin = isset($documentos[$v->vehiculo_id][$tipo]) ? $documentos[$v->vehiculo_id][$tipo] : null;
				$datos["documentos"][$tipo] = $this->estadoDocumento($fin);
			}
			$u = isset($uso[$v->vehiculo_id]) ? $uso[$v->vehiculo_id] : null;
			$datos["ultimo_uso"] = $u ? $u["fecha"] : null;
			$datos["ultimo_km"] = isset($odometros[$v->vehiculo_id]) ? $odometros[$v->vehiculo_id] : null;
			$datos["usos_30d"] = $u ? $u["usos_30d"] : 0;
			return $datos;
		})->values();

		return $this->customResponse->is200Response($response , $lista);
	}

	/** DELETE /seguridad/vehiculo/delete/{id}  (solo si nunca se usó en un permiso) */
	public function deleteById(Request $request , Response $response , $args)
	{
		$usuario = AuthUser::fromRequest($request);
		$vehiculo = $usuario ? $this->deEmpresa(CustomRequestHandler::routeId($args) , $usuario->id_empresa) : null;
		if(!$vehiculo)
		{
			return $this->customResponse->is404Response($response , "Vehículo no encontrado");
		}

		$usos = SGPermisoVehiculo::where("vehiculo_id" , "=" , $vehiculo->vehiculo_id)->count();
		if($usos > 0)
		{
			return $this->customResponse->is400Response($response , "El vehículo tiene ".$usos." inspecciones registradas; no se puede eliminar sin perder el histórico.");
		}

		SGVehiculos::where("vehiculo_id" , "=" , $vehiculo->vehiculo_id)->delete();

		return $this->customResponse->is200Response($response , "Eliminado");
	}

	/** POST /seguridad/vehiculo/findByEmpresaAndPlaca { placa } */
	public function findByEmpresaAndPlaca(Request $request , Response $response)
	{
		$usuario = AuthUser::fromRequest($request);
		$placa = $this->normalizarPlaca(CustomRequestHandler::getParam($request , "placa"));

		if(!$usuario || $placa === "")
		{
			return $this->customResponse->is200Response($response , []);
		}

		try{
			// La placa se guarda a veces con espacio ("GUF 95E"): se compara sin espacios
			$getVehiculo = SGVehiculos::whereRaw("REPLACE(vehiculo_placa , ' ' , '') LIKE ?" , ["%".$placa."%"])
							->where("id_empresa" , "=" , $usuario->id_empresa)
							->limit(20)
							->get();

			return $this->customResponse->is200Response($response  , $getVehiculo);
		}catch(Exception $e)
		{
			return $this->customResponse->is400Response($response , "No se pudo buscar");
		}
	}

	// ---------------------------------------------------------------- helpers

	public function placaExist($placa , $excluir = 0)
	{
		return SGVehiculos::whereRaw("REPLACE(vehiculo_placa , ' ' , '') = ?" , [$this->normalizarPlaca($placa)])
				->where("vehiculo_id" , "!=" , (int) $excluir)
				->exists();
	}

	protected function datos($request)
	{
		$p = function($k) use ($request) { return trim((string) CustomRequestHandler::getParam($request , $k , "")); };

		return [
			"vehiculo_nombre_tarjeta" => $p("vehiculo_nombre_tarjeta"),
			"id_marca" => (int) $p("id_marca"),
			"vehiculo_color" => mb_substr(preg_replace('/\s+/u' , ' ' , $p("vehiculo_color")) , 0 , 45),
			"vehiculo_placa" => $this->normalizarPlaca($p("vehiculo_placa")),
			"vehiculo_cilindraje" => preg_replace('/\D/' , '' , $p("vehiculo_cilindraje")),
			"vehiculo_modelo" => $p("vehiculo_modelo"),
			"id_usuario" => (int) $p("id_usuario"),
			"vehiculo_tipo" => strtoupper($p("vehiculo_tipo"))
		];
	}

	protected function validar($d , $idEmpresa)
	{
		if($d["vehiculo_nombre_tarjeta"] === "" || mb_strlen($d["vehiculo_nombre_tarjeta"]) > 45) { return "Ingrese el número de licencia de tránsito (máx. 45)"; }
		if(!$d["id_marca"]) { return "Seleccione la marca"; }
		if($d["vehiculo_color"] === "") { return "Ingrese el color"; }
		if(!preg_match('/^[A-Z0-9]{5,7}$/' , $d["vehiculo_placa"])) { return "La placa debe tener entre 5 y 7 letras o números"; }
		if($d["vehiculo_cilindraje"] === "" || (int) $d["vehiculo_cilindraje"] < 50 || (int) $d["vehiculo_cilindraje"] > 10000) { return "El cilindraje debe estar entre 50 y 10000 cc"; }
		$anio = (int) date("Y");
		if(!preg_match('/^\d{4}$/' , $d["vehiculo_modelo"]) || (int) $d["vehiculo_modelo"] < 1970 || (int) $d["vehiculo_modelo"] > $anio + 1) { return "El modelo debe ser un año entre 1970 y ".($anio + 1); }
		if(!in_array($d["vehiculo_tipo"] , self::TIPOS , true)) { return "Seleccione el tipo de vehículo"; }
		if(!$d["id_usuario"] || !Usuario::where("id" , "=" , $d["id_usuario"])->where("id_empresa" , "=" , $idEmpresa)->exists()) { return "Seleccione un responsable de la empresa"; }
		return null;
	}

	protected function normalizarPlaca($placa)
	{
		return strtoupper(preg_replace('/[^A-Za-z0-9]/' , '' , (string) $placa));
	}

	protected function deEmpresa($id , $idEmpresa)
	{
		return SGVehiculos::where("vehiculo_id" , "=" , (int) $id)->where("id_empresa" , "=" , $idEmpresa)->first();
	}

	/** Fecha de fin más reciente por vehículo y tipo de documento */
	protected function documentosVigentes(array $ids)
	{
		if(!$ids) { return []; }

		$filas = SGDocumentos::selectRaw("referencia_id , documento_tipo , MAX(documento_fin) as fin")
					->whereIn("referencia_id" , $ids)
					->whereIn("documento_tipo" , self::DOCUMENTOS)
					->groupBy("referencia_id" , "documento_tipo")
					->get();

		$res = [];
		foreach($filas as $f)
		{
			$res[(int) $f->referencia_id][$f->documento_tipo] = $f->fin;
		}
		return $res;
	}

	protected function estadoDocumento($fin)
	{
		if(!$fin)
		{
			return ["estado" => "sin_registro" , "vence" => null , "dias" => null];
		}

		$dias = (int) floor((strtotime($fin) - strtotime(date("Y-m-d"))) / 86400);
		$estado = $dias < 0 ? "vencido" : ($dias <= self::DIAS_POR_VENCER ? "por_vencer" : "vigente");

		return ["estado" => $estado , "vence" => $fin , "dias" => $dias];
	}

	/** Último uso, último kilometraje y usos en los últimos 30 días */
	protected function ultimoUso(array $ids)
	{
		if(!$ids) { return []; }

		$hace30 = date("Y-m-d 00:00:00" , strtotime("-30 days"));

		$filas = SGPermisoVehiculo::selectRaw("vehiculo_id , MAX(created_at) as ultimo , MAX(kilometro) as km ,
						SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) as usos_30d" , [$hace30])
					->whereIn("vehiculo_id" , $ids)
					->where("estado" , "=" , 1)
					->groupBy("vehiculo_id")
					->get();

		$res = [];
		foreach($filas as $f)
		{
			$res[(int) $f->vehiculo_id] = [
				"fecha" => $f->ultimo,
				"km" => $f->km !== null ? (float) $f->km : null,
				"usos_30d" => (int) $f->usos_30d
			];
		}
		return $res;
	}
}

?>
