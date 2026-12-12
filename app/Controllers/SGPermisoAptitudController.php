<?php

namespace App\Controllers;

use App\Controllers\WsSendMessageController;
use App\Models\SGPermisoAptitud;
use App\Models\SGEmpleadoAptitud;
use App\Models\SGGeneralidades;
use App\Models\SGConfiguration;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Respect\Validation\Validator as v;
use App\Validation\Validator;
use App\Security\AuthUser;
use Illuminate\Database\Capsule\Manager as DB;



class SGPermisoAptitudController
{

    protected  $customResponse;

    protected  $permisoAptitud;

    protected $empleadoAptitud;

    protected $generalidades;

    protected  $validator;

    protected $wsMessageController;

    protected $configuration;

    public function  __construct()
    {
         $this->customResponse = new CustomResponse();

         $this->permisoAptitud = new SGPermisoAptitud();

         $this->empleadoAptitud = new SGEmpleadoAptitud();

         $this->generalidades = new SGGeneralidades();

         $this->validator = new Validator();

         $this->wsMessageController = new WsSendMessageController();

         $this->configuration = new SGConfiguration();
    }

    public function create(Request $request,Response $response)
    {

        $this->validator->validate($request,[
           "id_permiso"=>v::notEmpty(),
           "id_user"=>v::notEmpty()
        ]);

        if($this->validator->failed())
        {
            $responseMessage = $this->validator->errors;
            return $this->customResponse->is400Response($response,$responseMessage);
        }

        $id_permiso = CustomRequestHandler::getParam($request , "id_permiso");
        $id_user = CustomRequestHandler::getParam($request , "id_user");


        $permisoAptitud  = $this->permisoAptitud->where(["id_permiso" => $id_permiso])->where(["id_user" => $id_user])->get();
        if($permisoAptitud->count() == 0)
        {
            $permiso = $this->permisoAptitud->create([
                "id_user" => $id_user,
                "id_permiso" => $id_permiso,
                "estado" => "CREATE"
            ]);

            $generalidades = $this->generalidades->where(["item"=>"Preguntas"])->where(["estado"=>1])->get();

            if($generalidades->count() > 0)
            {
                foreach($generalidades as $item)
                {
                    $this->empleadoAptitud->create([
                        
                        "id_generalidades" => $item->id_generalidades,
                        "id_permiso_aptitud" => $permiso->id          
                    ]);
                }
            }
                

            return $this->customResponse->is200Response($response,$permiso);

        }    

    }

    /**
     * ENDPOINT POST /preguntas/init  { id_permiso }
     * Devuelve en UNA sola llamada el formulario de condición actual del usuario
     * autenticado. Si no existe lo crea (cabecera + todas las preguntas) en bloque.
     */
    public function init(Request $request , Response $response)
    {
        $usuario = AuthUser::fromRequest($request);

        if(!$usuario)
        {
            return $this->customResponse->is400Response($response , "Usuario no autenticado");
        }

        $id_permiso = (int) CustomRequestHandler::getParam($request , "id_permiso");

        if(!$id_permiso)
        {
            return $this->customResponse->is400Response($response , "id_permiso es obligatorio");
        }

        $aptitud = $this->permisoAptitud
                    ->where("id_permiso" , "=" , $id_permiso)
                    ->where("id_user" , "=" , $usuario->id)
                    ->first();

        if(!$aptitud)
        {
            $aptitud = DB::connection()->transaction(function() use ($id_permiso , $usuario) {

                $nuevo = $this->permisoAptitud->create([
                    "id_user" => $usuario->id,
                    "id_permiso" => $id_permiso,
                    "estado" => "CREATE"
                ]);

                $idAptitud = $nuevo->id;

                $filas = $this->generalidades
                            ->where(["item" => "Preguntas"])
                            ->where(["estado" => 1])
                            ->pluck("id_generalidades")
                            ->map(function($idGen) use ($idAptitud) {
                                return ["id_generalidades" => $idGen , "id_permiso_aptitud" => $idAptitud];
                            })
                            ->all();

                if(count($filas) > 0)
                {
                    // Un solo INSERT para todas las preguntas
                    $this->empleadoAptitud->insert($filas);
                }

                return $this->permisoAptitud->where("id_permiso_aptitud" , "=" , $idAptitud)->first();
            });
        }

        $result = new \stdClass();
        $result->permiso_aptitud = $aptitud;
        $result->empleado_aptitud = $aptitud->estado == "CREATE"
            ? $this->preguntasDe($aptitud->id_permiso_aptitud)
            : [];

        return $this->customResponse->is200Response($response , $result);
    }

