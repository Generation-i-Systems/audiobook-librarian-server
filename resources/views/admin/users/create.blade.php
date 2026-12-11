@extends('layouts.app')

@section('content')
<div class="container">
    <h1>{{ __('Add User') }}</h1>
    <form action="{{ route('admin.users.store') }}" method="POST">
        @csrf
        <div class="mb-3">
            <label for="name" class="form-label">{{ __('Name') }}</label>
            <input type="text" name="name" id="name" class="form-control" required value="{{ old('name') }}">
        </div>
        <div class="mb-3">
            <label for="username" class="form-label">{{ __('Username') }}</label>
            <input type="text" name="username" id="username" class="form-control" required value="{{ old('username') }}">
        </div>
        <div class="mb-3">
            <label for="email" class="form-label">{{ __('Email') }}</label>
            <input type="email" name="email" id="email" class="form-control" required value="{{ old('email') }}">
        </div>
        <div class="mb-3">
            <label for="role" class="form-label">{{ __('Role') }}</label>
            <select name="role" id="role" class="form-control" required>
                @foreach($assignableRoles as $roleKey => $roleLabel)
                    <option value="{{ $roleKey }}" @selected(old('role', 'library-user') === $roleKey)>{{ $roleLabel }}</option>
                @endforeach
            </select>
        </div>
        <div class="mb-3 form-check">
            <input type="hidden" name="send_otp_email" value="0">
            <input type="checkbox" name="send_otp_email" id="send_otp_email" class="form-check-input" value="1"
                {{ old('send_otp_email', '1') ? 'checked' : '' }}>
            <label for="send_otp_email" class="form-check-label">
                {{ __('Send a sign-in email instead of setting a password') }}
            </label>
        </div>
        <div id="password-fields">
            <div class="mb-3">
                <label for="password" class="form-label">{{ __('Password') }}</label>
                <input type="password" name="password" id="password" class="form-control">
            </div>
            <div class="mb-3">
                <label for="password_confirmation" class="form-label">{{ __('Confirm Password') }}</label>
                <input type="password" name="password_confirmation" id="password_confirmation" class="form-control">
            </div>
        </div>
        <div class="border-top pt-3 mt-4">
            <h6>{{ __('Content Tag Filters') }}</h6>
            <p class="text-muted small">{{ __('Comma-separated tags. These administrator-managed filters apply to every book listing for this user.') }}</p>
            <div class="mb-3">
                <label for="required_tags" class="form-label">{{ __('Required Tags') }}</label>
                <input type="text" name="required_tags" id="required_tags" class="form-control"
                       value="{{ old('required_tags') }}" placeholder="cozy, short">
                <div class="form-text">{{ __('Only books with all of these tags are shown.') }}</div>
                @error('required_tags')<div class="text-danger small">{{ $message }}</div>@enderror
            </div>
            <div class="mb-3">
                <label for="ignored_tags" class="form-label">{{ __('Ignored Tags') }}</label>
                <input type="text" name="ignored_tags" id="ignored_tags" class="form-control"
                       value="{{ old('ignored_tags') }}" placeholder="spoilers, gore">
                <div class="form-text">{{ __('Books with any of these tags are hidden.') }}</div>
                @error('ignored_tags')<div class="text-danger small">{{ $message }}</div>@enderror
            </div>
        </div>
        <div class="mb-3">
            <label for="admin_notes" class="form-label">{{ __('Admin Notes') }}</label>
            <textarea name="admin_notes" id="admin_notes" class="form-control" rows="4" maxlength="5000">{{ old('admin_notes') }}</textarea>
            <div class="form-text">{{ __('Visible to administrators only.') }}</div>
            @error('admin_notes')<div class="text-danger small">{{ $message }}</div>@enderror
        </div>
        <button type="submit" class="btn btn-primary">{{ __('Add User') }}</button>
        <a href="{{ route('admin.users.index') }}" class="btn btn-secondary">{{ __('Cancel') }}</a>
    </form>
</div>
<script>
    (function () {
        var checkbox = document.getElementById('send_otp_email');
        var password = document.getElementById('password');
        var passwordConfirmation = document.getElementById('password_confirmation');
        var fields = document.getElementById('password-fields');

        function sync() {
            var needsPassword = !checkbox.checked;
            password.required = needsPassword;
            passwordConfirmation.required = needsPassword;
            fields.style.display = needsPassword ? '' : 'none';
        }

        checkbox.addEventListener('change', sync);
        sync();
    })();
</script>
@endsection
