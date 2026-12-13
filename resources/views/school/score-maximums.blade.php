@isset($profiles)
    <section class="card p-3 mb-4">
        <h2 class="h5">Monthly attendance scores</h2>
        <p>Each student starts fresh every month. Each recorded day deducts points once. Scores stop at zero and stay separate from academic averages.</p>
        <form method="get" class="d-flex flex-wrap align-items-end gap-2 mb-3">
            <input type="hidden" name="setup" value="1">
            <label>Effective month
                <input class="form-control" type="month" name="month" value="{{ $month }}" required>
            </label>
            <button class="btn btn-outline-primary">Load rules</button>
        </form>
        <form method="post" action="{{ route('scores.attendance-rules') }}">
            @csrf
            @method('PUT')
            <input type="hidden" name="month" value="{{ $month }}">
            <div class="row g-3">
                @foreach(['start'=>'Starting points', 'absent'=>'Absent deduction', 'excused'=>'Excused deduction', 'late'=>'Late deduction'] as $key=>$caption)
                    <label class="col-6 col-md-3">{{ $caption }}
                        <input class="form-control" type="number" name="{{ $key }}" required min="{{ $key === 'start' ? '0.01' : '0' }}" step="0.01" max="100" value="{{ old($key, $attendanceRules[$key]) }}">
                        @error($key)<span class="text-danger">{{ $message }}</span>@enderror
                    </label>
                @endforeach
            </div>
            <p class="mt-3">Applies to all programs from {{ $month }} until the next saved rule change. Manual scores take priority.</p>
            <button class="btn btn-primary">Save attendance rules</button>
        </form>
    </section>
    <section class="card p-3 mb-4">
        <h2 class="h5">Khmer monthly score maximums</h2>
        <p>Changes apply to new scoring months. The first saved monthly mark locks the scale for that class and month.</p>
        <form class="d-flex align-items-end gap-2 mb-3">
            <input type="hidden" name="scores" value="1">
            <label>Grade and track
                <select class="form-select" name="profile">
                @foreach($profiles as $key=>$option)
                    <option value="{{ $key }}" @selected((string)$profile === (string)$key)>Grade {{ $option['grade'] }} {{ \App\Models\ClassGroup::STREAMS[$option['stream']] ?? '' }}</option>
                @endforeach
                </select>
            </label>
            <button class="btn btn-outline-primary">Load</button>
        </form>
        <form method="post" action="{{ route('scores.settings') }}">
            @csrf
            @method('PUT')
            <div class="row g-3">
                @foreach($maxima as $name=>$max)
                <label class="col-6 col-md-3">{{ $name }}
                    <input class="form-control" name="maximums[{{ $name }}]" type="number" min="1" max="10000" required value="{{ old('maximums.'.$name, $max) }}">
                </label>
                @endforeach
            </div>
            <input type="hidden" name="profile" value="{{ $profile }}">
            <button class="btn btn-primary mt-3">Save Grade {{ $profiles[$profile]['grade'] }} {{ \App\Models\ClassGroup::STREAMS[$profiles[$profile]['stream']] ?? '' }} maximums</button>
            <span class="ms-2">Configured total / {{ array_sum($maxima) }}</span>
        </form>
    </section>
@endisset
