<?php


namespace App\Controllers;

use App\Models\User;
use App\Controllers\RolesController;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Respect\Validation\Validator as v;
use App\Validation\Validator;
use App\Security\AuthUser;
use App\Security\SessionCookie;

class AuthController  
{

    protected  $customResponse;

    protected  $user;

    protected  $validator;

    protected   $rol;

    public function  __construct()
    {
        $this->customResponse = new CustomResponse();

        $this->user = new User();

        $this->validator = new Validator();

        $this->rol = new RolesController();
    }

    /**
     * ENDPOINT GET /auth/session
     * El JWT llega en la cookie HttpOnly (ya validado por el middleware).
     * Devuelve usuario y menú, y renueva la cookie si el token tiene más de 30 min.
     */
    public function session(Request $request , Response $response)
    {
        $usuario = AuthUser::fromRequest($request);

        if(!$usuario || $usuario->active == 0)
        {
            $response = SessionCookie::clear($request , $response);
            return $this->customResponse->is401Response($response , "Sesión no válida");
        }

        $token = (array) $request->getAttribute("token");

        if(isset($token["iat"]) && time() - (int) $token["iat"] > 1800)
        {
            $remember = !empty($token["rem"]);
            $jwt = GenerateTokenController::generateToken($usuario->email , $remember);
            $response = SessionCookie::set($request , $response , $jwt , $remember , time() + GenerateTokenController::HORAS_SESION * 3600);
        }

        return $this->customResponse->is200ResponseLogin($response , "ok" , $this->getUsuario($usuario->email) , $this->getMenu($usuario->email));
    }

    /**
     * ENDPOINT POST /auth/logout  (público: debe funcionar aunque el token ya venció)
     */
    public function logout(Request $request , Response $response)
    {
        $response = SessionCookie::clear($request , $response);

        return $this->customResponse->is200Response($response , "sesión cerrada");
    }

    //ENDPOTIN POST Registrar uusuario
    public function Register(Request $request,Response $response)
    {
        $this->validator->validate($request,[
            "user"=>v::notEmpty(),
            "email"=>v::notEmpty()->email(),
            "password"=>v::notEmpty()
        ]);

        if($this->validator->failed())
        {
            $responseMessage = $this->validator->errors;
            return $this->customResponse->is400Response($response,$responseMessage);
        }

        if($this->EmailExist(CustomRequestHandler::getParam($request,"email")) )
        {
            $responseMessage = "el email ya se encuentra registrado";
            return $this->customResponse->is400Response($response,$responseMessage);
        }

        $passwordHash = $this->hashPassword(CustomRequestHandler::getParam($request,"password"));

        $this->user->create([
           "user"=>CustomRequestHandler::getParam($request,"user"),
            "email"=>CustomRequestHandler::getParam($request,"email"),
            "id_empresa"=>CustomRequestHandler::getParam($request , "id_empresa"),
            "password"=>$passwordHash
        ]);

        $responseMessage ="usuario creado";

        $this->customResponse->is200Response($response,$responseMessage);

    }

//function para encriptar contraseña
    public  function hashPassword($password)
  {
    return password_hash($password,PASSWORD_DEFAULT);
  }
//validar si existe un correo

    public function EmailExist($email)
    {
    $count =  $this->user->where(["email"=>$email])->count();

    if($count==0)
    {
        return false;
    }
    return true;
    }
//ENDP POINT POST -> login generación de toke, menu y datos de usuario

    public function Login(Request $request, Response $response)
    {
       $this->validator->validate($request,[
          "email"=>v::notEmpty()->email(),
          "password"=>v::notEmpty()
       ]);

       if($this->validator->failed())
       {
           $responseMessage = $this->validator->errors;
           return $this->customResponse->is400Response($response,$responseMessage);
       }
       $email = CustomRequestHandler::getParam($request,"email");

       $verifyAccount = $this->verifyAccount(CustomRequestHandler::getParam($request,"password"), $email);

       if($verifyAccount==false)
       {
           $responseMessage ="Error de sus credenciales";

           return $this->customResponse->is400Response($response,$responseMessage);
       }
       $verifyActive    = $this->verifyActive($email);
       
       #validacion para ver si el cliente se encuentra activo
       if($verifyActive==false){
           $responseMessage = "usuario inactivo";

           return $this->customResponse->is400Response($response , $responseMessage);
       }



       #enviar información usuario
       $getUsuario = $this->getUsuario($email);
       foreach($getUsuario as $item)
       {
            $this->user->where("id" , "=" , $item->id)->update([
                "last_login"  => date("Y-m-d H:i:s")
            ]);
       }
       #recuperar menu del logueado
       $getMenu = $this->getMenu($email);
       #generación de token: viaja SOLO en la cookie HttpOnly, nunca en el cuerpo
       $remember = filter_var(CustomRequestHandler::getParam($request , "remember" , false) , FILTER_VALIDATE_BOOLEAN);
       $jwt = GenerateTokenController::generateToken($email , $remember);
       $response = SessionCookie::set($request , $response , $jwt , $remember , time() + GenerateTokenController::HORAS_SESION * 3600);

       return $this->customResponse->is200ResponseLogin($response , "ok" , $getUsuario , $getMenu);
    }

