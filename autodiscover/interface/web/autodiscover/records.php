<?php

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
if(isset($_POST['search_status']) && in_array($_POST['search_status'], array('', 'ok', 'missing'), true)) {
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
	$public_ips = autodiscover_ips($public_host);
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

		$sid = $d['server_id'];
		if(!isset($hosts[$sid])) {
			$server = $app->getconf->get_server_config($sid, 'server');
			$hosts[$sid] = isset($mail_hosts[$server['hostname']]) ? $mail_hosts[$server['hostname']] : $server['hostname'];
		}
		$domain = $d['domain'];
		$mailhost = $hosts[$sid];

		$srv_ok = autodiscover_srv_ok('_autodiscover._tcp.'.$domain, $public_host);
		$ac_ips = autodiscover_ips('autoconfig.'.$domain);
		$ac_ok = !empty($ac_ips) && !array_diff($ac_ips, $public_ips);
		$ok = $srv_ok && $ac_ok;

		// The summary always counts the domains that need autodiscover: those with mailboxes
		if($mailboxes > 0) {
			$total++;
			if($ok) $complete++;
		}
		// Autodiscover only helps where someone can log in
		if($search['mailboxes'] == 'with' && $mailboxes == 0) continue;
		if($search['domain'] != '' && stripos($domain, $search['domain']) === false) continue;
		if($search['status'] == 'ok' && !$ok) continue;
		if($search['status'] == 'missing' && $ok) continue;

		// Zone file lines with names relative to the zone, as the Hetzner DNS Robot
		// (and most zone editors) expect them. Required: Outlook SRV and autoconfig;
		// optional: RFC 6186/8314 SRV records for IMAP and submission.
		$records = array(
			array('name' => '_autodiscover._tcp', 'data' => "SRV   0 0 443 $public_host.", 'ok' => $srv_ok, 'required' => true),
			array('name' => 'autoconfig', 'data' => "CNAME $public_host.", 'ok' => $ac_ok, 'required' => true),
			array('name' => '_imaps._tcp', 'data' => "SRV   0 1 993 $mailhost.", 'ok' => autodiscover_srv_ok('_imaps._tcp.'.$domain, $mailhost), 'required' => false),
			array('name' => '_submissions._tcp', 'data' => "SRV   0 1 465 $mailhost.", 'ok' => autodiscover_srv_ok('_submissions._tcp.'.$domain, $mailhost), 'required' => false),
			array('name' => '_submission._tcp', 'data' => "SRV   0 1 587 $mailhost.", 'ok' => autodiscover_srv_ok('_submission._tcp.'.$domain, $mailhost), 'required' => false),
		);
		$missing = array();
		$checks = array();
		foreach($records as $r) {
			if(!$r['ok']) $missing[] = str_pad($r['name'], 20).'IN '.$r['data'];
			$class = $r['ok'] ? 'label-success' : ($r['required'] ? 'label-danger' : 'label-default');
			$mark = $r['ok'] ? '✔' : ($r['required'] ? '✘' : '–');
			$checks[] = '<span class="label '.$class.'" style="display: inline-block; margin: 0 4px 4px 0; white-space: nowrap;">'.$mark.' '.$app->functions->htmlentities($r['name']).'</span>';
		}
		$rows[] = array(
			'domain' => $app->functions->htmlentities($domain),
			'mailhost' => $app->functions->htmlentities($mailhost),
			'mailboxes' => $mailboxes,
			'alias_target' => $app->functions->htmlentities($alias_target),
			'checks' => implode('', $checks),
			'zone' => $app->functions->htmlentities(implode("\n", $missing)),
			'zone_rows' => count($missing),
			'ok' => $ok ? 1 : 0,
			'_domain' => $domain,
			'_mailhost' => $mailhost,
			'_mailboxes' => $mailboxes,
		);
	}

	$key = $search['orderby'];
	usort($rows, function($a, $b) use ($key) {
		if($key == 'status' && $a['ok'] != $b['ok']) return $a['ok'] - $b['ok'];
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
foreach(array('' => $wb['all_txt'], 'ok' => $wb['ok_txt'], 'missing' => $wb['missing_txt']) as $value => $label) {
	$options .= '<option value="'.$value.'"'.($search['status'] === $value ? ' selected="selected"' : '').'>'.$app->functions->htmlentities($label).'</option>';
}
$app->tpl->setVar('search_status', $options);
$options = '';
foreach(array('with' => $wb['with_mailboxes_txt'], 'all' => $wb['all_txt']) as $value => $label) {
	$options .= '<option value="'.$value.'"'.($search['mailboxes'] === $value ? ' selected="selected"' : '').'>'.$app->functions->htmlentities($label).'</option>';
}
$app->tpl->setVar('search_mailboxes', $options);
$app->tpl->setVar('summary_txt', sprintf($wb['summary_txt'], $complete, $total));
$app->tpl->setVar('all_complete', $total > 0 && $complete == $total ? 1 : 0);
$app->tpl->setVar('ordered_'.$search['orderby'], $search['dir']);

$app->tpl_defaults();
$app->tpl->pparse();

function autodiscover_srv_ok($name, $target) {
	foreach((@dns_get_record($name, DNS_SRV) ?: array()) as $r) {
		if(strcasecmp(rtrim($r['target'], '.'), $target) == 0) return true;
	}
	return false;
}

function autodiscover_ips($host) {
	$ips = array();
	foreach((@dns_get_record($host, DNS_A | DNS_AAAA) ?: array()) as $r) {
		$ips[] = isset($r['ip']) ? $r['ip'] : $r['ipv6'];
	}
	sort($ips);
	return $ips;
}
