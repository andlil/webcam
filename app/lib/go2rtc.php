<?php
declare(strict_types=1);

/**
 * H.264/H.265-kameror via go2rtc.
 *
 * go2rtc tar emot RTSP från kameran och gör om den till HLS (utan omkodning).
 * Den nås bara inifrån Docker-nätverket; webbläsaren pratar med cam.php som
 * hämtar spellistor och segment från go2rtc och skriver om adresserna.
 *
 * Strömmarna läggs upp i go2rtc automatiskt utifrån cameras.ini: får vi
 * "stream not found" skapas strömmen med PUT /api/streams och anropet görs om.
 */

require_once __DIR__ . '/camera.php';

/** Strömmens namn i go2rtc. Byts om URL:en ändras, så en gammal källa aldrig återanvänds. */
function camview_go2rtc_name(array $cam): string
{
    $hash = substr(sha1($cam['url'] . "\0" . $cam['username'] . "\0" . $cam['password']), 0, 10);
    return "camview_{$cam['id']}_$hash";
}

/** @return array{0:int,1:string,2:string,3:string} [status, content-type, body, curl-fel] */
function camview_go2rtc_http(string $method, string $path, array $query, float $timeout): array
{
    $base = (string)camview_config()['settings']['go2rtc'];
    $ch = curl_init($base . '/' . $path . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : ''));
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST     => $method,
        CURLOPT_RETURNTRANSFER    => true,
        CURLOPT_CONNECTTIMEOUT_MS => 3000,
        CURLOPT_TIMEOUT_MS        => (int)($timeout * 1000),
        CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION    => false,
    ]);
    $body   = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $ctype  = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $error  = curl_error($ch);
    curl_close($ch);
    return [$status, $ctype, $body === false ? '' : (string)$body, $error];
}

/**
 * Anropar go2rtc för en kamera. Finns inte strömmen läggs den upp och anropet görs om.
 * @return array{0:int,1:string,2:string}
 */
function camview_go2rtc_call(array $cam, string $path, array $query = [], ?float $timeout = null): array
{
    $timeout ??= max(10.0, $cam['timeout']);
    $name = camview_go2rtc_name($cam);

    for ($attempt = 0; $attempt < 2; $attempt++) {
        [$status, $ctype, $body, $error] = camview_go2rtc_http('GET', $path, ['src' => $name] + $query, $timeout);
        if ($status === 0) {
            camview_fail(502, "go2rtc svarar inte: $error");
        }
        if ($status !== 404 || $attempt > 0) {
            return [$status, $ctype, $body];
        }
        camview_go2rtc_create($cam, $name);
    }
    return [$status, $ctype, $body];
}