    #function informacion del usuario
    public function getUsuario($email)
    {
        $usuario = $this->user->selectRaw('id, user,marca,active,email,url_img,role,created_at,updated_at, id_empresa')
                                ->where(["email"=>$email])->get();
        return $usuario;
    }
    #function menu del cliente por correo
    public function getMenu($email)
    {
      $menu = $this->rol->findSidebarByRol($email);

      return $menu;
    }


    #validar si el usuario se encuetra activo
    public function verifyActive($email){

        $active = "";

        $user = $this->user->where(["email"=>$email])->get();

        foreach($user as $key)
        {
            $active = $key->active;
        }
        if($active==0)
        {
            return false;
        }
            return true;
        
    }

    #validar email y contraseña de cliente
    public function verifyAccount($password,$email)
    {
        $hashPassword ="";
        
        $count = $this->user->where(["email"=>$email])->count();

        if($count==false)
        {
            return false;
        }

        $user = $this->user->where(["email"=>$email])->get();

        foreach ($user as $users)
        {
            $hashPassword = $users->password;
             
        }

        $verify = password_verify($password,$hashPassword);

        if($verify==false)
        {
            return false;
        }

        return true;
    }

    const RECOVERY_SEGUNDOS = 360;
    const RECOVERY_INTENTOS = 5;
    const RECOVERY_RESPUESTA = "Si el correo está registrado y activo, enviamos un código de verificación";

    /**
     * ENDPOINT POST /auth/recovery { email }
     * Envía un código al correo. Responde lo mismo exista o no el correo (evita
     * descubrir qué correos están registrados) y NUNCA devuelve un token.
     */
    public function recovery(Request $request , Response $response)
    {
        $this->validator->validate($request , [
            "email" => v::notEmpty()->email()
        ]);

        if ($this->validator->failed()) {
            return $this->customResponse->is400Response($response , "Ingrese un correo válido");
        }

        $email = CustomRequestHandler::getParam($request , "email");
        $user = $this->user->where("email" , "=" , $email)->where("active" , "!=" , 0)->first();

        if ($user)
        {
            // Máximo un código por minuto
            $pasados = $user->fecha_caducidad ? time() - strtotime($user->fecha_caducidad) : PHP_INT_MAX;
            if (!empty($user->token_pw) && $pasados < 60)
            {
                return $this->customResponse->is400Response($response , "Espere ".(60 - $pasados)." segundos para pedir otro código");
            }

            $token = $this->generateTokenFirma();

            $this->user->where("id" , "=" , $user->id)->update([
                "token_pw" => $token,
                "token_intentos" => 0,
                "fecha_caducidad" => date("Y-m-d H:i:s")
            ]);

            $this->mailRecovery($email , $token);
        }

        return $this->customResponse->is200Response($response , self::RECOVERY_RESPUESTA);
    }

    public function mailRecovery($destination , $token)
    {
        //// Para enviar un correo HTML, debe establecerse la cabecera Content-type
        $cabeceras  = 'MIME-Version: 1.0' . "\r\n";
        $cabeceras .= 'Content-type: text/html; charset=UTF-8' . "\r\n";

        // Cabeceras adicionales
        $cabeceras .= 'From: HannilPro <sistemas@hannilsolutions.com>' . "\r\n";

        // Enviarlo

        $subject = 'Código de recuperación de contraseña';

        $msm = 'Apreciado Cliente:<br>
                Reciba una cordial saludo.<br>
                este es su código de validacion: '.$token.' para recuperar su cuenta.<br>
                Vence en 6 minutos. Si usted no lo solicitó, ignore este correo.';
        $msm = wordwrap($msm , 70);

        if(!mail($destination ,$subject , $msm , $cabeceras))
        {
            return false;
        }

        return true;

    }

