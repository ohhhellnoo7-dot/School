<section id="fee-search" aria-labelledby="fee-search-title">
    <div class="fs-card">
        <div class="fs-art">
            <div class="fs-scene" aria-hidden="true">
                <div class="fs-slides">
                    @foreach(['study', 'tree', 'campus', 'study'] as $scene)
                        <img src="{{ asset('images/fee-search-'.$scene.'-cutout.png') }}" alt="">
                    @endforeach
                </div>
            </div>
            <button type="button" class="fs-motion" aria-label="{{ __('Pause slideshow') }}" aria-pressed="false"><i class="bi bi-pause-fill" aria-hidden="true"></i></button>
            <h2 id="fee-search-title">{{ __('Student Search') }}</h2>
            <p>{{ __("Look up a student's record, check tuition status, and make a payment.") }}</p>
            <span aria-hidden="true"><b></b><b></b><b></b></span>
        </div>
        <form action="{{ route('finance.student-payment') }}" method="get" data-student-payment-search>
            <div class="fs-bar">
                <div>
                    <i class="bi bi-search" aria-hidden="true"></i>
                    <input type="search" name="search" maxlength="100" autocomplete="off" value="{{ $search }}" aria-label="{{ __('Student name or ID') }}" placeholder="{{ __('Enter student name or ID...') }}">
                    <button type="button" data-clear-search aria-label="{{ __('Clear search') }}"><i class="bi bi-x-lg"></i></button>
                </div>
                <button type="submit"><i class="bi bi-search" aria-hidden="true"></i>{{ __('Search') }}</button>
            </div>
            <div class="fs-heading">
                <strong id="fs-quick"><i class="bi bi-funnel" aria-hidden="true"></i>{{ __('Quick Filter') }}</strong>
                <button type="reset"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>{{ __('Reset filters') }}</button>
            </div>
            <div class="fs-programs" role="radiogroup" aria-labelledby="fs-quick">
                @foreach($searchPrograms->prepend('') as $program)
                    <label>
                        <input type="radio" name="program" value="{{ $program }}" @checked((string) request('program') === $program)>
                        @include('school.finance._program-landmark')
                        {{ $program === '' ? __('All programs') : ($program === 'Japan' ? __('Japanese') : __($program)) }}
                        <i class="bi bi-check-circle-fill" aria-hidden="true"></i>
                    </label>
                @endforeach
            </div>
            <div class="fs-pickers">
                @foreach(['grade' => ['Grade','layers','mortarboard',$searchGrades], 'session' => ['Session','clock','clock',['Morning','Afternoon','Evening']]] as $key => [$title,$icon,$inside,$options])
                    <label>
                        <strong><i class="bi bi-{{ $icon }}" aria-hidden="true"></i>{{ __($title) }}</strong>
                        <span>
                            <i class="bi bi-{{ $inside }}" aria-hidden="true"></i>
                            <select name="{{ $key }}">
                                <option value="">{{ $key === 'grade' ? __('All grades') : __('All sessions') }}</option>
                                @foreach($options as $option)
                                    <option value="{{ $option }}" @selected(request($key) === (string) $option)>{{ $key === 'grade' ? __('Grade').' '.$option : __($option) }}</option>
                                @endforeach
                            </select>
                            <i class="bi bi-chevron-down" aria-hidden="true"></i>
                        </span>
                    </label>
                @endforeach
            </div>
            <div class="fs-statuses" role="radiogroup" aria-label="{{ __('Payment status') }}">
                @foreach([''=>['All Students','people-fill','#059cec'], 'paid'=>['Fully Paid','check-circle','#16a34a'], 'partially_paid'=>['Partly Paid','clock','#e99600'], 'unpaid'=>['Unpaid','exclamation-circle','#f43f43'], 'waived'=>['Waived','tags','#9454eb'], 'no_invoices'=>['No Invoices','file-earmark-text','#7389b8']] as $value => [$label,$icon,$color])
                    <label>
                        <input type="radio" name="payment_status" value="{{ $value }}" @checked((string) request('payment_status') === $value)>
                        <i class="bi bi-{{ $icon }}" style="--status-color:{{ $color }}" aria-hidden="true"></i>{{ __($label) }}
                    </label>
                @endforeach
            </div>
            <p class="small text-secondary mb-0" data-student-payment-status role="status"></p>
            @include('school.finance._student-payment-results')
        </form>
    </div>
</section>
