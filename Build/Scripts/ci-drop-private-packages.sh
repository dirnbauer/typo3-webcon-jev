#!/usr/bin/env bash
# Removes the two licensed in2code packages (Powermail 14 and Powermail
# Conditions 14 from in2code's Early Access Packagist) from a THROW-AWAY CI
# checkout, so GitHub Actions can install and check everything else without
# the in2code token. GitHub has no copy of the token: this repository is
# public and in2code's Early Access packages are licensed.
#
# It changes, in the checkout it runs in: the "in2code" repository, the
# patch for powermail_cond (extra.patches, patches.lock.json) and the two
# packages plus cweagans/composer-patches leave composer.json and composer.lock
# (`composer remove` recomputes the lock's content-hash itself).
#
# What CI then does not cover, the parts in the `powermail` test group and
# Classes/Powermail, is checked where Powermail is installed: in the TYPO3 lab
# (its `ddev check-powermail` and the Jev demo forms) and in a local install of
# this repository with the token (`composer ci`).
#
# Usage: Build/Scripts/ci-drop-private-packages.sh [--force]
set -euo pipefail
cd "$(dirname "$0")/../.."

if [ "${1:-}" != "--force" ] && { [ "${CI:-}" != "true" ] || [ "${GITHUB_ACTIONS:-}" != "true" ]; }; then
  echo "Refusing to rewrite composer.json and composer.lock outside GitHub Actions (pass --force in a throw-away copy)." >&2
  exit 1
fi

composer config --unset repositories.in2code
composer config --unset extra.patches
rm -f patches.lock.json
composer remove --dev --no-install --no-audit --no-interaction \
  in2code/powermail in2code/powermail_cond cweagans/composer-patches

if grep -q '"name": "in2code/powermail' composer.lock; then
  echo "composer.lock still names an in2code package; another package requires it." >&2
  exit 1
fi
echo "Dropped in2code/powermail, in2code/powermail_cond and their patch from this checkout."
