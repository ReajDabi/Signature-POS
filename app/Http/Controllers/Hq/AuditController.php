<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hq;

use App\Http\Controllers\Controller;
use App\Http\Requests\AuditFilterRequest;
use App\Services\AuditQueryService;
use Illuminate\View\View;

class AuditController extends Controller
{
    public function index(AuditFilterRequest $request, AuditQueryService $auditService): View
    {
        return view('hq.audit.index', [
            'audit' => $auditService->list($request->validated(), isHq: true),
        ]);
    }
}
