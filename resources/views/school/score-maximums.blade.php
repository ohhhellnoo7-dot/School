@isset($profiles)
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
