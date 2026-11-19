#!/bin/sh
# End-to-end test of the apache template (PHP-FPM variant):
# apache -> php-fpm -> responder -> mock ISPConfig API. Needs httpd, php-fpm, php, openssl, curl.
here=$(cd "$(dirname "$0")/../.." && pwd)
. "$here/tests/e2e/common.sh"
HTTPD=${HTTPD:-httpd}
MODS=${APACHE_MODULES:-/usr/libexec/apache2}

setup_common
user=
[ "$(id -u)" = 0 ] && user="User $WEB_USER
Group $WEB_USER"
render_vhost "$here/autodiscover/apache/autodiscover.vhost.master" apache \
	| sed -e "s/\*:80>/*:$HTTP>/" -e "s/\*:443>/*:$HTTPS>/g" > "$tmp/vhost.conf"

cat > "$tmp/httpd.conf" <<CONF
ServerRoot "$tmp"
PidFile "$tmp/httpd.pid"
DefaultRuntimeDir "$tmp"
Mutex file:$tmp default
ErrorLog "$tmp/error.log"
LogLevel warn
Listen 127.0.0.1:$HTTP
Listen 127.0.0.1:$HTTPS
ServerName localhost
# the responder sets its content types itself
TypesConfig /dev/null
$(for m in mpm_prefork unixd authz_core mime rewrite alias headers proxy proxy_fcgi ssl; do
	# Debian builds some of them in (unixd), macOS loads all
	printf '<IfModule !%s_module>\n\tLoadModule %s_module %s/mod_%s.so\n</IfModule>\n' "$m" "$m" "$MODS" "$m"
done)
$user
# Stands in for Debian's 000-default.conf, which is loaded before the extension vhost
<VirtualHost *:$HTTP>
	ServerName default.test
	RewriteEngine On
	RewriteRule ^ - [R=410,L]
</VirtualHost>
Include "$tmp/vhost.conf"
# A website with auto-subdomain "*", loaded after the extension (100-kunde.de.vhost)
<VirtualHost *:$HTTP>
	ServerName kunde.de
	ServerAlias www.kunde.de *.kunde.de
	RewriteEngine On
	RewriteRule ^ - [R=403,L]
</VirtualHost>
CONF

$HTTPD -t -f "$tmp/httpd.conf"
$HTTPD -f "$tmp/httpd.conf" -k start || { cat "$tmp/error.log" 2>/dev/null; exit 1; }
server_stop='kill $(cat "$tmp/httpd.pid") 2>/dev/null || true'

run_checks
default_http_check
# Apache loads the extension first, so it wins over the website's *.kunde.de
check "apache: autoconfig beats website wildcard" 200 '<hostname>mail.hoster.tld</hostname>' \
	-H 'Host: autoconfig.kunde.de' "$H/mail/config-v1.1.xml?emailaddress=max@kunde.de"
rate_limit_check
finish
