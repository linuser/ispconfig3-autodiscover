<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Installer of the autodiscover extension. Runs as root on each server
 * through the ISPConfig extension framework (ispc extension ... / panel).
 *
 * enable():  panel module + remote API function, responder in /var/www,
 *            nginx or apache vhost, remote user, config on first run; on the master
 *            also credentials for the other web servers (provision.inc.php)
 * disable(): removes panel files, cron job, vhost link and PHP-FPM pool, keeps config and remote user
 */

require_once __DIR__.'/journal.inc.php';
require_once __DIR__.'/provision.inc.php';

class autodiscover_installer extends extension_installer_base {

	// config.php, public.json, check.json, certificates; uninstall keeps it
	const CONF_DIR = '/etc/ispconfig-autodiscover';
	const CACHE_DIR = '/var/lib/ispconfig-autodiscover';
	const WEB_ROOT = '/var/www/ispconfig-autodiscover';
	// certificate and key of the panel, the vhost's default when public_host is the server hostname
	const PANEL_CERT = '/usr/local/ispconfig/interface/ssl/ispserver.crt';
	const PANEL_KEY = '/usr/local/ispconfig/interface/ssl/ispserver.key';
	const CRON_FILE = '/etc/cron.d/ispconfig-autodiscover';
	// apache: before the website vhosts so ServerAlias autoconfig.* beats a website's
	// *.<domain>, but after Debian's 000-default.conf so that one stays the default vhost.
	// nginx: matching does not depend on order, so sort last and never become default_server.
	const VHOST_APACHE = '000-ispconfig-autodiscover.vhost';
	const VHOST_NGINX = '999-ispconfig-autodiscover.vhost';

	private $conf_dir = self::CONF_DIR;
	private $cache_dir = self::CACHE_DIR;
	private $web_root = self::WEB_ROOT;
	private $remote_user = 'autodiscover';
	// config.php changed under a running pool (credentials from the master): reload it,
	// opcache would serve the old file for a moment and failed logins lock out the IP
	private $reload_pool = false;
	// The responder runs in a PHP-FPM pool of its own, as this user: config.php (API password)
	// and the signing key must not be readable by other apps of the apps pool or by www-data.
	const RUN_USER = 'ispautodiscover';
	const POOL = 'ispconfig-autodiscover';
	// The responder uses PHP 8.1 syntax (readonly properties, match)
	const MIN_PHP = '8.1';
	const LOGROTATE = '/etc/logrotate.d/ispconfig-autodiscover';
	// root-only wrapper the cron jobs call: refuses to run cli.php when the extension files are not root's
	const CRON_WRAPPER = '/usr/local/sbin/ispconfig-autodiscover';
	// cron.d jobs run with PATH=/usr/bin:/bin; nginx, apache2ctl, php-fpm, useradd live in /usr/sbin
	const PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';

	public function install() {
	}

	public function update() {
	}

	public function uninstall() {
		global $app, $conf;

		$app->uses('getconf');
		$web = $app->getconf->get_server_config($conf['server_id'], 'web');
		list($available, $enabled) = $this->vhost_paths($web);
		// vhost away first, then the files it points to: no 502 window
		$reload = is_link($enabled) || is_file($enabled);
		@unlink($enabled);
		@unlink($available);
		if($reload && isset($web['server_type'])) $this->reload_webserver($web['server_type']);
		exec('rm -rf '.escapeshellarg($this->web_root));
		exec('rm -rf '.escapeshellarg($this->cache_dir));
		$this->write_cron(false);
		$this->remove_pool();
		// the GID of the deleted user would be reused by the next system account: nothing stays readable for it
		$this->lock_secrets();
		if(posix_getpwnam(self::RUN_USER)) exec('userdel '.escapeshellarg(self::RUN_USER).' 2>&1');
		@unlink(self::LOGROTATE);
		$this->note('uninstalled: '.$this->web_root.', '.$this->cache_dir.', vhost, PHP-FPM pool and user '.self::RUN_USER.' removed; '.$this->conf_dir.' and remote user kept');
		$app->log('autodiscover: uninstalled; '.$this->conf_dir.' and remote user "'.$this->remote_user.'" were kept', LOGLEVEL_WARN);
	}

	public function enable($name = 'autodiscover') {
		global $app, $conf;

		if(!$app->extension_installer->enable_files($name)) {
			return $this->fail('copying the panel files (file.list) failed');
		}
		$this->note('panel module and remote API function copied into ISPConfig (file.list)');
		// cli.php runs as root from here (cron): nobody but root may own or write these files
		$this->secure_extension_dir();

		$app->uses('getconf');
		$server = $app->getconf->get_server_config($conf['server_id'], 'server');
		$web = $app->getconf->get_server_config($conf['server_id'], 'web');
		$hostname = $server['hostname'];

		// Remote user and first-run config; other servers get their credentials from the master
		$master = $this->is_master_db_local();
		if(!is_file($this->conf_dir.'/config.php')) {
			$password = $master ? $this->ensure_remote_user() : 'change-me';
			$this->write_config($hostname, $password);
			$this->note('first run: '.$this->conf_dir.'/config.php written'.($master ? ', remote user "'.$this->remote_user.'" (only autodiscover_lookup, only localhost) created' : ' (credentials come from the master)'));
		}
		if($master) {
			$this->pin_panel_cert();
			$cfg = include $this->conf_dir.'/config.php';
			$this->provision_servers($cfg['api_url']);
		} else {
			if(!$this->fetch_credentials()) return false;
		}
		$cfg = include $this->conf_dir.'/config.php';
		// ISPConfig purges Let's Encrypt certificates it does not know (weekly, revoked first): protect ours
		require_once $this->extension_basedir.'/autodiscover/install/lecleanup.inc.php';
		$this->protect_certificates($cfg, $hostname);
		$this->write_public_json($cfg);

		if(!in_array(@$web['server_type'], array('nginx', 'apache'))) {
			$app->log('autodiscover: no nginx or apache on this server, vhost not created', LOGLEVEL_WARN);
			return true;
		}

		$pool = $this->setup_pool($web);
		if($pool['socket'] === null && empty($cfg['shared_pool'])) {
			return $this->fail('no own PHP-FPM pool ('.$pool['reason'].'): the responder would run in the shared apps pool, where phpMyAdmin and Roundcube could read config.php. '
				.'Fix PHP-FPM, or set \'shared_pool\' => true in '.$this->conf_dir.'/config.php to accept that (Apple profiles then stay unsigned)');
		}
		if($pool['socket'] === null) $this->note('shared apps pool accepted by config.php (shared_pool): config.php readable by group ispapps, signing key stays root-only, profiles unsigned');
		$this->apply_permissions($pool['group'], $cfg, $pool['socket'] === null);
		$this->note('PHP: '.($pool['socket'] ? 'own PHP-FPM pool '.self::POOL.' as '.self::RUN_USER.' ('.$pool['socket'].')' : 'fallback to the apps pool (ispapps)').'; config.php and signing key readable by group '.$pool['group'].' only');
		$this->deploy_responder($pool['group']);
		$this->ensure_cache_dir($pool['user']);
		$this->note('responder copied to '.$this->web_root.', cache '.$this->cache_dir);
		$shared_tls = !empty($cfg['autoconfig_tls']) || !empty($cfg['autodiscover_tls']);
		$this->write_cron(true, $shared_tls);
		$this->write_logrotate();
		return $this->write_vhost($cfg['public_host'], $hostname, $web, $shared_tls, $pool['socket']);
	}

