<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SGTelegramLog extends Model
{
    public $timestamps = false;

    protected $table = "han_sg_telegram_log";

    protected $fillable = [
        "id",
        "id_empresa",
        "id_user",
        "tipo",
        "id_permiso",
        "estado",
        "detalle",
        "created_at"
    ];
}
