<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ce qu'un membre de la famille sait sur une question de recherche. */
class ResearchQuestionReply extends Model
{
    use HasUuids;

    protected $fillable = ['research_question_id', 'user_id', 'body'];

    public function question(): BelongsTo
    {
        return $this->belongsTo(ResearchQuestion::class, 'research_question_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
