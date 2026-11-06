#!/bin/sh
# Multiserver: the other servers reach autodiscover_provision only through the view
# autodiscover_provision_own. Against a real MariaDB (CI service or $DB_HOST):
# ispcsrv2 sees and changes only its own row, cannot read or redirect server 3,
# cannot move its row, cannot touch the table. Needs the mariadb client and root.
set -eu
here=$(cd "$(dirname "$0")/../.." && pwd)
host=${DB_HOST:-mariadb}
db=adviewtest
# destructive (drops the test database and the accounts ispcsrv2/ispcsrv3): only against the
# CI service or a local throwaway server, never a real master by accident
case "$host" in mariadb|127.0.0.1|localhost|::1) ;; *) [ "${E2E_DESTRUCTIVE:-}" = 1 ] || { echo "refusing DB_HOST=$host (set E2E_DESTRUCTIVE=1 for a throwaway server)"; exit 2; };; esac
# passwords via the environment, not on the command line (ps)
m() { MYSQL_PWD=${DB_ROOT_PASSWORD:-root} mariadb -h "$host" -u root "$@"; }
s2() { MYSQL_PWD=x2 mariadb -h "$host" -u ispcsrv2 "$db" "$@"; }
fail=0
expect() { # name, expected, actual
	if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: expected [$2] got [$3]"; fail=1; fi
}

for i in $(seq 1 60); do m -e 'select 1' >/dev/null 2>&1 && break; sleep 1; done
m -e "DROP DATABASE IF EXISTS $db; CREATE DATABASE $db"
m "$db" < "$here/autodiscover/install/provision.sql"
m "$db" -e "INSERT INTO autodiscover_provision VALUES (2,'https://m/remote/json.php','autodiscover_s2','pw2','',1,0),(3,'https://m/remote/json.php','autodiscover_s3','pw3','',1,0);
  CREATE USER IF NOT EXISTS 'ispcsrv2'@'%' IDENTIFIED BY 'x2'; CREATE USER IF NOT EXISTS 'ispcsrv3'@'%' IDENTIFIED BY 'x3';"
# the grants exactly as provision.inc.php builds them
php -r 'require "'"$here"'/autodiscover/install/provision.inc.php"; foreach(autodiscover_provision::grantStatements("'"$db"'", [["User"=>"ispcsrv2","Host"=>"%"],["User"=>"ispcsrv3","Host"=>"%"]]) as $q) echo $q, ";\n";' \
	| while IFS= read -r q; do m -e "$q" 2>/dev/null || case "$q" in REVOKE*) ;; *) echo "grant failed: $q"; exit 1;; esac; done

expect "server 2 sees only its row" "2" "$(s2 -N -e 'select group_concat(server_id) from autodiscover_provision_own')"
expect "server 2 cannot read the waiting password of server 3" "" "$(s2 -N -e 'select api_password from autodiscover_provision_own where server_id=3')"
s2 -e "update autodiscover_provision_own set api_password='', picked_up=5 where server_id=2"
expect "server 2 acknowledges its own row" "|5" "$(m -N "$db" -e 'select api_password, picked_up from autodiscover_provision where server_id=2' | tr '\t' '|')"
s2 -e "update autodiscover_provision_own set api_url='https://evil/' where server_id=3"
expect "server 2 cannot redirect server 3" "https://m/remote/json.php" "$(m -N "$db" -e 'select api_url from autodiscover_provision where server_id=3')"
expect "server 2 cannot move its row to id 3" "fail" "$(s2 -e 'update autodiscover_provision_own set server_id=3' >/dev/null 2>&1 && echo ok || echo fail)"
expect "server 2 cannot insert a row for server 3" "fail" "$(s2 -e 'insert into autodiscover_provision_own (server_id) values (3)' >/dev/null 2>&1 && echo ok || echo fail)"
s2 -e "delete from autodiscover_provision_own" >/dev/null 2>&1 || true
expect "server 2 cannot delete" "2" "$(m -N "$db" -e 'select count(*) from autodiscover_provision')"
expect "server 2 cannot read the table" "fail" "$(s2 -e 'select * from autodiscover_provision' >/dev/null 2>&1 && echo ok || echo fail)"
m "$db" -e "update autodiscover_provision set api_password='', picked_up=0 where server_id=2"
expect "server 2 can ask for new credentials (insert its own id after a purge of the row)" "ok" "$(m "$db" -e 'delete from autodiscover_provision where server_id=2' && s2 -e 'insert into autodiscover_provision_own (server_id) values (2)' >/dev/null 2>&1 && echo ok || echo fail)"
m -e "DROP DATABASE $db; DROP USER 'ispcsrv2'@'%'; DROP USER 'ispcsrv3'@'%'"
[ "$fail" = 0 ] && echo "provision view: all passed" || { echo "provision view: FAILED"; exit 1; }
