<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Command line for this extension:
 *   php /usr/local/ispconfig/extensions/autodiscover/install/cli.php install|enable|disable|uninstall|status|certs|signing|purge
 *
 * client-access on|off gives the panel module to all clients and resellers, or
 * takes it away; they see only their own mail domains.
 *
 * check tests what the extension relies on in ISPConfig and on this server (runs
 * before and after install and daily by cron; --quiet prints only problems).
 *
 * install, uninstall and purge first back up ISPConfig and its database to
 * /var/backups/ispconfig-autodiscover (--no-backup skips it). Every step goes to
 * /var/log/ispconfig-autodiscover.log.
 *
 * purge removes everything, also what uninstall keeps on purpose (config with
 * API password, remote user, certificates in acme.sh). It shows what would be
 * removed and asks two questions (type "yes", then the hostname of this server);
 * without a terminal only with --confirm-host=<hostname of this server>.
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
if(!in_array($action, array('install', 'enable', 'disable', 'uninstall', 'status', 'check', 'certs', 'signing', 'purge', 'client-access'), true)) {
	fwrite(STDERR, "Usage: php ".$argv[0]." install|enable|disable|uninstall|status|check|certs|signing|purge|client-access on|off [--confirm-host=<hostname>] [--no-backup] [--skip-check] [--quiet]\n");
	exit(1);
}

$no_backup = in_array('--no-backup', $argv, true);
$skip_check = in_array('--skip-check', $argv, true);
$quiet = in_array('--quiet', $argv, true);

// cron.d runs with PATH=/usr/bin:/bin, the tools the installer calls live in /usr/sbin
putenv('PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin');

// Same bootstrap as /usr/local/ispconfig/server/cli/ispc.php
chdir('/usr/local/ispconfig/server/cli');
require '../lib/config.inc.php';
require '../lib/app.inc.php';
$app->setCaller('server');
$app->uses('extension_installer');
$app->load('extension_installer_base');
require_once '/usr/local/ispconfig/extensions/'.$name.'/install/journal.inc.php';
require_once '/usr/local/ispconfig/extensions/'.$name.'/install/backup.inc.php';
autodiscover_journal::$action = $action;
require_once '/usr/local/ispconfig/extensions/'.$name.'/install/installer.php';
require_once '/usr/local/ispconfig/extensions/'.$name.'/install/check.inc.php';

/** Compatibility check; saved for the info page. Returns the worst level. */
$check = function($print_quiet) {
	$results = autodiscover_check::run();
	autodiscover_check::save($results);
	$worst = autodiscover_check::worst($results);
	$lines = autodiscover_check::format($results, $print_quiet);
	if($lines != '') echo "Compatibility check:\n".$lines;
	foreach($results as $r) {
		if($r['level'] != 'ok') autodiscover_journal::write('check '.strtoupper($r['level']).': '.$r['msg']);
	}
	autodiscover_journal::write('check: '.$worst);
	return $worst;
};

// Panel module for all clients and resellers (they see only their own mail domains)
if($action == 'client-access') {
	$mode = isset($argv[2]) ? $argv[2] : '';
	if(!in_array($mode, array('on', 'off'), true)) {
		fwrite(STDERR, "Usage: php ".$argv[0]." client-access on|off\n");
		exit(1);
	}
	if(!autodiscover_installer::is_master_db_local($conf)) {
		fwrite(STDERR, "Run this on the master server (panel users live in its database).\n");
		exit(1);
	}
	$changed = 0;
	foreach((array)$app->db->queryAllRecords("SELECT userid, username, modules FROM sys_user WHERE typ = 'user'") as $u) {
		$mods = array_values(array_filter(explode(',', (string)$u['modules']), 'strlen'));
		$has = in_array($name, $mods, true);
		if($mode == 'on' && !$has) $mods[] = $name;
		elseif($mode == 'off' && $has) $mods = array_values(array_diff($mods, array($name)));
		else continue;
		$app->db->query('UPDATE sys_user SET modules = ? WHERE userid = ?', implode(',', $mods), $u['userid']);
		$changed++;
	}
	$msg = 'client access '.$mode.': module '.($mode == 'on' ? 'added for' : 'removed from').' '.$changed.' client/reseller login(s)';
	autodiscover_journal::write($msg);
	echo $msg."\n";
	if($mode == 'on') echo "They see it after their next login.\n";
	// New clients take their modules from interface/lib/config.inc.php; ISPConfig's updater rewrites
	// that file, so this command (and only this command, never the cron) puts the entry back
	$r = autodiscover_check::setModuleForNewClients($mode == 'on');
	if($r['changed'] || !$r['ok']) autodiscover_journal::write(($r['ok'] ? '' : 'ERROR: ').$r['msg']);
	fwrite($r['ok'] ? STDOUT : STDERR, $r['msg']."\n");
	exit($r['ok'] ? 0 : 1);
}

