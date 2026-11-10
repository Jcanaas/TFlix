<?php

namespace App\Http\Middleware;

use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;

class IniciarSesion extends StartSession
{
    public function __construct(SessionManager $manager)
    {
        parent::__construct($manager, fn () => app('cache'));
    }

    protected function saveSession($request)
    {
        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            if ($request->is('reproducciones/*')) {
                return;
            }
        }

        parent::saveSession($request);
    }
}
