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

// Server internals below (check, other servers, probes) only for admins
$admin = $app->auth->is_admin();

// Compatibility check: run as root by cli.php (install, daily cron), only shown here
$chk = $admin ? json_decode((string)@file_get_contents('/etc/ispconfig-autodiscover/check.json'), true) : null;
if(is_array($chk) && isset($chk['results']) && is_array($chk['results'])) {
	$items = array();
	$ok = 0;
	foreach($chk['results'] as $r) {
		if(!is_array($r) || !isset($r['level'], $r['msg'])) continue;
		if($r['level'] == 'ok') {
			$ok++;
			continue;
		}
		$items[] = array('class' => $r['level'] == 'fail' ? 'danger' : 'warning', 'level' => $h(strtoupper($r['level'])), 'msg' => $h($r['msg']));
	}
	$worst = isset($chk['worst']) ? $chk['worst'] : 'ok';
	$app->tpl->setVar(array(
		'check_done' => 1,
		'check_time' => $h(date('Y-m-d H:i', (int)$chk['time'])),
		'check_class' => $worst == 'fail' ? 'danger' : ($worst == 'warn' ? 'warning' : 'success'),
		'check_state_txt' => $h($wb['check_'.(in_array($worst, array('ok', 'warn', 'fail'), true) ? $worst : 'ok').'_txt']),
		'check_ok' => $ok,
		'check_tested' => $h(isset($chk['tested']) ? $chk['tested'] : ''),
	));
	$app->tpl->setLoop('check_items', $items);
}

// Multiserver: which other web servers took over their API credentials from this master
require_once 'lib/servers.inc.php';
$servers = array();
$others = !$admin ? array() : $app->db->queryAllRecords("SELECT server_id, server_name FROM server WHERE web_server = 1 AND active = 1 AND server_id != ? ORDER BY server_name", $conf['server_id']);
if(!empty($others)) {
	$has_table = $app->db->queryOneRecord("SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'autodiscover_provision'");
	foreach($others as $srv) {
		$user = 'autodiscover_s'.(int)$srv['server_id'];
		$rec = $app->db->queryOneRecord('SELECT remote_ips FROM remote_user WHERE remote_username = ?', $user);
		$row = !empty($has_table['n']) ? $app->db->queryOneRecord('SELECT api_password, created, picked_up FROM autodiscover_provision WHERE server_id = ?', $srv['server_id']) : false;
		$state = autodiscover_server_state($row, (bool)$rec);
		$servers[] = array(
			'name' => $h($srv['server_name']),
			'user' => $rec ? $h($user) : '',
			'ips' => $rec ? $h(str_replace(',', ', ', $rec['remote_ips'])) : '',
			'state_txt' => $h($wb['server_state_'.$state.'_txt']),
			'state_class' => in_array($state, array('taken', 'manual')) ? 'success' : ($state == 'waiting' || $state == 'requested' ? 'warning' : 'danger'),
			'since' => $row && $state == 'taken' ? date('Y-m-d H:i', (int)$row['picked_up']) : ($row && $state == 'waiting' ? date('Y-m-d H:i', (int)$row['created']) : ''),
			'hint' => $h($wb['server_hint_'.$state.'_txt']),
		);
	}
	$app->tpl->setVar('servers_no_table', empty($has_table['n']) ? 1 : 0);
}
$app->tpl->setLoop('servers', $servers);
$app->tpl->setVar('has_servers', empty($servers) ? 0 : 1);

// Values for setting up Outlook by hand (current Outlook versions ignore autodiscover for IMAP):
// the mail server(s) of the user's domains, not this (panel) server
$manual_hosts = array();
foreach((array)$app->db->queryAllRecords("SELECT DISTINCT server_id FROM mail_domain WHERE active = 'y' AND ".autodiscover_scope()) as $r) {
	$srv = $app->getconf->get_server_config($r['server_id'], 'server');
	$hn = isset($srv['hostname']) ? $srv['hostname'] : '';
	if($hn !== '') $manual_hosts[] = isset($public['mail_hosts'][$hn]) ? $public['mail_hosts'][$hn] : $hn;
}
if(empty($manual_hosts)) {
	$server_cfg = $app->getconf->get_server_config($conf['server_id'], 'server');
	$manual_hosts[] = isset($public['mail_hosts'][$server_cfg['hostname']]) ? $public['mail_hosts'][$server_cfg['hostname']] : $server_cfg['hostname'];
}
$manual_host = implode(' / ', array_values(array_unique($manual_hosts)));
$ports = $public['ports'];
$app->tpl->setVar(array(
	'manual_host' => $h($manual_host),
	'port_imaps' => (int)(isset($ports['imaps']) ? $ports['imaps'] : 993),
	'port_submissions' => (int)(isset($ports['submissions']) ? $ports['submissions'] : 465),
	'port_submission' => (int)(isset($ports['submission']) ? $ports['submission'] : 587),
));

// Does the responder really answer? Another vhost (a website, a file in conf.d)
// can claim the same host name and win, then the vhost file alone says nothing.
if($public_host != '' && $admin) {
	$probes = array(
		'http' => array('http://autoconfig.invalid/mail/config-v1.1.xml', 'autoconfig.invalid:80:127.0.0.1'),
		'https' => array('https://'.$public_host.'/autodiscover/autodiscover.json', $public_host.':443:127.0.0.1'),
	);
	foreach($probes as $scheme => $p) {
		$ours = false;
		list($ch) = autodiscover_curl_run(array(
			CURLOPT_URL => $p[0], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_RESOLVE => array($p[1]),
			CURLOPT_HEADERFUNCTION => function($ch, $line) use (&$ours) {
				if(stripos($line, 'X-Autodiscover: responder') === 0) $ours = true;
				return strlen($line);
			},
		));
		// A certificate problem is no foreign vhost: show it as such
		$tls_error = in_array(curl_errno($ch), array(35, 51, 58, 60, 77, 83, 90, 91), true) ? curl_error($ch) : '';
		$app->tpl->setVar('probe_'.$scheme, $ours ? 1 : 0);
		$app->tpl->setVar('probe_'.$scheme.'_tls', autodiscover_h($tls_error));
	}
}

$app->tpl_defaults();
$app->tpl->pparse();
