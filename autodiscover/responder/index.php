<?php

declare(strict_types=1);

// Front controller; nginx routes every autodiscover/autoconfig URL here.

require __DIR__ . '/lib/Lookup.php';
require __DIR__ . '/lib/Responder.php';

use Autodiscover\{CachedLookup, RemoteApiLookup, Responder};

$cfg = require getenv('AUTODISCOVER_CONFIG') ?: '/etc/ispconfig-autodiscover/config.php';

$lookup = new CachedLookup(new RemoteApiLookup($cfg), (int) ($cfg['cache_ttl'] ?? 300), $cfg['cache_dir'] ?? null);
$responder = new Responder($lookup, $cfg);

$res = $responder->handle(
    $_SERVER['REQUEST_METHOD'] ?? 'GET',
    $_SERVER['REQUEST_URI'] ?? '/',
    $_GET,
    (string) file_get_contents('php://input', false, null, 0, 65536),
    strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]),
);

http_response_code($res->status);
header('Content-Type: ' . $res->contentType);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
foreach ($res->headers as $k => $v) {
    header($k . ': ' . $v);
}
echo $res->body;
