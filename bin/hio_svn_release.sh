#!/usr/bin/env bash
# One-command wordpress.org release: builds trunk/, tags/<version>/ and assets/ from
# the committed plugin folder + wp-org-assets/ and commits them to the plugin's SVN repo.
#   bin/hio_svn_release.sh [--dry-run]
# The SVN password is read from `ops secret get wporg-svn-password` (user: wikssq).
# --dry-run builds and verifies the tree in a temp dir, prints what would be committed, commits nothing.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
SLUG=hole-in-one-migration
SVN_URL=https://plugins.svn.wordpress.org/$SLUG
SVN_USER=${SVN_USER:-wikssq}
DRY=0; [ "${1:-}" = "--dry-run" ] && DRY=1
bash "$ROOT/tests/check-version.sh" >/dev/null
VER=$(sed -n 's/^ \* Version: *//p' "$ROOT/$SLUG/$SLUG.php" | tr -d '\r ')
[ -z "$(git -C "$ROOT" status --porcelain -- $SLUG wp-org-assets)" ] || { echo "uncommitted changes in $SLUG/ or wp-org-assets/; commit first" >&2; exit 1; }
for f in banner-772x250 banner-1544x500 icon-128x128 icon-256x256 screenshot-1; do
  [ -f "$ROOT/wp-org-assets/$f.png" ] || { echo "missing wp-org-assets/$f.png" >&2; exit 1; }
done
W=$(mktemp -d); trap 'rm -rf "$W"' EXIT
mkdir -p "$W/new/trunk" "$W/new/tags/$VER" "$W/new/assets"
git -C "$ROOT" archive HEAD $SLUG | tar -x -C "$W/x"  2>/dev/null || { mkdir -p "$W/x"; git -C "$ROOT" archive HEAD $SLUG | tar -x -C "$W/x"; }
cp -a "$W/x/$SLUG/." "$W/new/trunk/"; cp -a "$W/x/$SLUG/." "$W/new/tags/$VER/"
cp "$ROOT"/wp-org-assets/*.png "$W/new/assets/"
echo "release $VER: trunk $(find "$W/new/trunk" -type f | wc -l) files, tag $VER, assets: $(ls "$W/new/assets" | tr '\n' ' ')"
if [ $DRY = 1 ]; then
  echo "DRY RUN OK (nothing committed). Would commit to $SVN_URL as $SVN_USER"
  command -v svn >/dev/null || echo "note: svn not installed here; install with: sudo apt install subversion"
  exit 0
fi
command -v svn >/dev/null || { echo "svn missing (sudo apt install subversion)" >&2; exit 1; }
PW=$(ops secret get wporg-svn-password) || { echo "no wporg-svn-password secret yet" >&2; exit 1; }
svn checkout -q "$SVN_URL" "$W/svn"
[ ! -d "$W/svn/tags/$VER" ] || { echo "tag $VER already exists in SVN" >&2; exit 1; }
for d in trunk assets; do rsync -a --delete --exclude=.svn "$W/new/$d/" "$W/svn/$d/"; done
mkdir -p "$W/svn/tags"; cp -a "$W/new/tags/$VER" "$W/svn/tags/$VER"
svn add -q --force "$W/svn/trunk" "$W/svn/assets" "$W/svn/tags/$VER"
( cd "$W/svn" && svn status | grep '^!' | sed 's/^! *//' | xargs -r svn rm -q )
svn propset -q svn:mime-type image/png "$W"/svn/assets/*.png
svn status "$W/svn" | head -20
svn commit "$W/svn" --username "$SVN_USER" --password "$PW" --non-interactive --no-auth-cache -m "Release $VER"
echo "committed; verify: curl -s https://api.wordpress.org/plugins/info/1.0/$SLUG.json | head -c 300"
