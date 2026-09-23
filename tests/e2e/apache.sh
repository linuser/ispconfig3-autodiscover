#!/bin/sh
# End-to-end test of the apache template (PHP-FPM variant):
# apache -> php-fpm -> responder -> mock ISPConfig API. Needs httpd, php-fpm, php, openssl, curl.
here=$(cd "$(dirname "$0")/../.." && pwd)
. "$here/tests/e2e/common.sh"
HTTPD=${HTTPD:-httpd}
MODS=${APACHE_MODULES:-/usr/libexec/apache2}

setup_common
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
LoadModule mpm_prefork_module $MODS/mod_mpm_prefork.so
LoadModule unixd_module $MODS/mod_unixd.so
LoadModule authz_core_module $MODS/mod_authz_core.so
LoadModule mime_module $MODS/mod_mime.so
LoadModule rewrite_module $MODS/mod_rewrite.so
LoadModule alias_module $MODS/mod_alias.so
LoadModule proxy_module $MODS/mod_proxy.so
LoadModule proxy_fcgi_module $MODS/mod_proxy_fcgi.so
LoadModule ssl_module $MODS/mod_ssl.so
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
$HTTPD -f "$tmp/httpd.conf" -k start
server_stop='kill $(cat "$tmp/httpd.pid") 2>/dev/null || true'

run_checks
# Apache loads the extension first, so it wins over the website's *.kunde.de
check "apache: autoconfig beats website wildcard" 200 '<hostname>mail.hoster.tld</hostname>' \
	-H 'Host: autoconfig.kunde.de' "$H/mail/config-v1.1.xml?emailaddress=max@kunde.de"
finish