    /**
     * ENDPOINT POST /preguntas/responder
     * { id_permiso_aptitud, respuestas: [ { id_empleado_aptitud, respuesta: "Si"|"No" } ] }
     * Guarda todas las respuestas en bloque y valida si el usuario puede continuar.
     * Responde con el estado final: APROVED | PENDING.
     */
    public function responder(Request $request , Response $response)
    {
        $usuario = AuthUser::fromRequest($request);

        if(!$usuario)
        {
            return $this->customResponse->is400Response($response , "Usuario no autenticado");
        }

        $id_permiso_aptitud = (int) CustomRequestHandler::getParam($request , "id_permiso_aptitud");
        $respuestas = CustomRequestHandler::getParam($request , "respuestas");

        if(!$id_permiso_aptitud || !is_array($respuestas) || count($respuestas) == 0)
        {
            return $this->customResponse->is400Response($response , "Datos incompletos");
        }

        $aptitud = $this->permisoAptitud->where("id_permiso_aptitud" , "=" , $id_permiso_aptitud)->first();

        if(!$aptitud)
        {
            return $this->customResponse->is404Response($response , "Formulario no encontrado");
        }

        if($aptitud->id_user != $usuario->id)
        {
            return $this->customResponse->is400Response($response , "El formulario pertenece a otro usuario");
        }

        // Ya fue respondido antes: se informa el estado actual sin volver a guardar
        if($aptitud->estado != "CREATE")
        {
            return $this->customResponse->is200Response($response , $aptitud->estado);
        }

        // Normalizar respuestas: id_empleado_aptitud => "Si" | "No"
        $mapa = [];
        foreach($respuestas as $item)
        {
            $item = (array) $item;
            $id = isset($item["id_empleado_aptitud"]) ? (int) $item["id_empleado_aptitud"] : 0;
            $valor = isset($item["respuesta"]) ? $item["respuesta"] : null;

            if(!$id || !in_array($valor , ["Si" , "No"] , true))
            {
                return $this->customResponse->is400Response($response , "Respuesta inválida");
            }
            $mapa[$id] = $valor;
        }

        // Deben venir exactamente las preguntas de este formulario
        $idsFormulario = $this->empleadoAptitud
                            ->where("id_permiso_aptitud" , "=" , $id_permiso_aptitud)
                            ->pluck("id_empleado_aptitud")
                            ->map(function($v){ return (int) $v; })
                            ->all();

        $faltantes = array_diff($idsFormulario , array_keys($mapa));
        $ajenas = array_diff(array_keys($mapa) , $idsFormulario);

        if(count($faltantes) > 0)
        {
            return $this->customResponse->is400Response($response , "Responda todas las preguntas");
        }
        if(count($ajenas) > 0)
        {
            return $this->customResponse->is400Response($response , "Hay respuestas que no pertenecen al formulario");
        }

        $si = array_keys(array_filter($mapa , function($v){ return $v === "Si"; }));
        $no = array_keys(array_filter($mapa , function($v){ return $v === "No"; }));
        $status = count($si) > 0 ? "PENDING" : "APROVED";

        // Máximo 3 UPDATE sin importar cuántas preguntas haya
        DB::connection()->transaction(function() use ($id_permiso_aptitud , $si , $no , $status) {
            if(count($si) > 0)
            {
                $this->empleadoAptitud
                    ->where("id_permiso_aptitud" , "=" , $id_permiso_aptitud)
                    ->whereIn("id_empleado_aptitud" , $si)
                    ->update(["respuesta" => "Si"]);
            }
            if(count($no) > 0)
            {
                $this->empleadoAptitud
                    ->where("id_permiso_aptitud" , "=" , $id_permiso_aptitud)
                    ->whereIn("id_empleado_aptitud" , $no)
                    ->update(["respuesta" => "No"]);
            }
            $this->permisoAptitud
                ->where("id_permiso_aptitud" , "=" , $id_permiso_aptitud)
                ->update(["estado" => $status]);
        });

        if($status == "PENDING")
        {
            $this->notificarAnomalia($aptitud->id_permiso);
        }

        return $this->customResponse->is200Response($response , $status);
    }