	public function disable($name = 'autodiscover') {
		global $app, $conf;

		$app->extension_installer->disable_files($name);
		$this->write_cron(false);

		// vhost first, pool afterwards: clients get a clean 404 instead of a 502 from a dead socket
		$app->uses('getconf');
		$web = $app->getconf->get_server_config($conf['server_id'], 'web');
		list(, $enabled) = $this->vhost_paths($web);
		if(is_link($enabled)) {
			unlink($enabled);
			$this->reload_webserver($web['server_type']);
		}
		$this->remove_pool();
		$this->note('disabled: panel files, cron job, vhost link and PHP-FPM pool removed');
	}

	/** Non-secret part of the config for the panel pages, which cannot read config.php. */
	private function write_public_json($cfg) {
		// Status of the autoconfig certificate (the panel cannot read the ssl dir, it holds the key)
		require_once $this->extension_basedir.'/autodiscover/install/autoconfig_tls.inc.php';
		// prefixes: which <prefix>.<domain> names belong in it, so the DNS page can tell a name that
		// is correct in DNS but not yet in the certificate (it joins with the next certs run)
		$tls = array('enabled' => !empty($cfg['autoconfig_tls']) || !empty($cfg['autodiscover_tls']), 'prefixes' => autodiscover_autoconfig_tls::prefixes($cfg), 'names' => array(), 'expires' => '');
		$ac_cert = $this->conf_dir.'/ssl/autoconfig.crt';
		if(is_file($ac_cert)) {
			$pem = file_get_contents($ac_cert);
			$tls['names'] = autodiscover_autoconfig_tls::certNames($pem);
			$parsed = @openssl_x509_parse($pem);
			if($parsed) $tls['expires'] = date('Y-m-d', $parsed['validTo_time_t']);
		}
		file_put_contents($this->conf_dir.'/public.json', json_encode(array(
			// the panel (user ispconfig) cannot read the root-only extension dir any more: version goes here
			'version' => trim((string)@file_get_contents($this->extension_basedir.'/autodiscover/version')),
			'public_host' => $cfg['public_host'],
			'mail_hosts' => isset($cfg['mail_hosts']) ? $cfg['mail_hosts'] : array(),
			'ports' => isset($cfg['ports']) ? $cfg['ports'] : array('imaps' => 993, 'submissions' => 465, 'submission' => 587),
			'autoconfig_tls' => $tls,
			// Outlook on autodiscover.<domain> (CNAME) instead of the SRV redirect: the DNS page recommends accordingly
			'autodiscover_tls' => !empty($cfg['autodiscover_tls']),
			'profile_signing' => $this->signing_status($cfg),
		)));
		chmod($this->conf_dir.'/public.json', 0644);
	}

	/** One step in /var/log/ispconfig-autodiscover.log (see journal.inc.php). */
	private function note($msg) {
		autodiscover_journal::write($msg);
	}

	/**
	 * ISPConfig logs only errors by default (log_priority 2), so failures are logged as
	 * errors and also handed to the extension installer, which cli.php prints.
	 */
	private function fail($msg) {
		global $app;

		autodiscover_journal::write('ERROR: '.$msg);
		$app->log('autodiscover: '.$msg, LOGLEVEL_ERROR);
		$app->extension_installer->addError('autodiscover: '.$msg);
		return false;
	}

	// Same logic as extension_installer::is_master_db_local() in ISPConfig
	// (Copyright (c) 2025 Till Brehm, ISPConfig UG, BSD 3-Clause), which is private there.
	public static function is_master_db_local($conf = null) {
		if($conf === null) $conf = $GLOBALS['conf'];
		if(empty($conf['dbmaster_host'])) return true;
		return $conf['dbmaster_host'] == $conf['db_host']
			&& $conf['dbmaster_database'] == $conf['db_database']
			&& $conf['dbmaster_port'] == $conf['db_port'];
	}

	/** Creates (or resets) a remote user that may only call autodiscover_lookup from localhost. */
	private function ensure_remote_user() {
		global $app;

		$password = bin2hex(random_bytes(24));
		$hash = autodiscover_provision::hash($password);

		$rec = $app->dbmaster->queryOneRecord('SELECT remote_userid FROM remote_user WHERE remote_username = ?', $this->remote_user);
		self::save_remote_user($app->dbmaster, $rec, $this->remote_user, $hash, '127.0.0.1,::1');
		return $password;
	}

	/**
	 * Updates the remote user $rec (from SELECT remote_userid) or creates $username:
	 * access on, only autodiscover_lookup, only from $ips (comma separated).
	 */
	private static function save_remote_user($db, $rec, $username, $hash, $ips) {
		if($rec) {
			$db->query("UPDATE remote_user SET remote_password = ?, remote_access = 'y', remote_ips = ?, remote_functions = ? WHERE remote_userid = ?",
				$hash, $ips, 'autodiscover_lookup', $rec['remote_userid']);
		} else {
			$db->query("INSERT INTO remote_user (sys_userid, sys_groupid, sys_perm_user, sys_perm_group, sys_perm_other, remote_username, remote_password, remote_access, remote_ips, remote_functions) VALUES (1, 1, 'riud', 'riud', '', ?, ?, 'y', ?, ?)",
				$username, $hash, $ips, 'autodiscover_lookup');
		}
	}

	private function write_config($hostname, $password) {
		global $app;

		$mail_host = null;
		exec('postconf -h smtpd_tls_cert_file 2>/dev/null', $out, $ret);
		if($ret == 0 && !empty($out[0]) && is_readable(trim($out[0]))) {
			$mail_host = self::mail_host_from_cert($hostname, file_get_contents(trim($out[0])));
		}
		$tpl = self::render_config(file_get_contents($this->extension_basedir.'/autodiscover/conf/config.sample.php'), $hostname, $password, $mail_host);

		$app->system->mkdir($this->conf_dir, false, 0750);
		chmod($this->conf_dir, 0751);
		$umask = umask(077);
		file_put_contents($this->conf_dir.'/config.php', $tpl);
		umask($umask);
		chmod($this->conf_dir.'/config.php', 0600);
	}

