<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MediaConversion extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<string>
     */
    protected $fillable = [
        'media_id',
        'conversion_name',
        'file_path',
        'width',
        'height',
        'size',
        'mime_type',
    ];

    /**
     * Le navigateur ne lit que le nom, l'URL et les dimensions. Le reste (dont
     * le chemin de stockage) pesait plus de la moitié des pages d'album.
     */
    protected $hidden = ['id', 'media_id', 'file_path', 'size', 'mime_type', 'created_at', 'updated_at'];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'size' => 'integer',
        ];
    }

    /**
     * Get the media that owns this conversion.
     */
    public function media()
    {
        return $this->belongsTo(Media::class);
    }
}
