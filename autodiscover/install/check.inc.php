<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Compatibility check ("cli.php check", before and after install, daily by cron):
 * does this server and its ISPConfig still offer what the extension relies on?
 * ISPConfig does not promise its tables, server config keys or internal classes as
 * an interface, so an update may change them. "fail" stops an install, "warn" does not.
 *
 * The result goes to check.json (no secrets) for the info page, which runs as the
 * panel user and cannot do the root-only checks itself.
 * Static helpers are pure and covered by tests/run.php.
 */

require_once __DIR__.'/acme.inc.php';
require_once __DIR__.'/installer.php';
require_once __DIR__.'/provision.inc.php';
require_once __DIR__.'/journal.inc.php';
require_once __DIR__.'/lecleanup.inc.php';

class autodiscover_check {

	// Newest ISPConfig this version was tested with; newer ones get a warning, not a stop
	const TESTED_MAX = '3.3.3p3';
	const MIN = '3.3';
	const FILE = autodiscover_installer::CONF_DIR.'/check.json';

	/** Tables and columns the extension reads or writes. */
	public static function schema() {
		return array(
			'mail_domain' => array('domain', 'active', 'server_id'),
			'mail_user' => array('email', 'login'),
			'remote_user' => array('remote_userid', 'remote_username', 'remote_password', 'remote_access', 'remote_ips', 'remote_functions'),
			'remote_session' => array('remote_userid'),
			'server' => array('server_id', 'server_name', 'web_server', 'active', 'config'),
			'server_ip' => array('server_id', 'ip_address'),
			'sys_user' => array('userid', 'modules'),
		);
	}

	/** "3.3.2p1" -> "3.3.2.1", "3.3" -> "3.3.0.0", for version_compare. */
	public static function versionKey($version) {
		if(!preg_match('/^(\d+)\.(\d+)(?:\.(\d+))?(?:p(\d+))?/', trim((string)$version), $m)) return null;
		return (int)$m[1].'.'.(int)$m[2].'.'.(isset($m[3]) && $m[3] !== '' ? (int)$m[3] : 0).'.'.(isset($m[4]) ? (int)$m[4] : 0);
	}

	/** @return string ok | warn | fail */
	public static function versionState($version) {
		$key = self::versionKey($version);
		if($key === null || version_compare($key, self::versionKey(self::MIN), '<')) return 'fail';
		return version_compare($key, self::versionKey(self::TESTED_MAX), '<=') ? 'ok' : 'warn';
	}

	/**
	 * @param array $have table => list of existing columns
	 * @return list of "table.column" that are missing
	 */
	public static function missingColumns($have) {
		$missing = array();
		foreach(self::schema() as $table => $columns) {
			foreach($columns as $col) {
				if(!isset($have[$table]) || !in_array($col, $have[$table], true)) $missing[] = $table.'.'.$col;
			}
		}
		return $missing;
	}

	/**
	 * Is the module in $conf['interface_modules_enabled'] of interface/lib/config.inc.php
	 * (the modules new clients get)? Null when the setting is not found.
	 */
	public static function newClientsGetModule($config_text) {
		if(!preg_match('/^\s*\$conf\[[\'"]interface_modules_enabled[\'"]\]\s*=\s*[\'"]([^\'"]*)[\'"]/m', (string)$config_text, $m)) return null;
		return in_array('autodiscover', array_map('trim', explode(',', $m[1])), true);
	}

	/**
	 * interface/lib/config.inc.php with "autodiscover" added to ($on) or removed from
	 * $conf['interface_modules_enabled']; null when nothing changes or the line is not found.
	 * ISPConfig's updater rewrites that file, so "client-access on" has to repeat this after an update.
	 */
	public static function withModuleForNewClients($config_text, $on) {
		$re = '/^(\s*\$conf\[[\'"]interface_modules_enabled[\'"]\]\s*=\s*)([\'"])([^\'"]*)\2/m';
		if(!preg_match($re, (string)$config_text, $m)) return null;
		$mods = array_values(array_filter(array_map('trim', explode(',', $m[3])), 'strlen'));
		$has = in_array('autodiscover', $mods, true);
		if($on && !$has) $mods[] = 'autodiscover';
		elseif(!$on && $has) $mods = array_values(array_diff($mods, array('autodiscover')));
		else return null;
		return preg_replace($re, '${1}${2}'.implode(',', $mods).'${2}', (string)$config_text, 1);
	}