	/**
	 * Master: a remote user per other web server, only from its IP addresses; the password
	 * waits in autodiscover_provision until that server takes it over.
	 */
	private function provision_servers($api_url) {
		global $app, $conf;

		$ok = autodiscover_provision::setupTable(file_get_contents($this->extension_basedir.'/autodiscover/install/provision.sql'), $conf['db_database']);
		if(!$ok) {
			// single server: nothing to hand out, no reason to complain
			if(!$app->db->queryOneRecord('SELECT server_id '.autodiscover_provision::OTHER_WEB_SERVERS, $conf['server_id'])) return;
			$app->log('autodiscover: table '.autodiscover_provision::TABLE.' not set up ('.($ok === null ? 'no MySQL root credentials in mysql_clientdb.conf' : 'MySQL error')
				.'), the other web servers need their API credentials by hand', LOGLEVEL_ERROR);
			return;
		}
		$ca = is_file($this->conf_dir.'/api-ca.crt') ? file_get_contents($this->conf_dir.'/api-ca.crt') : '';
		$servers = $app->db->queryAllRecords('SELECT server_id, server_name '.autodiscover_provision::OTHER_WEB_SERVERS, $conf['server_id']);
		foreach((array)$servers as $srv) {
			$ips = array();
			foreach((array)$app->db->queryAllRecords('SELECT ip_address FROM server_ip WHERE server_id = ?', $srv['server_id']) as $r) $ips[] = $r['ip_address'];
			$ips = autodiscover_provision::ipList(array_merge($ips, gethostbynamel($srv['server_name']) ?: array()));
			if(empty($ips)) {
				$app->log('autodiscover: no IP address for server '.$srv['server_name'].', no API credentials created for it', LOGLEVEL_ERROR);
				continue;
			}
			$ip_list = implode(',', $ips);
			$user = autodiscover_provision::username($srv['server_id']);
			$rec = $app->db->queryOneRecord('SELECT remote_userid FROM remote_user WHERE remote_username = ?', $user);
			$row = $app->db->queryOneRecord('SELECT * FROM autodiscover_provision WHERE server_id = ?', $srv['server_id']);
			if(autodiscover_provision::masterAction($row, (bool)$rec) == 'issue') {
				$password = bin2hex(random_bytes(24));
				self::save_remote_user($app->db, $rec, $user, autodiscover_provision::hash($password), $ip_list);
				$app->db->query('REPLACE INTO autodiscover_provision (server_id, api_url, api_user, api_password, api_ca, created, picked_up) VALUES (?, ?, ?, ?, ?, ?, 0)',
					$srv['server_id'], $api_url, $user, $password, $ca, time());
				$this->note('multiserver: remote user '.$user.' for '.$srv['server_name'].' created (only from '.implode(', ', $ips).'), waiting in '.autodiscover_provision::TABLE);
				$app->log('autodiscover: API credentials for server '.$srv['server_name'].' created, "cli.php enable" there takes them over', LOGLEVEL_ERROR);
			} else {
				// keep address list and URL current
				$app->db->query('UPDATE remote_user SET remote_ips = ? WHERE remote_userid = ?', $ip_list, $rec['remote_userid']);
				if($row) $app->db->query('UPDATE autodiscover_provision SET api_url = ?, api_ca = ? WHERE server_id = ?', $api_url, $ca, $srv['server_id']);
			}
		}
	}

	/**
	 * Other server: take over the credentials the master left, or ask for them.
	 * The responder then talks to the panel of the master (api_url from the master).
	 */
	private function fetch_credentials() {
		global $app, $conf;

		$file = $this->conf_dir.'/config.php';
		$cfg = include $file;
		// through the view: this server's row only, whatever the query says
		if(!autodiscover_provision::tableExists($app->dbmaster, autodiscover_provision::VIEW)) {
			return $this->fail('this server treats the master database as remote (dbmaster_host '.$conf['dbmaster_host'].' vs db_host '.$conf['db_host'].') but the view ".autodiscover_provision::VIEW." is not there: run "cli.php enable" on the master first; if this IS the master, dbmaster_host and db_host in server/lib/config.inc.php should be equal');
		}
		$row = $app->dbmaster->queryOneRecord(autodiscover_provision::sql('row'), $conf['server_id']);
		if($row && $row['api_password'] !== '') {
			// hand-made credentials (own remote user in config.php) stay; the master's offer is discarded
			$manual = isset($cfg['api_password'], $cfg['api_user']) && $cfg['api_password'] !== 'change-me'
				&& strpos((string)$cfg['api_user'], autodiscover_provision::USER_PREFIX) !== 0;
			if($manual) {
				$app->dbmaster->query(autodiscover_provision::sql('pick_up'), time(), $conf['server_id']);
				$this->note('multiserver: credentials offered by the master discarded, config.php keeps its own api_user "'.$cfg['api_user'].'"');
				return true;
			}
			$text = autodiscover_provision::setApiValues(file_get_contents($file), $row['api_url'], $row['api_user'], $row['api_password']);
			if($text === null) {
				return $this->fail('config.php lacks the api_url/api_user/api_password lines, credentials from the master not taken over');
			}
			file_put_contents($file, $text);
			$pin = $this->conf_dir.'/api-ca.crt';
			if($row['api_ca'] != '') {
				file_put_contents($pin, $row['api_ca']);
				chmod($pin, 0644);
			} elseif(is_file($pin)) {
				unlink($pin);
			}
			$app->dbmaster->query(autodiscover_provision::sql('pick_up'), time(), $conf['server_id']);
			$this->reload_pool = true;
			$this->note('multiserver: API credentials of '.$row['api_user'].' taken over from the master ('.$row['api_url'].'), replacing api_user "'.(isset($cfg['api_user']) ? $cfg['api_user'] : '').'"');
			$app->log('autodiscover: API credentials taken over from the master', LOGLEVEL_ERROR);
			return true;
		}
		if(isset($cfg['api_password']) && $cfg['api_password'] === 'change-me') {
			if($row) {
				$app->dbmaster->query(autodiscover_provision::sql('request'), $conf['server_id']);
			} else {
				$app->dbmaster->query(autodiscover_provision::sql('request_new'), $conf['server_id']);
			}
			return $this->fail('no API credentials yet: run "cli.php enable" on the master server, then "cli.php enable" here again');
		}
		return true;
	}

	/**
	 * A self-signed panel certificate (autoinstaller without Let's Encrypt) is trusted by the
	 * responder for the API connection only: pinned in api-ca.crt instead of switching the check off.
	 */
	private function pin_panel_cert() {
		$msg = self::sync_panel_pin($this->conf_dir);
		if($msg != '') $this->note($msg);
	}

	/**
	 * Master: keeps api-ca.crt equal to a self-signed panel certificate (removed once the
	 * panel has a real one) and passes a change on to the other servers' rows.
	 * @return string what changed, '' when nothing did
	 */
	public static function sync_panel_pin($conf_dir) {
		global $app;

		$pin = $conf_dir.'/api-ca.crt';
		$pem = @file_get_contents(self::PANEL_CERT);
		$want = $pem !== false && self::is_self_signed($pem) ? $pem : '';
		$have = is_file($pin) ? (string)file_get_contents($pin) : '';
		if($want === $have) return '';
		if($want !== '') {
			file_put_contents($pin, $want);
			chmod($pin, 0644);
		} else {
			unlink($pin);
		}
		// the other servers take it over with their daily check
		if(autodiscover_provision::tableExists($app->db, autodiscover_provision::TABLE)) $app->db->query('UPDATE autodiscover_provision SET api_ca = ?', $want);
		return $want !== '' ? 'self-signed panel certificate pinned in '.$pin : 'panel has a trusted certificate now, pin '.$pin.' removed';
	}

