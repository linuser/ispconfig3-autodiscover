<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

/*
 * Lists the DNS records each mail domain needs and checks whether they exist.
 * Search and sorting work like the core list pages: filter row with #Filter,
 * th[data-column] adds ?orderby=, clicking the same column again reverses it.
 */

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

require_once 'lib/page.inc.php';
$wb = autodiscover_page('records');

require_once 'lib/dns_check.inc.php';
// How long DNS results are reused before they are checked again (button "check DNS again" forces it)
define('AUTODISCOVER_DNS_TTL', 600);

// Filter and order are kept in the session, like the core lists
if(!isset($_SESSION['search']['autodiscover_records']) || !is_array($_SESSION['search']['autodiscover_records'])) {
	$_SESSION['search']['autodiscover_records'] = array('domain' => '', 'status' => '', 'orderby' => 'domain', 'dir' => 'asc');
}
if(!isset($_SESSION['search']['autodiscover_records']['mailboxes'])) $_SESSION['search']['autodiscover_records']['mailboxes'] = 'with';
$search = &$_SESSION['search']['autodiscover_records'];
if(isset($_POST['search_domain']) && is_string($_POST['search_domain'])) {
	$search['domain'] = substr(trim($_POST['search_domain']), 0, 255);
}
if(isset($_POST['search_status']) && in_array($_POST['search_status'], array('', 'ok', 'missing', 'wrong'), true)) {
	$search['status'] = $_POST['search_status'];
}
if(isset($_POST['search_mailboxes']) && in_array($_POST['search_mailboxes'], array('with', 'all'), true)) {
	$search['mailboxes'] = $_POST['search_mailboxes'];
}
if(isset($_GET['orderby']) && in_array($_GET['orderby'], array('domain', 'mailhost', 'mailboxes', 'status'), true)) {
	$search['dir'] = ($search['orderby'] == $_GET['orderby'] && $search['dir'] == 'asc') ? 'desc' : 'asc';
	$search['orderby'] = $_GET['orderby'];
}

$public = autodiscover_public();
$public_host = $public['public_host'];
$autodiscover_tls = !empty($public['autodiscover_tls']);
$mail_hosts = $public['mail_hosts'];
$app->tpl->setVar('configured', $public_host != '' ? 1 : 0);

