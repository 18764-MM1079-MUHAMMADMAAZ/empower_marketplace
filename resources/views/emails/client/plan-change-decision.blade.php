<x-mail::message :message="$message ?? null">
@php
    $kind = $request->change_type === 'downgrade' ? 'downgrade' : 'upgrade';
    $from = $request->from?->name ?? 'your current package';
    $to = $request->to->name;
    $on = $request->effective_on?->format('F j, Y');
@endphp
@if($applied)
# Your plan change is now in effect

Your {{ $kind }} from **{{ $from }}** to **{{ $to }}** took effect{{ $on ? ' on '.$on : '' }}.
@elseif($request->status === \App\Models\PlanChangeRequest::APPROVED)
# Your plan change request was approved

The Empower team approved your request to {{ $kind }} from **{{ $from }}** to **{{ $to }}**.
@if($on)
It starts on **{{ $on }}**. Until then you keep {{ $from }} and its services. Your renewal date does not change.
@endif
@elseif($request->status === \App\Models\PlanChangeRequest::REJECTED)
# Your plan change request was not approved

The Empower team could not approve your request to {{ $kind }} from **{{ $from }}** to **{{ $to }}**. Your plan stays as it is.
@else
# We need more information

Before the Empower team can decide on your request to {{ $kind }} from **{{ $from }}** to **{{ $to }}**, we need a little more from you.
@endif

@if(! $applied && filled($request->admin_comment))
<x-mail::panel>
**Message from the Empower team:**<br>
{{ $request->admin_comment }}
</x-mail::panel>
@endif

<x-mail::button :url="$planUrl">
View My Plan
</x-mail::button>

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
