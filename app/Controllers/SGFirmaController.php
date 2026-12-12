<?php

namespace App\Controllers;

use App\Models\SGDetalleFirmas;
use App\Models\SGFirma;
use App\Models\Usuario;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use App\Services\LlaveFirma;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Exception;

/**
 * Firmantes de los permisos de trabajo (han_sg_firmas).
 *
 * Al crear un permiso se genera una fila en han_sg_detalle_firma por cada firmante
 * ACTIVO de la empresa, enlazada al id de la firma (no al usuario). Por eso:
 *  - Nunca se cambia el id_user de una firma: reescribiría quién firmó los permisos
 *    históricos. Cambiar el firmante = desactivar la firma actual y activar/crear otra.
 *  - Las firmas PENDIENTES de un firmante desactivado quedan huérfanas (nadie las puede
 *    completar) hasta que se reasignan al firmante activo del cargo.
 */
class SGFirmaController
{
	const CARGOS = [
		"aprobo"      => ["nombre" => "Aprobó" , "ayuda" => "Aprueba todos los permisos de trabajo."],
		"revisostt"   => ["nombre" => "Revisión SST" , "ayuda" => "Revisa en Seguridad y Salud en el Trabajo todos los permisos."],
		"coordaltura" => ["nombre" => "Coordinador de alturas" , "ayuda" => "Firma solo los permisos que incluyen equipos de trabajo en alturas (EPCC)."]
	];

	/** Roles que pueden ser firmantes */
	const ROLES_FIRMANTES = ["ADMIN_ADMIN" , "ADMIN_ST" , "ADMIN_SG"];

	const ACTIVO = "ACTIVO";
	const INACTIVO = "INACTIVO";

	private $customResponse;

	public function __construct()
	{
		$this->customResponse = new CustomResponse();
	}

	/**
	 * GET /seguridad/firmas/panel  (ADMIN_ADMIN)
	 * Cargos con su firmante activo, historial, pendientes y candidatos.
	 */
	public function panel(Request $request , Response $response)
	{
		$usuario = $this->admin($request);
		if(!$usuario)
		{
			return $this->customResponse->is400Response($response , "No autorizado");
		}

		$firmas = $this->firmasEmpresa($usuario->id_empresa);

		$cargos = [];
		foreach(self::CARGOS as $clave => $info)
		{
			$delCargo = array_values(array_filter($firmas , function($f) use ($clave) { return $f["cargo"] === $clave; }));
			$activas = array_values(array_filter($delCargo , function($f) { return $f["activo"]; }));
			$inactivas = array_values(array_filter($delCargo , function($f) { return !$f["activo"]; }));

			$cargos[] = [
				"cargo" => $clave,
				"nombre" => $info["nombre"],
				"ayuda" => $info["ayuda"],
				"activas" => $activas,
				"historial" => $inactivas,
				"huerfanas" => array_sum(array_map(function($f) { return $f["pendientes"]; } , $inactivas))
			];
		}

		$candidatos = Usuario::select("id" , "user" , "email" , "role")
						->where("id_empresa" , "=" , $usuario->id_empresa)
						->where("active" , "=" , 1)
						->whereIn("role" , self::ROLES_FIRMANTES)
						->orderBy("user")
						->get();

		return $this->customResponse->is200Response($response , [
			"cargos" => $cargos,
			"candidatos" => $candidatos
		]);
	}

	/**
	 * POST /seguridad/firmas/asignar  (ADMIN_ADMIN)
	 * {cargo, id_user, reasignar}: deja a id_user como firmante activo del cargo.
	 * Desactiva al firmante anterior y, si reasignar=true, le pasa sus firmas pendientes.
	 */
	public function asignar(Request $request , Response $response)
	{
		$usuario = $this->admin($request);
		if(!$usuario)
		{
			return $this->customResponse->is400Response($response , "No autorizado");
		}

		$cargo = (string) CustomRequestHandler::getParam($request , "cargo");
		$idUser = (int) CustomRequestHandler::getParam($request , "id_user");
		$reasignar = filter_var(CustomRequestHandler::getParam($request , "reasignar") , FILTER_VALIDATE_BOOLEAN);

		if(!isset(self::CARGOS[$cargo]))
		{
			return $this->customResponse->is400Response($response , "Cargo no válido");
		}

		$firmante = $this->candidato($idUser , $usuario->id_empresa);
		if(!$firmante)
		{
			return $this->customResponse->is400Response($response , "El usuario no está activo en la empresa o su rol no puede firmar");
		}

		try
		{
			$resultado = $this->activar($usuario->id_empresa , $cargo , $idUser , $reasignar);
		}
		catch(Exception $e)
		{
			return $this->customResponse->is400Response($response , $e->getMessage());
		}

		return $this->customResponse->is200Response($response , $resultado);
	}