$rows = array();
$total = 0;
$complete = 0;
if($public_host != '') {
	if(!isset($_SESSION['autodiscover_dns']) || !is_array($_SESSION['autodiscover_dns']) || isset($_GET['refresh'])) {
		$_SESSION['autodiscover_dns'] = array();
	}
	$dns_cache = &$_SESSION['autodiscover_dns'];
	$checked_at = time();
	if(isset($dns_cache['_public'][$public_host]) && $dns_cache['_public'][$public_host]['t'] > time() - AUTODISCOVER_DNS_TTL) {
		$public_ips = $dns_cache['_public'][$public_host]['ips'];
	} else {
		$public_ips = autodiscover_ips($public_host);
		$dns_cache['_public'][$public_host] = array('t' => time(), 'ips' => $public_ips);
	}
	// Clients and resellers: only their own mail domains
	$domains = $app->db->queryAllRecords("SELECT domain, server_id FROM mail_domain WHERE active = 'y' AND ".autodiscover_scope());

	// Mailboxes per domain (alias domains have none of their own: nothing to set up there)
	$mailbox_count = array();
	foreach($app->db->queryAllRecords("SELECT SUBSTRING_INDEX(email, '@', -1) AS domain, COUNT(*) AS cnt FROM mail_user GROUP BY 1") as $r) {
		$mailbox_count[strtolower($r['domain'])] = (int)$r['cnt'];
	}
	$hosts = array();

	// a dead resolver must not eat the panel's 30 s: 2 s per query, one attempt (libresolv reads this)
	putenv('RES_OPTIONS=timeout:2 attempts:1');
	foreach($domains as $d) {
		$lc = strtolower($d['domain']);
		$mailboxes = isset($mailbox_count[$lc]) ? $mailbox_count[$lc] : 0;

		// Autodiscover only helps where someone can log in; skip before the (slow) DNS checks
		if($search['mailboxes'] == 'with' && $mailboxes == 0) continue;

		$sid = $d['server_id'];
		if(!isset($hosts[$sid])) $hosts[$sid] = autodiscover_mail_host($sid, $mail_hosts);
		$domain = $d['domain'];
		$mailhost = $hosts[$sid];

		// DNS results are kept in the session for a while: uncached lookups (missing records
		// are only cached briefly by the resolver) take seconds for a few dozen domains.
		$cache_key = $lc.'|'.$public_host.'|'.$mailhost.'|'.($autodiscover_tls ? 'ad' : 'srv');
		if(isset($dns_cache[$cache_key]) && $dns_cache[$cache_key]['t'] > time() - AUTODISCOVER_DNS_TTL) {
			$results = $dns_cache[$cache_key]['results'];
			$checked_at = min($checked_at, $dns_cache[$cache_key]['t']);
		} else {
			// Required: Outlook (SRV redirect, or with autodiscover_tls the CNAME on the customer's
			// own name, which spares the "allow this website to configure" prompt) and autoconfig;
			// optional: RFC 6186/8314 SRV records
			$ac_cname = @dns_get_record('autoconfig.'.$domain, DNS_CNAME) ?: array();
			$outlook = array(
				array('name' => '_autodiscover._tcp', 'data' => "SRV   0 0 443 $public_host.", 'required' => !$autodiscover_tls)
					+ autodiscover_eval_srv(@dns_get_record('_autodiscover._tcp.'.$domain, DNS_SRV) ?: array(), $public_host, 443),
			);
			if($autodiscover_tls) {
				$ad_cname = @dns_get_record('autodiscover.'.$domain, DNS_CNAME) ?: array();
				array_unshift($outlook, array('name' => 'autodiscover', 'data' => "CNAME $public_host.", 'required' => true)
					+ autodiscover_eval_host(autodiscover_ips('autodiscover.'.$domain), $public_ips, isset($ad_cname[0]['target']) ? $ad_cname[0]['target'] : ''));
			}
			$results = array_merge($outlook, array(
				array('name' => 'autoconfig', 'data' => "CNAME $public_host.", 'required' => true)
					+ autodiscover_eval_host(autodiscover_ips('autoconfig.'.$domain), $public_ips, isset($ac_cname[0]['target']) ? $ac_cname[0]['target'] : ''),
				array('name' => '_imaps._tcp', 'data' => "SRV   0 1 993 $mailhost.", 'required' => false)
					+ autodiscover_eval_srv(@dns_get_record('_imaps._tcp.'.$domain, DNS_SRV) ?: array(), $mailhost, 993),
				array('name' => '_submissions._tcp', 'data' => "SRV   0 1 465 $mailhost.", 'required' => false)
					+ autodiscover_eval_srv(@dns_get_record('_submissions._tcp.'.$domain, DNS_SRV) ?: array(), $mailhost, 465),
				array('name' => '_submission._tcp', 'data' => "SRV   0 1 587 $mailhost.", 'required' => false)
					+ autodiscover_eval_srv(@dns_get_record('_submission._tcp.'.$domain, DNS_SRV) ?: array(), $mailhost, 587),
			));
			$dns_cache[$cache_key] = array('t' => time(), 'results' => $results);
		}
		// Correct in DNS, but the name is not in the shared certificate yet (next certs run): until
		// then the client gets a certificate error on it, so the domain does not count as complete
		$results = autodiscover_mark_cert_pending($results, $domain, $public_host, $public['autoconfig_tls']);
		$state = autodiscover_domain_state($results);
		$ok = $state == 'ok';

		// The summary always counts the domains that need autodiscover: those with mailboxes
		if($mailboxes > 0) {
			$total++;
			if($ok) $complete++;
		}
		if($search['domain'] != '' && stripos($domain, $search['domain']) === false) continue;
		if($search['status'] == 'ok' && !$ok) continue;
		if($search['status'] == 'missing' && $ok) continue;
		if($search['status'] == 'wrong' && $state != 'wrong') continue;

		$checks = array();
		foreach($results as $r) {
			if($r['state'] == 'ok') {
				$class = 'label-success'; $mark = '✔';
			} elseif($r['state'] == 'wrong') {
				$class = 'label-warning'; $mark = '⚠';
			} elseif($r['state'] == 'pending') {
				$class = 'label-info'; $mark = '⏳';
			} else {
				$class = $r['required'] ? 'label-danger' : 'label-default'; $mark = $r['required'] ? '✘' : '–';
			}
			$title = $r['state'] == 'wrong' ? ' title="'.$app->functions->htmlentities($wb['points_to_txt'].' '.$r['found']).'"' : '';
			if($r['state'] == 'pending') $title = ' title="'.$app->functions->htmlentities($wb['cert_pending_txt']).'"';
			$checks[] = '<span class="label '.$class.'"'.$title.' style="display: inline-block; margin: 0 4px 4px 0; white-space: nowrap;">'.$mark.' '.$app->functions->htmlentities($r['name']).'</span>';
		}
		$wrong = array();
		foreach($results as $r) {
			if($r['state'] == 'wrong') $wrong[] = $app->functions->htmlentities($r['name'].' '.$wb['points_to_txt'].' '.$r['found']);
		}
		$lines = autodiscover_zone_lines($results, $wb['change_txt']);
		$rows[] = array(
			'domain' => $app->functions->htmlentities($domain),
			'mailhost' => $app->functions->htmlentities($mailhost),
			'mailboxes' => $mailboxes,
			'checks' => implode('', $checks),
			'wrong' => implode('<br>', $wrong),
			'zone' => $app->functions->htmlentities(implode("\n", $lines)),
			'zone_rows' => count($lines),
			'ok' => $ok ? 1 : 0,
			'state_wrong' => $state == 'wrong' ? 1 : 0,
			'state_pending' => $state == 'pending' ? 1 : 0,
			'_rank' => $state == 'ok' ? 3 : ($state == 'pending' ? 2 : ($state == 'wrong' ? 1 : 0)),
			'_domain' => $domain,
			'_mailhost' => $mailhost,
			'_mailboxes' => $mailboxes,
		);
	}

	$key = $search['orderby'];
	usort($rows, function($a, $b) use ($key) {
		if($key == 'status' && $a['_rank'] != $b['_rank']) return $a['_rank'] - $b['_rank'];
		if($key == 'mailhost' && ($c = strcasecmp($a['_mailhost'], $b['_mailhost'])) != 0) return $c;
		if($key == 'mailboxes' && $a['_mailboxes'] != $b['_mailboxes']) return $a['_mailboxes'] - $b['_mailboxes'];
		return strcasecmp($a['_domain'], $b['_domain']);
	});
	if($search['dir'] == 'desc') $rows = array_reverse($rows);
}
$app->tpl->setLoop('records', $rows);

