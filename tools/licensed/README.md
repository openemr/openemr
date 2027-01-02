# Dependency license check

OpenEMR is licensed under GPL-3.0-or-later, so every package it ships needs a license that is compatible with GPL-3.0. The `Dependency Licenses` workflow checks this with [licensed](https://github.com/licensee/licensed) whenever a pull request changes the Composer or npm packages.

- `.licensed.yml` is the policy: the allowed licenses and the packages that need special handling.
- `.licenses/` holds one record for each package, with its license text. `licensed` writes these files.

It covers packages installed from `composer.lock` and `package-lock.json`, without development packages. It does not cover code copied into this repository, or a package that changes the license named in its metadata but not its license text.

## When the check fails

A failing run uploads its updated records as the `license-records` artifact. Unzip it over `.licenses/`, so you don't need Ruby to fix a failure.

| Message | What to do |
| - | - |
| `license needs review: other` | `licensed` could not identify the license, or the text changed after someone classified it. Read the text in the package's record. If it is an allowed license, change `license: other` in the record to its name and commit the record. |
| `license needs review: <name>` | The license is not on the allowed list. Replace the package, or ask the maintainers whether to accept it. |
| `license text has changed and needs re-review` | Compare the new text with the old one. If the terms are still acceptable, delete the `review_changed_license` line and commit the record. |
| `missing license text` | Find the package's license notice in its source or its repository. Save it in `terms/` and list it under `additional_terms`. Then delete the package's record from `.licenses/`, because `licensed` reuses a record until the package's version changes. The next run writes a new one with the added text. |

Read the license text before you accept anything. CKEditor 5 shows why: 47.6.2 and 47.7.0 have the same `license` value in their npm metadata, but the first is GPL-2.0-or-later and the second is commercial only.

A version update whose license text did not change needs no new record.

### Find what pulled in a package

If the package that failed the check isn't in `composer.json` or `package.json`, trace it through the lock file. From the repository root, run the matching command with the package name from the report. You can do this before installing the project's dependencies.

```bash
composer why --locked --tree dasprid/enum
npm ls --package-lock-only --omit=dev --all @kurkle/color
```

Composer starts at `dasprid/enum` and works back to OpenEMR through `bacon/bacon-qr-code`. Follow the `requires` lines back to OpenEMR's `require` section. The lock file also includes development packages.

npm prints the tree from the root down, with `@kurkle/color` under `chart.js`. If several dependencies pull in the same package, check each path before deciding which dependency to change.

## Run it locally

This removes development packages from `vendor` and `node_modules`, so use a separate checkout. You need PHP, Composer at `/usr/local/bin/composer`, Node.js, and Ruby 3.4.

```bash
composer install --no-dev --no-scripts
npm ci --omit=dev --ignore-scripts
export BUNDLE_GEMFILE="$PWD/tools/licensed/Gemfile"
bundle install
bundle exec licensed cache
bundle exec licensed status
```

Don't pass `--force` to `licensed cache`. It discards the classifications people have made.
