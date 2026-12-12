<?php

namespace App\Services;

use App\Models\SGPermisoVehiculo;

/**
 * Kilometraje a partir de las lecturas de odómetro que el conductor registra
 * en cada permiso (han_sg_permisos_vehiculos.kilometro).
 *
 * Reglas:
 *  - Una lectura por día: la mayor del día (varios permisos el mismo día).
 *  - Recorrido del día = lectura del día - última lectura VÁLIDA anterior
 *    (se usa la anterior al rango para que el primer día también cuente).
 *  - Lectura digitada con la décima del odómetro (639637 en vez de 63963,7): si al
 *    dividirla entre 10 es coherente, se toma así y se marca "decima".
 *  - Lectura menor que la anterior  -> "retroceso" (error de digitación): no suma
 *    y no cambia la base.
 *  - Recorrido mayor al umbral diario -> "salto" (probable dígito de más): no suma
 *    y no cambia la base.
 *  - Si dos lecturas seguidas son coherentes entre sí pero no con la base, la base
 *    era la errada: se re-ancla en ellas (un error no arrastra el resto del rango).
 */
class Kilometraje
{
    const UMBRAL_DIA = ["MOTOCICLETA" => 600, "CAMIONETA" => 1200];
    const UMBRAL_DEFECTO = 1000;

    public static function umbral($tipo)
    {
        return isset(self::UMBRAL_DIA[$tipo]) ? self::UMBRAL_DIA[$tipo] : self::UMBRAL_DEFECTO;
    }

    /**
     * Lecturas diarias de varios vehículos en [desde, hasta] (fechas Y-m-d, inclusivas)
     * @return array vehiculo_id => [ ["fecha" => Y-m-d, "lectura" => float], ... ]
     */
    public static function lecturasDiarias(array $vehiculoIds, $desde, $hasta)
    {
        if (!$vehiculoIds) {
            return [];
        }

        $filas = SGPermisoVehiculo::selectRaw("vehiculo_id, DATE(created_at) as fecha, MAX(kilometro) as lectura")
            ->whereIn("vehiculo_id", $vehiculoIds)
            ->where("estado", "=", 1)
            ->where("kilometro", ">", 0)
            ->where("created_at", ">=", $desde . " 00:00:00")
            ->where("created_at", "<=", $hasta . " 23:59:59")
            ->groupBy("vehiculo_id", "fecha")
            ->orderBy("fecha")
            ->get();

        $res = [];
        foreach ($filas as $f) {
            $res[(int) $f->vehiculo_id][] = ["fecha" => $f->fecha, "lectura" => (float) $f->lectura];
        }
        return $res;
    }

    /**
     * Última lectura confiable antes de $desde, por vehículo.
     * No toma la última lectura sin más (puede ser un error de digitación): limpia las
     * lecturas de los 45 días previos con calcular() y devuelve la última válida.
     * Si no hubo lecturas en ese lapso, usa la última registrada.
     */
    public static function lecturaPrevia(array $vehiculoIds, $desde, array $tipos = [])
    {
        if (!$vehiculoIds) {
            return [];
        }

        $antes = date("Y-m-d", strtotime($desde . " -1 day"));
        $inicio = date("Y-m-d", strtotime($desde . " -45 days"));
        $res = [];

        foreach (self::lecturasDiarias($vehiculoIds, $inicio, $antes) as $id => $lecturas) {
            $tipo = isset($tipos[$id]) ? $tipos[$id] : null;
            $calculo = self::calcular($lecturas, null, $tipo);
            if ($calculo["lectura_final"] !== null) {
                $res[$id] = (float) $calculo["lectura_final"];
            }
        }

        $faltan = array_values(array_diff(array_map("intval", $vehiculoIds), array_keys($res)));
        if ($faltan) {
            $ultimas = SGPermisoVehiculo::selectRaw("vehiculo_id, MAX(created_at) as ultima")
                ->whereIn("vehiculo_id", $faltan)
                ->where("estado", "=", 1)
                ->where("kilometro", ">", 0)
                ->where("created_at", "<", $desde . " 00:00:00")
                ->groupBy("vehiculo_id")
                ->get();

            foreach ($ultimas as $u) {
                $res[(int) $u->vehiculo_id] = (float) SGPermisoVehiculo::where("vehiculo_id", "=", $u->vehiculo_id)
                    ->where("created_at", "=", $u->ultima)
                    ->where("kilometro", ">", 0)
                    ->max("kilometro");
            }
        }
        return $res;
    }

