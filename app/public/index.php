<?php
declare(strict_types=1);

require __DIR__ . '/../lib/camera.php';

$error = null;
$settings = ['title' => 'Kameror', 'layout' => 'grid'];
$cams = [];
try {
    $cfg = camview_config();
    $settings = $cfg['settings'];
    $cams = array_values(array_map('camview_public_camera', $cfg['cameras']));
} catch (ConfigError $e) {
    $error = $e->getMessage();
}

$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$v = static fn(string $f): string => (string)@filemtime(__DIR__ . '/' . $f); // cache-busting

// Städa kvarlämnade hjärtslagsfiler även när ingen tittar på live-strömmar
camview_heartbeat_cleanup();

header('Cache-Control: no-cache');
?>
<!DOCTYPE html>
<html lang="sv">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $h((string)$settings['title']) ?></title>
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="<?= $h((string)$settings['title']) ?>">
<meta name="theme-color" content="#000000">
<meta name="format-detection" content="telephone=no">
<link rel="manifest" href="manifest.php">
<link rel="icon" href="favicon.ico" sizes="48x48">
<link rel="icon" href="img/icon.svg?v=<?= $v('img/icon.svg') ?>" type="image/svg+xml">
<link rel="apple-touch-icon" href="img/apple-touch-icon.png?v=<?= $v('img/apple-touch-icon.png') ?>">
<link rel="stylesheet" href="app.css?v=<?= $v('app.css') ?>">
</head>
<body>
<?php if ($error !== null): ?>
  <div class="message"><h1>Konfigurationsfel</h1><p><?= $h($error) ?></p></div>
<?php elseif (!$cams): ?>
  <div class="message"><h1>Inga kameror</h1><p>Lägg till kameror i <code>cameras.ini</code>.</p></div>
<?php else: ?>
  <main id="grid" class="grid"></main>
  <script id="cfg" type="application/json"><?= json_encode(
      ['layout' => $settings['layout'], 'cameras' => $cams],
      JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
  ) ?></script>
  <script src="app.js?v=<?= $v('app.js') ?>"></script>
<?php endif; ?>
<script src="ptr.js?v=<?= $v('ptr.js') ?>"></script>
</body>
</html>
