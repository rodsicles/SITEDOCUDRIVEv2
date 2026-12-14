{{-- Small "?" that opens a short help bubble above it (resources/js/help-tip.js). Text: App\Support\HelpTips. Usage: @include('partials.ui.help', ['key' => 'terms']) --}}
@php [$helpTitle, $helpText] = \App\Support\HelpTips::get($key); @endphp
<button type="button" class="help-tip" data-help data-help-title="{{ $helpTitle }}" data-help-text="{{ $helpText }}" aria-label="Help: {{ $helpTitle }}" aria-expanded="false">?</button>
