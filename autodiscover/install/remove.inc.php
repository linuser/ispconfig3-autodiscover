<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Complete removal ("cli.php purge", after two questions): everything uninstall leaves on purpose
 * (config, remote user, certificates) is removed as well. plan() is pure and
 * tested; it never touches the panel certificate of ISPConfig, even when it
 * was used as certificate for public_host.
 */

require_once __DIR__.'/acme.inc.php';
require_once __DIR__.'/installer.php';
require_once __DIR__.'/lecleanup.inc.php';
// loaded now: the uninstall step removes the extension directory before the table step
require_once __DIR__.'/provision.inc.php';

class autodiscover_remove {

	const ACME = autodiscover_acme::BIN;

	/**
	 * @param array  $cfg       config.php of the extension (may be empty)
	 * @param string $hostname  server hostname from ISPConfig
	 * @param string $conf_dir  autodiscover_installer::CONF_DIR
	 * @param callable $exists  path => bool (file_exists, injectable for tests)
	 * @return array list of steps: array(type, target, extra)
	 */
	public static function plan($cfg, $hostname, $conf_dir, $exists) {
		$steps = array();
		$public_host = isset($cfg['public_host']) ? (string)$cfg['public_host'] : '';

		// TLS certificate of an own public_host (with the server hostname the panel certificate is used)
		if($public_host != '' && $public_host != $hostname && $exists($conf_dir.'/ssl/'.$public_host.'.crt')) {
			$steps[] = array('acme', $public_host, 'ecc');
		}
		// Signing certificate (RSA) for public_host
		// only a signing dir below the config dir is ever deleted (same rule as run())
		$signing_dir = autodiscover_installer::signing_dir($cfg, $conf_dir);
		if($signing_dir === null) $signing_dir = $conf_dir.'/signing';
		if($public_host != '' && $exists($signing_dir.'/profile.crt')) {
			$steps[] = array('acme', $public_host, 'rsa');
		}
		// Certificate for autoconfig.<domain>, keyed in acme.sh by its first name
		if($exists($conf_dir.'/ssl/autoconfig.main')) {
			$steps[] = array('acme', 'autoconfig.main', 'ecc');
		}
		// ISPConfig: the names go off the list of certificates never purged again (enable put them there)
		$protected = autodiscover_le_cleanup::wanted($cfg, $hostname);
		if(!empty($protected)) $steps[] = array('denylist', implode(',', $protected), '');
		$steps[] = array('remote_user', 'autodiscover', '');
		$steps[] = array('modules', 'autodiscover', '');
		$steps[] = array('uninstall', 'autodiscover', '');
		$steps[] = array('table', 'autodiscover_provision', '');
		$steps[] = array('dir', $conf_dir, '');
		if($signing_dir !== $conf_dir.'/signing') $steps[] = array('dir', $signing_dir, '');
		return $steps;
	}

	/** Human-readable line per step. */
	public static function describe($step, $conf_dir) {
		list($type, $target, $extra) = $step;
		switch($type) {
			case 'acme':
				$name = $target == 'autoconfig.main' ? 'autoconfig.<domain> ('.trim((string)@file_get_contents($conf_dir.'/ssl/autoconfig.main')).')' : $target;
				return 'acme.sh: stop renewing and delete the certificate '.$name.' ('.strtoupper($extra).'), if it is installed for this extension only';
			case 'denylist': return 'ISPConfig: take '.str_replace(',', ', ', $target).' off the list of certificates never purged (System > Server Config > Web)';
			case 'remote_user': return 'ISPConfig: delete the remote user "'.$target.'" and its sessions (on the master also those of the other servers, "'.$target.'_s<id>")';
			case 'table': return 'ISPConfig: drop the table '.$target.' (API credentials for the other servers; master only)';
			case 'modules': return 'ISPConfig: remove the module "'.$target.'" from the panel users';
			case 'uninstall': return 'Extension: uninstall (vhost, PHP-FPM pool, user ispautodiscover, responder, cache, cron, panel module, extension dir)';
			case 'dir': return 'Delete '.$target.' (config.php with API password, public.json, certificates)';
		}
		return $type.' '.$target;
	}

	/** acme.sh arguments to forget a certificate; the files in its dir are removed too. */
	public static function acmeRemoveCommand($domain, $type) {
		return escapeshellarg(self::ACME).' --remove -d '.escapeshellarg($domain).($type == 'ecc' ? ' --ecc' : '').' 2>&1';
	}

