@foreach($reports as $report)
<section class="salary-report-teacher" aria-label="{{ $report['teacher']->name }}">
<div class="table-responsive mb-3">
    <table class="payroll-slip-table" lang="km" aria-label="ប័ណ្ណប្រាក់ខែចុងសប្ដាហ៍">
        <colgroup><col span="2"></colgroup>
        <colgroup><col span="4"></colgroup>
        <colgroup><col span="7"></colgroup>
        <colgroup><col></colgroup>
        <colgroup><col span="4"></colgroup>
        <colgroup><col></colgroup>
        <thead>
            <tr>
                <th scope="col" rowspan="2">ឈ្មោះ</th>
                <th scope="col" rowspan="2">ភេទ</th>
                <th scope="colgroup" colspan="4">ការងារចុងសប្ដាហ៍ប្រចាំសប្ដាហ៍</th>
                <th scope="colgroup" colspan="7">ចំនួនថ្ងៃ</th>
                <th scope="colgroup">ប្រាក់ខែ</th>
                <th scope="colgroup" colspan="4">ប្រាក់កាត់</th>
                <th scope="col" rowspan="2">ប្រាក់សរុបត្រូវទទួល</th>
            </tr>
            <tr>
                <th scope="col">ថ្ងៃសៅរ៍<br><small>វេន / ម៉ោង</small></th>
                <th scope="col">ថ្ងៃអាទិត្យ<br><small>វេន / ម៉ោង</small></th>
                <th scope="col">វេនសរុប</th>
                <th scope="col">ម៉ោងសរុប</th>
                <th scope="col" title="{{ __('Weekend days worked / scheduled in the selected month') }}">ថ្ងៃធ្វើការចុងសប្ដាហ៍<br><small>បានធ្វើការ / តាមកាលវិភាគ</small></th>
                <th scope="col" title="Present">វត្តមាន</th>
                <th scope="col" title="Late">មកយឺត</th>
                <th scope="col" class="payroll-strip-wrap-heading" title="{{ __('Full-day absence') }}">អវត្តមាន<br>ពេញថ្ងៃ</th>
                <th scope="col" class="payroll-strip-wrap-heading" title="{{ __('Partial absence') }}">អវត្តមាន<br>តាមវេន</th>
                <th scope="col" title="Excused">មាន<wbr>ច្បាប់</th>
                <th scope="col" title="{{ __('Paid excuse days') }}">ច្បាប់<br>មានប្រាក់ខែ</th>
                <th scope="col">ប្រាក់ខែតាមម៉ោង</th>
                <th scope="col" title="Absence deduction">អវត្តមាន</th>
                <th scope="col" title="Late deduction">មកយឺត</th>
                <th scope="col" title="Excused deduction">មាន<wbr>ច្បាប់</th>
                <th scope="col" title="Total deductions">សរុប</th>
            </tr>
        </thead>
        <tbody>
                @php
                    $weekendCents = $report['weekendCents'];
                    $totalCents = $report['payment']?->total_cents ?? ($report['salary']['total_cents'] ?? null);
                    $details = collect($report['payment']?->deduction_details ?? $report['salary']['deduction_details'] ?? []);
                    $weekendNet = \App\Services\EmployeeSalaryDeductions::weekendNet($weekendCents, $totalCents, $details);
                    $attendanceDeductions = $details->where('weekend', true);
                    $weekendDeduction = $weekendNet === null ? null : $weekendCents - $weekendNet;
                    $weekendWork = $report['weekendWork'];
                    $money = fn ($cents) => $cents === null ? '—' : '$'.\App\Support\Money::decimal($cents).' USD';
                    $gender = match (strtolower(trim($report['teacher']->gender ?? ''))) {
                        'male' => 'ប្រុស',
                        'female' => 'ស្រី',
                        'other' => 'ផ្សេងទៀត',
                        default => 'មិនបានបញ្ជាក់',
                    };
                @endphp
                <tr>
                    <th scope="row">{{ $report['teacher']->name }}</th>
                    <td>{{ $gender }}</td>
                    @foreach(\App\Services\EmployeeSalaryCalculator::WEEKEND_DAYS as $day)
                        @php
                            $dayWork = $weekendWork->get($day, ['sessions' => 0, 'hours' => 0]);
                        @endphp
                        <td>{{ $dayWork['sessions'] }} / {{ $dayWork['hours'] }}</td>
                    @endforeach
                    <td>{{ $weekendWork->sum('sessions') }}</td>
                    <td>{{ round($weekendWork->sum('hours'), 2) }}</td>
                    <td>{{ $report['weekendDaysWorked'] }} / {{ $report['weekendDays'] }}</td>
                    @foreach(['present', 'late', 'absent_full', 'absent_partial', 'excused', 'paid_excuse'] as $status)
                        <td>{{ $report['counts']->get($status, 0) }}</td>
                    @endforeach
                    <td class="payroll-strip-amount">{{ $money($weekendCents) }}</td>
                    @foreach(['absence_cents', 'late_cents', 'excused_cents'] as $field)
                        <td class="payroll-strip-deduction">{{ $money($weekendDeduction === null ? null : $attendanceDeductions->sum($field)) }}</td>
                    @endforeach
                    <td class="payroll-strip-deduction">{{ $money($weekendDeduction) }}</td>
                    <td class="payroll-strip-total">{{ $money($weekendNet) }}</td>
                </tr>
        </tbody>
    </table>
</div>
</section>
@endforeach
<p class="small text-secondary mt-2 mb-0" lang="km">ចំនួនវេន និងម៉ោងគិតតាមកាលវិភាគបច្ចុប្បន្ន។ ប្រាក់កាត់តាមវត្តមានចុងសប្តាហ៍ត្រូវដកពីប្រាក់ឈ្នួលចុងសប្តាហ៍។</p>
@if($reports->contains(fn ($report) => $report['payment'] && $report['weekendCents'] === null))
    <p class="small text-secondary mb-0" lang="km">ការទូទាត់ចាស់ៗខ្លះអាចមិនមានកំណត់ត្រាប្រាក់ខែចុងសប្ដាហ៍ដាច់ដោយឡែក។</p>
@endif
