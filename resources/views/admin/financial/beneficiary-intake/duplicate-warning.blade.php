<div id="duplicateAlertCard" class="alert alert-warning mb-4 {{ session('duplicate_check_error') ? '' : 'd-none' }}"
    data-blocking="{{ session('duplicate_is_blocking', false) ? '1' : '0' }}">
    <h5>Duplicate Intake / Staff Verification</h5>
    <p id="duplicateWarningText">{{ session('duplicate_check_error') }}</p>
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead><tr><th>Control No.</th><th>Transaction Date</th><th>Matched Person / Previous Role</th>
                <th>Beneficiary</th><th>Assistance Type</th><th>Status</th><th>Reason / Eligibility</th></tr></thead>
            <tbody id="duplicateMatchesTableBody">
                @foreach(session('duplicate_matches', []) as $match)
                <tr>
                    <td>{{ $match['control_number'] }}</td><td>{{ $match['date_processed'] }}</td>
                    <td>{{ $match['matched_person_name'] }}<br>{{ $match['matched_role'] }}<br>
                        {{ ucfirst($match['confidence']) }} match; incoming {{ $match['incoming_role'] }}</td>
                    <td>{{ $match['beneficiary_name'] }}</td><td>{{ $match['assistance_type'] }}</td>
                    <td>{{ $match['transaction_status'] }}</td>
                    <td>{{ $match['reason'] }}<br>Eligible again: {{ $match['eligible_again_date'] }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div id="duplicateReviewFields" class="{{ session('duplicate_review_token') ? '' : 'd-none' }}">
        <input type="hidden" name="duplicate_review_token" id="duplicateReviewToken" value="{{ session('duplicate_review_token') }}">
        <label for="duplicateReviewReason" class="form-label">Staff verification decision and reason</label>
        <input type="text" class="form-control" id="duplicateReviewReason" name="duplicate_review_reason"
            minlength="10" maxlength="150" value="{{ old('duplicate_review_reason') }}"
            placeholder="Explain why these records do not create duplicate assistance or payroll entries.">
        <small>Review the matched records before proceeding. Your account and decision will be recorded. Confirmed violations cannot be overridden.</small>
    </div>
</div>
