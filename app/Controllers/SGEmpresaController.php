<?php

namespace App\Controllers;

use App\Models\SGEmpresa;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Exception;


class SGEmpresaController
{
	const CAMPOS_PUBLICOS = ["id_empresa" , "razon_social" , "nit" , "dv" , "logo" , "prefijo"];

	protected $customResponse;

	public function __construct()
	{
		$this->customResponse = new CustomResponse();
	}

	/**
	 * GET /seguridad/empresa/list
	 * Lo usan selectores (crear usuario, firmas): solo datos públicos,
	 * nunca la contraseña SMTP ni las plantillas.
	 */
	public function list(Request $request , Response $response)
	{
		return $this->customResponse->is200Response($response , SGEmpresa::select(self::CAMPOS_PUBLICOS)->orderBy("razon_social")->get());
	}

	/**
	 * GET /seguridad/empresa/config  (ADMIN_ADMIN)
	 * Datos completos para editar; la contraseña SMTP no se devuelve.
	 */
	public function config(Request $request , Response $response)
	{
		if(!$this->esAdmin($request))
		{
			return $this->customResponse->is400Response($response , "No autorizado");
		}

		$empresas = SGEmpresa::orderBy("razon_social")->get()->map(function($e) {
			$datos = $e->toArray();
			unset($datos["password"]);
			$datos["password_configurada"] = !empty($e->password);
			return $datos;
		});

		return $this->customResponse->is200Response($response , $empresas);
	}

	/**
	 * PATCH /seguridad/empresa/updated/{id}  (ADMIN_ADMIN)
	 * "password" vacío = conservar la actual.
	 */
	public function updated(Request $request , Response $response , $args)
	{
		if(!$this->esAdmin($request))
		{
			return $this->customResponse->is400Response($response , "No autorizado");
		}

		$id = CustomRequestHandler::routeId($args);
		$empresa = SGEmpresa::where("id_empresa" , "=" , $id)->first();
		if(!$empresa)
		{
			return $this->customResponse->is404Response($response , "Empresa no encontrada");
		}

		$p = function($k) use ($request) { return trim((string) CustomRequestHandler::getParam($request , $k , "")); };

		$datos = [
			"razon_social" => $p("razon_social"),
			"nit" => preg_replace('/\D/' , '' , $p("nit")),
			"dv" => $p("dv"),
			"logo" => $p("logo"),
			"codigo_soporte" => $p("codigo_soporte"),
			"direccion" => $p("direccion"),
			"prefijo" => strtoupper($p("prefijo")),
			"html1" => (string) CustomRequestHandler::getParam($request , "html1" , ""),
			"html2" => (string) CustomRequestHandler::getParam($request , "html2" , ""),
			"html3" => (string) CustomRequestHandler::getParam($request , "html3" , ""),
			"host" => $p("host"),
			"mail_send" => $p("mail_send"),
			"port" => $p("port")
		];

		$errores = $this->validar($datos);
		if($errores)
		{
			return $this->customResponse->is400Response($response , implode(". " , $errores));
		}

		$password = (string) CustomRequestHandler::getParam($request , "password" , "");
		if($password !== "")
		{
			if(mb_strlen($password) > 75)
			{
				return $this->customResponse->is400Response($response , "La contraseña SMTP es demasiado larga");
			}
			$datos["password"] = $password;
		}

		try
		{
			SGEmpresa::where("id_empresa" , "=" , $id)->update($datos);
		}
		catch(Exception $e)
		{
			error_log("Empresa updated: ".$e->getMessage());
			return $this->customResponse->is400Response($response , "No se pudo guardar");
		}

		return $this->customResponse->is200Response($response , "actualizado");
	}

	/** Dígito de verificación DIAN (NIT Colombia) */
	public static function calcularDv($nit)
	{
		$pesos = [3 , 7 , 13 , 17 , 19 , 23 , 29 , 37 , 41 , 43 , 47 , 53 , 59 , 67 , 71];
		$digitos = array_reverse(str_split(preg_replace('/\D/' , '' , (string) $nit)));
		$suma = 0;
		foreach($digitos as $i => $d)
		{
			if(!isset($pesos[$i])) { break; }
			$suma += ((int) $d) * $pesos[$i];
		}
		$residuo = $suma % 11;
		return $residuo > 1 ? 11 - $residuo : $residuo;
	}

	protected function validar($d)
	{
		$e = [];
		$len = function($v , $min , $max) { $l = mb_strlen($v); return $l >= $min && $l <= $max; };

		if(!$len($d["razon_social"] , 3 , 75)) { $e[] = "La razón social debe tener entre 3 y 75 caracteres"; }
		if(!preg_match('/^\d{5,15}$/' , $d["nit"])) { $e[] = "El NIT debe tener entre 5 y 15 dígitos, sin dígito de verificación"; }
		elseif(!preg_match('/^\d$/' , $d["dv"]) || (int) $d["dv"] !== self::calcularDv($d["nit"])) { $e[] = "El dígito de verificación no corresponde al NIT (debería ser ".self::calcularDv($d["nit"]).")"; }
		if(!$len($d["codigo_soporte"] , 1 , 10)) { $e[] = "El código de soporte es obligatorio (máx. 10)"; }
		if(!$len($d["direccion"] , 3 , 75)) { $e[] = "La dirección es obligatoria (máx. 75)"; }
		if(!preg_match('/^[A-Z0-9-]{1,5}$/' , $d["prefijo"])) { $e[] = "El prefijo admite de 1 a 5 letras o números"; }
		if(mb_strlen($d["logo"]) > 75) { $e[] = "El logo admite máximo 75 caracteres"; }

		if($d["mail_send"] !== "" && (!filter_var($d["mail_send"] , FILTER_VALIDATE_EMAIL) || mb_strlen($d["mail_send"]) > 75)) { $e[] = "El correo remitente no es válido"; }
		if($d["host"] !== "" && (mb_strlen($d["host"]) > 45 || !preg_match('/^[A-Za-z0-9.-]+$/' , $d["host"]))) { $e[] = "El servidor SMTP no es válido"; }
		if($d["port"] !== "" && (!ctype_digit($d["port"]) || (int) $d["port"] < 1 || (int) $d["port"] > 65535)) { $e[] = "El puerto debe ser un número entre 1 y 65535"; }

		return $e;
	}

	protected function esAdmin($request)
	{
		$usuario = AuthUser::fromRequest($request);
		return $usuario && $usuario->role === "ADMIN_ADMIN";
	}
}


?>
