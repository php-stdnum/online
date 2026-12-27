# Contributing

Read the [code of conduct](CODE_OF_CONDUCT.md) and [security policy](SECURITY.md). Use English for public changes. Include documentation and deterministic examples with a behavioral change.

## Local checks

You need 64-bit PHP 8.3 or later with Composer, `ctype`, `mbstring` and the XML extensions (`dom`, `simplexml`, `xml`, `xmlwriter`). Composer names any that are missing. The license check also needs [REUSE](https://reuse.software/), for example `pipx install reuse`.

```sh
composer install
composer validate --strict
composer test
composer stan
composer lint
composer boundary
php docs/guide/vies-example.php
php docs/guide/online-examples.php
reuse lint
```

Install dependencies before running tests offline. CI also runs `composer audit`, which contacts the advisory service. `composer test` starts 28 processes. On a smaller machine run `vendor/bin/pest --parallel --processes=4`.

The package supports two core series, 0.5 and 0.6. Composer picks the newest published one. To test against a core version that is not published yet, add a local [package repository](https://getcomposer.org/doc/05-repositories.md) that points to a ZIP export of the exact commit. Check the installed reference with `composer show php-stdnum/php-stdnum` and do not commit that change.

## Proposing a change

* Mark sensitive parameters with `#[SensitiveParameter]` on methods, constructors and closures of any visibility. In a client, mark every public argument. A caller can pass an identifier in the wrong place, and the type error then carries it. Check each sensitive fragment separately in exception traces with `zend.exception_ignore_args=0`. Keep record data out of native debug output.
* Start with a failing test and the provider’s current specification. Document the permitted purpose, disclosure rules, quotas, attribution, error vocabulary, identity checks and lifecycle.
* Exercise synthetic success, absence, ambiguity, contradictory fields, size limits and configuration failures. Make no real provider requests in tests. Use only institutional or fictional specimens. Do not paste responses into issues or fixtures.
* Keep transport policy explicit. Never add implicit retries, discovery or fallback calls. Separate direct verdicts from record projections. Design for partial records and review the names of new public parameters.
* Use the [documented public core API](https://github.com/php-stdnum/php-stdnum/blob/main/docs/reference/api.md). The development checker resolves names in PHP syntax trees against the installed registry and the small set of reviewed interfaces, formats and static calls. Update it with a focused test if a new public dependency is needed. It cannot prove the behavior of arbitrary computed PHP code. Review indirect calls and run independent consumer installations as well.
* Run the full suite on each proposed commit, including rewritten and documentation commits, on PHP 8.3–8.6 with both supported core series. Test both PSR-7 families on the final candidate. Follow the [CI workflow](.github/workflows/ci.yml) to list all cases independently before running them. Compare those classes, names and files with JUnit and the Pest summary. Use a fresh directory for each run and verify the commit separately. JUnit alone cannot identify a revision when the tests have the same names.
* Release from a reviewed, tested commit. Date the changelog section for that version. Replace preview commands and search the README and guides for stale unreleased or future installation claims. Stop if any remain. Run `php bin/release-notes.php` with the version number. It refuses a missing section, an invalid date, a section without notes and a line that says only TODO or TBD. It cannot judge the text, so read the printed section to its end. Confirm that every entry is finished and that the notes of an older version do not follow, which happens when a code block has no closing fence. Require green CI on the exact release commit. Verify the archives, dependency ranges and production installation before tagging. A pushed tag is already a release, because Packagist can pick it up even if the release workflow fails. Check the published distribution on every supported core series afterwards.
