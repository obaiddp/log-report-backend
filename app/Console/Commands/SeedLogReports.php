<?php

namespace App\Console\Commands;

use App\Models\Department;
use App\Models\IssueType;
use App\Models\ItemType;
use App\Models\SupportLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SeedLogReports extends Command
{
    protected $signature = 'logs:seed
        {file? : CSV file to import (default: database/seeders/data/log_reports.csv)}
        {--department= : Fallback department code/name when the CSV has no department column}
        {--created-by=mudassir.shahid@cef.org.pk : Fallback creator email}
        {--map-department=* : Department alias in the form raw=code (repeatable)}
        {--create-missing : Create missing departments, item types and issue types}
        {--collapse-duplicates : Import identical rows only once}
        {--dry-run : Validate and show a summary without saving anything}';

    protected $description = 'Idempotently seed historical support logs. Existing logs are never updated or deleted.';

    // CSV header (letters only, lowercase) => internal key.
    private const COLUMNS = [
        'date' => 'date',
        'issuedate' => 'date',
        'initiatedby' => 'initiated_by',
        'initiated' => 'initiated_by',
        'department' => 'department',
        'departmentcode' => 'department',
        'dept' => 'department',
        'deptcode' => 'department',
        'item' => 'item',
        'itemasset' => 'item',
        'asset' => 'item',
        'issuetype' => 'issue_type',
        'type' => 'issue_type',
        'issue' => 'details',
        'issuedetails' => 'details',
        'details' => 'details',
        'problem' => 'details',
        'status' => 'status',
        'workedby' => 'worker',
        'worker' => 'worker',
        'assignedto' => 'worker',
        'technician' => 'worker',
    ];

    private const STATUS_MAP = [
        'resolved' => 'resolved',
        'solved' => 'resolved',
        'completed' => 'resolved',
        'closed' => 'closed',
        'outdoor_repairing' => 'outdoor_repairing',
        'outdoor' => 'outdoor_repairing',
        'indoor_repairing' => 'indoor_repairing',
        'indoor' => 'indoor_repairing',
        'in_progress' => 'in_progress',
        'inprogress' => 'in_progress',
        'open' => 'in_progress',
    ];

    // Common misspellings in the historical sheets. Override/extend with --map-department.
    private const DEFAULT_DEPARTMENT_ALIASES = [
        'exectives' => 'executives',
        'executive' => 'executives',
        'executives' => 'executives',
    ];

    /** @var array<int, string> */
    private array $createdReference = [];

    private bool $dryRun = false;

    /** @var array<string, int> */
    private array $placeholders = [];

    private int $nextPlaceholder = -1;

    public function handle(): int
    {
        $this->dryRun = (bool) $this->option('dry-run');

        $path = $this->argument('file') ?: database_path('seeders/data/log_reports.csv');

        if (! is_file($path)) {
            $this->error("File not found: {$path}");

            return self::FAILURE;
        }

        $fallback = User::where('email', $this->option('created-by'))->first();

        if (! $fallback) {
            $this->error('Fallback creator not found: '.$this->option('created-by'));

            return self::FAILURE;
        }

        $aliases = self::DEFAULT_DEPARTMENT_ALIASES;

        foreach ((array) $this->option('map-department') as $pair) {
            if (! str_contains($pair, '=')) {
                $this->error("Invalid --map-department value \"{$pair}\". Use raw=code.");

                return self::FAILURE;
            }

            [$from, $to] = array_map(
                fn ($value) => mb_strtolower($this->clean($value)),
                explode('=', $pair, 2)
            );

            if ($from === '' || $to === '') {
                $this->error("Invalid --map-department value \"{$pair}\". Use raw=code.");

                return self::FAILURE;
            }

            $aliases[$from] = $to;
        }

        [$rawRows, $errors] = $this->readCsv($path);

        if ($rawRows === null) {
            return self::FAILURE;
        }

        if ($errors) {
            return $this->failWithErrors($errors);
        }

        $createMissing = (bool) $this->option('create-missing');

        // Users are never created, so validate them before creating any reference data.
        $workerIds = [];
        foreach (array_unique(array_column($rawRows, 'worker')) as $raw) {
            if ($raw === '') {
                continue;
            }

            $id = $this->resolveUser($raw);

            if ($id === null) {
                $errors[] = "unknown worker \"{$raw}\" (must match an existing user name or email)";
            } else {
                $workerIds[$raw] = $id;
            }
        }

        if ($errors) {
            return $this->failWithErrors($errors);
        }

        // Resolve each distinct reference value once, so we do not create duplicates.
        $departmentIds = [];
        foreach (array_unique(array_column($rawRows, 'department')) as $raw) {
            $id = $this->resolveDepartment($raw, $aliases, $createMissing);

            if ($id === null) {
                $errors[] = "unknown department \"{$raw}\" (use --map-department or --create-missing)";
            } else {
                $departmentIds[$raw] = $id;
            }
        }

        $itemIds = [];
        foreach (array_unique(array_column($rawRows, 'item')) as $raw) {
            $id = $this->resolveItemType($raw, $createMissing);

            if ($id === null) {
                $errors[] = "unknown item \"{$raw}\" (use --create-missing)";
            } else {
                $itemIds[$raw] = $id;
            }
        }

        $issueTypeIds = [];
        foreach (array_unique(array_merge(...array_column($rawRows, 'issue_types'))) as $raw) {
            $id = $this->resolveIssueType($raw, $createMissing);

            if ($id === null) {
                $errors[] = "unknown issue type \"{$raw}\" (use --create-missing)";
            } else {
                $issueTypeIds[$raw] = $id;
            }
        }

        if ($errors) {
            return $this->failWithErrors($errors);
        }

        // Build fully-resolved rows.
        $rows = [];
        foreach ($rawRows as $raw) {
            $ids = array_values(array_unique(array_map(
                fn ($name) => $issueTypeIds[$name],
                $raw['issue_types']
            )));
            sort($ids);

            $stamp = $raw['date']->copy()->setTime(9, 0);
            $workerId = $raw['worker'] === '' ? null : $workerIds[$raw['worker']];

            $rows[] = [
                'line' => $raw['line'],
                'date' => $raw['date'],
                'initiated_by' => $raw['initiated_by'],
                'department_id' => $departmentIds[$raw['department']],
                'item_type_id' => $itemIds[$raw['item']],
                'issue_type_ids' => $ids,
                'issue_details' => $raw['details'] === '' ? null : $raw['details'],
                'status' => $raw['status'],
                'assigned_to' => $workerId,
                'created_by' => $workerId ?? $fallback->id,
                'resolved_at' => in_array($raw['status'], ['resolved', 'closed'], true) ? $stamp : null,
                'closed_at' => $raw['status'] === 'closed' ? $stamp : null,
                'stamp' => $stamp,
                'fingerprint' => implode('|', [
                    $raw['date']->toDateString(),
                    mb_strtolower($raw['initiated_by']),
                    $departmentIds[$raw['department']],
                    $itemIds[$raw['item']],
                    implode(',', $ids),
                    mb_strtolower((string) ($raw['details'] ?? '')),
                    $raw['status'],
                    $workerId ?? 'null',
                ]),
            ];
        }

        // Skip rows that already exist, preserving the number of repeated rows in the file.
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['fingerprint']][] = $row;
        }

        $toImport = [];
        $skipped = 0;

        foreach ($groups as $group) {
            $desired = $this->option('collapse-duplicates') ? 1 : count($group);
            $need = max(0, $desired - $this->existingCount($group[0]));
            $skipped += count($group) - $need;

            foreach (array_slice($group, 0, $need) as $row) {
                $toImport[] = $row;
            }
        }

        usort($toImport, fn ($a, $b) => $a['line'] <=> $b['line']);

        $this->info('Rows read from file:     '.count($rows));
        $this->info('Already in database:     '.$skipped.' (skipped)');
        $this->info('Will be imported:        '.count($toImport));

        if ($this->createdReference) {
            $this->warn(
                ($this->dryRun ? 'Reference data to create: ' : 'Reference data created:  ')
                .implode(', ', array_unique($this->createdReference))
            );
        }

        if ($this->dryRun) {
            $this->warn('Dry run: nothing was saved.');

            return self::SUCCESS;
        }

        if (! $toImport) {
            $this->info('Nothing to import.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($toImport) {
            foreach ($toImport as $row) {
                $log = new SupportLog;
                $log->forceFill([
                    'ticket_number' => (string) Str::uuid(), // replaced below
                    'issue_date' => $row['date']->toDateString(),
                    'initiated_by' => $row['initiated_by'],
                    'department_id' => $row['department_id'],
                    'item_type_id' => $row['item_type_id'],
                    'status' => $row['status'],
                    'issue_details' => $row['issue_details'],
                    'assigned_to' => $row['assigned_to'],
                    'created_by' => $row['created_by'],
                    'resolved_at' => $row['resolved_at'],
                    'closed_at' => $row['closed_at'],
                    'created_at' => $row['stamp'],
                    'updated_at' => $row['stamp'],
                ])->save();

                DB::table('support_logs')->where('id', $log->id)->update([
                    'ticket_number' => sprintf('SL-%s-%06d', $row['date']->format('Y'), $log->id),
                ]);

                if ($row['issue_type_ids']) {
                    $log->issueTypes()->sync($row['issue_type_ids']);
                }
            }
        });

        $this->info('Done. Imported '.count($toImport).' support log(s).');

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $errors
     */
    private function failWithErrors(array $errors): int
    {
        $this->error(count($errors).' row(s) have problems. Nothing was imported:');

        foreach (array_unique($errors) as $message) {
            $this->line("  {$message}");
        }

        return self::FAILURE;
    }

    /**
     * @return array{0: array<int, array<string, mixed>>|null, 1: array<int, string>}
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            $this->error('Could not open the CSV file.');

            return [null, []];
        }

        try {
            $firstLine = (string) fgets($handle);
            rewind($handle);
            $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

            $first = fgetcsv($handle, 0, $delimiter) ?: [];
            if ($first) {
                $first[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $first[0]); // Excel BOM
            }

            $headerKeys = array_map(fn ($value) => $this->headerKey($value), $first);
            $recognized = array_intersect($headerKeys, array_keys(self::COLUMNS));
            $hasHeader = count($recognized) >= 3;

            if ($hasHeader) {
                $idx = [];
                foreach ($first as $i => $name) {
                    $key = $this->headerKey($name);
                    if (isset(self::COLUMNS[$key])) {
                        $idx[self::COLUMNS[$key]] = $i;
                    }
                }
                $rawRows = [];
            } else {
                // Headerless files are the 7-column daily log format.
                $idx = [
                    'date' => 0,
                    'initiated_by' => 1,
                    'item' => 2,
                    'issue_type' => 3,
                    'details' => 4,
                    'status' => 5,
                    'worker' => 6,
                ];
                $rawRows = [$first];
            }

            $required = ['date', 'initiated_by', 'item', 'status'];
            $missing = array_diff($required, array_keys($idx));

            if ($missing) {
                $this->error('Missing columns in the header row: '.implode(', ', $missing));

                return [null, []];
            }

            $fallbackDepartment = $this->clean((string) $this->option('department'));

            if (! isset($idx['department']) && $fallbackDepartment === '') {
                $this->error('The CSV has no department column. Pass --department=CODE.');

                return [null, []];
            }

            while (($raw = fgetcsv($handle, 0, $delimiter)) !== false) {
                $rawRows[] = $raw;
            }

            $rows = [];
            $errors = [];
            $line = $hasHeader ? 1 : 0;

            foreach ($rawRows as $raw) {
                $line++;

                if (count(array_filter($raw, fn ($cell) => trim((string) $cell) !== '')) === 0) {
                    continue;
                }

                $get = function (string $key) use ($raw, $idx): string {
                    $index = $idx[$key] ?? null;

                    return $index === null ? '' : $this->clean($raw[$index] ?? '');
                };
                $rowErrors = [];

                $date = $this->parseDate($get('date'));
                if (! $date) {
                    $rowErrors[] = "bad date \"{$get('date')}\" (use day/month/year)";
                }

                $initiatedBy = $get('initiated_by');
                if ($initiatedBy === '') {
                    $rowErrors[] = 'empty "INITIATED BY"';
                }

                $department = isset($idx['department']) ? $get('department') : $fallbackDepartment;
                if ($department === '') {
                    $rowErrors[] = 'empty "Department Code"';
                }

                $item = $get('item');
                if ($item === '') {
                    $rowErrors[] = 'empty "ITEM /ASSET"';
                }

                $issueText = $get('issue_type');
                $issueTypes = [];
                if ($issueText !== '') {
                    foreach (preg_split('/\s*(?:&|,|\/|\band\b)\s*/iu', $issueText) as $part) {
                        $part = $this->clean($part);
                        if ($part !== '') {
                            $issueTypes[] = $part;
                        }
                    }
                }
                $issueTypes = array_values(array_unique($issueTypes));

                $statusKey = trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($get('status'))), '_');
                $status = self::STATUS_MAP[$statusKey] ?? null;
                if (! $status) {
                    $rowErrors[] = "unknown status \"{$get('status')}\"";
                }

                $worker = $get('worker');

                if ($rowErrors) {
                    $errors[] = "Line {$line}: ".implode('; ', $rowErrors);

                    continue;
                }

                $rows[] = [
                    'line' => $line,
                    'date' => $date,
                    'initiated_by' => $initiatedBy,
                    'department' => $department,
                    'item' => $item,
                    'issue_types' => $issueTypes,
                    'details' => $get('details'),
                    'status' => $status,
                    'worker' => $worker,
                ];
            }

            return [$rows, $errors];
        } finally {
            fclose($handle);
        }
    }

    private function resolveDepartment(string $raw, array $aliases, bool $create): ?int
    {
        $raw = $this->clean($raw);
        $key = mb_strtolower($raw);
        $canonical = $aliases[$key] ?? $key;

        $existing = Department::query()
            ->whereRaw('LOWER(TRIM(code)) = ?', [$canonical])
            ->orWhereRaw('LOWER(TRIM(name)) = ?', [$canonical])
            ->first();

        if ($existing) {
            return $existing->id;
        }

        if (! $create) {
            return null;
        }

        $code = Str::slug($canonical);
        $name = Str::headline($canonical);

        if ($this->dryRun) {
            $this->createdReference[] = "department \"{$name}\" ({$code})";

            return $this->placeholder('department:'.$canonical);
        }

        $department = Department::firstOrCreate(
            ['code' => $code],
            ['name' => $name]
        );

        if ($department->wasRecentlyCreated) {
            $this->createdReference[] = "department \"{$department->name}\" ({$department->code})";
        }

        return $department->id;
    }

    private function resolveItemType(string $raw, bool $create): ?int
    {
        $raw = $this->clean($raw);

        $existing = ItemType::query()
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($raw)])
            ->first();

        if ($existing) {
            return $existing->id;
        }

        if (! $create) {
            return null;
        }

        if ($this->dryRun) {
            $this->createdReference[] = "item type \"{$raw}\"";

            return $this->placeholder('item:'.mb_strtolower($raw));
        }

        $item = ItemType::create(['name' => $raw]);
        $this->createdReference[] = "item type \"{$item->name}\"";

        return $item->id;
    }

    private function resolveIssueType(string $raw, bool $create): ?int
    {
        $raw = $this->clean($raw);

        $existing = IssueType::query()
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($raw)])
            ->first();

        if ($existing) {
            return $existing->id;
        }

        if (! $create) {
            return null;
        }

        if ($this->dryRun) {
            $this->createdReference[] = "issue type \"{$raw}\"";

            return $this->placeholder('issue:'.mb_strtolower($raw));
        }

        $issue = IssueType::create(['name' => $raw]);
        $this->createdReference[] = "issue type \"{$issue->name}\"";

        return $issue->id;
    }

    private function placeholder(string $key): int
    {
        return $this->placeholders[$key] ??= $this->nextPlaceholder--;
    }

    private function resolveUser(string $raw): ?int
    {
        $raw = mb_strtolower($this->clean($raw));

        $user = User::query()
            ->where(function ($query) use ($raw) {
                $query->whereRaw('LOWER(TRIM(name)) = ?', [$raw])
                    ->orWhereRaw('LOWER(TRIM(email)) = ?', [$raw]);
            })
            ->first();

        return $user?->id;
    }

    private function existingCount(array $row): int
    {
        $query = SupportLog::query()
            ->whereDate('issue_date', $row['date']->toDateString())
            ->whereRaw('LOWER(TRIM(initiated_by)) = ?', [mb_strtolower($row['initiated_by'])])
            ->where('department_id', $row['department_id'])
            ->where('item_type_id', $row['item_type_id'])
            ->where('status', $row['status']);

        $row['issue_details'] === null
            ? $query->whereNull('issue_details')
            : $query->whereRaw('LOWER(TRIM(issue_details)) = ?', [mb_strtolower($row['issue_details'])]);

        $row['assigned_to'] === null
            ? $query->whereNull('assigned_to')
            : $query->where('assigned_to', $row['assigned_to']);

        $count = 0;

        foreach ($query->with('issueTypes')->get() as $log) {
            $ids = $log->issueTypes->pluck('id')->sort()->values()->all();

            if ($ids === $row['issue_type_ids']) {
                $count++;
            }
        }

        return $count;
    }

    private function parseDate(string $text): ?Carbon
    {
        $text = trim($text);

        if (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$#', $text, $m)) {
            // Historical sheets use day/month/year (e.g. 13/4/2026).
            $day = (int) $m[1];
            $month = (int) $m[2];
            $year = (int) $m[3];
        } elseif (preg_match('#^(\d{4})[/-](\d{1,2})[/-](\d{1,2})$#', $text, $m)) {
            $year = (int) $m[1];
            $month = (int) $m[2];
            $day = (int) $m[3];
        } else {
            return null;
        }

        // Catch typos such as 7/10/0206 (meant to be 2026).
        if ($year < 2000 || $year > 2100 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return Carbon::create($year, $month, $day, 0, 0, 0);
    }

    private function clean(?string $value): string
    {
        $value = preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $value) ?? '';

        return trim($value);
    }

    private function headerKey(mixed $value): string
    {
        return preg_replace('/[^a-z]/', '', mb_strtolower((string) $value)) ?? '';
    }
}

/*
php artisan logs:seed app/Private/Imports/daily_logs.csv --department=training --create-missing --dry-run
*/