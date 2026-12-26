<?php

declare(strict_types=1);

/*
 * Some sites answer only to addresses in Ukraine, and the hosting of the bot is abroad.
 * This file lies on a small hosting in Ukraine, the bot asks it over HTTPS:
 *
 *   GET https://relay.example.com/relay.php?url=<encoded address>
 *   X-Relay-Key: <the key>
 *
 * and gets the answer of the site. Only the sites below are allowed, so it is no open proxy.
 * It is copied there by hand, together with relay-config.php, and needs nothing but PHP.
 */

const RELAY_ALLOWED_HOSTS = ['flatfy.ua', 'www.olx.ua'];

const RELAY_TIMEOUT_SECONDS = 12;

/**
 * Why the request is refused.
 *
 * @return array{int, string}|null a status and a message, null when it may go on
 */
function relay_refusal(string $method, string $key, string $url, string $secret): ?array
{
    if ($method !== 'GET') {
        return [405, 'only GET'];
    }

    // An empty key in the config must not open the relay to everybody
    if (strlen($secret) < 32 || ! hash_equals($secret, $key)) {
        return [403, 'wrong key'];
    }

    $parts = parse_url($url);
    if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])) {
        return [400, 'url must be an https address'];
    }

    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
        return [400, 'url must not have a login or a port'];
    }

    if (! in_array(strtolower($parts['host']), RELAY_ALLOWED_HOSTS, true)) {
        return [400, 'this site is not allowed'];
    }

    return null;
}

function relay_secret(): string
{
    foreach ([dirname(__DIR__).'/relay-config.php', __DIR__.'/relay-config.php'] as $path) {
        if (is_file($path)) {
            $config = require $path;

            return is_array($config) ? (string) ($config['key'] ?? '') : '';
        }
    }

    return '';
}

function relay_respond(int $status, string $type, string $body): void
{
    http_response_code($status);
    header("Content-Type: {$type}");
    header('Cache-Control: no-store');
    echo $body;
}

function relay_run(): void
{
    $url = (string) ($_GET['url'] ?? '');
    $refusal = relay_refusal($_SERVER['REQUEST_METHOD'] ?? 'GET', (string) ($_SERVER['HTTP_X_RELAY_KEY'] ?? ''), $url, relay_secret());
    if ($refusal !== null) {
        relay_respond($refusal[0], 'text/plain', "Relay: {$refusal[1]}");

        return;
    }

    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        // A redirect could lead to a site that is not allowed
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => RELAY_TIMEOUT_SECONDS,
        CURLOPT_ENCODING => '',
        // OLX refuses HTTP/1.1 from PHP
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
        CURLOPT_USERAGENT => (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'relay'),
        CURLOPT_HTTPHEADER => ['Accept: '.($_SERVER['HTTP_ACCEPT'] ?? 'application/json')],
    ]);
    $body = curl_exec($curl);

    is_string($body)
        ? relay_respond(curl_getinfo($curl, CURLINFO_RESPONSE_CODE), curl_getinfo($curl, CURLINFO_CONTENT_TYPE) ?: 'application/octet-stream', $body)
        : relay_respond(502, 'text/plain', 'Relay: '.curl_error($curl));
}

// The tests only take the functions
if (! defined('RELAY_IN_TESTS')) {
    relay_run();
}
