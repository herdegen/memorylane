<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Traduction automatique d'un texte, retrouvée par l'empreinte du texte d'origine. */
class ContentTranslation extends Model
{
    use HasUuids;

    protected $fillable = ['source_hash', 'target_locale', 'source_locale', 'text'];
}
