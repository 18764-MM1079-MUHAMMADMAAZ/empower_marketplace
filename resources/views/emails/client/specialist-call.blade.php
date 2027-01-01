<x-mail::message :message="$message ?? null">
# Hi {{ $call->first_name ?: ($call->user?->name ?? 'there') }},

@if($event === 'scheduled')
Your call with an Empower compliance specialist is **confirmed**. {{ $call->callTime() ? "We'll phone you at the time below." : "We'll phone you shortly on the number below." }}
@elseif($event === 'cancelled')
Your call with an Empower compliance specialist has been **cancelled**. If you'd still like to talk, you can request a new call from your portal at any point.
@else
Thanks for requesting a call with an Empower compliance specialist. {{ $call->callTime() ? "We'll phone you at the time you chose." : "We'll phone you shortly to confirm a time." }}
@endif

<x-mail::panel>
@if($call->callTime())
**Call time:** {{ $call->callTime() }}<br>
@endif
@if($call->secondCallTime())
**Second choice:** {{ $call->secondCallTime() }}<br>
@endif
**Phone:** {{ $call->phone }}<br>
**Topic:** {{ $call->topic }}
</x-mail::panel>

If anything above isn't right, just reply to this email.

<x-mail::button :url="route('portal')">
Open your portal
</x-mail::button>

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
