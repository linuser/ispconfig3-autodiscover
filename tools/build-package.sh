#!/bin/sh
# Builds the package in the format of the ISPConfig extension repository:
#   dist/autodiscover-<version>.pkg   zip with the extension directory
#   dist/autodiscover-<version>.sha256
#   dist/autodiscover-<version>.json  metadata as listed by repo.ispconfig.com/api/v1/list/
set -eu
here=$(cd "$(dirname "$0")/.." && pwd)
version=$(cat "$here/autodiscover/version")
name=autodiscover
dist="$here/dist"
mkdir -p "$dist"
pkg="$dist/$name-$version.pkg"
rm -f "$pkg"

# The installer accepts a nested directory named like the extension
(cd "$here" && zip -qr -X "$pkg" "$name" -x "$name/active" "$name/license" "$name/dbversion" '*.DS_Store')

if command -v shasum >/dev/null 2>&1; then sha=$(shasum -a 256 "$pkg" | cut -d' ' -f1); else sha=$(sha256sum "$pkg" | cut -d' ' -f1); fi
[ -n "$sha" ] || { echo "sha256 failed" >&2; exit 1; }
echo "$sha  $name-$version.pkg" > "$dist/$name-$version.sha256"

cat > "$dist/$name-$version.json" <<JSON
{
	"name": "$name",
	"title": "Autodiscover for mail clients",
	"version": "$version",
	"date": "$(date +%Y-%m-%d)",
	"ispconfig_version": "3.3",
	"os": "all",
	"dependencies": "",
	"license": "n",
	"trial": 0,
	"description": "Automatic mail client setup for all mail domains: Thunderbird (autoconfig), Outlook (autodiscover) and Apple Mail (configuration profile). Panel pages to check the DNS records per domain and to preview what clients get.",
	"postinstall_info": "Enable the module <b>autodiscover</b> for the admin user under <b><i>System > CP Users</i></b>, log in again and open <b><i>Autodiscover</i></b>. Requires PHP 8.1 or newer in the apps pool.",
	"free_limits": "Completely free, no limitations.",
	"link": "",
	"sha256": "$sha"
}
JSON
echo "$pkg"
echo "sha256 $sha"