	/**
	 * Puts "autodiscover" into (or takes it out of) $conf['interface_modules_enabled'] of the file,
	 * with a backup next to it and php -l afterwards (restored on failure).
	 * @return array{changed: bool, ok: bool, msg: string}
	 */
	public static function setModuleForNewClients($on, $file = '/usr/local/ispconfig/interface/lib/config.inc.php') {
		$text = (string)@file_get_contents($file);
		$new = self::withModuleForNewClients($text, $on);
		if($new === null) {
			return array('changed' => false, 'ok' => $text !== '', 'msg' => 'new clients: $conf[\'interface_modules_enabled\'] in '.$file.' '.($text === '' ? 'not readable' : 'already as wanted'));
		}
		$bak = $file.'.bak-autodiscover-'.date('YmdHis');
		// the file holds ISPConfig's database password: the copy must not get the default 0644 of copy()
		if(!copy($file, $bak) || !chmod($bak, 0600)) {
			@unlink($bak);
			return array('changed' => false, 'ok' => false, 'msg' => 'could not write the backup '.$bak.', '.$file.' left alone');
		}
		file_put_contents($file, $new);
		exec('php -l '.escapeshellarg($file).' 2>&1', $lint, $lret);
		if($lret != 0) {
			copy($bak, $file);
			return array('changed' => false, 'ok' => false, 'msg' => $file.' did not pass php -l after the change, restored from '.$bak);
		}
		return array('changed' => true, 'ok' => true, 'msg' => 'new clients: "autodiscover" '.($on ? 'added to' : 'removed from').' $conf[\'interface_modules_enabled\'] in '.$file.' (backup '.$bak.')');
	}

	/**
	 * Expiry of a certificate: ok, warn (less than 14 days left or expired), null if unreadable.
	 * @return array{level: string, days: int}|null
	 */
	public static function certExpiry($pem, $now = null) {
		$cert = @openssl_x509_parse((string)$pem);
		if(!$cert || empty($cert['validTo_time_t'])) return null;
		$days = (int)floor(($cert['validTo_time_t'] - ($now === null ? time() : $now)) / 86400);
		return array('level' => $days < 14 ? 'warn' : 'ok', 'days' => $days);
	}

	/** Is $dir owned by $user with mode 0700 (what AutodiscoverStore demands)? */
	public static function privateDirOf($dir, $user) {
		$st = @stat($dir);
		$pw = posix_getpwnam($user);
		return $st !== false && is_dir($dir) && $pw && $st['uid'] === $pw['uid'] && ($st['mode'] & 0077) === 0;
	}

	/**
	 * The one thing the daily run changes: keeps a pinned self-signed panel certificate
	 * current (master: from the panel, other servers: from the master's row). Called by
	 * cli.php check, not by run(), which stays a pure check.
	 * @return string what changed, '' when nothing did
	 */
	public static function syncPin() {
		global $app, $conf;

		$dir = autodiscover_installer::CONF_DIR;
		if(!is_dir($dir)) return '';
		if(autodiscover_installer::is_master_db_local($conf)) {
			return autodiscover_installer::sync_panel_pin($dir);
		}
		// other servers see only the view (their own row); a master without the extension has neither
		if(!autodiscover_provision::tableExists($app->dbmaster, autodiscover_provision::VIEW)) return '';
		$row = $app->dbmaster->queryOneRecord(autodiscover_provision::sql('ca'), $conf['server_id']);
		return autodiscover_installer::sync_master_pin($dir, $row);
	}

	/** Worst level of all results. */
	public static function worst($results) {
		$worst = 'ok';
		foreach($results as $r) {
			if($r['level'] == 'fail') return 'fail';
			if($r['level'] == 'warn') $worst = 'warn';
		}
		return $worst;
	}

