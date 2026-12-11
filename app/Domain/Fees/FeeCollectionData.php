<?php

namespace App\Domain\Fees;

use App\Domain\Students\StudentData;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FeeCollectionData
{
    public const MAX_PAISA = FeeAccess::MAX_PAISA;

    public static function table(string $table, int $school): Builder
    {
        return StudentData::scoped($table, $school);
    }

    public static function insert(string $table, int $school, array $values): int
    {
        $now = now();

        return DB::table($table)->insertGetId(['school_id' => $school] + $values + ['created_at' => $now, 'updated_at' => $now]);
    }

    public static function money(int $minimum = 1): array
    {
        return ['required', 'integer:strict', 'between:'.$minimum.','.self::MAX_PAISA];
    }

    public static function key(): array
    {
        return ['required', 'string', 'uuid'];
    }

    public static function hash(array $values): string
    {
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    public static function reference(string $value): string
    {
        return Str::upper(preg_replace('/\s+/u', '', $value) ?? '');
    }

    public static function bankChannel(string $value): string
    {
        return Str::upper(Str::squish($value));
    }

    public static function saved(string $table, int $school, string $key, string $hash): ?object
    {
        $row = self::table($table, $school)->where('client_key', $key)->first();
        if ($row !== null) {
            abort_unless(hash_equals((string) $row->request_hash, $hash), 409, 'This operation key was already used for a different request.');
        }

        return $row;
    }

    public static function project(object $row, array $fields): array
    {
        $data = StudentData::fields($row, $fields);
        foreach ($data as $key => &$value) {
            if ($value !== null && (str_ends_with($key, '_paisa') || str_ends_with($key, '_by'))) {
                $value = (int) $value;
            }
        }
        unset($value);

        return $data;
    }
}
