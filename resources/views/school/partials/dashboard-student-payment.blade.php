@if($paymentChildren->isNotEmpty())
    <div class="dropdown dashboard-student-payment d-inline-block {{ $wrapperClass ?? '' }}">
        <button class="btn {{ $buttonClass }} dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-person-vcard me-2" aria-hidden="true"></i>{{ __('Student payment') }}
        </button>
        <ul class="dropdown-menu" aria-label="{{ __('Choose a child') }}">
            @foreach($paymentChildren as $child)
                <li>
                    <a class="dropdown-item d-flex align-items-center gap-2" href="{{ route('finance.family-payment', ['student' => $child->id]) }}">
                        <span aria-hidden="true">@include('school.partials.avatar', ['person' => $child, 'size' => 32])</span>
                        <span class="text-wrap">{{ $child->name }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    </div>
@endif
