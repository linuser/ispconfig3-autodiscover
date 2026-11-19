#!/bin/sh
# End-to-end test of the nginx template:
# nginx -> php-fpm -> responder -> mock ISPConfig API. Needs nginx, php-fpm, php, openssl, curl.
# Runs its own nginx on 127.0.0.1 only; a running system nginx is not touched.
here=$(cd "$(dirname "$0")/../.." && pwd)
. "$here/tests/e2e/common.sh"
NGINX=${NGINX:-nginx}
FASTCGI_PARAMS=${FASTCGI_PARAMS:-/etc/nginx/fastcgi_params}

setup_common
cp "$FASTCGI_PARAMS" "$tmp/fastcgi_params"
render_vhost "$here/autodiscover/nginx/autodiscover.vhost.master" nginx \
	| sed -e "s/listen 80;/listen 127.0.0.1:$HTTP;/" -e "s/listen 443 ssl;/listen 127.0.0.1:$HTTPS ssl;/g" \
		-e '/listen \[::\]/d' > "$tmp/999-ispconfig-autodiscover.vhost"

user=
[ "$(id -u)" = 0 ] && user="user $WEB_USER;"
cat > "$tmp/nginx.conf" <<CONF
$user
pid $tmp/nginx.pid;
error_log $tmp/error.log warn;
worker_processes 1;
events { worker_connections 64; }
http {
	access_log off;
	client_body_temp_path $tmp/body_tmp;
	fastcgi_temp_path $tmp/fastcgi_tmp;
	proxy_temp_path $tmp/proxy_tmp;
	uwsgi_temp_path $tmp/uwsgi_tmp;
	scgi_temp_path $tmp/scgi_tmp;

	# Like ISPConfig's website vhosts, which sort before the extension (100-*.vhost)
	server {
		listen 127.0.0.1:$HTTP;
		server_name default.test;
		return 410;
	}
	server {
		listen 127.0.0.1:$HTTP;
		server_name kunde.de www.kunde.de;
		return 403;
	}
	include $tmp/999-ispconfig-autodiscover.vhost;
}
CONF

$NGINX -t -p "$tmp" -c "$tmp/nginx.conf"
$NGINX -p "$tmp" -c "$tmp/nginx.conf"
server_stop='kill $(cat "$tmp/nginx.pid") 2>/dev/null || true'

run_checks
default_http_check
# Known nginx limitation (README): a website with *.kunde.de wins over the regex
rate_limit_check
finish
