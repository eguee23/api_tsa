<?php
use App\Security\SessionCookie;

return function ($app)
{
    /*
     * Orígenes que pueden llamar al API con la cookie de sesión.
     * Se puede definir ALLOWED_ORIGINS en config/.env.php, p. ej.:
     *   define("ALLOWED_ORIGINS", "https://apps.internetinalambrico.com.co,http://localhost:4200");
     */
    $origenesPermitidos = array_filter(array_map("trim", explode(",",
        defined("ALLOWED_ORIGINS") ? ALLOWED_ORIGINS : "https://apps.internetinalambrico.com.co,http://localhost:4200"
    )));

    /*
     * 3) CSRF: con autenticación por cookie, toda petición que modifica datos debe
     *    traer X-Requested-With. Un formulario o <img> de otro sitio no puede ponerlo,
     *    y un fetch de otro origen exige preflight CORS, que solo pasa con la lista blanca.
     *    (Además la cookie es SameSite=Strict.)
     */
    $app->add(function ($req, $res, $next) {
        $metodo = strtoupper($req->getMethod());
        $cookies = $req->getCookieParams();

        if (!in_array($metodo, ["GET", "HEAD", "OPTIONS"], true)
            && isset($cookies[SessionCookie::NAME])
            && $req->getHeaderLine("X-Requested-With") !== "XMLHttpRequest")
        {
            $res->getBody()->write(json_encode(["success" => false, "response" => "Solicitud rechazada (CSRF)"]));
            return $res->withStatus(403)->withHeader("Content-Type", "application/json");
        }

        return $next($req, $res);
    });

    /*
     * 2) JWT: se lee de la cookie HttpOnly. Se mantiene el encabezado X-Auth-Token
     *    para clientes que no son navegador.
     */
    $app->add(new Tuupola\Middleware\JwtAuthentication([
    "ignore"=>["/auth/login", "/auth/logout", "/contratos/findByCus","/contratos/gps/save" , "/auth/recoveryT" , "/auth/recovery" , "/auth/recoveryP" ],
    "secret"=> SECRET_PASSWORD,
    "header" => "X-Auth-Token",
    "regexp" => "/(.*)/",
    "cookie" => SessionCookie::NAME,
    "error"=>function ($response,$arguments)
    {
        $data["success"]= false;
        $data["response"]=$arguments["message"];
        $data["status_code"] = "401";
        return $response->withHeader("Content-type","application/json")
            ->getBody()->write(json_encode($data,JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }
    ]));

    /*
     * 1) CORS (capa más externa). Con cookies no se puede usar "*": se responde
     *    solo al origen permitido. Sobrescribe los encabezados "*" de CustomResponse.
     */
    $app->add(function ($req, $res, $next) use ($origenesPermitidos) {
        $response = $next($req, $res);
        $origen = $req->getHeaderLine("Origin");

        $response = $response
            ->withoutHeader("Access-Control-Allow-Origin")
            ->withoutHeader("Access-Control-Allow-Credentials")
            ->withAddedHeader("Vary", "Origin");

        if ($origen !== "" && in_array($origen, $origenesPermitidos, true)) {
            $response = $response
                ->withHeader("Access-Control-Allow-Origin", $origen)
                ->withHeader("Access-Control-Allow-Credentials", "true")
                ->withHeader("Access-Control-Allow-Headers", "X-Requested-With,Content-Type,Accept,Origin,Authorization,X-Auth-Token")
                ->withHeader("Access-Control-Allow-Methods", "GET,POST,PUT,PATCH,OPTIONS,DELETE");
        }

        return $response;
    });
};
