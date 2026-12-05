<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only. The marble dates on a bill (policy_aging_date, policy_loading_date) are typed
 * as free text in the app. Before turning them into real date columns, this shows which
 * formats are actually stored, how many rows use each, and an example of each.
 */
class BillDatesReport extends Command
{
    protected $signature = 'bills:date-report';

    protected $description = 'Show the formats stored in the bills\' marble date fields (read-only).';

    /** Format name => pattern, checked in this order. */
    private const FORMATS = [
        'YYYY-MM-DD' => '/^\d{4}-\d{2}-\d{2}$/',
        'YYYY-MM-DD HH:MM(:SS)' => '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?(\.\d+)?Z?$/',
        'DD/MM/YYYY' => '/^\d{1,2}\/\d{1,2}\/\d{4}$/',
        'DD-MM-YYYY' => '/^\d{1,2}-\d{1,2}-\d{4}$/',
        'Arabic digits' => '/[\x{0660}-\x{0669}]/u',
    ];

    public function handle(): int
    {
        foreach (['policy_aging_date', 'policy_loading_date'] as $column) {
            $counts = [];
            $examples = [];
            foreach (DB::table('policies')->select($column)->cursor() as $row) {
                $value = trim((string) $row->{$column});
                $format = $value === '' ? 'empty' : 'other text';
                foreach (self::FORMATS as $name => $pattern) {
                    if ($value !== '' && preg_match($pattern, $value)) {
                        $format = $name;
                        break;
                    }
                }
                $counts[$format] = ($counts[$format] ?? 0) + 1;
                $examples[$format] ??= $value === '' ? '-' : mb_substr($value, 0, 40);
            }

            $this->info($column);
            arsort($counts);
            $this->table(['Format', 'Rows', 'Example'], collect($counts)->map(fn ($n, $f) => [$f, $n, $examples[$f]])->values()->all());
        }

        $this->line('Only formats other than "empty" and "other text" can be converted to dates automatically.');

        return self::SUCCESS;
    }
}
