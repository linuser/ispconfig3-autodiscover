<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Command line for this extension:
 *   php /usr/local/ispconfig/extensions/autodiscover/install/cli.php install|enable|disable|uninstall|status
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
if(!in_array($action, array('install', 'enable', 'disable', 'uninstall', 'status'), true)) {
	fwrite(STDERR, "Usage: php ".$argv[0]." install|enable|disable|uninstall|status\n");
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
