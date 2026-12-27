#!/usr/bin/env bash
set -euo pipefail

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SRC_DIR="$REPO_DIR/upload/src/addons/S4ME/SearchFixes"
XF_DIR="${XF_DIR:-/var/www/xenforo}"
DEST_DIR="$XF_DIR/src/addons/S4ME/SearchFixes"

usage() {
	echo "Usage: $0 [push|pull]"
	echo "  push (default): sync repo -> $DEST_DIR"
	echo "  pull          : sync $DEST_DIR -> repo (excluding build artifacts and empty _data/*.xml files)"
	exit 1
}

prune_empty_data_xml() {
	local data_dir="$1/_data"
	[ -d "$data_dir" ] || return 0
	php -r '
		$dir = $argv[1];
		foreach (glob($dir . "/*.xml") ?: [] as $file) {
			$xml = @simplexml_load_file($file);
			if ($xml !== false && $xml->count() === 0) {
				unlink($file);
			}
		}
	' "$data_dir"
}

MODE="${1:-push}"

case "$MODE" in
	push)
		umask 0002
		mkdir -p "$DEST_DIR"
		rsync -rl --delete \
			--exclude '_build/' \
			--exclude '_releases/' \
			--exclude 'hashes.json' \
			--no-o --no-g --no-p --chmod=Dg+rwx,Do+rx,Fg+rw,Fo+r \
			"$SRC_DIR/" "$DEST_DIR/"
		echo "Synced repo -> $DEST_DIR"
		;;
	pull)
		rsync -rl --delete \
			--exclude '_build/' \
			--exclude '_releases/' \
			--exclude 'hashes.json' \
			"$DEST_DIR/" "$SRC_DIR/"
		prune_empty_data_xml "$SRC_DIR"
		echo "Synced $DEST_DIR -> repo (pruned empty _data/*.xml)"
		;;
	*)
		usage
		;;
esac