    /**
     * ENDPOINT POST /auth/recoveryT/tokevalidate { email , token }
     * Valida el código (máx. 6 min y 5 intentos) y entrega un token de un solo
     * uso, válido 10 min, que solo sirve para /auth/recoveryP/newPassword.
     */
    public function tokenValidateRecovery(Request $request , Response $response)
    {
        $this->validator->validate($request , [
            "token" => v::notEmpty(),
            "email" => v::notEmpty()
        ]);

        if ($this->validator->failed()) {
            return $this->customResponse->is400Response($response , "Ingrese el código");
        }

        $email = CustomRequestHandler::getParam($request , "email");
        $codigo = strtolower(trim((string) CustomRequestHandler::getParam($request , "token")));

        $user = $this->user->where("email" , "=" , $email)->where("active" , "!=" , 0)->first();

        if (!$user || empty($user->token_pw) || empty($user->fecha_caducidad))
        {
            return $this->customResponse->is400Response($response , "Código inválido o vencido, solicite uno nuevo");
        }

        if (time() - strtotime($user->fecha_caducidad) > self::RECOVERY_SEGUNDOS || (int) $user->token_intentos >= self::RECOVERY_INTENTOS)
        {
            $this->user->where("id" , "=" , $user->id)->update(["token_pw" => null]);
            return $this->customResponse->is400Response($response , "Código inválido o vencido, solicite uno nuevo");
        }

        if (!hash_equals((string) $user->token_pw , $codigo))
        {
            $this->user->where("id" , "=" , $user->id)->increment("token_intentos");
            $restantes = self::RECOVERY_INTENTOS - ((int) $user->token_intentos + 1);
            return $this->customResponse->is400Response($response , $restantes > 0 ? "Código incorrecto. Le quedan ".$restantes." intentos" : "Código inválido o vencido, solicite uno nuevo");
        }

        // Código consumido: no se puede reutilizar
        $this->user->where("id" , "=" , $user->id)->update(["token_pw" => null , "token_intentos" => 0]);

        return $this->customResponse->is200Response($response , [
            "reset_token" => GenerateTokenController::generateResetToken($user->email , $user->password)
        ]);
    }

    /**
     * ENDPOINT POST /auth/recoveryP/newPassword { reset_token , password }
     * El correo sale del token de restablecimiento, nunca del cuerpo.
     */
    public function newPassword(Request $request , Response $response)
    {
        $this->validator->validate($request , [
            "password" => v::notEmpty(),
            "reset_token" => v::notEmpty()
        ]);

        if ($this->validator->failed()) {
            return $this->customResponse->is400Response($response , "Datos incompletos");
        }

        $reset = GenerateTokenController::decodeResetToken(CustomRequestHandler::getParam($request , "reset_token"));
        if (!$reset)
        {
            return $this->customResponse->is400Response($response , "El enlace de recuperación venció, inicie de nuevo");
        }

        $user = $this->user->where("email" , "=" , $reset->sub)->where("active" , "!=" , 0)->first();

        // pwh: el token deja de servir en cuanto la contraseña cambia (un solo uso)
        if (!$user || !hash_equals($reset->pwh , hash("sha256" , (string) $user->password)))
        {
            return $this->customResponse->is400Response($response , "El enlace de recuperación ya fue usado, inicie de nuevo");
        }

        $password = (string) CustomRequestHandler::getParam($request , "password");
        if (!$this->passwordSegura($password))
        {
            return $this->customResponse->is400Response($response , "La contraseña debe tener mínimo 8 caracteres, mayúscula, minúscula, número y un símbolo");
        }

        $this->user->where("id" , "=" , $user->id)->update([
            "password" => $this->hashPassword($password)
        ]);

        return $this->customResponse->is200Response($response , "contraseña actualizada");
    }

    private function passwordSegura($password)
    {
        return mb_strlen($password) >= 8
            && preg_match('/[A-Z]/' , $password)
            && preg_match('/[a-z]/' , $password)
            && preg_match('/\d/' , $password)
            && preg_match('/[^A-Za-z0-9]/' , $password);
    }


    public function generateTokenFirma()
    {
        $bytes = openssl_random_pseudo_bytes(3);
        $hex   = bin2hex($bytes);

        return $hex;
    }


}

?>