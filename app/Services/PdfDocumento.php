<?php

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Plantilla común de los PDF del sistema de gestión (permiso de trabajo, preoperacional).
 *
 * - Encabezado con logo, empresa (razón social, NIT, dirección), título y número del documento.
 * - Pie en todas las páginas: fecha de generación, usuario y "Página X de Y".
 * - Marca de agua "ANULADO" cuando corresponde.
 * - Sin recursos remotos: el logo va embebido (data URI) y dompdf no hace peticiones de red.
 * - Todo dato de la base se escapa con e() antes de entrar al HTML.
 */
class PdfDocumento
{
    const CIAN = "#0b8fa3";
    const MORADO = "#72227f";
    const LOGO = __DIR__ . "/../Resources/pdf/logo.jpg";

    /** Escapa texto para HTML */
    public static function e($v)
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
    }

    /** Datos de la empresa para el encabezado */
    public static function empresa($idEmpresa)
    {
        return DB::table("han_sg_empresa")->where("id_empresa", "=", (int) $idEmpresa)
            ->first(["razon_social", "nit", "dv", "direccion"]);
    }

    /** dd/mm/aaaa (o "—" si la fecha está vacía o es 0000-00-00) */
    public static function fecha($f)
    {
        if (empty($f) || strpos((string) $f, "0000-00-00") === 0) {
            return "—";
        }
        $t = strtotime($f);
        return $t ? date("d/m/Y", $t) : self::e($f);
    }

    /** hh:mm a. m./p. m. (o "" si es 00:00:00 o vacía) */
    public static function hora($h)
    {
        if (empty($h) || $h === "00:00:00") {
            return "";
        }
        $t = strtotime("2000-01-01 " . $h);
        return $t ? str_replace(["am", "pm"], ["a. m.", "p. m."], date("g:i a", $t)) : self::e($h);
    }

    /**
     * Arma el documento completo.
     * @param array $doc titulo, numero, estado (Abierto|Cerrado|Anulado), empresa (obj|null), usuario (string)
     * @param string $cuerpo HTML del contenido (ya escapado)
     */
    public static function html(array $doc, $cuerpo)
    {
        $e = [self::class, "e"];
        $emp = $doc["empresa"] ?? null;
        $empresaTxt = $emp
            ? '<b>' . $e($emp->razon_social) . '</b><br>NIT ' . $e($emp->nit) . ($emp->dv !== null && $emp->dv !== "" ? "-" . $e($emp->dv) : "")
              . ($emp->direccion ? " · " . $e($emp->direccion) : "")
            : "";
        $estado = $doc["estado"] ?? "";
        $claseEstado = ["Abierto" => "abierto", "Cerrado" => "cerrado", "Anulado" => "anulado"][$estado] ?? "cerrado";
        $logo = is_file(self::LOGO) ? '<img class="logo" src="data:image/jpeg;base64,' . base64_encode(file_get_contents(self::LOGO)) . '">' : "";
        $marca = $estado === "Anulado" ? '<div class="marca">ANULADO</div>' : "";

        return '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><style>' . self::css() . '</style></head><body>'
            . $marca
            . '<table class="cab"><tr>
                <td class="cab-logo">' . $logo . '</td>
                <td class="cab-tit">
                    <div class="titulo">' . $e($doc["titulo"]) . '</div>
                    <div class="empresa">' . $empresaTxt . '</div>
                </td>
                <td class="cab-num">
                    <div class="num-lbl">N.º de permiso</div>
                    <div class="num">' . $e($doc["numero"]) . '</div>
                    <span class="estado ' . $claseEstado . '">' . $e(mb_strtoupper($estado, "UTF-8")) . '</span>
                </td>
            </tr></table>
            <div class="franja"></div>'
            . $cuerpo
            . '</body></html>';
    }

    /** Renderiza y devuelve los bytes del PDF (carta, con pie numerado) */
    public static function render($html, $usuario = "")
    {
        $opt = new Options();
        $opt->set("isRemoteEnabled", false);
        $opt->set("isPhpEnabled", false);
        $opt->set("defaultFont", "DejaVu Sans");
        $dompdf = new Dompdf($opt);
        $dompdf->loadHtml($html, "UTF-8");
        $dompdf->setPaper("letter");
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont("DejaVu Sans");
        $pie = "Generado el " . date("d/m/Y") . " " . self::hora(date("H:i:s")) . ($usuario ? " por " . $usuario : "") . " · Documento del sistema de gestión SST";
        $canvas->page_text(36, $canvas->get_height() - 28, $pie, $font, 6.5, [0.42, 0.45, 0.5]);
        $canvas->page_text($canvas->get_width() - 100, $canvas->get_height() - 28, "Página {PAGE_NUM} de {PAGE_COUNT}", $font, 6.5, [0.42, 0.45, 0.5]);
        $canvas->line(36, $canvas->get_height() - 34, $canvas->get_width() - 36, $canvas->get_height() - 34, [0.9, 0.91, 0.93], 0.5);

        return $dompdf->output();
    }

    /** Respuesta HTTP con el PDF (inline para vista previa, attachment para descargar) */
    public static function responder($response, $bytes, $nombre, $inline = false)
    {
        $nombre = preg_replace('/[^A-Za-z0-9_.-]/', "_", $nombre) . ".pdf";
        $response->getBody()->write($bytes);
        return $response->withStatus(200)
            ->withHeader("Content-Type", "application/pdf")
            ->withHeader("Content-Disposition", ($inline ? "inline" : "attachment") . '; filename="' . $nombre . '"')
            ->withHeader("Content-Length", (string) strlen($bytes))
            ->withHeader("Cache-Control", "private, no-store");
    }

    // ------------------------------------------------------------------ bloques reutilizables

    public static function seccion($num, $titulo)
    {
        return '<div class="sec"><span class="sec-num">' . self::e($num) . '</span>' . self::e($titulo) . '</div>';
    }

    /** Rejilla de datos: [[etiqueta, valor_html], ...] en $cols columnas */
    public static function datos(array $pares, $cols = 3)
    {
        $html = '<table class="datos">';
        foreach (array_chunk($pares, $cols) as $fila) {
            $html .= "<tr>";
            foreach ($fila as $p) {
                $html .= '<td style="width:' . round(100 / $cols, 2) . '%"><div class="lbl">' . self::e($p[0]) . '</div><div class="val">' . $p[1] . '</div></td>';
            }
            for ($i = count($fila); $i < $cols; $i++) { $html .= "<td></td>"; }
            $html .= "</tr>";
        }
        return $html . "</table>";
    }

    public static function chip($texto, $clase)
    {
        return '<span class="chip ' . $clase . '">' . self::e($texto) . '</span>';
    }

    public static function nota($html, $clase = "")
    {
        return '<div class="nota ' . $clase . '">' . $html . '</div>';
    }

    private static function css()
    {
        $c = self::CIAN; $m = self::MORADO;
        return <<<CSS
@page { margin: 30px 36px 46px 36px; }
* { font-family: "DejaVu Sans", sans-serif; }
body { font-size: 8.2pt; color: #1f2430; line-height: 1.35; }
table { border-collapse: collapse; width: 100%; }
.marca { position: fixed; top: 300px; left: 60px; width: 100%; font-size: 90pt; font-weight: bold; color: #b4233a;
         opacity: .08; transform: rotate(-35deg); }

.cab td { vertical-align: middle; }
.cab-logo { width: 70px; }
.logo { width: 62px; }
.cab-tit { padding-left: 10px; }
.titulo { font-size: 13pt; font-weight: bold; color: #1f2430; letter-spacing: .3px; }
.empresa { font-size: 7.5pt; color: #6b7280; margin-top: 3px; }
.empresa b { color: #374151; }
.cab-num { width: 150px; text-align: right; }
.num-lbl { font-size: 6.5pt; color: #6b7280; text-transform: uppercase; letter-spacing: .5px; }
.num { font-size: 13pt; font-weight: bold; color: $m; }
.estado { display: inline-block; margin-top: 3px; padding: 2px 8px; border-radius: 8px; font-size: 6.8pt; font-weight: bold; }
.estado.abierto { background: #fef3c7; color: #92400e; }
.estado.cerrado { background: #dcfce7; color: #166534; }
.estado.anulado { background: #fee2e2; color: #b4233a; }
.franja { height: 3px; margin: 8px 0 10px; background: $c; border-right: 120px solid $m; }

.sec { margin: 12px 0 6px; padding: 4px 8px; background: #f0fbfd; border-left: 3px solid $c; font-weight: bold; font-size: 8.6pt;
       color: #0e5560; text-transform: uppercase; letter-spacing: .3px; page-break-after: avoid; }
.sec-num { color: $m; margin-right: 6px; }

.datos td { border: 1px solid #e5e7eb; padding: 4px 7px; vertical-align: top; }
.lbl { font-size: 6.4pt; color: #6b7280; text-transform: uppercase; letter-spacing: .3px; }
.val { font-size: 8.4pt; font-weight: bold; color: #1f2430; }

.tabla th { background: #f3f4f6; color: #374151; font-size: 6.8pt; text-transform: uppercase; letter-spacing: .3px; text-align: left;
            padding: 4px 6px; border-bottom: 1px solid #d1d5db; }
.tabla td { padding: 4px 6px; border-bottom: 1px solid #eef0f3; vertical-align: top; }
.tabla tr { page-break-inside: avoid; }
.tabla .n { width: 22px; color: #9ca3af; }
.c { text-align: center; }
.suave { color: #6b7280; font-size: 7pt; }

.chip { display: inline-block; padding: 1px 6px; border-radius: 6px; font-size: 6.8pt; font-weight: bold; white-space: nowrap; }
.chip.ok { background: #dcfce7; color: #166534; }
.chip.mal { background: #fee2e2; color: #b4233a; }
.chip.pend { background: #fef3c7; color: #92400e; }
.chip.na { background: #f3f4f6; color: #6b7280; }

.nota { margin: 6px 0; padding: 5px 8px; font-size: 7pt; color: #374151; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 4px; }
.nota.aviso { background: #fffbeb; border-color: #fde68a; color: #92400e; font-weight: bold; }

.trab { border: 1px solid #e5e7eb; border-radius: 4px; margin-bottom: 8px; page-break-inside: avoid; }
.trab-cab { background: #f9fafb; padding: 4px 8px; border-bottom: 1px solid #e5e7eb; }
.trab-cab b { color: $m; }
.trab-cuerpo { padding: 4px 8px 6px; }
.grupo { font-size: 6.6pt; color: #0e5560; font-weight: bold; text-transform: uppercase; margin: 4px 0 2px; }
.items td { padding: 1px 4px 1px 0; font-size: 7.2pt; width: 33.33%; vertical-align: top; }
.ico-ok { color: #16a34a; font-weight: bold; }
.ico-mal { color: #b4233a; font-weight: bold; }
.ico-na { color: #9ca3af; }

.firmas td { border: 1px solid #e5e7eb; padding: 6px 8px; vertical-align: top; width: 33.33%; }
.firma-cargo { font-size: 6.4pt; color: #6b7280; text-transform: uppercase; letter-spacing: .3px; }
.firma-nombre { font-weight: bold; font-size: 8.4pt; margin: 2px 0; }
.firma-sello { margin-top: 5px; padding: 3px 6px; border: 1px dashed #16a34a; color: #166534; font-size: 6.8pt; border-radius: 4px; }
.firma-sello.pend { border-color: #d97706; color: #92400e; }
ul.controles { margin: 0; padding-left: 10px; }
ul.controles li { margin: 0; line-height: 1.22; }
.insp td { width: 38%; }
.insp td.est { width: 12%; }
.insp td.sep { border-left: 1px solid #eef0f3; }
CSS;
    }
}
