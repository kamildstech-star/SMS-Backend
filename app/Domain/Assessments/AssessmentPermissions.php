<?php

namespace App\Domain\Assessments;

final class AssessmentPermissions
{
    public const CAPABILITIES = [
        'exams.view' => 'Access exams within assigned scope',
        'exams.all' => 'Access all exam sections in this school',
        'exams.manage' => 'Configure assessments and request published revisions',
        'exams.mark' => 'Record marks in authorized subjects',
        'exams.submit' => 'Submit completed marks for review',
        'exams.approve' => 'Review and approve submitted results',
        'exams.publish' => 'Publish approved result revisions',
        'exams.results' => 'Read published school results and private report cards',
        'promotions.view' => 'View student promotion history',
        'promotions.manage' => 'Preview and execute student year transitions',
    ];
}
