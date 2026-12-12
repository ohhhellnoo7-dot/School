<div class="class-record-homeroom-candidates">
    @forelse($choices as $choice)
        <details>
            <summary>
                <strong>{{ $choice['teacher']->name }}</strong>
                <span class="{{ $choice['targets']->isEmpty() ? 'text-success' : 'text-danger' }}">
                    {{ $choice['targets']->isEmpty() ? __('Free') : __('Busy') }}
                </span>
                <span class="text-secondary">
                    {{ trans_choice(':count session|:count sessions', $choice['teaching_sessions']) }}
                </span>
            </summary>
            @php($targets = $choice['targets']->isEmpty()
                ? collect([['group' => null, 'sessions' => 0, 'limit' => $choice['limit']]])
                : $choice['targets'])
            @foreach($targets as $target)
                @if($target['group'])
                    <p class="mb-1">{{ $target['group']->display_name }}</p>
                @endif
                @if($target['limit'] > 0)
                    <form method="post" action="{{ route('homeroom-teachers.class-swap', [$classGroup, $teacher], false) }}" data-homeroom-swap>
                        @csrf
                        <input type="hidden" name="candidate" value="{{ $choice['teacher']->id }}">
                        <input type="hidden" name="expected_sessions" value="{{ $sourceSessions }}">
                        <input type="hidden" name="target" value="{{ $target['group']?->id }}">
                        <input type="hidden" name="target_sessions" value="{{ $target['sessions'] }}">
                        <label class="form-label">
                            {{ __('Sessions to swap') }}
                            <select class="form-select form-select-sm" name="sessions" required>
                                <option value="1">{{ __('1 session') }}</option>
                                @if($target['limit'] >= 2)
                                    <option value="2">{{ __('2 sessions') }}</option>
                                @endif
                            </select>
                        </label>
                        <button type="submit" class="btn btn-sm btn-primary">{{ __('Confirm swap') }}</button>
                    </form>
                @else
                    <p class="small text-secondary mb-1">{{ __('No eligible sessions to swap.') }}</p>
                @endif
            @endforeach
        </details>
    @empty
        <p class="small mb-0">{{ __('No other teachers teach this class.') }}</p>
    @endforelse
</div>
