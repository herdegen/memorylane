<?php

namespace App\Jobs;

use App\Models\Story;
use App\Services\ContentTranslator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Traduction d'une histoire dans toutes les langues après son enregistrement
 * (seuls les passages nouveaux ou modifiés partent chez DeepL). Une seule à
 * la fois par histoire : des enregistrements rapprochés n'en font qu'une.
 */
class TranslateStory implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public int $uniqueFor = 600;

    public function __construct(public string $storyId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return $this->storyId;
    }

    public function handle(ContentTranslator $translator): void
    {
        $story = Story::find($this->storyId);
        if (! $story) {
            return;
        }
        try {
            $translator->translateStory($story);
        } catch (\Illuminate\Http\Client\RequestException|\Illuminate\Http\Client\ConnectionException $e) {
            // DeepL saturé ou injoignable : on réessaie plus tard, sans jamais
            // faire échouer l'enregistrement de l'histoire (file synchrone).
            if ($this->job && $this->attempts() < $this->tries) {
                $this->release($this->backoff);
            } else {
                report($e);
            }
        }
    }
}
