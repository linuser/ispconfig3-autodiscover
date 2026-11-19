# Shared parts of the end-to-end tests, sourced by apache.sh and nginx.sh:
# responder, config, php-fpm, mock ISPConfig API and the checks.
# Expects: $here (repo root). Sets: $tmp, $H, $S, $fail.

set -eu
tmp=$(mktemp -d)
HTTP=${HTTP_PORT:-18080} HTTPS=${HTTPS_PORT:-18443} API=${API_PORT:-18099}
PHP=${PHP:-php}
PHP_FPM=${PHP_FPM:-php-fpm}
# As root (e.g. on a server) PHP runs unprivileged, like the ispapps pool
FPM_USER=${FPM_USER:-nobody}
WEB_USER=${WEB_USER:-www-data}
fail=0
server_stop=:

cleanup() {
	eval "$server_stop"
	[ -f "$tmp/fpm.pid" ] && kill "$(cat "$tmp/fpm.pid")" 2>/dev/null || true
	[ -n "${api_pid:-}" ] && { kill "$api_pid"; wait "$api_pid"; } 2>/dev/null || true
	rm -rf "$tmp"
}
trap cleanup EXIT

setup_common() {
	chmod 755 "$tmp"
	cp -r "$here/autodiscover/responder" "$tmp/root"
	chmod -R a+rX "$tmp/root"
	mkdir -m 0700 "$tmp/cache"
	mkdir -p "$tmp/acme/.well-known/acme-challenge"
	echo acme-token-ok > "$tmp/acme/.well-known/acme-challenge/e2e-token"
	chmod -R a+rX "$tmp/acme"
	openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=autodiscover.test \
		-keyout "$tmp/key.pem" -out "$tmp/cert.pem" 2>/dev/null
	openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=autoconfig.kunde.de \
		-addext "subjectAltName=DNS:autoconfig.kunde.de" \
		-keyout "$tmp/ac-key.pem" -out "$tmp/ac-cert.pem" 2>/dev/null

	cat > "$tmp/config.php" <<PHP
<?php return [
	'public_host' => 'autodiscover.test',
	'api_url' => 'http://127.0.0.1:$API/json.php',
	'api_user' => 'autodiscover', 'api_password' => 'secret', 'api_verify_tls' => false,
	'ports' => ['imaps' => 993, 'submissions' => 465, 'submission' => 587],
	'mail_hosts' => ['mx.hoster.tld' => 'mail.hoster.tld'],
	'cache_ttl' => 300, 'cache_dir' => '$tmp/cache', 'expose_custom_login' => false,
	// all requests come from 127.0.0.1: limit it too, high enough for the checks before rate_limit_check
	'rate_limit' => [60 => 80], 'rate_limit_exempt' => [],
	// the e2e checks exercise the port-80 path too (legacy mode, off by default)
	'autoconfig_http' => true,
];
PHP
	chmod 644 "$tmp/config.php"

	fpm_user=
	if [ "$(id -u)" = 0 ]; then
		chown "$FPM_USER" "$tmp/cache"
		fpm_user="user = $FPM_USER
listen.owner = $WEB_USER
listen.mode = 0600"
	fi
	cat > "$tmp/fpm.conf" <<CONF
[global]
pid = $tmp/fpm.pid
error_log = $tmp/fpm.log
daemonize = yes
[apps]
$fpm_user
listen = $tmp/apps.sock
pm = static
pm.max_children = 2
env[AUTODISCOVER_CONFIG] = $tmp/config.php
catch_workers_output = yes
; same limits as the pool the installer creates (autodiscover_installer::pool_config)
php_admin_value[open_basedir] = $tmp
php_admin_flag[display_errors] = off
php_admin_flag[file_uploads] = off
php_admin_flag[allow_url_fopen] = off
CONF
	$PHP_FPM -y "$tmp/fpm.conf"

	MOCK_STATE="$tmp/logins" $PHP -S "127.0.0.1:$API" -t "$here/tests/e2e" "$here/tests/e2e/mock-api.php" >/dev/null 2>&1 &
	api_pid=$!
}

# Renders a vhost template exactly like the installer does. $1 template, $2 extra PHP array expression
render_vhost() {
	$PHP -r '
		class extension_installer_base {}
		require $argv[1];
		$vars = array("{PUBLIC_HOST}" => "autodiscover.test", "{ROOT}" => $argv[2]."/root",
			"{SSL_CERT}" => $argv[2]."/cert.pem", "{SSL_KEY}" => $argv[2]."/key.pem",
			"{FPM_SOCKET}" => $argv[2]."/apps.sock")
			+ ($argv[4] === "apache" ? autodiscover_installer::apache_php_handler("fpm", $argv[2]."/apps.sock") : array());
		echo strtr(file_get_contents($argv[3]), $vars);
		// like installer::write_vhost() with autoconfig_tls on
		require $argv[5];
		echo autodiscover_autoconfig_tls::vhostBlock($argv[4], autodiscover_autoconfig_tls::certNames(file_get_contents($argv[2]."/ac-cert.pem")),
			$argv[2]."/ac-cert.pem", $argv[2]."/ac-key.pem", $vars);
	' "$here/autodiscover/install/installer.php" "$tmp" "$1" "$2" "$here/autodiscover/install/autoconfig_tls.inc.php" \
		| sed "s#/usr/local/ispconfig/interface/acme#$tmp/acme#g"
}