	/**
	 * PATCH /seguridad/firmas/{id}/estado  (ADMIN_ADMIN)  {activo}
	 * Activar reemplaza al firmante activo del cargo (sin mover pendientes).
	 */
	public function estado(Request $request , Response $response , $args)
	{
		$usuario = $this->admin($request);
		if(!$usuario)
		{
			return $this->customResponse->is400Response($response , "No autorizado");
		}

		$firma = $this->firmaDeEmpresa(CustomRequestHandler::routeId($args) , $usuario->id_empresa);
		if(!$firma)
		{
			return $this->customResponse->is404Response($response , "Firma no encontrada");
		}

		$activo = filter_var(CustomRequestHandler::getParam($request , "activo") , FILTER_VALIDATE_BOOLEAN);

		if($activo)
		{
			if(!$this->candidato($firma->id_user , $usuario->id_empresa))
			{
				return $this->customResponse->is400Response($response , "El usuario ya no está activo o su rol no puede firmar");
			}
			$resultado = $this->activar($usuario->id_empresa , $firma->cargo , (int) $firma->id_user , false);
			return $this->customResponse->is200Response($response , $resultado);
		}

		SGFirma::where("id" , "=" , $firma->id)->update(["estado" => self::INACTIVO]);

		return $this->customResponse->is200Response($response , [
			"pendientes" => $this->pendientesDe([$firma->id])[$firma->id] ?? 0
		]);
	}

	/**
	 * POST /seguridad/firmas/{id}/reasignar  (ADMIN_ADMIN)
	 * Pasa las firmas pendientes de una firma inactiva al firmante activo de su cargo.
	 */
	public function reasignar(Request $request , Response $response , $args)
	{
		$usuario = $this->admin($request);
		if(!$usuario)
		{
			return $this->customResponse->is400Response($response , "No autorizado");
		}

		$firma = $this->firmaDeEmpresa(CustomRequestHandler::routeId($args) , $usuario->id_empresa);
		if(!$firma)
		{
			return $this->customResponse->is404Response($response , "Firma no encontrada");
		}
		if($firma->estado === self::ACTIVO)
		{
			return $this->customResponse->is400Response($response , "Esta firma está activa: sus pendientes ya los puede firmar");
		}

		$destino = SGFirma::where("id_empresa" , "=" , $usuario->id_empresa)
						->where("cargo" , "=" , $firma->cargo)
						->where("estado" , "=" , self::ACTIVO)
						->orderBy("id" , "desc")
						->first();
		if(!$destino)
		{
			return $this->customResponse->is400Response($response , "El cargo no tiene firmante activo. Asigne uno primero.");
		}

		return $this->customResponse->is200Response($response , $this->moverPendientes([$firma->id] , (int) $destino->id));
	}

	/**
	 * POST /seguridad/firmas/{id}/llave  (ADMIN_ADMIN)
	 * Genera la llave de firma electrónica del firmante SOLO si no tiene.
	 * Nunca reemplaza una existente: invalidaría la verificación de lo ya firmado.
	 */
	public function generarLlave(Request $request , Response $response , $args)
	{
		$usuario = $this->admin($request);
		if(!$usuario)
		{
			return $this->customResponse->is400Response($response , "No autorizado");
		}

		$firma = $this->firmaDeEmpresa(CustomRequestHandler::routeId($args) , $usuario->id_empresa);
		if(!$firma)
		{
			return $this->customResponse->is404Response($response , "Firma no encontrada");
		}

		$error = LlaveFirma::generar((int) $firma->id_user);
		if($error)
		{
			return $this->customResponse->is400Response($response , $error);
		}

		return $this->customResponse->is200Response($response , "Llave generada");
	}