	/** Lines for the terminal; $quiet: only warnings and failures. */
	public static function format($results, $quiet = false) {
		$out = '';
		foreach($results as $r) {
			if($quiet && $r['level'] == 'ok') continue;
			$out .= sprintf("  %-5s %s\n", strtoupper($r['level']), $r['msg']);
		}
		return $out;
	}

	private static function add(&$results, $id, $level, $msg) {
		$results[] = array('id' => $id, 'level' => $level, 'msg' => $msg);
	}

	/** Runs all checks (as root, in the server context of cli.php). */
	public static function run() {
		global $app, $conf;

		$results = array();
		$app->uses('getconf');
		$web = $app->getconf->get_server_config($conf['server_id'], 'web');
		$server = $app->getconf->get_server_config($conf['server_id'], 'server');
		$dir = autodiscover_installer::CONF_DIR;
		$cfg = is_file($dir.'/config.php') ? include $dir.'/config.php' : array();

		// ISPConfig version
		$version = defined('ISPC_APP_VERSION') ? ISPC_APP_VERSION : '';
		$state = self::versionState($version);
		self::add($results, 'ispconfig', $state, 'ISPConfig '.($version != '' ? $version : '?')
			.($state == 'ok' ? '' : ($state == 'warn' ? ': newer than tested ('.self::TESTED_MAX.'), check the extension after the update' : ': needs '.self::MIN.' or newer')));

		// Database: tables and columns the extension uses
		$have = array();
		foreach((array)$app->db->queryAllRecords("SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE()") as $r) {
			$have[$r['t']][] = $r['c'];
		}
		$missing = self::missingColumns($have);
		self::add($results, 'schema', empty($missing) ? 'ok' : 'fail', empty($missing)
			? 'database: all '.count(self::schema()).' tables and their columns present'
			: 'database: missing '.implode(', ', $missing));

		// Extension framework
		$methods = array('enable_files', 'disable_files', 'install_extension', 'uninstall_extension', 'scan_extensions', 'getErrors', 'addError');
		$missing = array_values(array_filter($methods, function($m) { return !method_exists('extension_installer', $m); }));
		self::add($results, 'framework', empty($missing) ? 'ok' : 'fail', empty($missing)
			? 'extension framework present' : 'extension framework: missing '.implode(', ', $missing));

		// Remote API (only where the master database is: other servers use the master's panel).
		// ISPConfig loads the remote functions of modules from web/<module>/lib/classes/remote.d
		$master = autodiscover_installer::is_master_db_local($conf);
		if($master) {
			$handler = '/usr/local/ispconfig/interface/lib/classes/remoting_handler_base.inc.php';
			$ok = is_file($handler) && strpos((string)file_get_contents($handler), '/../../web/*/lib/classes/remote.d/') !== false;
			self::add($results, 'remote_api', $ok ? 'ok' : 'fail', $ok ? 'remote API loads the functions of panel modules (remote.d)'
				: 'remote API: functions of panel modules are no longer loaded from web/*/lib/classes/remote.d ('.$handler.')');
		} else {
			self::add($results, 'remote_api', 'ok', 'remote API: answered by the panel of the master server');
		}

		// Web server
		$type = isset($web['server_type']) ? $web['server_type'] : '';
		$type_ok = in_array($type, array('nginx', 'apache'), true);
		self::add($results, 'webserver', $type_ok ? 'ok' : 'fail', 'web server: '.($type != '' ? $type : 'none').($type_ok ? '' : ' (needs nginx or apache)'));

		// PHP of the responder: own FPM pool or fallback, version and extensions
		$fpm = autodiscover_installer::fpm_setup($web);
		if($fpm !== null && is_dir($fpm['pool_dir'])) {
			$php = autodiscover_installer::pool_php_version($web, true);
			$bin = $fpm['binary'];
			$pool_file = $fpm['pool_dir'].'/'.autodiscover_installer::POOL.'.conf';
			$sock = rtrim($fpm['socket_dir'], '/').'/'.autodiscover_installer::POOL.'.sock';
			if(!empty($cfg) && is_file($pool_file) && !file_exists($sock)) {
				self::add($results, 'php_pool', 'fail', 'PHP-FPM '.($php ?: '?').': pool '.$pool_file.' is in place but its socket '.$sock.' is missing: is '.$fpm['service'].' running? (clients get 502)');
			} else {
				self::add($results, 'php_pool', 'ok', 'PHP-FPM '.($php ?: '?').': own pool in '.$fpm['pool_dir'].' (service '.$fpm['service'].')'.(!empty($cfg) && !is_file($pool_file) ? ', not written yet (enable does it)' : ''));
			}
		} else {
			// like write_vhost(): the apps FPM pool when its socket exists, else the fcgid binary
			$apps_sock = rtrim((string)(isset($web['php_fpm_socket_dir']) ? $web['php_fpm_socket_dir'] : ''), '/').'/apps.sock';
			$php = autodiscover_installer::pool_php_version($web, file_exists($apps_sock));
			$bin = file_exists($apps_sock) ? 'php' : (!empty($web['fastcgi_bin']) ? $web['fastcgi_bin'] : 'php');
			// before the first enable there is no config.php to put shared_pool into: warn, enable tells the rest
			self::add($results, 'php_pool', !empty($cfg['shared_pool']) || empty($cfg) ? 'warn' : 'fail', 'PHP-FPM not usable as ISPConfig configured it: no own pool for the responder'
				.(!empty($cfg['shared_pool']) ? ' (shared apps pool accepted by shared_pool in config.php: config.php readable by ispapps, profiles unsigned)'
					: (empty($cfg) ? ' – the first enable will stop unless '.$dir.'/config.php gets \'shared_pool\' => true (copy conf/config.sample.php there first)' : ' – enable stops; fix PHP-FPM or set shared_pool => true in config.php')));
		}
		$php_ok = $php !== null && autodiscover_installer::php_version_ok($php);
		self::add($results, 'php_version', $php_ok ? 'ok' : 'fail',
			'PHP of the responder: '.($php ?: 'unknown').($php_ok ? '' : ' (needs '.autodiscover_installer::MIN_PHP.' or newer)'));
		exec(escapeshellarg($bin).' -m 2>/dev/null', $mods);
		$mods = array_map('strtolower', array_map('trim', $mods));
		if(!empty($mods)) {
			$needed = array(
				'curl' => array('fail', ' missing: the responder cannot ask the API'),
				'openssl' => array('warn', ' missing: Apple profiles are not signed'),
				'intl' => array('warn', ' missing: addresses with umlaut domains are refused'),
			);
			foreach($needed as $ext => $without) {
				$have = in_array($ext, $mods, true);
				self::add($results, 'php_'.$ext, $have ? 'ok' : $without[0], 'PHP extension '.$ext.($have ? '' : $without[1]));
			}
		}

		// Tools for backup and reloads
		foreach(array('mysqldump' => 'backup', 'tar' => 'backup', 'gzip' => 'backup', 'systemctl' => 'reloading services') as $tool => $for) {
			exec('command -v '.escapeshellarg($tool).' 2>/dev/null', $o, $ret);
			if($ret != 0) self::add($results, 'tool_'.$tool, 'fail', $tool.' missing (needed for '.$for.')');
		}
		$free = @disk_free_space(is_dir('/var/backups') ? '/var/backups' : '/var');
		if($free !== false) {
			self::add($results, 'disk', $free > 500 * 1048576 ? 'ok' : 'warn', 'free space for backups: '.round($free / 1073741824, 1).' GB');
		}

		// SELinux (EL): ISPConfig itself needs it permissive or off
		if(is_executable('/usr/sbin/getenforce')) {
			$mode = trim((string)shell_exec('/usr/sbin/getenforce 2>/dev/null'));
			self::add($results, 'selinux', $mode == 'Enforcing' ? 'warn' : 'ok', 'SELinux: '.$mode);
		}

		// After the install: does our vhost get the requests for public_host?
		if(!empty($cfg['public_host']) && $type_ok) {
			if($type == 'nginx') {
				$enabled = rtrim($web['nginx_vhost_conf_enabled_dir'], '/').'/'.autodiscover_installer::VHOST_NGINX;
				exec('nginx -t 2>&1', $out);
			} else {
				$enabled = rtrim($web['vhost_conf_enabled_dir'], '/').'/'.autodiscover_installer::VHOST_APACHE;
				exec((is_executable('/usr/sbin/apache2ctl') ? 'apache2ctl' : 'httpd').' -S 2>&1', $out);
			}
			if(file_exists($enabled)) {
				$other = autodiscover_installer::vhost_conflict($type, implode("\n", $out), $cfg['public_host'], $enabled);
				self::add($results, 'vhost', $other == '' ? 'ok' : 'warn', $other == ''
					? 'vhost answers for '.$cfg['public_host']
					: $other.' answers for '.$cfg['public_host'].' on port 443 first: Outlook and Apple do not reach the responder; use a public_host of its own');
			}
		}

		// The cron runs cli.php from the extension dir as root: the panel user must not be able to change it
		$ext = '/usr/local/ispconfig/extensions/autodiscover';
		if(is_dir($ext)) {
			$bad = autodiscover_installer::insecure_paths($ext);
			$pst = @stat(dirname($ext));
			if($pst && ($pst['uid'] != 0 || ($pst['mode'] & 022))) $bad[] = dirname($ext).' (parent, uid '.$pst['uid'].')';
			$wrapper = is_file(autodiscover_installer::CRON_WRAPPER) && !is_link(autodiscover_installer::CRON_WRAPPER)
				&& ($wst = stat(autodiscover_installer::CRON_WRAPPER)) && $wst['uid'] == 0 && !($wst['mode'] & 022);
			// wrong ownership is a failure; the wrapper only appears with the first enable (warn before that)
			if(!empty($bad)) {
				self::add($results, 'ext_owner', 'fail', count($bad).' extension path(s) not root-owned or writable by others (e.g. '.$bad[0].'): root could run changed code from cron – "cli.php enable" fixes the ownership');
			} elseif($wrapper) {
				self::add($results, 'ext_owner', 'ok', 'extension files root-owned and not writable by others; cron runs them through '.autodiscover_installer::CRON_WRAPPER);
			} else {
				self::add($results, 'ext_owner', 'warn', 'cron wrapper '.autodiscover_installer::CRON_WRAPPER.' not there yet or not root-only – "cli.php enable" writes it');
			}
		}

		// Rate limit and cache need the private cache dir (never APCu: shared by all pools)
		if(!empty($cfg) && (!isset($cfg['rate_limit']) || !empty($cfg['rate_limit']))) {
			$store = self::privateDirOf(autodiscover_installer::CACHE_DIR, autodiscover_installer::run_group());
			self::add($results, 'rate_limit', $store ? 'ok' : 'warn', 'rate limit '.($store ? 'active' : 'without effect: the cache dir is not private to the pool user (owner and mode 0700)'));
		}

		// Clients have the module (client-access on), but new ones would not get it: an ISPConfig
		// update writes interface/lib/config.inc.php anew and drops the entry
		if($master && $app->db->queryOneRecord("SELECT userid FROM sys_user WHERE typ = 'user' AND FIND_IN_SET('autodiscover', modules)")) {
			$new = self::newClientsGetModule(@file_get_contents('/usr/local/ispconfig/interface/lib/config.inc.php'));
			self::add($results, 'client_modules', $new === false ? 'warn' : 'ok', $new === false
				? 'clients have the module, but new clients do not get it: run "cli.php client-access on" again (it adds ",autodiscover" to $conf[\'interface_modules_enabled\'] in /usr/local/ispconfig/interface/lib/config.inc.php; an ISPConfig update rewrites that file; \'client_access_auto\' => true in config.php lets the daily check do it)'
				: 'module for clients: new clients get it too');
		}

		// Certificates renewed by acme.sh (the cron job keeps quiet): warn before they run out
		if(!empty($cfg['public_host'])) {
			$own_cert = $dir.'/ssl/'.$cfg['public_host'].'.crt';
			$certs = array('HTTPS '.$cfg['public_host'] => is_file($own_cert) ? $own_cert : autodiscover_installer::PANEL_CERT);
			if((!empty($cfg['autoconfig_tls']) || !empty($cfg['autodiscover_tls'])) && is_file($dir.'/ssl/autoconfig.crt')) $certs['HTTPS autoconfig/autodiscover.<domain>'] = $dir.'/ssl/autoconfig.crt';
			$signing = !empty($cfg['signing_dir']) ? $cfg['signing_dir'] : $dir.'/signing';
			if(!empty($cfg['profile_signing']) && is_file($signing.'/profile.crt')) $certs['signing of Apple profiles'] = $signing.'/profile.crt';
			// the signing certificate keeps its chain in a file of its own; the others are full chains
			$chains = array('signing of Apple profiles' => $signing.'/chain.crt');
			foreach($certs as $what => $file) {
				$pem = @file_get_contents($file);
				$exp = self::certExpiry($pem);
				if($exp === null) {
					self::add($results, 'cert', 'warn', 'certificate for '.$what.' not readable ('.$file.')');
					continue;
				}
				// Revoked certificates keep their expiry date: ask the CRL of the CA (ISPConfig's weekly
				// purge revokes certificates it does not know, see the le_cleanup check)
				$rev = $exp['days'] < 0 ? null : autodiscover_le_cleanup::revocation($pem, null, isset($chains[$what]) ? (string)@file_get_contents($chains[$what]) : '');
				if($rev !== null && $rev['state'] == 'revoked') {
					self::add($results, 'cert', 'fail', 'certificate for '.$what.' is REVOKED ('.$rev['msg'].'): issue it anew (docs/betrieb.md, "Zertifikate neu ausstellen")');
					continue;
				}
				// a self-signed certificate (panel without Let's Encrypt) has no CRL, nothing to say about it
				$note = $rev !== null && $rev['state'] == 'unknown' && !autodiscover_installer::is_self_signed($pem);
				self::add($results, 'cert', $exp['level'], 'certificate for '.$what.': '.($exp['days'] < 0 ? 'expired '.(-$exp['days']).' days ago' : $exp['days'].' days left')
					.($exp['level'] == 'warn' ? ' – renewal failed? see /root/.acme.sh and "acme.sh --cron"' : '')
					.($note ? ' (revocation not checked: '.$rev['msg'].')' : ''));
			}
		}

		// ISPConfig purges Let's Encrypt certificates it does not know (weekly cron 800-letsencrypt_cleanup,
		// revoked first, both on by default); only names on le_auto_cleanup_denylist survive
		$bad_host = autodiscover_le_cleanup::unprotectedHost($cfg);
		if($bad_host !== '') {
			self::add($results, 'le_cleanup', 'warn', 'public_host "'.$bad_host.'" is not a plain host name: it cannot be put on the list of certificates never purged, fix it in '.$dir.'/config.php');
		}
		$purge = autodiscover_le_cleanup::state($cfg, isset($server['hostname']) ? $server['hostname'] : '');
		if($purge !== null && !empty($purge['wanted'])) {
			if(empty($purge['missing'])) {
				self::add($results, 'le_cleanup', 'ok', 'ISPConfig certificate purge: '.implode(', ', $purge['wanted']).' on the list of certificates never purged');
			} else {
				self::add($results, 'le_cleanup', $purge['on'] ? 'warn' : 'ok',
					($purge['on'] ? 'ISPConfig revokes and deletes Let\'s Encrypt certificates it does not know every week: ' : 'ISPConfig certificate purge is off, but ')
					.implode(', ', $purge['missing']).' missing from "Domains that should never be purged" (System > Server Config > Web)'
					.($master ? ' – "cli.php enable" adds them' : ' – enter them there by hand (this server cannot write the master\'s server settings)'));
			}
		}

		// Multiserver: the master needs MySQL root for the credentials of the other servers
		if($master && $app->db->queryOneRecord('SELECT server_id '.autodiscover_provision::OTHER_WEB_SERVERS, $conf['server_id'])) {
			$link = autodiscover_provision::rootLink();
			if($link) $link->close();
			self::add($results, 'multiserver', $link ? 'ok' : 'warn', $link
				? 'multiserver: credentials for the other web servers can be set up'
				: 'multiserver: no MySQL root credentials in mysql_clientdb.conf, other servers need their credentials by hand');
		}

		// Thunderbird needs one of the two ways to autoconfig.<domain>
		if(!empty($cfg) && empty($cfg['autoconfig_tls']) && empty($cfg['autoconfig_http'])) {
			self::add($results, 'autoconfig_way', 'warn', 'Thunderbird autoconfig: neither autoconfig_tls (HTTPS) nor autoconfig_http (legacy, unencrypted) is on in config.php, autoconfig.<domain> answers 403');
		} elseif(!empty($cfg['autoconfig_http'])) {
			self::add($results, 'autoconfig_way', empty($cfg['autoconfig_tls']) ? 'warn' : 'ok', 'Thunderbird autoconfig over plain HTTP is on (autoconfig_http): anyone on the network path can swap the server names'.(empty($cfg['autoconfig_tls']) ? '; prefer autoconfig_tls' : ' (HTTPS via autoconfig_tls is on as well)'));
		}

		// a new autoconfig certificate whose names never made it into the vhost (enable failed after certs)
		$pending = $dir.'/ssl/autoconfig.pending';
		if((!empty($cfg['autoconfig_tls']) || !empty($cfg['autodiscover_tls'])) && is_file($pending)) {
			self::add($results, 'autoconfig_pending', 'warn', 'autoconfig certificate renewed on '.trim((string)file_get_contents($pending)).' but the vhost was not updated since: "cli.php enable" (the daily certs run retries it)');
		}

		// Shared certificate vs. DNS: names that point here but are not in the certificate yet (the DNS
		// page shows them blue as "certificate pending"), and domains over the 100-name limit
		require_once __DIR__.'/autoconfig_tls.inc.php';
		$prefixes = autodiscover_autoconfig_tls::prefixes($cfg);
		if(!empty($prefixes) && !empty($cfg['public_host'])) {
			$db = $app->dbmaster ? $app->dbmaster : $app->db;
			$cov = autodiscover_autoconfig_tls::coverage($db, $cfg['public_host'], $prefixes);
			$ac_cert = $dir.'/ssl/autoconfig.crt';
			$current = is_file($ac_cert) ? autodiscover_autoconfig_tls::certNames((string)file_get_contents($ac_cert)) : array();
			$st = autodiscover_autoconfig_tls::coverageState($cov['names'], $current, $cov['dropped']);
			self::add($results, 'shared_cert', $st['level'], $st['message']);
		}

		// acme.sh only when certificates are wanted
		if(!empty($cfg['autoconfig_tls']) || !empty($cfg['autodiscover_tls']) || !empty($cfg['profile_signing'])) {
			$acme = is_executable(autodiscover_acme::BIN);
			self::add($results, 'acme', $acme ? 'ok' : 'warn', 'acme.sh '.($acme ? 'present' : 'missing in /root/.acme.sh: autoconfig_tls/autodiscover_tls/profile_signing cannot get certificates'));
		}

		return $results;
	}

	/** For the info page (only once the extension has its config dir). */
	public static function save($results) {
		if(!is_dir(dirname(self::FILE))) return;
		file_put_contents(self::FILE, json_encode(array(
			'time' => time(),
			'ispconfig' => defined('ISPC_APP_VERSION') ? ISPC_APP_VERSION : '',
			'tested' => self::TESTED_MAX,
			'worst' => self::worst($results),
			'results' => $results,
		)));
		chmod(self::FILE, 0644);
	}
}
