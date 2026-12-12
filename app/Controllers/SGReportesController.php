<?php

namespace App\Controllers;

use App\Models\SGPermiso;
use App\Models\SGPermisoEmpleado;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Respect\Validation\Validator as v;
use App\Validation\Validator;
use App\DomainDTO\TreeNode;
use App\Models\SGPermisoVehiculo;
use App\Models\SGVehiculos;
use App\Models\SGVehiculosGeneralidades;
use App\Security\AuthUser;
use App\Services\Kilometraje;


class SGReportesController
{
    protected $permiso;

    protected $permiso_empleado;

    protected $customResponse;

    protected $validator;

    protected $vehiculo_permiso;

    public function __construct()
    {
        $this->permiso = new SGPermiso();

        $this->permiso_empleado = new SGPermisoEmpleado();

        $this->customResponse = new CustomResponse();

        $this->validator = new Validator();

        $this->vehiculo_permiso = new SGPermisoVehiculo();
    }

    /**select 
concat(han_sg_permiso_trabajo.prefijo ,' ' ,han_sg_permiso_trabajo.indicativo) as label, users.user as name,  
users.url_img as avatar from han_sg_permiso_trabajo
inner join users on users.id = han_sg_permiso_trabajo.id_usuario 
where han_sg_permiso_trabajo.fecha_inicio = "2023-06-24" */

