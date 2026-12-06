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

class ImportUnregisteredMarksCommandTest extends TestCase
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
            'title' => 'NEXT MEDICALIAN EXAM 2026',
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

    public function test_imports_unregistered_students_and_marks_without_altering_existing_records(): void
    {
        // Pre-existing registered student WITH existing mark (must NEVER be overwritten)
        $existingUser = User::create([
            'name' => 'Existing Original Name',
            'username' => '1346265120',
            'phone' => '01346265120',
            'password' => Hash::make('keepme'),
            'role' => 'student',
            'is_active' => true,
        ]);
        $existingProfile = StudentProfile::create([
            'user_id' => $existingUser->id,
            'registration_number' => '1346265120',
            'canonical_phone' => '01346265120',
            'institution' => 'Original College',
        ]);
        $existingReg = ExamRegistration::create([
            'exam_id' => $this->exam->id,
            'student_id' => $existingProfile->id,
            'admit_card_token' => Str::random(40),
            'status' => 'registered',
        ]);
        Marks::create([
            'exam_registration_id' => $existingReg->id,
            'evaluated_by' => $this->admin->id,
            'evaluation_mode' => 'auto',
            'final_marks' => 88.00,
            'is_locked' => true,
        ]);

        $csvPath = storage_path('framework/testing_unreg_marks.csv');
        file_put_contents($csvPath, implode("\n", [
            'SL,Name,Phone,HSC Batch,College,Branch,Student Type,Mark',
            '1,Different Name,1346265120,2026,New College,Rangpur,1st,57.5',
            '2,Afrinnahar Prity,1791809570,2026,,Farmgate,1st,46.5',
            '3,Abdullah Al Fuad,32193201014,2026,College X,Khulna,1st,26.25',
            '4,Blank Mark Student,1897701693,2026,College Y,Rajshahi,1st,',
            '5,Afrinnahar Prity Duplicate,1791809570,2026,,Farmgate,1st,99',
        ]));

        try {
            // Dry-run makes zero changes
            $this->artisan('students:import-unregistered-marks', [
                '--csv' => $csvPath,
                '--dry-run' => true,
            ])->assertExitCode(0);

            $this->assertEquals(1, ExamRegistration::where('exam_id', $this->exam->id)->count());
            $this->assertEquals(1, Marks::count());

            // Live run
            $this->artisan('students:import-unregistered-marks', [
                '--csv' => $csvPath,
            ])->assertExitCode(0);

            // Existing student and mark strictly preserved
            $this->assertEquals('Existing Original Name', $existingUser->fresh()->name);
            $this->assertEquals('88.00', Marks::where('exam_registration_id', $existingReg->id)->first()->final_marks);

            // 3 new registrations added (total 4), 2 new marks added (total 3 — blank mark not inserted)
            $this->assertEquals(4, ExamRegistration::where('exam_id', $this->exam->id)->count());
            $this->assertEquals(3, Marks::count());

            // Re-run is strictly idempotent
            $this->artisan('students:import-unregistered-marks', [
                '--csv' => $csvPath,
            ])->assertExitCode(0);

            $this->assertEquals(4, ExamRegistration::where('exam_id', $this->exam->id)->count());
            $this->assertEquals(3, Marks::count());

            // Publish results and confirm newly imported students (including non-standard phone) are searchable
            app(ResultProcessingService::class)->publishResults($this->exam->id, $this->admin);

            $this->getJson('/api/public/results/search?reg_no=1791809570')
                ->assertStatus(200)
                ->assertJson([
                    'success' => true,
                    'data' => [
                        'reg_no' => '1791809570',
                        'student_name' => 'Afrinnahar Prity',
                        'merit_score' => '46.50',
                        'merit_position' => 2,
                    ],
                ]);

            $this->getJson('/api/public/results/search?reg_no=32193201014')
                ->assertStatus(200)
                ->assertJson([
                    'success' => true,
                    'data' => [
                        'reg_no' => '32193201014',
                        'student_name' => 'Abdullah Al Fuad',
                        'merit_score' => '26.25',
                        'merit_position' => 3,
                    ],
                ]);
        } finally {
            @unlink($csvPath);
        }
    }

    public function test_full_nme_not_reg_csv_imports_cleanly_without_errors(): void
    {
        $this->artisan('students:import-unregistered-marks')->assertExitCode(0);

        $this->assertGreaterThan(600, ExamRegistration::where('exam_id', $this->exam->id)->count());
        $this->assertGreaterThan(600, Marks::count());
    }
}
