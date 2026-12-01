<?php

namespace App\Enums;

enum CompanionJobType: string
{
    case Ping = 'ping';
    case AgentRun = 'agent_run';
}
