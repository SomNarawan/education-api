<?php

namespace App\Http\Controllers;

use App\Auth\AuthContext;
use Illuminate\Http\Request;

abstract class Controller
{
    protected function actorFromJwt(Request $request): ?string
    {
        return AuthContext::fromRequest($request)->actor;
    }
}
