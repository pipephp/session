<?php

use Pipe\Session;

beforeEach(function () {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    $_SESSION = [];
    $_COOKIE = [];
    unset($_SERVER['HTTPS']);
});

describe("in-process", function () {
    it("does not start a session when constructed", function () {
        new Session();
        expect(session_status())->toBe(PHP_SESSION_NONE);
    });

    it("does not start a session for reads without a session cookie", function () {
        $s = new Session();

        expect($s->get('user', 'd'))->toBe('d');
        expect($s->has('user'))->toBeFalse();
        expect($s->pluck('user'))->toBeNull();
        expect($s->all())->toBe([]);
        $s->delete('user')->clear()->destroy();

        expect($s->started())->toBeFalse();
    });

    it("starts on first write", function () {
        $s = new Session();
        $s->set('key', 'val');

        expect($s->started())->toBeTrue();
        expect($s->get('key'))->toBe('val');
        expect($s->has('key'))->toBeTrue();
    });

    it("resumes on read when the client sent a session cookie", function () {
        $_COOKIE['pipesess'] = 'abc';
        $s = new Session();

        expect($s->get('key'))->toBeNull();
        expect($s->started())->toBeTrue();
    });

    it("uses the configured session name", function () {
        (new Session('differentname'))->start();
        expect(session_name())->toBe('differentname');
    });

    it("deletes and clears values", function () {
        $s = (new Session())->set('key', 'val')->set('another', 'one');

        expect($s->delete('key')->get('key'))->toBeNull();
        expect($s->get('another'))->toBe('one');
        expect($s->clear()->all())->toBe([]);
    });

    it("plucks flash values once", function () {
        $s = (new Session())->set('flash.error', 'is error')->set('flash.warn', 'is warn');

        expect($s->pluck('flash.warn'))->toBe('is warn');
        expect($s->get('flash.warn'))->toBeNull();
        expect($s->get('flash.error'))->toBe('is error');
    });

    it("sets secure cookie defaults", function () {
        (new Session())->start();
        $p = session_get_cookie_params();

        expect($p['httponly'])->toBeTrue();
        expect($p['samesite'])->toBe('Lax');
        expect($p['secure'])->toBeFalse();
        expect($p['path'])->toBe('/');
        expect(ini_get('session.use_strict_mode'))->toBe('1');
        expect(ini_get('session.use_only_cookies'))->toBe('1');
    });

    it("marks the cookie secure over HTTPS automatically", function () {
        $_SERVER['HTTPS'] = 'on';
        (new Session())->start();
        expect(session_get_cookie_params()['secure'])->toBeTrue();
    });

    it("accepts custom cookie parameters", function () {
        (new Session('s', ['samesite' => 'strict', 'lifetime' => 60, 'secure' => true]))->start();
        $p = session_get_cookie_params();

        expect($p['samesite'])->toBe('Strict');
        expect($p['lifetime'])->toBe(60);
        expect($p['secure'])->toBeTrue();
    });

    it("rejects invalid cookie parameters", function (array $params) {
        new Session('s', $params);
    })->throws(InvalidArgumentException::class)->with([
        'unknown key' => [['nope' => 1]],
        'bad samesite' => [['samesite' => 'Sometimes']],
        'None without secure' => [['samesite' => 'None', 'secure' => false]],
    ]);

    it("rejects invalid session names", function (string $name) {
        new Session($name);
    })->throws(InvalidArgumentException::class)->with(['', 'a b', 'a;b', '123']);

    it("refuses to change settings after start", function () {
        $s = (new Session())->start();
        $s->name('other');
    })->throws(LogicException::class);

    it("regenerates the session id and keeps data", function () {
        $s = (new Session())->set('k', 'v');
        $old = $s->id();

        expect($s->id(true))->not->toBe($old);
        expect($s->get('k'))->toBe('v');
    });

    it("destroys the session", function () {
        $s = (new Session())->set('k', 'v');
        $s->destroy();

        expect($s->started())->toBeFalse();
        expect($_SESSION)->toBe([]);
    });

    it("returns an empty id when there is no session", function () {
        expect((new Session())->id())->toBe('');
    });
});

describe("over HTTP", function () {
    it("sends no cookie when the session is not used", function () {
        [, $headers] = http_get('unused');
        expect($headers['set-cookie'] ?? [])->toBe([]);

        [, $headers, $body] = http_get('read-only');
        expect($body)->toBe('NULL');
        expect($headers['set-cookie'] ?? [])->toBe([]);
    });

    it("sends an HttpOnly, SameSite=Lax cookie on first write", function () {
        [, $headers] = http_get('set');
        $cookie = set_cookie($headers);

        expect($cookie)->not->toBeNull();
        expect($cookie['httponly'] ?? false)->toBeTrue();
        expect($cookie['samesite'] ?? null)->toBe('Lax');
        expect(isset($cookie['secure']))->toBeFalse();
    });

    it("persists values across requests", function () {
        [, $headers] = http_get('set', [], ['v' => 'bob']);
        $id = set_cookie($headers)['value'];

        [, , $body] = http_get('get', ['pipesess' => $id]);
        expect($body)->toBe('bob');
    });

    it("rejects session ids the server never issued (strict mode)", function () {
        [, $headers, $body] = http_get('get', ['pipesess' => 'attackerchosenid1234567890']);

        expect($body)->toBe('none');
        expect(set_cookie($headers)['value'])->not->toBe('attackerchosenid1234567890');
    });

    it("keeps flash messages for exactly one read", function () {
        [, $headers] = http_get('flash-set');
        $id = set_cookie($headers)['value'];

        expect(http_get('flash-get', ['pipesess' => $id])[2])->toBe('saved!');
        expect(http_get('flash-get', ['pipesess' => $id])[2])->toBe('empty');
    });

    it("issues a new cookie on regeneration", function () {
        [, $headers] = http_get('set');
        $id = set_cookie($headers)['value'];

        [, $headers, $body] = http_get('regenerate', ['pipesess' => $id]);
        expect($body)->toBe('changed');
        expect(set_cookie($headers)['value'])->not->toBe($id);

        expect(http_get('get', ['pipesess' => $id])[2])->toBe('none');
    });

    it("expires the cookie and data on destroy", function () {
        [, $headers] = http_get('set');
        $id = set_cookie($headers)['value'];

        [, $headers] = http_get('destroy', ['pipesess' => $id]);
        $cookie = set_cookie($headers);
        expect($cookie['value'])->toBe('deleted');
        expect(isset($cookie['expires']))->toBeTrue();

        expect(http_get('get', ['pipesess' => $id])[2])->toBe('none');
    });

    it("throws instead of warning when output already started", function () {
        expect(http_get('late')[2])->toBe('output first|RuntimeException');
    });
});