/** Lägger upp strömmen i go2rtc (med lås, så att parallella anrop inte skapar den två gånger). */
function camview_go2rtc_create(array $cam, string $name): void
{
    $lock = fopen(camview_heartbeat_dir() . '/.go2rtc.lock', 'c');
    if ($lock !== false) {
        flock($lock, LOCK_EX);
    }
    try {
        // Någon annan kan ha hunnit skapa den medan vi väntade på låset
        [$status] = camview_go2rtc_http('GET', 'api/streams', ['src' => $name], 5);
        if ($status === 200) {
            return;
        }
        $src = camview_url_with_credentials($cam['url'], $cam['username'], $cam['password']);
        [$status, , $body, $error] = camview_go2rtc_http('PUT', 'api/streams', ['name' => $name, 'src' => $src], 5);
        // go2rtc svarar 400 om den inte kan spara i sin (skrivskyddade) konfigfil,
        // men strömmen finns ändå i minnet – därför avgör nästa anrop om det gick.
        if ($status === 0) {
            camview_fail(502, "go2rtc svarar inte: $error");
        }
        if ($status === 400 && str_contains($body, 'source')) {
            camview_fail(502, 'go2rtc godtar inte kamerans URL: ' . trim($body));
        }
    } finally {
        if ($lock !== false) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/** En stillbild ur videoströmmen (för rutnätet). */
function camview_go2rtc_frame(array $cam): string
{
    [$status, , $body] = camview_go2rtc_call($cam, 'api/frame.jpeg');
    // go2rtc svarar 200 med tom kropp när den inte når kameran
    if ($status !== 200 || !str_starts_with($body, "\xFF\xD8")) {
        camview_fail(502, camview_go2rtc_error($status, $body));
    }
    return $body;
}

/**
 * HLS genom proxyn.
 *   f = ''              huvudspellista (startar en ny session i go2rtc)
 *   f = playlist.m3u8   sessionens spellista
 *   f = init.mp4 / segment.m4s / segment.ts   mediadata
 */
function camview_go2rtc_hls(array $cam, string $file, string $session, string $n): never
{
    if ($file === '') {
        camview_heartbeat_cleanup(); // städar även gamla HLS-segment
        // "mp4" = fMP4-segment: fungerar för både H.264 och H.265 i Safari
        [$status, , $body] = camview_go2rtc_call($cam, 'api/stream.m3u8', ['mp4' => '']);
        if ($status !== 200 || !str_starts_with($body, '#EXTM3U')) {
            camview_fail(502, camview_go2rtc_error($status, $body));
        }
        camview_hls_out('application/vnd.apple.mpegurl', camview_hls_rewrite($cam, $body));
    }

    if (!in_array($file, ['playlist.m3u8', 'init.mp4', 'segment.m4s', 'segment.ts'], true)
        || !preg_match('/^[A-Za-z0-9]{1,32}$/', $session) || !preg_match('/^\d{0,10}$/', $n)) {
        camview_fail(400, 'Ogiltig HLS-förfrågan');
    }
    $type = match ($file) {
        'playlist.m3u8' => 'application/vnd.apple.mpegurl',
        'segment.ts'    => 'video/mp2t',
        default         => 'video/mp4',
    };

    if (str_starts_with($file, 'segment.')) {
        camview_hls_out($type, camview_hls_segment($session, $n, $file));
    }

    $body = camview_hls_fetch($file, ['id' => $session]);
    if ($file === 'playlist.m3u8') {
        $body = camview_hls_rewrite($cam, $body);
    }
    camview_hls_out($type, $body);
}

/** Hämtar en fil ur en HLS-session i go2rtc. */
function camview_hls_fetch(string $file, array $query): string
{
    [$status, , $body, $error] = camview_go2rtc_http('GET', "api/hls/$file", $query, 10);
    if ($status === 0) {
        camview_fail(502, "go2rtc svarar inte: $error");
    }
    if ($status !== 200) {
        // Sessionen har gått ut (go2rtc släpper den efter 5 s utan hämtningar) – spelaren får börja om
        camview_fail(404, 'HLS-sessionen finns inte längre');
    }
    return $body;
}

/**
 * Segment måste gå att hämta flera gånger. go2rtc bryr sig inte om segmentnumret
 * utan lämnar ut "nästa bit" ur sin buffert vid varje anrop; webbläsare som hämtar
 * samma segment igen (Range-anrop, omförsök) skulle då äta upp video och få luckor.
 * Därför sparas varje segment en kort stund per session och nummer.
 */
function camview_hls_segment(string $session, string $n, string $file): string
{
    $dir = camview_heartbeat_dir() . '/hls';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $path = "$dir/$session-$n-$file";

    $lock = fopen("$dir/$session.lock", 'c');
    if ($lock !== false) {
        flock($lock, LOCK_EX);
    }
    try {
        $cached = @file_get_contents($path);
        if ($cached !== false && $cached !== '') {
            return $cached;
        }
        $body = camview_hls_fetch($file, ['id' => $session, 'n' => $n]);
        $tmp = "$path.tmp";
        if (@file_put_contents($tmp, $body) !== false) {
            @rename($tmp, $path);
        }
        // Spelaren är bara intresserad av de senaste segmenten
        if (ctype_digit($n) && (int)$n >= 6) {
            @unlink("$dir/$session-" . ((int)$n - 6) . "-$file");
        }
        return $body;
    } finally {
        if ($lock !== false) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

function camview_go2rtc_error(int $status, string $body): string
{
    if ($status === 200) {
        return 'Kameran svarar inte (ingen video – kontrollera adress och inloggning)';
    }
    return "Ingen video från kameran (go2rtc: HTTP $status" . ($body !== '' ? ', ' . trim(substr($body, 0, 200)) : '') . ')';
}

/** Skriver om go2rtc:s relativa adresser så att de går via cam.php. */
function camview_hls_rewrite(array $cam, string $m3u8): string
{
    return preg_replace_callback(
        '#(?:hls/)?(playlist\.m3u8|init\.mp4|segment\.m4s|segment\.ts)\?id=([A-Za-z0-9]+)(?:&n=(\d+))?#',
        fn(array $m) => 'cam.php?' . http_build_query(array_filter([
            'id'   => $cam['id'],
            'mode' => 'hls',
            'f'    => $m[1],
            's'    => $m[2],
            'n'    => $m[3] ?? '',
        ], fn($v) => $v !== ''), '', '&', PHP_QUERY_RFC3986),
        $m3u8
    ) ?? $m3u8;
}

function camview_hls_out(string $type, string $body): never
{
    header("Content-Type: $type");
    header('Content-Length: ' . strlen($body));
    header('Cache-Control: no-store');
    echo $body;
    exit;
}
