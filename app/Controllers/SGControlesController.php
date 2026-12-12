<?php

namespace App\Controllers;

use App\Models\SGControles;
use App\Models\SGPeligros;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;

/**
 * Controles de un peligro. Solo se tocan controles de peligros de la empresa de la sesión.
 */
class SGControlesController
{
	protected $customResponse;

	public function __construct()
	{
		$this->customResponse = new CustomResponse();
	}

	/** POST /seguridad/controles/save { nombre , id_peligro } */
	public function save(Request $request , Response $response)
	{
		if(!($usuario = $this->editor($request)))
		{
			return $this->customResponse->is400Response($response , "No tiene permiso para modificar el catálogo");
		}

		$peligro = $this->peligroDeEmpresa(CustomRequestHandler::getParam($request , "id_peligro") , $usuario->id_empresa);
		if(!$peligro)
		{
			return $this->customResponse->is404Response($response , "Peligro no encontrado");
		}

		$nombre = $this->limpiar(CustomRequestHandler::getParam($request , "nombre"));
		if($error = $this->validarNombre($nombre))
		{
			return $this->customResponse->is400Response($response , $error);
		}

		if(SGControles::where("id_peligro" , "=" , $peligro->id_peligro)->where("nombre" , "=" , $nombre)->exists())
		{
			return $this->customResponse->is400Response($response , "Ese control ya existe para el peligro");
		}

		$control = SGControles::create([
			"nombre" => $nombre,
			"id_peligro" => $peligro->id_peligro
		]);

		return $this->customResponse->is200Response($response , ["id_control" => (int) $control->id_control , "nombre" => $nombre]);
	}

	/** PATCH /seguridad/controles/{id} { nombre } */
	public function update(Request $request , Response $response , $args)
	{
		if(!($usuario = $this->editor($request)))
		{
			return $this->customResponse->is400Response($response , "No tiene permiso para modificar el catálogo");
		}

		$control = $this->controlDeEmpresa(CustomRequestHandler::routeId($args) , $usuario->id_empresa);
		if(!$control)
		{
			return $this->customResponse->is404Response($response , "Control no encontrado");
		}

		$nombre = $this->limpiar(CustomRequestHandler::getParam($request , "nombre"));
		if($error = $this->validarNombre($nombre))
		{
			return $this->customResponse->is400Response($response , $error);
		}

		SGControles::where("id_control" , "=" , $control->id_control)->update(["nombre" => $nombre]);

		return $this->customResponse->is200Response($response , "actualizado");
	}

	/** GET /seguridad/controles/findByPeligro/{id} */
	public function findByPeligro(Request $request , Response $response , $args)
	{
		$usuario = AuthUser::fromRequest($request);
		$peligro = $usuario ? $this->peligroDeEmpresa(CustomRequestHandler::routeId($args) , $usuario->id_empresa) : null;

		$getControles = $peligro ? SGControles::where("id_peligro" , "=" , $peligro->id_peligro)->orderBy("id_control")->get() : [];

		return $this->customResponse->is200Response($response , $getControles);
	}

	/** DELETE /seguridad/controles/deleteById/{id} */
	public function deleteById(Request $request , Response $response , $args)
	{
		if(!($usuario = $this->editor($request)))
		{
			return $this->customResponse->is400Response($response , "No tiene permiso para modificar el catálogo");
		}

		$control = $this->controlDeEmpresa(CustomRequestHandler::routeId($args) , $usuario->id_empresa);
		if(!$control)
		{
			return $this->customResponse->is404Response($response , "Control no encontrado");
		}

		SGControles::where("id_control" , "=" , $control->id_control)->delete();

		return $this->customResponse->is200Response($response , "eliminado");
	}

	// ---------------------------------------------------------------- helpers

	protected function validarNombre($nombre)
	{
		if(mb_strlen($nombre) < 3 || mb_strlen($nombre) > 250)
		{
			return "El control debe tener entre 3 y 250 caracteres";
		}
		return null;
	}

	protected function peligroDeEmpresa($id , $idEmpresa)
	{
		return SGPeligros::where("id_peligro" , "=" , (int) $id)->where("id_empresa" , "=" , $idEmpresa)->first();
	}

	protected function controlDeEmpresa($id , $idEmpresa)
	{
		return SGControles::join("han_sg_peligros" , "han_sg_peligros.id_peligro" , "=" , "han_sg_controles.id_peligro")
			->where("han_sg_controles.id_control" , "=" , (int) $id)
			->where("han_sg_peligros.id_empresa" , "=" , $idEmpresa)
			->select("han_sg_controles.*")
			->first();
	}

	protected function editor($request)
	{
		$usuario = AuthUser::fromRequest($request);
		return ($usuario && in_array($usuario->role , SGPeligroController::ROLES_EDICION , true)) ? $usuario : null;
	}

	protected function limpiar($texto)
	{
		return trim(preg_replace('/\s+/u' , ' ' , (string) $texto));
	}
}

?>
