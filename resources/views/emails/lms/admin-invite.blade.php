<x-mail::message :message="$message ?? null">
# {{ $reminder ? 'Your practice is still waiting for you' : 'Your team has joined the Empower LMS' }}

Hi {{ $name ?: 'there' }},

{{ $members === 1 ? 'A colleague' : $members.' colleagues' }} from **{{ $practice->name }}** {{ $members === 1 ? 'has' : 'have' }} started their training on the Empower LMS. You're listed as the practice's admin, so you can become its **practice admin** with no approval needed.

As practice admin you can see your team's training and approve requests for admin and reports access.@if($waiting > 0) **{{ $waiting }} {{ Str::plural('request', $waiting) }} {{ $waiting === 1 ? 'is' : 'are' }} waiting for you.**@endif

<x-mail::button :url="$url">
Sign in and become practice admin
</x-mail::button>

<x-mail::panel>
**Same login as the Empower Marketplace.** The button signs you in through the Marketplace{{ $practice->source !== 'marketplace' ? ' (use your '.($practice->source === 'talkehr' ? 'talkEHR' : 'CareCloud').' sign-in)' : '' }}, then takes you to your practice on the LMS.
</x-mail::panel>

Until a practice admin is set, the Empower team reviews your practice's access requests. Not the right person? Reply to this message and we'll help.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
