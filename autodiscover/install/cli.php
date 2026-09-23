<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Command line for this extension:
 *   php /usr/local/ispconfig/extensions/autodiscover/install/cli.php install|enable|disable|uninstall|status|certs|signing
 *
 * signing gets the certificate for signing Apple profiles (only with
 * profile_signing => true in config.php).
 *
 * certs brings the certificate for autoconfig.<domain> in line with the mail
 * domains (only with autoconfig_tls => true in config.php) and rewrites the vhost.
 *
 * install runs the same steps as an installation from the repository
 * (installer install(), install SQL, master grants, enable()); it can be
 * repeated, e.g. after copying a new version.
 *
 * "ispc extension enable|disable|uninstall" only accepts extensions listed in the
 * official ISPConfig repository. This calls the same installer methods without
 * that check.
 */

if(PHP_SAPI !== 'cli') exit(1);
if(posix_getuid() != 0) {
	fwrite(STDERR, "This command must be run as root user\n");
	exit(1);
}

$name = 'autodiscover';
$action = isset($argv[1]) ? $argv[1] : '';
if(!in_array($action, array('install', 'enable', 'disable', 'uninstall', 'status', 'certs', 'signing'), true)) {
	fwrite(STDERR, "Usage: php ".$argv[0]." install|enable|disable|uninstall|status|certs|signing\n");
	exit(1);
}

// Same bootstrap as /usr/local/ispconfig/server/cli/ispc.php
chdir('/usr/local/ispconfig/server/cli');
require '../lib/config.inc.php';
require '../lib/app.inc.php';
$app->setCaller('server');
$app->uses('extension_installer');
$app->load('extension_installer_base');

if($action == 'status') {
	foreach($app->extension_installer->scan_extensions() as $ext) {
		if($ext['name'] == $name) {
			echo $name.' '.trim($ext['version']).' '.($ext['active'] ? 'active' : 'inactive')."\n";
			exit(0);
		}
	}
	echo $name." not installed\n";
	exit(1);
}

if($action == 'signing') {
	$cfg = include '/etc/ispconfig-autodiscover/config.php';
	if(empty($cfg['profile_signing'])) {
		echo "profile_signing is off in /etc/ispconfig-autodiscover/config.php\n";
		exit(0);
	}
	require_once '/usr/local/ispconfig/extensions/'.$name.'/install/profile_signing.inc.php';
	$dir = !empty($cfg['signing_dir']) ? $cfg['signing_dir'] : '/etc/ispconfig-autodiscover/signing';
	require_once '/usr/local/ispconfig/extensions/'.$name.'/install/installer.php';
	$res = autodiscover_profile_signing::run($cfg['public_host'], $dir, autodiscover_installer::run_group());
	echo 'profile signing: '.$res['message']."\n";
	if(!$res['ok']) exit(1);
	// update public.json (status on the info page)
	$action = 'enable';
}

if($action == 'certs') {
	$cfg = include '/etc/ispconfig-autodiscover/config.php';
	if(empty($cfg['autoconfig_tls'])) {
		echo "autoconfig_tls is off in /etc/ispconfig-autodiscover/config.php\n";
		exit(0);
	}
	require_once '/usr/local/ispconfig/extensions/'.$name.'/install/autoconfig_tls.inc.php';
	$app->uses('getconf');
	$web = $app->getconf->get_server_config($conf['server_id'], 'web');
	$reload = 'systemctl reload '.($web['server_type'] == 'nginx' ? 'nginx' : 'apache2');
	$db = $app->dbmaster ? $app->dbmaster : $app->db;
	$res = autodiscover_autoconfig_tls::run($db, $cfg['public_host'], '/etc/ispconfig-autodiscover/ssl', $reload);
	echo 'autoconfig certificate: '.$res['message']."\n";
	if(!$res['changed']) exit(strpos($res['message'], 'failed') !== false ? 1 : 0);
	// New names: rewrite the vhost (tested before reload)
	$action = 'enable';
}

$method = $action.'_extension';
$ok = $app->extension_installer->$method($name);
if($action != 'uninstall') $app->extension_installer->scan_extensions();

$errors = $app->extension_installer->getErrors();
if(!$ok || !empty($errors)) {
	foreach($errors as $error) fwrite(STDERR, $error."\n");
	fwrite(STDERR, $action." failed, see /var/log/ispconfig/ispconfig.log\n");
	exit(1);
}
echo 'Extension '.$name.': '.$action." done\n";
