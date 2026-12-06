<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\ExamRegistration;
use App\Models\Marks;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\ResultProcessingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicResultSearchTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;
    protected Exam $exam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Admin User',
            'username' => 'admin',
            'phone' => '01700000000',
            'password' => Hash::make('secret'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->exam = Exam::create([
            'title' => 'NEXT MEDICALIAN Result 2026',
            'code' => 'NME-26',
            'exam_date' => '2026-11-27',
            'start_time' => '11:00:00',
            'end_time' => '12:00:00',
            'total_marks' => 100,
            'total_questions' => 100,
            'marks_per_correct' => 1.0,
            'negative_marks_per_incorrect' => 0.25,
            'pass_marks' => 40,
            'status' => 'evaluation_in_progress',
        ]);
    }

    protected function createStudentWithMarks(string $name, string $phone, float $finalMarks): ExamRegistration
    {
        $regNo = substr($phone, 1);

        $user = User::create([
            'name' => $name,
            'username' => $regNo,
            'phone' => $phone,
            'password' => Hash::make('secret'),
            'role' => 'student',
            'is_active' => true,
        ]);

        $profile = StudentProfile::create([
            'user_id' => $user->id,
            'registration_number' => $regNo,
            'canonical_phone' => $phone,
        ]);

        $registration = ExamRegistration::create([
            'exam_id' => $this->exam->id,
            'student_id' => $profile->id,
            'admit_card_token' => Str::random(40),
            'status' => 'registered',
        ]);

        Marks::create([
            'exam_registration_id' => $registration->id,
            'evaluated_by' => $this->admin->id,
            'evaluation_mode' => 'direct',
            'final_marks' => $finalMarks,
            'is_locked' => true,
        ]);

        return $registration;
    }

    public function test_public_search_returns_published_result_by_reg_no_and_phone(): void
    {
        $this->createStudentWithMarks('Iqbal Hossen Nishat', '01810734001', 91.50);
        $this->createStudentWithMarks('Jannatul Ferdous', '01876121187', 40.00);
        $this->createStudentWithMarks('Below Pass Student', '01876121188', 39.75);

        app(ResultProcessingService::class)->publishResults($this->exam->id, $this->admin);

        // Search using exact 10-digit registration number (boundary 40.00 => Passed)
        $res = $this->getJson('/api/public/results/search?reg_no=1876121187');
        $res->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'reg_no' => '1876121187',
                    'student_name' => 'Jannatul Ferdous',
                    'merit_score' => '40.00',
                    'merit_position' => 2,
                    'is_passed' => true,
                    'status' => 'Passed',
                ],
            ]);

        // Search below 40 => Failed
        $resFail = $this->getJson('/api/public/results/search?reg_no=1876121188');
        $resFail->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'reg_no' => '1876121188',
                    'student_name' => 'Below Pass Student',
                    'merit_score' => '39.75',
                    'merit_position' => 3,
                    'is_passed' => false,
                    'status' => 'Failed',
                ],
            ]);

        // Search using 11-digit mobile number with leading 0
        $resPhone = $this->getJson('/api/public/results/search?reg_no=01810734001');
        $resPhone->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'reg_no' => '1810734001',
                    'student_name' => 'Iqbal Hossen Nishat',
                    'merit_score' => '91.50',
                    'merit_position' => 1,
                    'is_passed' => true,
                    'status' => 'Passed',
                ],
            ]);
    }

    public function test_public_search_hides_unpublished_results(): void
    {
        $this->createStudentWithMarks('Jannatul Ferdous', '01876121187', 78.25);

        $res = $this->getJson('/api/public/results/search?reg_no=1876121187');
        $res->assertStatus(404)
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_public_search_returns_404_for_unknown_reg_no(): void
    {
        $res = $this->getJson('/api/public/results/search?reg_no=9999999999');
        $res->assertStatus(404)
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_public_search_requires_reg_no(): void
    {
        $res = $this->getJson('/api/public/results/search');
        $res->assertStatus(422);
    }
}
