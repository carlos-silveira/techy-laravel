<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Dynamically serves Adsterra iframe containers so static HTML files in public/
 * cannot be stripped or corrupted by cPanel malware scanners (Imunify360/ClamAV).
 */
class SponsorFrameController extends Controller
{
    public function show(string $slot): Response
    {
        $slots = config('services.adsterra.slots', []);

        if (! isset($slots[$slot]) || ! is_array($slots[$slot])) {
            abort(404);
        }

        $config = $slots[$slot];
        $key = (string) ($config['key'] ?? '');
        if ($key === '') {
            abort(404);
        }

        $html = ($config['format'] ?? 'iframe') === 'native'
            ? $this->renderNativeHtml($key)
            : $this->renderBannerHtml($key, (int) ($config['width'] ?? 300), (int) ($config['height'] ?? 250));

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function renderBannerHtml(string $key, int $width, int $height): string
    {
        $host = (string) config('services.adsterra.banner_host', 'www.highrevenueformat.com');
        $keyJson = json_encode($key, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $hostJson = json_encode($host, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        body, html { margin: 0; padding: 0; overflow: hidden; background: transparent; width: 100%; height: 100%; }
        .ad-container { display: flex; justify-content: center; align-items: center; width: 100%; height: 100%; }
    </style>
</head>
<body>
    <div class="ad-container" id="ad-root">
        <script>
            window.atOptions = {
                key: {$keyJson},
                format: 'iframe',
                height: {$height},
                width: {$width},
                params: {}
            };
            (function () {
                var s = document.createElement('script');
                s.type = 'text/javascript';
                s.src = 'https://' + {$hostJson} + '/' + {$keyJson} + '/invoke.js';
                document.getElementById('ad-root').appendChild(s);
            })();
        </script>
    </div>
</body>
</html>
HTML;
    }

    private function renderNativeHtml(string $key): string
    {
        $host = (string) config('services.adsterra.native_host', 'pl30963209.profitableratecpmnetwork.com');
        $keyJson = json_encode($key, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $hostJson = json_encode($host, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $safeKey = htmlspecialchars($key, ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        body, html { margin: 0; padding: 0; background: transparent; overflow-x: hidden; font-family: system-ui, -apple-system, sans-serif; }
        .ad-container { display: flex; justify-content: center; align-items: center; width: 100%; min-height: 100px; }
        body, .ad-container, .ad-container * { color: #ffffff !important; }
    </style>
</head>
<body>
    <div class="ad-container" id="ad-root">
        <div id="container-{$safeKey}"></div>
        <script>
            (function () {
                var s = document.createElement('script');
                s.async = true;
                s.setAttribute('data-cfasync', 'false');
                s.src = 'https://' + {$hostJson} + '/' + {$keyJson} + '/invoke.js';
                document.getElementById('ad-root').appendChild(s);
            })();
        </script>
    </div>
</body>
</html>
HTML;
    }
}
