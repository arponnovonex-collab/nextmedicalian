<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\ExamRegistration;
use App\Models\Marks;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AdminResultExportTest extends TestCase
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

        $students = [
            ['Rank One', '01711111111', 'one@test.com', 'Dhaka College', 'HSC 26', 92.50],
            ['Rank Two', '01722222222', 'two@test.com', 'NDC', 'HSC 26', 84.25],
            ['Rank Three', '01733333333', 'three@test.com', 'VNC', 'HSC 25', 71.00],
            ['Failed Four', '01744444444', 'four@test.com', 'City College', 'HSC 25', 25.00],
        ];

        foreach ($students as [$name, $phone, $email, $college, $batch, $score]) {
            $regNo = substr($phone, 1);
            $u = User::create([
                'name' => $name,
                'username' => $regNo,
                'phone' => $phone,
                'email' => $email,
                'password' => Hash::make('secret'),
                'role' => 'student',
                'is_active' => true,
            ]);
            $sp = StudentProfile::create([
                'user_id' => $u->id,
                'registration_number' => $regNo,
                'canonical_phone' => $phone,
                'institution' => $college,
                'hsc_batch' => $batch,
                'guardian_phone' => '01800000000',
                'address' => 'Dhaka',
            ]);
            $reg = ExamRegistration::create([
                'exam_id' => $this->exam->id,
                'student_id' => $sp->id,
                'admit_card_token' => Str::random(40),
                'status' => 'registered',
            ]);
            Marks::create([
                'exam_registration_id' => $reg->id,
                'evaluated_by' => $this->admin->id,
                'evaluation_mode' => 'direct',
                'final_marks' => $score,
                'is_locked' => true,
            ]);
        }
    }

    public function test_export_preview_returns_top_n_with_full_student_details(): void
    {
        Sanctum::actingAs($this->admin);

        $res = $this->getJson("/api/admin/results/export-preview?exam_id={$this->exam->id}&limit=2");

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.summary.total_evaluated', 4)
            ->assertJsonPath('data.summary.export_count', 2)
            ->assertJsonPath('data.preview_rows.0.student_name', 'Rank One')
            ->assertJsonPath('data.preview_rows.0.phone', '01711111111')
            ->assertJsonPath('data.preview_rows.0.institution', 'Dhaka College')
            ->assertJsonPath('data.preview_rows.1.student_name', 'Rank Two');
    }

    public function test_export_csv_respects_top_limit_and_includes_full_details(): void
    {
        Sanctum::actingAs($this->admin);

        $res = $this->get("/api/admin/results/export?exam_id={$this->exam->id}&limit=2&format=csv");
        $res->assertStatus(200);

        $content = ltrim($res->streamedContent(), "\xEF\xBB\xBF");
        $lines = array_values(array_filter(explode("\n", trim($content))));

        // Header + 2 top candidates
        $this->assertCount(3, $lines);
        $this->assertStringContainsString('Mobile Number', $lines[0]);
        $this->assertStringContainsString('Guardian Phone', $lines[0]);
        $this->assertStringContainsString('Rank One', $lines[1]);
        $this->assertStringContainsString('01711111111', $lines[1]);
        $this->assertStringContainsString('Rank Two', $lines[2]);
        $this->assertStringNotContainsString('Rank Three', $content);
    }

    public function test_export_xlsx_respects_top_limit_and_preserves_phone_leading_zero(): void
    {
        Sanctum::actingAs($this->admin);

        $res = $this->get("/api/admin/results/export?exam_id={$this->exam->id}&limit=3&format=xlsx");
        $res->assertStatus(200);

        $tmpPath = storage_path('framework/test_export_top3.xlsx');
        file_put_contents($tmpPath, $res->streamedContent());

        try {
            $spreadsheet = IOFactory::load($tmpPath);
            $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, true);

            // Header + 3 rows
            $this->assertCount(4, $rows);
            $this->assertEquals('Rank One', $rows[2]['E']);
            $this->assertSame('01711111111', (string) $rows[2]['F']);
            $this->assertEquals('Dhaka College', $rows[2]['H']);
            $this->assertEquals('Rank Three', $rows[4]['E']);
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_export_status_filter_works(): void
    {
        Sanctum::actingAs($this->admin);

        $res = $this->getJson("/api/admin/results/export-preview?exam_id={$this->exam->id}&status=failed");
        $res->assertStatus(200)
            ->assertJsonPath('data.summary.export_count', 1)
            ->assertJsonPath('data.preview_rows.0.student_name', 'Failed Four');
    }
}
