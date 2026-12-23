<?php

namespace App\Controllers;

use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use App\Services\Kilometraje;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;

/**
 * GET /seguridad/reportes/permisos/indicadores?desde&hasta
 *
 * Indicadores de permisos de trabajo de la empresa de la sesión en un rango:
 * volumen, zonas, peligros, cumplimiento de firmas, aptitud (salud) e inspección de
 * elementos, más el listado de permisos. Una consulta agregada por bloque (sin N+1).
 *
 * Estados del permiso: 1 abierto, 2 cerrado, 0 anulado. Los anulados solo se cuentan;
 * el resto de indicadores se calcula sobre permisos no anulados.
 */
class SGIndicadoresPermisosController
{
    const MAX_DIAS = 366;
    const MAX_LISTA = 1500;
    const CARGOS = ["aprobo" => "Aprobó", "revisostt" => "Revisión SST", "coordaltura" => "Coordinador de alturas"];
    const VACIA = "(%s IS NULL OR %s = '')";

    protected $customResponse;

    public function __construct()
    {
        $this->customResponse = new CustomResponse();
    }

    public function indicadores(Request $request, Response $response)
    {
        $usuario = AuthUser::fromRequest($request);
        if (!$usuario) {
            return $this->customResponse->is401Response($response, "Sesión no válida");
        }

        list($desde, $hasta, $error) = Kilometraje::rango(
            (string) CustomRequestHandler::getParam($request, "desde"),
            (string) CustomRequestHandler::getParam($request, "hasta"),
            self::MAX_DIAS
        );
        if ($error) {
            return $this->customResponse->is400Response($response, $error);
        }

        $emp = (int) $usuario->id_empresa;
        $b = [$emp, $desde, $hasta];
        // Permisos válidos del rango (alias p)
        $P = "p.id_empresa = ? AND p.fecha_inicio BETWEEN ? AND ? AND p.estado <> 0";

        // ---------------------------------------------------------------- totales
        $estados = DB::select("SELECT p.estado, COUNT(*) n FROM han_sg_permiso_trabajo p
                    WHERE p.id_empresa = ? AND p.fecha_inicio BETWEEN ? AND ? GROUP BY p.estado", $b);
        $porEstado = [];
        foreach ($estados as $e) { $porEstado[(int) $e->estado] = (int) $e->n; }
        $validos = array_sum($porEstado) - ($porEstado[0] ?? 0);

        $trab = DB::selectOne("SELECT COUNT(*) participaciones, COUNT(DISTINCT pe.id_user) personas,
                    SUM(" . $this->vacia("pe.firma") . ") sin_firma
                    FROM han_sg_permisos_empleados pe JOIN han_sg_permiso_trabajo p ON p.id_permiso = pe.id_permiso_trabajo
                    WHERE $P", $b);

        $creadores = DB::selectOne("SELECT COUNT(DISTINCT p.id_usuario) n FROM han_sg_permiso_trabajo p WHERE $P", $b);

        // Periodo anterior de igual duración (para comparar)
        $dias = (int) (new \DateTime($desde))->diff(new \DateTime($hasta))->days + 1;
        $antHasta = date("Y-m-d", strtotime($desde . " -1 day"));
        $antDesde = date("Y-m-d", strtotime($desde . " -" . $dias . " days"));
        $anterior = (int) DB::selectOne("SELECT COUNT(*) n FROM han_sg_permiso_trabajo p WHERE $P", [$emp, $antDesde, $antHasta])->n;

        // ---------------------------------------------------------------- por día y por zona
        $porDia = array_map(function ($r) {
            return ["fecha" => $r->fecha, "permisos" => (int) $r->permisos, "trabajadores" => (int) $r->trabajadores];
        }, DB::select("SELECT p.fecha_inicio fecha, COUNT(DISTINCT p.id_permiso) permisos, COUNT(pe.id_permisos_empleado) trabajadores
                    FROM han_sg_permiso_trabajo p
                    LEFT JOIN han_sg_permisos_empleados pe ON pe.id_permiso_trabajo = p.id_permiso
                    WHERE $P GROUP BY p.fecha_inicio ORDER BY p.fecha_inicio", $b));

        $lugares = array_map(function ($r) {
            return ["lugar" => $r->lugar ?: "Sin lugar", "permisos" => (int) $r->n];
        }, DB::select("SELECT p.lugar_de_trabajo lugar, COUNT(*) n FROM han_sg_permiso_trabajo p
                    WHERE $P GROUP BY p.lugar_de_trabajo ORDER BY n DESC", $b));

        // ---------------------------------------------------------------- peligros
        $peligros = array_map(function ($r) {
            return ["nombre" => $r->nombre, "clasificacion" => $r->clasificacion, "permisos" => (int) $r->n];
        }, DB::select("SELECT pel.nombre, c.nombre clasificacion, COUNT(DISTINCT pp.permiso_id) n
                    FROM han_sg_permisos_peligros pp
                    JOIN han_sg_permiso_trabajo p ON p.id_permiso = pp.permiso_id
                    JOIN han_sg_peligros pel ON pel.id_peligro = pp.peligro_id
                    LEFT JOIN han_sg_clasificacion c ON c.id_clasificacion = pel.id_clasificacion
                    WHERE $P GROUP BY pel.id_peligro, pel.nombre, c.nombre ORDER BY n DESC", $b));

        $pelPorPermiso = DB::selectOne("SELECT COUNT(*) permisos, AVG(n) promedio FROM (
                    SELECT pp.permiso_id, COUNT(*) n FROM han_sg_permisos_peligros pp
                    JOIN han_sg_permiso_trabajo p ON p.id_permiso = pp.permiso_id WHERE $P GROUP BY pp.permiso_id) x", $b);
        $catalogo = (int) DB::selectOne("SELECT COUNT(*) n FROM han_sg_peligros WHERE id_empresa = ?", [$emp])->n;

        // ---------------------------------------------------------------- firmas de jefes
        $jefes = array_map(function ($r) {
            return [
                "cargo" => $r->cargo,
                "nombre" => self::CARGOS[$r->cargo] ?? $r->cargo,
                "firmadas" => (int) $r->firmadas,
                "pendientes" => (int) $r->pendientes
            ];
        }, DB::select("SELECT f.cargo,
                    SUM(NOT " . $this->vacia("d.url_firma") . ") firmadas,
                    SUM(" . $this->vacia("d.url_firma") . ") pendientes
                    FROM han_sg_detalle_firma d
                    JOIN han_sg_firmas f ON f.id = d.id_firma
                    JOIN han_sg_permiso_trabajo p ON p.id_permiso = d.id_permiso
                    WHERE $P GROUP BY f.cargo", $b));

        // ---------------------------------------------------------------- aptitud (condición actual)
        $aptitud = DB::selectOne("SELECT COUNT(*) evaluaciones,
                    SUM(pa.estado = 'PENDING') pendientes, SUM(pa.estado = 'CREATE') sin_responder
                    FROM han_sg_permiso_aptitud pa JOIN han_sg_permiso_trabajo p ON p.id_permiso = pa.id_permiso
                    WHERE $P", $b);
        // Respuestas "Si" agrupadas por permiso y por evaluación: un solo recorrido, sin subconsultas correlacionadas
        $siPorPermiso = [];
        $evaluacionesConSi = [];
        foreach (DB::select("SELECT pa.id_permiso, pa.id_permiso_aptitud, COUNT(*) n
                    FROM han_sg_permiso_aptitud pa
                    JOIN han_sg_permiso_trabajo p ON p.id_permiso = pa.id_permiso
                    JOIN han_sg_empleado_aptitud ea ON ea.id_permiso_aptitud = pa.id_permiso_aptitud
                    WHERE p.id_empresa = ? AND p.fecha_inicio BETWEEN ? AND ? AND ea.respuesta = 'Si'
                    GROUP BY pa.id_permiso, pa.id_permiso_aptitud", $b) as $r) {
            $siPorPermiso[(int) $r->id_permiso] = ($siPorPermiso[(int) $r->id_permiso] ?? 0) + (int) $r->n;
            $evaluacionesConSi[(int) $r->id_permiso_aptitud] = true;
        }
        $respuestas = array_map(function ($r) {
            return ["pregunta" => $r->pregunta, "si" => (int) $r->si];
        }, DB::select("SELECT g.nombre pregunta, COUNT(*) si
                    FROM han_sg_empleado_aptitud ea
                    JOIN han_sg_permiso_aptitud pa ON pa.id_permiso_aptitud = ea.id_permiso_aptitud
                    JOIN han_sg_permiso_trabajo p ON p.id_permiso = pa.id_permiso
                    JOIN han_sg_generalidades g ON g.id_generalidades = ea.id_generalidades
                    WHERE $P AND ea.respuesta = 'Si' GROUP BY g.nombre ORDER BY si DESC", $b));

        // ---------------------------------------------------------------- inspección EPP / EPCC / herramientas
        $inspeccion = DB::select("SELECT g.tipo, g.nombre, SUM(eg.inspeccion = 'Malo') malos, COUNT(*) revisados
                    FROM han_sg_empleados_generalidades eg
                    JOIN han_sg_permiso_trabajo p ON p.id_permiso = eg.permiso_id
                    JOIN han_sg_generalidades g ON g.id_generalidades = eg.generalidades_id
                    WHERE $P AND eg.active = 'Y' AND g.tipo IN ('EPP','EPCC','Herramientas')
                    GROUP BY g.tipo, g.nombre", $b);
        $revisados = 0; $malos = [];
        foreach ($inspeccion as $i) {
            $revisados += (int) $i->revisados;
            if ((int) $i->malos > 0) {
                $malos[] = ["tipo" => $i->tipo, "nombre" => $i->nombre, "malos" => (int) $i->malos];
            }
        }
        usort($malos, function ($a, $b) { return $b["malos"] - $a["malos"]; });

        // ---------------------------------------------------------------- personas
        $topCreadores = array_map(function ($r) {
            return ["user" => $r->user, "permisos" => (int) $r->n];
        }, DB::select("SELECT u.user, COUNT(*) n FROM han_sg_permiso_trabajo p JOIN users u ON u.id = p.id_usuario
                    WHERE $P GROUP BY u.id, u.user ORDER BY n DESC LIMIT 10", $b));
        $topTrabajadores = array_map(function ($r) {
            return ["user" => $r->user, "permisos" => (int) $r->n, "sin_firma" => (int) $r->sin_firma];
        }, DB::select("SELECT u.user, COUNT(*) n, SUM(" . $this->vacia("pe.firma") . ") sin_firma
                    FROM han_sg_permisos_empleados pe
                    JOIN han_sg_permiso_trabajo p ON p.id_permiso = pe.id_permiso_trabajo
                    JOIN users u ON u.id = pe.id_user
                    WHERE $P GROUP BY u.id, u.user ORDER BY n DESC LIMIT 10", $b));

        // Permisos con todas las firmas (trabajadores y jefes)
        $completos = (int) DB::selectOne("SELECT COUNT(*) n FROM han_sg_permiso_trabajo p WHERE $P
                    AND NOT EXISTS (SELECT 1 FROM han_sg_permisos_empleados pe WHERE pe.id_permiso_trabajo = p.id_permiso AND " . $this->vacia("pe.firma") . ")
                    AND NOT EXISTS (SELECT 1 FROM han_sg_detalle_firma d WHERE d.id_permiso = p.id_permiso AND " . $this->vacia("d.url_firma") . ")", $b)->n;

        // ---------------------------------------------------------------- listado de permisos
        $lista = DB::select("SELECT p.id_permiso, p.prefijo, p.indicativo, p.fecha_inicio, p.hora_inicio, p.fecha_cierre,
                    p.lugar_de_trabajo, p.estado, u.user creador,
                    (SELECT COUNT(*) FROM han_sg_permisos_empleados pe WHERE pe.id_permiso_trabajo = p.id_permiso) trabajadores,
                    (SELECT SUM(NOT " . $this->vacia("pe.firma") . ") FROM han_sg_permisos_empleados pe WHERE pe.id_permiso_trabajo = p.id_permiso) trabajadores_firmados,
                    (SELECT COUNT(*) FROM han_sg_detalle_firma d WHERE d.id_permiso = p.id_permiso) jefes,
                    (SELECT SUM(NOT " . $this->vacia("d.url_firma") . ") FROM han_sg_detalle_firma d WHERE d.id_permiso = p.id_permiso) jefes_firmados,
                    (SELECT COUNT(*) FROM han_sg_permisos_peligros pp WHERE pp.permiso_id = p.id_permiso) peligros,
                    (SELECT COUNT(*) FROM han_sg_empleados_generalidades eg WHERE eg.permiso_id = p.id_permiso AND eg.inspeccion = 'Malo') hallazgos
                    FROM han_sg_permiso_trabajo p
                    LEFT JOIN users u ON u.id = p.id_usuario
                    WHERE p.id_empresa = ? AND p.fecha_inicio BETWEEN ? AND ?
                    ORDER BY p.fecha_inicio DESC, p.id_permiso DESC
                    LIMIT " . self::MAX_LISTA, $b);

        // Integrantes de cada permiso del rango (una sola consulta)
        $integrantes = [];
        foreach (DB::select("SELECT pe.id_permiso_trabajo id, u.user, NOT " . $this->vacia("pe.firma") . " firmado
                    FROM han_sg_permisos_empleados pe
                    JOIN han_sg_permiso_trabajo p ON p.id_permiso = pe.id_permiso_trabajo
                    LEFT JOIN users u ON u.id = pe.id_user
                    WHERE p.id_empresa = ? AND p.fecha_inicio BETWEEN ? AND ?
                    ORDER BY u.user", $b) as $r) {
            $integrantes[(int) $r->id][] = ["user" => $r->user, "firmado" => (bool) $r->firmado];
        }

        $permisos = array_map(function ($r) use ($siPorPermiso, $integrantes) {
            $t = (int) $r->trabajadores; $tf = (int) $r->trabajadores_firmados;
            $j = (int) $r->jefes; $jf = (int) $r->jefes_firmados;
            $completo = (int) $r->estado !== 0 && $tf >= $t && $jf >= $j;
            return [
                "id_permiso" => (int) $r->id_permiso,
                "numero" => trim($r->prefijo . " " . $r->indicativo),
                "fecha" => $r->fecha_inicio,
                "hora" => $r->hora_inicio,
                "fecha_cierre" => $r->fecha_cierre,
                "lugar" => $r->lugar_de_trabajo,
                "estado" => (int) $r->estado,
                "creador" => $r->creador,
                "trabajadores" => $t, "trabajadores_firmados" => $tf,
                "jefes" => $j, "jefes_firmados" => $jf,
                "peligros" => (int) $r->peligros,
                "hallazgos" => (int) $r->hallazgos,
                "aptitud_si" => $siPorPermiso[(int) $r->id_permiso] ?? 0,
                "completo" => $completo,
                "integrantes" => $integrantes[(int) $r->id_permiso] ?? []
            ];
        }, $lista);

        return $this->customResponse->is200Response($response, [
            "desde" => $desde,
            "hasta" => $hasta,
            "dias" => $dias,
            "totales" => [
                "permisos" => $validos,
                "abiertos" => $porEstado[1] ?? 0,
                "cerrados" => $porEstado[2] ?? 0,
                "anulados" => $porEstado[0] ?? 0,
                "trabajadores" => (int) $trab->personas,
                "participaciones" => (int) $trab->participaciones,
                "promedio_trabajadores" => $validos ? round($trab->participaciones / $validos, 1) : 0,
                "creadores" => (int) $creadores->n,
                "anterior" => $anterior,
                "completos" => $completos
            ],
            "por_dia" => $porDia,
            "lugares" => $lugares,
            "peligros" => [
                "catalogo" => $catalogo,
                "promedio_por_permiso" => $pelPorPermiso->promedio !== null ? round((float) $pelPorPermiso->promedio, 1) : 0,
                "lista" => $peligros
            ],
            "firmas" => [
                "trabajadores" => [
                    "firmadas" => (int) $trab->participaciones - (int) $trab->sin_firma,
                    "pendientes" => (int) $trab->sin_firma
                ],
                "jefes" => $jefes
            ],
            "aptitud" => [
                "evaluaciones" => (int) $aptitud->evaluaciones,
                "con_si" => count($evaluacionesConSi),
                "pendientes" => (int) $aptitud->pendientes,
                "sin_responder" => (int) $aptitud->sin_responder,
                "respuestas" => $respuestas
            ],
            "inspeccion" => ["revisados" => $revisados, "malos" => $malos],
            "personas" => ["creadores" => $topCreadores, "trabajadores" => $topTrabajadores],
            "permisos" => $permisos,
            "permisos_truncado" => count($permisos) >= self::MAX_LISTA
        ]);
    }

    /** Expresión SQL "columna vacía" (NULL o cadena vacía) */
    private function vacia($col)
    {
        return sprintf(self::VACIA, $col, $col);
    }
}
