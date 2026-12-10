<table class="draft-teacher-availability-grid">
    <thead><tr>
        <th scope="col">{{ __('Time') }}</th>
        @foreach($days as $day)<th scope="col"><abbr title="{{ __($day) }}">{{ __(substr($day, 0, 3)) }}</abbr></th>@endforeach
    </tr></thead>
    <tbody>
        @foreach($rows as $row)
            <tr>
                <th scope="row">{{ $row['from'] }}–{{ $row['to'] }}</th>
                @foreach($row['cells'] as $state)
                    @php($label = match ($state) { 'free' => __('Free'), 'busy' => __('Busy'), default => __('Unavailable') })
                    <td><span class="teacher-session-slot {{ $state === 'free' ? 'teacher-session-slot-open' : 'teacher-session-slot-busy' }}" title="{{ $label }}">
                        <span aria-hidden="true">{{ $state === 'free' ? '✓' : ($state === 'busy' ? '●' : '–') }}</span>
                        <span class="visually-hidden">{{ $label }}</span>
                    </span></td>
                @endforeach
            </tr>
        @endforeach
    </tbody>
</table>
<p class="small mb-0">✓ {{ __('Free') }} · ● {{ __('Busy') }} · – {{ __('Unavailable') }}</p>
