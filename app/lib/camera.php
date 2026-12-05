<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

/** Gemensamma curl-inställningar för en kamera. */
function camview_curl(array $cam): CurlHandle
{
    $ch = curl_init($cam['url']);
    curl_setopt_array($ch, [
        CURLOPT_CONNECTTIMEOUT_MS => (int)min(5000, $cam['timeout'] * 1000),
        CURLOPT_FOLLOWLOCATION    => true,
        CURLOPT_MAXREDIRS         => 3,
        CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS   => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_USERAGENT         => 'camview/1.0',
        CURLOPT_HTTPHEADER        => ['Accept: image/jpeg, multipart/x-mixed-replace, */*'],
        CURLOPT_SSL_VERIFYPEER    => !$cam['insecure'],
        CURLOPT_SSL_VERIFYHOST    => $cam['insecure'] ? 0 : 2,
    ]);

    if ($cam['username'] !== null && $cam['username'] !== '') {
        curl_setopt($ch, CURLOPT_USERNAME, $cam['username']);
        curl_setopt($ch, CURLOPT_PASSWORD, (string)$cam['password']);
        curl_setopt($ch, CURLOPT_HTTPAUTH, match ($cam['auth']) {
            'digest' => CURLAUTH_DIGEST,
            'any'    => CURLAUTH_ANY,
            default  => CURLAUTH_BASIC,
        });
        // Skicka inte inloggningen vidare om kameran omdirigerar till en annan värd
        curl_setopt($ch, CURLOPT_UNRESTRICTED_AUTH, false);
    }
    return $ch;
}

function camview_fail(int $code, string $message): never
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $message, "\n";
    exit;
}

/** Hämtar en stillbild. Returnerar [bytes, content-type]. */
function camview_fetch_snapshot(array $cam): array
{
    $ch = camview_curl($cam);
    $maxBytes = 20 * 1024 * 1024;
    $buf = '';
    curl_setopt_array($ch, [
        CURLOPT_TIMEOUT_MS    => (int)($cam['timeout'] * 1000),
        CURLOPT_WRITEFUNCTION => function ($ch, string $data) use (&$buf, $maxBytes): int {
            $buf .= $data;
            return strlen($buf) > $maxBytes ? 0 : strlen($data);
        },
    ]);
    $ok     = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $ctype  = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $error  = curl_error($ch);

    if ($ok === false) {
        camview_fail(502, "Kameran svarar inte: $error");
    }
    if ($status !== 200) {
        camview_fail(502, "Kameran svarade med HTTP $status");
    }
    if (!str_starts_with(strtolower($ctype), 'image/')) {
        // En del kameror skickar fel content-type, kolla JPEG-signaturen istället
        if (!str_starts_with($buf, "\xFF\xD8")) {
            camview_fail(502, "Kameran skickade ingen bild ($ctype)");
        }
        $ctype = 'image/jpeg';
    }
    return [$buf, $ctype];
}

/**
 * Plockar ut en enda JPEG-bildruta ur en MJPEG-ström.
 * Söker efter JPEG-start (FFD8) och -slut (FFD9) i den inkommande datan.
 */
