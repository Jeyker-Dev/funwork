<?php

namespace App\Enums;

enum AgentPermissionStatus: string
{
    case Pending = 'pending';
    case Allowed = 'allowed';
    case Denied = 'denied';
    case Expired = 'expired';
}
