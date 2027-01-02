<?php

namespace App\Http\Controllers;

/**
 * Application Android pour téléphone, construite par mobile-app/build.sh
 * (resources/app : memorylane.apk + version.json).
 */
class MobileAppController extends Controller
{
    private const PACKAGE = 'fr.memorylane.app';

    public function apk()
    {
        $path = resource_path('app/memorylane.apk');
        abort_unless(self::info() && is_file($path), 404);

        return response()->download($path, 'MemoryLane.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
        ]);
    }

    /** Preuve, pour Android, que l'application a le droit d'ouvrir les liens de ce site. */
    public function assetLinks()
    {
        $info = self::info();
        abort_unless($info && ! empty($info['cert']), 404);

        return response()->json([[
            'relation' => ['delegate_permission/common.handle_all_urls'],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => self::PACKAGE,
                'sha256_cert_fingerprints' => (array) $info['cert'],
            ],
        ]]);
    }

    /** Visiteur dans l'application, mais une version plus récente est publiée : son numéro. */
    public static function updateFor(?string $userAgent): ?string
    {
        if (! preg_match('#MemoryLaneApp/([\d.]+).*#', (string) $userAgent, $m) || ! str_contains($userAgent, 'Android')) {
            return null;
        }
        $latest = self::info()['version'] ?? null;

        return $latest && version_compare($latest, $m[1], '>') ? $latest : null;
    }

    /**
     * Version publiée, ou null s'il n'y en a pas pour CE site : l'application
     * ouvre une adresse fixée à sa construction (installation chez soi).
     */
    public static function info(): ?array
    {
        $file = resource_path('app/version.json');
        $info = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $host = fn (?string $url) => parse_url((string) $url, PHP_URL_HOST);

        return $info && $host($info['url'] ?? null) === $host(config('app.url')) ? $info : null;
    }
}