	/**
	 * Other server: the panel certificate of the master as the master last passed it on.
	 * @return string what changed, '' when nothing did
	 */
	public static function sync_master_pin($conf_dir, $row) {
		if(!$row) return '';
		$pin = $conf_dir.'/api-ca.crt';
		$want = (string)$row['api_ca'];
		$have = is_file($pin) ? (string)file_get_contents($pin) : '';
		if($want === $have) return '';
		if($want !== '') {
			file_put_contents($pin, $want);
			chmod($pin, 0644);
			return 'panel certificate of the master updated in '.$pin;
		}
		unlink($pin);
		return 'master panel has a trusted certificate now, pin '.$pin.' removed';
	}

	/** Certificate signed by its own key (the first one in the PEM). */
	public static function is_self_signed($pem) {
		$cert = @openssl_x509_read($pem);
		if(!$cert) return false;
		$info = openssl_x509_parse($cert);
		$key = openssl_pkey_get_public($cert);
		return $info && $key && $info['subject'] == $info['issuer'] && openssl_x509_verify($cert, $key) === 1;
	}

	/** The extension dir is ispconfig-only; the responder is readable by its pool group only. */
	private function deploy_responder($group) {
		exec('rm -rf '.escapeshellarg($this->web_root));
		exec('cp -r '.escapeshellarg($this->extension_basedir.'/autodiscover/responder').' '.escapeshellarg($this->web_root));
		exec('chown -R root:'.escapeshellarg($group).' '.escapeshellarg($this->web_root));
		exec('find '.escapeshellarg($this->web_root).' -type d -exec chmod 750 {} + -o -type f -exec chmod 640 {} +');
		// Apache checks that index.php exists before handing it to FPM: search, no listing, no reading
		chmod($this->web_root, 0751);
	}

	/** Private to the PHP user; the responder refuses to cache anywhere else. */
	private function ensure_cache_dir($user) {
		if(is_link($this->cache_dir)) unlink($this->cache_dir);
		if(!is_dir($this->cache_dir)) mkdir($this->cache_dir, 0700);
		// also takes over entries of an earlier pool user
		exec('chown -R '.escapeshellarg($user.':'.$user).' '.escapeshellarg($this->cache_dir));
		chmod($this->cache_dir, 0700);
	}

	/**
	 * config.php (API password) and the signing key: root plus the pool group, nobody else.
	 */
	private function apply_permissions($group, $cfg, $shared_pool = false) {
		chown($this->conf_dir, 'root');
		chgrp($this->conf_dir, $group);
		chmod($this->conf_dir, 0751);
		chown($this->conf_dir.'/config.php', 'root');
		chgrp($this->conf_dir.'/config.php', $group);
		chmod($this->conf_dir.'/config.php', 0640);
		$signing = self::signing_dir($cfg, $this->conf_dir);
		if($signing === null) {
			$this->fail('signing_dir in config.php must be a directory below '.$this->conf_dir.', permissions not changed');
		} elseif(is_dir($signing)) {
			// never hand the signing key to the shared apps group: unsigned profiles are the lesser evil
			exec('chown -R '.escapeshellarg($shared_pool ? 'root:root' : 'root:'.$group).' '.escapeshellarg($signing));
			chmod($signing, $shared_pool ? 0700 : 0750);
			foreach(glob($signing.'/*') as $f) chmod($f, $shared_pool ? 0600 : 0640);
		}
	}

	/** config.php, signing key and the config dir root-only (uninstall keeps them, nobody else may read them). */
	private function lock_secrets() {
		$cfg = is_file($this->conf_dir.'/config.php') ? include $this->conf_dir.'/config.php' : array();
		$paths = self::secret_paths($this->conf_dir, self::signing_dir($cfg, $this->conf_dir));
		foreach($paths as $path => $mode) {
			if(!file_exists($path) || is_link($path)) continue;
			chown($path, 'root');
			chgrp($path, 'root');
			chmod($path, $mode);
		}
		$this->note('config.php, signing key and '.$this->conf_dir.' set to root-only (user '.self::RUN_USER.' is removed)');
	}

	/** Paths and modes lock_secrets() applies; pure, tested. */
	public static function secret_paths($conf_dir, $signing_dir) {
		$paths = array($conf_dir => 0700, $conf_dir.'/config.php' => 0600);
		if($signing_dir !== null) {
			$paths[$signing_dir] = 0700;
			foreach(array('profile.key', 'profile.crt', 'chain.crt') as $f) $paths[$signing_dir.'/'.$f] = 0600;
		}
		return $paths;
	}

	/**
	 * The extension directory as ISPConfig's installer creates it: root:root, 0750/0640.
	 * The daily cron runs cli.php from here as root, so the panel user (ispconfig) must not
	 * be able to change a file or swap the directory through a writable parent.
	 */
	private function secure_extension_dir() {
		foreach(self::secure_extension_tree($this->extension_basedir.'/autodiscover') as $line) $this->note($line);
	}

	/**
	 * Sets the extension directory and its parent to root:root 0750/0640; cli.php does
	 * this before the pre-install check, which would otherwise stop on what enable fixes.
	 * @return array log lines, empty when nothing had to change
	 */
	public static function secure_extension_tree($dir) {
		$lines = array();
		if(posix_geteuid() != 0 || !is_dir($dir)) return $lines;
		foreach(array(dirname($dir), $dir) as $d) {
			if(is_link($d)) continue;
			$st = stat($d);
			if($st['uid'] != 0 || $st['gid'] != 0 || ($st['mode'] & 0027)) {
				exec('chown root:root '.escapeshellarg($d));
				chmod($d, 0750);
				$lines[] = 'ownership of '.$d.' set to root:root 0750 (was uid '.$st['uid'].', mode '.decoct($st['mode'] & 07777).')';
			}
		}
		$bad = self::insecure_paths($dir);
		if(!empty($bad)) {
			exec('chown -R root:root '.escapeshellarg($dir).' && chmod -R u=rwX,g=rX,o= '.escapeshellarg($dir));
			$lines[] = count($bad).' extension files were not root-owned or were writable by others (e.g. '.$bad[0].'): set to root:root, 0750/0640';
		}
		// and the documented modes 0750/0640 even when nothing was dangerous (a ZIP unpacks as 0644)
		exec('find '.escapeshellarg($dir).' \\( -perm -o+r -o -perm -o+x \\) -print 2>/dev/null | head -n 1', $loose);
		if(!empty(array_filter($loose, 'strlen'))) {
			exec('chmod -R u=rwX,g=rX,o= '.escapeshellarg($dir));
			$lines[] = 'extension files set to 0750/0640 (were readable by others, e.g. after unzip)';
		}
		return $lines;
	}

	/**
	 * Files below $dir that do not belong to $uid or that group/others may write, plus symlinks.
	 * @return array paths, empty when the tree is clean
	 */
	public static function insecure_paths($dir, $uid = 0) {
		$out = array();
		exec('find '.escapeshellarg($dir).' \\( -not -user '.escapeshellarg(posix_getpwuid((int)$uid)['name']).' -o -perm -g+w -o -perm -o+w -o -type l \\) -print 2>/dev/null', $out);
		return array_values(array_filter($out, 'strlen'));
	}

