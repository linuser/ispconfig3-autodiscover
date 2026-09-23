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

//* Check permissions for module
$app->auth->check_module_permissions('autodiscover');
if(!$app->auth->is_admin()) die('only allowed for administrators.');

$app->uses('tpl,getconf');
require_once 'lib/dns_check.inc.php';

// How long DNS results are reused before they are checked again (button "check DNS again" forces it)
define('AUTODISCOVER_DNS_TTL', 600);

$app->tpl->newTemplate('listpage.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/records.htm');

$lng_file = 'lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_records.lng';
if(!is_file($lng_file)) $lng_file = 'lib/lang/en_records.lng';
include $lng_file;
$app->tpl->setVar($wb);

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

// Written by the installer, readable by the panel (the full config holds the API password)
$public = json_decode((string)@file_get_contents('/etc/ispconfig-autodiscover/public.json'), true);
$public_host = is_array($public) && isset($public['public_host']) ? (string)$public['public_host'] : '';
$mail_hosts = is_array($public) && isset($public['mail_hosts']) && is_array($public['mail_hosts']) ? $public['mail_hosts'] : array();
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
	$domains = $app->db->queryAllRecords("SELECT domain, server_id FROM mail_domain WHERE active = 'y'");

	// Mailboxes per domain; alias domains (@alias -> @real) count those of their target
	$mailbox_count = array();
	foreach($app->db->queryAllRecords("SELECT SUBSTRING_INDEX(email, '@', -1) AS domain, COUNT(*) AS cnt FROM mail_user GROUP BY 1") as $r) {
		$mailbox_count[strtolower($r['domain'])] = (int)$r['cnt'];
	}
	$alias_of = array();
	foreach($app->db->queryAllRecords("SELECT source, destination FROM mail_forwarding WHERE type = 'aliasdomain' AND active = 'y'") as $r) {
		$alias_of[strtolower(ltrim($r['source'], '@'))] = strtolower(ltrim($r['destination'], '@'));
	}
	$hosts = array();

	foreach($domains as $d) {
		$lc = strtolower($d['domain']);
		$alias_target = isset($alias_of[$lc]) ? $alias_of[$lc] : '';
		$mailboxes = isset($mailbox_count[$alias_target != '' ? $alias_target : $lc]) ? $mailbox_count[$alias_target != '' ? $alias_target : $lc] : 0;

		// Autodiscover only helps where someone can log in; skip before the (slow) DNS checks
		if($search['mailboxes'] == 'with' && $mailboxes == 0) continue;

		$sid = $d['server_id'];
		if(!isset($hosts[$sid])) {
			$server = $app->getconf->get_server_config($sid, 'server');
			$hosts[$sid] = isset($mail_hosts[$server['hostname']]) ? $mail_hosts[$server['hostname']] : $server['hostname'];
		}
		$domain = $d['domain'];
		$mailhost = $hosts[$sid];

		// DNS results are kept in the session for a while: uncached lookups (missing records
		// are only cached briefly by the resolver) take seconds for a few dozen domains.
		$cache_key = $lc.'|'.$public_host.'|'.$mailhost;
		if(isset($dns_cache[$cache_key]) && $dns_cache[$cache_key]['t'] > time() - AUTODISCOVER_DNS_TTL) {
			$results = $dns_cache[$cache_key]['results'];
			$checked_at = min($checked_at, $dns_cache[$cache_key]['t']);
		} else {
			// Required: Outlook SRV and autoconfig; optional: RFC 6186/8314 SRV records
			$ac_cname = @dns_get_record('autoconfig.'.$domain, DNS_CNAME) ?: array();
			$results = array(
				array('name' => '_autodiscover._tcp', 'data' => "SRV   0 0 443 $public_host.", 'required' => true)
					+ autodiscover_eval_srv(@dns_get_record('_autodiscover._tcp.'.$domain, DNS_SRV) ?: array(), $public_host, 443),
				array('name' => 'autoconfig', 'data' => "CNAME $public_host.", 'required' => true)
					+ autodiscover_eval_host(autodiscover_ips('autoconfig.'.$domain), $public_ips, isset($ac_cname[0]['target']) ? $ac_cname[0]['target'] : ''),
				array('name' => '_imaps._tcp', 'data' => "SRV   0 1 993 $mailhost.", 'required' => false)
					+ autodiscover_eval_srv(@dns_get_record('_imaps._tcp.'.$domain, DNS_SRV) ?: array(), $mailhost, 993),
				array('name' => '_submissions._tcp', 'data' => "SRV   0 1 465 $mailhost.", 'required' => false)
					+ autodiscover_eval_srv(@dns_get_record('_submissions._tcp.'.$domain, DNS_SRV) ?: array(), $mailhost, 465),
				array('name' => '_submission._tcp', 'data' => "SRV   0 1 587 $mailhost.", 'required' => false)
					+ autodiscover_eval_srv(@dns_get_record('_submission._tcp.'.$domain, DNS_SRV) ?: array(), $mailhost, 587),
			);
			$dns_cache[$cache_key] = array('t' => time(), 'results' => $results);
		}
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
			} else {
				$class = $r['required'] ? 'label-danger' : 'label-default'; $mark = $r['required'] ? '✘' : '–';
			}
			$title = $r['state'] == 'wrong' ? ' title="'.$app->functions->htmlentities($wb['points_to_txt'].' '.$r['found']).'"' : '';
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
			'alias_target' => $app->functions->htmlentities($alias_target),
			'checks' => implode('', $checks),
			'wrong' => implode('<br>', $wrong),
			'zone' => $app->functions->htmlentities(implode("\n", $lines)),
			'zone_rows' => count($lines),
			'ok' => $ok ? 1 : 0,
			'state_wrong' => $state == 'wrong' ? 1 : 0,
			'_rank' => $state == 'ok' ? 2 : ($state == 'wrong' ? 1 : 0),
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
