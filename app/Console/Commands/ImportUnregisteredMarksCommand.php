<?php

namespace App\Console\Commands;

use App\Models\Center;
use App\Models\Exam;
use App\Models\ExamRegistration;
use App\Models\Marks;
use App\Models\ResultSnapshot;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\PhoneNormalizationService;
use App\Services\ResultProcessingService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ImportUnregisteredMarksCommand extends Command
{
    protected $signature = 'students:import-unregistered-marks
                            {--csv= : Path to CSV file}
                            {--exam=NME-26 : Exam code to enroll students into}
                            {--dry-run : Preview changes without modifying the database}
                            {--republish : Re-publish official results snapshot if exam is already published and new marks were added}';

    protected $description = 'Enroll unregistered examinees and import their direct marks into NEXT MEDICALIAN EXAM 2026 without altering existing students or existing marks';

    public function handle(PhoneNormalizationService $phoneService): int
    {
        $csvPath = $this->option('csv') ?: database_path('data/nme_not_reg_marks.csv');
        $isDryRun = (bool) $this->option('dry-run');

        if (! file_exists($csvPath)) {
            $this->error("CSV file not found: {$csvPath}");
            return 1;
        }

        $examCode = trim((string) ($this->option('exam') ?: 'NME-26'));
        $exam = Exam::where('code', $examCode)->first()
            ?? Exam::where('title', 'like', '%NEXT MEDICALIAN EXAM 2026%')->first();

        if (! $exam) {
            $this->error("Target exam not found (code: {$examCode}). Aborting to prevent creating a duplicate exam.");
            return 1;
        }

        $evaluator = User::where('role', 'admin')->orderBy('id')->first();
        if (! $evaluator) {
            $this->error('No admin user found to attribute evaluated_by on marks records.');
            return 1;
        }

        $centerCodeMap = Center::pluck('id', 'code')->all();

        $this->info(($isDryRun ? '[DRY-RUN] ' : '') . "Exam: [{$exam->code}] {$exam->title} (ID: {$exam->id}, Status: {$exam->status}, Total Marks: {$exam->total_marks})");
        $this->info("Before import -> Registrations: " . ExamRegistration::where('exam_id', $exam->id)->count() . ", Marks: " . Marks::whereHas('registration', fn ($q) => $q->where('exam_id', $exam->id))->count());

        $handle = fopen($csvPath, 'r');
        if (! $handle) {
            $this->error("Failed to open CSV file: {$csvPath}");
            return 1;
        }

        // Skip header row (SL,Name,Phone,HSC Batch,College,Branch,Student Type,Mark)
        fgetcsv($handle);

        $rows = [];
        $seenRegNos = [];
        $duplicateInSheet = [];
        $unparseablePhoneRows = [];
        $nonStandardPhones = [];
        $blankMarkRows = [];
        $missingNameRows = [];
        $rowNum = 1;

        while (($row = fgetcsv($handle)) !== false) {
            $rowNum++;
            if (empty(array_filter($row, fn ($v) => trim((string) $v) !== ''))) {
                continue;
            }

            $name = trim((string) ($row[1] ?? ''));
            $rawPhone = trim((string) ($row[2] ?? ''));
            $hscBatch = trim((string) ($row[3] ?? ''));
            $college = trim((string) ($row[4] ?? ''));
            $branch = trim((string) ($row[5] ?? ''));
            $rawMark = trim((string) ($row[7] ?? ''));

            $parsed = $phoneService->parse($rawPhone);
            if ($parsed) {
                $canonicalPhone = $parsed['canonical_phone'];
                $regNo = $parsed['registration_number'];
            } else {
                $digits = preg_replace('/\D/', '', $rawPhone);
                if (strlen($digits) >= 6 && strlen($digits) <= 18) {
                    $canonicalPhone = $digits;
                    $regNo = $digits;
                    $nonStandardPhones[] = "Row {$rowNum}: {$name} ({$rawPhone}, mark: {$rawMark})";
                } else {
                    $unparseablePhoneRows[] = "Row {$rowNum}: {$name} ({$rawPhone})";
                    continue;
                }
            }

            if (isset($seenRegNos[$regNo])) {
                $duplicateInSheet[] = "Row {$rowNum}: {$name} (reg: {$regNo}, mark: {$rawMark}) duplicates Row {$seenRegNos[$regNo]['row']} ({$seenRegNos[$regNo]['name']}, mark: {$seenRegNos[$regNo]['mark']})";
                continue;
            }
            $seenRegNos[$regNo] = ['row' => $rowNum, 'name' => $name, 'mark' => $rawMark];

            $markValue = null;
            if ($rawMark === '' || ! is_numeric($rawMark)) {
                $blankMarkRows[] = "Row {$rowNum}: {$name} (reg: {$regNo})";
            } else {
                $markValue = round((float) $rawMark, 2);
                if ($markValue > (float) $exam->total_marks) {
                    $this->warn("Row {$rowNum} ({$regNo}) mark {$markValue} exceeds exam total_marks ({$exam->total_marks}); skipping mark.");
                    $markValue = null;
                }
            }

            if ($name === '') {
                $missingNameRows[] = "Row {$rowNum}: reg {$regNo} (mark: {$rawMark})";
            }

            $normalizedBatch = $hscBatch !== ''
                ? (preg_match('/^\d{4}$/', $hscBatch) ? 'HSC ' . substr($hscBatch, -2) : mb_substr($hscBatch, 0, 20))
                : null;

            $centerCode = $this->resolveCenterCode($branch);
            $centerId = $centerCode ? ($centerCodeMap[$centerCode] ?? null) : null;

            $rows[] = [
                'row' => $rowNum,
                'name' => $name,
                'reg_no' => $regNo,
                'canonical_phone' => $canonicalPhone,
                'institution' => $college !== '' ? mb_substr($college, 0, 150) : null,
                'hsc_batch' => $normalizedBatch,
                'center_id' => $centerId,
                'mark' => $markValue,
            ];
        }
        fclose($handle);

        $stats = [
            'csv_valid_unique_rows' => count($rows),
            'new_users_created' => 0,
            'existing_profiles_reused' => 0,
            'new_registrations_created' => 0,
            'existing_registrations_reused' => 0,
            'new_marks_inserted' => 0,
            'existing_marks_preserved' => 0,
            'skipped_blank_marks' => count($blankMarkRows),
            'duplicates_in_sheet' => count($duplicateInSheet),
            'non_standard_phones_imported' => count($nonStandardPhones),
            'unparseable_phones_skipped' => count($unparseablePhoneRows),
        ];

        $existingMarksConflicts = [];
        $defaultPasswordHash = Hash::make('NextMed2026!');
        $now = now();

        $process = function () use (
            $rows,
            $exam,
            $evaluator,
            $defaultPasswordHash,
            $now,
            $isDryRun,
            &$stats,
            &$existingMarksConflicts
        ) {
            foreach ($rows as $item) {
                $regNo = $item['reg_no'];
                $phone = $item['canonical_phone'];

                $profile = StudentProfile::with('user')
                    ->where('registration_number', $regNo)
                    ->orWhere('canonical_phone', $phone)
                    ->first();

                if (! $profile) {
                    $existingUser = User::where('username', $regNo)->orWhere('phone', $phone)->first();
                    if ($existingUser) {
                        $profile = StudentProfile::with('user')->where('user_id', $existingUser->id)->first();
                    }
                }

                if (! $profile) {
                    $stats['new_users_created']++;

                    if (! $isDryRun) {
                        $user = User::where('username', $regNo)->orWhere('phone', $phone)->first();
                        if (! $user) {
                            $displayName = $item['name'] !== '' ? mb_substr($item['name'], 0, 255) : "Candidate {$regNo}";
                            $user = User::create([
                                'name' => $displayName,
                                'username' => $regNo,
                                'phone' => $phone,
                                'password' => $defaultPasswordHash,
                                'role' => 'student',
                                'is_active' => true,
                                'must_change_password' => false,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                        }

                        $profile = StudentProfile::create([
                            'user_id' => $user->id,
                            'registration_number' => $regNo,
                            'canonical_phone' => $phone,
                            'temp_password' => (string) mt_rand(1000, 9999),
                            'institution' => $item['institution'],
                            'hsc_batch' => $item['hsc_batch'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                } else {
                    $stats['existing_profiles_reused']++;
                }

                $registration = $profile
                    ? ExamRegistration::where('exam_id', $exam->id)
                        ->where('student_id', $profile->id)
                        ->first()
                    : null;

                if (! $registration) {
                    $stats['new_registrations_created']++;

                    if (! $isDryRun) {
                        $registration = ExamRegistration::create([
                            'exam_id' => $exam->id,
                            'student_id' => $profile->id,
                            'center_id' => $item['center_id'],
                            'admit_card_token' => Str::random(40) . bin2hex(random_bytes(12)),
                            'status' => 'registered',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                } else {
                    $stats['existing_registrations_reused']++;
                }

                if ($item['mark'] === null) {
                    continue;
                }

                $existingMarks = $registration
                    ? Marks::where('exam_registration_id', $registration->id)->first()
                    : null;

                if ($existingMarks) {
                    $stats['existing_marks_preserved']++;
                    $existingMarksConflicts[] = "Row {$item['row']}: reg {$regNo} already has mark {$existingMarks->final_marks} (sheet had {$item['mark']}) - preserved existing";
                } else {
                    $stats['new_marks_inserted']++;

                    if (! $isDryRun) {
                        Marks::create([
                            'exam_registration_id' => $registration->id,
                            'evaluated_by' => $evaluator->id,
                            'evaluation_mode' => 'direct',
                            'positive_marks' => $item['mark'],
                            'negative_marks' => 0.00,
                            'unanswered_marks' => 0.00,
                            'final_marks' => $item['mark'],
                            'is_locked' => true,
                            'submitted_at' => $now,
                        ]);
                    }
                }
            }
        };

        if ($isDryRun) {
            $process();
        } else {
            DB::transaction($process);
        }

        $republished = null;
        if (! $isDryRun && $this->option('republish') && $exam->isResultPublished()) {
            $latestVersion = ResultSnapshot::where('exam_id', $exam->id)->max('version');
            $snapshotCount = $latestVersion
                ? ResultSnapshot::where('exam_id', $exam->id)->where('version', $latestVersion)->count()
                : 0;
            $marksCount = Marks::whereHas('registration', fn ($q) => $q->where('exam_id', $exam->id))->count();

            if ($stats['new_marks_inserted'] > 0 || $snapshotCount < $marksCount) {
                $republished = app(ResultProcessingService::class)->publishResults($exam->id, $evaluator);
            }
        }

        $this->line(json_encode([
            'mode' => $isDryRun ? 'dry-run' : 'live',
            'exam' => [
                'id' => $exam->id,
                'code' => $exam->code,
                'title' => $exam->title,
                'status' => $exam->status,
            ],
            'stats' => $stats,
            'republished' => $republished,
            'after_totals' => [
                'registrations' => ExamRegistration::where('exam_id', $exam->id)->count(),
                'marks' => Marks::whereHas('registration', fn ($q) => $q->where('exam_id', $exam->id))->count(),
            ],
            'duplicates_in_sheet' => $duplicateInSheet,
            'non_standard_phones' => $nonStandardPhones,
            'missing_names' => $missingNameRows,
            'blank_marks' => $blankMarkRows,
            'existing_marks_conflicts' => $existingMarksConflicts,
            'unparseable_phones' => $unparseablePhoneRows,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return 0;
    }

    protected function resolveCenterCode(string $branch): ?string
    {
        $b = mb_strtolower(trim($branch));
        if ($b === '') {
            return null;
        }

        if (str_contains($b, 'rangpur') || str_contains($b, 'রংপুর')) {
            return 'RNG-01';
        }
        if (str_contains($b, 'motijheel') || str_contains($b, 'মতিঝিল')) {
            return 'DHK-MTJ';
        }
        if (str_contains($b, 'farmgate') || str_contains($b, 'tejgaon') || str_contains($b, 'ফার্মগেট') || $b === 'fmc') {
            return 'DHK-FMG';
        }
        if (str_contains($b, 'khulna') || str_contains($b, 'খুলনা') || str_contains($b, 'b.k.') || str_contains($b, 'বি.কে')) {
            return 'KHL-01';
        }
        if (str_contains($b, 'mymensingh') || str_contains($b, 'mym') || str_contains($b, 'ময়মনসিংহ') || str_contains($b, 'ময়মনসিংহ') || str_contains($b, 'mohila degree')) {
            return 'MYM-01';
        }
        if (
            str_contains($b, 'chatt') ||
            str_contains($b, 'chitt') ||
            str_contains($b, 'ctg') ||
            str_contains($b, 'kazem') ||
            str_contains($b, 'kajem') ||
            str_contains($b, 'kasem') ||
            str_contains($b, 'chawk') ||
            str_contains($b, 'চট্টগ্রাম') ||
            str_contains($b, 'চট্রগ্রাম')
        ) {
            return 'CTG-01';
        }
        if (str_contains($b, 'rajshahi') || str_contains($b, 'raj.') || str_contains($b, 'রাজশাহী') || str_contains($b, 'loknath')) {
            return 'RAJ-01';
        }

        return null;
    }
}
