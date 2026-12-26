# Changelog

## 1.1.1 - 2026-12-26

### Documentation
- The README shows `https://malipo.one` as the base URL; the localhost example is removed.

## 1.1.0 - 2026-12-26

### Added
- `Webhook::verify()` to check webhook signatures and reject old deliveries.
- `getErrorCode()` and `getRetryAfter()` on exceptions.

### Fixed
- 5xx responses keep their status, message and code (503 `not_available` was reported as 500).
- Token request failures other than bad credentials (IP allowlist, rate limit, outage) are no
  longer reported as "Invalid client credentials".
- A base URL with a sub-folder is no longer dropped.
- Network failures raise `MalipoOneException` (status 0) instead of a Guzzle exception.

### Documentation
- Webhooks, error codes, IP allowlist, reusable payment links, and availability of direct
  collection and refunds.
