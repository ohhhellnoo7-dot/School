<div class="account-editor">
    <header class="account-editor-banner">
        <span class="account-banner-icon"><i class="bi bi-people" aria-hidden="true"></i></span>
        <div>
            <h1>{{ $record->exists ? __('User Account Details') : __('Create User Account') }}</h1>
            <p>{{ __('Manage user information and teaching sessions.') }}</p>
        </div>
    </header>

    <form method="post" action="{{ $record->exists ? route('modules.update', [$module, $record->id]) : route('modules.store', $module) }}">
        @csrf
        @if($record->exists) @method('PUT') @endif
        <div @class(['account-overview', 'account-overview--with-profile' => $record->exists])>
            @if($record->exists)
                <aside class="account-profile">
                    @include('school.partials.avatar', ['person' => $record, 'size' => 118, 'avatarClass' => 'account-portrait'])
                    <h2>{{ $record->name }}</h2>
                    <span class="account-role"><i class="bi bi-{{ $record->role === 'teacher' ? 'mortarboard-fill' : 'person-fill' }}" aria-hidden="true"></i>{{ __(ucfirst($record->role)) }}</span>
                </aside>
            @endif
            <section class="account-card" aria-labelledby="account-information-title">
                <h2 class="account-card-heading" id="account-information-title"><span><i class="bi bi-person-vcard" aria-hidden="true"></i></span>{{ __('User Information') }}</h2>
                <div class="account-fields">
                    @foreach(['name' => 'person', 'email' => 'envelope', 'phone' => 'telephone', 'role' => 'person-badge', 'password' => 'lock'] as $field => $icon)
                        @php
                            $required = in_array($field, ['name', 'email', 'role'], true) || ($field === 'password' && ! $record->exists);
                            $value = $field === 'password' ? '' : old($field, $record->$field);
                        @endphp
                        <div @class(['account-field', 'account-field--full' => $field === 'password'])>
                            <label for="{{ $field }}" class="form-label">{{ __(ucfirst($field)) }} @if($required)<span class="text-danger" aria-hidden="true">*</span>@endif</label>
                            <div class="account-control">
                                <i class="bi bi-{{ $icon }}" aria-hidden="true"></i>
                                @if($field === 'role')
                                    <select name="role" id="role" class="form-select @error('role') is-invalid @enderror" required>
                                        @foreach($meta['fields']['role'] as $role)
                                            <option value="{{ $role }}" @selected($value === $role)>{{ __(ucfirst($role)) }}</option>
                                        @endforeach
                                    </select>
                                @else
                                    <input type="{{ ['phone' => 'tel', 'name' => 'text'][$field] ?? $field }}" name="{{ $field }}" id="{{ $field }}"
                                        class="form-control @error($field) is-invalid @enderror" value="{{ $value }}"
                                        autocomplete="{{ ['phone' => 'tel', 'password' => 'new-password'][$field] ?? $field }}" @required($required)
                                        @if($field === 'phone') placeholder="{{ __('Enter phone number') }}" @endif
                                        @if($field === 'password' && $record->exists) placeholder="{{ __('Leave blank to keep current password') }}" @endif>
                                    @if($field === 'password')
                                        <button class="password-toggle account-password-toggle" type="button" aria-label="{{ __('Show password') }}" aria-pressed="false" aria-controls="password"><i class="bi bi-eye" aria-hidden="true"></i></button>
                                    @endif
                                @endif
                            </div>
                            @error($field)<p class="small text-danger mt-1 mb-0">{{ $message }}</p>@enderror
                        </div>
                    @endforeach
                </div>
            </section>
        </div>
        <div class="account-card account-session-card">
            @include('school.modules._teacher-session-programs')
            <div class="account-actions">
                <button class="btn account-submit"><i class="bi bi-check-circle" aria-hidden="true"></i>{{ $record->exists ? __('Save Changes') : __('Create Account') }}</button>
                <a class="btn account-cancel" href="{{ route('modules.index', $module) }}"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>{{ __('Cancel') }}</a>
            </div>
        </div>
    </form>
</div>