if($action == 'check') {
	// keeps a pinned self-signed panel certificate current (the only thing the daily run changes)
	$msg = autodiscover_check::syncPin();
	if($msg != '') {
		autodiscover_journal::write($msg);
		if(!$quiet) echo $msg."\n";
	}
	// opt-in: put the entry for new clients back after an ISPConfig update rewrote config.inc.php
	$cfg = is_file('/etc/ispconfig-autodiscover/config.php') ? include '/etc/ispconfig-autodiscover/config.php' : array();
	if(!empty($cfg['client_access_auto']) && autodiscover_installer::is_master_db_local($conf)
		&& $app->db->queryOneRecord("SELECT userid FROM sys_user WHERE typ = 'user' AND FIND_IN_SET('autodiscover', modules)")) {
		$r = autodiscover_check::setModuleForNewClients(true);
		if($r['changed'] || !$r['ok']) {
			autodiscover_journal::write(($r['ok'] ? 'client_access_auto: ' : 'ERROR client_access_auto: ').$r['msg']);
			if(!$quiet) echo $r['msg']."\n";
		}
	}
	exit($check($quiet) == 'fail' ? 1 : 0);
}

/** Backup before changes; stops the command if it fails (--no-backup skips it). */
$backup = function() use ($no_backup, $conf) {
	if($no_backup) {
		autodiscover_journal::write('backup skipped (--no-backup)');
		return;
	}
	echo "Backup of ISPConfig and its database ...\n";
	$res = autodiscover_backup::run($conf);
	autodiscover_journal::write(($res['ok'] ? '' : 'ERROR: ').$res['message']);
	echo ($res['ok'] ? '' : 'Backup failed: ').$res['message']."\n";
	if(!$res['ok']) {
		fwrite(STDERR, "Nothing changed. Fix it or run again with --no-backup.\n");
		exit(1);
	}
};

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

if($action == 'purge') {
	$conf_dir = '/etc/ispconfig-autodiscover';
	$cfg = is_file($conf_dir.'/config.php') ? include $conf_dir.'/config.php' : array();
	require_once '/usr/local/ispconfig/extensions/'.$name.'/install/remove.inc.php';
	$app->uses('getconf');
	$server = $app->getconf->get_server_config($conf['server_id'], 'server');
	$steps = autodiscover_remove::plan($cfg, $server['hostname'], $conf_dir, 'file_exists');

	echo "Removes the autodiscover extension completely:\n";
	foreach($steps as $step) echo '  - '.autodiscover_remove::describe($step, $conf_dir)."\n";
	echo "Not removed: DNS records at the DNS provider (_autodiscover._tcp, autoconfig, SRV) - delete them there.\n";
	// Two questions, so it does not happen by accident (or on the wrong server)
	$hostname = $server['hostname'];
	$confirm_host = null;
	foreach($argv as $arg) {
		if(strpos($arg, '--confirm-host=') === 0) $confirm_host = substr($arg, strlen('--confirm-host='));
	}
	if($confirm_host !== null) {
		if($confirm_host !== $hostname) {
			fwrite(STDERR, "\n--confirm-host does not match the hostname of this server (".$hostname."). Nothing changed.\n");
			exit(1);
		}
	} else {
		if(!function_exists('posix_isatty') || !posix_isatty(STDIN)) {
			fwrite(STDERR, "\nNeeds a terminal for the two questions (or --confirm-host=<hostname>). Nothing changed.\n");
			exit(1);
		}
		echo "\nQuestion 1/2: Remove all of this? Type 'yes': ";
		if(trim((string)fgets(STDIN)) !== 'yes') {
			echo "Nothing changed.\n";
			exit(1);
		}
		echo "Question 2/2: Type the hostname of this server (".$hostname.") to confirm: ";
		if(trim((string)fgets(STDIN)) !== $hostname) {
			echo "Hostname does not match. Nothing changed.\n";
			exit(1);
		}
	}
	$backup();
	autodiscover_journal::write('purge confirmed');
	$master_local = autodiscover_installer::is_master_db_local($conf);
	foreach(autodiscover_remove::run($app, $steps, $conf_dir, $master_local, !empty($cfg['signing_dir']) ? $cfg['signing_dir'] : null) as $line) {
		autodiscover_journal::write($line);
		echo 'done: '.$line."\n";
	}
	$errors = $app->extension_installer->getErrors();
	foreach($errors as $error) fwrite(STDERR, $error."\n");
	exit(empty($errors) ? 0 : 1);
}

