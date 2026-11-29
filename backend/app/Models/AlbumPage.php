<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Page scannée d'un album-livre. hotspots : [{media_id, x, y, w, h}] en % de
 * la page (photos collées, cliquables).
 */
class AlbumPage extends Model
{
    use HasUuids;

    protected $fillable = ['album_id', 'position', 'title', 'caption', 'image_path', 'preview_path', 'width', 'height', 'hotspots'];

    protected $hidden = ['image_path', 'preview_path'];

    protected function casts(): array
    {
        return ['hotspots' => 'array', 'position' => 'integer', 'width' => 'integer', 'height' => 'integer'];
    }

    public function album()
    {
        return $this->belongsTo(Album::class);
    }
}