check() { # name expected_status expected_substring curl-args... (substring also matched against the headers)
	name=$1 want=$2 needle=$3; shift 3
	out=$(curl -sk -D "$tmp/headers" -o "$tmp/body" -w '%{http_code}' "$@") || true
	if [ "$out" = "$want" ] && cat "$tmp/headers" "$tmp/body" | grep -q -- "$needle"; then
		echo "ok   $name"
	else
		echo "FAIL $name (status $out)"; sed 's/^/     /' "$tmp/body" | head -5; fail=$((fail+1))
	fi
}

# The server under test must answer like this:
#  - default vhost (loaded first) answers unknown hosts with 410
#  - website kunde.de / www.kunde.de answers with 403
run_checks() {
	sleep 1
	H="http://127.0.0.1:$HTTP" S="https://127.0.0.1:$HTTPS"
	check "tb via autoconfig.<domain> (http), mail host mapped" 200 '<hostname>mail.hoster.tld</hostname>' \
		-H 'Host: autoconfig.kunde.de' "$H/mail/config-v1.1.xml?emailaddress=max@kunde.de"
	check "tb well-known path" 200 '%EMAILADDRESS%' \
		-H 'Host: autoconfig.kunde.de' "$H/.well-known/autoconfig/mail/config-v1.1.xml"
	check "no settings for a mailbox that does not exist" 404 'Unknown mail domain' \
		-H 'Host: autoconfig.kunde.de' "$H/mail/config-v1.1.xml?emailaddress=gibtsnicht@kunde.de"
	check "no apple profile for a mailbox that does not exist" 404 'Unknown mail domain' \
		-H 'Host: autodiscover.test' "$S/email.mobileconfig?email=gibtsnicht@kunde.de"
	check "tb unknown domain" 404 'Unknown mail domain' \
		-H 'Host: autoconfig.fremd.de' "$H/mail/config-v1.1.xml?emailaddress=a@fremd.de"
	check "outlook POST, mixed case path (https)" 200 '<LoginName>max@kunde.de</LoginName>' \
		-H 'Host: autodiscover.test' -H 'Content-Type: text/xml' \
		--data '<Autodiscover><Request><EMailAddress>max@kunde.de</EMailAddress></Request></Autodiscover>' \
		"$S/Autodiscover/Autodiscover.xml"
	check "outlook v2 json" 200 '"Protocol":"AutodiscoverV1"' \
		-H 'Host: autodiscover.test' "$S/autodiscover/autodiscover.json?Email=max@kunde.de&Protocol=AutodiscoverV1"
	check "apple from firefox on iphone: open-in-safari page" 200 'x-safari-https://' \
		-A 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/132.0 Mobile/15E148 Safari/605.1.15' \
		-H 'Host: autodiscover.test' "$S/email.mobileconfig?email=max@kunde.de"
	check "apple mobileconfig" 200 'com.apple.mail.managed' \
		-H 'Host: autodiscover.test' "$S/email.mobileconfig?email=max@kunde.de"
	check "http: outlook redirected to https" 302 'ocation: https://autodiscover.test/autodiscover/autodiscover.xml' -X POST --data '<EMailAddress>max@kunde.de</EMailAddress>' \
		-H 'Host: autodiscover.kunde.de' "$H/autodiscover/autodiscover.xml"
	check "http: apple profile not served" 404 '' -H 'Host: autoconfig.kunde.de' "$H/email.mobileconfig?email=max@kunde.de"
	check "http: outlook v2 not served" 404 '' -H 'Host: autoconfig.kunde.de' "$H/autodiscover/autodiscover.json?Email=max@kunde.de&Protocol=AutodiscoverV1"
	check "custom login not exposed by default" 200 '<LoginName>custom@kunde.de</LoginName>' \
		-H 'Host: autodiscover.test' --data '<EMailAddress>custom@kunde.de</EMailAddress>' "$S/autodiscover/autodiscover.xml"
	check "setup page (https)" 200 '<code>mail.hoster.tld</code>' -H 'Host: autodiscover.test' -H 'Accept-Language: de' "$S/setup?email=max@kunde.de"
	check "setup page over http redirects to https" 302 'ocation: https://autodiscover.test/setup?email=max%40kunde.de' -H 'Host: autoconfig.kunde.de' "$H/setup?email=max@kunde.de"
	check "thunderbird for android: no address, host only" 200 '%EMAILADDRESS%' -H 'Host: autoconfig.kunde.de' "$H/mail/config-v1.1.xml"
	check "autoconfig.<domain> over https, certificate verified" 200 '%EMAILADDRESS%' \
		--cacert "$tmp/ac-cert.pem" --resolve "autoconfig.kunde.de:$HTTPS:127.0.0.1" "https://autoconfig.kunde.de:$HTTPS/mail/config-v1.1.xml"
	# the TLS block routes only the autoconfig paths to PHP: this 404 comes from the web server itself
	check "autoconfig https serves nothing else" 404 '' \
		--cacert "$tmp/ac-cert.pem" --resolve "autoconfig.kunde.de:$HTTPS:127.0.0.1" "https://autoconfig.kunde.de:$HTTPS/email.mobileconfig?email=max@kunde.de"
	check "acme challenge served on port 80" 200 'acme-token-ok' -H 'Host: autodiscover.test' "$H/.well-known/acme-challenge/e2e-token"
	# a web-server 404 (no X-Autodiscover header): the request never reached PHP
	check "index.php not reachable directly" 404 '' -H 'Host: autodiscover.test' "$S/index.php"
	check "lib not reachable" 404 '' -H 'Host: autodiscover.test' "$S/lib/lookup.inc.php"
	check "config not reachable" 404 '' -H 'Host: autodiscover.test' "$S/../config.php"
	for p in index.php lib/lookup.inc.php; do
		if curl -sk -D - -o /dev/null -H 'Host: autodiscover.test' "$S/$p" | grep -qi 'x-autodiscover'; then echo "FAIL $p reached the responder"; fail=$((fail+1)); fi
	done
	check "outlook v2 path form (…/v1.0/<address>) reaches the responder" 200 '"Protocol":"AutodiscoverV1"' \
		-H 'Host: autodiscover.test' "$S/autodiscover/autodiscover.json/v1.0/max%40kunde.de?Protocol=AutodiscoverV1&RedirectCount=1"
	check "hsts on https" 200 'trict-Transport-Security' -H 'Host: autodiscover.test' "$S/setup?email=max@kunde.de"
	check "website of the domain keeps its hosts" 403 '' -H 'Host: www.kunde.de' "$H/mail/config-v1.1.xml?emailaddress=max@kunde.de"
	check "unknown hosts go to the default vhost" 410 '' -H 'Host: irgendwas.test' "$H/"

	for i in 1 2 3 4 5; do
		curl -s -o /dev/null -H 'Host: autoconfig.fremd.de' "$H/mail/config-v1.1.xml?emailaddress=a$i@fremd$i.de"
	done
	logins=$(cat "$tmp/logins")
	if [ "$logins" = 1 ]; then echo "ok   api session reused (1 login for all requests)"; else echo "FAIL api logins: $logins"; fail=$((fail+1)); fi
	if [ -z "$(ls -A "$tmp/cache" | grep -v -e '^session$' -e '^domain_' -e '^rl_')" ] && [ "$(ls -A "$tmp/cache" | grep -v '^rl_' | wc -l | tr -d ' ')" -le 2 ]; then
		echo "ok   cache holds only session + hosted domains"
	else
		echo "FAIL cache contents: $(ls "$tmp/cache" | tr '\n' ' ')"; fail=$((fail+1))
	fi
}

