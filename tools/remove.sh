#!/bin/sh
# Removes the extension from a server.
#   tools/remove.sh root@server               everything (cli.php purge), asks two questions first
#   tools/remove.sh root@server --keep-config uninstall only; config, remote user and
#                                             certificates stay for a later installation
set -eu
target=${1:?usage: $0 user@host [--keep-config]}
cli=/usr/local/ispconfig/extensions/autodiscover/install/cli.php

if [ "${2:-}" = "--keep-config" ]; then
	ssh "$target" "php $cli uninstall"
	exit 0
fi

# The server shows the plan and asks two questions (type "yes", then its hostname)
ssh -t "$target" "php $cli purge"
