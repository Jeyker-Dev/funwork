<?php

namespace App\Enums;

enum CompanionJobType: string
{
    case Ping = 'ping';
    case AgentRun = 'agent_run';
    case AskAgent = 'ask_agent';
    case RunBriefDraft = 'run_brief_draft';
}
