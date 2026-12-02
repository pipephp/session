<?php

// Router script for `php -S`: one session action per ?case=...
require __DIR__ . '/../../vendor/autoload.php';

$session = new Pipe\Session();

switch ($_GET['case'] ?? '') {
    case 'unused':
        echo 'no session here';
        break;
    case 'read-only':
        echo var_export($session->get('user'), true);
        break;
    case 'set':
        $session->set('user', $_GET['v'] ?? 'ann');
        echo 'set';
        break;
    case 'get':
        echo $session->get('user', 'none');
        break;
    case 'flash-set':
        $session->set('flash', 'saved!');
        echo 'ok';
        break;
    case 'flash-get':
        echo $session->pluck('flash', 'empty');
        break;
    case 'regenerate':
        $before = $session->id();
        $session->regenerate();
        echo $before === $session->id() ? 'same' : 'changed';
        break;
    case 'destroy':
        $session->destroy();
        echo 'destroyed';
        break;
    case 'late':
        echo 'output first';
        try {
            $session->set('x', 1);
        } catch (RuntimeException $e) {
            echo '|RuntimeException';
        }
        break;
}
