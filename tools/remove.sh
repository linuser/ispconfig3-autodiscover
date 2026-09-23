#!/bin/sh
# Removes the extension from a server.
#   tools/remove.sh root@server               everything (cli.php purge), asks before removing
#   tools/remove.sh root@server --keep-config uninstall only; config, remote user and
#                                             certificates stay for a later installation
set -eu
target=${1:?usage: $0 user@host [--keep-config]}
cli=/usr/local/ispconfig/extensions/autodiscover/install/cli.php

if [ "${2:-}" = "--keep-config" ]; then
	ssh "$target" "php $cli uninstall"
	exit 0
fi

# Show the plan (changes nothing), then ask
ssh "$target" "php $cli purge"
printf '\nRemove all of this on %s? [y/N] ' "$target"
read -r answer
case "$answer" in
	y|Y|j|J|yes|ja) ssh "$target" "php $cli purge --yes" ;;
	*) echo "Nothing removed." ;;
esac
