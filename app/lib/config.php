<?php
declare(strict_types=1);

/**
 * Läser och validerar kamerakonfigurationen (INI-format).
 *
 * Globala inställningar står överst (före första [sektion]),
 * varje kamera är en egen [sektion] där sektionsnamnet blir kamerans id.
 */

const CAMVIEW_DEFAULT_CONFIG = '/config/cameras.ini';

final class ConfigError extends RuntimeException {}

function camview_config_path(): string
{
    $env = getenv('CAMVIEW_CONFIG');
    return ($env !== false && $env !== '') ? $env : CAMVIEW_DEFAULT_CONFIG;
}

/**
 * @return array{settings: array<string, mixed>, cameras: array<string, array<string, mixed>>}
 */
function camview_config(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $file = camview_config_path();
    if (!is_readable($file)) {
        throw new ConfigError("Kan inte läsa konfigurationsfilen: $file");
    }

    // RAW: värden tolkas inte (yes/no/true blir inte bool, specialtecken i URL:er funkar)
    $ini = @parse_ini_file($file, true, INI_SCANNER_RAW);
    if ($ini === false) {
        $err = error_get_last()['message'] ?? 'okänt fel';
        throw new ConfigError("Ogiltig konfigurationsfil ($file): $err");
    }

    $settings = [
        'title'    => 'Kameror',
        'layout'   => 'grid',     // grid = 1, 2x2, 3x3 … | auto = anpassa efter skärmens form
        'fit'      => 'contain',  // contain | cover
        'interval' => 5.0,        // standardintervall för snapshots (sekunder)
        'timeout'  => 8.0,        // timeout mot kameran (sekunder)
    ];
    $cameras = [];

    foreach ($ini as $key => $value) {
        if (!is_array($value)) {
            $settings[strtolower((string)$key)] = $value;
            continue;
        }
        $cam = camview_normalize_camera((string)$key, $value, $settings);
        if ($cam !== null) {
            $cameras[$cam['id']] = $cam;
        }
    }

    $settings['layout']   = in_array($settings['layout'], ['grid', 'auto'], true) ? $settings['layout'] : 'grid';
    $settings['fit']      = in_array($settings['fit'], ['contain', 'cover'], true) ? $settings['fit'] : 'contain';
    $settings['interval'] = max(0.5, (float)$settings['interval']);
    $settings['timeout']  = max(1.0, (float)$settings['timeout']);

    return $cache = ['settings' => $settings, 'cameras' => $cameras];
}

function camview_bool(mixed $v, bool $default): bool
{
    if ($v === null || $v === '') {
        return $default;
    }
    return in_array(strtolower((string)$v), ['1', 'true', 'yes', 'on', 'ja'], true);
}

/**
 * @param array<string, string> $c
 * @param array<string, mixed>  $settings
 * @return array<string, mixed>|null
 */
function camview_normalize_camera(string $section, array $c, array $settings): ?array
{
    $c = array_change_key_case($c, CASE_LOWER);

    if (!camview_bool($c['enabled'] ?? null, true)) {
        return null;
    }

    $id = strtolower(preg_replace('/[^A-Za-z0-9_-]+/', '-', $section) ?? '');
    $id = trim($id, '-');
    if ($id === '') {
        throw new ConfigError("Ogiltigt kamera-id: [$section]");
    }

    $rawUrl = trim($c['url'] ?? '');
    if ($rawUrl === '') {
        throw new ConfigError("Kamera [$section] saknar url");
    }
    $parts = parse_url($rawUrl);
    if ($parts === false || !isset($parts['scheme'], $parts['host'])
        || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
        throw new ConfigError("Kamera [$section] har en ogiltig url (endast http/https stöds)");
    }

    // Inloggning: explicita fält vinner, annars från URL:en (http://user:pass@host/…)
    $user = $c['username'] ?? (isset($parts['user']) ? rawurldecode($parts['user']) : null);
    $pass = $c['password'] ?? (isset($parts['pass']) ? rawurldecode($parts['pass']) : null);

    $type = strtolower(trim($c['type'] ?? 'snapshot'));
    $type = match ($type) {
        'snapshot', 'jpg', 'jpeg', 'image', 'still' => 'snapshot',
        'mjpeg', 'mjpg', 'stream', 'mjpeg-stream'   => 'mjpeg',
        default => throw new ConfigError("Kamera [$section]: okänd typ '$type' (använd snapshot eller mjpeg)"),
    };

    $auth = strtolower(trim($c['auth'] ?? 'basic'));
    if (!in_array($auth, ['basic', 'digest', 'any'], true)) {
        throw new ConfigError("Kamera [$section]: okänd auth '$auth' (basic, digest eller any)");
    }

    $grid = strtolower(trim($c['grid'] ?? 'live'));
    $fit  = strtolower(trim($c['fit'] ?? (string)$settings['fit']));

    return [
        'id'       => $id,
        'name'     => trim($c['name'] ?? $section),
        'type'     => $type,
        'url'      => camview_strip_credentials($parts),
        'username' => $user,
        'password' => $pass,
        'auth'     => $auth,
        'interval' => max(0.5, (float)($c['interval'] ?? $settings['interval'])),
        'timeout'  => max(1.0, (float)($c['timeout'] ?? $settings['timeout'])),
        'insecure' => camview_bool($c['insecure'] ?? null, false),
        // MJPEG i rutnätet: live-ström eller enstaka bildrutor med intervall
        'grid'     => in_array($grid, ['live', 'snapshot'], true) ? $grid : 'live',
        'fit'      => in_array($fit, ['contain', 'cover'], true) ? $fit : 'contain',
    ];
}

/** Bygger om URL:en utan user:pass (de skickas separat till curl). */
function camview_strip_credentials(array $p): string
{
    $url = strtolower($p['scheme']) . '://' . $p['host'];
    if (isset($p['port'])) {
        $url .= ':' . $p['port'];
    }
    $url .= $p['path'] ?? '/';
    if (isset($p['query'])) {
        $url .= '?' . $p['query'];
    }
    return $url;
}

/** Fält som är säkra att skicka till webbläsaren (aldrig URL eller lösenord). */
function camview_public_camera(array $cam): array
{
    return [
        'id'       => $cam['id'],
        'name'     => $cam['name'],
        'type'     => $cam['type'],
        'interval' => $cam['interval'],
        'grid'     => $cam['grid'],
        'fit'      => $cam['fit'],
    ];
}

function camview_find_camera(string $id): ?array
{
    return camview_config()['cameras'][$id] ?? null;
}
