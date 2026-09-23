<?php

/*
 * ISPConfig autodiscover extension
 * Copyright (c) 2026, Alexander Fox. BSD 3-Clause License, see LICENSE.
 */

$module['name'] = 'autodiscover';
$module['title'] = 'Autodiscover';
$module['template'] = 'module.tpl.htm';
$module['startpage'] = 'autodiscover/records.php';
$module['tab_width'] = '';
$module['order'] = '85';
// Bootstrap Icons, supported in the main navigation since ISPConfig 3.3 (class bi-icon)
$module['icon'] = 'bi-icon bi bi-envelope-at';

$items = array();
$items[] = array(
	'title' => 'DNS records',
	'target' => 'content',
	'link' => 'autodiscover/records.php',
	'html_id' => 'autodiscover_records'
);
$items[] = array(
	'title' => 'Preview',
	'target' => 'content',
	'link' => 'autodiscover/preview.php',
	'html_id' => 'autodiscover_preview'
);
$items[] = array(
	'title' => 'Info',
	'target' => 'content',
	'link' => 'autodiscover/info.php',
	'html_id' => 'autodiscover_info'
);

$module['nav'][] = array(
	'title' => 'Autodiscover',
	'open' => 1,
	'items' => $items
);
unset($items);
