<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Financial\FinancialPayrollRecord;
use App\Models\SocialCase\BeneficiaryIntake;
use App\Models\User;
use App\Services\Financial\FinancialDuplicateChecker;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinancialStepOneDuplicateTest extends TestCase
{
    use DatabaseTransactions;

    private function profile(array $overrides = []): array
    {
        return array_replace([
            'control_number' => 'TEST-'.uniqid(), 'client_type' => 'New',
            'date_processed' => today()->toDateString(),
            'beneficiary_first_name' => 'Clarissa', 'beneficiary_last_name' => 'Testperson',
            'beneficiary_birthday' => '1990-01-01', 'beneficiary_age' => 36,
            'beneficiary_street_address' => 'Sample Street', 'beneficiary_barangay' => 'Acacia',
            'beneficiary_city' => 'Silang', 'beneficiary_province' => 'Cavite', 'beneficiary_region' => 'Region IV-A',
            'beneficiary_contact_number' => '09123456789', 'beneficiary_sex' => 'Female',
            'beneficiary_civil_status' => 'Single', 'has_representative' => false,
            'service_provided' => 'Medical Assistance', 'purpose' => 'Hospitalization',
            'assistance_purpose' => 'Hospital Bill / Medical Needs', 'submitted_to' => 'MSWDO Silang Main Office',
        ], $overrides);
    }

    private function representative(): array
    {
        return [
            'has_representative' => true, 'rep_first_name' => 'Clarissa', 'rep_last_name' => 'Testperson',
            'rep_birthday' => '1990-01-01', 'rep_age' => 36, 'rep_sex' => 'Female',
            'rep_street_address' => 'Sample Street', 'rep_barangay' => 'Acacia',
            'rep_contact_number' => '09123456789', 'rep_civil_status' => 'Single', 'rep_relationship' => 'Sibling',
        ];
    }

    private function check(array $data, ?int $exclude = null): array
    {
        return app(FinancialDuplicateChecker::class)->checkStepOne($data, $exclude);
    }

    public function test_beneficiary_becoming_representative_requires_review_without_six_month_block(): void
    {
        $old = BeneficiaryIntake::create($this->profile());
        $result = $this->check($this->profile(array_merge($this->representative(), ['beneficiary_first_name' => 'Another'])));
        $this->assertFalse($result['is_duplicate']);
        $this->assertTrue($result['requires_verification']);
        $this->assertSame($old->id, $result['matches'][0]['intake_id']);
        $this->assertSame('Beneficiary / Payroll Signatory', $result['matches'][0]['matched_role']);
        $this->assertSame('Representative', $result['matches'][0]['incoming_role']);
    }

    public function test_representative_becoming_beneficiary_requires_review(): void
    {
        BeneficiaryIntake::create($this->profile(array_merge($this->representative(), ['beneficiary_first_name' => 'Another'])));
        $result = $this->check($this->profile());
        $this->assertFalse($result['is_duplicate']);
        $this->assertTrue($result['requires_verification']);
        $this->assertSame('Representative / Payroll Signatory', $result['matches'][0]['matched_role']);
    }

    public function test_repeated_representative_requires_review_for_different_beneficiaries(): void
    {
        BeneficiaryIntake::create($this->profile(array_merge($this->representative(), ['beneficiary_first_name' => 'Another'])));
        $result = $this->check($this->profile(array_merge($this->representative(), ['beneficiary_first_name' => 'Different'])));
        $this->assertFalse($result['is_duplicate']);
        $this->assertTrue($result['requires_verification']);
    }

    public function test_repeat_beneficiary_and_personal_signatory_is_blocked_even_with_representative(): void
    {
        BeneficiaryIntake::create($this->profile());
        $result = $this->check($this->profile());
        $this->assertTrue($result['is_duplicate']);
        $this->assertSame('confirmed', $result['matches'][0]['confidence']);
        $result = $this->check($this->profile(array_merge($this->representative(), ['rep_first_name' => 'Different'])));
        $this->assertTrue($result['is_duplicate']);
    }

    public function test_normalized_case_spacing_accents_and_suffix_punctuation_are_confirmed(): void
    {
        BeneficiaryIntake::create($this->profile(['beneficiary_extension_name' => 'Jr.']));
        $result = $this->check($this->profile([
            'beneficiary_first_name' => '  CLARÍSSA ', 'beneficiary_last_name' => 'Test person',
            'beneficiary_extension_name' => 'JR', 'beneficiary_birthday' => '01/01/1990',
        ]));
        $this->assertTrue($result['is_duplicate']);
    }

    public function test_spelling_middle_initial_suffix_and_missing_birthday_require_verification(): void
    {
        BeneficiaryIntake::create($this->profile(['beneficiary_middle_name' => 'Maria', 'beneficiary_extension_name' => 'Jr.']));
        foreach ([
            ['beneficiary_first_name' => 'Clarisa'], ['beneficiary_middle_name' => 'M.'],
            ['beneficiary_extension_name' => null], ['beneficiary_birthday' => null],
        ] as $variation) {
            $result = $this->check($this->profile(array_replace([
                'beneficiary_middle_name' => 'Maria', 'beneficiary_extension_name' => 'Jr.',
            ], $variation)));
            $this->assertFalse($result['is_duplicate']);
            $this->assertTrue($result['requires_verification']);
        }
    }

    public function test_different_birthdays_and_incomplete_names_do_not_match(): void
    {
        BeneficiaryIntake::create($this->profile());
        foreach ([['beneficiary_birthday' => '1985-01-01'], ['beneficiary_first_name' => 'C']] as $variation) {
            $this->assertEmpty($this->check($this->profile($variation))['matches']);
        }
    }

    public function test_old_records_are_allowed_and_current_record_is_excluded(): void
    {
        $intake = BeneficiaryIntake::create($this->profile(['date_processed' => today()->subMonths(7)]));
        $this->assertEmpty($this->check($this->profile())['matches']);
        $this->assertEmpty($this->check($this->profile(), $intake->id)['matches']);
    }

    public function test_edit_checks_saved_date_instead_of_today_and_checks_later_conflicts(): void
    {
        $old = BeneficiaryIntake::create($this->profile(['date_processed' => today()->subMonths(9)]));
        BeneficiaryIntake::create($this->profile(['date_processed' => today()->subMonths(8)]));
        $this->assertTrue($this->check($this->profile(), $old->id)['is_duplicate']);
    }

    public function test_all_existing_workflow_statuses_including_archived_records_are_checked(): void
    {
        $intake = BeneficiaryIntake::create($this->profile());
        foreach ([
            [], ['recommended_amount' => 1000], ['recommended_amount' => 1000, 'is_payroll_generated' => true],
            ['recommended_amount' => 1000, 'is_payroll_generated' => true, 'claim_status' => 'Claimed', 'is_archived' => true],
        ] as $status) {
            $intake->update($status);
            $result = $this->check($this->profile());
            $this->assertTrue($result['is_duplicate']);
            $this->assertSame($intake->step2_status, $result['matches'][0]['transaction_status']);
        }
    }

    public function test_same_batch_signatory_conflict_is_blocked_but_other_batches_require_review(): void
    {
        $batch = FinancialPayrollRecord::create(['payroll_number' => 'TEST-'.uniqid(), 'payroll_date' => today(), 'batch_number' => 1]);
        BeneficiaryIntake::create($this->profile(array_merge($this->representative(), [
            'beneficiary_first_name' => 'Another', 'payroll_record_id' => $batch->id,
        ])));
        $current = BeneficiaryIntake::create($this->profile(['payroll_record_id' => $batch->id]));
        $result = $this->check($this->profile(), $current->id);
        $this->assertTrue($result['is_duplicate']);
        $this->assertStringContainsString('payroll batch', $result['warning_message']);
        $current->update(['payroll_record_id' => null]);
        $this->assertFalse($this->check($this->profile(), $current->id)['is_duplicate']);
    }

    private function staffSession(): array
    {
        $user = User::factory()->create(['role' => 'financialstep1', 'status' => 'active']);

        return ['admin_user_id' => $user->id, 'admin_user_name' => $user->name, 'admin_user_role' => 'financialstep1', 'auth_source' => 'mswdo'];
    }

    public function test_backend_requires_review_and_records_authorized_decision(): void
    {
        BeneficiaryIntake::create($this->profile(array_merge($this->representative(), ['beneficiary_first_name' => 'Another'])));
        $this->withSession($this->staffSession());
        $data = $this->profile();
        $this->post(route('admin.beneficiary-intake.store'), $data)->assertSessionHas('duplicate_review_token');
        $this->assertDatabaseCount('beneficiary_intakes', 1);
        $review = $this->check($data);
        $this->post(route('admin.beneficiary-intake.store'), $data + [
            'duplicate_review_token' => $review['review_token'],
            'duplicate_review_reason' => 'Verified separate assistance recipients and no conflicting payroll.',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertDatabaseCount('beneficiary_intakes', 2);
        $this->assertDatabaseHas('mswdo_activity_logs', ['activity_type' => 'duplicate_verified', 'module' => 'Financial Assistance']);
        $this->assertDatabaseHas('mswdo_activity_logs', ['activity_type' => 'submission_rejected']);
    }

    public function test_stale_or_forged_review_cannot_bypass_backend_and_confirmed_blocks_cannot_be_overridden(): void
    {
        $old = BeneficiaryIntake::create($this->profile(array_merge($this->representative(), ['beneficiary_first_name' => 'Another'])));
        $data = $this->profile();
        $token = $this->check($data)['review_token'];
        $old->update(['recommended_amount' => 1234]);
        $this->withSession($this->staffSession());
        foreach ([$token, 'forged'] as $invalid) {
            $this->post(route('admin.beneficiary-intake.store'), $data + [
                'duplicate_review_token' => $invalid, 'duplicate_review_reason' => 'Verified against original records.',
            ])->assertSessionHas('duplicate_check_error');
        }
        BeneficiaryIntake::create($data);
        $this->post(route('admin.beneficiary-intake.store'), $data + [
            'duplicate_review_token' => $token, 'duplicate_review_reason' => 'Attempted duplicate bypass.',
        ])->assertSessionHas('duplicate_is_blocking', true);
        $this->assertDatabaseCount('beneficiary_intakes', 2);
    }

    public function test_repeated_submission_creates_only_one_intake(): void
    {
        $this->withSession($this->staffSession());
        $data = $this->profile();
        $this->post(route('admin.beneficiary-intake.store'), $data)->assertSessionHas('success');
        $this->post(route('admin.beneficiary-intake.store'), $data)->assertSessionHas('duplicate_is_blocking', true);
        $this->assertDatabaseCount('beneficiary_intakes', 1);
    }

    public function test_lock_is_released_after_an_exception(): void
    {
        $checker = app(FinancialDuplicateChecker::class);
        try {
            $checker->synchronizedStepOne(fn () => throw new \RuntimeException('Test rollback'));
            $this->fail('Expected exception');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Test rollback', $exception->getMessage());
        }
        $this->assertSame('next submission', $checker->synchronizedStepOne(fn () => 'next submission'));
    }

    public function test_lock_excludes_a_separate_database_connection_even_without_matching_rows(): void
    {
        $db = DB::connection();
        config(['database.connections.financial_lock_test' => config('database.connections.'.config('database.default'))]);
        $other = DB::connection('financial_lock_test');
        $key = 'financial-step1:'.substr(hash('sha256', $db->getDatabaseName()), 0, 32);
        try {
            app(FinancialDuplicateChecker::class)->synchronizedStepOne(function () use ($other, $key) {
                $this->assertSame(0, (int) $other->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$key])->acquired);
            });
            $this->assertSame(1, (int) $other->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$key])->acquired);
        } finally {
            $other->selectOne('SELECT RELEASE_LOCK(?) AS released', [$key]);
            DB::purge('financial_lock_test');
        }
    }

    public function test_six_month_boundary_preserves_existing_inclusive_cutoff(): void
    {
        $intake = BeneficiaryIntake::create($this->profile(['date_processed' => today()->subMonths(6)]));
        $this->assertTrue($this->check($this->profile())['is_duplicate']);
        $intake->update(['date_processed' => today()->subMonths(6)->subDay()]);
        $this->assertEmpty($this->check($this->profile())['matches']);
    }

    public function test_same_form_identity_is_blocked_but_uncertain_identity_requires_review(): void
    {
        $data = $this->profile($this->representative());
        $this->assertTrue($this->check($data)['is_duplicate']);
        $data['rep_middle_name'] = 'M.';
        $this->assertTrue($this->check($data)['requires_verification']);
    }

    public function test_shared_client_identifier_is_prioritized_without_treating_distinct_client_ids_as_distinct_people(): void
    {
        $client = Client::create(['first_name' => 'Clarissa', 'last_name' => 'Testperson']);
        BeneficiaryIntake::create($this->profile(['client_id' => $client->id, 'is_client_beneficiary' => true]));
        $this->assertTrue($this->check($this->profile([
            'client_id' => $client->id, 'is_client_beneficiary' => true,
            'beneficiary_first_name' => 'Changedname',
        ]))['is_duplicate']);
        $differentClient = Client::create(['first_name' => 'Clarissa', 'last_name' => 'Testperson']);
        $this->assertTrue($this->check($this->profile([
            'client_id' => $differentClient->id, 'is_client_beneficiary' => true,
        ]))['is_duplicate']);
    }

    public function test_backend_edit_excludes_self_and_rejects_a_conflicting_identity(): void
    {
        $current = BeneficiaryIntake::create($this->profile(['beneficiary_first_name' => 'Different']));
        $this->withSession($this->staffSession());
        $data = $this->profile(['control_number' => $current->control_number, 'beneficiary_first_name' => 'Different']);
        $this->put(route('admin.beneficiary-intake.update', $current), $data)->assertSessionHas('success');
        BeneficiaryIntake::create($this->profile());
        $data['beneficiary_first_name'] = 'Clarissa';
        $this->put(route('admin.beneficiary-intake.update', $current), $data)->assertSessionHas('duplicate_is_blocking', true);
        $this->assertSame('DIFFERENT', $current->fresh()->beneficiary_first_name);
    }

    public function test_ajax_and_backend_agree_and_warning_renders_on_both_forms(): void
    {
        $current = BeneficiaryIntake::create($this->profile());
        $this->withSession($this->staffSession());
        $this->postJson(route('admin.beneficiary-intake.check-duplicate'), $this->profile())
            ->assertOk()->assertJsonPath('is_duplicate', true)
            ->assertJsonPath('matches.0.matched_person_name', 'CLARISSA TESTPERSON')
            ->assertJsonPath('matches.0.transaction_status', 'Pending Amount');
        $this->get(route('admin.beneficiary-intake.create'))->assertOk()->assertSee('duplicateReviewReason');
        $this->get(route('admin.beneficiary-intake.edit', $current))->assertOk()->assertSee('duplicateReviewReason');
    }
}
