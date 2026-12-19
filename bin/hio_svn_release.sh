#!/usr/bin/env bash
# One-command wordpress.org release: builds trunk/, tags/<version>/ and assets/ and
# commits them to the plugin's SVN repo in one commit.
#   bin/hio_svn_release.sh [--dry-run]
# The plugin files come from the git tag v<version> (it must exist: push the tag and
# let the Release workflow pass first); assets/ comes from the committed wp-org-assets/.
# Files already in SVN assets/ that are not in wp-org-assets/ are kept, not deleted.
# Login: svn's own cached credentials, or it asks (user: $SVN_USER, default wikssq).
# The password is never put on the command line.
# --dry-run builds and verifies the tree in a temp dir, prints what would be committed, commits nothing.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
SLUG=hole-in-one-migration
SVN_URL=https://plugins.svn.wordpress.org/$SLUG
SVN_USER=${SVN_USER:-wikssq}
DRY=0; [ "${1:-}" = "--dry-run" ] && DRY=1
VER=$(sed -n 's/^ \* Version: *//p' "$ROOT/$SLUG/$SLUG.php" | tr -d '\r ')
TAG=v$VER
git -C "$ROOT" rev-parse -q --verify "refs/tags/$TAG" >/dev/null || { echo "git tag $TAG not found; tag the release first" >&2; exit 1; }
[ -z "$(git -C "$ROOT" status --porcelain -- wp-org-assets)" ] || { echo "uncommitted changes in wp-org-assets/; commit first" >&2; exit 1; }
for f in banner-772x250.png banner-1544x500.png icon-128x128.png icon-256x256.png screenshot-1.png; do
  [ -f "$ROOT/wp-org-assets/$f" ] || { echo "missing wp-org-assets/$f" >&2; exit 1; }
done
W=$(mktemp -d); trap 'rm -rf "$W"' EXIT
mkdir -p "$W/x" "$W/new/assets"
git -C "$ROOT" archive "$TAG" $SLUG | tar -x -C "$W/x"
bash "$ROOT/tests/check-version.sh" "$TAG" >/dev/null || { echo "versions in $TAG do not match" >&2; exit 1; }
git -C "$ROOT" archive HEAD wp-org-assets | tar -x -C "$W/x"
cp "$W/x"/wp-org-assets/*.png "$W/new/assets/"; [ -f "$W/x/wp-org-assets/icon.svg" ] && cp "$W/x/wp-org-assets/icon.svg" "$W/new/assets/"
echo "release $VER from $TAG: trunk $(find "$W/x/$SLUG" -type f | wc -l) files, assets: $(ls "$W/new/assets" | tr '\n' ' ')"
if [ $DRY = 1 ]; then
  echo "DRY RUN OK (nothing committed). Would commit to $SVN_URL as $SVN_USER"
  command -v svn >/dev/null || echo "note: svn not installed here; install with: sudo apt install subversion"
  exit 0
fi
command -v svn >/dev/null || { echo "svn missing (sudo apt install subversion)" >&2; exit 1; }
svn checkout -q "$SVN_URL" "$W/svn"
[ ! -d "$W/svn/tags/$VER" ] || { echo "tag $VER already exists in SVN" >&2; exit 1; }
rsync -a --delete --exclude=.svn "$W/x/$SLUG/" "$W/svn/trunk/"   # trunk mirrors the tag exactly
rsync -a --exclude=.svn "$W/new/assets/" "$W/svn/assets/"        # assets: add/replace, never delete
svn add -q --force "$W/svn/trunk" "$W/svn/assets"
( cd "$W/svn" && svn status | sed -n 's/^! *//p' | while IFS= read -r p; do svn rm -q "$p"; done )
( cd "$W/svn" && svn cp -q trunk "tags/$VER" )
for f in "$W"/svn/assets/*.png; do svn propset -q svn:mime-type image/png "$f"; done
[ -f "$W/svn/assets/icon.svg" ] && svn propset -q svn:mime-type image/svg+xml "$W/svn/assets/icon.svg"
svn status "$W/svn" | sed "s#$W/svn/##" | grep -v "^A  *tags/$VER/" 
svn commit "$W/svn" --username "$SVN_USER" -m "Release $VER"
echo "committed; verify: curl -s https://api.wordpress.org/plugins/info/1.0/$SLUG.json | head -c 300"
