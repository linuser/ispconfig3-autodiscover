<?php
/*
 * Renders one panel page of the extension against a stand-in for ISPConfig (nothing of
 * ISPConfig itself is needed or touched) and prints, as JSON, which template variables
 * and loops the page set, which SQL it ran, and every PHP warning or notice on the way.
 * tests/run.php compares that with the names the template uses, so a renamed
 * setVar(), a dropped language key or a typo in a template shows up without a panel.
 *
 * Usage: php tests/render.php <records|preview|info> [admin|client] [GET-JSON] [POST-JSON]
 */

$page = $argv[1] ?? 'records';
$role = $argv[2] ?? 'admin';
$_GET = json_decode($argv[3] ?? '{}', true) ?: [];
$_POST = json_decode($argv[4] ?? '{}', true) ?: [];
$_SERVER['REQUEST_METHOD'] = $_POST ? 'POST' : 'GET';

$errors = [];
set_error_handler(function ($no, $str, $file, $line) use (&$errors) {
	if (!(error_reporting() & $no)) return true; // silenced with @ on purpose
	$errors[] = basename($file) . ':' . $line . ' ' . $str;
	return true;
});

// --- the stand-in -----------------------------------------------------------------
final class RenderTpl {
	public array $vars = [];
	public array $loops = [];
	public array $includes = [];
	public function newTemplate($t) {}
	public function setInclude($k, $v) { $this->includes[$k] = $v; }
	public function setVar($k, $v = null) {
		foreach (is_array($k) ? $k : [$k => $v] as $name => $val) $this->vars[$name] = is_scalar($val) || $val === null ? $val : '(array)';
	}
	public function setLoop($name, $rows) { $this->loops[$name] = array_values((array) $rows); }
	public function pparse() {}
}
final class RenderAuth {
	public function __construct(private bool $admin) {}
	public function check_module_permissions($m) {}
	public function is_admin() { return $this->admin; }
}
final class RenderFunctions {
	public function check_language($l) { return 'en'; }
	public function htmlentities($s) { return htmlentities((string) $s, ENT_QUOTES, 'UTF-8'); }
}
final class RenderGetconf {
	public function get_server_config($id, $section) {
		return ['hostname' => $id == 2 ? 'mx2.hoster.tld' : 'server.hoster.tld', 'server_type' => 'nginx',
			'nginx_vhost_conf_dir' => '/etc/nginx/sites-available', 'nginx_vhost_conf_enabled_dir' => '/etc/nginx/sites-enabled',
			'vhost_conf_dir' => '/etc/apache2/sites-available', 'vhost_conf_enabled_dir' => '/etc/apache2/sites-enabled'];
	}
}
final class RenderTform {
	public function getAuthSQL($perm, $table = '') { return $table !== '' ? "($table.sys_userid = 2)" : '(sys_userid = 2)'; }
}
final class RenderDb {
	public array $queries = [];
	public function queryAllRecords($sql, ...$p) {
		$this->queries[] = $sql;
		if (str_contains($sql, 'FROM mail_domain') && str_contains($sql, 'DISTINCT server_id')) return [['server_id' => 1], ['server_id' => 2]];
		if (str_contains($sql, 'FROM mail_domain')) return [['domain' => 'kunde.test', 'server_id' => 1], ['domain' => 'zweite.test', 'server_id' => 2], ['domain' => 'leer.test', 'server_id' => 1]];
		if (str_contains($sql, 'FROM mail_user')) return [['domain' => 'kunde.test', 'cnt' => 3], ['domain' => 'zweite.test', 'cnt' => 1]];
		if (str_contains($sql, 'FROM server ')) return [['server_id' => 2, 'server_name' => 'web2.hoster.tld']];
		if (str_contains($sql, 'FROM remote_user')) return [];
		return [];
	}
	public function queryOneRecord($sql, ...$p) {
		$this->queries[] = $sql;
		if (str_contains($sql, 'FROM mail_domain')) return str_contains($p[0] ?? '', 'kunde.test') || str_contains($p[1] ?? '', 'kunde.test') ? ['domain' => 'kunde.test', 'server_id' => 1] : null;
		if (str_contains($sql, 'FROM mail_user')) return ['email' => 'max@kunde.test'];
		if (str_contains($sql, 'information_schema')) return ['n' => 1];
		if (str_contains($sql, 'FROM autodiscover_provision')) return ['server_id' => 2, 'api_url' => 'https://server.hoster.tld:8080/remote/json.php', 'api_user' => 'autodiscover_s2', 'api_password' => '', 'api_ca' => '', 'created' => 1700000000, 'picked_up' => 1700000100];
		if (str_contains($sql, 'FROM remote_user')) return ['remote_userid' => 5, 'remote_ips' => '10.0.0.2'];
		return null;
	}
}
final class RenderApp {
	public RenderTpl $tpl;
	public RenderAuth $auth;
	public RenderFunctions $functions;
	public RenderGetconf $getconf;
	public RenderTform $tform;
	public RenderDb $db;
	public $dbmaster;
	public function __construct(bool $admin) {
		$this->tpl = new RenderTpl();
		$this->auth = new RenderAuth($admin);
		$this->functions = new RenderFunctions();
		$this->getconf = new RenderGetconf();
		$this->tform = new RenderTform();
		$this->db = new RenderDb();
		$this->dbmaster = $this->db;
	}
	public function uses($n) {}
	public function tpl_defaults() {}
}

