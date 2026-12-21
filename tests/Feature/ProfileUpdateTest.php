<?php

namespace Tests\Feature\Applicant;

use App\Domain\ProfileUpdate\Actions\ApproveProfileUpdateAction;
use App\Models\Applicant;
use App\Models\ApplicantProfileUpdate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_family_and_guarantor_data_persists_on_update_approval(): void
    {
        /** @var User $staff */
        $staff = User::factory()->create();

        // Direct create if ApplicantFactory does not exist yet
        $applicant = Applicant::create([
            'applicant_code' => 'APP-TEST-001',
            'first_name'     => 'Juan',
            'last_name'      => 'Dela Cruz',
            'email'          => 'juan.test@example.com',
            'status'         => 'applied',
        ]);

        $payload = [
            // Nested format test
            'family' => [
                'father' => [
                    'name'       => 'Juan Dela Cruz Sr.',
                    'occupation' => 'Carpenter',
                    'contact'    => '09123456789',
                ],
                'living_arrangement' => 'Living with Parents',
                'living_situation'   => 'Owned House',
                'birth_order'        => 2,
                'siblings_count'     => 4,
            ],
            // Flat format test
            'spouse_name'       => 'Maria Dela Cruz',
            'spouse_occupation' => 'Teacher',
            'spouse_salary'     => 25000.50,

            // Guarantors test
            'guarantors' => [
                [
                    'full_name'         => 'Pedro Penduko',
                    'relationship'      => 'Uncle',
                    'date_of_birth'     => '1980-01-15',
                    'residence_cert_no' => 'CTC-2024-001',
                ],
            ],
        ];

        $update = ApplicantProfileUpdate::create([
            'applicant_id'     => $applicant->id,
            'proposed_payload' => $payload,
            'status'           => 'pending',
        ]);

        app(ApproveProfileUpdateAction::class)->execute($update, $staff->id);

        // 1. Assert Family Data
        $this->assertDatabaseHas('applicant_family', [
            'applicant_id'       => $applicant->id,
            'father_name'        => 'Juan Dela Cruz Sr.',
            'father_occupation'  => 'Carpenter',
            'spouse_name'        => 'Maria Dela Cruz',
            'spouse_salary'      => 25000.50,
            'living_arrangement' => 'Living with Parents',
            'living_situation'   => 'Owned House',
            'birth_order'        => 2,
            'siblings_count'     => 4,
        ]);

        // 2. Assert Guarantor Data
        $this->assertDatabaseHas('applicant_guarantors', [
            'applicant_id'      => $applicant->id,
            'full_name'         => 'Pedro Penduko',
            'relationship'      => 'Uncle',
            'residence_cert_no' => 'CTC-2024-001',
        ]);

        // 3. Assert Show API Response Mapping
        $response = $this->actingAs($staff)->getJson("/api/v1/applicants/{$applicant->id}");
        $response->assertOk()
            ->assertJsonPath('data.family.living_arrangement', 'Living with Parents')
            ->assertJsonPath('data.family.living_situation', 'Owned House')
            ->assertJsonPath('data.guarantors.0.full_name', 'Pedro Penduko');
    }
}
