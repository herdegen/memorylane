<?php

namespace App\Console\Commands;

use App\Models\Story;
use App\Services\ContentTranslator;
use Illuminate\Console\Command;

/** Traduit les histoires déjà écrites (les nouvelles le sont à l'enregistrement). */
class TranslateStories extends Command
{
    protected $signature = 'stories:translate {--dry-run : compter les caractères sans traduire}';

    protected $description = 'Traduit toutes les histoires dans les langues du site (DeepL, passages jamais traduits seulement)';

    public function handle(ContentTranslator $translator): int
    {
        if (! $this->option('dry-run') && ! ContentTranslator::available()) {
            $this->error('DEEPL_API_KEY manquante.');

            return self::FAILURE;
        }
        $total = 0;
        foreach (Story::orderBy('created_at')->get() as $story) {
            $chars = mb_strlen(implode('', ContentTranslator::storyTexts($story)));
            $total += $chars;
            if (! $this->option('dry-run')) {
                $translator->translateStory($story);
            }
            $this->line("{$story->title} : {$chars} caractères");
        }
        $this->info("Total : {$total} caractères par langue.");

        return self::SUCCESS;
    }
}
