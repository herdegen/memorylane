<?php

namespace Tests\Feature;

use App\Http\Controllers\MobileAppController;
use Tests\TestCase;

/** Application Android : téléchargement et liens ouverts dans l'application. */
class MobileAppTest extends TestCase
{
    private function published(): array
    {
        return json_decode(file_get_contents(resource_path('app/version.json')), true);
    }

    public function test_the_apk_and_its_link_file_are_public_on_the_site_it_opens(): void
    {
        $info = $this->published();
        config(['app.url' => $info['url']]);

        $this->get('/application')
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.android.package-archive');

        $this->getJson('/.well-known/assetlinks.json')
            ->assertOk()
            ->assertJsonPath('0.target.package_name', 'fr.memorylane.app')
            ->assertJsonPath('0.target.sha256_cert_fingerprints', [$info['cert']]);
    }

    public function test_the_published_file_matches_its_description(): void
    {
        $info = $this->published();

        $this->assertSame($info['size'], filesize(resource_path('app/memorylane.apk')));
        $this->assertMatchesRegularExpression('/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/', $info['cert']);
        // Une version d'essai (autre adresse) ne doit jamais être publiée.
        $this->assertSame('https://memory-lane.fr', $info['url']);
    }

    public function test_another_installation_does_not_offer_an_app_that_opens_our_site(): void
    {
        config(['app.url' => 'https://photos.mafamille.fr']);

        $this->assertNull(MobileAppController::info());
        $this->get('/application')->assertNotFound();
        $this->get('/.well-known/assetlinks.json')->assertNotFound();
    }
}
