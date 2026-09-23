#!/bin/sh
# Copies the extension to a server and enables it.
# Not via "ispc extension enable": that only accepts extensions from the official repository.
# Usage: tools/deploy.sh root@server.example.com
set -eu
target=${1:?usage: $0 user@host}
here=$(cd "$(dirname "$0")/.." && pwd)

# active/license/dbversion are state files of the extension framework on the server
rsync -a --delete --exclude .DS_Store --exclude /active --exclude /license --exclude /dbversion \
	"$here/autodiscover/" "$target:/usr/local/ispconfig/extensions/autodiscover/"
ssh "$target" '
	chown -R ispconfig:ispconfig /usr/local/ispconfig/extensions/autodiscover
	chmod -R u=rwX,g=rX,o= /usr/local/ispconfig/extensions/autodiscover
	php /usr/local/ispconfig/extensions/autodiscover/install/cli.php install
'