    public function treeNode(Request $request , Response $response)
    {
        $fecha = CustomRequestHandler::getParam($request , "fecha");

        if(empty($fecha))
        {
            $fecha = date("Y-m-d");

            $list = $this->permiso->selectRaw("concat(han_sg_permiso_trabajo.prefijo ,' ' ,han_sg_permiso_trabajo.indicativo) as label, users.user as name,  
            users.url_img as avatar ,  han_sg_permiso_trabajo.id_permiso , han_sg_permiso_trabajo.id_usuario")
            ->join("users" , "users.id" , "=" ,"han_sg_permiso_trabajo.id_usuario")
            ->where("han_sg_permiso_trabajo.fecha_inicio"  , "=" , $fecha)
            ->where("han_sg_permiso_trabajo.estado" , "!=" , 0)
            ->get();
        }else{

            $list = $this->permiso->selectRaw("concat(han_sg_permiso_trabajo.prefijo ,' ' ,han_sg_permiso_trabajo.indicativo) as label, users.user as name,  
            users.url_img as avatar ,  han_sg_permiso_trabajo.id_permiso , han_sg_permiso_trabajo.id_usuario")
            ->join("users" , "users.id" , "=" ,"han_sg_permiso_trabajo.id_usuario")
            ->where("han_sg_permiso_trabajo.fecha_inicio"  , "=" , $fecha)
            ->where("han_sg_permiso_trabajo.estado" , "!=" , 0)
            ->get();
        }

        if($list->count() == 0)
        {   
            return $this->customResponse->is200Response($response , $list);
        } 
        $treeNode = new \stdClass();
        $treeNode->label = 'Permiso por dia';
        $treeNode->type = 'person';
        $treeNode->styleClass = 'p-person';
        $treeNode->expanded = true;
        $treeNode->data = array('name' => $fecha , 'avatar' => 'https://apps.internetinalambrico.com.co/Files/profile/default.jpg');

        $creadores =  array();

        foreach($list as $item)
        {
            $object = new \stdClass();

            $object->label = $item->label;
            $object->type = 'person';
            $object->styleClass = 'p-person';
            $object->expanded =  true;
            $temp = array('name' => substr($item->name , 0 ,10) , 'avatar' => 'https://apps.internetinalambrico.com.co/Files/profile/'.$item->avatar);
            $object->data = $temp;
            $object->children =  $this->getList($item->id_permiso , $item->id_usuario);
            
            array_push($creadores , $object);
        }

        $treeNode->children = $creadores;

        $this->customResponse->is200Response($response , $treeNode);
    }

    private function getList($idPermiso , $idUser)
    {
        /**select users.user from han_sg_permisos_empleados 
        inner join users on users.id = han_sg_permisos_empleados.id_user
        where han_sg_permisos_empleados.id_user not in (57) and han_sg_permisos_empleados.id_permiso_trabajo = 6 */
        $user = $this->permiso_empleado->selectRaw('users.user')
            ->join("users","users.id" , "=" ,  "han_sg_permisos_empleados.id_user")
            ->where("han_sg_permisos_empleados.id_permiso_trabajo" , "=" , $idPermiso)
            ->whereNotIn("han_sg_permisos_empleados.id_user" ,  [$idUser])
            ->get();

        
        $children = array();

        if($user->count() > 0)
        {
            foreach($user as $item)
                {
                    $child = new \stdClass();
                    $child->label = substr($item->user , 0 , 10);
                    $child->styleClass = 'department-cfo';

                    array_push($children , $child);

                }
        }

        return $children;


    }

    /**
     * GET /seguridad/reportes/kilometros?vehiculo_id&initial&finally
     * Detalle diario de un vehículo: lectura, recorrido, anomalías, permisos y conductores.
     */
    public function reporte_vehiculo_kilometraje(Request $request , Response $response)
    {
        $usuario = AuthUser::fromRequest($request);
        if(!$usuario)
        {
            return $this->customResponse->is401Response($response , "Sesión no válida");
        }

        list($desde , $hasta , $error) = Kilometraje::rango(
            (string) CustomRequestHandler::getParam($request , "initial"),
            (string) CustomRequestHandler::getParam($request , "finally")
        );
        if($error)
        {
            return $this->customResponse->is400Response($response , $error);
        }

        $vehiculo = SGVehiculos::where("vehiculo_id" , "=" , (int) CustomRequestHandler::getParam($request , "vehiculo_id"))
                        ->where("id_empresa" , "=" , $usuario->id_empresa)
                        ->first();
        if(!$vehiculo)
        {
            return $this->customResponse->is404Response($response , "Vehículo no encontrado");
        }

        $id = (int) $vehiculo->vehiculo_id;
        $lecturas = Kilometraje::lecturasDiarias([$id] , $desde , $hasta);
        $previa = Kilometraje::lecturaPrevia([$id] , $desde , [$id => $vehiculo->vehiculo_tipo]);

        $calculo = Kilometraje::calcular(
            isset($lecturas[$id]) ? $lecturas[$id] : [],
            isset($previa[$id]) ? $previa[$id] : null,
            $vehiculo->vehiculo_tipo
        );

        // Permisos, conductores y hallazgos de cada día
        $usos = $this->vehiculo_permiso->selectRaw("DATE(han_sg_permisos_vehiculos.created_at) as fecha,
                            han_sg_permisos_vehiculos.permiso_vehiculo_id,
                            CONCAT(han_sg_permiso_trabajo.prefijo , ' ' , han_sg_permiso_trabajo.indicativo) as permiso,
                            han_sg_permiso_trabajo.lugar_de_trabajo,
                            users.user as conductor")
                    ->join("han_sg_permiso_trabajo" , "han_sg_permiso_trabajo.id_permiso" , "=" , "han_sg_permisos_vehiculos.permiso_id")
                    ->leftJoin("users" , "users.id" , "=" , "han_sg_permisos_vehiculos.conductor_id")
                    ->where("han_sg_permisos_vehiculos.vehiculo_id" , "=" , $id)
                    ->where("han_sg_permisos_vehiculos.estado" , "=" , 1)
                    ->where("han_sg_permisos_vehiculos.created_at" , ">=" , $desde." 00:00:00")
                    ->where("han_sg_permisos_vehiculos.created_at" , "<=" , $hasta." 23:59:59")
                    ->orderBy("han_sg_permisos_vehiculos.created_at")
                    ->get();

        $hallazgos = $this->hallazgosPorPermisoVehiculo($usos->pluck("permiso_vehiculo_id")->all());
        $porDia = $usos->groupBy("fecha");

        $dias = [];
        foreach($calculo["dias"] as $d)
        {
            $delDia = $porDia->get($d["fecha"] , collect());
            $d["permisos"] = $delDia->pluck("permiso")->unique()->values();
            $d["lugares"] = $delDia->pluck("lugar_de_trabajo")->filter()->unique()->values();
            $d["conductores"] = $delDia->pluck("conductor")->filter()->unique()->values();
            $d["hallazgos"] = $this->juntarHallazgos($delDia->pluck("permiso_vehiculo_id")->all() , $hallazgos);
            $dias[] = $d;
        }

        // Días con permiso pero sin lectura de odómetro
        $conLectura = array_column($calculo["dias"] , "fecha");
        $sinLectura = $porDia->keys()->filter(function($f) use ($conLectura) { return !in_array($f , $conLectura , true); })->values();

        $calculo["dias"] = $dias;
        $calculo["sin_lectura"] = $sinLectura;
        $calculo["promedio_dia"] = $calculo["dias_uso"] > 0 ? round($calculo["km_total"] / max(1 , $calculo["dias_uso"] - $calculo["anomalias"]) , 1) : 0;
        $calculo["umbral_dia"] = Kilometraje::umbral($vehiculo->vehiculo_tipo);
        $calculo["vehiculo"] = [
            "vehiculo_id" => $id,
            "placa" => $vehiculo->vehiculo_placa,
            "tipo" => $vehiculo->vehiculo_tipo
        ];
        $calculo["desde"] = $desde;
        $calculo["hasta"] = $hasta;

        return $this->customResponse->is200Response($response , $calculo);
    }

    /**
     * GET /seguridad/reportes/vehiculos/resumen?desde&hasta
     * Resumen de la flota en el rango: km, días de uso, conductores, hallazgos y anomalías.
     */
    public function resumen_flota(Request $request , Response $response)
    {
        $usuario = AuthUser::fromRequest($request);
        if(!$usuario)
        {
            return $this->customResponse->is401Response($response , "Sesión no válida");
        }

        list($desde , $hasta , $error) = Kilometraje::rango(
            (string) CustomRequestHandler::getParam($request , "desde"),
            (string) CustomRequestHandler::getParam($request , "hasta")
        );
        if($error)
        {
            return $this->customResponse->is400Response($response , $error);
        }

        $vehiculos = SGVehiculos::selectRaw("han_sg_vehiculos.vehiculo_id, han_sg_vehiculos.vehiculo_placa, han_sg_vehiculos.vehiculo_tipo, han_marca.marca_nombre")
                        ->leftJoin("han_marca" , "han_marca.id_marca" , "=" , "han_sg_vehiculos.id_marca")
                        ->where("han_sg_vehiculos.id_empresa" , "=" , $usuario->id_empresa)
                        ->get();

        $ids = $vehiculos->pluck("vehiculo_id")->map(function($v){ return (int) $v; })->all();
        $lecturas = Kilometraje::lecturasDiarias($ids , $desde , $hasta);
        $previas = Kilometraje::lecturaPrevia($ids , $desde , $vehiculos->pluck("vehiculo_tipo" , "vehiculo_id")->all());

        $usos = $ids ? $this->vehiculo_permiso->selectRaw("han_sg_permisos_vehiculos.vehiculo_id,
                            han_sg_permisos_vehiculos.permiso_vehiculo_id,
                            DATE(han_sg_permisos_vehiculos.created_at) as fecha,
                            users.user as conductor")
                    ->leftJoin("users" , "users.id" , "=" , "han_sg_permisos_vehiculos.conductor_id")
                    ->whereIn("han_sg_permisos_vehiculos.vehiculo_id" , $ids)
                    ->where("han_sg_permisos_vehiculos.estado" , "=" , 1)
                    ->where("han_sg_permisos_vehiculos.created_at" , ">=" , $desde." 00:00:00")
                    ->where("han_sg_permisos_vehiculos.created_at" , "<=" , $hasta." 23:59:59")
                    ->get()
                    ->groupBy("vehiculo_id") : collect();

        $todosPv = $usos->flatten(1)->pluck("permiso_vehiculo_id")->all();
        $hallazgos = $this->hallazgosPorPermisoVehiculo($todosPv);

        $filas = [];
        $tot = ["km" => 0.0 , "usos" => 0 , "hallazgos" => 0 , "anomalias" => 0 , "usados" => 0];

        foreach($vehiculos as $v)
        {
            $id = (int) $v->vehiculo_id;
            $calc = Kilometraje::calcular(
                isset($lecturas[$id]) ? $lecturas[$id] : [],
                isset($previas[$id]) ? $previas[$id] : null,
                $v->vehiculo_tipo
            );
            $u = $usos->get($id , collect());
            $nHallazgos = 0;
            foreach($u->pluck("permiso_vehiculo_id") as $pv)
            {
                $nHallazgos += isset($hallazgos[$pv]) ? count($hallazgos[$pv]) : 0;
            }

            $fila = [
                "vehiculo_id" => $id,
                "placa" => $v->vehiculo_placa,
                "tipo" => $v->vehiculo_tipo,
                "marca" => $v->marca_nombre,
                "km" => $calc["km_total"],
                "usos" => $u->count(),
                "dias_uso" => $u->pluck("fecha")->unique()->count(),
                "conductores" => $u->pluck("conductor")->filter()->unique()->values(),
                "hallazgos" => $nHallazgos,
                "anomalias" => $calc["anomalias"],
                "lectura_final" => $calc["lectura_final"]
            ];
            $filas[] = $fila;

            $tot["km"] += $fila["km"];
            $tot["usos"] += $fila["usos"];
            $tot["hallazgos"] += $nHallazgos;
            $tot["anomalias"] += $calc["anomalias"];
            $tot["usados"] += $fila["usos"] > 0 ? 1 : 0;
        }

        usort($filas , function($a , $b) { return $b["km"] <=> $a["km"] ?: $b["usos"] <=> $a["usos"]; });

        $tot["km"] = round($tot["km"] , 1);
        $tot["vehiculos"] = count($filas);

        return $this->customResponse->is200Response($response , [
            "desde" => $desde,
            "hasta" => $hasta,
            "totales" => $tot,
            "vehiculos" => $filas
        ]);
    }

    /**
     * GET /seguridad/reportes/vehiculos?fecha
     * Vehículos usados en permisos de un día (empresa de la sesión).
     */
    public function reporte_permiso_vehicular(Request $request , Response $response)
    {
        $usuario = AuthUser::fromRequest($request);
        if(!$usuario)
        {
            return $this->customResponse->is401Response($response , "Sesión no válida");
        }

        $fecha = (string) CustomRequestHandler::getParam($request , "fecha");
        list($fecha , , $error) = Kilometraje::rango($fecha , $fecha);
        if($error)
        {
            return $this->customResponse->is400Response($response , $error);
        }

        $lista = $this->permiso->selectRaw("han_sg_permiso_trabajo.id_permiso ,
                        han_sg_permiso_trabajo.prefijo ,
                        han_sg_permiso_trabajo.indicativo ,
                        han_sg_permiso_trabajo.lugar_de_trabajo ,
                        han_sg_permisos_vehiculos.permiso_vehiculo_id ,
                        han_sg_permisos_vehiculos.kilometro ,
                        han_sg_permisos_vehiculos.observaciones ,
                        han_sg_permisos_vehiculos.created_at as registrado ,
                        users.user ,
                        han_sg_vehiculos.vehiculo_id ,
                        han_sg_vehiculos.vehiculo_placa ,
                        han_sg_vehiculos.vehiculo_tipo ,
                        han_sg_vehiculos.vehiculo_cilindraje ,
                        han_sg_vehiculos.vehiculo_modelo")
            ->join("han_sg_permisos_vehiculos" , "han_sg_permisos_vehiculos.permiso_id" , "=" , "han_sg_permiso_trabajo.id_permiso")
            ->join("han_sg_vehiculos" , "han_sg_vehiculos.vehiculo_id" , "=" , "han_sg_permisos_vehiculos.vehiculo_id")
            ->leftJoin("users" , "users.id" , "=" , "han_sg_permisos_vehiculos.conductor_id")
            ->where("han_sg_permiso_trabajo.fecha_inicio" , "=" , $fecha)
            ->where("han_sg_permiso_trabajo.id_empresa" , "=" , $usuario->id_empresa)
            ->where("han_sg_permisos_vehiculos.estado" , "=" , 1)
            ->orderBy("han_sg_vehiculos.vehiculo_placa")
            ->get();

        $ids = $lista->pluck("vehiculo_id")->unique()->map(function($v){ return (int) $v; })->values()->all();
        $previas = Kilometraje::lecturaPrevia($ids , $fecha , $lista->pluck("vehiculo_tipo" , "vehiculo_id")->all());
        $hallazgos = $this->hallazgosPorPermisoVehiculo($lista->pluck("permiso_vehiculo_id")->all());

        $resultado = $lista->map(function($v) use ($previas , $hallazgos) {
            $previa = isset($previas[(int) $v->vehiculo_id]) ? $previas[(int) $v->vehiculo_id] : null;
            $km = $v->kilometro > 0 ? (float) $v->kilometro : null;

            // Mismas reglas que el reporte de kilometraje (décima, retroceso, salto)
            $dia = ["lectura" => $km , "recorrido" => null , "anomalia" => null , "decima" => false];
            if($km !== null && $previa !== null)
            {
                $calculo = Kilometraje::calcular([["fecha" => "" , "lectura" => $km]] , $previa , $v->vehiculo_tipo);
                $dia = $calculo["dias"][0];
            }

            $datos = $v->toArray();
            $datos["kilometro"] = $dia["lectura"];
            $datos["kilometro_registrado"] = $km;
            $datos["decima"] = $dia["decima"];
            $datos["lectura_anterior"] = $previa;
            $datos["recorrido"] = $dia["recorrido"];
            $datos["anomalia"] = $dia["anomalia"];
            $datos["hallazgos"] = isset($hallazgos[$v->permiso_vehiculo_id]) ? $hallazgos[$v->permiso_vehiculo_id] : [];
            return $datos;
        })->values();

        return $this->customResponse->is200Response($response , $resultado);
    }

    /** Ítems marcados "Malo" en la inspección, por permiso_vehiculo_id */
    private function hallazgosPorPermisoVehiculo(array $ids)
    {
        if(!$ids) { return []; }

        $filas = SGVehiculosGeneralidades::selectRaw("han_sg_vehiculos_generalidades.permiso_vehiculo_id, han_sg_generalidades.nombre")
                    ->join("han_sg_generalidades" , "han_sg_generalidades.id_generalidades" , "=" , "han_sg_vehiculos_generalidades.generalidades_id")
                    ->whereIn("han_sg_vehiculos_generalidades.permiso_vehiculo_id" , $ids)
                    ->where("han_sg_vehiculos_generalidades.inspeccion" , "=" , "Malo")
                    ->get();

        $res = [];
        foreach($filas as $f)
        {
            $res[$f->permiso_vehiculo_id][] = $f->nombre;
        }
        return $res;
    }

    private function juntarHallazgos(array $pvIds , array $hallazgos)
    {
        $todos = [];
        foreach($pvIds as $pv)
        {
            if(isset($hallazgos[$pv])) { $todos = array_merge($todos , $hallazgos[$pv]); }
        }
        return array_values(array_unique($todos));
    }
}
