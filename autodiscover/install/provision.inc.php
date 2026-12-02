<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Multiserver: a server without the master database cannot create a remote user.
 * enable() on the master creates one per other web server (autodiscover_s<server_id>,
 * only autodiscover_lookup, only from that server's IP addresses) and leaves its
 * password in the table autodiscover_provision. enable() on that server writes it
 * into config.php and blanks it in the table. A server without credentials leaves a
 * request in the table, the next enable() on the master answers it.
 *
 * The static helpers are pure and covered by tests/run.php.
 */

class autodiscover_provision {

	const USER_PREFIX = 'autodiscover_s';

	public static function username($server_id) {
		return self::USER_PREFIX.(int)$server_id;
	}

	/**
	 * What the master does for a server: 'issue' new credentials or 'keep' the existing ones.
	 * @param array|false $row provision row of the server
	 * @param bool $user_exists remote user of the server exists
	 */
	public static function masterAction($row, $user_exists) {
		if(!$user_exists) return 'issue';
		// the server asked for new credentials (its config.php has none)
		if($row && $row['api_password'] === '' && (int)$row['picked_up'] === 0) return 'issue';
		return 'keep';
	}

	/** Valid, unique IP addresses as remote_ips list. */
	public static function ipList($ips) {
		$list = array();
		foreach($ips as $ip) {
			$ip = strtolower(trim((string)$ip));
			if(filter_var($ip, FILTER_VALIDATE_IP) && !in_array($ip, array('127.0.0.1', '::1'), true)) $list[] = $ip;
		}
		$list = array_values(array_unique($list));
		sort($list);
		return $list;
	}

	/**
	 * Puts the credentials from the master into config.php text; api_resolve (local
	 * panel) does not apply any more. Null when one of the lines is missing.
	 */
	public static function setApiValues($text, $url, $user, $password) {
		foreach(array('api_url' => $url, 'api_user' => $user, 'api_password' => $password) as $key => $value) {
			$count = 0;
			$text = preg_replace_callback("/^([ \\t]*)'".$key."'[ \\t]*=>.*\$/m", function($m) use ($key, $value) {
				return $m[1]."'".$key."' => ".var_export((string)$value, true).',';
			}, $text, 1, $count);
			if($count != 1) return null;
		}
		return preg_replace("/^([ \\t]*)'api_resolve'[ \\t]*=>.*\$/m", "\$1// api_resolve: not used, the API is on the master server", $text);
	}

	const TABLE = 'autodiscover_provision';
	// what the other servers read and write: their own row only (USER() is the connecting account)
	const VIEW = 'autodiscover_provision_own';
	// the active web servers other than the one whose server_id is bound to the "?"
	const OTHER_WEB_SERVERS = 'FROM server WHERE web_server = 1 AND active = 1 AND server_id != ?';

	/** Is the table or view $name in the current database of $db (ISPConfig db object)? */
	public static function tableExists($db, $name) {
		$has = $db->queryOneRecord("SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?", $name);
		return !empty($has['n']);
	}

	/**
	 * The statements a server runs on its own row (through the view), tested for what is
	 * really sent: a wrong quote once turned them into literal nonsense that db::query()
	 * only logged.
	 */
	public static function sql($what) {
		$v = '`'.self::VIEW.'`';
		switch($what) {
			case 'pick_up':  return "UPDATE $v SET api_password = '', picked_up = ? WHERE server_id = ?";   // taken over: blank the password
			case 'request':  return "UPDATE $v SET api_password = '', picked_up = 0 WHERE server_id = ?";  // ask the master for new credentials
			case 'request_new': return "INSERT INTO $v (server_id) VALUES (?)";                              // same, no row yet
			case 'row':      return "SELECT * FROM $v WHERE server_id = ?";
			case 'ca':       return "SELECT api_ca FROM $v WHERE server_id = ?";
		}
		throw new InvalidArgumentException('unknown provision statement '.$what);
	}

	/** SQL statements of a file: ";" at a line end separates, "--" lines are comments. */
	public static function statements($sql) {
		$lines = array_filter(explode("\n", str_replace("\r", '', (string)$sql)), function($l) { return strpos(ltrim($l), '--') !== 0; });
		$out = array();
		foreach(explode(";\n", implode("\n", $lines)."\n") as $part) {
			$part = trim($part, " \t\n;");
			if($part !== '') $out[] = $part;
		}
		return $out;
	}

	/**
	 * Connection to the master database as MySQL root (mysql_clientdb.conf, present on a
	 * master that hosts client databases). ISPConfig 3.3.2 gives its own database user
	 * neither CREATE nor GRANT, and master_grants.list of the extension framework fails
	 * there (see docs/einreichung.md), so the table and its rights are set up this way.
	 * @return mysqli|null|false null without root credentials, false when the login fails
	 */
	public static function rootLink() {
		global $conf;

		$file = ISPC_LIB_PATH.'/mysql_clientdb.conf';
		if(!is_readable($file)) return null;
		$clientdb_host = '';
		$clientdb_user = '';
		$clientdb_password = '';
		include $file;
		if($clientdb_user == '') return null;

		// no exceptions here, and ISPConfig's own db class keeps its report mode
		$driver = new mysqli_driver();
		$mode = $driver->report_mode;
		$driver->report_mode = MYSQLI_REPORT_OFF;
		$link = @new mysqli($clientdb_host, $clientdb_user, $clientdb_password, $conf['db_database'], !empty($conf['db_port']) ? (int)$conf['db_port'] : 3306);
		$driver->report_mode = $mode;
		return $link->connect_error ? false : $link;
	}

	/**
	 * Creates the table (if missing) and lets the database users of the other servers
	 * (ispcsrv<id>) read it, take over their row and ask for credentials. Runs on every
	 * enable() on the master: an ISPConfig update rebuilds those users' rights.
	 * @return bool|null null without root credentials
	 */
	public static function setupTable($create_sql, $db_name) {
		$link = self::rootLink();
		if(!$link) return $link;
		$ok = true;
		foreach(self::statements($create_sql) as $sql) {
			if(!$link->query($sql)) $ok = false;
		}
		foreach(self::grantStatements($db_name, self::serverAccounts($link)) as $sql) {
			// REVOKE of the table rights of 0.13.x fails where they were never given: not an error
			if(!$link->query($sql) && strpos($sql, 'REVOKE') !== 0) $ok = false;
		}
		$link->close();
		return $ok;
	}

	/** Revokes the rights first: MySQL keeps table grants after DROP TABLE. */
	public static function dropTable($db_name) {
		$link = self::rootLink();
		if(!$link) return $link;
		foreach(self::grantStatements($db_name, self::serverAccounts($link), 'REVOKE') as $sql) $link->query($sql);
		$ok = (bool)$link->query('DROP VIEW IF EXISTS `'.self::VIEW.'`');
		if(!$link->query('DROP TABLE IF EXISTS `'.self::TABLE.'`')) $ok = false;
		$link->close();
		return $ok;
	}

	/** Database users of the other servers (ispcsrv<id>) on the master. */
	private static function serverAccounts($link) {
		$res = $link->query("SELECT User, Host FROM mysql.user WHERE User LIKE 'ispcsrv%'");
		$accounts = array();
		while($res && ($row = $res->fetch_assoc())) $accounts[] = $row;
		return $accounts;
	}

	/**
	 * GRANT (or REVOKE) statements for the ispcsrv<id> accounts; anything else is skipped.
	 * Rights go on the view only; the table rights given by 0.13.x are taken away in both modes.
	 */
	public static function grantStatements($db_name, $accounts, $mode = 'GRANT') {
		$db = '`'.str_replace('`', '``', $db_name).'`';
		$table = $db.'.`'.self::TABLE.'`';
		$view = $db.'.`'.self::VIEW.'`';
		$sql = array();
		foreach($accounts as $a) {
			if(!preg_match('/^ispcsrv[0-9]+$/', $a['User']) || !preg_match('/^[a-zA-Z0-9.:%_-]+$/', $a['Host'])) continue;
			$account = "'".$a['User']."'@'".$a['Host']."'";
			$sql[] = "REVOKE SELECT, INSERT, UPDATE ON ".$table." FROM ".$account;
			$sql[] = $mode == 'REVOKE'
				? "REVOKE SELECT, INSERT, UPDATE ON ".$view." FROM ".$account
				: "GRANT SELECT, INSERT, UPDATE ON ".$view." TO ".$account;
		}
		return $sql;
	}

	public static function hash($password) {
		return crypt($password, '$6$rounds=5000$'.substr(str_replace('+', '.', base64_encode(random_bytes(12))), 0, 16).'$');
	}
}
