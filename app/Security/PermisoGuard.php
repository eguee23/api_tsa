<?php

namespace App\Security;

use App\Models\SGPermiso;
use App\Models\SGPermisoVehiculo;

/**
 * Regla única para saber si un usuario puede modificar el contenido de un
 * permiso de trabajo (integrantes, peligros, etc.):
 *  - el permiso es de la empresa del usuario
 *  - el permiso está abierto (estado 1)
 *  - el usuario es el creador o tiene un perfil no técnico
 */
class PermisoGuard
{
    /**
     * @return SGPermiso|string  el permiso, o el motivo por el que no puede editarlo
     */
    public static function editable($usuario , $id_permiso)
    {
        if(!$usuario)
        {
            return "Usuario no autenticado";
        }

        $permiso = SGPermiso::where("id_permiso" , "=" , (int) $id_permiso)
                    ->where("id_empresa" , "=" , $usuario->id_empresa)
                    ->first();

        if(!$permiso)
        {
            return "Permiso no encontrado";
        }

        if($permiso->estado != 1)
        {
            return "El permiso no está abierto";
        }

        if($permiso->id_usuario != $usuario->id && AuthUser::isTecnico($usuario))
        {
            return "Solo el creador del permiso puede modificarlo";
        }

        return $permiso;
    }

    /**
     * Igual que editable(), pero partiendo de un vehículo del permiso (activo).
     * @return array|string  [SGPermisoVehiculo, SGPermiso] o el motivo
     */
    public static function editableVehiculo($usuario , $permiso_vehiculo_id)
    {
        $vehiculo = SGPermisoVehiculo::where("permiso_vehiculo_id" , "=" , (int) $permiso_vehiculo_id)
                        ->where("estado" , "=" , 1)
                        ->first();

        if(!$vehiculo)
        {
            return "Vehículo no encontrado en el permiso";
        }

        $permiso = self::editable($usuario , $vehiculo->permiso_id);

        if(is_string($permiso))
        {
            return $permiso;
        }

        return [$vehiculo , $permiso];
    }
}