	/** The root-only shell wrapper the cron jobs call; refuses when the tree is not root's. */
	public static function cron_wrapper($dir) {
		return "#!/bin/sh\n"
			."# Managed by the ISPConfig autodiscover extension.\n"
			."# Runs cli.php as root only while every file of the extension belongs to root and nobody\n"
			."# else may write it: the panel user must never get to change code that root runs.\n"
			."dir=".escapeshellarg($dir)."\n"
			."parent=\$(dirname \"\$dir\")\n"
			."if [ -L \"\$dir\" ] || [ -L \"\$parent\" ]; then echo \"refused: \$dir or its parent is a symlink\" >&2; exit 1; fi\n"
			."bad=\$(find \"\$parent\" -maxdepth 0 \\( -not -user root -o -perm -g+w -o -perm -o+w \\) -print; find \"\$dir\" \\( -not -user root -o -perm -g+w -o -perm -o+w -o -type l \\) -print | head -n 1)\n"
			."if [ -n \"\$bad\" ]; then\n"
			."\techo \"refused: not root-owned or writable by others: \$bad (run cli.php enable as root)\" >&2\n"
			."\tlogger -t ispconfig-autodiscover \"cron refused: \$bad not root-owned or writable by others\" 2>/dev/null\n"
			."\texit 1\n"
			."fi\n"
			."exec /usr/bin/php \"\$dir/install/cli.php\" \"\$@\"\n";
	}

	/**
	 * Own PHP-FPM pool for the responder (same PHP version as the ISPConfig pools).
	 * Without one (e.g. Apache with mod_fcgid only, or a failed pool) the result names the
	 * shared apps pool and the reason; enable() accepts that only with shared_pool in config.php.
	 * @return array{user: string, group: string, socket: string|null, reason: string}
	 */
	private function setup_pool($web) {
		global $app;

		$fallback = array('user' => 'ispapps', 'group' => 'ispapps', 'socket' => null, 'reason' => '');
		$fpm = self::fpm_setup($web);
		if($fpm === null || !is_dir($fpm['pool_dir'])) return array('reason' => 'no PHP-FPM pool directory in the ISPConfig web settings (mod_fcgid only?)') + $fallback;
		$version = self::pool_php_version($web, true);
		if($version === null || !self::php_version_ok($version)) return array('reason' => 'PHP-FPM version '.($version ?: 'unknown').' is older than '.self::MIN_PHP) + $fallback;
		$socket_dir = $fpm['socket_dir'];
		$pool_dir = $fpm['pool_dir'];

		if(!posix_getpwnam(self::RUN_USER)) {
			exec('useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin '.escapeshellarg(self::RUN_USER).' 2>&1', $out, $ret);
			if($ret != 0) {
				$app->log('autodiscover: useradd '.self::RUN_USER.' failed: '.implode(' ', $out), LOGLEVEL_ERROR);
				return array('reason' => 'useradd '.self::RUN_USER.' failed: '.implode(' ', $out)) + $fallback;
			}
		}

		// ISPConfig creates the socket dir only with the first PHP-FPM website; without it FPM does not start
		if(!is_dir($socket_dir) && !mkdir($socket_dir, 0755, true)) return array('reason' => 'socket directory '.$socket_dir.' cannot be created') + $fallback;
		$socket = $socket_dir.'/'.self::POOL.'.sock';
		$web_user = posix_getpwnam('www-data') ? 'www-data' : ($web['server_type'] == 'nginx' ? 'nginx' : 'apache');
		$pool_file = $pool_dir.'/'.self::POOL.'.conf';
		$content = self::pool_config(self::POOL, self::RUN_USER, $socket, $web_user,
			array($this->web_root, $this->conf_dir, $this->cache_dir));
		$old = is_file($pool_file) ? file_get_contents($pool_file) : null;
		if($old !== $content) {
			file_put_contents($pool_file, $content);
			chmod($pool_file, 0644);
			exec(escapeshellarg($fpm['binary']).' -t 2>&1', $out, $ret);
			if($ret != 0) {
				if($old === null) unlink($pool_file); else file_put_contents($pool_file, $old);
				$app->log('autodiscover: '.$fpm['binary'].' -t failed: '.implode(' ', $out), LOGLEVEL_ERROR);
				return array('reason' => $fpm['binary'].' -t rejected the pool: '.implode(' ', array_slice($out, -3))) + $fallback;
			}
			self::reload_fpm_and_wait($fpm['service'], $socket);
		} elseif($this->reload_pool || !file_exists($socket)) {
			// unchanged pool without a socket: FPM is probably down (maintenance), a reload brings it back
			self::reload_fpm_and_wait($fpm['service'], $socket);
		}
		if(!file_exists($socket)) {
			if($old !== $content) {
				// php-fpm -t does not bind the socket: the pool we just wrote keeps FPM from starting, drop it
				// so FPM (and every website on it) comes back; a pool that worked before stays
				unlink($pool_file);
				self::reload_fpm($fpm['service']);
				$app->log('autodiscover: socket '.$socket.' missing, new pool removed again', LOGLEVEL_ERROR);
				return array('reason' => 'socket '.$socket.' did not appear after the reload, new pool removed again') + $fallback;
			}
			$app->log('autodiscover: socket '.$socket.' missing, PHP-FPM ('.$fpm['service'].') not running?', LOGLEVEL_ERROR);
			return array('reason' => 'socket '.$socket.' missing although the pool is in place: is '.$fpm['service'].' running?') + $fallback;
		}
		return array('user' => self::RUN_USER, 'group' => self::RUN_USER, 'socket' => $socket);
	}

	/** Reloads FPM and gives it up to 5 s to bind the pool's socket. */
	private static function reload_fpm_and_wait($service, $socket) {
		self::reload_fpm($service);
		for($i = 0; $i < 50 && !file_exists($socket); $i++) usleep(100000);
	}

	/** Pool files of this extension (Debian/Ubuntu per PHP version, EL in /etc/php-fpm.d). */
	private static function pool_files() {
		return array_merge(glob('/etc/php/*/fpm/pool.d/'.self::POOL.'.conf') ?: array(), glob('/etc/php-fpm.d/'.self::POOL.'.conf') ?: array());
	}

	/**
	 * Another vhost that gets requests for $host on port 443 before ours, from the output of
	 * "apachectl -S" (first namevhost or alias with that name wins) or "nginx -t" (warns
	 * about a conflicting server name; ours, 999-, is loaded last and ignored).
	 * @return string that vhost (file), '' when ours answers
	 */
	public static function vhost_conflict($server_type, $output, $host, $our_file) {
		$host = strtolower($host);
		if($server_type == 'nginx') {
			return preg_match('/conflicting server name "'.preg_quote($host, '/').'" on [^ ]*:443/i', $output) ? 'another nginx server block' : '';
		}
		$file = null;
		foreach(explode("\n", $output) as $line) {
			if(preg_match('/^\*:443\s+(\S+)\s+\((.+):\d+\)/', trim($line), $m) || preg_match('/^port 443 namevhost (\S+) \((.+):\d+\)/', trim($line), $m)) {
				$file = $m[2];
				$name = strtolower($m[1]);
			} elseif($file !== null && preg_match('/^alias (\S+)/', trim($line), $m)) {
				$name = strtolower($m[1]);
			} else {
				// the listing of another port starts: its aliases are not ours to check
				if(preg_match('/^\*:(\d+)/', trim($line), $p) && $p[1] != '443') $file = null;
				continue;
			}
			if($file !== null && $name === $host) {
				// sites-enabled holds a link to sites-available
				$same = $file === $our_file || (realpath($file) !== false && realpath($file) === realpath($our_file));
				return $same ? '' : $file;
			}
		}
		return '';
	}

