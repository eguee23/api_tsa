<?php

namespace App\Controllers;

use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use App\Services\PdfDocumento as Pdf;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;

/**
 * GET /pdf/preoperacional/{id}[?inline=1]
 * PDF de la inspección preoperacional de los vehículos usados en un permiso de trabajo.
 * Solo permisos de la empresa del usuario de la sesión.
 */
class PdfPreoperacionalController
{
    protected $customResponse;

    public function __construct()
    {
        $this->customResponse = new CustomResponse();
    }

    public function preoperacional(Request $request, Response $response, $args)
    {
        $usuario = AuthUser::fromRequest($request);
        if (!$usuario) {
            return $this->customResponse->is401Response($response, "Sesión no válida");
        }

        $permiso = DB::table("han_sg_permiso_trabajo as p")
            ->leftJoin("han_sg_tipos_trabajo as t", "t.id_tipo", "=", "p.id_permiso_trabajo")
            ->leftJoin("users as u", "u.id", "=", "p.id_usuario")
            ->where("p.id_permiso", "=", CustomRequestHandler::routeId($args))
            ->where("p.id_empresa", "=", $usuario->id_empresa)
            ->first(["p.*", "t.nombre as tipo", "u.user as creador"]);

        if (!$permiso) {
            return $this->customResponse->is404Response($response, "Permiso no encontrado");
        }

        try {
            $html = Pdf::html([
                "titulo" => "Inspección preoperacional de vehículo",
                "numero" => trim($permiso->prefijo . " " . $permiso->indicativo),
                "estado" => [1 => "Abierto", 2 => "Cerrado", 0 => "Anulado"][(int) $permiso->estado] ?? "",
                "empresa" => Pdf::empresa($permiso->id_empresa)
            ], $this->cuerpo($permiso));

            $bytes = Pdf::render($html, $usuario->user);
        } catch (\Throwable $e) {
            error_log("PDF preoperacional " . $permiso->id_permiso . ": " . $e->getMessage());
            return $this->customResponse->is400Response($response, "No se pudo generar el PDF");
        }

        $inline = CustomRequestHandler::getParam($request, "inline") == "1";
        return Pdf::responder($response, $bytes, "Preoperacional_" . $permiso->prefijo . "_" . $permiso->indicativo, $inline);
    }

