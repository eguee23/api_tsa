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
 * GET /pdf/permiso/{id}[?inline=1]
 * PDF del permiso de trabajo en alturas: datos generales, trabajadores, listas de chequeo
 * (EPP, EPCC, herramientas y condición de salud), AST y grupo de aprobación.
 * Solo permisos de la empresa del usuario de la sesión.
 */
class generarPdfController
{
    const CARGOS = ["aprobo" => "Aprobó", "revisostt" => "Revisión SST", "coordaltura" => "Coordinador de alturas"];
    const CHEQUEO = ["EPP" => "Elementos de protección personal (EPP)", "EPCC" => "Equipos contra caídas (EPCC)", "Herramientas" => "Herramientas"];

    protected $customResponse;

    public function __construct()
    {
        $this->customResponse = new CustomResponse();
    }

    public function permisoAlturas(Request $request, Response $response, $args)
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
                "titulo" => "Permiso de trabajo en alturas",
                "numero" => trim($permiso->prefijo . " " . $permiso->indicativo),
                "estado" => [1 => "Abierto", 2 => "Cerrado", 0 => "Anulado"][(int) $permiso->estado] ?? "",
                "empresa" => Pdf::empresa($permiso->id_empresa)
            ], $this->cuerpo($permiso));

            $bytes = Pdf::render($html, $usuario->user);
        } catch (\Throwable $e) {
            error_log("PDF permiso " . $permiso->id_permiso . ": " . $e->getMessage());
            return $this->customResponse->is400Response($response, "No se pudo generar el PDF");
        }

        $inline = CustomRequestHandler::getParam($request, "inline") == "1";
        return Pdf::responder($response, $bytes, "Permiso_" . $permiso->prefijo . "_" . $permiso->indicativo, $inline);
    }

    // ------------------------------------------------------------------ contenido

    private function cuerpo($p)
    {
        $e = [Pdf::class, "e"];
        $id = (int) $p->id_permiso;
        $empleados = $this->empleados($id);
        $cierre = Pdf::fecha($p->fecha_cierre);
        if ($cierre !== "—" && Pdf::hora($p->hora_cierre)) { $cierre .= " · " . Pdf::hora($p->hora_cierre); }

        $html = Pdf::datos([
            ["Fecha de inicio", Pdf::fecha($p->fecha_inicio) . " · " . Pdf::hora($p->hora_inicio)],
            ["Tipo de trabajo", $e($p->tipo ?: "—")],
            ["Lugar de trabajo", $e($p->lugar_de_trabajo ?: "—")],
            ["Responsable", $e($p->creador ?: "—")],
            ["Personas que ejecutan la labor", count($empleados)],
            ["Cierre", $cierre]
        ], 3);

        $html .= Pdf::nota("Si las condiciones iniciales bajo las cuales se autoriza este permiso de trabajo cambian, se debe suspender el trabajo y realizar las acciones correctivas pertinentes para poder continuar con la labor.");
        $html .= Pdf::nota("IMPORTANTE: hacer mantenimiento de los elementos de protección y equipos contra caídas en alturas cada 8 días.", "aviso");

        // I. Trabajadores
        $html .= Pdf::seccion("I.", "Permiso concedido a");
        $html .= '<table class="tabla"><tr><th class="n">#</th><th>Nombre</th><th>Identificación</th><th>Cargo</th><th>Firma</th></tr>';
        foreach ($empleados as $i => $t) {
            $html .= '<tr><td class="n">T' . ($i + 1) . '</td><td><b>' . $e($t->user) . '</b></td><td>' . $e($t->documento ?: "—")
                . '</td><td>' . $e($t->cargo ?: "—") . '</td><td>' . $this->estadoFirma($t->firma) . '</td></tr>';
        }
        if (!$empleados) { $html .= '<tr><td colspan="5" class="suave">Sin trabajadores registrados</td></tr>'; }
        $html .= "</table>";

        // II. Listas de chequeo por trabajador
        $html .= Pdf::seccion("II.", "Listas de chequeo");
        $chequeo = $this->chequeo($id);
        $salud = $this->salud($id);
        foreach ($empleados as $i => $t) {
            $html .= '<div class="trab"><div class="trab-cab"><b>T' . ($i + 1) . '</b> &nbsp;' . $e($t->user) . '</div><div class="trab-cuerpo">';
            foreach (self::CHEQUEO as $tipo => $titulo) {
                $items = $chequeo[$t->id_user][$tipo] ?? [];
                $html .= '<div class="grupo">' . $e($titulo) . '</div>';
                $html .= $items ? $this->items($items) : '<div class="suave">Sin registros</div>';
            }
            $html .= '<div class="grupo">Reporte de condiciones de salud</div>';
            $html .= isset($salud[$t->id_user]) ? $this->items($salud[$t->id_user], true) : '<div class="suave">Sin registros</div>';
            $html .= '</div></div>';
        }

        // III. AST
        $html .= Pdf::seccion("III.", "Análisis seguro de trabajo (AST)");
        $peligros = $this->peligros($id);
        $html .= '<table class="tabla"><tr><th style="width:24%">Peligro</th><th style="width:33%">Consecuencias</th><th>Controles</th></tr>';
        foreach ($peligros as $pel) {
            $controles = array_filter(explode("||", (string) $pel->controles));
            $html .= '<tr><td><b>' . $e($pel->nombre) . '</b>' . ($pel->clasificacion ? '<div class="suave">' . $e($pel->clasificacion) . '</div>' : "")
                . '</td><td>' . $e($pel->consecuencias) . '</td><td>'
                . ($controles ? '<ul class="controles"><li>' . implode("</li><li>", array_map($e, $controles)) . '</li></ul>' : '<span class="suave">—</span>')
                . '</td></tr>';
        }
        if (!$peligros) { $html .= '<tr><td colspan="3" class="suave">Sin peligros registrados</td></tr>'; }
        $html .= "</table>";

        // IV. Aprobación
        $html .= Pdf::seccion("IV.", "Grupo de análisis y aprobación");
        $html .= Pdf::nota("Acepto este análisis y considero que la tarea/actividad/operación se puede ejecutar cumpliendo con los controles existentes y recomendaciones descritos en este PTSA (permiso de trabajo seguro en alturas).");
        $firmas = $this->firmas($id);
        if ($firmas) {
            $html .= '<table class="firmas">';
            foreach (array_chunk($firmas, 3) as $fila) {
                $html .= "<tr>";
                foreach ($fila as $f) {
                    $html .= '<td><div class="firma-cargo">' . $e(self::CARGOS[$f->cargo_firma] ?? $f->cargo_firma) . '</div>'
                        . '<div class="firma-nombre">' . $e($f->user) . '</div>'
                        . '<div class="suave">' . $e($f->documento ? "C.C. " . $f->documento : "") . ($f->cargo ? " · " . $e($f->cargo) : "") . '</div>'
                        . $this->selloFirma($f->url_firma, $f->fecha_firma) . '</td>';
                }
                for ($i = count($fila); $i < 3; $i++) { $html .= "<td style=\"border:0\"></td>"; }
                $html .= "</tr>";
            }
            $html .= "</table>";
        } else {
            $html .= '<div class="suave">Este permiso no tiene firmas de aprobación asignadas.</div>';
        }
        $html .= Pdf::nota("<b>AST periférico:</b> revisión de las condiciones en el sitio de trabajo para identificar aquellos peligros originados por el medio ambiente, actividades simultáneas u otras del entorno NO identificadas en el AST de la tarea. Igualmente se deben establecer las medidas de control requeridas.");

        return $html;
    }

    /** Lista de ítems en 3 columnas con su estado */
    private function items(array $items, $salud = false)
    {
        $e = [Pdf::class, "e"];
        $html = '<table class="items">';
        foreach (array_chunk($items, 3) as $fila) {
            $html .= "<tr>";
            foreach ($fila as $it) {
                $v = (string) $it["valor"];
                if ($salud) {
                    $ico = $v === "No" ? '<span class="ico-ok">✓</span>' : ($v === "Si" ? '<span class="ico-mal">✗</span>' : '<span class="ico-na">–</span>');
                    $txt = $v === "Si" ? ' <b class="ico-mal">Sí</b>' : ($v === "No" ? ' <span class="suave">No</span>' : ' <span class="suave">Sin respuesta</span>');
                } else {
                    $ico = $v === "Bueno" ? '<span class="ico-ok">✓</span>' : ($v === "Malo" ? '<span class="ico-mal">✗</span>' : '<span class="ico-na">–</span>');
                    $txt = $v === "Malo" ? ' <b class="ico-mal">Malo</b>' : "";
                }
                $html .= '<td>' . $ico . ' ' . $e($it["nombre"]) . $txt . '</td>';
            }
            for ($i = count($fila); $i < 3; $i++) { $html .= "<td></td>"; }
            $html .= "</tr>";
        }
        return $html . "</table>";
    }

    private function estadoFirma($ruta)
    {
        if (empty($ruta)) {
            return Pdf::chip("Pendiente", "pend");
        }
        $f = $this->fechaDeFirma($ruta);
        return Pdf::chip("Firmado", "ok") . ($f ? ' <span class="suave">' . $f . '</span>' : "");
    }

    private function selloFirma($ruta, $fecha)
    {
        if (empty($ruta)) {
            return '<div class="firma-sello pend">Pendiente de firma</div>';
        }
        $f = $this->fechaDeFirma($ruta) ?: Pdf::fecha($fecha);
        return '<div class="firma-sello">✓ Firmado electrónicamente<br>' . $f . '</div>';
    }

    /** La ruta del archivo de firma empieza con la fecha y hora: ".../2026-11-27 13:26:53_8390_firma.dat" */
    private function fechaDeFirma($ruta)
    {
        if (preg_match('/(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})_/', basename((string) $ruta), $m)) {
            return Pdf::fecha($m[1]) . " " . Pdf::hora($m[2]);
        }
        return "";
    }

    // ------------------------------------------------------------------ consultas

    private function empleados($id)
    {
        return DB::table("han_sg_permisos_empleados as pe")
            ->join("users as u", "u.id", "=", "pe.id_user")
            ->leftJoin("datos_personales as dp", "dp.id_user", "=", "u.id")
            ->where("pe.id_permiso_trabajo", "=", $id)
            ->orderBy("pe.id_permisos_empleado")
            ->get(["pe.id_user", "u.user", "dp.documento", "dp.cargo", "pe.firma"])->all();
    }

    /** [id_user][tipo] => [[nombre, valor]] (solo ítems que aplican: active = 'Y') */
    private function chequeo($id)
    {
        $out = [];
        $rows = DB::table("han_sg_empleados_generalidades as eg")
            ->join("han_sg_generalidades as g", "g.id_generalidades", "=", "eg.generalidades_id")
            ->where("eg.permiso_id", "=", $id)
            ->where("eg.active", "=", "Y")
            ->whereIn("g.tipo", array_keys(self::CHEQUEO))
            ->orderBy("g.nombre")
            ->get(["eg.empleado_id", "g.tipo", "g.nombre", "eg.inspeccion"]);
        foreach ($rows as $r) {
            $out[$r->empleado_id][$r->tipo][] = ["nombre" => $r->nombre, "valor" => $r->inspeccion];
        }
        return $out;
    }

    /** [id_user] => [[nombre, valor]] */
    private function salud($id)
    {
        $out = [];
        $rows = DB::table("han_sg_permiso_aptitud as pa")
            ->join("han_sg_empleado_aptitud as ea", "ea.id_permiso_aptitud", "=", "pa.id_permiso_aptitud")
            ->join("han_sg_generalidades as g", "g.id_generalidades", "=", "ea.id_generalidades")
            ->where("pa.id_permiso", "=", $id)
            ->where("g.tipo", "=", "Condición Actual")
            ->orderBy("g.id_generalidades")
            ->get(["pa.id_user", "g.nombre", "ea.respuesta"]);
        foreach ($rows as $r) {
            $out[$r->id_user][] = ["nombre" => $r->nombre, "valor" => $r->respuesta];
        }
        return $out;
    }

    private function peligros($id)
    {
        DB::statement("SET SESSION group_concat_max_len = 16384");
        return DB::select("SELECT pel.nombre, pel.consecuencias, c.nombre clasificacion,
                    GROUP_CONCAT(ctl.nombre ORDER BY ctl.id_control SEPARATOR '||') controles
                FROM han_sg_permisos_peligros pp
                JOIN han_sg_peligros pel ON pel.id_peligro = pp.peligro_id
                LEFT JOIN han_sg_clasificacion c ON c.id_clasificacion = pel.id_clasificacion
                LEFT JOIN han_sg_controles ctl ON ctl.id_peligro = pel.id_peligro
                WHERE pp.permiso_id = ?
                GROUP BY pp.permiso_peligro_id, pel.nombre, pel.consecuencias, c.nombre
                ORDER BY c.nombre, pel.nombre", [$id]);
    }

    private function firmas($id)
    {
        return DB::table("han_sg_detalle_firma as d")
            ->join("han_sg_firmas as f", "f.id", "=", "d.id_firma")
            ->join("users as u", "u.id", "=", "f.id_user")
            ->leftJoin("datos_personales as dp", "dp.id_user", "=", "u.id")
            ->where("d.id_permiso", "=", $id)
            ->orderByRaw("FIELD(f.cargo, 'aprobo', 'revisostt', 'coordaltura')")
            ->get(["f.cargo as cargo_firma", "u.user", "dp.documento", "dp.cargo", "d.url_firma", "d.fecha_firma"])->all();
    }
}
