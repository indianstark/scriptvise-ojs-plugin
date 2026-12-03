#!/usr/bin/env sh
# Builds the installable plugin archive dist/scriptvise-<version>.tar.gz (top folder "scriptvise/") from the
# COMMITTED tree, so a release always matches a commit: LF line endings (git archive, no autocrlf) and gzip -n
# (no timestamp), so the same commit always gives the same SHA-256. Refuses to run with uncommitted plugin changes.
# Upload it in OJS under Settings → Website → Plugins → Upload a New Plugin (or the plugin's Upgrade action).
set -e
cd "$(dirname "$0")/.."
if [ -n "$(git status --porcelain -- scriptvise)" ]; then
  echo "scriptvise/ has uncommitted changes: commit them first" >&2
  exit 1
fi
version=$(git show HEAD:scriptvise/version.xml | sed -n 's:.*<release>\(.*\)</release>.*:\1:p')
mkdir -p dist
git -c core.autocrlf=false archive --format=tar HEAD scriptvise | gzip -n -9 > "dist/scriptvise-$version.tar.gz"
echo "dist/scriptvise-$version.tar.gz  commit $(git rev-parse --short HEAD)"
sha256sum "dist/scriptvise-$version.tar.gz" 2>/dev/null || shasum -a 256 "dist/scriptvise-$version.tar.gz"