    private function preguntasDe($id_permiso_aptitud)
    {
        return $this->empleadoAptitud->selectRaw("han_sg_empleado_aptitud.id_empleado_aptitud , han_sg_empleado_aptitud.id_generalidades
            , han_sg_empleado_aptitud.respuesta , han_sg_generalidades.nombre ")
                ->join("han_sg_generalidades" , "han_sg_generalidades.id_generalidades" , "=" , "han_sg_empleado_aptitud.id_generalidades")
                ->where(["han_sg_empleado_aptitud.id_permiso_aptitud" => $id_permiso_aptitud])
                ->orderBy("han_sg_empleado_aptitud.id_empleado_aptitud")
                ->get();
    }

    /**
     * Avisa por WhatsApp al responsable de aprobación. Un fallo en el envío
     * no debe impedir que las respuestas queden guardadas.
     */
    private function notificarAnomalia($id_permiso)
    {
        try {
            $config = $this->configuration->where(["code" => "reporte_aprobacion"])->first();

            if(!$config || empty($config->value))
            {
                return;
            }

            $info = json_decode($config->value);

            if(!$info || empty($info->celular))
            {
                return;
            }

            $msm = "Hola ".$info->nombre.", el permiso N# ".$id_permiso." presenta anomalias en sus respuestas de ***Estado actual***";
            $this->wsMessageController->send_text($info->celular , $msm);
        } catch (\Throwable $e) {
            error_log("Notificación condición actual: ".$e->getMessage());
        }
    }

    public function find_by_permiso(Request $request , Response $response , $id)
    {
        $list = $this->permisoAptitud->selectRaw("han_sg_permiso_aptitud.id_permiso_aptitud , han_sg_permiso_aptitud.estado, users.user")->join("users" , "users.id" , "=" , "han_sg_permiso_aptitud.id_user")->where(["id_permiso" => $id])->get();

        return $this->customResponse->is200Response($response , $list);
    }

    public function find_by_permiso_and_empleado(Request $request , Response $response)
    {
        $this->validator->validate($request,[
            "id_permiso"=>v::notEmpty(),
            "id_user"=>v::notEmpty()
         ]);

         if($this->validator->failed())
        {
            $responseMessage = $this->validator->errors;
            return $this->customResponse->is400Response($response,$responseMessage);
        }

        $id_permiso = CustomRequestHandler::getParam($request , "id_permiso");

        $id_user = CustomRequestHandler::getParam($request , "id_user");
        
        $query = $this->permisoAptitud->where(["id_permiso" => $id_permiso])->where(["id_user"=>$id_user])->get();
        $permiso_aptitud = new \stdClass();
        if($query->count() > 0)
        {
            $id_permiso_aptitud = 0;

            
            $permiso_aptitud->count = true;

            $permiso_aptitud->permiso_aptitud = $query[0];
            foreach($query as $item)
            {
                $id_permiso_aptitud = $item->id_permiso_aptitud;
            }

            $query_empleado_aptitud = $this->empleadoAptitud->selectRaw("han_sg_empleado_aptitud.id_empleado_aptitud , han_sg_empleado_aptitud.id_generalidades 
            , han_sg_empleado_aptitud.respuesta , han_sg_generalidades.nombre ")
                            ->join("han_sg_generalidades" , "han_sg_generalidades.id_generalidades" , "=" , "han_sg_empleado_aptitud.id_generalidades")
                            ->where(["han_sg_empleado_aptitud.id_permiso_aptitud" => $id_permiso_aptitud])
                            ->get();
            $permiso_aptitud->empleado_aptitud = $query_empleado_aptitud;

            return $this->customResponse->is200Response($response , $permiso_aptitud);
        }else{
            $permiso_aptitud->count = false;

            return $this->customResponse->is200Response($response , $permiso_aptitud);
        }
    }

    public function validate_aptitud(Request $request , Response $response , $id)
    {
        $permiso_aptitud = $this->permisoAptitud->where(["id_permiso_aptitud" => $id])->get();
        if($permiso_aptitud->count() > 0)
        {
            $aptitud = new \stdClass();

            $aptitud = $permiso_aptitud[0]; 

            if($aptitud->estado == "CREATE")
            {
                $preguntas = $this->empleadoAptitud->where(["id_permiso_aptitud" => $aptitud->id_permiso_aptitud])->get();

                $errors = false;

                $status = "";

                foreach($preguntas as $item)
                {
                    if($item->respuesta == "Si")
                    {
                        $errors = true;
                        break;
                    }
                }

                if($errors){
                    $status = "PENDING";
                    //$configuration_html = $this->configuration->where(["code"=> "html_condicion_actual"])->get();
                    $configuration_person = $this->configuration->where(["code" => "reporte_aprobacion"])->get();
                    $json_info = "";
                    foreach($configuration_person as $item)
                    {
                        if(!empty($item->value))
                        {
                            $json_info = json_decode($item->value);
                        }
                    }
                    $msm = "Hola ".$json_info->nombre.", el permiso N# ".$aptitud->id_permiso." presenta anomalias en sus respuestas de ***Estado actual***";
                    $this->wsMessageController->send_text($json_info->celular , $msm);


                }else{
                    $status = "APROVED";
                }

                 $this->permisoAptitud->where(["id_permiso_aptitud" => $aptitud->id_permiso_aptitud])->update([
                    "estado" => $status
                ]);

                return $this->customResponse->is200Response($response , $status);
            }
        }else{
            $responseMessage = "permiso ".$id["id"]. "  not found";
            return $this->customResponse->is400Response($response , $responseMessage);
        }
    }

     

    public function update_status_permiso_aptitud(Request $request ,  Response $response , $id)
    {
        $this->permisoAptitud->where(["id_permiso_aptitud" => $id])->update([
            "estado" => "APROVED"
        ]);

        return $this->customResponse->is200Response($response , "Actualizado");
    }


    /**send mail notification */

    private function sendMail($plantilla , $destination)
	{
		//// Para enviar un correo HTML, debe establecerse la cabecera Content-type
		$cabeceras  = 'MIME-Version: 1.0' . "\r\n";
		$cabeceras .= 'Content-type: text/html; charset=UTF-8' . "\r\n";

		// Cabeceras adicionales
		$cabeceras .= 'From: HannilPro <sistemas@hannilsolutions.com>' . "\r\n";

		// Enviarlo

		$subject = 'Condición Actual';
		$msm = $plantilla;
		$msm = wordwrap($msm , 70);

		if(!mail($destination ,$subject , $msm , $cabeceras))
		{
			return false;
		}

		return true;

	
	}

}

?>