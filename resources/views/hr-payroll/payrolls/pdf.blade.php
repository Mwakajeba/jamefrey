<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Payroll Slip - {{ $employee->employee->full_name ?? $employee->employee_name ?? 'N/A' }}</title>
    <style>
        @php
            $periodLabel = ($payroll->month_name ?? \Carbon\Carbon::parse($payroll->period_end ?? now())->format('F')) . ' ' . ($payroll->year ?? \Carbon\Carbon::parse($payroll->period_end ?? now())->format('Y'));
            $employeeName = $employee->employee->full_name ?? $employee->employee_name ?? 'N/A';
            $employeeNumber = $employee->employee->employee_number ?? $employee->employee_number ?? 'N/A';
            $departmentName = $employee->employee->department->name ?? 'N/A';
            $positionTitle = $employee->employee->position->title ?? $employee->designation ?? 'N/A';
            $logoFile = public_path('logo.jpeg');
            $logoBase64 = is_file($logoFile) ? 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents($logoFile)) : null;
        @endphp
        @page {
            size: A4 portrait;
            margin: 0;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            color: #1c2430;
            background: #fff;
            padding: 14mm 14mm 14mm 14mm;
        }

        table {
            border-collapse: collapse;
        }

        .letterhead {
            width: 100%;
        }

        .letterhead td {
            border: none;
            vertical-align: middle;
            padding: 0;
        }

        .letterhead-logo {
            width: 86px;
        }

        .letterhead-logo img {
            width: 74px;
            height: 74px;
        }

        .letterhead-copy {
            text-align: right;
        }

        .company-name {
            color: #183060;
            font-size: 18px;
            font-weight: bold;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }

        .company-details {
            margin-top: 3px;
            color: #5c6570;
            font-size: 10px;
            line-height: 1.45;
        }

        .gold-rule {
            width: 100%;
            margin: 10px 0 12px;
        }

        .gold-rule td {
            height: 4px;
            background: #a07830;
            font-size: 0;
            line-height: 0;
            border: none;
            padding: 0;
        }

        .doc-head {
            width: 100%;
            margin-bottom: 12px;
            text-align: center;
        }

        .doc-kicker {
            color: #a07830;
            font-size: 10px;
            font-weight: bold;
            letter-spacing: 0.18em;
            text-transform: uppercase;
        }

        .doc-title {
            color: #183060;
            font-size: 16px;
            font-weight: bold;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            margin-top: 2px;
        }

        .period-wrap {
            width: 100%;
            margin-top: 6px;
        }

        .period-wrap td {
            border: none;
            text-align: center;
            padding: 0;
        }

        .period-badge {
            background: #183060;
            color: #ffffff;
            font-size: 10px;
            font-weight: bold;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            padding: 4px 12px;
        }

        .meta {
            width: 100%;
            margin-bottom: 12px;
        }

        .meta > tbody > tr > td {
            width: 50%;
            vertical-align: top;
            border: none;
            padding: 0;
        }

        .meta-gap {
            width: 10px !important;
        }

        .meta-card {
            width: 100%;
            border: 1px solid #d9d0bf;
            background: #f7f3ea;
        }

        .meta-card .card-title {
            background: #183060;
            color: #ffffff;
            font-size: 10px;
            font-weight: bold;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            padding: 6px 8px;
        }

        .meta-card td {
            border-top: 1px solid #eadfcb;
            padding: 5px 8px;
            font-size: 10px;
        }

        .meta-card .label {
            color: #a07830;
            font-weight: bold;
            width: 42%;
        }

        .meta-card .value {
            color: #183060;
            font-weight: bold;
            text-align: right;
        }

        .items-table {
            width: 100%;
            margin-bottom: 12px;
        }

        .items-table th,
        .items-table td {
            border: 1px solid #183060;
            padding: 6px 8px;
            font-size: 10px;
            vertical-align: middle;
        }

        .items-table th {
            background: #183060;
            color: #ffffff;
            font-weight: bold;
            text-align: center;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }

        .items-table tbody tr.alt td {
            background: #f7f3ea;
        }

        .items-table tfoot td {
            background: #f4ead2;
            color: #183060;
            font-weight: bold;
        }

        .text-right {
            text-align: right;
        }

        .contrib {
            width: 100%;
            margin-bottom: 12px;
            border: 1px solid #183060;
        }

        .contrib .card-title {
            background: #183060;
            color: #ffffff;
            font-size: 10px;
            font-weight: bold;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            padding: 6px 8px;
        }

        .contrib td {
            padding: 5px 8px;
            font-size: 10px;
            border-top: 1px solid #d9d0bf;
        }

        .contrib tr.total td {
            background: #f4ead2;
            color: #183060;
            font-weight: bold;
        }

        .summary {
            width: 100%;
            margin-bottom: 16px;
        }

        .summary td {
            width: 33.33%;
            vertical-align: top;
            border: none;
            padding: 0;
        }

        .summary .gap {
            width: 8px;
        }

        .summary-box {
            width: 100%;
            border: 1px solid #183060;
        }

        .summary-box td {
            border: none;
            padding: 8px;
            width: auto;
        }

        .summary-box .label {
            color: #5c6570;
            font-size: 9px;
            font-weight: bold;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }

        .summary-box .value {
            color: #183060;
            font-size: 12px;
            font-weight: bold;
            padding-top: 2px;
        }

        .summary-box.net {
            background: #183060;
            border-bottom: 4px solid #a07830;
        }

        .summary-box.net .label {
            color: #ffffff;
        }

        .summary-box.net .value {
            color: #f0d48a;
            font-size: 14px;
        }

        .signatures {
            width: 100%;
            margin: 6px 0 12px;
        }

        .signatures td {
            width: 50%;
            border: none;
            vertical-align: top;
            padding: 0 12px 0 0;
        }

        .sign-line {
            border-bottom: 1px solid #183060;
            height: 26px;
        }

        .sign-caption {
            color: #183060;
            font-size: 10px;
            font-weight: bold;
            padding-top: 4px;
        }

        .footer {
            width: 100%;
            border-top: 3px solid #a07830;
        }

        .footer td {
            border: none;
            text-align: center;
            color: #183060;
            font-size: 9px;
            line-height: 1.5;
            padding-top: 8px;
        }

        .footer .gold {
            color: #a07830;
            font-weight: bold;
        }
    </style>
