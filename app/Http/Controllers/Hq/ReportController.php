<?php

declare(strict_types=1);

namespace App\Http\Controllers\Hq;

use App\Http\Controllers\Controller;
use App\Http\Requests\Hq\HqReportFilterRequest;
use App\Services\HqReportService;
use Illuminate\View\View;

class ReportController extends Controller
{
    public function index(HqReportFilterRequest $request, HqReportService $reportService): View
    {
        return view('hq.reports.index', [
            'report' => $reportService->build($request->validated()),
        ]);
    }
}
