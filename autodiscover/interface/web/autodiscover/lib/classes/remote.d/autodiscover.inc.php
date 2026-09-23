<?php

/*
 * Remote API of the autodiscover extension.
 *
 * A single read-only function, so the responder's remote user needs no
 * access to the mail_domain_* group (which also allows add/update/delete).
 */

class remoting_autodiscover extends remoting {

	/**
	 * Resolve an address to its mail server.
	 *
	 * @param string $session_id
	 * @param string $email  address or "%EMAILADDRESS%@domain" for domain-only lookups
	 * @return array{active: bool, domain?: string, host?: string, custom_login?: string}
	 */
	public function autodiscover_lookup($session_id, $email) {
		global $app;

		if(!$this->checkPerm($session_id, 'autodiscover_lookup')) {
			throw new SoapFault('permission_denied', 'You do not have the permissions to access this function.');
		}
		// checkPerm() lets client logins through and expects a per-record check;
		// this function reads across all clients, so it is for remote users only.
		if(!empty($_SESSION['client_login'])) {
			throw new SoapFault('permission_denied', 'You do not have the permissions to access this function.');
		}

		$email = strtolower(trim((string)$email));
		if(substr_count($email, '@') != 1) return array('active' => false);
		list($local, $domain) = explode('@', $email);
		if(!preg_match('/^[a-z0-9.-]{1,253}$/', $domain)) return array('active' => false);

		$rec = $app->db->queryOneRecord("SELECT domain, server_id FROM mail_domain WHERE domain = ? AND active = 'y'", $domain);

		// Alias domains (@alias.tld -> @real.tld) log in with the real address
		if(!$rec) {
			$alias = $app->db->queryOneRecord("SELECT destination FROM mail_forwarding WHERE source = ? AND type = 'aliasdomain' AND active = 'y'", '@'.$domain);
			if(!$alias) return array('active' => false);
			$rec = $app->db->queryOneRecord("SELECT domain, server_id FROM mail_domain WHERE domain = ? AND active = 'y'", ltrim($alias['destination'], '@'));
			if(!$rec) return array('active' => false);
		}

		$app->uses('getconf');
		$server = $app->getconf->get_server_config($rec['server_id'], 'server');
		$host = !empty($server['hostname']) ? $server['hostname'] : '';
		if($host == '') {
			$tmp = $app->db->queryOneRecord("SELECT server_name FROM server WHERE server_id = ?", $rec['server_id']);
			$host = $tmp['server_name'];
		}

		// Mailboxes may use a custom login name (System > Mail > "Allow custom login name").
		// Returned separately, the responder only publishes it when configured to.
		$custom_login = '';
		if($local !== '%emailaddress%') {
			$user = $app->db->queryOneRecord("SELECT login FROM mail_user WHERE email = ?", $local.'@'.$rec['domain']);
			if($user && $user['login'] != '' && strtolower($user['login']) != $local.'@'.$rec['domain']) {
				$custom_login = $user['login'];
			}
		}

		return array(
			'active' => true,
			'domain' => $rec['domain'],
			'host' => $host,
			'custom_login' => $custom_login,
		);
	}
}
