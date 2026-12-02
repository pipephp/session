<?php

declare(strict_types=1);

namespace Pipe;

use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * Lazy wrapper around PHP's native session.
 *
 * Creating the object does nothing. Writing (set, regenerate, ...) starts the session.
 * Reading (get, has, pluck, ...) starts it only when the client already sent a session
 * cookie, so visitors who never get a session never receive a cookie either.
 *
 * Cookie defaults: HttpOnly, SameSite=Lax, Secure when the request came over HTTPS.
 * The session runs with use_strict_mode and cookie-only session IDs.
 */
class Session
{
    private string $name;

    /** @var array{lifetime: int, path: string, domain: string, secure: ?bool, httponly: bool, samesite: string} */
    private array $cookie = [
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => null, // null = automatic: true when the request arrived over HTTPS
        'httponly' => true,
        'samesite' => 'Lax',
    ];

    public function __construct(string $name = 'pipesess', array $cookie = [])
    {
        $this->name($name);
        if ($cookie !== []) {
            $this->cookie($cookie);
        }
    }

    /** Session cookie name. Must be set before the session starts. */
    public function name(string $name): self
    {
        $this->assertNotStarted();
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $name) || ctype_digit($name)) {
            throw new InvalidArgumentException("Invalid session name \"$name\".");
        }
        $this->name = $name;

        return $this;
    }

    /** Cookie lifetime in seconds; 0 = until the browser closes. */
    public function lifetime(int $seconds = 0): self
    {
        return $this->cookie(['lifetime' => $seconds]);
    }

    /**
     * Change cookie parameters: lifetime, path, domain, secure (bool|null for automatic),
     * httponly, samesite ("Lax", "Strict" or "None"; "None" requires secure).
     */
    public function cookie(array $params): self
    {
        $this->assertNotStarted();
        $unknown = array_diff(array_keys($params), array_keys($this->cookie));
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown session cookie parameter(s): ' . implode(', ', $unknown));
        }

        $cookie = array_replace($this->cookie, $params);
        $cookie['samesite'] = ucfirst(strtolower((string) $cookie['samesite']));
        if (!in_array($cookie['samesite'], ['Lax', 'Strict', 'None'], true)) {
            throw new InvalidArgumentException("SameSite must be Lax, Strict or None, got \"{$params['samesite']}\".");
        }
        if ($cookie['samesite'] === 'None' && $cookie['secure'] === false) {
            throw new InvalidArgumentException('SameSite=None requires a secure cookie.');
        }
        $this->cookie = $cookie;

        return $this;
    }

    /**
     * Start (or resume) the session. Does nothing when it is already active.
     *
     * @throws RuntimeException when sessions are disabled or output has already started
     */
    public function start(): self
    {
        if ($this->started()) {
            return $this;
        }
        if (session_status() === PHP_SESSION_DISABLED) {
            throw new RuntimeException('PHP sessions are disabled.');
        }
        if (headers_sent($file, $line)) {
            throw new RuntimeException("Cannot start the session: output already started at $file:$line.");
        }

        session_name($this->name);
        session_set_cookie_params($this->cookieParams());
        if (!session_start(['use_strict_mode' => 1, 'use_only_cookies' => 1, 'use_trans_sid' => 0])) {
            throw new RuntimeException('The session could not be started.');
        }

        return $this;
    }

    public function started(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->resume() ? ($_SESSION[$key] ?? $default) : $default;
    }

    public function has(string $key): bool
    {
        return $this->resume() && array_key_exists($key, $_SESSION);
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->resume() ? $_SESSION : [];
    }

    public function set(string $key, mixed $value): self
    {
        $this->start();
        $_SESSION[$key] = $value;

        return $this;
    }

    /** Read a value and remove it (flash messages). */
    public function pluck(string $key, mixed $default = null): mixed
    {
        if (!$this->resume()) {
            return $default;
        }
        $value = $_SESSION[$key] ?? $default;
        unset($_SESSION[$key]);

        return $value;
    }

    public function delete(string $key): self
    {
        if ($this->resume()) {
            unset($_SESSION[$key]);
        }

        return $this;
    }

    /** Remove every value but keep the session. */
    public function clear(): self
    {
        if ($this->resume()) {
            $_SESSION = [];
        }

        return $this;
    }

    /** Current session ID ("" when there is none). With $new = true the ID is regenerated first. */
    public function id(bool $new = false): string
    {
        if ($new) {
            $this->regenerate();
        }

        return (string) session_id();
    }

    /** Issue a new session ID and delete the old session data. Call it after login. */
    public function regenerate(): self
    {
        $this->start();
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('The session ID could not be regenerated.');
        }

        return $this;
    }

    /** Delete the session data and expire the cookie (logout). */
    public function destroy(): self
    {
        if (!$this->resume()) {
            return $this;
        }

        $_SESSION = [];
        if (!headers_sent()) {
            $params = $this->cookieParams();
            unset($params['lifetime']);
            setcookie($this->name, '', ['expires' => 1] + $params);
        }
        session_destroy();
        unset($_COOKIE[$this->name]);

        return $this;
    }

    /** Start the session only if it is active already or the client sent a session cookie. */
    private function resume(): bool
    {
        if ($this->started()) {
            return true;
        }
        if (!isset($_COOKIE[$this->name])) {
            return false;
        }
        $this->start();

        return true;
    }

    /** @return array{lifetime: int, path: string, domain: string, secure: bool, httponly: bool, samesite: string} */
    private function cookieParams(): array
    {
        $params = $this->cookie;
        $params['secure'] ??= self::https();

        return $params;
    }

    private static function https(): bool
    {
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));

        return ($https !== '' && $https !== 'off')
            || strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https'
            || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
    }

    private function assertNotStarted(): void
    {
        if ($this->started()) {
            throw new LogicException('Session settings cannot change after the session has started.');
        }
    }
}