    private function cuerpo($p)
    {
        $e = [Pdf::class, "e"];

        $html = Pdf::datos([
            ["Fecha", Pdf::fecha($p->fecha_inicio) . " · " . Pdf::hora($p->hora_inicio)],
            ["Tipo de trabajo", $e($p->tipo ?: "—")],
            ["Lugar de trabajo", $e($p->lugar_de_trabajo ?: "—")]
        ], 3);

        $vehiculos = DB::table("han_sg_permisos_vehiculos as pv")
            ->join("han_sg_vehiculos as v", "v.vehiculo_id", "=", "pv.vehiculo_id")
            ->leftJoin("han_marca as m", "m.id_marca", "=", "v.id_marca")
            ->leftJoin("users as c", "c.id", "=", "pv.conductor_id")
            ->where("pv.permiso_id", "=", (int) $p->id_permiso)
            ->where("pv.estado", "=", 1)
            ->get(["pv.permiso_vehiculo_id", "pv.kilometro", "pv.observaciones", "pv.created_at", "c.user as conductor",
                   "v.vehiculo_nombre_tarjeta", "v.vehiculo_placa", "v.vehiculo_color", "v.vehiculo_cilindraje",
                   "v.vehiculo_modelo", "v.vehiculo_tipo", "m.marca_nombre"])->all();

        if (!$vehiculos) {
            return $html . Pdf::seccion("", "Vehículos") . '<div class="suave">Este permiso no tiene vehículos inspeccionados.</div>';
        }

        $inspeccion = [];
        $rows = DB::table("han_sg_vehiculos_generalidades as vg")
            ->join("han_sg_generalidades as g", "g.id_generalidades", "=", "vg.generalidades_id")
            ->whereIn("vg.permiso_vehiculo_id", array_map(function ($v) { return $v->permiso_vehiculo_id; }, $vehiculos))
            ->orderBy("g.item")->orderBy("g.nombre")
            ->get(["vg.permiso_vehiculo_id", "g.item", "g.nombre", "vg.inspeccion"]);
        foreach ($rows as $r) {
            $inspeccion[$r->permiso_vehiculo_id][$r->item ?: "Otros"][] = $r;
        }

        foreach ($vehiculos as $n => $v) {
            $tipo = $v->vehiculo_tipo === "MOTOCICLETA" ? "Motocicleta" : ucfirst(mb_strtolower((string) $v->vehiculo_tipo, "UTF-8"));
            $html .= Pdf::seccion(count($vehiculos) > 1 ? ($n + 1) . "." : "", "Vehículo · " . $v->vehiculo_placa);
            $html .= Pdf::datos([
                ["Placa", '<span style="color:' . Pdf::MORADO . '">' . $e($v->vehiculo_placa) . '</span>'],
                ["Tipo", $e($tipo ?: "—")],
                ["Marca", $e($v->marca_nombre ?: "—")],
                ["Modelo", $e($v->vehiculo_modelo ?: "—")],
                ["Color", $e($v->vehiculo_color ?: "—")],
                ["Cilindraje", $e($v->vehiculo_cilindraje ?: "—")],
                ["Tarjeta de propiedad a nombre de", $e($v->vehiculo_nombre_tarjeta ?: "—")],
                ["Conductor", $e($v->conductor ?: "—")],
                ["Kilometraje registrado", $v->kilometro !== null && $v->kilometro !== "" ? number_format((float) $v->kilometro, 0, ",", ".") . " km" : "—"]
            ], 3);

            $grupos = $inspeccion[$v->permiso_vehiculo_id] ?? [];
            $total = 0; $malos = [];
            foreach ($grupos as $items) {
                foreach ($items as $it) {
                    $total++;
                    if ($it->inspeccion === "Malo") { $malos[] = $it->nombre; }
                }
            }

            if ($total) {
                $resumen = $malos
                    ? '<b>' . count($malos) . ' de ' . $total . ' elementos en mal estado:</b> ' . implode(", ", array_map($e, $malos)) . '.'
                    : '<b>Los ' . $total . ' elementos inspeccionados están en buen estado.</b>';
                $html .= Pdf::nota($resumen, $malos ? "aviso" : "");

                $html .= $this->grupos($grupos);
            } else {
                $html .= '<div class="suave">Sin registros de inspección.</div>';
            }

            if (trim((string) $v->observaciones) !== "") {
                $html .= Pdf::nota("<b>Observaciones:</b> " . nl2br($e($v->observaciones)));
            }
        }

        return $html;
    }

    /** Tabla de ítems por grupo (Dentro del vehículo, Fuera del vehículo, …), dos ítems por fila; puede partirse entre páginas */
    private function grupos(array $grupos)
    {
        $e = [Pdf::class, "e"];
        $chip = function ($v) {
            return $v === "Bueno" ? Pdf::chip("Bueno", "ok")
                 : ($v === "Malo" ? Pdf::chip("Malo", "mal")
                 : ($v === "Na" ? Pdf::chip("N/A", "na") : Pdf::chip("Sin revisar", "pend")));
        };
        $html = '<table class="tabla insp">';
        foreach ($grupos as $g => $items) {
            $html .= '<tr><th colspan="4">' . $e($g) . '</th></tr>';
            foreach (array_chunk($items, 2) as $par) {
                $html .= '<tr>';
                foreach ($par as $k => $it) {
                    $html .= '<td' . ($k ? ' class="sep"' : '') . '>' . $e($it->nombre) . '</td><td class="c est">' . $chip($it->inspeccion) . '</td>';
                }
                if (count($par) < 2) { $html .= '<td class="sep"></td><td></td>'; }
                $html .= '</tr>';
            }
        }
        return $html . '</table>';
    }
}
