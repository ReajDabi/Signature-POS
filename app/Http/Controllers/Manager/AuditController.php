<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manager;

use App\Http\Controllers\Controller;
use App\Http\Requests\AuditFilterRequest;
use App\Services\AuditQueryService;
use Illuminate\View\View;

class AuditController extends Controller
{
    public function index(AuditFilterRequest $request, AuditQueryService $auditService): View
    {
        $branch = $request->user()?->branch;

        return view('manager.audit.index', [
            'audit' => $auditService->list($request->validated(), isHq: false),
            'branch' => $branch,
        ]);
    }
}
