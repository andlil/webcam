<?php
declare(strict_types=1);

/**
 * Hälsostatus för MJPEG-strömmar i en webbläsarsession.
 * Svar: {"cams": {"entre": 0.4, "baksida": null}}  (sekunder sedan senaste bildruta)
 */

require __DIR__ . '/../lib/camera.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$sid = (string)($_GET['sid'] ?? '');
if (!camview_valid_sid($sid)) {
    http_response_code(400);
    echo json_encode(['error' => 'ogiltigt sid']);
    exit;
}

try {
    $cameras = camview_config()['cameras'];
} catch (ConfigError $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
    exit;
}

clearstatcache();
$now = microtime(true);
$out = [];
foreach ($cameras as $id => $cam) {
    if ($cam['type'] !== 'mjpeg') {
        continue;
    }
    $mtime = @filemtime(camview_heartbeat_file($id, $sid));
    $out[$id] = $mtime === false ? null : round(max(0, $now - $mtime), 1);
}

// Städa bort gamla hjärtslagsfiler då och då
if (random_int(1, 50) === 1) {
    foreach (glob(camview_heartbeat_dir() . '/hb-*') ?: [] as $f) {
        if ($now - (int)@filemtime($f) > 3600) {
            @unlink($f);
        }
    }
}

echo json_encode(['cams' => $out]);
