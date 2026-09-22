#!/bin/sh
# Copies the extension to a server and enables it via the ISPConfig CLI.
# Usage: tools/deploy.sh root@server.example.com
set -eu
target=${1:?usage: $0 user@host}
here=$(cd "$(dirname "$0")/.." && pwd)

rsync -a --delete --exclude .DS_Store "$here/autodiscover/" "$target:/usr/local/ispconfig/extensions/autodiscover/"
ssh "$target" '
	chown -R ispconfig:ispconfig /usr/local/ispconfig/extensions/autodiscover
	chmod -R u=rwX,g=rX,o= /usr/local/ispconfig/extensions/autodiscover
	ispc extension enable autodiscover
'