	/** Removes the pool (disable/uninstall). */
	private function remove_pool() {
		foreach(self::pool_files() as $pool_file) {
			unlink($pool_file);
			self::reload_fpm(preg_match('#/etc/php/(\d+\.\d+)/#', $pool_file, $m) ? 'php'.$m[1].'-fpm' : 'php-fpm');
		}
	}

	/** Reload, or start again when FPM is down (e.g. after a failed start). */
	private static function reload_fpm($service) {
		$unit = escapeshellarg($service);
		exec('systemctl reset-failed '.$unit.' 2>&1; systemctl reload-or-restart '.$unit.' 2>&1');
	}

	/**
	 * PHP-FPM as ISPConfig set it up (System > Server Config > Web): pool dir, service,
	 * binary. Debian/Ubuntu: /etc/php/8.4/fpm/pool.d, php8.4-fpm, php-fpm8.4;
	 * AlmaLinux/RHEL: /etc/php-fpm.d, php-fpm, php-fpm. Null when it is not usable.
	 * @return array{socket_dir: string, pool_dir: string, service: string, binary: string}|null
	 */
	public static function fpm_setup($web) {
		$socket_dir = rtrim((string)(isset($web['php_fpm_socket_dir']) ? $web['php_fpm_socket_dir'] : ''), '/');
		$pool_dir = rtrim((string)(isset($web['php_fpm_pool_dir']) ? $web['php_fpm_pool_dir'] : ''), '/');
		$service = (string)(isset($web['php_fpm_init_script']) ? $web['php_fpm_init_script'] : '');
		// configs without these keys: derive them from the socket dir (Debian: /var/lib/php8.4-fpm)
		if(preg_match('#php(\d+\.\d+)-fpm#', $socket_dir, $m)) {
			if($pool_dir == '') $pool_dir = '/etc/php/'.$m[1].'/fpm/pool.d';
			if($service == '') $service = 'php'.$m[1].'-fpm';
		}
		if($socket_dir == '' || $pool_dir == '' || !preg_match('/^[a-zA-Z0-9._@-]+$/', $service)) return null;
		// Debian names the binary after the version (php-fpm8.4), EL has one PHP: php-fpm
		$binary = preg_match('/^php(\d+\.\d+)-fpm$/', $service, $m) ? 'php-fpm'.$m[1] : 'php-fpm';
		return array('socket_dir' => $socket_dir, 'pool_dir' => $pool_dir, 'service' => $service, 'binary' => $binary);
	}

	/** Group that may read config.php and the signing key (pool of its own, else apps). */
	public static function run_group() {
		return (posix_getgrnam(self::RUN_USER) && self::pool_files()) ? self::RUN_USER : 'ispapps';
	}

	/** PHP-FPM pool definition: only the web server may use the socket, PHP limited to the responder's paths. */
	public static function pool_config($pool, $user, $socket, $web_user, $paths) {
		return "; Managed by the ISPConfig autodiscover extension - changes are overwritten.\n"
			."[".$pool."]\n"
			."user = ".$user."\n"
			."group = ".$user."\n"
			."listen = ".$socket."\n"
			."listen.owner = ".$user."\n"
			."listen.group = ".$web_user."\n"
			."listen.mode = 0660\n"
			."pm = ondemand\n"
			."pm.max_children = 10\n"
			."pm.process_idle_timeout = 30s\n"
			."pm.max_requests = 500\n"
			."chdir = /\n"
			."php_admin_value[open_basedir] = ".implode(':', $paths)."\n"
			."php_admin_flag[display_errors] = off\n"
			."php_admin_flag[log_errors] = on\n"
			."php_admin_flag[file_uploads] = off\n"
			."php_admin_flag[allow_url_fopen] = off\n";
	}

	/** @return array{0: string, 1: string} vhost file in sites-available and its link in sites-enabled */
	private function vhost_paths($web) {
		if(@$web['server_type'] == 'nginx') {
			return array($web['nginx_vhost_conf_dir'].'/'.self::VHOST_NGINX, $web['nginx_vhost_conf_enabled_dir'].'/'.self::VHOST_NGINX);
		}
		return array($web['vhost_conf_dir'].'/'.self::VHOST_APACHE, $web['vhost_conf_enabled_dir'].'/'.self::VHOST_APACHE);
	}

	/** Signing certificate for Apple profiles, for the info page. */
	private function signing_status($cfg) {
		$status = array('enabled' => !empty($cfg['profile_signing']), 'subject' => '', 'expires' => '');
		$dir = !empty($cfg['signing_dir']) ? $cfg['signing_dir'] : $this->conf_dir.'/signing';
		$cert = @openssl_x509_parse((string)@file_get_contents($dir.'/profile.crt'));
		if($cert) {
			$status['subject'] = isset($cert['subject']['CN']) ? $cert['subject']['CN'] : '';
			$status['expires'] = date('Y-m-d', $cert['validTo_time_t']);
		}
		return $status;
	}

	/**
	 * signing_dir from config.php, only below the config dir (chown -R / chmod -R / rm -rf run
	 * on it): null when it points elsewhere.
	 */
	public static function signing_dir($cfg, $conf_dir = self::CONF_DIR) {
		$dir = !empty($cfg['signing_dir']) ? rtrim((string)$cfg['signing_dir'], '/') : $conf_dir.'/signing';
		return preg_match('#^'.preg_quote($conf_dir, '#').'(/[a-zA-Z0-9_.-]+)+$#', $dir) && strpos($dir, '/..') === false ? $dir : null;
	}

	/** Rotation of the install log (journal.inc.php): monthly, a year kept. */
	private function write_logrotate() {
		if(!is_dir(dirname(self::LOGROTATE))) return;
		$content = self::logrotate_config(autodiscover_journal::FILE);
		if(!is_file(self::LOGROTATE) || file_get_contents(self::LOGROTATE) !== $content) {
			file_put_contents(self::LOGROTATE, $content);
			chmod(self::LOGROTATE, 0644);
			$this->note('log rotation '.self::LOGROTATE.' written');
		}
	}

