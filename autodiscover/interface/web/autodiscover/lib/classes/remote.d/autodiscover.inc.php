<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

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

		// Alias domains (@alias.tld -> @real.tld) log in with the real address.
		// Checked first: ISPConfig keeps an alias domain as a mail domain of its own too.
		$alias = $app->db->queryOneRecord("SELECT destination FROM mail_forwarding WHERE source = ? AND type = 'aliasdomain' AND active = 'y'", '@'.$domain);
		if($alias) $domain = strtolower(ltrim($alias['destination'], '@'));

		$rec = $app->db->queryOneRecord("SELECT domain, server_id FROM mail_domain WHERE domain = ? AND active = 'y'", $domain);
		if(!$rec) return array('active' => false);

		// Only domains with at least one mailbox; without one nobody can log in.
		// Checked per domain, not per address, so the answer does not reveal
		// whether a particular mailbox exists.
		$mailboxes = $app->db->queryOneRecord("SELECT COUNT(*) AS cnt FROM mail_user WHERE email LIKE ?", '%@'.addcslashes($rec['domain'], '%_\\'));
		if(!$mailboxes || $mailboxes['cnt'] == 0) return array('active' => false);

		$app->uses('getconf');
		$server = $app->getconf->get_server_config($rec['server_id'], 'server');
		$host = !empty($server['hostname']) ? $server['hostname'] : '';
		if($host == '') {
			$tmp = $app->db->queryOneRecord("SELECT server_name FROM server WHERE server_id = ?", $rec['server_id']);
			$host = $tmp['server_name'];
		}

		// For an address the mailbox has to exist: nothing is handed out for mailboxes that
		// are not set up yet. Requests without an address ("%EMAILADDRESS%@domain", e.g. from
		// Thunderbird for Android) only get the server settings of the domain.
		// Mailboxes may use a custom login name (System > Mail > "Allow custom login name");
		// it is returned separately, the responder only publishes it when configured to.
		$custom_login = '';
		if($local !== '%emailaddress%') {
			$user = $app->db->queryOneRecord("SELECT login FROM mail_user WHERE email = ?", $local.'@'.$rec['domain']);
			if(!$user) return array('active' => false);
			if($user['login'] != '' && strtolower($user['login']) != $local.'@'.$rec['domain']) {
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
