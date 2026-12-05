<?php
declare(strict_types=1);

/**
 * Proxy mot kamerorna. Webbläsaren ser aldrig kamerans URL eller lösenord.
 *
 *   cam.php?id=garage                 snapshot-kamera: en bild
 *   cam.php?id=entre&mode=stream&sid= MJPEG-kamera: live-ström
 *   cam.php?id=entre&mode=frame       MJPEG-kamera: en enstaka bildruta
 *   cam.php?id=axis&mode=frame        H.264-kamera: stillbild (snapshot_url eller ur videon)
 *   cam.php?id=axis&mode=hls          H.264-kamera: HLS-video via go2rtc
 */

require __DIR__ . '/../lib/go2rtc.php';

try {
    $cam = camview_find_camera((string)($_GET['id'] ?? ''));
} catch (ConfigError $e) {
    camview_fail(500, $e->getMessage());
}
if ($cam === null) {
    camview_fail(404, 'Okänd kamera');
}

// Frigör eventuell session/låsning direkt – strömmar kan pågå länge
session_write_close();

$mode = (string)($_GET['mode'] ?? '');

if ($cam['type'] === 'h264') {
    if ($mode === 'hls') {
        camview_go2rtc_hls($cam, (string)($_GET['f'] ?? ''), (string)($_GET['s'] ?? ''), (string)($_GET['n'] ?? ''));
    }
    if ($cam['snapshot'] !== null) {
        // Kamerans egen stillbild – billigare än att avkoda en bild ur videon
        [$bytes, $ctype] = camview_fetch_snapshot(array_merge($cam, $cam['snapshot']));
    } else {
        [$bytes, $ctype] = [camview_go2rtc_frame($cam), 'image/jpeg'];
    }
    header("Content-Type: $ctype");
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: no-store');
    echo $bytes;
    exit;
}

if ($cam['type'] === 'snapshot') {
    [$bytes, $ctype] = camview_fetch_snapshot($cam);
    header("Content-Type: $ctype");
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: no-store');
    echo $bytes;
    exit;
}

// MJPEG
if ($mode === 'frame') {
    $frame = camview_fetch_mjpeg_frame($cam);
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . strlen($frame));
    header('Cache-Control: no-store');
    echo $frame;
    exit;
}

camview_heartbeat_cleanup();
$sid = (string)($_GET['sid'] ?? '');
camview_proxy_mjpeg($cam, camview_valid_sid($sid) ? $sid : null);
