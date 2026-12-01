<?php

use App\Http\Middleware\AuthenticateMcpWithApiToken;
use App\Mcp\Servers\KeystoneServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::web('/mcp/keystone', KeystoneServer::class)
    ->middleware(['throttle:60,1', AuthenticateMcpWithApiToken::class])
    ->name('mcp.keystone');
