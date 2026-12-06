<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ResultSnapshot;
use App\Services\ResultProcessingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ResultController extends Controller
{
    public function __construct(
        protected ResultProcessingService $resultService
    ) {}

    public function preview(Request $request): JsonResponse
    {
        $request->validate(['exam_id' => 'required|exists:exams,id']);
        $examId = (int) $request->exam_id;

        $previewData = $this->resultService->previewResults($examId);

        return response()->json([
            'success' => true,
            'data' => $previewData,
        ]);
    }

    public function publish(Request $request): JsonResponse
    {
        $request->validate([
            'exam_id' => 'required|exists:exams,id',
            'confirm_incomplete' => 'nullable|boolean',
        ]);

        $examId = (int) $request->exam_id;
        $exam = Exam::findOrFail($examId);

        $preview = $this->resultService->previewResults($examId);
        if (! empty($preview['warnings']) && ! $request->boolean('confirm_incomplete')) {
            return response()->json([
                'success' => false,
                'message' => 'There are unresolved evaluation warnings. Please confirm to proceed with publishing incomplete results.',
                'warnings' => $preview['warnings'],
                'requires_confirmation' => true,
            ], 422);
        }

        try {
            $published = $this->resultService->publishResults($examId, $request->user());
            return response()->json([
                'success' => true,
                'message' => "Results published successfully (Version {$published['version']}). {$published['published_count']} student results are now live.",
                'data' => $published,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Result publication failed: ' . $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Preview top-N / filtered result export before downloading.
     */
    public function exportPreview(Request $request): JsonResponse
    {
        $dataset = $this->buildExportDataset($request);
        $selected = $dataset['rows'];

        $highestScore = ! empty($selected) ? max(array_column($selected, 'obtained_marks')) : 0;
        $cutoffScore = ! empty($selected) ? min(array_column($selected, 'obtained_marks')) : 0;

        return response()->json([
            'success' => true,
            'data' => [
                'exam' => [
                    'id' => $dataset['exam']->id,
                    'code' => $dataset['exam']->code,
                    'title' => $dataset['exam']->title,
                    'total_marks' => $dataset['exam']->total_marks,
                    'status' => $dataset['exam']->status,
                    'is_published' => $dataset['is_published'],
                ],
                'summary' => [
                    'total_evaluated' => $dataset['total_evaluated'],
                    'total_matching' => $dataset['total_matching'],
                    'export_count' => count($selected),
                    'highest_score' => $highestScore,
                    'cutoff_score' => $cutoffScore,
                ],
                'preview_rows' => array_slice($selected, 0, 100),
            ],
        ]);
    }

    /**
     * Export full or Top-N merit list with complete candidate details in CSV or Excel (.xlsx).
     */
    public function exportMeritList(Request $request): StreamedResponse|JsonResponse
    {
        $request->validate([
            'format' => 'nullable|in:csv,xlsx',
        ]);

        $dataset = $this->buildExportDataset($request);
        $exam = $dataset['exam'];
        $rows = $dataset['rows'];
        $limit = $dataset['limit'];
        $format = strtolower((string) $request->input('format', 'csv'));

        $slugCode = strtolower(preg_replace('/[^a-zA-Z0-9_-]+/', '_', $exam->code));
        $topLabel = $limit ? "top_{$limit}" : 'all';
        $baseFilename = "merit_list_{$slugCode}_{$topLabel}";

        $columns = [
            'Overall Merit',
            'Zone Merit',
            'Center Merit',
            'Reg No.',
            'Student Name',
            'Mobile Number',
            'Email',
            'Institution / College',
            'HSC Batch',
            'Gender',
            'Guardian Phone',
            'Address',
            'Zone',
            'Examination Center',
            'Room Number',
            'Seat Number',
            'Merit Score',
            'Total Marks',
            'Percentage (%)',
            'Result Status',
            'Correct Answers',
            'Incorrect Answers',
            'Unanswered',
        ];

        $totalMarks = (float) $exam->total_marks;

        if ($format === 'xlsx') {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Result Export');

            // Write headers
            foreach ($columns as $colIdx => $header) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIdx + 1);
                $sheet->setCellValue("{$colLetter}1", $header);
            }

            $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($columns));
            $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '0F172A'],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ]);
            $sheet->getRowDimension(1)->setRowHeight(24);
            $sheet->freezePane('A2');

            // Text columns so Excel never strips leading zeros or converts phone/reg numbers to scientific notation
            $textCols = [4, 6, 11]; // Reg No., Mobile Number, Guardian Phone (1-based)

            foreach ($rows as $rowIdx => $r) {
                $excelRow = $rowIdx + 2;
                $values = [
                    $r['overall_merit'],
                    $r['zone_merit'],
                    $r['center_merit'],
                    (string) $r['registration_number'],
                    $r['student_name'],
                    (string) ($r['phone'] ?? ''),
                    $r['email'] ?? '',
                    $r['institution'] ?? '',
                    $r['hsc_batch'] ?? '',
                    $r['gender'] ?? '',
                    (string) ($r['guardian_phone'] ?? ''),
                    $r['address'] ?? '',
                    $r['zone_name'] ?? 'N/A',
                    $r['center_name'] ?? 'N/A',
                    $r['room_number'] ?? 'N/A',
                    $r['seat_number'] ?? 'N/A',
                    (float) $r['obtained_marks'],
                    $totalMarks,
                    (float) $r['percentage'],
                    $r['is_passed'] ? 'PASSED' : 'FAILED',
                    $r['correct_count'] ?? '',
                    $r['incorrect_count'] ?? '',
                    $r['unanswered_count'] ?? '',
                ];

                foreach ($values as $colIdx => $val) {
                    $colNumber = $colIdx + 1;
                    $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colNumber);
                    if (in_array($colNumber, $textCols, true)) {
                        $sheet->setCellValueExplicit("{$colLetter}{$excelRow}", (string) $val, DataType::TYPE_STRING);
                    } else {
                        $sheet->setCellValue("{$colLetter}{$excelRow}", $val);
                    }
                }
            }

            foreach (range(1, count($columns)) as $colNumber) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colNumber);
                $sheet->getColumnDimension($colLetter)->setAutoSize(true);
            }

            $filename = "{$baseFilename}.xlsx";
            $headers = [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => "attachment; filename=\"{$filename}\"",
                'Cache-Control' => 'max-age=0',
            ];

            return response()->stream(function () use ($spreadsheet) {
                $writer = new Xlsx($spreadsheet);
                $writer->save('php://output');
                $spreadsheet->disconnectWorksheets();
            }, 200, $headers);
        }

        $filename = "{$baseFilename}.csv";
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        return response()->stream(function () use ($columns, $rows, $totalMarks) {
            $handle = fopen('php://output', 'w');
            // UTF-8 BOM for proper Bengali rendering in Microsoft Excel
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $columns);

            foreach ($rows as $r) {
                fputcsv($handle, [
                    $r['overall_merit'],
                    $r['zone_merit'],
                    $r['center_merit'],
                    $r['registration_number'],
                    $r['student_name'],
                    $r['phone'] ?? '',
                    $r['email'] ?? '',
                    $r['institution'] ?? '',
                    $r['hsc_batch'] ?? '',
                    $r['gender'] ?? '',
                    $r['guardian_phone'] ?? '',
                    $r['address'] ?? '',
                    $r['zone_name'] ?? 'N/A',
                    $r['center_name'] ?? 'N/A',
                    $r['room_number'] ?? 'N/A',
                    $r['seat_number'] ?? 'N/A',
                    $r['obtained_marks'],
                    $totalMarks,
                    $r['percentage'] . '%',
                    $r['is_passed'] ? 'PASSED' : 'FAILED',
                    $r['correct_count'] ?? '',
                    $r['incorrect_count'] ?? '',
                    $r['unanswered_count'] ?? '',
                ]);
            }
            fclose($handle);
        }, 200, $headers);
    }

    /**
     * Build ranked & filtered dataset with full student details for export/preview.
     */
    protected function buildExportDataset(Request $request): array
    {
        $request->validate([
            'exam_id' => 'required|exists:exams,id',
            'limit' => 'nullable|integer|min:1|max:50000',
            'zone_id' => 'nullable|integer|exists:zones,id',
            'center_id' => 'nullable|integer|exists:centers,id',
            'status' => 'nullable|in:all,passed,failed',
        ]);

        $exam = Exam::findOrFail((int) $request->exam_id);
        $limit = $request->filled('limit') ? (int) $request->limit : null;
        $zoneId = $request->filled('zone_id') ? (int) $request->zone_id : null;
        $centerId = $request->filled('center_id') ? (int) $request->center_id : null;
        $statusFilter = $request->input('status', 'all');

        $latestVersion = ResultSnapshot::where('exam_id', $exam->id)->max('version');
        $isPublished = false;

        if ($latestVersion) {
            $snapshots = ResultSnapshot::where('exam_id', $exam->id)
                ->where('version', $latestVersion)
                ->with(['student.user', 'registration.center.zone', 'registration.room'])
                ->orderBy('overall_merit')
                ->orderByDesc('obtained_marks')
                ->get();

            if ($snapshots->isNotEmpty()) {
                $isPublished = true;
                $allRows = $snapshots->map(function ($s) {
                    return [
                        'overall_merit' => $s->overall_merit,
                        'zone_merit' => $s->zone_merit,
                        'center_merit' => $s->center_merit,
                        'registration_number' => $s->student->registration_number,
                        'student_name' => $s->student->user->name,
                        'phone' => $s->student->canonical_phone ?? $s->student->user->phone,
                        'email' => $s->student->user->email,
                        'institution' => $s->student->institution,
                        'hsc_batch' => $s->student->hsc_batch,
                        'gender' => $s->student->gender,
                        'guardian_phone' => $s->student->guardian_phone,
                        'address' => $s->student->address,
                        'zone_id' => $s->registration->center?->zone_id,
                        'zone_name' => $s->registration->center?->zone?->name ?? 'N/A',
                        'center_id' => $s->registration->center_id,
                        'center_name' => $s->registration->center?->name ?? 'N/A',
                        'room_number' => $s->registration->room?->room_number ?? 'N/A',
                        'seat_number' => $s->registration->seat_number ?? 'N/A',
                        'obtained_marks' => (float) $s->obtained_marks,
                        'percentage' => (float) $s->percentage,
                        'is_passed' => (bool) $s->is_passed,
                        'correct_count' => $s->correct_count,
                        'incorrect_count' => $s->incorrect_count,
                        'unanswered_count' => $s->unanswered_count,
                    ];
                })->values()->all();
            } else {
                $allRows = $this->resultService->calculateRanks($exam);
            }
        } else {
            $allRows = $this->resultService->calculateRanks($exam);
        }

        $totalEvaluated = count($allRows);

        $filtered = array_values(array_filter($allRows, function ($row) use ($zoneId, $centerId, $statusFilter) {
            if ($zoneId && (int) ($row['zone_id'] ?? 0) !== $zoneId) {
                return false;
            }
            if ($centerId && (int) ($row['center_id'] ?? 0) !== $centerId) {
                return false;
            }
            if ($statusFilter === 'passed' && ! $row['is_passed']) {
                return false;
            }
            if ($statusFilter === 'failed' && $row['is_passed']) {
                return false;
            }
            return true;
        }));

        $totalMatching = count($filtered);

        if ($limit !== null) {
            $filtered = array_slice($filtered, 0, $limit);
        }

        return [
            'exam' => $exam,
            'is_published' => $isPublished,
            'total_evaluated' => $totalEvaluated,
            'total_matching' => $totalMatching,
            'limit' => $limit,
            'rows' => $filtered,
        ];
    }
}
