<?php

namespace App\Requests;

class CustomRequestHandler
{


    public static function getParam($request,$key,$default=null)
    {
        $postParams = $request->getParsedBody();

        $getParams = $request->getQueryParams();

        $getBody = json_decode($request->getBody(),true);

        $result = $default;

        if(is_array($postParams) && isset($postParams[$key]))
        {
            $result = $postParams[$key];

        }else if(is_object($postParams) && property_exists($postParams, $key))
        {
            $result = $postParams->$key;
        }
        else if(is_array($getBody) && isset($getBody[$key]))
        {
            $result = $getBody[$key];

        }else if(isset($getParams[$key]))
        {
            $result = $getParams[$key];
        }
        return $result;
    }

    /**
     * En Slim 3 el tercer argumento del controlador es el arreglo de
     * parámetros de la ruta (['id' => 123]), no el número.
     * Ojo: (int) de un arreglo da 1, nunca usarlo directamente.
     */
    public static function routeId($args , $key = "id")
    {
        if(is_array($args))
        {
            return isset($args[$key]) ? (int) $args[$key] : 0;
        }

        return (int) $args;
    }

}