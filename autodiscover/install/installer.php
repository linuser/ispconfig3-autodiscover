<?php

/*
 * Installer of the autodiscover extension. Runs as root on each server
 * through the ISPConfig extension framework (ispc extension ... / panel).
 *
 * enable():  panel module + remote API function, responder in /var/www,
 *            nginx vhost, remote user (master only), config on first run
 * disable(): removes vhost and panel files, keeps config and remote user
 */

class autodiscover_installer extends extension_installer_base {

	private $conf_dir = '/etc/ispconfig-autodiscover';
	private $web_root = '/var/www/ispconfig-autodiscover';
	private $vhost_name = '000-ispconfig-autodiscover.vhost';
	private $remote_user = 'autodiscover';

	public function install() {
	}

	public function update() {
	}

	public function uninstall() {
		global $app;

		exec('rm -rf '.escapeshellarg($this->web_root));
		@unlink('/etc/nginx/sites-available/'.$this->vhost_name);
		$app->log('autodiscover: uninstalled; '.$this->conf_dir.' and remote user "'.$this->remote_user.'" were kept', LOGLEVEL_WARN);
	}

	public function enable($name = 'autodiscover') {
		global $app, $conf;

		if(!$app->extension_installer->enable_files($name)) {
			return false;
		}

		$app->uses('getconf');
		$server = $app->getconf->get_server_config($conf['server_id'], 'server');
		$web = $app->getconf->get_server_config($conf['server_id'], 'web');
		$hostname = $server['hostname'];

		// Remote user and first-run config (only where the master database is local)
		if(!is_file($this->conf_dir.'/config.php')) {
			$password = $this->is_master_db_local() ? $this->ensure_remote_user() : 'change-me';
			$this->write_config($hostname, $password);
		}
		$cfg = include $this->conf_dir.'/config.php';
		file_put_contents($this->conf_dir.'/public_host', $cfg['public_host']."\n");
		chmod($this->conf_dir.'/public_host', 0644);

		if(@$web['server_type'] != 'nginx') {
			$app->log('autodiscover: only nginx is supported so far, vhost not created', LOGLEVEL_WARN);
			return true;
		}

		$this->deploy_responder();
		return $this->write_vhost($cfg['public_host'], $hostname);
	}

	public function disable($name = 'autodiscover') {
		global $app;

		$app->extension_installer->disable_files($name);
		if(is_link('/etc/nginx/sites-enabled/'.$this->vhost_name)) {
			unlink('/etc/nginx/sites-enabled/'.$this->vhost_name);
			$app->services->restartServiceDelayed('httpd', 'reload');
		}
	}

	private function is_master_db_local() {
		global $conf;

		if(empty($conf['dbmaster_host'])) return true;
		return $conf['dbmaster_host'] == $conf['db_host']
			&& $conf['dbmaster_database'] == $conf['db_database']
			&& $conf['dbmaster_port'] == $conf['db_port'];
	}

	/** Creates (or resets) a remote user that may only call autodiscover_lookup from localhost. */
	private function ensure_remote_user() {
		global $app;

		$password = bin2hex(random_bytes(24));
		$hash = crypt($password, '$6$rounds=5000$'.substr(str_replace('+', '.', base64_encode(random_bytes(12))), 0, 16).'$');

		$rec = $app->dbmaster->queryOneRecord('SELECT remote_userid FROM remote_user WHERE remote_username = ?', $this->remote_user);
		if($rec) {
			$app->dbmaster->query("UPDATE remote_user SET remote_password = ?, remote_access = 'y', remote_ips = ?, remote_functions = ? WHERE remote_userid = ?",
				$hash, '127.0.0.1,::1', 'autodiscover_lookup', $rec['remote_userid']);
		} else {
			$app->dbmaster->query("INSERT INTO remote_user (sys_userid, sys_groupid, sys_perm_user, sys_perm_group, sys_perm_other, remote_username, remote_password, remote_access, remote_ips, remote_functions) VALUES (1, 1, 'riud', 'riud', '', ?, ?, 'y', ?, ?)",
				$this->remote_user, $hash, '127.0.0.1,::1', 'autodiscover_lookup');
		}
		return $password;
	}

