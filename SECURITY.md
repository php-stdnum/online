# Security policy

Report security issues privately to [security@php-stdnum.org](mailto:security@php-stdnum.org) or through a [GitHub security advisory](https://github.com/php-stdnum/online/security/advisories/new). Include the affected version, a minimal synthetic example and the effect on an application. Leave out real identifiers, names, credentials, request URLs, private response bodies and cache contents. We coordinate disclosure with reporters and credit them with permission.

During 0.x only the latest release receives security fixes. Support for an older core version in Composer does not extend its security policy.

Use a dedicated HTTP client without credentials, with TLS verification and short timeouts, and without redirects or automatic retries. Limit how much it buffers. Never log requests or replies. The library hides identifiers from its own debug output and JSON, but not from your HTTP client, tracing, storage or code that reads a field. Set `zend.exception_ignore_args=On` in production so that stack traces omit arguments. Review the [rights of each provider](NOTICE.md), confirm that a subject is an organization before you send anything and keep the cache secret outside the cache.
