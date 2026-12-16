<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

// Copied to /etc/ispconfig-autodiscover/config.php on install (root plus the responder's pool group, 0640).

return [
	// Host clients reach over HTTPS (Outlook SRV target, Autodiscover v2 URL).
	// Must match the certificate the vhost uses (ISPConfig's panel certificate or an own one).
	'public_host' => 'autodiscover.example.com',

	// ISPConfig remote JSON API. The remote user only needs the function
	// group "Autodiscover functions" (autodiscover_lookup).
	'api_url' => 'https://panel.example.com:8080/remote/json.php',
	'api_user' => 'autodiscover',
	'api_password' => 'change-me',
	'api_verify_tls' => true,
	// Self-signed panel certificate: the installer pins it here (only this certificate is trusted)
	// 'api_ca' => '/etc/ispconfig-autodiscover/api-ca.crt',
	// Reach the panel locally while still validating its certificate name:
	// 'api_resolve' => 'panel.example.com:8080:127.0.0.1',

	// Mail server name for clients, if it differs from the server's hostname in
	// ISPConfig: the name the IMAP/SMTP certificate is issued for.
	// Key: hostname from System > Server Config, value: name in the certificate.
	'mail_hosts' => [
		// 'server1.example.com' => 'mail.example.com',
	],

	'ports' => [
		'imaps' => 993,
		'submissions' => 465,
		'submission' => 587,
	],

	'display_name' => 'E-Mail {domain}',

	// Publish custom login names (System > Mail > "Allow custom login name").
	// Off: clients get the address as user name; with custom logins users then
	// fix it by hand, but the login name is not revealed to anyone who asks.
	'expose_custom_login' => false,

	// Without an own PHP-FPM pool (Apache with mod_fcgid only, or a pool that fails) the
	// responder would have to run in the shared "apps" pool, where phpMyAdmin and Roundcube
	// could read this file (API password). enable stops then; true accepts it (the signing
	// key stays root-only, Apple profiles are delivered unsigned).
	'shared_pool' => false,

	// Clients and resellers get the panel module with "cli.php client-access on", which also puts
	// "autodiscover" into $conf['interface_modules_enabled'] of ISPConfig's interface/lib/config.inc.php
	// so that new clients get it too. An ISPConfig update rewrites that file. true: the daily check puts
	// the entry back by itself (backup + php -l, master only, only while clients have the module);
	// false: the check only warns and you run client-access on again.
	'client_access_auto' => false,

	// Cache for lookups, the API session and the rate limit counters: this directory only
	// (never APCu, whose memory is shared with every other PHP-FPM pool on the server).
	// It must belong to the responder's PHP user (ispautodiscover) with mode 0700, otherwise caching
	// is off. Never point it at a shared directory such as /tmp.
	'cache_dir' => '/var/lib/ispconfig-autodiscover',
	'cache_ttl' => 300,

	// Requests per client address (IPv6: per /64 network), window in seconds => maximum.
	// The responder tells whether a mailbox exists; this keeps anyone from trying out
	// addresses at scale. Over the limit: HTTP 429 with Retry-After. [] turns it off.
	// Needs cache_dir. Behind a reverse proxy all clients share its address.
	'rate_limit' => [60 => 30, 3600 => 300],
	// Never limited: the panel's preview and info page ask from this server itself.
	// An IPv6 entry exempts its whole /64 (the limiter counts per /64).
	'rate_limit_exempt' => ['127.0.0.1', '::1'],

	// HTTPS for autoconfig.<domain>: "cli.php certs" (daily cron) gets one Let's
	// Encrypt certificate for autoconfig.<domain> of all mail domains whose record
	// points to this server. Needs acme.sh in /root/.acme.sh. Thunderbird for
	// Android marks settings as verified only when they come over HTTPS.
	'autoconfig_tls' => false,
	// Outlook on the customer's own name: autodiscover.<domain> joins the shared certificate
	// (same machinery as autoconfig_tls), the DNS page then recommends a CNAME instead of the
	// SRV record. With the SRV redirect to public_host, classic Outlook asks once per profile
	// "Allow this website to configure ... server settings?"; on the own name it does not.
	'autodiscover_tls' => false,
	// Thunderbird autoconfig over plain HTTP (port 80). Off: autoconfig answers only over
	// HTTPS, so autoconfig_tls is needed for Thunderbird. On: legacy mode, anyone on the
	// network path can replace the server names in the answer (the password then goes to
	// the wrong host). Turn it on only knowingly.
	'autoconfig_http' => false,

	// Sign Apple configuration profiles, so iOS/macOS show "Signed by <public_host>"
	// and "Verified". "cli.php signing" gets a Let's Encrypt certificate of its own
	// for public_host (RSA key, separate from the TLS key) via acme.sh.
	'profile_signing' => false,
	'signing_dir' => '/etc/ispconfig-autodiscover/signing',
];
