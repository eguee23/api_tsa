<?php

namespace App\Controllers;

use App\Models\SGEmpresa;
use App\Models\SGTelegramConfig;
use App\Models\SGTelegramLog;
use App\Models\SGTelegramUsuario;
use App\Models\Usuario;
use App\Requests\CustomRequestHandler;
use App\Response\CustomResponse;
use App\Security\AuthUser;
use App\Services\TelegramBot;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\RequestInterface as Request;
use Exception;

/**
 * Panel de notificaciones por Telegram (envío del código de firma).
 *
 * Flujo de vinculación:
 *  1. El administrador genera un enlace t.me/<bot>?start=<codigo> para el usuario.
 *  2. El usuario abre el enlace y pulsa "Iniciar" en Telegram.
 *  3. "Sincronizar" (o la siguiente solicitud de código del usuario) lee getUpdates,
 *     encuentra el /start <codigo> y guarda el chat_id.
 */
class SGTelegramController
{
    const ROLES_ADMIN = ["ADMIN_ADMIN"];
    const DIAS_ENLACE = 7;
    const MINUTOS_CODIGO = 2;

    const PLANTILLA_DEFECTO = "🔐 <b>Código de firma</b>\n\nHola {usuario}, su código para firmar el permiso de trabajo N° {permiso} es:\n\n<code>{codigo}</code>\n\nVence en {minutos} minutos. No lo comparta con nadie.";

    protected $customResponse;

    public function __construct()
    {
        $this->customResponse = new CustomResponse();
    }

    // ================================================================ endpoints

    /** GET /seguridad/telegram/config */
    public function getConfig(Request $request, Response $response)
    {
        if (!($usuario = $this->admin($request))) {
            return $this->customResponse->is400Response($response, "No autorizado");
        }

        $config = $this->configEmpresa($usuario->id_empresa);

        return $this->customResponse->is200Response($response, $this->configPublica($config));
    }

    /** POST /seguridad/telegram/config  { bot_token?, activo, plantilla } */
    public function saveConfig(Request $request, Response $response)
    {
        if (!($usuario = $this->admin($request))) {
            return $this->customResponse->is400Response($response, "No autorizado");
        }

        $config = $this->configEmpresa($usuario->id_empresa) ?: new SGTelegramConfig([
            "id_empresa" => $usuario->id_empresa,
            "activo" => 0,
            "last_update_id" => 0
        ]);

        $token = trim((string) CustomRequestHandler::getParam($request, "bot_token", ""));
        if ($token !== "") {
            $bot = new TelegramBot($token);
            $me = $bot->getMe();
            if (!$me["ok"]) {
                return $this->customResponse->is400Response($response, $me["error"]);
            }
            if ($config->bot_token !== $token) {
                // Bot nuevo: sus chats no sirven con el anterior
                $config->last_update_id = 0;
            }
            $config->bot_token = $token;
            $config->bot_username = $me["result"]["username"];
        }

        $activo = filter_var(CustomRequestHandler::getParam($request, "activo", false), FILTER_VALIDATE_BOOLEAN);
        if ($activo && empty($config->bot_token)) {
            return $this->customResponse->is400Response($response, "Ingrese el token del bot antes de activar");
        }
        $config->activo = $activo ? 1 : 0;

        $plantilla = trim((string) CustomRequestHandler::getParam($request, "plantilla", ""));
        if ($plantilla !== "" && strpos($plantilla, "{codigo}") === false) {
            return $this->customResponse->is400Response($response, "La plantilla debe incluir {codigo}");
        }
        $config->plantilla = $plantilla !== "" ? mb_substr($plantilla, 0, 3000) : null;

        $config->save();

        return $this->customResponse->is200Response($response, $this->configPublica($config));
    }

