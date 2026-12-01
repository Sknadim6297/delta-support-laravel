@extends('admin.layouts.app')

@section('title', 'View / Update Member')
@section('page-title', 'View / Update Member')

@section('content')
    <x-members.shell lead="Look up a member by ID, then update the saved profile. Sponsor identity and wallet balances stay on their existing rules.">

    @if ($errors->any())
        <x-ui.alert type="error">{{ $errors->first() }}</x-ui.alert>
    @endif
        <div id="memberSummary" class="ds-mm-stats" hidden>
            <article class="ds-mm-stat">
                <span>Account status</span>
                <strong id="summaryStatus"></strong>
            </article>
            <article class="ds-mm-stat">
                <span>Registration date</span>
                <strong id="summaryRegistered"></strong>
            </article>
            <article class="ds-mm-stat">
                <span>Package status</span>
                <strong id="summaryPackage"></strong>
            </article>
            <article class="ds-mm-stat">
                <span>Direct referrals</span>
                <strong id="summaryReferrals"></strong>
            </article>
        </div>

        <section id="memberFundSummary" class="ds-report-block" @if(! $fundSummary) hidden @endif>
            <header class="ds-dash-head">
                <h2>Wallet and fund summary</h2>
                <p>Read-only USDT balances. Reserved funds are excluded from available balances.</p>
            </header>
            <div class="ds-mm-stats">
                <article class="ds-mm-stat"><span>Total stored</span><strong id="fundTotalStored">{{ $fundSummary ? \App\Support\MoneyDisplay::usdt($fundSummary['total']['stored']) : '' }}</strong></article>
                <article class="ds-mm-stat"><span>Reserved</span><strong id="fundTotalReserved">{{ $fundSummary ? \App\Support\MoneyDisplay::usdt($fundSummary['total']['reserved']) : '' }}</strong></article>
                <article class="ds-mm-stat"><span>Available</span><strong id="fundTotalAvailable">{{ $fundSummary ? \App\Support\MoneyDisplay::usdt($fundSummary['total']['available']) : '' }}</strong></article>
                <article class="ds-mm-stat"><span>Total withdrawn</span><strong id="fundTotalPaid">{{ $fundSummary ? \App\Support\MoneyDisplay::usdt($fundSummary['total']['paid']) : '' }}</strong></article>
            </div>
            <div class="ds-table-wrap">
                <table>
                    <thead><tr><th>Wallet</th><th>Current balance</th><th>Reserved</th><th>Available</th><th>Total credited</th><th>Total debited</th><th>Withdrawn</th></tr></thead>
                    <tbody id="fundWalletRows">
                    @if ($fundSummary)
                        @php
                            $fundWallets = $fundSummary['wallets'];
                            $combined = [];
                            foreach (['stored', 'reserved', 'available', 'credited', 'debits', 'paid'] as $field) {
                                $combined[$field] = bcadd((string) ($fundWallets['working'][$field] ?? '0'), (string) ($fundWallets['roi'][$field] ?? '0'), 4);
                            }
                            $fundRows = ['Wallet' => $combined, 'Activation Wallet' => $fundWallets['activation']];
                        @endphp
                        @foreach ($fundRows as $label => $row)
                            <tr>
                                <td>{{ $label }}</td>
                                <td>{{ \App\Support\MoneyDisplay::usdt($row['stored']) }}</td>
                                <td>{{ \App\Support\MoneyDisplay::usdt($row['reserved']) }}</td>
                                <td>{{ \App\Support\MoneyDisplay::usdt($row['available']) }}</td>
                                <td>{{ \App\Support\MoneyDisplay::usdt($row['credited']) }}</td>
                                <td>{{ \App\Support\MoneyDisplay::usdt($row['debits']) }}</td>
                                <td>{{ \App\Support\MoneyDisplay::usdt($row['paid']) }}</td>
                            </tr>
                        @endforeach
                    @endif
                    </tbody>
                </table>
            </div>
            <div class="ds-dash-head">
                <h3>Recent wallet transactions</h3>
            </div>
            <div class="ds-table-wrap">
                <table>
                    <thead><tr><th>Reference</th><th>Wallet</th><th>Direction</th><th>Amount</th><th>Opening</th><th>Closing</th><th>Recorded</th></tr></thead>
                    <tbody id="fundWalletTransactions">
                    @forelse ($walletTransactions as $entry)
                        <tr>
                            <td>{{ $entry->reference }}</td>
                            <td>{{ ucfirst($entry->wallet) }}</td>
                            <td>{{ ucfirst($entry->direction) }}</td>
                            <td>{{ \App\Support\MoneyDisplay::usdt($entry->amount) }}</td>
                            <td>{{ $entry->opening_balance === null ? 'Not recorded' : \App\Support\MoneyDisplay::usdt($entry->opening_balance) }}</td>
                            <td>{{ $entry->closing_balance === null ? 'Not recorded' : \App\Support\MoneyDisplay::usdt($entry->closing_balance) }}</td>
                            <td>{{ $entry->created_at?->timezone('Asia/Kolkata')->format('d M Y, H:i') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7">No wallet ledger transactions recorded for this member.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        @if ($member)
            @include('admin.members.partials.payment-controls', [
                'member' => $member,
                'paymentControl' => $paymentControl,
                'paymentEvents' => $paymentEvents,
                'paymentIntegrationAuthorized' => $paymentIntegrationAuthorized,
                'suggestedPaymentEffectiveFrom' => $suggestedPaymentEffectiveFrom,
            ])
        @endif

        <x-members.panel title="Find a member" subtitle="Enter the member ID and load the saved profile.">
            <div class="ds-mm-filters ds-member-lookup">
                <div>
                    <label for="memberId">Member ID</label>
                    <input type="text"
                        id="memberId"
                        name="member_id"
                        form="memberUpdateForm"
                        value="{{ old('member_id', $member?->member_id ?? request('member_id')) }}"
                        placeholder="Enter Member ID"
                        autocomplete="off">
                </div>
                <button type="button" id="fetchMemberDetails" class="ds-btn">Look up</button>
            </div>
        </x-members.panel>

        <form method="POST" action="{{ route('admin.members.update-member') }}" id="memberUpdateForm" class="ds-profile-form ds-mm-form">
            @csrf
            <x-members.panel title="Sponsor information" subtitle="The sponsor ID stays on the registration record.">
                <div class="ds-mm-fields">
                    <div>
                        <label for="sponsorId">Sponsor ID <span>*</span></label>
                        <input type="text" id="sponsorId" name="sponsor_id" readonly value="{{ old('sponsor_id', $member?->sponsor_id) }}" placeholder="Enter Sponsor ID">
                    </div>
                    <div>
                        <label for="sponsorName">Sponsor Name <span>*</span></label>
                        <input type="text" id="sponsorName" name="sponsor_name" value="{{ old('sponsor_name', $member?->sponsor_name) }}" placeholder="Enter Sponsor Name">
                    </div>
                </div>
            </x-members.panel>

            <x-members.panel title="Basic information" subtitle="Name and contact details used on the account.">
                <div class="ds-mm-fields">
                    <div>
                        <label for="memberName">Member Name <span>*</span></label>
                        <input type="text" id="memberName" name="member_name" value="{{ old('member_name', $member?->member_name) }}" placeholder="Enter Member Name">
                    </div>
                    <div>
                        <label for="email">Email ID <span>*</span></label>
                        <input type="email" id="email" name="email" value="{{ old('email', $member?->email) }}" placeholder="Enter Email ID" autocomplete="off">
                    </div>
                    <div>
                        <label for="mobileNo">Mobile No <span>*</span></label>
                        <input type="text" id="mobileNo" name="mobile_no" value="{{ old('mobile_no', $member?->mobile_no) }}" placeholder="Enter Mobile No" required maxlength="10">
                    </div>
                </div>
            </x-members.panel>

            <x-members.panel title="Wallet" subtitle="The BEP20 address stored with this member.">
                <div class="ds-mm-fields">
                    <div>
                        <label for="walletAddress">BEP20 Wallet Address</label>
                        <input type="text" id="walletAddress" name="wallet_address" value="{{ old('wallet_address', $member?->wallet_address) }}" placeholder="Enter BEP20 Wallet Address">
                    </div>
                </div>
            </x-members.panel>

            <x-members.panel title="Security" subtitle="Leave the password blank to keep the current password.">
                <div class="ds-mm-fields">
                    <div>
                        <label for="password">Password</label>
                        <input type="password" id="password" name="password" placeholder="Enter Password" autocomplete="new-password">
                    </div>
                </div>
                <div class="ds-mm-actions">
                    <button type="submit" class="ds-btn">Update</button>
                </div>
            </x-members.panel>
        </form>
    </x-members.shell>
@endsection

@section('scripts')
    <script>
        const memberIdInput = document.getElementById('memberId');
        const memberUpdateForm = document.getElementById('memberUpdateForm');
        const fetchMemberDetailsButton = document.getElementById('fetchMemberDetails');
        const sponsorIdInput = document.getElementById('sponsorId');
        const sponsorNameInput = document.getElementById('sponsorName');
        const memberNameInput = document.getElementById('memberName');
        const walletAddressInput = document.getElementById('walletAddress');
        const mobileNoInput = document.getElementById('mobileNo');
        const emailInput = document.getElementById('email');
        const passwordInput = document.getElementById('password');
        const fields = {
            sponsor_id: sponsorIdInput,
            sponsor_name: sponsorNameInput,
            name: memberNameInput,
            wallet: walletAddressInput,
            mobile: mobileNoInput,
            email: emailInput,
            password: passwordInput
        };
        const touchedFields = new Set();
        let sponsorValidationTimer = null;
        let fetchedMemberId = null;
        let sponsorIdValid = false;
        let validatedSponsorId = '';

        function setError(fieldName, message = '') {
            let error = document.querySelector('[data-error-for="' + fieldName + '"]');

            if (!error) {
                error = document.createElement('div');
                error.className = 'validation-message';
                error.dataset.errorFor = fieldName;
                const field = {
                    member_name: memberNameInput,
                    sponsor_id: sponsorIdInput,
                    sponsor_name: sponsorNameInput,
                    mobile_no: mobileNoInput,
                    email: emailInput,
                    password: passwordInput
                }[fieldName];
                field?.parentElement.appendChild(error);
            }

            error.textContent = message;
            error.hidden = !message;
        }

        function markTouched(fieldName) {
            touchedFields.add(fieldName);
        }

        function shouldShowRequired(fieldName, force = false) {
            return force || touchedFields.has(fieldName);
        }

        function validateMemberName(force = false) {
            const value = (memberNameInput?.value || '').trim();

            if (!value) {
                setError('member_name', shouldShowRequired('member_name', force) ? 'Member name is required.' : '');
                return false;
            }

            if (value.length < 3) {
                setError('member_name', 'Member name must contain at least 3 characters.');
                return false;
            }

            if (value.length > 100) {
                setError('member_name', 'Member name must be 100 characters or fewer.');
                return false;
            }

            if (!/^[\p{L}\p{M}][\p{L}\p{M} .'\u2019-]*$/u.test(value)) {
                setError('member_name', 'Enter a valid member name.');
                return false;
            }

            setError('member_name');
            return true;
        }

        function validateEmail(force = false) {
            const value = (emailInput?.value || '').trim();

            if (!value) {
                setError('email', shouldShowRequired('email', force) ? 'Email ID is required.' : '');
                return false;
            }

            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) {
                setError('email', 'Please enter a valid email address.');
                return false;
            }

            setError('email');
            return true;
        }

        function validateMobileNo(force = false) {
            const value = (mobileNoInput?.value || '').trim();

            if (!value) {
                setError('mobile_no', shouldShowRequired('mobile_no', force) ? 'Mobile No is required.' : '');
                return false;
            }

            if (!/^[0-9]+$/.test(value)) {
                setError('mobile_no', 'Please enter a valid mobile number.');
                return false;
            }

            if (value.length !== 10) {
                setError('mobile_no', 'Mobile No must be exactly 10 digits.');
                return false;
            }

            setError('mobile_no');
            return true;
        }

        function validatePassword() {
            const value = (passwordInput?.value || '').trim();

            if (value && value.length < 6) {
                setError('password', 'Password must be at least 6 characters.');
                return false;
            }

            setError('password');
            return true;
        }

        function validateSponsorId(force = false) {
            const sponsorId = (sponsorIdInput?.value || '').trim();

            if (!sponsorId) {
                setError('sponsor_id', shouldShowRequired('sponsor_id', force) ? 'Sponsor ID is required.' : '');
                if (sponsorNameInput) {
                    sponsorNameInput.value = '';
                }
                sponsorIdValid = false;
                validatedSponsorId = '';
                return false;
            }

            if (sponsorId.toUpperCase() === 'ST666666') {
                sponsorNameInput.value = 'Admin';
                setError('sponsor_id');
                sponsorIdValid = true;
                validatedSponsorId = sponsorId.toUpperCase();
                return true;
            }

            if (sponsorIdValid && validatedSponsorId === sponsorId.toUpperCase()) {
                setError('sponsor_id');
                return true;
            }

            const requestId = Date.now();
            sponsorValidationTimer = requestId;
            sponsorIdValid = false;
            validatedSponsorId = '';
            setError('sponsor_id');

            fetch('{{ route('admin.members.check-sponsor-id') }}?sponsor_id=' + encodeURIComponent(sponsorId), {
                headers: { 'Accept': 'application/json' }
            })
                .then(response => response.json())
                .then(data => {
                    if (sponsorValidationTimer !== requestId) {
                        return;
                    }

                    if (data.exists) {
                        sponsorNameInput.value = data.sponsor_name || '';
                        setError('sponsor_id');
                        sponsorIdValid = true;
                        validatedSponsorId = sponsorId.toUpperCase();
                    } else {
                        sponsorNameInput.value = '';
                        setError('sponsor_id', data.message || 'Invalid Sponsor ID.');
                        sponsorIdValid = false;
                        validatedSponsorId = '';
                    }
                })
                .catch(() => {
                    if (sponsorValidationTimer === requestId) {
                        setError('sponsor_id', 'Invalid Sponsor ID.');
                        sponsorIdValid = false;
                        validatedSponsorId = '';
                    }
                });

            return false;
        }

        function clearMemberFields() {
            Object.values(fields).forEach(function (field) {
                if (field) {
                    field.value = '';
                }
            });
            setError('sponsor_id');
            setError('sponsor_name');
            setError('member_name');
            setError('mobile_no');
            setError('email');
            setError('password');
            const summary = document.getElementById('memberSummary');
            if (summary) {
                summary.hidden = true;
            }
        }

        function showMemberError(message) {
            let error = document.getElementById('memberIdError');

            if (!error) {
                error = document.createElement('div');
                error.id = 'memberIdError';
                error.className = 'validation-message';
                memberIdInput.parentElement.appendChild(error);
            }

            error.textContent = message || '';
        }

        memberIdInput.addEventListener('input', function () {
            fetchedMemberId = null;
            clearMemberFields();
            showMemberError('');
        });

        mobileNoInput.addEventListener('input', function () {
            this.value = this.value.replace(/\D/g, '').slice(0, 10);
            markTouched('mobile_no');
            validateMobileNo();
        });

        mobileNoInput.addEventListener('blur', function () {
            markTouched('mobile_no');
            validateMobileNo(true);
        });

        memberNameInput.addEventListener('input', function () {
            this.value = this.value.trimStart();
            markTouched('member_name');
            validateMemberName();
        });

        memberNameInput.addEventListener('blur', function () {
            this.value = this.value.trim();
            markTouched('member_name');
            validateMemberName(true);
        });

        emailInput.addEventListener('input', function () {
            markTouched('email');
            validateEmail();
        });

        emailInput.addEventListener('blur', function () {
            markTouched('email');
            validateEmail(true);
        });

        passwordInput.addEventListener('input', validatePassword);
        passwordInput.addEventListener('blur', validatePassword);

        sponsorIdInput.addEventListener('input', function () {
            this.value = this.value.trim();
            markTouched('sponsor_id');
            clearTimeout(sponsorValidationTimer);
            if (!this.value) {
                validateSponsorId();
                return;
            }
            sponsorValidationTimer = setTimeout(function () {
                validateSponsorId();
            }, 400);
        });

        sponsorIdInput.addEventListener('blur', function () {
            markTouched('sponsor_id');
            validateSponsorId(true);
        });

        fetchMemberDetailsButton.addEventListener('click', function (event) {
            event.preventDefault();
            const memberId = memberIdInput.value.trim();

            fetchedMemberId = null;
            clearMemberFields();
            showMemberError('');

            if (!memberId) {
                showMemberError('Member ID is required.');
                return;
            }

            fetch('{{ route('admin.members.fetch-details') }}?member_id=' + encodeURIComponent(memberId), {
                method: 'GET',
                headers: { 'Accept': 'application/json' }
            })
                .then(function (response) {
                    return response.json().then(function (data) {
                        if (!response.ok) {
                            throw new Error(data.message || 'Member not found.');
                        }

                        return data;
                    });
                })
                .then(function (member) {
                    memberIdInput.value = member.member_id;
                    fields.sponsor_id.value = member.sponsor_id || '';
                    fields.sponsor_name.value = member.sponsor_name || '';
                    fields.name.value = member.name || '';
                    fields.wallet.value = member.wallet || '';
                    fields.mobile.value = member.mobile || '';
                    fields.email.value = member.email || '';
                    fields.password.value = '';
                    fetchedMemberId = member.member_id;
                    sponsorIdValid = true;
                    const summary = document.getElementById('memberSummary');
                    if (summary) {
                        summary.hidden = false;
                        document.getElementById('summaryStatus').textContent = member.account_status || '';
                        document.getElementById('summaryRegistered').textContent = member.registered_at || '';
                        document.getElementById('summaryPackage').textContent = member.package_status || '';
                        document.getElementById('summaryReferrals').textContent = String(member.direct_referrals ?? 0);
                    }
                    const fund = member.fund_summary;
                    const fundSection = document.getElementById('memberFundSummary');
                    if (fund && fundSection) {
                        fundSection.hidden = false;
                        document.getElementById('fundTotalStored').textContent = 'USDT ' + fund.total.stored;
                        document.getElementById('fundTotalReserved').textContent = 'USDT ' + fund.total.reserved;
                        document.getElementById('fundTotalAvailable').textContent = 'USDT ' + fund.total.available;
                        document.getElementById('fundTotalPaid').textContent = 'USDT ' + fund.total.paid;
                        function addMoney(left, right) {
                            return (Math.round((Number(left) + Number(right)) * 10000) / 10000).toFixed(4);
                        }
                        const working = fund.wallets.working;
                        const roi = fund.wallets.roi;
                        const wallet = {
                            stored: addMoney(working.stored, roi.stored),
                            reserved: addMoney(working.reserved, roi.reserved),
                            available: addMoney(working.available, roi.available),
                            credited: addMoney(working.credited, roi.credited),
                            debits: addMoney(working.debits, roi.debits),
                            paid: addMoney(working.paid, roi.paid)
                        };
                        const rows = [wallet, fund.wallets.activation].map(function (row, index) {
                            const label = index === 0 ? 'Wallet' : 'Activation Wallet';
                            return '<tr><td>' + label + '</td><td>USDT ' + row.stored + '</td><td>USDT ' + row.reserved + '</td><td>USDT ' + row.available + '</td><td>USDT ' + row.credited + '</td><td>USDT ' + row.debits + '</td><td>USDT ' + row.paid + '</td></tr>';
                        }).join('');
                        document.getElementById('fundWalletRows').innerHTML = rows;
                        const transactions = member.wallet_transactions || [];
                        document.getElementById('fundWalletTransactions').innerHTML = transactions.length
                            ? transactions.map(function (entry) {
                                const opening = entry.opening_balance === null ? 'Not recorded' : 'USDT ' + entry.opening_balance;
                                const closing = entry.closing_balance === null ? 'Not recorded' : 'USDT ' + entry.closing_balance;
                                return '<tr><td>' + entry.reference + '</td><td>' + entry.wallet + '</td><td>' + entry.direction + '</td><td>USDT ' + entry.amount + '</td><td>' + opening + '</td><td>' + closing + '</td><td>' + (entry.created_at || '') + '</td></tr>';
                            }).join('')
                            : '<tr><td colspan="7">No wallet ledger transactions recorded for this member.</td></tr>';
                    }
                })
                .catch(function (error) {
                    fetchedMemberId = null;
                    clearMemberFields();
                    showMemberError(error.message || 'Member not found.');
                });
        });

        memberUpdateForm.addEventListener('submit', function (event) {
            if (!fetchedMemberId || memberIdInput.value.trim() !== fetchedMemberId) {
                event.preventDefault();
                showMemberError('Fetch a valid Member ID before updating.');
                return;
            }

            const sponsorId = sponsorIdInput.value.trim().toUpperCase();
            const sponsorAlreadyValidated = sponsorIdValid && validatedSponsorId === sponsorId;

            markTouched('member_name');
            markTouched('sponsor_id');
            markTouched('email');
            markTouched('mobile_no');

            const isValid = validateMemberName(true)
                && (sponsorAlreadyValidated || validateSponsorId(true))
                && validateEmail(true)
                && validateMobileNo(true)
                && validatePassword();

            if (!isValid) {
                event.preventDefault();
                if (!sponsorIdValid) {
                    setError('sponsor_id', 'Please enter a valid, existing Sponsor ID.');
                }
            }
        });

        if ((memberIdInput?.value || '').trim() !== '') {
            fetchMemberDetailsButton.click();
        }
    </script>
@endsection