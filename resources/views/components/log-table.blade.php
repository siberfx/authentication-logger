@props(['logs', 'showUser' => false])

{{--
    Authentication log table.

    Usage: <x-auth-logger::log-table :logs="$user->authentications()->limit(20)->get()" />

    Every value is escaped with {{ }} — keep it that way when customising:
    user agents and locations come from the client and must never be echoed raw.
--}}
<table {{ $attributes->merge(['class' => 'auth-logger-table']) }}>
    <thead>
        <tr>
            @if ($showUser)
                <th>{{ __('Account') }}</th>
            @endif
            <th>{{ __('Time') }}</th>
            <th>{{ __('Status') }}</th>
            <th>{{ __('IP Address') }}</th>
            <th>{{ __('Browser') }}</th>
            <th>{{ __('Location') }}</th>
            <th>{{ __('Logout') }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($logs as $log)
            <tr @class(['auth-logger-failed' => ! $log->login_successful, 'auth-logger-suspicious' => $log->suspicious])>
                @if ($showUser)
                    <td>{{ $log->authenticatable?->email ?? $log->authenticatable?->name ?? $log->authenticatable_id }}</td>
                @endif
                <td>{{ $log->login_at?->toDayDateTimeString() ?? '—' }}</td>
                <td>
                    {{ $log->login_successful ? __('Successful') : __('Failed') }}
                    @if ($log->remembered)
                        · {{ __('Remembered') }}
                    @endif
                    @if ($log->suspicious)
                        · <strong>{{ __('Suspicious') }}</strong>
                    @endif
                </td>
                <td>{{ $log->ip_address ?? '—' }}</td>
                <td title="{{ $log->user_agent }}">{{ \Illuminate\Support\Str::limit((string) $log->user_agent, 60) }}</td>
                <td>{{ collect([$log->city, $log->country])->filter()->implode(', ') ?: '—' }}</td>
                <td>
                    {{ $log->logout_at?->toDayDateTimeString() ?? '—' }}
                    @if ($log->cleared_by_user)
                        ({{ __('cleared by user') }})
                    @endif
                </td>
            </tr>
        @empty
            <tr>
                <td colspan="{{ $showUser ? 7 : 6 }}">{{ __('No authentication activity yet.') }}</td>
            </tr>
        @endforelse
    </tbody>
</table>
