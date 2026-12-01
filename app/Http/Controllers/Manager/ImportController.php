<?php

declare(strict_types=1);

namespace App\Http\Controllers\Manager;

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manager\StoreCsvImportRequest;
use App\Models\ImportBatch;
use App\Services\CsvImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ImportController extends Controller
{
    public function index(Request $request): View
    {
        $actor = $request->user();
        $branch = $actor?->branch;

        $records = $actor?->branch_id !== null
            ? ImportBatch::query()
                ->where('branch_id', $actor->branch_id)
                ->latest('created_at')
                ->latest('id')
                ->get()
            : collect();

        $batches = $records->map(function (ImportBatch $batch): array {
            $errors = collect($batch->error_log ?? [])->map(function (array $err): array {
                $reason = (string) ($err['reason'] ?? $err['detail'] ?? 'Validation failed.');

                return [
                    'row' => (int) ($err['row'] ?? 0),
                    'field' => (string) ($err['field'] ?? 'row'),
                    'value' => (string) ($err['value'] ?? ''),
                    'reason' => $reason,
                    'detail' => (string) ($err['detail'] ?? $reason),
                ];
            })->values()->all();

            return [
                'id' => $batch->id,
                'filename' => $batch->filename,
                'type' => $batch->type->value,
                'total_rows' => $batch->total_rows,
                'imported' => $batch->imported,
                'failed' => $batch->failed,
                'status' => $batch->status->value,
                'created_at' => $batch->created_at?->timezone('Asia/Manila')->format('Y-m-d H:i') ?? '—',
                'errors' => $errors,
            ];
        })->values()->all();

        $branchLabel = $branch
            ? "{$branch->name} · {$branch->code}"
            : 'Branch Portal';

        return view('manager.imports.index', [
            'batches' => $batches,
            'branchLabel' => $branchLabel,
        ]);
    }

    public function store(StoreCsvImportRequest $request, CsvImportService $csvImportService): RedirectResponse
    {
        $batch = $csvImportService->process(
            $request->file('file'),
            ImportType::from($request->validated('type')),
            $request->user(),
        );

        if ($batch->status === ImportStatus::Completed) {
            return redirect()
                ->route('manager.imports.index')
                ->with('status', "Imported {$batch->imported} of {$batch->total_rows} rows from {$batch->filename}.");
        }

        return redirect()
            ->route('manager.imports.index')
            ->with('import_warning', "Processed {$batch->filename}: {$batch->imported} imported, {$batch->failed} failed. Inspect row errors below.");
    }
}
