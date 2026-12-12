<?php

namespace App\Controllers;

use App\Models\SGPermiso;
use App\Models\SGPermisoEmpleado;
use App\Models\SGPermisoAptitud;
use App\Models\SGEmpleadoGeneralidades;
use App\Models\SGPermisosPeligros;
use App\Models\SGControles;
use App\Models\SGPermisoVehiculo;
use App\Models\SGVehiculosGeneralidades;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;

/**
 * Pantalla "Firmar permiso" del empleado (dashboard/firmas/:id/empleado).
 * Entrega en UNA llamada todo lo que se muestra antes de firmar.
 * El envío del código es SGEmailController:sendMailFirma y la firma
 * SGPermisosEmpleadosController:firmarEmpleado (que verifica el código).
 */
class SGFirmaEmpleadoController
{
	protected $customResponse;

	public function __construct()
	{
		$this->customResponse = new CustomResponse();
	}

	/**
	 * ENDPOINT POST /firma/empleado/panel  { permiso_id }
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

		$idPermiso = $permiso->id_permiso;

		// Integrantes y estado de firma (sin exponer la ruta del archivo de firma)
		$integrantes = SGPermisoEmpleado::selectRaw("han_sg_permisos_empleados.id_user , han_sg_permisos_empleados.firma , han_sg_permisos_empleados.updated_at , users.user , users.email")
						->join("users" , "users.id" , "=" , "han_sg_permisos_empleados.id_user")
						->where("han_sg_permisos_empleados.id_permiso_trabajo" , "=" , $idPermiso)
						->orderBy("users.user")
						->get()
						->map(function($i) use ($usuario , $permiso) {
							return [
								"id_user" => (int) $i->id_user,
								"user" => $i->user,
								"email" => $i->email,
								"firmado" => !empty($i->firma),
								"fecha_firma" => !empty($i->firma) ? $i->updated_at : null,
								"es_creador" => $i->id_user == $permiso->id_usuario,
								"soy_yo" => $i->id_user == $usuario->id
							];
						})
						->values();

		$yo = $integrantes->firstWhere("soy_yo" , true);

		$result = new \stdClass();
		$result->permiso = [
			"id_permiso" => (int) $idPermiso,
			"prefijo" => $permiso->prefijo,
			"indicativo" => $permiso->indicativo,
			"estado" => (int) $permiso->estado,
			"lugar_de_trabajo" => $permiso->lugar_de_trabajo,
			"fecha_inicio" => $permiso->fecha_inicio,
			"hora_inicio" => $permiso->hora_inicio
		];
		$result->integrantes = $integrantes;
		$result->es_integrante = (bool) $yo;
		$result->firmado = $yo ? $yo["firmado"] : false;
		$result->email = $usuario->email ? $this->ocultarEmail($usuario->email) : null;
		$result->telegram = (new SGTelegramController())->disponiblePara($usuario);

		// Requisitos pendientes (misma validación que se aplica al enviar el código)
		$pendientes = [];
		if($yo && $permiso->estado == 1)
		{
			$email = new SGEmailController();
			foreach($email->valid_permiso_trabajo($idPermiso , $usuario->id) as $e)
			{
				$pendientes[] = ["tipo" => $e["tipo"] , "detalle" => $e["value"]];
			}

			$aptitud = SGPermisoAptitud::where("id_permiso" , "=" , $idPermiso)->where("id_user" , "=" , $usuario->id)->first();
			if($aptitud && $aptitud->estado == "PENDING")
			{
				$pendientes[] = ["tipo" => "Condición actual" , "detalle" => "En validación por SST"];
			}
		}
		$result->pendientes = $pendientes;

		// ---------- Resumen de lo que va a firmar ----------
		$result->preoperacional = SGEmpleadoGeneralidades::selectRaw("han_sg_generalidades.tipo , han_sg_generalidades.nombre , han_sg_empleados_generalidades.inspeccion")
						->join("han_sg_generalidades" , "han_sg_generalidades.id_generalidades" , "=" , "han_sg_empleados_generalidades.generalidades_id")
						->where("han_sg_empleados_generalidades.empleado_id" , "=" , $usuario->id)
						->where("han_sg_empleados_generalidades.permiso_id" , "=" , $idPermiso)
						->where("han_sg_empleados_generalidades.active" , "=" , "Y")
						->orderBy("han_sg_generalidades.tipo")
						->orderBy("han_sg_generalidades.nombre")
						->get();

		// Peligros con sus controles: 2 consultas
		$peligros = SGPermisosPeligros::selectRaw("han_sg_permisos_peligros.peligro_id , han_sg_peligros.nombre")
						->join("han_sg_peligros" , "han_sg_peligros.id_peligro" , "=" , "han_sg_permisos_peligros.peligro_id")
						->where("han_sg_permisos_peligros.permiso_id" , "=" , $idPermiso)
						->orderBy("han_sg_peligros.nombre")
						->get();

		$controles = $peligros->count()
			? SGControles::whereIn("id_peligro" , $peligros->pluck("peligro_id")->all())->get()->groupBy("id_peligro")
			: collect();

		$result->peligros = $peligros->map(function($p) use ($controles) {
			return [
				"nombre" => $p->nombre,
				"controles" => isset($controles[$p->peligro_id]) ? $controles[$p->peligro_id]->pluck("nombre")->values() : []
			];
		})->values();

		// Vehículos con su inspección: 2 consultas
		$vehiculos = SGPermisoVehiculo::selectRaw("han_sg_permisos_vehiculos.permiso_vehiculo_id , han_sg_vehiculos.vehiculo_placa , han_sg_vehiculos.vehiculo_tipo , users.user as conductor")
						->join("han_sg_vehiculos" , "han_sg_vehiculos.vehiculo_id" , "=" , "han_sg_permisos_vehiculos.vehiculo_id")
						->leftJoin("users" , "users.id" , "=" , "han_sg_permisos_vehiculos.conductor_id")
						->where("han_sg_permisos_vehiculos.permiso_id" , "=" , $idPermiso)
						->where("han_sg_permisos_vehiculos.estado" , "=" , 1)
						->get();

		$inspeccion = $vehiculos->count()
			? SGVehiculosGeneralidades::selectRaw("han_sg_vehiculos_generalidades.permiso_vehiculo_id , han_sg_vehiculos_generalidades.inspeccion")
				->whereIn("han_sg_vehiculos_generalidades.permiso_vehiculo_id" , $vehiculos->pluck("permiso_vehiculo_id")->all())
				->get()->groupBy("permiso_vehiculo_id")
			: collect();

		$result->vehiculos = $vehiculos->map(function($v) use ($inspeccion) {
			$items = $inspeccion[$v->permiso_vehiculo_id] ?? collect();
			return [
				"placa" => $v->vehiculo_placa,
				"tipo" => $v->vehiculo_tipo,
				"conductor" => $v->conductor,
				"total" => $items->count(),
				"buenos" => $items->where("inspeccion" , "Bueno")->count(),
				"malos" => $items->where("inspeccion" , "Malo")->count(),
				"na" => $items->where("inspeccion" , "Na")->count(),
				"sin_revisar" => $items->filter(function($i){ return empty($i->inspeccion); })->count()
			];
		})->values();

		return $this->customResponse->is200Response($response , $result);
	}

	/** j****@dominio.com */
	private function ocultarEmail($email)
	{
		$partes = explode("@" , $email);
		if(count($partes) != 2) { return $email; }
		$nombre = $partes[0];
		$visible = mb_substr($nombre , 0 , min(2 , mb_strlen($nombre)));
		return $visible.str_repeat("*" , max(3 , mb_strlen($nombre) - 2))."@".$partes[1];
	}
}

?>