    /**
     * Calcula recorrido diario y anomalías.
     * @return array ["dias" => [...], "km_total" => float, "dias_uso" => int, "anomalias" => int,
     *                "lectura_inicial" => ?float, "lectura_final" => ?float, "max_dia" => ?array]
     */
    public static function calcular(array $lecturas, $previa, $tipo)
    {
        $umbral = self::umbral($tipo);
        $base = $previa ?: null;
        $dias = [];
        $total = 0.0;
        $anomalias = 0;
        $max = null;

        // Lectura anómala pendiente: si la siguiente es coherente con ella (y no con la base),
        // las dos juntas pasan a ser la nueva base. Así un error en la base no arrastra el resto del rango.
        $candidata = null;

        foreach ($lecturas as $l) {
            $lectura = $l["lectura"];
            $dia = ["fecha" => $l["fecha"], "lectura" => $lectura, "recorrido" => null, "anomalia" => null, "decima" => false];

            if ($base === null) {
                $base = $lectura;               // primera lectura conocida: es la base
                $dias[] = $dia;
                continue;
            }

            // La base pudo quedar con la décima incluida (p. ej. la lectura previa al rango)
            if ($lectura < $base && self::coherente($lectura - $base / 10, $umbral)) {
                $base = round($base / 10, 1);
            }
            // Lectura digitada con la décima del odómetro: 639637 → 63963,7
            if (!self::coherente($lectura - $base, $umbral) && self::coherente($lectura / 10 - $base, $umbral)) {
                $lectura = round($lectura / 10, 1);
                $dia["lectura"] = $lectura;
                $dia["decima"] = true;
            }

            $delta = $lectura - $base;

            if (self::coherente($delta, $umbral)) {
                $dia["recorrido"] = round($delta, 1);
                $base = $lectura;
                $candidata = null;
            } elseif ($candidata !== null && self::coherente($lectura - $candidata, $umbral)) {
                // Re-anclaje: dos lecturas seguidas coherentes entre sí
                $dia["recorrido"] = round($lectura - $candidata, 1);
                $dia["reancla"] = true;
                $base = $lectura;
                $candidata = null;
            } else {
                $dia["anomalia"] = $delta < 0 ? "retroceso" : "salto";
                $anomalias++;
                $candidata = $lectura;
            }

            if ($dia["anomalia"] === null) {
                $total += $dia["recorrido"];
                if ($max === null || $dia["recorrido"] > $max["km"]) {
                    $max = ["fecha" => $l["fecha"], "km" => $dia["recorrido"]];
                }
            }
            unset($dia["reancla"]);
            $dias[] = $dia;
        }

        $validas = array_filter($dias, function ($d) { return $d["anomalia"] === null; });

        return [
            "dias" => $dias,
            "km_total" => round($total, 1),
            "dias_uso" => count($dias),
            "anomalias" => $anomalias,
            "lectura_inicial" => $previa ?: ($lecturas ? $lecturas[0]["lectura"] : null),
            "lectura_final" => $validas ? end($validas)["lectura"] : null,
            "max_dia" => $max
        ];
    }

    /** ¿Un recorrido diario es posible? (no negativo y bajo el umbral del tipo) */
    private static function coherente($km, $umbral)
    {
        return $km >= 0 && $km <= $umbral;
    }

    /** Valida y normaliza un rango de fechas; máximo $maxDias días */
    public static function rango($desde, $hasta, $maxDias = 366)
    {
        $d = \DateTime::createFromFormat("Y-m-d", (string) $desde);
        $h = \DateTime::createFromFormat("Y-m-d", (string) $hasta);
        if (!$d || !$h || $d->format("Y-m-d") !== $desde || $h->format("Y-m-d") !== $hasta) {
            return [null, null, "Fechas inválidas (use AAAA-MM-DD)"];
        }
        if ($d > $h) {
            return [null, null, "La fecha inicial es posterior a la final"];
        }
        if ($d->diff($h)->days > $maxDias) {
            return [null, null, "El rango máximo es de " . $maxDias . " días"];
        }
        return [$desde, $hasta, null];
    }
}
