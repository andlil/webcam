<?php
declare(strict_types=1);

require __DIR__ . '/../lib/config.php';

$title = 'Kameror';
try {
    $title = (string)camview_config()['settings']['title'];
} catch (ConfigError) {
}

header('Content-Type: application/manifest+json');
header('Cache-Control: no-cache');
echo json_encode([
    'name'             => $title,
    'short_name'       => $title,
    'start_url'        => './',
    'scope'            => './',
    'display'          => 'standalone',
    'background_color' => '#000000',
    'theme_color'      => '#000000',
    'icons'            => [
        ['src' => 'icons/icon.svg', 'sizes' => 'any', 'type' => 'image/svg+xml', 'purpose' => 'any'],
        ['src' => 'icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        // Utfallande bakgrund med motivet inom säkra zonen – för Android som beskär ikonen själv
        ['src' => 'icons/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
