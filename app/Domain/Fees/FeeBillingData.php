<?php

namespace App\Domain\Fees;

use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;

final class FeeBillingData
{
    public static function authorize(User $actor, ?string $permission = null): void
    {
        FeeAccess::require($actor, ...($permission === null ? [] : [$permission]));
    }

    public static function requirePKR(School $school): void
    {
        abort_unless($school->settings()->value('currency') === 'PKR', 409,
            'This fee ledger supports PKR only. Confirm the school currency before posting.');
    }

    public static function money(int $minimum = 0): array
    {
        return ['required', 'integer:strict', 'min:'.$minimum, 'max:'.FeeAccess::MAX_PAISA];
    }

    public static function year(School $school, int $id, bool $write = false): object
    {
        $year = StudentData::find('academic_years', $school->id, $id);
        if ($write) {
            abort_if($year->status === 'closed', 409, 'The academic year is closed to new billing configuration and invoice generation.');
        }

        return $year;
    }

    public static function dateWithin(string $date, object $year, string $field): void
    {
        StudentData::require($date >= $year->starts_on && $date < $year->ends_on, $field, 'Choose a date inside this academic year.');
    }

    public static function project(object $row, array $fields): array
    {
        $result = StudentData::fields($row, $fields);
        foreach ($result as $key => &$value) {
            if ($value !== null && ($key === 'created_by' || $key === 'position' || str_ends_with($key, '_paisa'))) {
                $value = (int) $value;
            } elseif ($key === 'late_applied' || $key === 'is_active') {
                $value = (bool) $value;
            }
        }

        return $result;
    }
}