	/**
	 * Puts public_host and autoconfig.* on the ISPConfig list of certificates never purged
	 * (web settings, le_auto_cleanup_denylist): the weekly cleanup of ISPConfig revokes and
	 * deletes every acme.sh certificate that does not belong to a website otherwise.
	 */
	private function protect_certificates($cfg, $hostname) {
		global $app;
		$bad_host = autodiscover_le_cleanup::unprotectedHost($cfg);
		if($bad_host !== '') {
			$this->note('ISPConfig: public_host "'.$bad_host.'" is not a plain host name, NOT protected from the weekly certificate purge');
			$app->log('autodiscover: public_host "'.$bad_host.'" is not a plain host name, not put on the list of certificates never purged', LOGLEVEL_WARN);
		}
		$wanted = autodiscover_le_cleanup::wanted($cfg, $hostname);
		if(empty($wanted)) return;
		if(!$this->is_master_db_local()) {
			// ispcsrv<id> may not change server.config on the master: only the panel can do it here
			$this->note('ISPConfig: enter '.implode(', ', $wanted).' by hand under System > Server Config > '.$hostname.' > Web > "Domains that should never be purged" (a server without the master database cannot write it); check keeps reminding until it is there');
			return;
		}
		$new = autodiscover_le_cleanup::protect($wanted);
		if($new === false) {
			$this->note('ISPConfig: '.implode(', ', $wanted).' NOT protected from the weekly certificate purge (server settings not readable or not writable), add them by hand: System > Server Config > Web > "Domains that should never be purged"');
			$app->log('autodiscover: could not put '.implode(', ', $wanted).' on the list of certificates never purged, add them by hand (System > Server Config > Web)', LOGLEVEL_WARN);
		} elseif($new !== null) {
			$this->note('ISPConfig: '.implode(', ', $wanted).' put on the list of certificates never purged (web settings: "'.$new.'")');
		}
	}

	public static function logrotate_config($log) {
		return "# Managed by the ISPConfig autodiscover extension\n"
			.$log." {\n\tmonthly\n\trotate 12\n\tcompress\n\tdelaycompress\n\tmissingok\n\tnotifempty\n\tcreate 0600 root root\n}\n";
	}

	/**
	 * Daily compatibility check, plus "cli.php certs" while autoconfig_tls is on
	 * (renewals themselves are done by acme.sh).
	 */
	private function write_cron($on, $certs = false) {
		$file = self::CRON_FILE;
		if(!$on) {
			if(is_file($file)) {
				unlink($file);
				$this->note('cron job '.$file.' removed');
			}
			@unlink(self::CRON_WRAPPER);
			return;
		}
		$wrapper = self::cron_wrapper($this->extension_basedir.'/autodiscover');
		if(!is_file(self::CRON_WRAPPER) || file_get_contents(self::CRON_WRAPPER) !== $wrapper) {
			file_put_contents(self::CRON_WRAPPER, $wrapper);
			$this->note('cron wrapper '.self::CRON_WRAPPER.' written (runs cli.php only while the extension files are root-owned)');
		}
		chown(self::CRON_WRAPPER, 'root');
		chgrp(self::CRON_WRAPPER, 'root');
		chmod(self::CRON_WRAPPER, 0755);
		$content = "# Managed by the ISPConfig autodiscover extension\n"
			."SHELL=/bin/sh\nPATH=".self::PATH."\n"
			."7 5 * * * root ".self::CRON_WRAPPER." check --quiet >/dev/null 2>&1\n"
			.($certs ? "17 5 * * * root ".self::CRON_WRAPPER." certs >/dev/null 2>&1\n" : '');
		if(!is_file($file) || file_get_contents($file) !== $content) {
			file_put_contents($file, $content);
			$this->note('cron job '.$file.' written (daily check'.($certs ? ' and "cli.php certs"' : '').')');
		}
		chmod($file, 0644);
	}

	private function write_vhost($public_host, $hostname, $web, $autoconfig_tls = false, $pool_socket = null) {
		// Default: the server's own certificate, which the panel already keeps valid
		$cert = self::PANEL_CERT;
		$key = self::PANEL_KEY;
		if($public_host != $hostname) {
			$cert = $this->conf_dir.'/ssl/'.$public_host.'.crt';
			$key = $this->conf_dir.'/ssl/'.$public_host.'.key';
		}
		if(!is_file($cert) || !is_file($key)) {
			return $this->fail('certificate '.$cert.' missing, vhost not created');
		}

		// PHP runs in the responder's own FPM pool; without it as ispapps like the apps vhost
		// (FPM pool apps, on apache otherwise the fcgid starter of the apps vhost)
		$socket = $pool_socket !== null ? $pool_socket : rtrim($web['php_fpm_socket_dir'], '/').'/apps.sock';
		$starter = rtrim($web['website_basedir'], '/').'/php-fcgi-scripts/apps/.php-fcgi-starter';
		$vars = array(
			'{PUBLIC_HOST}' => $public_host,
			'{ROOT}' => $this->web_root,
			'{SSL_CERT}' => $cert,
			'{SSL_KEY}' => $key,
			'{FPM_SOCKET}' => $socket,
		);

		$php = self::pool_php_version($web, file_exists($socket));
		if($php !== null && !self::php_version_ok($php)) {
			return $this->fail('the responder needs PHP '.self::MIN_PHP.' or newer, its pool runs PHP '.$php.'; vhost not created');
		}

		if($web['server_type'] == 'nginx') {
			if(!file_exists($socket)) {
				return $this->fail('FPM socket '.$socket.' not found, vhost not created');
			}
			$tpl = 'nginx/autodiscover.vhost.master';
			$test = 'nginx -t 2>&1';
		} else {
			if(file_exists($socket)) {
				$vars += self::apache_php_handler('fpm', $socket);
			} elseif(is_file($starter)) {
				$vars += self::apache_php_handler('fcgid', $starter);
			} else {
				return $this->fail('neither '.$socket.' nor '.$starter.' found, vhost not created');
			}
			$tpl = 'apache/autodiscover.vhost.master';
			$test = (is_executable('/usr/sbin/apache2ctl') ? 'apache2ctl' : 'apachectl').' -t 2>&1';
		}

		$vhost = strtr(file_get_contents($this->extension_basedir.'/autodiscover/'.$tpl), $vars);
		if($autoconfig_tls) $vhost .= $this->autoconfig_tls_block($web['server_type'], $vars);

		list($available, $enabled) = $this->vhost_paths($web);
		// a vhost that served until now must survive a failed test of the new one
		$old = is_file($available) ? file_get_contents($available) : null;
		file_put_contents($available, $vhost);
		$was_enabled = is_link($enabled);
		if(!$was_enabled) symlink($available, $enabled);
		$restore = function() use ($available, $enabled, $old, $was_enabled) {
			if($old !== null) file_put_contents($available, $old);
			elseif(is_file($available)) unlink($available);
			if(!$was_enabled && is_link($enabled)) unlink($enabled);
		};

		// Never leave the web server with a broken config
		exec($test, $out, $ret);
		if($ret == 127) {
			// the test tool itself is missing (PATH?): that says nothing about the config, keep the vhost as it was
			$restore();
			return $this->fail('config test tool not found ('.$test.'), vhost '.($was_enabled ? 'left as it was' : 'not enabled'));
		}
		if($ret != 0) {
			$restore();
			return $this->fail('config test failed, '.($old !== null && $was_enabled ? 'previous vhost kept' : 'vhost disabled').': '.implode(' ', $out));
		}
		if(!$this->reload_webserver($web['server_type'])) {
			// the service may still run the old config: put the old file back so a later reload matches it
			$restore();
			if($old !== null && $was_enabled) $this->reload_webserver($web['server_type']);
			return false;
		}
		// the autoconfig names in the TLS block now match the certificate
		@unlink($this->conf_dir.'/ssl/autoconfig.pending');
		$this->warn_vhost_conflict($web['server_type'], $out, $public_host, $enabled);
		$this->note('vhost '.$available.' written, config test passed, '.$web['server_type'].' reloaded (public host '.$public_host.($autoconfig_tls ? ', HTTPS for autoconfig.<domain>' : '').')');
		return true;
	}