	private function write_config($hostname, $password) {
		global $app;

		$tpl = file_get_contents($this->extension_basedir.'/autodiscover/conf/config.sample.php');
		$tpl = str_replace(
			array("'autodiscover.example.com'", "'https://panel.example.com:8080/remote/json.php'", "'change-me'", "// 'api_resolve' => 'panel.example.com:8080:127.0.0.1',"),
			array(var_export($hostname, true), var_export('https://'.$hostname.':8080/remote/json.php', true), var_export($password, true), "'api_resolve' => ".var_export($hostname.':8080:127.0.0.1', true).','),
			$tpl
		);

		$app->system->mkdir($this->conf_dir, false, 0750);
		chown($this->conf_dir, 'root');
		chgrp($this->conf_dir, 'ispapps');
		chmod($this->conf_dir, 0751);
		file_put_contents($this->conf_dir.'/config.php', $tpl);
		chown($this->conf_dir.'/config.php', 'root');
		chgrp($this->conf_dir.'/config.php', 'ispapps');
		chmod($this->conf_dir.'/config.php', 0640);
	}

	/** The extension dir is ispconfig-only, the apps FPM pool runs as ispapps. */
	private function deploy_responder() {
		exec('rm -rf '.escapeshellarg($this->web_root));
		exec('cp -r '.escapeshellarg($this->extension_basedir.'/autodiscover/responder').' '.escapeshellarg($this->web_root));
		exec('chown -R root:ispapps '.escapeshellarg($this->web_root));
		exec('find '.escapeshellarg($this->web_root).' -type d -exec chmod 750 {} + -o -type f -exec chmod 640 {} +');
	}

	private function write_vhost($public_host, $hostname) {
		global $app;

		// Default: the server's own certificate, which the panel already keeps valid
		$cert = '/usr/local/ispconfig/interface/ssl/ispserver.crt';
		$key = '/usr/local/ispconfig/interface/ssl/ispserver.key';
		if($public_host != $hostname) {
			$cert = $this->conf_dir.'/ssl/'.$public_host.'.crt';
			$key = $this->conf_dir.'/ssl/'.$public_host.'.key';
		}
		if(!is_file($cert) || !is_file($key)) {
			$app->log('autodiscover: certificate '.$cert.' missing, vhost not created', LOGLEVEL_WARN);
			return false;
		}

		$sockets = glob('/var/lib/php*-fpm/apps.sock');
		if(empty($sockets)) {
			$app->log('autodiscover: apps FPM socket not found, vhost not created', LOGLEVEL_WARN);
			return false;
		}

		$vhost = str_replace(
			array('{PUBLIC_HOST}', '{ROOT}', '{FPM_SOCKET}', '{SSL_CERT}', '{SSL_KEY}'),
			array($public_host, $this->web_root, end($sockets), $cert, $key),
			file_get_contents($this->extension_basedir.'/autodiscover/nginx/autodiscover.vhost.master')
		);

		$available = '/etc/nginx/sites-available/'.$this->vhost_name;
		$enabled = '/etc/nginx/sites-enabled/'.$this->vhost_name;
		file_put_contents($available, $vhost);
		if(!is_link($enabled)) symlink($available, $enabled);

		// Never leave nginx with a broken config
		exec('nginx -t 2>&1', $out, $ret);
		if($ret != 0) {
			unlink($enabled);
			$app->log('autodiscover: nginx -t failed, vhost disabled: '.implode(' ', $out), LOGLEVEL_WARN);
			return false;
		}
		$app->services->restartServiceDelayed('httpd', 'reload');
		return true;
	}
}