	/**
	 * Runs the plan. Returns the log lines.
	 * @param object $app ISPConfig server app (db, dbmaster, extension_installer)
	 */
	public static function run($app, $steps, $conf_dir, $master_local, $signing_dir = null) {
		$log = array();
		if($signing_dir === null) $signing_dir = $conf_dir.'/signing';
		foreach($steps as $step) {
			list($type, $target, $extra) = $step;
			switch($type) {
				case 'acme':
					$domain = $target == 'autoconfig.main' ? trim((string)@file_get_contents($conf_dir.'/ssl/autoconfig.main')) : $target;
					if($domain == '' || !is_executable(self::ACME)) break;
					// Only entries installed into our directories: the panel or a website may use the same name
					$owner = autodiscover_acme::ownerOf($domain, $extra == 'ecc', array($conf_dir, $signing_dir));
					if($owner != 'ours') {
						$log[] = $owner == 'foreign' ? 'certificate '.$domain.' ('.$extra.') kept: acme.sh installs it elsewhere'
							: 'certificate '.$domain.' ('.$extra.'): no acme.sh entry, nothing to remove';
						break;
					}
					exec(self::acmeRemoveCommand($domain, $extra));
					$dir = autodiscover_acme::HOME.'/'.$domain.($extra == 'ecc' ? '_ecc' : '');
					if(preg_match('#^/root/\.acme\.sh/[a-z0-9.-]+(_ecc)?$#', $dir) && is_dir($dir)) exec('rm -rf '.escapeshellarg($dir));
					$log[] = 'certificate '.$domain.' ('.$extra.') removed from acme.sh';
					break;
				case 'denylist':
					$r = autodiscover_le_cleanup::release(explode(',', $target));
					if($r === false) $log[] = 'list of certificates never purged not changed: server settings not readable';
					elseif($r !== null) $log[] = str_replace(',', ', ', $target).' taken off the list of certificates never purged';
					break;
				case 'remote_user':
					if(!$master_local) {
						global $conf;
						$log[] = 'remote user "'.$target.'_s'.(int)$conf['server_id'].'" is on the master server: purge there or delete it in the panel';
						break;
					}
					// own user and those created for the other servers (provision.inc.php)
					$users = $app->dbmaster->queryAllRecords("SELECT remote_userid, remote_username FROM remote_user WHERE remote_username = ? OR remote_username LIKE ?", $target, $target.'\\_s%');
					foreach((array)$users as $rec) {
						$app->dbmaster->query('DELETE FROM remote_session WHERE remote_userid = ?', $rec['remote_userid']);
						$app->dbmaster->query('DELETE FROM remote_user WHERE remote_userid = ?', $rec['remote_userid']);
						$log[] = 'remote user "'.$rec['remote_username'].'" deleted';
					}
					break;
				case 'table':
					if(!$master_local || !preg_match('/^autodiscover_[a-z_]+$/', $target)) break;
					// the ISPConfig database user may not drop tables (see provision.sql)
					global $conf;
					$log[] = autodiscover_provision::dropTable($conf['db_database'])
						? 'table '.$target.' dropped' : 'table '.$target.' kept: no MySQL root access, drop it by hand';
					break;
				case 'modules':
					if(!$master_local) break;
					foreach($app->dbmaster->queryAllRecords("SELECT userid, modules FROM sys_user WHERE FIND_IN_SET(?, modules)", $target) as $u) {
						$mods = array_values(array_diff(explode(',', $u['modules']), array($target)));
						$app->dbmaster->query('UPDATE sys_user SET modules = ? WHERE userid = ?', implode(',', $mods), $u['userid']);
					}
					$log[] = 'module "'.$target.'" removed from the panel users';
					break;
				case 'uninstall':
					if(is_dir('/usr/local/ispconfig/extensions/'.$target)) {
						$app->extension_installer->uninstall_extension($target);
						$app->extension_installer->scan_extensions();
						$log[] = 'extension uninstalled';
					}
					break;
				case 'dir':
					if(preg_match('#^'.preg_quote(autodiscover_installer::CONF_DIR, '#').'(/[a-z0-9_-]+)?$#', $target) && is_dir($target)) {
						exec('rm -rf '.escapeshellarg($target));
						$log[] = $target.' deleted';
					}
					break;
			}
		}
		return $log;
	}
}
