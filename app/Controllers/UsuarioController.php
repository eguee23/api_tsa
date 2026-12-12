<?php

namespace App\Controllers;

use App\Models\Usuario;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use App\Services\LlaveFirma;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Respect\Validation\Validator as v;
use App\Validation\Validator;



class UsuarioController
{

    protected  $customResponse;

    protected  $usuario;

    protected  $validator;

    public function  __construct()
    {
         $this->customResponse = new CustomResponse();

         $this->usuario = new Usuario();

         $this->validator = new Validator();
    }

    //**/EDIT USUARIO */
    public function updatedUserMailAndPass(Request $request , Response $response , $id)
    {
        if(!$this->adminDeEmpresaDe($request , CustomRequestHandler::routeId($id)))
        {
            return $this->customResponse->is400Response($response , "No autorizado");
        }

        $this->validator->validate($request , [
            "password" => v::notEmpty(),
            "email" => v::notEmpty()
        ]);

        if($this->validator->failed())
        {
            $responseMessage = $this->validator->errors;

            return $this->customResponse->is400Response($response , $responseMessage);
        }

        $passwordHash = $this->hashPassword(CustomRequestHandler::getParam($request,"password"));

        $this->usuario->where("id" , "=" , CustomRequestHandler::routeId($id))->update(
            [
                "password" => $passwordHash,
                "email" => CustomRequestHandler::getParam($request , "email"),
            ] );

        $responseMessage = "usuario actualizado";

        $this->customResponse->is200Response($response , $responseMessage);
    }

/**
 * Lista de usuarios Get
 */

    public function List(Request $request,Response $response , $id)
    {
        $usuarios = $this->usuario
                ->offset($id["id"])
                ->limit(5)
                ->get();
        $count = $this->usuario->count();
        $responseMenssage = ["total" => $count , "usuarios" => $usuarios];
        $this->customResponse->is200Response($response, $responseMenssage);
    }
/*
    Buscar por nombre el usuario para like Get
*/

    public function findByName(Request $request, Response $response, $name)
    {
        $getFindByName = $this->usuario
                                ->where("user", "like", "%".$name["name"]."%")
                                ->get(); 
        $this->customResponse->is200Response($response , $getFindByName);
    }

    /**buscar usuario por nombre y empresa*/

    public function findByNameAndEmpresa(Request $request , Response $response )
    {
        $this->validator->validate($request , [
            "name" => v::notEmpty(),
            "id_empresa" => v::notEmpty()
        ]);

        if($this->validator->failed())
        {
            $responseMessage = $this->validator->errors;

            return  $this->customResponse->is400Response($response , $responseMessage);
        }
        $name = CustomRequestHandler::getParam($request , "name");
        $id_empresa = CustomRequestHandler::getParam($request , "id_empresa");

        $getFindByNameEmpresa = $this->usuario->where("user" , "like" , "%".$name."%")
                                ->where("id_empresa", "=" , $id_empresa)
                                ->get();

        $this->customResponse->is200Response($response , $getFindByNameEmpresa);                  
    }
/**
 * Eliminacion de usuario por id delete
 */
    public function deleteById(Request $request , Response $response , $id)
    {
        $delete = $this->usuario->where(["id"=>$id])->delete();
        $responseMenssage = "Eliminado";
        $this->customResponse->is200Response($response , $responseMenssage);
    }
/**
 * Actualización de Usuarios por id patch
 */
    public function updateById(Request $request,Response $response,$id)
    {

        $this->validator->validate($request,[
            "user"=>v::notEmpty(),
            "email"=>v::notEmpty()->email(),
            "role"=>v::notEmpty()
        ]);

        if($this->validator->failed())
        {
            $responseMessage = $this->validator->errors;
            return $this->customResponse->is400Response($response,$responseMessage);
        }


        $this->usuario->where(['id'=>$id])->update([
            "user"=>CustomRequestHandler::getParam($request,"user"),
            "email"=>CustomRequestHandler::getParam($request,"email"),
            "role"=>CustomRequestHandler::getParam($request,"role"),
            "active"=>CustomRequestHandler::getParam($request , "active")
        ]);
        $responseMessage = "Actualizado";

        $this->customResponse->is200Response($response,$responseMessage);
    }

    /*
    *ENDPOINT GET id_empresa 
    */

    public function findByIdempresa(Request $request , Response $response  , $id)
    {
        $getFindByIdempresa = $this->usuario->where("id_empresa" , "=" , $id["id"])->get();

        $this->customResponse->is200Response($response , $getFindByIdempresa);
    }

