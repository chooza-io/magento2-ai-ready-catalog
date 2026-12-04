#!/usr/bin/env bash
# Chooza AI-Ready Catalog (OSL-3.0).
#
# CI only: turns a checkout of "next" into what a release publishes, in place, so the fast
# checks also run on the release version before any tag:
#
#   bash Test/Ci/release-tree.sh [<module-dir>]
#
# A release differs from "next" in one way: README.md without its "Pre-release" block. The
# release itself is built by the same transform where the module is developed; a test there
# runs this script and checks the result is identical.
set -euo pipefail
dir="${1:-.}"
readme="$dir/README.md"

perl -0pi -e 's/<!-- pre-release -->.*?<!-- \/pre-release -->\n*//s' "$readme"
if grep -qi 'pre-release' "$readme"; then
  echo "README.md still mentions a pre-release after the release transform" >&2
  exit 1
fi
# Packagist takes the version from the tag: composer.json must not set one.
if perl -MJSON::PP -0e 'exit(exists decode_json(<>)->{version} ? 0 : 1)' "$dir/composer.json"; then
  echo "composer.json sets \"version\"; Packagist reads it from the tag" >&2
  exit 1
fi
echo "Release version of the tree ready (README without the pre-release block)."
