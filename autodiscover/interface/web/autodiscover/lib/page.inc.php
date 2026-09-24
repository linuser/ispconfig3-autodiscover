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

/** @return array wordbook of the page */
function autodiscover_page($page) {
	global $app;

	$app->auth->check_module_permissions('autodiscover');
	// getAuthSQL() lets mailbox logins read everything; they have no business here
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
 * SQL condition: rows of $alias (e.g. mail_domain) the logged-in user may read.
 * '1' for admins; clients and resellers get their own and their clients' records.
 */
function autodiscover_scope($alias = '') {
	global $app;

	return $app->auth->is_admin() ? '1' : $app->tform->getAuthSQL('r', $alias);
}

/** Mail domain (also an alias domain, which is a mail domain of its own) the user may see. */
function autodiscover_own_domain($domain) {
	global $app;

	return (bool)$app->db->queryOneRecord('SELECT domain_id FROM mail_domain WHERE domain = ? AND '.autodiscover_scope(), strtolower($domain));
}

/**
 * curl options for requests to the own vhost: a self-signed panel certificate pinned by the
 * installer is trusted in addition to the system CAs (the vhost may use the panel certificate).
 */
function autodiscover_curl_tls() {
	$pin = '/etc/ispconfig-autodiscover/api-ca.crt';
	return is_readable($pin) ? array(CURLOPT_CAINFO => $pin, CURLOPT_CAPATH => '/etc/ssl/certs') : array();
}

/** Escaping for template values. */
function autodiscover_h($s) {
	global $app;
	return $app->functions->htmlentities((string)$s);
}

/**
 * Written by the installer; the panel cannot read config.php (it holds the API password).
 * @return array public_host, mail_hosts, ports, autoconfig_tls, profile_signing
 */
function autodiscover_public() {
	$public = json_decode((string)@file_get_contents('/etc/ispconfig-autodiscover/public.json'), true);
	if(!is_array($public)) $public = array();
	return array(
		'public_host' => isset($public['public_host']) ? (string)$public['public_host'] : '',
		'mail_hosts' => isset($public['mail_hosts']) && is_array($public['mail_hosts']) ? $public['mail_hosts'] : array(),
		'ports' => isset($public['ports']) && is_array($public['ports']) ? $public['ports'] : array(),
		'autoconfig_tls' => isset($public['autoconfig_tls']) && is_array($public['autoconfig_tls']) ? $public['autoconfig_tls'] : array(),
		'profile_signing' => isset($public['profile_signing']) && is_array($public['profile_signing']) ? $public['profile_signing'] : array(),
	);
}
