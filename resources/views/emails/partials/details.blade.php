@php($md = \Siberfx\AuthenticationLogger\AuthenticationLogger::escapeMarkdown(...))
> **{{ __('Account') }}:** {{ $md($account->email ?? $account->name ?? '') }}<br>
> **{{ __('Time') }}:** {{ $time?->toCookieString() }}<br>
> **{{ __('IP Address') }}:** {{ $md($ipAddress) }}<br>
> **{{ __('Browser') }}:** {{ $md($browser) }}<br>
@if (! empty($location) && ($location['default'] ?? false) === false)
> **{{ __('Location') }}:** {{ $md($location['city'] ?? __('Unknown City')) }}, {{ $md($location['state'] ?? __('Unknown State')) }}
@endif
