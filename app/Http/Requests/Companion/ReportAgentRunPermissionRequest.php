<?php

namespace App\Http\Requests\Companion;

use App\Http\Requests\Companion\Concerns\ValidatesCompanionPermission;
use Illuminate\Foundation\Http\FormRequest;

class ReportAgentRunPermissionRequest extends FormRequest
{
    use ValidatesCompanionPermission;
}
