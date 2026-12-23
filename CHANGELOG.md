# Changelog

## 0.3.6 — 2026-12-23

### Changed

- Clarify the German labels and split long decision descriptions into shorter sentences.

## 0.3.5 — 2026-12-21

- Update the development lock to TYPO3 14.3.14 and refresh dependencies checked by CI. The runtime requirements stay unchanged.

## 0.3.4 — 2026-12-21

- Adapt operators 100–105 through the Extbase AfterObjectThawedEvent. Install the original Powermail Conditions 14 package from the licensed in2code repository. Remove the earlier rule patch from the host project and reinstall the package.
- Seed example forms under the Desiderio demo forms.

## 0.3.3 — 2026-12-09

### Changed

- Powermail and Powermail Conditions come from in2code's Early Access Packagist (Powermail 14.2.0, Conditions 14.0.1), no longer from our TYPO3 v14 forks: the `in2code` Composer repository replaces the two fork repositories, `require-dev` names `^14.2` and `^14.0.1`, and `minimum-stability` is `stable` again (it was `dev` only for the fork's `dev-typo3-v14` branch). The `suggest` texts, the README and the documentation say where the packages come from.
- Powermail Conditions 14.0.1 has no `EvaluateRuleEvent`, which the six Jev operators (100–105) need. `Build/patches/in2code-powermail-cond-evaluate-rule-event.patch` adds it, applied by `cweagans/composer-patches` in development, the same patch the TYPO3 lab applies.
- CI no longer needs deploy keys for the forks. GitHub has no in2code token, so every job runs `Build/Scripts/ci-drop-private-packages.sh` first, which removes the two packages, their repository and the patch from the throw-away checkout. PHPStan then uses `Build/phpstan/without-powermail.neon`, which ignores only the errors that name a Powermail class, and PHPUnit leaves out the new `powermail` group (`FormStateCollectorTest`, `DebugPanelTest`, `OptionalIntegrationsTest`, `ExampleSeederTest`). Run `composer ci` in a local install with the token for the whole suite.
- `typo3/cms-scheduler` is a direct development dependency: the functional tests load it, and in2code's Powermail 14 no longer brings it.
- Locked development packages updated (TYPO3 14.3.12 and the rest); `composer audit` reports no advisories.

## 0.3.2 — 2026-11-05

### Changed

- Shorter English sentences in the example pages (Powermail 07, 09, 10 and 11): the routing examples, the four-step scale, the procurement explanation and the application threshold are split so no sentence runs past 25 words. The German texts are unchanged.

## 0.3.1 — 2026-10-24

### Changed

- Declare EXT:install as a direct development dependency for the functional test instances.
- Refresh compatible Composer development tools and dependency audit coverage.
- Add one local test entry point with explicit PHP-version validation and the existing quality checks.
- Pin current CI action releases and patched MariaDB images; require PHP 8.4 and 8.5 checks.
