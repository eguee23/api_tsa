<?php

namespace App\Controllers;

use App\Models\SGObservaciones;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Respect\Validation\Validator as v;
use App\Validation\Validator;
use App\Security\AuthUser;


class SGObservacionController
{
    private $customResponse;

    private $validator;

    private $observacion;

    public function __construct()
    {
        $this->customResponse = new CustomResponse();

        $this->validator = new Validator();

        $this->observacion = new SGObservaciones();
    }

    //post save
    public function save(Request $request , Response $response)
    {
        $this->validator->validate($request , [

            "observacion" => v::notEmpty(),
            "id_permiso" => v::notEmpty()
        ]);

        if($this->validator->failed())
        {
            $responseMessage = $this->validator->errors;

            return $this->customResponse->is400Response($response , $responseMessage);
        }

        $usuario = AuthUser::fromRequest($request);

        if(!$usuario)
        {
            return $this->customResponse->is400Response($response , "Usuario no autenticado");
        }

        $this->observacion->create([
            "observacion" => CustomRequestHandler::getParam($request , "observacion"),
            "id_usuario" => $usuario->id,
            "id_permiso" => (int) CustomRequestHandler::getParam($request , "id_permiso")
        ]);

        $responseMessage = "creado";

        return $this->customResponse->is200Response($response , $responseMessage);

    }

    //GET BY IDPERMISO
    public function findByIdPermiso(Request $request , Response $response , $id)
    {
        $list = $this->observacion->selectRaw('han_sg_permisos_observaciones.id_observacion , 
        han_sg_permisos_observaciones.observacion,
        han_sg_permisos_observaciones.created_at,
        han_sg_permisos_observaciones.url_img,
        han_sg_permisos_observaciones.id_permiso,
        users.user,
        users.url_img as photo')
        ->join("users" , "users.id" , "=" , "han_sg_permisos_observaciones.id_usuario")
        ->where(["han_sg_permisos_observaciones.id_permiso" => $id])
        ->get();

        $this->customResponse->is200Response($response , $list);
    }

    //delete
    public function delete(Request $request , Response $response , $id)
    {
        $usuario = AuthUser::fromRequest($request);

        $observacion = $this->observacion->where(["id_observacion" => CustomRequestHandler::routeId($id)])->first();

        if(!$usuario || !$observacion)
        {
            return $this->customResponse->is404Response($response , "Observación no encontrada");
        }

        // Solo el autor o un perfil distinto a técnico puede eliminar
        if($observacion->id_usuario != $usuario->id && AuthUser::isTecnico($usuario))
        {
            return $this->customResponse->is400Response($response , "No tiene permiso para eliminar esta observación");
        }

        $this->observacion->where(["id_observacion" => CustomRequestHandler::routeId($id)])->delete();

        return $this->customResponse->is200Response($response , "Eliminado con éxito");
    }

    //cargar imagen
    //post
    public function imagen(Request $request , Response $response)
    {
        $this->validator->validate($request , [
            "id_permiso" => v::notEmpty()
        ]);

        if($this->validator->failed())
        {
            return $this->customResponse->is400Response($response , $this->validator->errors);
        }

        $usuario = AuthUser::fromRequest($request);

        if(!$usuario)
        {
            return $this->customResponse->is400Response($response , "Usuario no autenticado");
        }

        $idPermiso = (int) CustomRequestHandler::getParam($request , "id_permiso");

        if($idPermiso <= 0)
        {
            return $this->customResponse->is400Response($response , "Permiso inválido");
        }

        $uploadedFiles = $request->getUploadedFiles();

        if(!isset($uploadedFiles['img']))
        {
            return $this->customResponse->is400Response($response , "No se recibió ninguna imagen");
        }

        $file = $uploadedFiles['img'];

        try{

            if($file->getError() !== UPLOAD_ERR_OK)
            {
                return $this->customResponse->is400Response($response , "Error al subir la imagen");
            }

            if($file->getSize() > self::MAX_IMG_SIZE)
            {
                return $this->customResponse->is400Response($response , "La imagen supera el tamaño máximo de 10 MB");
            }

            $filename = $this->moveToImg($idPermiso , $file);

            $this->observacion->create([
                "id_usuario" => $usuario->id,
                "id_permiso" => $idPermiso,
                "url_img"   => $filename
            ]);

            return $this->customResponse->is200Response($response , "creado");

        }catch(\Throwable $e)
        {
            return $this->customResponse->is400Response($response , $e->getMessage());
        }

    }

    const MAX_IMG_SIZE = 10485760; // 10 MB

    const BASE_PATH = '/home/internet/public_html/apps/Files/permisos';

    // Tipos MIME permitidos => extensión con la que se guarda (nunca la del cliente)
    const ALLOWED_MIME = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    private function moveToImg(int $idPermiso , $file)
    {
        // Validar el contenido real del archivo, no el nombre ni el Content-Type del cliente
        $tmp = $file->getStream()->getMetadata('uri');

        $finfo = new \finfo(FILEINFO_MIME_TYPE);

        $mime = $finfo->file($tmp);

        if(!isset(self::ALLOWED_MIME[$mime]) || @getimagesize($tmp) === false)
        {
            throw new \RuntimeException("Formato no permitido. Use JPG, PNG, WEBP o GIF");
        }

        $extension = self::ALLOWED_MIME[$mime];

        $filename = bin2hex(random_bytes(8)) . '.' . $extension;

        $this->ensureBaseDir();

        $path = self::BASE_PATH . '/' . $idPermiso;

        if(!is_dir($path))
        {
            mkdir($path , 0755 , true);
        }

        $file->moveTo($path . '/' . $filename);

        return $filename;
    }

    /**
     * Crea la carpeta base y un .htaccess que impide ejecutar scripts en ella.
     */
    private function ensureBaseDir()
    {
        if(!is_dir(self::BASE_PATH))
        {
            mkdir(self::BASE_PATH , 0755 , true);
        }

        $htaccess = self::BASE_PATH . '/.htaccess';

        if(!file_exists($htaccess))
        {
            file_put_contents($htaccess , implode("\n" , [
                "# Generado por la API: no ejecutar scripts en carpeta de subidas",
                "<FilesMatch \"\\.(php|phtml|php[0-9]|phar|pl|py|cgi|sh)$\">",
                "    <IfModule mod_authz_core.c>",
                "        Require all denied",
                "    </IfModule>",
                "</FilesMatch>",
                "<IfModule mod_php7.c>",
                "    php_flag engine off",
                "</IfModule>",
                ""
            ]));
        }
    }
}
