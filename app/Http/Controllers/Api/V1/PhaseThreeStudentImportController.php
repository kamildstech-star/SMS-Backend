<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\StudentIntake\ImportStudentRowsRejected;
use App\Domain\StudentIntake\StudentImport;
use App\Domain\StudentIntake\StudentImportCsv;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PhaseThreeStudentImportController
{
    public function __invoke(Request $request, StudentImportCsv $csv, StudentImport $import): JsonResponse
    {
        $actor = $request->user();
        $import->authorize($actor);
        $input = $request->validate([
            'file' => ['required', 'file', 'max:'.StudentImportCsv::MAX_KIB],
            'mode' => ['required', 'in:preview,commit'],
            'request_key' => ['required_if:mode,commit', 'prohibited_if:mode,preview', 'uuid'],
            'preview_token' => ['required_if:mode,commit', 'prohibited_if:mode,preview', 'string', 'max:4096'],
        ]);
        $source = $csv->read($input['file']);
        if ($input['mode'] === 'preview') {
            return response()->json(['data' => $import->preview($actor, $source)]);
        }

        try {
            $result = $import->commit($actor, $source, $input['preview_token'], strtolower($input['request_key']));
        } catch (ImportStudentRowsRejected $error) {
            $fields = [];
            foreach ($error->summary['errors'] as $row) {
                foreach ($row['errors'] as $field => $messages) {
                    $label = preg_match('/\A[a-z][a-z0-9_]*\z/D', $field) ? $field : 'record';
                    $fields['rows.'.$row['row'].'.'.$label] = $messages;
                }
            }

            return response()->json(['message' => $error->getMessage(), 'errors' => $fields, 'data' => $error->summary], 422);
        }

        return response()->json(['data' => $result], $result['replayed'] ? 200 : 201);
    }
}