	/**
	 * POST /seguridad/firmas/save  (legado)  {cargo, id_user}
	 * Se mantiene por compatibilidad: equivale a asignar sin reasignar pendientes.
	 */
	public function save(Request $request , Response $response)
	{
		return $this->asignar($request , $response);
	}

	/**
	 * GET /seguridad/firmas/findByIdEmpresa/{id}  (legado)
	 * Solo la empresa de la sesión y solo datos públicos del usuario
	 * (antes devolvía todas las columnas de users: contraseña, llave privada, token…).
	 */
	public function getFindByIdEmpresa(Request $request , Response $response , $args)
	{
		$usuario = AuthUser::fromRequest($request);
		if(!$usuario)
		{
			return $this->customResponse->is401Response($response , "Sesión no válida");
		}

		return $this->customResponse->is200Response($response , $this->listaPublica($usuario->id_empresa));
	}

	/** GET /seguridad/firmas/all  (legado): igual que el anterior */
	public function findAll(Request $request , Response $response)
	{
		return $this->getFindByIdEmpresa($request , $response , []);
	}

	// ------------------------------------------------------------------ internos

	/**
	 * Deja a $idUser como único firmante activo de $cargo.
	 * Reutiliza la firma existente de ese usuario en el cargo (su historial sigue unido).
	 */
	private function activar($idEmpresa , $cargo , $idUser , $reasignar)
	{
		$actuales = SGFirma::where("id_empresa" , "=" , $idEmpresa)
						->where("cargo" , "=" , $cargo)
						->where("estado" , "=" , self::ACTIVO)
						->get();

		$destino = SGFirma::where("id_empresa" , "=" , $idEmpresa)
						->where("cargo" , "=" , $cargo)
						->where("id_user" , "=" , $idUser)
						->orderBy("id" , "desc")
						->first();

		if($destino)
		{
			SGFirma::where("id" , "=" , $destino->id)->update(["estado" => self::ACTIVO]);
			$idDestino = (int) $destino->id;
		}
		else
		{
			$idDestino = (int) SGFirma::create([
				"cargo" => $cargo,
				"id_user" => $idUser,
				"id_empresa" => $idEmpresa,
				"estado" => self::ACTIVO
			])->id;
		}

		$anteriores = $actuales->pluck("id")->map(function($id) { return (int) $id; })
						->filter(function($id) use ($idDestino) { return $id !== $idDestino; })
						->values()->all();

		if($anteriores)
		{
			SGFirma::whereIn("id" , $anteriores)->update(["estado" => self::INACTIVO]);
		}

		$movidas = ["reasignadas" => 0 , "duplicadas" => 0];
		if($reasignar && $anteriores)
		{
			$movidas = $this->moverPendientes($anteriores , $idDestino);
		}

		return array_merge(["id_firma" => $idDestino , "desactivadas" => count($anteriores)] , $movidas);
	}

	/**
	 * Mueve las firmas pendientes (sin url_firma) de $origenes a $destino.
	 * Si el permiso ya tenía fila para el destino, la del origen sobra y se elimina.
	 */
	private function moverPendientes(array $origenes , $destino)
	{
		$pendientes = SGDetalleFirmas::select("id" , "id_permiso")
						->whereIn("id_firma" , $origenes)
						->where(function($q) { $q->whereNull("url_firma")->orWhere("url_firma" , "=" , ""); })
						->get();

		if($pendientes->isEmpty())
		{
			return ["reasignadas" => 0 , "duplicadas" => 0];
		}

		$yaTiene = SGDetalleFirmas::where("id_firma" , "=" , $destino)
						->whereIn("id_permiso" , $pendientes->pluck("id_permiso")->unique()->values()->all())
						->pluck("id_permiso")
						->map(function($v) { return (int) $v; })
						->all();
		$yaTiene = array_flip($yaTiene);

		$mover = [];
		$sobran = [];
		$vistos = [];
		foreach($pendientes as $p)
		{
			$permiso = (int) $p->id_permiso;
			if(isset($yaTiene[$permiso]) || isset($vistos[$permiso]))
			{
				$sobran[] = (int) $p->id;
			}
			else
			{
				$mover[] = (int) $p->id;
				$vistos[$permiso] = true;
			}
		}

		foreach(array_chunk($mover , 500) as $lote)
		{
			SGDetalleFirmas::whereIn("id" , $lote)->update(["id_firma" => $destino]);
		}
		foreach(array_chunk($sobran , 500) as $lote)
		{
			SGDetalleFirmas::whereIn("id" , $lote)->delete();
		}

		return ["reasignadas" => count($mover) , "duplicadas" => count($sobran)];
	}

