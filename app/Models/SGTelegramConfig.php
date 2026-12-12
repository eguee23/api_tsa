<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SGTelegramConfig extends Model
{
    protected $table = "han_sg_telegram_config";

    protected $fillable = [
        "id",
        "id_empresa",
        "bot_token",
        "bot_username",
        "activo",
        "plantilla",
        "last_update_id",
        "created_at",
        "updated_at"
    ];

    protected $hidden = ["bot_token"];
}