</head>
<body>
    <table class="letterhead">
        <tr>
            <td class="letterhead-logo">
                @if($logoBase64)
                    <img src="{{ $logoBase64 }}" alt="Jamefrey">
                @endif
            </td>
            <td class="letterhead-copy">
                <div class="company-name">{{ $company->name ?? 'SAFCO FINTECH LTD' }}</div>
                <div class="company-details">
                    @if($company->address ?? false)
                        <div>{{ $company->address }}</div>
                    @endif
                    @if($company->phone ?? false)
                        <div>Phone: {{ $company->phone }}</div>
                    @endif
                    @if($company->email ?? false)
                        <div>Email: {{ $company->email }}</div>
                    @endif
                </div>
            </td>
        </tr>
    </table>

    <table class="gold-rule">
        <tr><td></td></tr>
    </table>

    <div class="doc-head">
        <div class="doc-kicker">Payroll</div>
        <div class="doc-title">Employee Payslip</div>
        <table class="period-wrap">
            <tr>
                <td><span class="period-badge">{{ $periodLabel }}</span></td>
            </tr>
        </table>
    </div>

    <table class="meta">
        <tr>
            <td>
                <table class="meta-card">
                    <tr>
                        <td class="card-title" colspan="2">Employee</td>
                    </tr>
                    <tr>
                        <td class="label">Name</td>
                        <td class="value">{{ $employeeName }}</td>
                    </tr>
                    <tr>
                        <td class="label">Employee No.</td>
                        <td class="value">{{ $employeeNumber }}</td>
                    </tr>
                    <tr>
                        <td class="label">Department</td>
                        <td class="value">{{ $departmentName }}</td>
                    </tr>
                    <tr>
                        <td class="label">Position</td>
                        <td class="value">{{ $positionTitle }}</td>
                    </tr>
                </table>
            </td>
            <td class="meta-gap"></td>
            <td>
                <table class="meta-card">
                    <tr>
                        <td class="card-title" colspan="2">Payroll</td>
                    </tr>
                    <tr>
                        <td class="label">Reference</td>
                        <td class="value">{{ $payroll->reference ?? 'N/A' }}</td>
                    </tr>
                    <tr>
                        <td class="label">Pay Period</td>
                        <td class="value">
                            @if($payroll->period_start && $payroll->period_end)
                                {{ \Carbon\Carbon::parse($payroll->period_start)->format('d/m/Y') }} - {{ \Carbon\Carbon::parse($payroll->period_end)->format('d/m/Y') }}
                            @else
                                {{ $periodLabel }}
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <td class="label">Prepared</td>
                        <td class="value">{{ $payroll->created_at->format('d/m/Y') }}</td>
                    </tr>
                    <tr>
                        <td class="label">Status</td>
                        <td class="value">{{ ucfirst($payroll->status ?? 'N/A') }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    @php
        $totalEarnings = 0;
        $earnings = [];

        $basicSalary = $employee->basic_salary ?? 0;
        if ($basicSalary > 0) {
            $earnings['Basic Salary'] = $basicSalary;
            $totalEarnings += $basicSalary;
        }

        $allowance = $employee->allowance ?? 0;
        if ($allowance > 0) {
            $earnings['Allowances'] = $allowance;
            $totalEarnings += $allowance;
        }

        $otherAllowances = $employee->other_allowances ?? 0;
        if ($otherAllowances > 0) {
            $earnings['Other Allowances'] = $otherAllowances;
            $totalEarnings += $otherAllowances;
        }

        $overtime = $employee->overtime ?? 0;
        if ($overtime > 0) {
            $earnings['Overtime'] = $overtime;
            $totalEarnings += $overtime;
        }

        $totalDeductions = 0;
        $deductions = [];

        $deductionFields = [
            'paye' => 'PAYE Tax',
            'pension' => 'Pension',
            'insurance' => 'NHIF',
            'salary_advance' => 'Salary Advance',
            'trade_union' => 'Trade Union',
            'heslb' => 'HESLB',
        ];

        foreach ($deductionFields as $field => $label) {
            $value = $employee->$field ?? 0;
            if ($value > 0.01) {
                $deductions[$label] = $value;
                $totalDeductions += $value;
            }
        }

        $otherDeductionsBreakdown = [];
        $totalOtherDeductions = 0;

        if ($employee->employee && ($employee->other_deductions ?? 0) > 0) {
            try {
                $payrollDate = \Carbon\Carbon::create($payroll->year, $payroll->month, 1);
                $salaryStructure = \App\Models\Hr\EmployeeSalaryStructure::getStructureForDate(
                    $employee->employee->id,
                    $payrollDate
                );

                if ($salaryStructure && $salaryStructure->isNotEmpty()) {
                    $grossSalary = $employee->gross_salary ?? 0;

                    $deductionComponents = $salaryStructure->filter(function($structure) {
                        return $structure->component->component_type == \App\Models\Hr\SalaryComponent::TYPE_DEDUCTION
                            && $structure->component->is_active;
                    });

                    foreach ($deductionComponents as $structure) {
                        $component = $structure->component;
                        $componentCode = strtolower($component->component_code ?? '');

                        $isTradeUnion = str_contains($componentCode, 'trade_union') ||
                                       str_contains($componentCode, 'union');

                        if (!$isTradeUnion) {
                            $amount = $component->calculateAmount($grossSalary, $structure);

                            if ($amount > 0) {
                                $componentName = $component->component_name;
                                $otherDeductionsBreakdown[$componentName] = ($otherDeductionsBreakdown[$componentName] ?? 0) + $amount;
                                $totalOtherDeductions += $amount;
                            }
                        }
                    }
                }
            } catch (\Exception $e) {
                // Silently fail and fall back to showing total
            }

            if (empty($otherDeductionsBreakdown)) {
                $otherDeductionsBreakdown['Other Deductions'] = $employee->other_deductions;
                $totalOtherDeductions = $employee->other_deductions;
            }
        }

        if (!empty($otherDeductionsBreakdown)) {
            foreach ($otherDeductionsBreakdown as $componentName => $amount) {
                if ($amount > 0.01) {
                    $deductions[$componentName] = $amount;
                }
            }
        }

        $loansByInstitution = [];
        $totalLoansDeduction = 0;
        $payrollDate = \Carbon\Carbon::create($payroll->year, $payroll->month, 1)->endOfMonth();

        if ($employee->employee) {
            $activeLoans = \App\Models\Hr\ExternalLoan::where('employee_id', $employee->employee->id)
                ->where('company_id', $payroll->company_id)
                ->where('is_active', true)
                ->where('date', '<=', $payrollDate)
                ->where(function ($q) use ($payrollDate) {
                    $q->whereNull('date_end_of_loan')
                      ->orWhere('date_end_of_loan', '>=', $payrollDate);
                })
                ->with('externalLoanInstitution')
                ->get();

            $basicSalary = $employee->basic_salary ?? 0;

            foreach ($activeLoans as $loan) {
                $deductionType = $loan->deduction_type ?? 'fixed';
                $loanDeduction = 0;

                if ($deductionType === 'percentage') {
                    if ($basicSalary > 0) {
                        $percentage = (float) $loan->monthly_deduction;
                        $loanDeduction = $basicSalary * ($percentage / 100);
                    }
                } else {
                    $loanDeduction = (float) $loan->monthly_deduction;
                }

                if ($loanDeduction > 0) {
                    $institutionName = 'N/A';
                    if ($loan->relationLoaded('externalLoanInstitution') && $loan->externalLoanInstitution) {
                        $institutionName = $loan->externalLoanInstitution->name;
                    } elseif (!empty($loan->institution_name)) {
                        $institutionName = $loan->institution_name;
                    }

                    if (!isset($loansByInstitution[$institutionName])) {
                        $loansByInstitution[$institutionName] = 0;
                    }
                    $loansByInstitution[$institutionName] += $loanDeduction;
                    $totalLoansDeduction += $loanDeduction;
                }
            }
        }

        if (!empty($loansByInstitution)) {
            foreach ($loansByInstitution as $institutionName => $amount) {
                if ($amount > 0.01) {
                    $deductions['Loans: ' . $institutionName] = $amount;
                }
            }
        } elseif (($employee->loans ?? 0) > 0.01) {
            $deductions['Loans'] = $employee->loans;
        }

        $totalDeductions += $totalLoansDeduction + $totalOtherDeductions;

        $employerContributions = [];
        $totalEmployerContributions = 0;

        try {
            $attendanceService = new \App\Services\Hr\AttendanceService();
            $payrollCalculationService = new \App\Services\Hr\PayrollCalculationService($attendanceService);

            $result = $payrollCalculationService->calculateEmployeePayroll(
                $employee->employee,
                $payroll->year,
                $payroll->month,
                $payroll->company_id
            );

            if (isset($result['employer_contributions'])) {
                $empContrib = $result['employer_contributions'];

                $nhifEmployer = $empContrib['nhif_employer'] ?? 0;
                if ($nhifEmployer > 0.01) {
                    $employerContributions['NHIF (Employer)'] = $nhifEmployer;
                    $totalEmployerContributions += $nhifEmployer;
                }

                $pensionEmployer = $empContrib['pension_employer'] ?? 0;
                if ($pensionEmployer > 0.01) {
                    $employerContributions['Pension (Employer)'] = $pensionEmployer;
                    $totalEmployerContributions += $pensionEmployer;
                }

                $wcf = $empContrib['wcf'] ?? 0;
                if ($wcf > 0.01) {
                    $employerContributions['WCF'] = $wcf;
                    $totalEmployerContributions += $wcf;
                }

                $sdl = $empContrib['sdl'] ?? 0;
                if ($sdl > 0.01) {
                    $employerContributions['SDL'] = $sdl;
                    $totalEmployerContributions += $sdl;
                }
            }
        } catch (\Exception $e) {
            $wcf = $employee->wcf ?? 0;
            $sdl = $employee->sdl ?? 0;

            if ($wcf > 0.01) {
                $employerContributions['WCF'] = $wcf;
                $totalEmployerContributions += $wcf;
            }
            if ($sdl > 0.01) {
                $employerContributions['SDL'] = $sdl;
                $totalEmployerContributions += $sdl;
            }
        }
    @endphp

    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 32%;">Earnings</th>
                <th style="width: 18%;">Amount</th>
                <th style="width: 32%;">Deductions</th>
                <th style="width: 18%;">Amount</th>
            </tr>
        </thead>
        <tbody>
            @php
                $maxRows = max(count($earnings), count($deductions), 1);
                $earningsArray = array_values($earnings);
                $deductionsArray = array_values($deductions);
                $earningsKeys = array_keys($earnings);
                $deductionsKeys = array_keys($deductions);
            @endphp
            @for($i = 0; $i < $maxRows; $i++)
            <tr class="{{ $i % 2 === 1 ? 'alt' : '' }}">
                <td>{{ isset($earningsKeys[$i]) ? $earningsKeys[$i] : '' }}</td>
                <td class="text-right">{{ isset($earningsArray[$i]) ? number_format($earningsArray[$i], 2) : '' }}</td>
                <td>{{ isset($deductionsKeys[$i]) ? $deductionsKeys[$i] : '' }}</td>
                <td class="text-right">{{ isset($deductionsArray[$i]) ? number_format($deductionsArray[$i], 2) : '' }}</td>
            </tr>
            @endfor
        </tbody>
        <tfoot>
            <tr>
                <td>Total Earnings</td>
                <td class="text-right">{{ number_format($totalEarnings, 2) }}</td>
                <td>Total Deductions</td>
                <td class="text-right">{{ number_format($totalDeductions, 2) }}</td>
            </tr>
        </tfoot>
    </table>

    @if(count($employerContributions) > 0)
    <table class="contrib">
        <tr>
            <td class="card-title" colspan="2">Employer Contributions</td>
        </tr>
        @foreach($employerContributions as $label => $amount)
        <tr>
            <td>{{ $label }}</td>
            <td class="text-right">TZS {{ number_format($amount, 2) }}</td>
        </tr>
        @endforeach
        <tr class="total">
            <td>Total Employer Contributions</td>
            <td class="text-right">TZS {{ number_format($totalEmployerContributions, 2) }}</td>
        </tr>
    </table>
    @endif

    <table class="summary">
        <tr>
            <td>
                <table class="summary-box">
                    <tr><td class="label">Total Earnings</td></tr>
                    <tr><td class="value">TZS {{ number_format($totalEarnings, 2) }}</td></tr>
                </table>
            </td>
            <td class="gap"></td>
            <td>
                <table class="summary-box">
                    <tr><td class="label">Total Deductions</td></tr>
                    <tr><td class="value">TZS {{ number_format($totalDeductions, 2) }}</td></tr>
                </table>
            </td>
            <td class="gap"></td>
            <td>
                <table class="summary-box net">
                    <tr><td class="label">Net Salary</td></tr>
                    <tr><td class="value">TZS {{ number_format($employee->net_salary ?? 0, 2) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="signatures">
        <tr>
            <td>
                <div class="sign-line"></div>
                <div class="sign-caption">Employee Signature</div>
            </td>
            <td>
                <div class="sign-line"></div>
                <div class="sign-caption">HR Signature</div>
            </td>
        </tr>
    </table>

    <table class="footer">
        <tr>
            <td>
                <div>{{ $company->name ?? 'SAFCO FINTECH LTD' }} · {{ $periodLabel }} · {{ $employeeName }}</div>
                <div>Generated on {{ now()->format('d/m/Y h:i A') }} · <span class="gold">Confidential</span></div>
            </td>
        </tr>
    </table>
</body>
</html>
