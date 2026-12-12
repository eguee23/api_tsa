<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SGTelegramUsuario extends Model
{
    protected $table = "han_sg_telegram_usuarios";

    protected $fillable = [
        "id",
        "id_user",
        "chat_id",
        "telegram_username",
        "telegram_nombre",
        "codigo_vinculacion",
        "codigo_expira",
        "vinculado_at",
        "created_at",
        "updated_at"
    ];
}