function camview_fetch_mjpeg_frame(array $cam): string
{
    $ch = camview_curl($cam);
    $buf = '';
    $frame = null;
    $maxBytes = 10 * 1024 * 1024;
    curl_setopt_array($ch, [
        CURLOPT_TIMEOUT_MS    => (int)($cam['timeout'] * 1000),
        CURLOPT_WRITEFUNCTION => function ($ch, string $data) use (&$buf, &$frame, $maxBytes): int {
            if ((int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) {
                return 0;
            }
            $buf .= $data;
            $start = strpos($buf, "\xFF\xD8\xFF");
            if ($start !== false) {
                $end = strpos($buf, "\xFF\xD9", $start + 3);
                if ($end !== false) {
                    $frame = substr($buf, $start, $end + 2 - $start);
                    return 0; // klart – avbryt hämtningen
                }
            }
            return strlen($buf) > $maxBytes ? 0 : strlen($data);
        },
    ]);
    curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error  = curl_error($ch);

    if ($frame !== null) {
        return $frame;
    }
    if ($status !== 0 && $status !== 200) {
        camview_fail(502, "Kameran svarade med HTTP $status");
    }
    camview_fail(502, 'Ingen bildruta från strömmen' . ($error !== '' ? ": $error" : ''));
}

/* ---------- Hjärtslag för MJPEG-strömmar ----------
 * Proxyn skriver en tidsstämpel per (kamera, webbläsarsession) när bildrutor
 * passerar. Klienten frågar status.php och kan då upptäcka en ström som
 * frusit, utan att öppna fler anslutningar mot kameran. */

function camview_heartbeat_dir(): string
{
    // En katalog per användare, så att en katalog skapad av t.ex. root inte låser ute webbservern
    $uid = function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
    $dir = sys_get_temp_dir() . '/camview-' . $uid;
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

function camview_valid_sid(string $sid): bool
{
    return (bool)preg_match('/^[A-Za-z0-9]{8,32}$/', $sid);
}

function camview_heartbeat_file(string $camId, string $sid): string
{
    return camview_heartbeat_dir() . "/hb-$sid-$camId";
}

/**
 * Tar bort hjärtslagsfiler som inte uppdaterats på länge. Normalt tas filen bort
 * när strömmen avslutas; det här fångar resten (t.ex. om webbserverprocessen dödats).
 * Körs högst var femte minut, oavsett hur ofta den anropas.
 */
function camview_heartbeat_cleanup(int $maxAge = 600, int $every = 300): void
{
    $dir = camview_heartbeat_dir();
    $marker = "$dir/.cleanup";
    $now = time();
    $last = @filemtime($marker);
    if ($last !== false && $now - $last < $every) {
        return;
    }
    @touch($marker);
    foreach (glob("$dir/hb-*") ?: [] as $f) {
        $mtime = @filemtime($f);
        if ($mtime !== false && $now - $mtime > $maxAge) {
            @unlink($f);
        }
    }
    // Sparade HLS-segment (go2rtc.php) behövs bara i några sekunder
    foreach (glob("$dir/hls/*") ?: [] as $f) {
        $mtime = @filemtime($f);
        if ($mtime !== false && $now - $mtime > 120) {
            @unlink($f);
        }
    }
}

/** Strömmar MJPEG från kameran vidare till webbläsaren. */
function camview_proxy_mjpeg(array $cam, ?string $sid): never
{
    // Ingen buffring någonstans – varje bildruta ska ut direkt
    @ini_set('zlib.output_compression', '0');
    @ini_set('output_buffering', '0');
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    set_time_limit(0);
    // Låt inte PHP avbryta skriptet mitt i curl när klienten går – då lämnas
    // anslutningen mot kameran öppen i webbserverprocessen. Vi märker själva
    // att klienten är borta (connection_aborted) och avslutar curl ordentligt.
    ignore_user_abort(true);

    $hbFile = $sid !== null ? camview_heartbeat_file($cam['id'], $sid) : null;
    $lastBeat = 0.0;
    $started = false;
    $upstreamType = '';

    $ch = camview_curl($cam);
    curl_setopt_array($ch, [
        CURLOPT_TIMEOUT          => 0,
        // Avbryt om kameran slutar skicka data (fryst ström)
        CURLOPT_LOW_SPEED_LIMIT  => 1,
        CURLOPT_LOW_SPEED_TIME   => 15,
        CURLOPT_BUFFERSIZE       => 64 * 1024,
        CURLOPT_HEADERFUNCTION   => function ($ch, string $line) use (&$upstreamType): int {
            if (stripos($line, 'content-type:') === 0) {
                $upstreamType = trim(substr($line, 13));
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION    => function ($ch, string $data) use (&$started, &$upstreamType, &$lastBeat, $hbFile): int {
            if (!$started) {
                if ((int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) {
                    return 0;
                }
                if (stripos($upstreamType, 'multipart/') !== 0) {
                    return 0;
                }
                $started = true;
                http_response_code(200);
                header('Content-Type: ' . $upstreamType);
                header('Cache-Control: no-store, no-cache, must-revalidate');
                header('Pragma: no-cache');
                header('X-Accel-Buffering: no');
                header('Connection: close');
            }
            echo $data;
            flush();
            if (connection_aborted()) {
                return 0;
            }
            if ($hbFile !== null) {
                $now = microtime(true);
                if ($now - $lastBeat >= 1.0) {
                    $lastBeat = $now;
                    @touch($hbFile);
                }
            }
            return strlen($data);
        },
    ]);

    curl_exec($ch);
    curl_close($ch);

    // Strömmen är slut – hjärtslagsfilen behövs inte längre
    if ($hbFile !== null) {
        @unlink($hbFile);
    }

    if (!$started) {
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error  = curl_error($ch);
        if ($status === 200 && stripos($upstreamType, 'multipart/') !== 0) {
            camview_fail(502, "Kameran skickade ingen MJPEG-ström ($upstreamType) – är typen rätt?");
        }
        camview_fail(502, $status ? "Kameran svarade med HTTP $status" : "Kameran svarar inte: $error");
    }
    exit;
}
