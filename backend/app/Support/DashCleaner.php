<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Site settings → "Replace dashes": swaps every em dash (—) — and, if asked,
 * every en dash (–) — in the website's content for a plain hyphen (-).
 *
 * Works straight on the database, table by table, so it reaches every field
 * at once: page sections, services, case studies, posts, team, settings…
 * JSON columns are covered too (Laravel stores "—" there as "—").
 * Visitor-submitted data (comments, contact forms, subscribers), code
 * snippets, redirects and framework tables are left alone.
 */
class DashCleaner
{
    /** Tables never touched. */
    private const SKIP_TABLES = [
        'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations', 'sessions',
        'users', 'password_reset_tokens', 'personal_access_tokens',
        'comments', 'contact_submissions', 'newsletter_subscribers', 'custom_scripts', 'redirects',
        'notifications', 'imports', 'exports', 'failed_import_rows',
    ];

    /** How json_encode() writes the dashes inside JSON columns: a backslash, then u2014 / u2013. */
    private const ESCAPED_EM = '\\u2014';

    private const ESCAPED_EN = '\\u2013';

    /** Settings that hold credentials or codes, never text. */
    private const SKIP_SETTING_PREFIXES = ['smtp_', 'frontend_revalidate', 'google_', 'meta_pixel'];

    /**
     * @return array{dashes: int, tables: array<string, int>}
     */
    public static function run(bool $enDashes = false): array
    {
        $pairs = ['—' => '-', self::ESCAPED_EM => '-'];
        if ($enDashes) {
            $pairs += ['–' => '-', self::ESCAPED_EN => '-'];
        }
        $needles = $enDashes ? ['—', 'u2014', '–', 'u2013'] : ['—', 'u2014'];

        $total = 0;
        $tables = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (in_array($table, self::SKIP_TABLES, true)) {
                continue;
            }
            $textColumns = collect(Schema::getColumns($table))
                ->filter(fn (array $c) => preg_match('/char|text|json|clob/i', (string) $c['type_name']))
                ->pluck('name')
                ->all();
            if ($textColumns === [] || ! Schema::hasColumn($table, 'id')) {
                continue;
            }

            $changed = 0;
            $query = DB::table($table)->select(['id', ...$textColumns]);
            $query->where(function ($q) use ($textColumns, $needles) {
                foreach ($textColumns as $column) {
                    foreach ($needles as $needle) {
                        $q->orWhere($column, 'like', '%'.$needle.'%');
                    }
                }
            });
            if ($table === 'settings') {
                foreach (self::SKIP_SETTING_PREFIXES as $prefix) {
                    $query->where('key', 'not like', $prefix.'%');
                }
            }

            foreach ($query->get() as $row) {
                $updates = [];
                foreach ($textColumns as $column) {
                    $value = $row->{$column};
                    if (! is_string($value)) {
                        continue;
                    }
                    $new = strtr($value, $pairs);
                    if ($new !== $value) {
                        $updates[$column] = $new;
                        $changed += array_sum(array_map(fn (string $dash) => substr_count($value, $dash), array_keys($pairs)));
                    }
                }
                if ($updates !== []) {
                    DB::table($table)->where('id', $row->id)->update($updates);
                }
            }
            if ($changed > 0) {
                $tables[$table] = $changed;
                $total += $changed;
            }
        }

        if ($total > 0) {
            Cache::forget('settings:all');
            ContentCache::bust();
        }

        return ['dashes' => $total, 'tables' => $tables];
    }
}
