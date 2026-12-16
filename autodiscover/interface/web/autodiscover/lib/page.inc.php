<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Shared start of the panel pages: permission check, template and wordbook, plus
 * the non-secret settings the installer writes to public.json.
 *
 * Admins see everything. Clients and resellers with the module see only their own
 * mail domains (ISPConfig's getAuthSQL, like the core mail pages) and no server
 * internals. Mailbox logins to the panel never get in.
 */

/** /etc/ispconfig-autodiscover, or what AUTODISCOVER_CONF_DIR says (the rendering tests). */
function autodiscover_conf_dir() {
	$d = getenv('AUTODISCOVER_CONF_DIR');
	return $d !== false && $d !== '' ? rtrim($d, '/') : '/etc/ispconfig-autodiscover';
}

/** @return array wordbook of the page */
function autodiscover_page($page) {
	global $app;

	$app->auth->check_module_permissions('autodiscover');
	// mailbox logins (mailuser) have no business on these pages at all
	if(!empty($_SESSION['s']['user']['mailuser_id'])) die('not allowed.');

	$app->uses('tpl,getconf,tform');
	$app->tpl->newTemplate('listpage.tpl.htm');
	$app->tpl->setInclude('content_tpl', 'templates/'.$page.'.htm');

	$lng_file = 'lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_'.$page.'.lng';
	if(!is_file($lng_file)) $lng_file = 'lib/lang/en_'.$page.'.lng';
	include $lng_file;
	$app->tpl->setVar($wb);
	$app->tpl->setVar('is_admin', $app->auth->is_admin() ? 1 : 0);
	return $wb;
}

/**
 * SQL condition: rows of $table (name or alias in the query) the logged-in user may read.
 * '1' for admins; clients and resellers get their own and their clients' records.
 */
function autodiscover_scope($table = '') {
	global $app;

	return $app->auth->is_admin() ? '1' : $app->tform->getAuthSQL('r', $table);
}

/** Mail domain the user may see. */
function autodiscover_own_domain($domain) {
	global $app;

	return (bool)$app->db->queryOneRecord('SELECT domain_id FROM mail_domain WHERE domain = ? AND '.autodiscover_scope(), strtolower($domain));
}

/**
 * Name clients use for the mail server $server_id: its hostname, or the name the mail
 * certificate is issued for (mail_hosts from public.json). '' when it has no hostname.
 */
function autodiscover_mail_host($server_id, $mail_hosts) {
	global $app;

	$server = $app->getconf->get_server_config($server_id, 'server');
	if(!isset($server['hostname']) || $server['hostname'] === '') return '';
	return isset($mail_hosts[$server['hostname']]) ? $mail_hosts[$server['hostname']] : $server['hostname'];
}

/** curl error numbers of a failed TLS handshake or certificate check. */
function autodiscover_is_tls_error($errno) {
	return in_array($errno, array(35, 51, 58, 60, 77, 83, 90, 91), true);
}

/**
 * Runs a request to the own vhost. A self-signed panel certificate pinned by the installer
 * (api-ca.crt) is tried first, as the vhost may use it; fails that on TLS, once more with the
 * system CAs (the panel may have a trusted certificate by now). Same as the responder does.
 * @return array{0: CurlHandle, 1: string|false} handle (for curl_getinfo/errno, close it) and body
 */
function autodiscover_curl_run($opts) {
	$pin = autodiscover_conf_dir().'/api-ca.crt';
	$ch = curl_init();
	// a dead local port must not eat the panel's request time: 2 s to connect, caller sets the total
	$opts += array(CURLOPT_CONNECTTIMEOUT => 2);
	curl_setopt_array($ch, $opts + (is_readable($pin) ? array(CURLOPT_CAINFO => $pin) : array()));
	$body = curl_exec($ch);
	if($body === false && is_readable($pin) && autodiscover_is_tls_error(curl_errno($ch))) {
		curl_reset($ch);
		curl_setopt_array($ch, $opts);
		$body = curl_exec($ch);
	}
	return array($ch, $body);
}

/** Escaping for template values. */
function autodiscover_h($s) {
	global $app;
	return $app->functions->htmlentities((string)$s);
}

/**
 * Written by the installer; the panel cannot read config.php (it holds the API password).
 * @return array public_host, mail_hosts, ports, autoconfig_tls, autodiscover_tls, profile_signing, version
 */
function autodiscover_public() {
	$public = json_decode((string)@file_get_contents(autodiscover_conf_dir().'/public.json'), true);
	if(!is_array($public)) $public = array();
	return array(
		'public_host' => isset($public['public_host']) ? (string)$public['public_host'] : '',
		'mail_hosts' => isset($public['mail_hosts']) && is_array($public['mail_hosts']) ? $public['mail_hosts'] : array(),
		'ports' => isset($public['ports']) && is_array($public['ports']) ? $public['ports'] : array(),
		'autoconfig_tls' => isset($public['autoconfig_tls']) && is_array($public['autoconfig_tls']) ? $public['autoconfig_tls'] : array(),
		'autodiscover_tls' => !empty($public['autodiscover_tls']),
		'profile_signing' => isset($public['profile_signing']) && is_array($public['profile_signing']) ? $public['profile_signing'] : array(),
		'version' => isset($public['version']) ? (string)$public['version'] : '',
	);
}

/**
 * The plist inside a signed Apple profile (CMS SignedData, DER, content attached) for the
 * preview; an unsigned profile is returned as it is. '' when no plist is in there.
 */
function autodiscover_unwrap_profile($body) {
	$body = (string)$body;
	if(ltrim($body) === '') return '';
	if(ltrim($body)[0] == '<') return $body;
	// the profile ends with a newline after </plist>; what follows in the DER is a tag byte, never 0x0a
	return preg_match('#<\?xml.*?</plist>\n?#s', $body, $m) ? $m[0] : '';
}
