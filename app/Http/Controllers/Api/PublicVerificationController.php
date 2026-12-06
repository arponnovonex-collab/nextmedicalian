<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExamRegistration;
use App\Models\ResultSnapshot;
use App\Models\StudentProfile;
use App\Services\PhoneNormalizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicVerificationController extends Controller
{
    public function __construct(
        protected PhoneNormalizationService $phoneService
    ) {}
    /**
     * Public verification endpoint for Admit Card QR codes.
     * Strictly masks personal details to protect student privacy.
     */
    public function verifyAdmitCard(string $token): JsonResponse
    {
        $registration = ExamRegistration::where('admit_card_token', $token)
            ->with(['student.user', 'exam', 'center.zone', 'room'])
            ->first();

        if (! $registration) {
            return response()->json([
                'success' => false,
                'is_valid' => false,
                'message' => 'Invalid or unrecognized Admit Card QR Code.',
            ], 404);
        }

        // Mask name: "Anika Tabassum" -> "A**** T*******"
        $fullName = $registration->student->user->name;
        $nameParts = explode(' ', trim($fullName));
        $maskedParts = array_map(function ($part) {
            if (strlen($part) <= 1) {
                return $part;
            }
            return substr($part, 0, 1) . str_repeat('*', strlen($part) - 1);
        }, $nameParts);
        $maskedName = implode(' ', $maskedParts);

        return response()->json([
            'success' => true,
            'is_valid' => true,
            'data' => [
                'document_type' => 'Official Admit Card',
                'status' => 'Verified Authentic',
                'candidate_masked_name' => $maskedName,
                'registration_number' => $registration->student->registration_number,
                'examination_title' => $registration->exam->title,
                'examination_code' => $registration->exam->code,
                'examination_date' => $registration->exam->exam_date->format('d F, Y'),
                'examination_center' => $registration->center?->name ?? 'Assigned Center',
                'assigned_zone' => $registration->center?->zone?->name ?? 'N/A',
                'room_number' => $registration->room?->room_number ?? 'Assigned',
                'seat_number' => $registration->seat_number ?? 'Assigned',
            ],
        ]);
    }

    /**
     * Public verification endpoint for Result Sheet QR codes.
     */
    public function verifyResult(string $token): JsonResponse
    {
        $registration = ExamRegistration::where('admit_card_token', $token)
            ->with(['student.user', 'exam'])
            ->first();

        if (! $registration) {
            return response()->json([
                'success' => false,
                'is_valid' => false,
                'message' => 'Invalid or unrecognized Result Sheet QR Code.',
            ], 404);
        }

        $latestVersion = ResultSnapshot::where('exam_id', $registration->exam_id)->max('version');
        $result = ResultSnapshot::where('exam_registration_id', $registration->id)
            ->where('version', $latestVersion)
            ->first();

        if (! $result || ! $registration->exam->isResultPublished()) {
            return response()->json([
                'success' => false,
                'is_valid' => false,
                'message' => 'Result is not currently published for this candidate.',
            ], 404);
        }

        $fullName = $registration->student->user->name;
        $nameParts = explode(' ', trim($fullName));
        $maskedParts = array_map(function ($part) {
            if (strlen($part) <= 1) return $part;
            return substr($part, 0, 1) . str_repeat('*', strlen($part) - 1);
        }, $nameParts);
        $maskedName = implode(' ', $maskedParts);

        return response()->json([
            'success' => true,
            'is_valid' => true,
            'data' => [
                'document_type' => 'Official Result Sheet',
                'status' => 'Verified Authentic',
                'candidate_masked_name' => $maskedName,
                'registration_number' => $registration->student->registration_number,
                'examination_title' => $registration->exam->title,
                'obtained_marks' => $result->obtained_marks,
                'total_marks' => $registration->exam->total_marks,
                'percentage' => $result->percentage,
                'overall_merit' => $result->overall_merit,
                'is_passed' => $result->is_passed,
                'published_at' => $result->published_at->format('d F, Y'),
            ],
        ]);
    }

    /**
     * Public result lookup by Registration Number (or normalized mobile number).
     */
    public function searchResult(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reg_no' => 'required|string|max:50',
            'exam_id' => 'nullable|integer|exists:exams,id',
        ]);

        $rawRegNo = trim($validated['reg_no']);

        $student = StudentProfile::with('user')
            ->where('registration_number', $rawRegNo)
            ->orWhere('canonical_phone', $rawRegNo)
            ->first();

        if (! $student) {
            $parsed = $this->phoneService->parse($rawRegNo);
            if ($parsed) {
                $student = StudentProfile::with('user')
                    ->where('registration_number', $parsed['registration_number'])
                    ->orWhere('canonical_phone', $parsed['canonical_phone'])
                    ->first();
            }
        }

        if (! $student) {
            return response()->json([
                'success' => false,
                'message' => 'No result found for this Registration Number. Please check and try again.',
            ], 404);
        }

        $registrationsQuery = ExamRegistration::where('student_id', $student->id)
            ->with('exam');

        if (! empty($validated['exam_id'])) {
            $registrationsQuery->where('exam_id', (int) $validated['exam_id']);
        }

        $registrations = $registrationsQuery->get();

        $publishedRegistrations = $registrations
            ->filter(fn ($reg) => $reg->exam && $reg->exam->isResultPublished())
            ->sortByDesc(fn ($reg) => [
                $reg->exam->result_publish_at?->timestamp ?? 0,
                $reg->exam->exam_date?->timestamp ?? 0,
                $reg->exam->id,
            ])
            ->values();

        if ($publishedRegistrations->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Result has not been published yet. Please check back later.',
            ], 404);
        }

        $matchedSnapshot = null;
        $matchedExam = null;

        foreach ($publishedRegistrations as $registration) {
            $latestVersion = ResultSnapshot::where('exam_id', $registration->exam_id)->max('version');
            if (! $latestVersion) {
                continue;
            }

            $snapshot = ResultSnapshot::where('exam_registration_id', $registration->id)
                ->where('version', $latestVersion)
                ->first();

            if ($snapshot) {
                $matchedSnapshot = $snapshot;
                $matchedExam = $registration->exam;
                break;
            }
        }

        if (! $matchedSnapshot || ! $matchedExam) {
            return response()->json([
                'success' => false,
                'message' => 'No published result found for this Registration Number.',
            ], 404);
        }

        $obtainedMarks = (float) $matchedSnapshot->obtained_marks;
        $isPassed = $obtainedMarks >= 40.0;

        return response()->json([
            'success' => true,
            'data' => [
                'reg_no' => $student->registration_number,
                'student_name' => $student->user?->name ?? 'N/A',
                'merit_score' => number_format($obtainedMarks, 2, '.', ''),
                'merit_position' => $matchedSnapshot->overall_merit,
                'is_passed' => $isPassed,
                'status' => $isPassed ? 'Passed' : 'Failed',
                'exam_title' => $matchedExam->title,
                'exam_code' => $matchedExam->code,
                'published_at' => $matchedSnapshot->published_at?->format('d F, Y'),
            ],
        ]);
    }
}