	/** autoconfig.<domain> over HTTPS with the certificate from "cli.php certs"; '' without one. */
	private function autoconfig_tls_block($server_type, $vars) {
		$ac_cert = $this->conf_dir.'/ssl/autoconfig.crt';
		$ac_key = $this->conf_dir.'/ssl/autoconfig.key';
		if(!is_file($ac_cert) || !is_file($ac_key)) return '';
		require_once $this->extension_basedir.'/autodiscover/install/autoconfig_tls.inc.php';
		$names = autodiscover_autoconfig_tls::certNames(file_get_contents($ac_cert));
		return autodiscover_autoconfig_tls::vhostBlock($server_type, $names, $ac_cert, $ac_key, $vars);
	}

	/**
	 * A vhost loaded earlier with the same name wins (AlmaLinux: conf.d/ssl.conf takes the hostname):
	 * warn about it. nginx names the conflict in the output of its config test ($test_out).
	 */
	private function warn_vhost_conflict($server_type, $test_out, $public_host, $enabled) {
		global $app;

		if($server_type == 'nginx') {
			$other = self::vhost_conflict('nginx', implode("\n", $test_out), $public_host, $enabled);
		} else {
			// Debian: apache2ctl sets the environment apache2 needs; EL: its apachectl has no -S, httpd has
			exec((is_executable('/usr/sbin/apache2ctl') ? 'apache2ctl' : 'httpd').' -S 2>&1', $s_out);
			$other = self::vhost_conflict('apache', implode("\n", $s_out), $public_host, $enabled);
		}
		if($other != '') {
			$msg = 'HTTPS: '.$other.' answers for '.$public_host.' on port 443 before this extension, so Outlook and Apple profiles do not reach the responder. '
				.'Use a public_host of its own (e.g. autodiscover.<your domain>, see docs/konfiguration.md) or change that vhost.';
			$this->note('WARNING: '.$msg);
			// on the command line ISPConfig's log prints it as well
			$app->log('autodiscover: '.$msg, LOGLEVEL_ERROR);
		}
	}

	/**
	 * Reload right away: restartServiceDelayed() only fires inside ISPConfig's
	 * server.php run, not when the extension is switched on the command line.
	 */
	private function reload_webserver($server_type) {
		$units = $server_type == 'nginx' ? array('nginx') : array('apache2', 'httpd');
		foreach($units as $unit) {
			exec('systemctl reload '.escapeshellarg($unit).' 2>&1', $out, $ret);
			if($ret == 0) return true;
		}
		return $this->fail('reloading '.$server_type.' failed: '.implode(' ', $out));
	}

	/**
	 * PHP version of the pool that runs the responder: PHP-FPM (version from the service,
	 * e.g. php8.4-fpm, else asked from the binary) or the fcgid binary of the apps vhost.
	 * @return string|null "X.Y", null when it cannot be determined
	 */
	public static function pool_php_version($web, $fpm) {
		if($fpm) {
			$setup = self::fpm_setup($web);
			if($setup !== null && preg_match('/^php(\d+\.\d+)-fpm$/', $setup['service'], $m)) return $m[1];
			$bin = $setup !== null ? $setup['binary'] : 'php';
		} else {
			$bin = !empty($web['fastcgi_bin']) ? $web['fastcgi_bin'] : '/usr/bin/php-cgi';
		}
		exec(escapeshellarg($bin).' -v 2>/dev/null', $out, $ret);
		if($ret == 0 && !empty($out[0]) && preg_match('/^PHP (\d+\.\d+)/', $out[0], $m)) return $m[1];
		return null;
	}

	public static function php_version_ok($version) {
		return version_compare($version, self::MIN_PHP, '>=');
	}

	/** config.php for this server from config.sample.php */
	public static function render_config($sample, $hostname, $password, $mail_host = null) {
		return str_replace(
			array(
				"'autodiscover.example.com'",
				"'https://panel.example.com:8080/remote/json.php'",
				"'change-me'",
				"// 'api_resolve' => 'panel.example.com:8080:127.0.0.1',",
				"\t\t// 'server1.example.com' => 'mail.example.com',",
			),
			array(
				var_export($hostname, true),
				var_export('https://'.$hostname.':8080/remote/json.php', true),
				var_export($password, true),
				"'api_resolve' => ".var_export($hostname.':8080:127.0.0.1', true).',',
				$mail_host
					? "\t\t".var_export($hostname, true).' => '.var_export($mail_host, true).', // from the Postfix certificate'
					: "\t\t// 'server1.example.com' => 'mail.example.com',",
			),
			$sample
		);
	}

	/**
	 * Name the mail certificate is issued for, if it does not cover $hostname.
	 * @return string|null null when $hostname is fine or the certificate cannot be read
	 */
	public static function mail_host_from_cert($hostname, $pem) {
		$cert = @openssl_x509_parse($pem);
		if(!$cert) return null;

		$names = array();
		if(!empty($cert['extensions']['subjectAltName'])) {
			foreach(explode(',', $cert['extensions']['subjectAltName']) as $san) {
				$san = trim($san);
				if(stripos($san, 'DNS:') === 0) $names[] = strtolower(substr($san, 4));
			}
		}
		if(empty($names) && !empty($cert['subject']['CN'])) $names[] = strtolower($cert['subject']['CN']);

		$hostname = strtolower($hostname);
		foreach($names as $name) {
			if($name == $hostname) return null;
			// *.example.com covers exactly one label
			if(substr($name, 0, 2) == '*.' && substr($hostname, strpos($hostname, '.')) == substr($name, 1)) return null;
		}
		foreach($names as $name) {
			if(substr($name, 0, 2) != '*.') return $name;
		}
		return null;
	}

	/**
	 * Placeholders for the apache template.
	 * @param string $mode  'fpm' (socket path) or 'fcgid' (starter script path)
	 */
	public static function apache_php_handler($mode, $path) {
		if($mode == 'fpm') {
			return array(
				'{EXEC_CGI}' => '',
				'{PHP_HANDLER_DIR}' => "\t\t<FilesMatch \"\\.php$\">\n\t\t\tSetHandler \"proxy:unix:".$path."|fcgi://localhost\"\n\t\t</FilesMatch>",
				'{PHP_HANDLER_VHOST}' => '',
			);
		}
		return array(
			'{EXEC_CGI}' => ' +ExecCGI',
			'{PHP_HANDLER_DIR}' => "\t\t<FilesMatch \"\\.php$\">\n\t\t\tSetHandler fcgid-script\n\t\t</FilesMatch>\n\t\tFCGIWrapper ".$path." .php",
			'{PHP_HANDLER_VHOST}' => "\tSuexecUserGroup ispapps ispapps",
		);
	}
}
