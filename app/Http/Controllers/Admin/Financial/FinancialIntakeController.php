<?php

namespace App\Http\Controllers\Admin\Financial;

use App\Http\Controllers\Controller;
use App\Http\Requests\SocialCase\StoreBeneficiaryIntakeRequest;
use App\Http\Requests\SocialCase\UpdateBeneficiaryIntakeRequest;
use App\Models\Client;
use App\Models\SocialCase\BeneficiaryIntake;
use App\Models\User;
use App\Services\Financial\FinancialControlNumberService;
use App\Services\Financial\FinancialDuplicateChecker;
use App\Services\MswdoActivityLogger;
use App\Services\SocialCase\EligibilityChecker;
use Carbon\Carbon;
use Illuminate\Http\Request;

class FinancialIntakeController extends Controller
{
    /**
     * Display a listing of beneficiary intakes with search and filtering for Financial Module.
     */
    public function index(Request $request)
    {
        $query = BeneficiaryIntake::query()->where('is_archived', false);

        // Search by name (beneficiary or representative) or control number
        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('control_number', 'like', "%{$search}%")
                    ->orWhere('beneficiary_first_name', 'like', "%{$search}%")
                    ->orWhere('beneficiary_last_name', 'like', "%{$search}%")
                    ->orWhere('beneficiary_middle_name', 'like', "%{$search}%")
                    ->orWhere('rep_first_name', 'like', "%{$search}%")
                    ->orWhere('rep_last_name', 'like', "%{$search}%");
            });
        }

        // Filter by Barangay
        if ($request->filled('barangay') && $request->barangay !== 'All') {
            $query->where('beneficiary_barangay', $request->barangay);
        }

        // Filter by Beneficiary Category
        if ($request->filled('category') && $request->category !== 'All') {
            $cat = $request->category;
            $query->where(function ($q) use ($cat) {
                $q->where('beneficiary_category', $cat)
                    ->orWhereJsonContains('beneficiary_categories', $cat);
            });
        }

        // Filter by Specific Intake Date (e.g. 'YYYY-MM-DD')
        if ($request->filled('date')) {
            $dateInput = trim($request->date);
            $query->where(function ($q) use ($dateInput) {
                $q->whereDate('date_processed', $dateInput)
                    ->orWhere(function ($sq) use ($dateInput) {
                        $sq->whereNull('date_processed')
                            ->whereDate('created_at', $dateInput);
                    });
            });
        }

        // Filter by Month & Year (e.g. 'YYYY-MM') for backward compatibility
        if ($request->filled('month')) {
            $monthInput = trim($request->month);
            $parts = explode('-', $monthInput);
            if (count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
                $year = (int) $parts[0];
                $monthNum = (int) $parts[1];
                $query->where(function ($q) use ($year, $monthNum) {
                    $q->where(function ($sq) use ($year, $monthNum) {
                        $sq->whereNotNull('date_processed')
                            ->whereYear('date_processed', $year)
                            ->whereMonth('date_processed', $monthNum);
                    })->orWhere(function ($sq) use ($year, $monthNum) {
                        $sq->whereNull('date_processed')
                            ->whereYear('created_at', $year)
                            ->whereMonth('created_at', $monthNum);
                    });
                });
            }
        }

        $intakes = $query->latest()->paginate(15)->withQueryString();

        $barangays = [
            'Barangay I (Poblacion)', 'Barangay II (Poblacion)', 'Barangay III (Poblacion)',
            'Barangay IV (Poblacion)', 'Barangay V (Poblacion)', 'Acacia', 'Anabu',
            'Balite I', 'Balite II', 'Biga I', 'Biga II', 'Biluso', 'Bucal', 'Buho',
            'Cabangaan', 'Carmen', 'Hukay', 'Iba', 'Kalubkob', 'Kaong', 'Lalaan I',
            'Lalaan II', 'Litlit', 'Lucsuhin', 'Lumil', 'Maguyam', 'Malabag', 'Malaking Tatyao',
            'Mataas na Burol', 'Munting Ilog', 'Narra I', 'Narra II', 'Narra III',
            'Paligawan', 'Pasong Langka', 'Pooc I', 'Pooc II', 'Pulong Bunga', 'Pulong Saging',
            'Puting Kahoy', 'Sabutan', 'San Miguel I', 'San Miguel II', 'San Vicente I',
            'San Vicente II', 'Santol', 'Tartaria', 'Tibig', 'Toledo', 'Tubuan I', 'Tubuan II',
            'Tubuan III', 'Ulat', 'Yakal',
        ];

        $categories = [
            'Solo Parents',
            'Indigenous People',
            'PWD',
            '4PS DSWD Beneficiary',
            'LGBTQIA+',
            'Psychosocial/Mental/Learning Disability',
            'Stateless Person/Asylum Seekers/Refugees',
            'Senior Citizen',
            'Indigent Resident',
            'Other',
        ];

        return view('admin.financial.beneficiary-intake.index', compact('intakes', 'barangays', 'categories'));
    }

    /**
     * Show the form for creating a new intake sheet in Financial Module.
     */
    public function create(EligibilityChecker $checker, ?Client $client = null)
    {
        if ($client && ! $checker->check($client)['eligible']) {
            return redirect()->route('admin.social-case-eligibility.show', $client)
                ->with('error', 'This client is not eligible to proceed to beneficiary intake.');
        }

        $controlNumber = FinancialControlNumberService::previewNext();
        $encoder = session('admin_user_name') ?? 'Admin User';

        $barangays = [
            'Barangay I (Poblacion)', 'Barangay II (Poblacion)', 'Barangay III (Poblacion)',
            'Barangay IV (Poblacion)', 'Barangay V (Poblacion)', 'Acacia', 'Anabu',
            'Balite I', 'Balite II', 'Biga I', 'Biga II', 'Biluso', 'Bucal', 'Buho',
            'Cabangaan', 'Carmen', 'Hukay', 'Iba', 'Kalubkob', 'Kaong', 'Lalaan I',
            'Lalaan II', 'Litlit', 'Lucsuhin', 'Lumil', 'Maguyam', 'Malabag', 'Malaking Tatyao',
            'Mataas na Burol', 'Munting Ilog', 'Narra I', 'Narra II', 'Narra III',
            'Paligawan', 'Pasong Langka', 'Pooc I', 'Pooc II', 'Pulong Bunga', 'Pulong Saging',
            'Puting Kahoy', 'Sabutan', 'San Miguel I', 'San Miguel II', 'San Vicente I',
            'San Vicente II', 'Santol', 'Tartaria', 'Tibig', 'Toledo', 'Tubuan I', 'Tubuan II',
            'Tubuan III', 'Ulat', 'Yakal',
        ];

        $categories = [
            'Solo Parents',
            'Indigenous People',
            'PWD',
            '4PS DSWD Beneficiary',
            'LGBTQIA+',
            'Psychosocial/Mental/Learning Disability',
            'Stateless Person/Asylum Seekers/Refugees',
            'Others',
        ];

        $relationships = [
            'Parent (Father / Mother)',
            'Spouse (Husband / Wife)',
            'Child (Son / Daughter)',
            'Sibling (Brother / Sister)',
            'Grandparent',
            'Grandchild',
            'Guardian',
            'Relative',
            'Neighbor / Friend',
            'Other',
        ];

        $medicalConditions = [
            'Cancer',
            'Cardiovascular',
            'Kidney Diseases',
            'Neurological Disorders',
            'Respiratory Diseases',
            'Infectious Disease',
            'Diabetes',
            'Surgical',
            'Trauma and Injury',
            'Other Medical Conditions',
        ];

        return view('admin.financial.beneficiary-intake.create', compact(
            'controlNumber',
            'encoder',
            'client',
            'barangays',
            'categories',
            'relationships',
            'medicalConditions'
        ));
    }

    /**
     * Store a newly created intake sheet in database for Financial Module.
     */
    public function store(StoreBeneficiaryIntakeRequest $request, EligibilityChecker $checker, FinancialDuplicateChecker $duplicateChecker)
    {
        return $duplicateChecker->synchronizedStepOne(fn () => $this->storeChecked($request, $checker, $duplicateChecker));
    }

    private function storeChecked(StoreBeneficiaryIntakeRequest $request, EligibilityChecker $checker, FinancialDuplicateChecker $duplicateChecker)
    {
        $data = $request->validated();

        if (empty($data['assistance_purpose']) || $data['assistance_purpose'] === 'Select Medical Condition / Assistance Purpose') {
            return redirect()->back()
                ->withInput()
                ->withErrors(['assistance_purpose' => 'Please select a valid medical condition or assistance purpose.']);
        }

        // Strictly enforce today's date for Date Processed on creation
        $data['date_processed'] = Carbon::today()->toDateString();

        // Strict 6-Month Validity Policy Check
        $duplicateCheck = $duplicateChecker->checkStepOne($data);
        if ($response = $this->duplicateDecision($request, $duplicateCheck)) {
            return $response;
        }

        if (! empty($data['beneficiary_birthday'])) {
            $data['beneficiary_age'] = Carbon::parse($data['beneficiary_birthday'])->age;
        }

        if (! $request->boolean('has_representative')) {
            $data['has_representative'] = false;
            $data['rep_last_name'] = null;
            $data['rep_first_name'] = null;
            $data['rep_middle_name'] = null;
            $data['rep_extension_name'] = null;
            $data['rep_street_address'] = null;
            $data['rep_barangay'] = null;
            $data['rep_city'] = null;
            $data['rep_province'] = null;
            $data['rep_region'] = null;
            $data['rep_contact_number'] = null;
            $data['rep_birthday'] = null;
            $data['rep_age'] = null;
            $data['rep_sex'] = null;
            $data['rep_civil_status'] = null;
            $data['rep_occupation'] = null;
            $data['rep_monthly_salary'] = null;
            $data['rep_relationship'] = null;
        } elseif (! empty($data['rep_birthday'])) {
            $data['rep_age'] = Carbon::parse($data['rep_birthday'])->age;
        }

        if (isset($data['family_composition']) && is_array($data['family_composition'])) {
            $data['family_composition'] = array_values(array_filter($data['family_composition'], function ($row) {
                return ! empty($row['name']);
            }));
        }

        $userId = session('admin_user_id') ?? auth()->id();
        $data['encoder'] = ($userId && User::where('id', $userId)->exists()) ? $userId : null;

        $data['beneficiary_city'] = $data['beneficiary_city'] ?? 'Silang';
        $data['beneficiary_province'] = $data['beneficiary_province'] ?? 'Cavite';
        $data['beneficiary_region'] = $data['beneficiary_region'] ?? 'Region IV-A';
        $data['service_provided'] = $data['service_provided'] ?? ($data['recommended_assistance_type'] ?? 'Financial Assistance Intake');
        $data['purpose'] = $data['purpose'] ?? ($data['assistance_purpose'] ?? 'General Assistance Request');
        $data['submitted_to'] = $data['submitted_to'] ?? 'MSWDO Silang Main Office';

        $client = ! empty($data['client_id'])
            ? Client::find($data['client_id'])
            : null;

        if ($client && ! $checker->check($client)['eligible']) {
            return redirect()->route('admin.social-case-eligibility.show', $client)
                ->with('error', 'This client is not eligible to proceed to intake.');
        }

        if (empty($data['control_number']) || BeneficiaryIntake::where('control_number', $data['control_number'])->exists()) {
            $data['control_number'] = FinancialControlNumberService::generate();
        }

        $data['is_archived'] = false;
        $intake = BeneficiaryIntake::create($data);
        if ($reason = $request->attributes->get('financial_duplicate_verified')) {
            $this->auditDuplicate('duplicate_verified', $duplicateCheck, $intake, $reason);
        }

        return redirect()->route('admin.beneficiary-intake.show', $intake)
            ->with('success', 'General Intake Sheet has been successfully saved.');
    }

    /**
     * Display the specified intake sheet.
     */
    public function show(BeneficiaryIntake $intake)
    {
        return view('admin.financial.beneficiary-intake.show', compact('intake'));
    }

    /**
     * Show the form for editing the specified intake sheet in Financial Module.
     */
    public function edit(BeneficiaryIntake $intake)
    {
        $barangays = [
            'Barangay I (Poblacion)', 'Barangay II (Poblacion)', 'Barangay III (Poblacion)',
            'Barangay IV (Poblacion)', 'Barangay V (Poblacion)', 'Acacia', 'Anabu',
            'Balite I', 'Balite II', 'Biga I', 'Biga II', 'Biluso', 'Bucal', 'Buho',
            'Cabangaan', 'Carmen', 'Hukay', 'Iba', 'Kalubkob', 'Kaong', 'Lalaan I',
            'Lalaan II', 'Litlit', 'Lucsuhin', 'Lumil', 'Maguyam', 'Malabag', 'Malaking Tatyao',
            'Mataas na Burol', 'Munting Ilog', 'Narra I', 'Narra II', 'Narra III',
            'Paligawan', 'Pasong Langka', 'Pooc I', 'Pooc II', 'Pulong Bunga', 'Pulong Saging',
            'Puting Kahoy', 'Sabutan', 'San Miguel I', 'San Miguel II', 'San Vicente I',
            'San Vicente II', 'Santol', 'Tartaria', 'Tibig', 'Toledo', 'Tubuan I', 'Tubuan II',
            'Tubuan III', 'Ulat', 'Yakal',
        ];

        $categories = [
            'Solo Parents',
            'Indigenous People',
            'PWD',
            '4PS DSWD Beneficiary',
            'LGBTQIA+',
            'Psychosocial/Mental/Learning Disability',
            'Stateless Person/Asylum Seekers/Refugees',
            'Others',
        ];

        $relationships = [
            'Parent (Father / Mother)',
            'Spouse (Husband / Wife)',
            'Child (Son / Daughter)',
            'Sibling (Brother / Sister)',
            'Grandparent',
            'Grandchild',
            'Guardian',
            'Relative',
            'Neighbor / Friend',
            'Other',
        ];

        $medicalConditions = [
            'Cancer',
            'Cardiovascular',
            'Kidney Diseases',
            'Neurological Disorders',
            'Respiratory Diseases',
            'Infectious Disease',
            'Diabetes',
            'Surgical',
            'Trauma and Injury',
            'Hospital Bill / Medical Needs',
            'Burial Assistance',
            'Educational Assistance',
            'Other Medical Conditions',
        ];

        return view('admin.financial.beneficiary-intake.edit', compact(
            'intake',
            'barangays',
            'categories',
            'relationships',
            'medicalConditions'
        ));
    }

    /**
     * Update the specified intake sheet in database for Financial Module.
     */
    public function update(UpdateBeneficiaryIntakeRequest $request, BeneficiaryIntake $intake, FinancialDuplicateChecker $duplicateChecker)
    {
        return $duplicateChecker->synchronizedStepOne(function () use ($request, $intake, $duplicateChecker) {
            $intake = BeneficiaryIntake::whereKey($intake->id)->lockForUpdate()->firstOrFail();

            return $this->updateChecked($request, $intake, $duplicateChecker);
        });
    }

    private function updateChecked(UpdateBeneficiaryIntakeRequest $request, BeneficiaryIntake $intake, FinancialDuplicateChecker $duplicateChecker)
    {
        $data = $request->validated();

        // Prevent modification of Date Processed during edit
        unset($data['date_processed']);

        // Strict 6-Month Validity Policy Check (exclude current record)
        $duplicateCheck = $duplicateChecker->checkStepOne($data, $intake->id);
        if ($response = $this->duplicateDecision($request, $duplicateCheck, $intake)) {
            return $response;
        }

        if (! empty($data['beneficiary_birthday'])) {
            $data['beneficiary_age'] = Carbon::parse($data['beneficiary_birthday'])->age;
        }

        if (! $request->boolean('has_representative')) {
            $data['has_representative'] = false;
            $data['rep_last_name'] = null;
            $data['rep_first_name'] = null;
            $data['rep_middle_name'] = null;
            $data['rep_extension_name'] = null;
            $data['rep_street_address'] = null;
            $data['rep_barangay'] = null;
            $data['rep_city'] = null;
            $data['rep_province'] = null;
            $data['rep_region'] = null;
            $data['rep_contact_number'] = null;
            $data['rep_birthday'] = null;
            $data['rep_age'] = null;
            $data['rep_sex'] = null;
            $data['rep_civil_status'] = null;
            $data['rep_occupation'] = null;
            $data['rep_monthly_salary'] = null;
            $data['rep_relationship'] = null;
        } elseif (! empty($data['rep_birthday'])) {
            $data['rep_age'] = Carbon::parse($data['rep_birthday'])->age;
        }

        if (isset($data['family_composition']) && is_array($data['family_composition'])) {
            $data['family_composition'] = array_values(array_filter($data['family_composition'], function ($row) {
                return ! empty($row['name']);
            }));
        }

        $userId = session('admin_user_id') ?? auth()->id();
        if ($userId && User::where('id', $userId)->exists()) {
            $data['encoder'] = $userId;
        }

        $intake->update($data);
        if ($reason = $request->attributes->get('financial_duplicate_verified')) {
            $this->auditDuplicate('duplicate_verified', $duplicateCheck, $intake, $reason);
        }

        return redirect()->route('admin.beneficiary-intake.show', $intake)
            ->with('success', 'General Intake Sheet has been updated successfully.');
    }

    /**
     * Remove the specified intake sheet from database.
     */
    public function destroy(BeneficiaryIntake $intake)
    {
        $intake->delete();

        return redirect()->route('admin.beneficiary-intake.index')
            ->with('success', 'Intake Sheet record has been deleted successfully.');
    }

    /**
     * Generate formatted Transmittal Report for Intake Assessment records.
     */
    public function transmittalReport(Request $request)
    {
        $request->validate([
            'transmittal_date' => ['nullable', 'date'],
            'date' => ['nullable', 'date'],
            'transmittal_session' => ['nullable', 'in:AM,PM,am,pm'],
            'staff_name' => ['nullable', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:150'],
            'barangay' => ['nullable', 'string', 'max:100'],
        ]);

        $query = BeneficiaryIntake::query();

        // Determine target date (defaults to current day / today)
        $rawDate = $request->input('transmittal_date') ?? $request->input('date');
        $targetDate = ! empty($rawDate)
            ? Carbon::parse($rawDate)
            : Carbon::today();

        // 1. Check if specific intake IDs were selected via checkboxes
        if ($request->filled('ids')) {
            $rawIds = $request->input('ids');
            $ids = is_array($rawIds) ? $rawIds : array_filter(explode(',', $rawIds));
            if (! empty($ids)) {
                $query->whereIn('id', $ids);
            }
        } else {
            // 2. Filter by target date (defaults to current day)
            $query->where(function ($q) use ($targetDate) {
                $q->whereDate('date_processed', $targetDate)
                    ->orWhereDate('created_at', $targetDate);
            });

            // 3. Filter by Barangay if specified
            if ($request->filled('barangay') && $request->barangay !== 'All') {
                $query->where('beneficiary_barangay', $request->barangay);
            }

            // 4. Search query if specified
            if ($request->filled('search')) {
                $search = trim($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('control_number', 'like', "%{$search}%")
                        ->orWhere('beneficiary_first_name', 'like', "%{$search}%")
                        ->orWhere('beneficiary_last_name', 'like', "%{$search}%")
                        ->orWhere('beneficiary_middle_name', 'like', "%{$search}%");
                });
            }
        }

        $intakes = $query->latest()->get();

        // Formatted parameters matching the sample image header
        $transmittalDate = $targetDate->format('m-d-Y');
        $transmittalSession = strtoupper($request->input('transmittal_session', 'AM'));
        $defaultStaff = session('admin_user_name') ?? 'FRANCES';
        $staffName = $request->input('staff_name', $defaultStaff);

        return view('admin.financial.beneficiary-intake.transmittal', compact(
            'intakes',
            'transmittalDate',
            'transmittalSession',
            'staffName'
        ));
    }

    /**
     * AJAX endpoint to check for strict 6-month validity duplicates during intake entry.
     */
    public function checkDuplicate(Request $request, FinancialDuplicateChecker $duplicateChecker)
    {
        $excludeId = $request->input('exclude_id') ? (int) $request->input('exclude_id') : null;
        $request->validate([
            'exclude_id' => ['nullable', 'integer', 'exists:beneficiary_intakes,id'],
            'beneficiary_first_name' => ['nullable', 'string', 'max:100'],
            'beneficiary_last_name' => ['nullable', 'string', 'max:100'],
            'beneficiary_middle_name' => ['nullable', 'string', 'max:100'],
            'beneficiary_extension_name' => ['nullable', 'string', 'max:20'],
            'beneficiary_birthday' => ['nullable', 'string', 'max:30'],
            'rep_first_name' => ['nullable', 'string', 'max:100'],
            'rep_last_name' => ['nullable', 'string', 'max:100'],
            'rep_middle_name' => ['nullable', 'string', 'max:100'],
            'rep_extension_name' => ['nullable', 'string', 'max:20'],
            'rep_birthday' => ['nullable', 'string', 'max:30'],
            'has_representative' => ['nullable', 'boolean'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'is_client_beneficiary' => ['nullable', 'boolean'],
        ]);
        $result = $duplicateChecker->checkStepOne($request->only([
            'beneficiary_first_name', 'beneficiary_last_name', 'beneficiary_middle_name',
            'beneficiary_extension_name', 'beneficiary_birthday', 'has_representative',
            'rep_first_name', 'rep_last_name', 'rep_middle_name', 'rep_extension_name', 'rep_birthday',
            'client_id', 'is_client_beneficiary',
        ]), $excludeId);

        if ($result['matches']) {
            $this->auditDuplicate('duplicate_detected', $result);
        }

        return response()->json($result);
    }

    private function duplicateDecision(Request $request, array $result, ?BeneficiaryIntake $intake = null)
    {
        if (! $result['matches']) {
            return null;
        }
        $this->auditDuplicate('duplicate_detected', $result, $intake);
        $logger = app(MswdoActivityLogger::class);
        $token = $request->input('duplicate_review_token');
        $reason = $request->input('duplicate_review_reason');
        $verified = ! $result['is_duplicate'] && $result['requires_verification']
            && is_string($token) && hash_equals($result['review_token'], $token)
            && is_string($reason) && mb_strlen(trim($reason)) >= 10 && mb_strlen($reason) <= 150
            && $logger->actor() !== null;
        if ($verified) {
            $request->attributes->set('financial_duplicate_verified', trim($reason));

            return null;
        }
        $this->auditDuplicate('submission_rejected', $result, $intake);

        return redirect()->back()->withInput()
            ->with('duplicate_check_error', $result['warning_message'])
            ->with('duplicate_matches', $result['matches'])
            ->with('duplicate_is_blocking', $result['is_duplicate'])
            ->with('duplicate_review_token', $result['review_token']);
    }

    private function auditDuplicate(string $event, array $result, ?BeneficiaryIntake $intake = null, ?string $reason = null): void
    {
        $ids = collect($result['matches'])->pluck('intake_id')->filter()->unique()->implode(',');
        $description = $event;
        if ($reason !== null) {
            $description .= '; staff decision: '.$reason;
        }
        $description .= '; matched intake IDs: '.($ids ?: 'same form');
        app(MswdoActivityLogger::class)->record(
            $event, 'Financial Assistance', mb_substr($description, 0, 255), $intake
        );
    }
}