	/** Firmas de la empresa con uso, pendientes y estado de la llave */
	private function firmasEmpresa($idEmpresa)
	{
		$firmas = SGFirma::selectRaw("han_sg_firmas.id , han_sg_firmas.cargo , han_sg_firmas.estado , han_sg_firmas.id_user ,
							users.user , users.email , users.role , users.active as usuario_activo , users.public_key")
						->leftJoin("users" , "users.id" , "=" , "han_sg_firmas.id_user")
						->where("han_sg_firmas.id_empresa" , "=" , $idEmpresa)
						->orderBy("han_sg_firmas.id" , "desc")
						->get();

		$ids = $firmas->pluck("id")->map(function($v) { return (int) $v; })->all();

		$conteo = [];
		if($ids)
		{
			$filas = SGDetalleFirmas::selectRaw("id_firma ,
							SUM(CASE WHEN url_firma IS NULL OR url_firma = '' THEN 0 ELSE 1 END) as firmadas ,
							SUM(CASE WHEN url_firma IS NULL OR url_firma = '' THEN 1 ELSE 0 END) as pendientes ,
							MIN(CASE WHEN url_firma IS NULL OR url_firma = '' THEN created_at END) as pendiente_desde ,
							MAX(fecha_firma) as ultima_firma")
						->whereIn("id_firma" , $ids)
						->groupBy("id_firma")
						->get();
			foreach($filas as $f)
			{
				$conteo[(int) $f->id_firma] = $f;
			}
		}

		return $firmas->map(function($f) use ($conteo) {
			$c = isset($conteo[(int) $f->id]) ? $conteo[(int) $f->id] : null;
			return [
				"id" => (int) $f->id,
				"cargo" => $f->cargo,
				"activo" => $f->estado === self::ACTIVO,
				"id_user" => (int) $f->id_user,
				"user" => $f->user,
				"email" => $f->email,
				"role" => $f->role,
				"usuario_activo" => (int) $f->usuario_activo === 1,
				"tiene_llave" => $this->tieneLlave((int) $f->id_user , $f->public_key),
				"firmadas" => $c ? (int) $c->firmadas : 0,
				"pendientes" => $c ? (int) $c->pendientes : 0,
				"pendiente_desde" => $c ? $c->pendiente_desde : null,
				"ultima_firma" => $c ? $c->ultima_firma : null
			];
		})->all();
	}

	private function pendientesDe(array $ids)
	{
		return SGDetalleFirmas::selectRaw("id_firma , COUNT(*) as n")
					->whereIn("id_firma" , $ids)
					->where(function($q) { $q->whereNull("url_firma")->orWhere("url_firma" , "=" , ""); })
					->groupBy("id_firma")
					->pluck("n" , "id_firma")
					->map(function($v) { return (int) $v; })
					->all();
	}

	private function tieneLlave($idUser , $publicKey)
	{
		return LlaveFirma::tiene($idUser , $publicKey);
	}

	private function listaPublica($idEmpresa)
	{
		return SGFirma::selectRaw("han_sg_firmas.id , han_sg_firmas.cargo , han_sg_firmas.estado , han_sg_firmas.id_user ,
							han_sg_firmas.id_empresa , users.user , users.email")
						->join("users" , "users.id" , "=" , "han_sg_firmas.id_user")
						->where("han_sg_firmas.id_empresa" , "=" , $idEmpresa)
						->get();
	}

	private function firmaDeEmpresa($id , $idEmpresa)
	{
		return SGFirma::where("id" , "=" , $id)->where("id_empresa" , "=" , $idEmpresa)->first();
	}

	private function candidato($idUser , $idEmpresa)
	{
		return Usuario::select("id")
					->where("id" , "=" , $idUser)
					->where("id_empresa" , "=" , $idEmpresa)
					->where("active" , "=" , 1)
					->whereIn("role" , self::ROLES_FIRMANTES)
					->first();
	}

	private function admin($request)
	{
		$usuario = AuthUser::fromRequest($request);
		return ($usuario && $usuario->role === "ADMIN_ADMIN") ? $usuario : null;
	}
}