    /*
    *ENDPOINT GET Generar firma digital
    */
    public function generateFirmaElectronica(Request $request , Response $response , $id)
    {
        $idUser = CustomRequestHandler::routeId($id);
        if(!$this->esPropioOAdmin($request , $idUser))
        {
            return $this->customResponse->is400Response($response , "No autorizado");
        }

        $error = LlaveFirma::generar($idUser);
        if($error)
        {
            return $this->customResponse->is400Response($response , $error);
        }

        return $this->customResponse->is200Response($response , "firma creada");
    }

    /*
    *ENDPOINT GET user for id
    */
    public function findKeyById(Request $request , Response $response , $id)
    {
        // Antes devolvía la llave PRIVADA de cualquier usuario. Ahora: solo la pública y solo la propia.
        $sesion = AuthUser::fromRequest($request);
        if(!$sesion || (int) $sesion->id !== CustomRequestHandler::routeId($id))
        {
            return $this->customResponse->is400Response($response , "No autorizado");
        }

        $publica = $this->usuario->where("id" , "=" , (int) $sesion->id)->value("public_key");

        return $this->customResponse->is200Response($response , [["public_key" => $publica , "private_key" => null]]);
    }

    /*
    *ENDPOINT PATCH UPDATED PASSWORD
    */


    public function updatedPassword(Request $request , Response $response , $id)
    {
        // Restablecer la contraseña de otro usuario: solo ADMIN_ADMIN y de su empresa.
        // El propio usuario cambia la suya en PATCH /usuarios/me/password (pide la actual).
        if(!$this->adminDeEmpresaDe($request , CustomRequestHandler::routeId($id)))
        {
            return $this->customResponse->is400Response($response , "No autorizado");
        }

        $this->validator->validate($request , [
            "password" => v::notEmpty()
        ]);

        if($this->validator->failed())
        {
            $responseMessage = $this->validator->errors;

            return $this->customResponse->is400Response($response , $responseMessage);
        }

        $passwordHash = $this->hashPassword(CustomRequestHandler::getParam($request,"password"));

        $this->usuario->where("id" , "=" , CustomRequestHandler::routeId($id))->update(["password" => $passwordHash] );

        $responseMessage = "contraseña actualizada";

        $this->customResponse->is200Response($response , $responseMessage);
    }

    //function para encriptar contraseña
    public  function hashPassword($password)
        
    {
            return password_hash($password,PASSWORD_DEFAULT);
        
    }


    /**POST BUSCAR POR NOMBRE Y EMPRESA */
    public function findNameAndEmpresa(Request $request , Response $response)
    {
        $this->validator->validate($request , [
            "query" => v::notEmpty(),
            "idEmpresa" => v::notEmpty()
        ]);

        if($this->validator->failed())
        {
            $responseMessage = $this->validator->errors;

            return $this->customResponse->is400Response($response , $responseMessage);
        }

        $list = $this->usuario->selectRaw('id, user , email, id_empresa')
                                ->where('user' , 'LIKE' ,  '%'.CustomRequestHandler::getParam($request , 'query').'%')
                                ->where(['id_empresa' => CustomRequestHandler::getParam($request , 'idEmpresa')])
                                ->where(['active' => 1])
                                ->get();

        $this->customResponse->is200Response($response , $list);


    }


    /**    updated imagen */
    public function changeImagen(Request $request , Response $response)
    {
        $idUser = (int) CustomRequestHandler::getParam($request , "id_usuario");
        if(!$this->esPropioOAdmin($request , $idUser))
        {
            return $this->customResponse->is400Response($response , "No autorizado");
        }

        $archivos = $request->getUploadedFiles();
        $resultado = PerfilController::guardarAvatar(isset($archivos["img"]) ? $archivos["img"] : null , $idUser);

        if(isset($resultado["error"]))
        {
            return $this->customResponse->is400Response($response , $resultado["error"]);
        }

        return $this->customResponse->is200Response($response , "Actualizado");
    }

    /** ¿Es el propio usuario, o un ADMIN_ADMIN de la misma empresa? */
    private function esPropioOAdmin($request , $idUser)
    {
        $sesion = AuthUser::fromRequest($request);
        if(!$sesion || !$idUser)
        {
            return false;
        }
        if((int) $sesion->id === (int) $idUser)
        {
            return true;
        }
        return $this->adminDeEmpresaDe($request , $idUser);
    }

    private function adminDeEmpresaDe($request , $idUser)
    {
        $sesion = AuthUser::fromRequest($request);
        if(!$sesion || $sesion->role !== "ADMIN_ADMIN")
        {
            return false;
        }
        return $this->usuario->where("id" , "=" , (int) $idUser)->where("id_empresa" , "=" , $sesion->id_empresa)->exists();
    }




         

}

?>