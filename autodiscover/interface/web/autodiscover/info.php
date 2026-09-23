<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * About the extension: description, author, status of this installation, endpoints.
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

require_once 'lib/page.inc.php';
$wb = autodiscover_page('info');

$h = 'autodiscover_h';

// About and author
$about = include 'lib/about.conf.php';
$version = trim((string)@file_get_contents('/usr/local/ispconfig/extensions/autodiscover/version'));
$app->tpl->setVar(array(
	'version' => $h($version != '' ? $version : '?'),
	'author' => $h($about['author']),
	'email' => $h($about['email']),
	// Only http(s) links; the value ends up in an href
	'url' => preg_match('#^https?://#i', (string)$about['url']) ? $h($about['url']) : '',
	'license' => $h($about['license']),
));

$public = autodiscover_public();
$public_host = $public['public_host'];
$mail_hosts = array();
foreach($public['mail_hosts'] as $server => $mail) {
	$mail_hosts[] = array('server' => $h($server), 'mail' => $h($mail));
}
$web = $app->getconf->get_server_config($conf['server_id'], 'web');
if(isset($web['server_type']) && $web['server_type'] == 'nginx') {
	$vhost = $web['nginx_vhost_conf_enabled_dir'].'/999-ispconfig-autodiscover.vhost';
} else {
	$vhost = (isset($web['vhost_conf_enabled_dir']) ? $web['vhost_conf_enabled_dir'] : '/etc/apache2/sites-enabled').'/000-ispconfig-autodiscover.vhost';
}
$app->tpl->setVar(array(
	'configured' => $public_host != '' ? 1 : 0,
	'public_host' => $h($public_host),
	'webserver' => $h(isset($web['server_type']) ? $web['server_type'] : ''),
	'vhost' => $h($vhost),
	'vhost_active' => is_link($vhost) || is_file($vhost) ? 1 : 0,
	'ispconfig_version' => $h(ISPC_APP_VERSION),
));
$app->tpl->setLoop('mail_hosts', $mail_hosts);

// Signing of Apple profiles (cli.php signing)
$signing = $public['profile_signing'];
$app->tpl->setVar(array(
	'signing_enabled' => !empty($signing['enabled']) ? 1 : 0,
	'signing_subject' => isset($signing['subject']) ? $h($signing['subject']) : '',
	'signing_expires' => isset($signing['expires']) ? $h($signing['expires']) : '',
));

// Certificate for autoconfig.<domain> (cli.php certs)
$tls = $public['autoconfig_tls'];
$app->tpl->setVar(array(
	'tls_enabled' => !empty($tls['enabled']) ? 1 : 0,
	'tls_count' => isset($tls['names']) ? count($tls['names']) : 0,
	'tls_names' => isset($tls['names']) ? $h(implode(', ', $tls['names'])) : '',
	'tls_expires' => isset($tls['expires']) ? $h($tls['expires']) : '',
));

// Values for setting up Outlook by hand (current Outlook versions ignore autodiscover for IMAP)
$server_cfg = $app->getconf->get_server_config($conf['server_id'], 'server');
$manual_host = $server_cfg['hostname'];
if(isset($public['mail_hosts'][$manual_host])) $manual_host = $public['mail_hosts'][$manual_host];
$ports = $public['ports'];
$app->tpl->setVar(array(
	'manual_host' => $h($manual_host),
	'port_imaps' => (int)(isset($ports['imaps']) ? $ports['imaps'] : 993),
	'port_submissions' => (int)(isset($ports['submissions']) ? $ports['submissions'] : 465),
	'port_submission' => (int)(isset($ports['submission']) ? $ports['submission'] : 587),
));

// Does the responder really answer? Another vhost (a website, a file in conf.d)
// can claim the same host name and win, then the vhost file alone says nothing.
if($public_host != '') {
	$probes = array(
		'http' => array('http://autoconfig.invalid/mail/config-v1.1.xml', 'autoconfig.invalid:80:127.0.0.1'),
		'https' => array('https://'.$public_host.'/autodiscover/autodiscover.json', $public_host.':443:127.0.0.1'),
	);
	foreach($probes as $scheme => $p) {
		$ours = false;
		$ch = curl_init($p[0]);
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_RESOLVE => array($p[1]),
			CURLOPT_HEADERFUNCTION => function($ch, $line) use (&$ours) {
				if(stripos($line, 'X-Autodiscover: responder') === 0) $ours = true;
				return strlen($line);
			},
		) + autodiscover_curl_tls());
		curl_exec($ch);
		// A certificate problem is no foreign vhost: show it as such
		$tls_error = in_array(curl_errno($ch), array(35, 51, 58, 60, 77, 83, 90, 91), true) ? curl_error($ch) : '';
		curl_close($ch);
		$app->tpl->setVar('probe_'.$scheme, $ours ? 1 : 0);
		$app->tpl->setVar('probe_'.$scheme.'_tls', autodiscover_h($tls_error));
	}
}

$app->tpl_defaults();
$app->tpl->pparse();
