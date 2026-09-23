<?php

declare(strict_types=1);

// Front controller; nginx routes every autodiscover/autoconfig URL here.

require __DIR__ . '/lib/Lookup.php';
require __DIR__ . '/lib/Responder.php';

use Autodiscover\{CachedLookup, RemoteApiLookup, Responder, Store};

$cfg = require getenv('AUTODISCOVER_CONFIG') ?: '/etc/ispconfig-autodiscover/config.php';

$store = new Store($cfg['cache_dir'] ?? null);
$lookup = new RemoteApiLookup($cfg, $store);
// Custom login names are per mailbox, the cache works per domain
if (empty($cfg['expose_custom_login'])) {
    $lookup = new CachedLookup($lookup, $store, (int) ($cfg['cache_ttl'] ?? 300));
}
$responder = new Responder($lookup, $cfg);

$res = $responder->handle(
    $_SERVER['REQUEST_METHOD'] ?? 'GET',
    $_SERVER['REQUEST_URI'] ?? '/',
    $_GET,
    (string) file_get_contents('php://input', false, null, 0, 65536),
    strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]),
    ($_SERVER['HTTPS'] ?? '') !== '' && strtolower($_SERVER['HTTPS']) !== 'off',
);

http_response_code($res->status);
header('Content-Type: ' . $res->contentType);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
// Lets the panel's preview tell our answers from those of another vhost
header('X-Autodiscover: responder');
foreach ($res->headers as $k => $v) {
    header($k . ': ' . $v);
}
echo $res->body;
