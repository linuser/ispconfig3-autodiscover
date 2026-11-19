<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

declare(strict_types=1);

// Front controller; the web server (nginx or Apache) routes every autodiscover/autoconfig URL here.

require __DIR__ . '/lib/lookup.inc.php';
require __DIR__ . '/lib/responder.inc.php';
require __DIR__ . '/lib/signer.inc.php';
require __DIR__ . '/lib/ratelimit.inc.php';

$cfg = require getenv('AUTODISCOVER_CONFIG') ?: '/etc/ispconfig-autodiscover/config.php';

$store = new AutodiscoverStore($cfg['cache_dir'] ?? null);
// Only requests without an address are served from the cache (see AutodiscoverCachedLookup)
$lookup = new AutodiscoverCachedLookup(new AutodiscoverRemoteApiLookup($cfg, $store), $store, (int) ($cfg['cache_ttl'] ?? 300));
// Temporary files for signing go to the private cache dir (0700), never to /tmp
$cache_dir = $cfg['cache_dir'] ?? null;
$signer = AutodiscoverSigner::fromConfig($cfg, $cache_dir);
$responder = new AutodiscoverResponder($lookup, $cfg, $signer);

// Before any lookup: too many requests from one address get no answer about mailboxes
$limit = AutodiscoverRateLimit::fromConfig($cfg, $store);
if ($limit === null && !empty($cfg['rate_limit'] ?? [60 => 30])) {
	// wanted but without effect: a line per request until it is fixed
	error_log($store->enabled()
		? 'autodiscover: rate_limit has no valid "window seconds => maximum" pair, limit off'
		: 'autodiscover: rate limit configured but without effect: no usable cache_dir (must exist, belong to the PHP user, mode 0700)');
}
$wait = $limit ? $limit->hit((string) ($_SERVER['REMOTE_ADDR'] ?? '')) : 0;
$res = $wait > 0
	? new AutodiscoverResponse(429, 'text/plain; charset=utf-8', "Too many requests\n", ['Retry-After' => (string) $wait])
	: $responder->handle(
		$_SERVER['REQUEST_METHOD'] ?? 'GET',
		$_SERVER['REQUEST_URI'] ?? '/',
		$_GET,
		(string) file_get_contents('php://input', false, null, 0, 65536),
		strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]),
		($_SERVER['HTTPS'] ?? '') !== '' && strtolower($_SERVER['HTTPS']) !== 'off',
		(string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''),
		(string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
	);

http_response_code($res->status);
header('Content-Type: ' . $res->content_type);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
// Lets the panel's preview tell our answers from those of another vhost
header('X-Autodiscover: responder');
foreach ($res->headers as $k => $v) {
	header($k . ': ' . $v);
}
echo $res->body;
