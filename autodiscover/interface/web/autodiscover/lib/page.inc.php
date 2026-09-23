<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Shared start of the panel pages: permission check (admins only), template and
 * wordbook, plus the non-secret settings the installer writes to public.json.
 */

/** @return array wordbook of the page */
function autodiscover_page($page) {
	global $app;

	$app->auth->check_module_permissions('autodiscover');
	if(!$app->auth->is_admin()) die('only allowed for administrators.');

	$app->uses('tpl,getconf');
	$app->tpl->newTemplate('listpage.tpl.htm');
	$app->tpl->setInclude('content_tpl', 'templates/'.$page.'.htm');

	$lng_file = 'lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_'.$page.'.lng';
	if(!is_file($lng_file)) $lng_file = 'lib/lang/en_'.$page.'.lng';
	include $lng_file;
	$app->tpl->setVar($wb);
	return $wb;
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
