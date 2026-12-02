# Changelog

All notable changes to `pipe/session`.

## Unreleased (planned 0.3.0)

### Breaking
- Public properties `$name` and `$lifetime` are private; configure through the constructor, `name()`, `lifetime()`, `cookie()`.
- Changing settings after the session started throws `LogicException` (used to emit PHP warnings).
- `start()` throws `RuntimeException` when output has already started (used to emit a warning).
- Writes start the session automatically; reads only resume it when a session cookie was sent.
- `id()` always returns a string.

### Security
- Cookies are `HttpOnly` and `SameSite=Lax` by default, and `Secure` automatically over HTTPS.
- Sessions use `use_strict_mode`, cookie-only IDs and no trans-sid.
- `destroy()` also expires the session cookie.

### Added
- `regenerate()`, `has()`, `all()`, `cookie(array $params)`, constructor arguments.

### Fixed
- `lifetime()` no longer resets the other cookie parameters.
- `started()` uses `session_status()`.

### Maintenance
- Requires PHP 8.2 or newer (`require.php` is now declared). Tested on PHP 8.2, 8.3, 8.4 and 8.5.
- Tests run on Pest 3 / PHPUnit 11 and fail on warnings, notices and deprecations; GitHub Actions CI added.
- README documents the full public API.
