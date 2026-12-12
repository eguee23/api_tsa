<?php

namespace App\Services;

/**
 * Cliente mínimo de la Bot API de Telegram (https://core.telegram.org/bots/api).
 * Cada método devuelve ["ok" => bool, "result" => mixed, "error" => string|null].
 */
class TelegramBot
{
    const API = "https://api.telegram.org/bot";

    protected $token;

    public function __construct($token)
    {
        $this->token = trim((string) $token);
    }

    public static function tokenValido($token)
    {
        // Formato: 123456789:AA... (id numérico, dos puntos, 30+ caracteres)
        return (bool) preg_match('/^\d{5,15}:[A-Za-z0-9_-]{30,}$/', trim((string) $token));
    }

    public function getMe()
    {
        return $this->call("getMe");
    }

    public function sendMessage($chatId, $html)
    {
        return $this->call("sendMessage", [
            "chat_id" => $chatId,
            "text" => $html,
            "parse_mode" => "HTML",
            "disable_web_page_preview" => true
        ]);
    }

    /** Lee los mensajes pendientes del bot (no funciona si el bot tiene webhook) */
    public function getUpdates($offset = 0)
    {
        return $this->call("getUpdates", [
            "offset" => (int) $offset,
            "timeout" => 0,
            "allowed_updates" => ["message"]
        ]);
    }

    protected function call($metodo, $params = [])
    {
        if (!self::tokenValido($this->token)) {
            return ["ok" => false, "result" => null, "error" => "Token del bot inválido"];
        }

        $ch = curl_init(self::API . $this->token . "/" . $metodo);
        if ($ch === false) {
            return ["ok" => false, "result" => null, "error" => "No se pudo iniciar cURL"];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($params),
            CURLOPT_HTTPHEADER => ["Content-Type: application/json"],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10
        ]);

        $raw = curl_exec($ch);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            return ["ok" => false, "result" => null, "error" => "Sin conexión con Telegram: " . $curlError];
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ["ok" => false, "result" => null, "error" => "Respuesta inválida de Telegram"];
        }

        if (empty($data["ok"])) {
            return ["ok" => false, "result" => null, "error" => self::traducirError($data)];
        }

        return ["ok" => true, "result" => $data["result"], "error" => null];
    }

    protected static function traducirError($data)
    {
        $codigo = isset($data["error_code"]) ? (int) $data["error_code"] : 0;
        $desc = isset($data["description"]) ? $data["description"] : "Error desconocido";

        switch ($codigo) {
            case 401:
                return "Token del bot rechazado por Telegram";
            case 403:
                return "El usuario bloqueó el bot o nunca le escribió";
            case 409:
                return "El bot tiene un webhook activo; elimínelo para poder sincronizar";
            case 400:
                if (stripos($desc, "chat not found") !== false) {
                    return "Chat no encontrado: el usuario debe abrir el bot y pulsar Iniciar";
                }
                return "Solicitud rechazada: " . $desc;
            case 429:
                return "Demasiados mensajes, intente en unos segundos";
            default:
                return $desc;
        }
    }
}
