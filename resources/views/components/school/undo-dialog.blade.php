<dialog id="undo-dialog" aria-labelledby="undo-title" aria-describedby="undo-message undo-detail"
    data-latest="{{ route('undo.latest') }}" data-restore="{{ route('undo.restore') }}" data-token="{{ csrf_token() }}">
    <div class="ud-glass">
        <x-school.undo-scene />
        <div class="ud-content">
            <div aria-live="polite" aria-atomic="true">
                <h2 id="undo-title"></h2>
                <p id="undo-message"></p>
            </div>
            <div id="undo-detail" hidden>
                <div><b>{{ __('Action') }}</b> <span id="undo-label"></span></div>
                <div><b>{{ __('Date and time') }}</b> <span id="undo-date"></span></div>
                <p><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> {{ __('Unsaved edits will be lost.') }}</p>
            </div>
            <div id="undo-progress" hidden>
                <ol>
                    <li>{{ __('Validating previous records') }}</li>
                    <li>{{ __('Restoring saved data') }}</li>
                    <li>{{ __('Refreshing the page') }}</li>
                </ol>
                <div class="ud-track" role="progressbar" aria-label="{{ __('Undo progress') }}"></div>
                <span class="visually-hidden" role="status"></span>
            </div>
            <div id="undo-actions">
                <button type="button" id="undo-cancel" autofocus>{{ __('Cancel') }}</button>
                <button type="button" id="undo-ok">{{ __('Confirm undo') }}</button>
            </div>
        </div>
    </div>
</dialog>