// --- a tree that looks like /usr/local/ispconfig/interface to the page --------------------
$src = realpath(__DIR__ . '/../autodiscover/interface/web/autodiscover');
$tmp = sys_get_temp_dir() . '/adrender_' . getmypid();
mkdir("$tmp/interface/lib", 0700, true);
mkdir("$tmp/interface/web", 0700, true);
mkdir("$tmp/conf", 0700, true);
exec('cp -R ' . escapeshellarg($src) . ' ' . escapeshellarg("$tmp/interface/web/autodiscover"));
file_put_contents("$tmp/interface/lib/config.inc.php", "<?php\ndefine('ISPC_APP_VERSION', '3.3.2p1');\n\$conf = ['server_id' => 1];\n");
file_put_contents("$tmp/interface/lib/app.inc.php", "<?php\n\$app = \$GLOBALS['app'];\n");
file_put_contents("$tmp/conf/public.json", json_encode([
	'public_host' => 'autodiscover.hoster.tld',
	'mail_hosts' => ['server.hoster.tld' => 'mail.hoster.tld'],
	'ports' => ['imaps' => 993, 'submissions' => 465, 'submission' => 587],
	// zweite.test is not in names: its autoconfig record renders as "certificate pending"
	'autoconfig_tls' => ['enabled' => true, 'prefixes' => ['autoconfig'], 'names' => ['autoconfig.kunde.test'], 'expires' => '2027-01-01'],
	'profile_signing' => ['enabled' => true, 'subject' => 'autodiscover.hoster.tld', 'expires' => '2027-01-01'],
	'version' => '0.17.5',
]));
file_put_contents("$tmp/conf/check.json", json_encode(['time' => time(), 'ispconfig' => '3.3.2p1', 'tested' => '3.3.2p1', 'worst' => 'warn',
	'results' => [['id' => 'ispconfig', 'level' => 'ok', 'msg' => 'ISPConfig 3.3.2p1'], ['id' => 'cert', 'level' => 'warn', 'msg' => 'certificate: 10 days left']]]));
putenv("AUTODISCOVER_CONF_DIR=$tmp/conf");

$GLOBALS['conf'] = ['server_id' => 1];
$app = new RenderApp($role === 'admin');
$GLOBALS['app'] = $app;
$_SESSION = ['s' => ['language' => 'en', 'user' => ['mailuser_id' => 0, 'typ' => $role === 'admin' ? 'admin' : 'user']]];
// DNS answers from a warm session cache: no network in the test
$now = time();
foreach ([['kunde.test', 'mail.hoster.tld'], ['zweite.test', 'mx2.hoster.tld'], ['leer.test', 'mail.hoster.tld']] as [$d, $mh]) {
	// key as in records.php: domain|public_host|mail host|Outlook way (srv, or ad with autodiscover_tls)
	$_SESSION['autodiscover_dns']["$d|autodiscover.hoster.tld|$mh|srv"] = ['t' => $now, 'results' => [
		['name' => '_autodiscover._tcp', 'data' => 'SRV   0 0 443 autodiscover.hoster.tld.', 'required' => true, 'state' => $d === 'zweite.test' ? 'wrong' : 'ok', 'found' => $d === 'zweite.test' ? '0 0 443 old.example.' : ''],
		['name' => 'autoconfig', 'data' => 'CNAME autodiscover.hoster.tld.', 'required' => true, 'state' => 'ok', 'found' => ''],
		['name' => '_imaps._tcp', 'data' => "SRV   0 1 993 $mh.", 'required' => false, 'state' => 'missing', 'found' => ''],
		['name' => '_submissions._tcp', 'data' => "SRV   0 1 465 $mh.", 'required' => false, 'state' => 'missing', 'found' => ''],
		['name' => '_submission._tcp', 'data' => "SRV   0 1 587 $mh.", 'required' => false, 'state' => 'missing', 'found' => ''],
	]];
}
$_SESSION['autodiscover_dns']['_public']['autodiscover.hoster.tld'] = ['t' => $now, 'ips' => ['192.0.2.1']];

chdir("$tmp/interface/web/autodiscover");
ob_start();
$fatal = null;
try {
	include "$tmp/interface/web/autodiscover/$page.php";
} catch (Throwable $e) {
	$fatal = get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
}
$out = ob_get_clean();
exec('rm -rf ' . escapeshellarg($tmp));

echo json_encode([
	'vars' => array_keys($app->tpl->vars),
	'loops' => array_map(fn($rows) => $rows ? array_keys($rows[0]) : [], $app->tpl->loops),
	'includes' => $app->tpl->includes,
	'queries' => $app->db->queries,
	'errors' => $errors,
	'fatal' => $fatal,
	'output' => substr($out, 0, 300),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
