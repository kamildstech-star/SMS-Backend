<?php

namespace App\Domain\StudentIntake;

use RuntimeException;

final class ImportStudentRowsRejected extends RuntimeException
{
    public function __construct(public readonly array $summary)
    {
        parent::__construct('No rows were imported. Correct the marked rows and preview again.');
    }
}