# Production default: autoconfig over plain HTTP is off. Flip the config (read per request) and
# make sure port 80 is refused by the responder itself (header present), not by the web server.
default_http_check() {
	sed -i.bak "s/'autoconfig_http' => true/'autoconfig_http' => false/" "$tmp/config.php"
	sleep 3 # opcache revalidates file timestamps every 2 s
	check "default config: thunderbird over http refused by the responder (403 + header)" 403 'X-Autodiscover: responder' \
		-H 'Host: autoconfig.kunde.de' "$H/mail/config-v1.1.xml?emailaddress=max@kunde.de"
	check "default config: https autoconfig still answers" 200 '%EMAILADDRESS%' \
		--cacert "$tmp/ac-cert.pem" --resolve "autoconfig.kunde.de:$HTTPS:127.0.0.1" "https://autoconfig.kunde.de:$HTTPS/mail/config-v1.1.xml"
	mv "$tmp/config.php.bak" "$tmp/config.php"
	sleep 3 # and back, before the next checks
}

# Last check of a run: uses up the quota of 127.0.0.1 (80 per minute), expects 429.
# Asks until the limit hits, so a minute boundary during the run does not matter.
rate_limit_check() {
	i=0 out=
	while [ $i -lt 200 ] && [ "$out" != 429 ]; do
		out=$(curl -s -D "$tmp/headers" -o "$tmp/body" -w '%{http_code}' -H 'Host: autoconfig.kunde.de' "$H/mail/config-v1.1.xml?emailaddress=max@kunde.de")
		i=$((i+1))
	done
	if [ "$out" = 429 ] && grep -qi '^retry-after: [0-9]' "$tmp/headers" && [ $i -gt 30 ]; then
		echo "ok   rate limit: 429 with Retry-After"
	else
		echo "FAIL rate limit (status $out)"; fail=$((fail+1))
	fi
}

finish() {
	if [ $fail -ne 0 ]; then
		echo; echo "--- server log"; cat "$tmp"/error.log 2>/dev/null; echo "--- fpm.log"; cat "$tmp/fpm.log" 2>/dev/null
		exit 1
	fi
	echo; echo "all passed"
}