    /** POST /seguridad/telegram/probar  { bot_token? }  -> datos del bot */
    public function probar(Request $request, Response $response)
    {
        if (!($usuario = $this->admin($request))) {
            return $this->customResponse->is400Response($response, "No autorizado");
        }

        $token = trim((string) CustomRequestHandler::getParam($request, "bot_token", ""));
        if ($token === "") {
            $config = $this->configEmpresa($usuario->id_empresa);
            $token = $config ? $config->bot_token : "";
        }
        if ($token === "") {
            return $this->customResponse->is400Response($response, "No hay token configurado");
        }

        $me = (new TelegramBot($token))->getMe();
        if (!$me["ok"]) {
            return $this->customResponse->is400Response($response, $me["error"]);
        }

        return $this->customResponse->is200Response($response, [
            "username" => $me["result"]["username"],
            "nombre" => $me["result"]["first_name"],
            "enlace" => "https://t.me/" . $me["result"]["username"]
        ]);
    }

    /** GET /seguridad/telegram/usuarios */
    public function usuarios(Request $request, Response $response)
    {
        if (!($usuario = $this->admin($request))) {
            return $this->customResponse->is400Response($response, "No autorizado");
        }

        $config = $this->configEmpresa($usuario->id_empresa);
        $bot = $config ? $config->bot_username : null;

        $lista = Usuario::selectRaw("users.id, users.user, users.email, users.role, users.active,
                                     han_sg_telegram_usuarios.chat_id,
                                     han_sg_telegram_usuarios.telegram_username,
                                     han_sg_telegram_usuarios.telegram_nombre,
                                     han_sg_telegram_usuarios.codigo_vinculacion,
                                     han_sg_telegram_usuarios.codigo_expira,
                                     han_sg_telegram_usuarios.vinculado_at")
            ->leftJoin("han_sg_telegram_usuarios", "han_sg_telegram_usuarios.id_user", "=", "users.id")
            ->where("users.id_empresa", "=", $usuario->id_empresa)
            ->orderBy("users.user")
            ->get()
            ->map(function ($u) use ($bot) {
                $pendiente = !$u->chat_id && $u->codigo_vinculacion && strtotime($u->codigo_expira) > time();
                return [
                    "id" => (int) $u->id,
                    "user" => $u->user,
                    "email" => $u->email,
                    "role" => $u->role,
                    "active" => $u->active,
                    "vinculado" => !empty($u->chat_id),
                    "telegram_username" => $u->telegram_username,
                    "telegram_nombre" => $u->telegram_nombre,
                    "vinculado_at" => $u->vinculado_at,
                    "enlace_pendiente" => $pendiente,
                    "enlace" => ($pendiente && $bot) ? $this->enlace($bot, $u->codigo_vinculacion) : null,
                    "enlace_expira" => $pendiente ? $u->codigo_expira : null
                ];
            })
            ->values();

        return $this->customResponse->is200Response($response, $lista);
    }

    /** POST /seguridad/telegram/usuarios/{id}/enlace -> enlace t.me para vincular */
    public function generarEnlace(Request $request, Response $response, $args)
    {
        if (!($usuario = $this->admin($request))) {
            return $this->customResponse->is400Response($response, "No autorizado");
        }

        $config = $this->configEmpresa($usuario->id_empresa);
        if (!$config || !$config->bot_username) {
            return $this->customResponse->is400Response($response, "Configure el bot primero");
        }

        $destino = $this->usuarioDeEmpresa(CustomRequestHandler::routeId($args), $usuario->id_empresa);
        if (!$destino) {
            return $this->customResponse->is404Response($response, "Usuario no encontrado");
        }

        $vinculo = SGTelegramUsuario::firstOrNew(["id_user" => $destino->id]);
        $vinculo->codigo_vinculacion = bin2hex(random_bytes(8));
        $vinculo->codigo_expira = date("Y-m-d H:i:s", strtotime("+" . self::DIAS_ENLACE . " days"));
        $vinculo->save();

        return $this->customResponse->is200Response($response, [
            "enlace" => $this->enlace($config->bot_username, $vinculo->codigo_vinculacion),
            "expira" => $vinculo->codigo_expira
        ]);
    }

    /** POST /seguridad/telegram/usuarios/{id}/vincular { chat_id } -> vínculo manual */
    public function vincularManual(Request $request, Response $response, $args)
    {
        if (!($usuario = $this->admin($request))) {
            return $this->customResponse->is400Response($response, "No autorizado");
        }

        $config = $this->configEmpresa($usuario->id_empresa);
        if (!$config || !$config->bot_token) {
            return $this->customResponse->is400Response($response, "Configure el bot primero");
        }

        $destino = $this->usuarioDeEmpresa(CustomRequestHandler::routeId($args), $usuario->id_empresa);
        if (!$destino) {
            return $this->customResponse->is404Response($response, "Usuario no encontrado");
        }

        $chatId = trim((string) CustomRequestHandler::getParam($request, "chat_id", ""));
        if (!preg_match('/^\d{3,15}$/', $chatId)) {
            return $this->customResponse->is400Response($response, "El chat id debe ser numérico");
        }

        // Confirmar que el chat existe antes de guardar
        $envio = (new TelegramBot($config->bot_token))->sendMessage(
            $chatId,
            "✅ Esta cuenta de Telegram quedó vinculada a <b>" . $this->e($destino->user) . "</b>. Aquí recibirá sus códigos de firma."
        );
        if (!$envio["ok"]) {
            return $this->customResponse->is400Response($response, $envio["error"]);
        }

        $this->guardarVinculo($destino->id, $usuario->id_empresa, $chatId, $envio["result"]["chat"]);
        $this->log($usuario->id_empresa, $destino->id, "vinculacion", null, "enviado", "Vínculo manual");

        return $this->customResponse->is200Response($response, "vinculado");
    }

    /** DELETE /seguridad/telegram/usuarios/{id} */
    public function desvincular(Request $request, Response $response, $args)
    {
        if (!($usuario = $this->admin($request))) {
            return $this->customResponse->is400Response($response, "No autorizado");
        }

        $destino = $this->usuarioDeEmpresa(CustomRequestHandler::routeId($args), $usuario->id_empresa);
        if (!$destino) {
            return $this->customResponse->is404Response($response, "Usuario no encontrado");
        }

        SGTelegramUsuario::where("id_user", "=", $destino->id)->delete();

        return $this->customResponse->is200Response($response, "desvinculado");
    }

    /** POST /seguridad/telegram/usuarios/{id}/prueba -> mensaje de prueba con la plantilla */
    public function prueba(Request $request, Response $response, $args)
    {
        if (!($usuario = $this->admin($request))) {
            return $this->customResponse->is400Response($response, "No autorizado");
        }

        $config = $this->configEmpresa($usuario->id_empresa);
        if (!$config || !$config->bot_token) {
            return $this->customResponse->is400Response($response, "Configure el bot primero");
        }

        $destino = $this->usuarioDeEmpresa(CustomRequestHandler::routeId($args), $usuario->id_empresa);
        $vinculo = $destino ? SGTelegramUsuario::where("id_user", "=", $destino->id)->first() : null;
        if (!$vinculo || !$vinculo->chat_id) {
            return $this->customResponse->is400Response($response, "El usuario no tiene Telegram vinculado");
        }

        $texto = "🧪 <i>Mensaje de prueba — el código no es válido</i>\n\n"
            . $this->renderPlantilla($config, $destino->user, "a1b2c3", "0000");

        $envio = (new TelegramBot($config->bot_token))->sendMessage($vinculo->chat_id, $texto);
        $this->log($usuario->id_empresa, $destino->id, "prueba", null, $envio["ok"] ? "enviado" : "error", $envio["error"]);

        if (!$envio["ok"]) {
            return $this->customResponse->is400Response($response, $envio["error"]);
        }

        return $this->customResponse->is200Response($response, "enviado");
    }

    /** POST /seguridad/telegram/sincronizar -> procesa los /start pendientes */
    public function sincronizar(Request $request, Response $response)
    {
        if (!($usuario = $this->admin($request))) {
            return $this->customResponse->is400Response($response, "No autorizado");
        }

        $config = $this->configEmpresa($usuario->id_empresa);
        if (!$config || !$config->bot_token) {
            return $this->customResponse->is400Response($response, "Configure el bot primero");
        }

        $resultado = $this->sincronizarEmpresa($config);
        if (isset($resultado["error"])) {
            return $this->customResponse->is400Response($response, $resultado["error"]);
        }

        return $this->customResponse->is200Response($response, $resultado);
    }

    /** GET /seguridad/telegram/historial */
    public function historial(Request $request, Response $response)
    {
        if (!($usuario = $this->admin($request))) {
            return $this->customResponse->is400Response($response, "No autorizado");
        }

        $log = SGTelegramLog::selectRaw("han_sg_telegram_log.*, users.user")
            ->leftJoin("users", "users.id", "=", "han_sg_telegram_log.id_user")
            ->where("han_sg_telegram_log.id_empresa", "=", $usuario->id_empresa)
            ->orderBy("han_sg_telegram_log.id", "desc")
            ->limit(200)
            ->get();

        return $this->customResponse->is200Response($response, $log);
    }

    // ============================================== usado por SGEmailController

    /** ¿Se puede enviar el código por Telegram a este usuario? */
    // ================================================================ autoservicio (perfil)

    /** Estado de Telegram para el propio usuario (sin datos del bot) */
    public function estadoPropio($usuario)
    {
        $config = $this->configEmpresa($usuario->id_empresa);
        $habilitado = $config && $config->activo && $config->bot_token && $config->bot_username;
        $vinculo = SGTelegramUsuario::where("id_user", "=", $usuario->id)->first();
        $pendiente = $vinculo && !$vinculo->chat_id && $vinculo->codigo_vinculacion && strtotime($vinculo->codigo_expira) > time();

        return [
            "habilitado" => (bool) $habilitado,
            "vinculado" => (bool) ($vinculo && $vinculo->chat_id),
            "usuario_telegram" => $vinculo ? ($vinculo->telegram_username ?: $vinculo->telegram_nombre) : null,
            "vinculado_at" => $vinculo ? $vinculo->vinculado_at : null,
            "enlace" => ($pendiente && $habilitado) ? $this->enlace($config->bot_username, $vinculo->codigo_vinculacion) : null
        ];
    }

    /** Genera el enlace de vinculación del propio usuario */
    public function enlacePropio($usuario)
    {
        $config = $this->configEmpresa($usuario->id_empresa);
        if (!$config || !$config->activo || !$config->bot_username) {
            return ["error" => "Las notificaciones por Telegram no están habilitadas en su empresa"];
        }

        $vinculo = SGTelegramUsuario::firstOrNew(["id_user" => $usuario->id]);
        if ($vinculo->chat_id) {
            return ["error" => "Su cuenta ya está vinculada"];
        }
        $vinculo->codigo_vinculacion = bin2hex(random_bytes(8));
        $vinculo->codigo_expira = date("Y-m-d H:i:s", strtotime("+" . self::DIAS_ENLACE . " days"));
        $vinculo->save();

        return $this->estadoPropio($usuario);
    }

    /** Lee las novedades del bot (¿ya pulsó Iniciar?) y devuelve el estado */
    public function comprobarPropio($usuario)
    {
        $config = $this->configEmpresa($usuario->id_empresa);
        if ($config && $config->activo && $config->bot_token) {
            $this->sincronizarEmpresa($config);
        }
        return $this->estadoPropio($usuario);
    }

    /** El propio usuario deja de recibir códigos por Telegram */
    public function desvincularPropio($usuario)
    {
        SGTelegramUsuario::where("id_user", "=", $usuario->id)->delete();
        return $this->estadoPropio($usuario);
    }

    public function disponiblePara($usuario)
    {
        $config = $this->configEmpresa($usuario->id_empresa);
        if (!$config || !$config->activo || !$config->bot_token) {
            return false;
        }
        $vinculo = SGTelegramUsuario::where("id_user", "=", $usuario->id)->first();
        return $vinculo && $vinculo->chat_id;
    }

    /**
     * Envía el código de firma. Devuelve null si Telegram no aplica a este usuario
     * (bot inactivo o sin vincular), o ["ok" => bool, "error" => ?string].
     */
    public function enviarCodigoFirma($usuario, $codigo, $idPermiso)
    {
        try {
            $config = $this->configEmpresa($usuario->id_empresa);
            if (!$config || !$config->activo || !$config->bot_token) {
                return null;
            }

            $vinculo = SGTelegramUsuario::where("id_user", "=", $usuario->id)->first();

            // El usuario abrió el enlace pero nadie ha sincronizado: intentarlo ahora
            if ($vinculo && !$vinculo->chat_id && $vinculo->codigo_vinculacion) {
                $this->sincronizarEmpresa($config);
                $vinculo = $vinculo->fresh();
            }

            if (!$vinculo || !$vinculo->chat_id) {
                return null;
            }

            $texto = $this->renderPlantilla($config, $usuario->user, $codigo, $idPermiso);
            $envio = (new TelegramBot($config->bot_token))->sendMessage($vinculo->chat_id, $texto);

            $this->log($usuario->id_empresa, $usuario->id, "token_firma", $idPermiso, $envio["ok"] ? "enviado" : "error", $envio["error"]);

            return ["ok" => $envio["ok"], "error" => $envio["error"]];
        } catch (Exception $e) {
            error_log("Telegram enviarCodigoFirma: " . $e->getMessage());
            return ["ok" => false, "error" => "Error interno enviando a Telegram"];
        }
    }

    // ================================================================ internos

    protected function sincronizarEmpresa($config)
    {
        $bot = new TelegramBot($config->bot_token);
        $updates = $bot->getUpdates($config->last_update_id ? $config->last_update_id + 1 : 0);
        if (!$updates["ok"]) {
            return ["error" => $updates["error"]];
        }

        $vinculados = [];
        $ignorados = 0;
        $ultimo = (int) $config->last_update_id;

        foreach ($updates["result"] as $update) {
            $ultimo = max($ultimo, (int) $update["update_id"]);
            $msg = isset($update["message"]) ? $update["message"] : null;

            if (!$msg || !isset($msg["chat"]["type"]) || $msg["chat"]["type"] !== "private") {
                continue;
            }

            $texto = isset($msg["text"]) ? trim($msg["text"]) : "";
            $chatId = $msg["chat"]["id"];

            if (!preg_match('/^\/start(?:@\w+)?(?:\s+([A-Za-z0-9_-]{1,64}))?$/', $texto, $m)) {
                $ignorados++;
                continue;
            }

            $codigo = isset($m[1]) ? $m[1] : "";
            $vinculo = $codigo === "" ? null : SGTelegramUsuario::join("users", "users.id", "=", "han_sg_telegram_usuarios.id_user")
                ->where("han_sg_telegram_usuarios.codigo_vinculacion", "=", $codigo)
                ->where("han_sg_telegram_usuarios.codigo_expira", ">", date("Y-m-d H:i:s"))
                ->where("users.id_empresa", "=", $config->id_empresa)
                ->select("han_sg_telegram_usuarios.id_user", "users.user")
                ->first();

            if (!$vinculo) {
                $bot->sendMessage($chatId, "No reconocemos este enlace o ya venció. Pida al administrador uno nuevo.");
                $ignorados++;
                continue;
            }

            $this->guardarVinculo($vinculo->id_user, $config->id_empresa, $chatId, $msg["chat"]);
            $bot->sendMessage($chatId, "✅ Listo, <b>" . $this->e($vinculo->user) . "</b>. Desde ahora recibirá aquí sus códigos para firmar permisos de trabajo.");
            $this->log($config->id_empresa, $vinculo->id_user, "vinculacion", null, "enviado", "Vinculado por enlace");
            $vinculados[] = $vinculo->user;
        }

        if ($ultimo !== (int) $config->last_update_id) {
            SGTelegramConfig::where("id", "=", $config->id)->update(["last_update_id" => $ultimo]);
            $config->last_update_id = $ultimo;
        }

        return ["vinculados" => $vinculados, "ignorados" => $ignorados];
    }

    protected function guardarVinculo($idUser, $idEmpresa, $chatId, $chat)
    {
        // Un chat recibe los códigos de un solo usuario de la empresa
        $otros = SGTelegramUsuario::join("users", "users.id", "=", "han_sg_telegram_usuarios.id_user")
            ->where("han_sg_telegram_usuarios.chat_id", "=", $chatId)
            ->where("han_sg_telegram_usuarios.id_user", "!=", $idUser)
            ->where("users.id_empresa", "=", $idEmpresa)
            ->pluck("han_sg_telegram_usuarios.id")
            ->all();
        if ($otros) {
            SGTelegramUsuario::whereIn("id", $otros)->update(["chat_id" => null, "vinculado_at" => null]);
        }

        $nombre = trim((isset($chat["first_name"]) ? $chat["first_name"] : "") . " " . (isset($chat["last_name"]) ? $chat["last_name"] : ""));

        $vinculo = SGTelegramUsuario::firstOrNew(["id_user" => $idUser]);
        $vinculo->chat_id = $chatId;
        $vinculo->telegram_username = isset($chat["username"]) ? $chat["username"] : null;
        $vinculo->telegram_nombre = $nombre !== "" ? mb_substr($nombre, 0, 128) : null;
        $vinculo->codigo_vinculacion = null;
        $vinculo->codigo_expira = null;
        $vinculo->vinculado_at = date("Y-m-d H:i:s");
        $vinculo->save();
    }

    protected function renderPlantilla($config, $nombre, $codigo, $idPermiso)
    {
        $plantilla = $config && $config->plantilla ? $config->plantilla : self::PLANTILLA_DEFECTO;

        return strtr($plantilla, [
            "{usuario}" => $this->e($nombre),
            "{codigo}" => $this->e($codigo),
            "{permiso}" => $this->e($idPermiso),
            "{minutos}" => self::MINUTOS_CODIGO,
            "{empresa}" => $this->e($this->razonSocial($config->id_empresa))
        ]);
    }

    protected function razonSocial($idEmpresa)
    {
        $empresa = SGEmpresa::where("id_empresa", "=", $idEmpresa)->first();
        return $empresa ? $empresa->razon_social : "";
    }

    protected function configEmpresa($idEmpresa)
    {
        return SGTelegramConfig::where("id_empresa", "=", $idEmpresa)->first();
    }

    protected function configPublica($config)
    {
        return [
            "configurado" => $config && !empty($config->bot_token),
            "activo" => $config ? (bool) $config->activo : false,
            "bot_username" => $config ? $config->bot_username : null,
            "bot_enlace" => ($config && $config->bot_username) ? "https://t.me/" . $config->bot_username : null,
            "token_oculto" => ($config && $config->bot_token) ? $this->ocultarToken($config->bot_token) : null,
            "plantilla" => ($config && $config->plantilla) ? $config->plantilla : self::PLANTILLA_DEFECTO,
            "plantilla_defecto" => self::PLANTILLA_DEFECTO
        ];
    }

    protected function ocultarToken($token)
    {
        $partes = explode(":", $token, 2);
        return $partes[0] . ":" . str_repeat("•", 8) . substr($token, -4);
    }

    protected function enlace($bot, $codigo)
    {
        return "https://t.me/" . $bot . "?start=" . $codigo;
    }

    protected function usuarioDeEmpresa($id, $idEmpresa)
    {
        return Usuario::where("id", "=", (int) $id)->where("id_empresa", "=", $idEmpresa)->first();
    }

    protected function admin($request)
    {
        $usuario = AuthUser::fromRequest($request);
        return ($usuario && in_array($usuario->role, self::ROLES_ADMIN, true)) ? $usuario : null;
    }

    protected function log($idEmpresa, $idUser, $tipo, $idPermiso, $estado, $detalle)
    {
        try {
            SGTelegramLog::create([
                "id_empresa" => $idEmpresa,
                "id_user" => $idUser,
                "tipo" => $tipo,
                "id_permiso" => $idPermiso,
                "estado" => $estado,
                "detalle" => $detalle ? mb_substr($detalle, 0, 255) : null,
                "created_at" => date("Y-m-d H:i:s")
            ]);
        } catch (Exception $e) {
            error_log("Telegram log: " . $e->getMessage());
        }
    }

    protected function e($texto)
    {
        return htmlspecialchars((string) $texto, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
    }
}