// Filter row
$app->tpl->setVar('search_domain', $app->functions->htmlentities($search['domain']));
$options = '';
foreach(array('' => $wb['all_txt'], 'ok' => $wb['ok_txt'], 'missing' => $wb['not_ok_txt'], 'wrong' => $wb['wrong_txt']) as $value => $label) {
	$options .= '<option value="'.$value.'"'.($search['status'] === $value ? ' selected="selected"' : '').'>'.$app->functions->htmlentities($label).'</option>';
}
$app->tpl->setVar('search_status', $options);
$options = '';
foreach(array('with' => $wb['with_mailboxes_txt'], 'all' => $wb['all_txt']) as $value => $label) {
	$options .= '<option value="'.$value.'"'.($search['mailboxes'] === $value ? ' selected="selected"' : '').'>'.$app->functions->htmlentities($label).'</option>';
}
$app->tpl->setVar('search_mailboxes', $options);
$app->tpl->setVar('summary_txt', sprintf($wb['summary_txt'], $complete, $total));
$app->tpl->setVar('checked_at_txt', sprintf($wb['checked_at_txt'], date('H:i', isset($checked_at) ? $checked_at : time())));
$app->tpl->setVar('all_complete', $total > 0 && $complete == $total ? 1 : 0);
$app->tpl->setVar('ordered_'.$search['orderby'], $search['dir']);

$app->tpl_defaults();
$app->tpl->pparse();

function autodiscover_ips($host) {
	$ips = array();
	foreach((@dns_get_record($host, DNS_A | DNS_AAAA) ?: array()) as $r) {
		$ips[] = isset($r['ip']) ? $r['ip'] : $r['ipv6'];
	}
	sort($ips);
	return $ips;
}
