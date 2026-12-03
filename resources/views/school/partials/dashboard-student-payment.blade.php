@if($paymentChildren->isNotEmpty())
    <div class="dropdown d-inline-block {{ $wrapperClass ?? '' }}">
        <button class="btn {{ $buttonClass }} dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
            <i class="bi bi-person-vcard me-2" aria-hidden="true"></i>{{ __('Student payment') }}
        </button>
        <ul class="dropdown-menu" aria-label="{{ __('Choose a child') }}">
            @foreach($paymentChildren as $child)
                <li><a class="dropdown-item" href="{{ route('finance.family-payment', ['student' => $child->id]) }}">{{ $child->name }}</a></li>
            @endforeach
        </ul>
    </div>
@endif
