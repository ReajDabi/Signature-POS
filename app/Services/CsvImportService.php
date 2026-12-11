<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Exceptions\TenantViolationException;
use App\Models\BranchInventory;
use App\Models\ImportBatch;
use App\Models\InventoryLog;
use App\Models\Product;
use App\Models\User;
use App\Support\Money;
use App\Support\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CsvImportService
{
    private const REQUIRED_HEADERS = ['product_name', 'qty'];

    private const MAX_DATA_ROWS = 2000;

    private const MAX_PRODUCT_NAME_LENGTH = 150;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * Validate headers, inspect every row for garbage/duplicates before catalog lookup,
     * auto-catalog valid unknown branch products, apply stock updates atomically,
     * and persist an ImportBatch + AuditLog record.
     *
     * @throws ValidationException
     */
    public function process(UploadedFile $file, ImportType $type, User $actor): ImportBatch
    {
        $branchId = $this->resolveBranchId($actor);
        $rawContent = $this->readAndValidateFileContent($file);
        [$headers, $dataRows] = $this->parseCsv($rawContent);

        $this->validateHeaders($headers);

        if ($dataRows === []) {
            throw ValidationException::withMessages([
                'file' => 'The CSV file contains no data rows.',
            ]);
        }

        if (count($dataRows) > self::MAX_DATA_ROWS) {
            throw ValidationException::withMessages([
                'file' => 'The CSV file exceeds the maximum limit of '.self::MAX_DATA_ROWS.' data rows.',
            ]);
        }

        $productsByLowerName = Product::query()
            ->get(['id', 'name', 'is_active'])
            ->keyBy(static fn (Product $product): string => mb_strtolower(self::normalizeProductName($product->name)));

        $existingInventoryProductIds = BranchInventory::query()
            ->where('branch_id', $branchId)
            ->pluck('product_id')
            ->map(static fn ($id): int => (int) $id)
            ->flip()
            ->all();

        /** @var array<string, int> $seenProductRows Maps normalized lowercase product name => first CSV row number */
        $seenProductRows = [];
        $validOperations = [];
        $errors = [];

        foreach ($dataRows as $index => $row) {
            $rowNumber = $index + 2; // Row 1 is the header row.

            if ($this->isBlankRow($row)) {
                $errors[] = $this->formatError($rowNumber, 'row', '', 'Row is blank.');

                continue;
            }

            if (count($row) !== count($headers)) {
                $errors[] = $this->formatError(
                    $rowNumber,
                    'row',
                    implode(',', $row),
                    'Column count does not match header (expected '.count($headers).', got '.count($row).').',
                );

                continue;
            }

            $mapped = array_combine($headers, $row);
            $normalizedName = self::normalizeProductName((string) ($mapped['product_name'] ?? ''));
            $rawQty = trim((string) ($mapped['qty'] ?? ''));

            if ($normalizedName === '') {
                $errors[] = $this->formatError($rowNumber, 'product_name', '', 'Product name is required.');

                continue;
            }

            if (mb_strlen($normalizedName) > self::MAX_PRODUCT_NAME_LENGTH) {
                $errors[] = $this->formatError(
                    $rowNumber,
                    'product_name',
                    $normalizedName,
                    'Product name must not exceed '.self::MAX_PRODUCT_NAME_LENGTH.' characters.',
                );

                continue;
            }

            if (preg_match('/^\d+(?:\.\d+)?$/', $normalizedName) === 1) {
                $errors[] = $this->formatError(
                    $rowNumber,
                    'product_name',
                    $normalizedName,
                    'Product name cannot be purely numeric.',
                );

                continue;
            }

            if ($rawQty === '') {
                $errors[] = $this->formatError($rowNumber, 'qty', $rawQty, 'Quantity is required.');

                continue;
            }

            $normalizedQty = $this->parseWholeIntegerString($rawQty);

            if ($normalizedQty === null) {
                $errors[] = $this->formatError(
                    $rowNumber,
                    'qty',
                    $rawQty,
                    "Quantity \"{$rawQty}\" must be a positive whole integer.",
                );

                continue;
            }

            $lowerName = mb_strtolower($normalizedName);

            if (isset($seenProductRows[$lowerName])) {
                $firstRow = $seenProductRows[$lowerName];
                $errors[] = $this->formatError(
                    $rowNumber,
                    'product_name',
                    $normalizedName,
                    "Duplicate entry for \"{$normalizedName}\" within the same CSV file (first seen on Row {$firstRow}).",
                );

                continue;
            }

            /** @var Product|null $product */
            $product = $productsByLowerName->get($lowerName);

            if ($product !== null && ! $product->is_active) {
                $errors[] = $this->formatError(
                    $rowNumber,
                    'product_name',
                    $normalizedName,
                    "Product \"{$product->name}\" is inactive in master catalog.",
                );

                continue;
            }

            if ($product !== null && $type === ImportType::InitialStock && isset($existingInventoryProductIds[$product->id])) {
                $errors[] = $this->formatError(
                    $rowNumber,
                    'product_name',
                    $normalizedName,
                    "Opening stock already exists for \"{$product->name}\" in this branch.",
                );

                continue;
            }

            $seenProductRows[$lowerName] = $rowNumber;

            $validOperations[] = [
                'product' => $product,
                'name' => $normalizedName,
                'qty' => $normalizedQty,
            ];
        }

        $totalRows = count($dataRows);
        $importedCount = count($validOperations);
        $failedCount = count($errors);
        $status = $failedCount === 0 ? ImportStatus::Completed : ImportStatus::Failed;

        return DB::transaction(function () use (
            $branchId,
            $actor,
            $type,
            $file,
            $totalRows,
            $importedCount,
            $failedCount,
            $status,
            $errors,
            $validOperations,
        ): ImportBatch {
            $autoCatalogedCount = 0;

            foreach ($validOperations as $operation) {
                /** @var Product|null $product */
                $product = $operation['product'];
                $qty = $operation['qty'];

                if ($product === null) {
                    $product = Product::query()
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower($operation['name'])])
                        ->first();

                    if ($product === null) {
                        $product = Product::create([
                            'name' => $operation['name'],
                            'unit' => 'pcs',
                            'source_branch_id' => $branchId,
                            'is_active' => true,
                        ]);
                        $autoCatalogedCount++;
                    }
                }

                $inventory = BranchInventory::query()
                    ->where('branch_id', $branchId)
                    ->where('product_id', $product->id)
                    ->lockForUpdate()
                    ->first();

                if ($inventory === null) {
                    BranchInventory::create([
                        'branch_id' => $branchId,
                        'product_id' => $product->id,
                        'qty_on_hand' => $qty,
                        'low_stock_threshold' => '0.00',
                    ]);
                } else {
                    $newQty = $type === ImportType::InitialStock
                        ? $qty
                        : Money::add((string) $inventory->qty_on_hand, $qty);

                    $inventory->update([
                        'qty_on_hand' => $newQty,
                    ]);
                }

                InventoryLog::create([
                    'branch_id' => $branchId,
                    'product_id' => $product->id,
                    'transaction_item_id' => null,
                    'user_id' => $actor->id,
                    'change_qty' => $qty,
                    'reason' => 'import',
                ]);
            }

            $batch = ImportBatch::create([
                'branch_id' => $branchId,
                'user_id' => $actor->id,
                'type' => $type,
                'filename' => $file->getClientOriginalName(),
                'total_rows' => $totalRows,
                'imported' => $importedCount,
                'failed' => $failedCount,
                'status' => $status,
                'error_log' => $errors,
            ]);

            $auditAction = $status === ImportStatus::Completed ? 'import.completed' : 'import.failed';

            $this->audit->record(
                $auditAction,
                $batch,
                null,
                [
                    'type' => $type->value,
                    'filename' => $batch->filename,
                    'total_rows' => $totalRows,
                    'imported' => $importedCount,
                    'auto_cataloged' => $autoCatalogedCount,
                    'failed' => $failedCount,
                    'status' => $status->value,
                ],
            );

            return $batch;
        });
    }

    private function resolveBranchId(User $actor): int
    {
        if ($actor->branch_id === null) {
            throw new TenantViolationException('Branch manager must be assigned to a branch.');
        }

        $branchId = (int) $actor->branch_id;

        if ($this->tenant->isScoped() && $this->tenant->branchId() !== $branchId) {
            throw new TenantViolationException;
        }

        return $branchId;
    }

    private function readAndValidateFileContent(UploadedFile $file): string
    {
        $realPath = $file->getRealPath();

        if ($realPath === false || ! is_readable($realPath)) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded CSV file could not be read.',
            ]);
        }

        $content = file_get_contents($realPath);

        if ($content === false || trim($content) === '') {
            throw ValidationException::withMessages([
                'file' => 'The uploaded CSV file is empty.',
            ]);
        }

        // Strip UTF-8 BOM if present.
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        if (str_contains($content, "\0") || ! mb_check_encoding($content, 'UTF-8')) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded file contains invalid or corrupted text encoding.',
            ]);
        }

        if (trim($content) === '') {
            throw ValidationException::withMessages([
                'file' => 'The uploaded CSV file is empty.',
            ]);
        }

        return $content;
    }

    /**
     * @return array{0: array<int, string>, 1: array<int, array<int, string>>}
     */
    private function parseCsv(string $content): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $content);
        $lines = explode("\n", $normalized);

        // Trim trailing empty newline produced by standard editors.
        while ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        if ($lines === []) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded CSV file is empty.',
            ]);
        }

        $headerLine = array_shift($lines);
        $rawHeaders = str_getcsv($headerLine, ',', '"', '\\');
        $headers = array_map(
            static fn (?string $header): string => mb_strtolower(trim((string) $header)),
            $rawHeaders,
        );

        $dataRows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                $dataRows[] = [];

                continue;
            }

            $parsed = str_getcsv($line, ',', '"', '\\');
            $dataRows[] = array_map(
                static fn (?string $cell): string => (string) $cell,
                $parsed,
            );
        }

        return [$headers, $dataRows];
    }

    /**
     * @param  array<int, string>  $headers
     */
    private function validateHeaders(array $headers): void
    {
        if ($headers === [] || $headers === ['']) {
            throw ValidationException::withMessages([
                'file' => 'The CSV file is missing required headers: product_name, qty.',
            ]);
        }

        if (count($headers) !== count(array_unique($headers))) {
            throw ValidationException::withMessages([
                'file' => 'The CSV file contains duplicate column headers.',
            ]);
        }

        $missing = array_diff(self::REQUIRED_HEADERS, $headers);
        $unexpected = array_diff($headers, self::REQUIRED_HEADERS);

        if ($missing !== [] || $unexpected !== []) {
            throw ValidationException::withMessages([
                'file' => 'Invalid CSV headers. Expected columns: product_name, qty.',
            ]);
        }
    }

    /**
     * @param  array<int, string>  $row
     */
    private function isBlankRow(array $row): bool
    {
        if ($row === []) {
            return true;
        }

        foreach ($row as $cell) {
            if (trim($cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private static function normalizeProductName(string $raw): string
    {
        return (string) preg_replace('/\s+/u', ' ', trim($raw));
    }

    private function parseWholeIntegerString(string $raw): ?string
    {
        if (preg_match('/^\+?[1-9]\d*$/', $raw) !== 1) {
            return null;
        }

        $normalized = ltrim($raw, '+');

        return Money::round($normalized);
    }

    /**
     * @return array{row: int, field: string, value: string, reason: string, detail: string}
     */
    private function formatError(int $row, string $field, string $value, string $reason): array
    {
        return [
            'row' => $row,
            'field' => $field,
            'value' => $value,
            'reason' => $reason,
            'detail' => $reason,
        ];
    }
}