if($action == 'signing') {
	if(!is_file('/etc/ispconfig-autodiscover/config.php')) {
		fwrite(STDERR, "/etc/ispconfig-autodiscover/config.php missing: run install first\n");
		exit(1);
	}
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
	if(!is_file('/etc/ispconfig-autodiscover/config.php')) {
		fwrite(STDERR, "/etc/ispconfig-autodiscover/config.php missing: run install first\n");
		exit(1);
	}
	$cfg = include '/etc/ispconfig-autodiscover/config.php';
	if(empty($cfg['autoconfig_tls'])) {
		echo "autoconfig_tls is off in /etc/ispconfig-autodiscover/config.php\n";
		exit(0);
	}
	require_once '/usr/local/ispconfig/extensions/'.$name.'/install/autoconfig_tls.inc.php';
	$app->uses('getconf');
	$web = $app->getconf->get_server_config($conf['server_id'], 'web');
	// Debian/Ubuntu: apache2, AlmaLinux/RHEL: httpd
	$reload = 'systemctl reload '.($web['server_type'] == 'nginx' ? 'nginx' : (is_dir('/etc/apache2') ? 'apache2' : 'httpd'));
	$db = $app->dbmaster ? $app->dbmaster : $app->db;
	$res = autodiscover_autoconfig_tls::run($db, $cfg['public_host'], '/etc/ispconfig-autodiscover/ssl', $reload);
	echo 'autoconfig certificate: '.$res['message']."\n";
	$pending = is_file('/etc/ispconfig-autodiscover/ssl/'.autodiscover_autoconfig_tls::PENDING);
	if(!$res['changed'] && !$pending) exit($res['ok'] ? 0 : 1);
	if(!$res['changed']) echo "vhost update from the last certificate is still pending: enabling again\n";
	// New names: rewrite the vhost (tested before reload)
	$action = 'enable';
}

// The files just copied here may belong to whoever copied them: root-only before anything runs from them
if(in_array($action, array('install', 'enable'), true)) {
	foreach(autodiscover_installer::secure_extension_tree('/usr/local/ispconfig/extensions/'.$name) as $line) {
		echo $line."\n";
		autodiscover_journal::write($line);
	}
}
if($action == 'install' && !$skip_check && $check(false) == 'fail') {
	fwrite(STDERR, "Nothing changed: fix the failed checks first (or --skip-check at your own risk).\n");
	exit(1);
}
if($action == 'install' || $action == 'uninstall') $backup();
$version = trim((string)@file_get_contents('/usr/local/ispconfig/extensions/'.$name.'/version'));
autodiscover_journal::write('start, version '.$version);

$method = $action.'_extension';
$ok = $app->extension_installer->$method($name);
if($action != 'uninstall') $app->extension_installer->scan_extensions();

$errors = $app->extension_installer->getErrors();
if(!$ok || !empty($errors)) {
	autodiscover_journal::write('failed: '.implode(' | ', $errors));
	foreach($errors as $error) fwrite(STDERR, $error."\n");
	fwrite(STDERR, $action." failed, see /var/log/ispconfig/ispconfig.log\n");
	exit(1);
}
autodiscover_journal::write('done');
echo 'Extension '.$name.': '.$action." done\n";
// state after the change for the info page; only what needs attention is printed
if($action == 'install' || $action == 'enable') $check(true);
