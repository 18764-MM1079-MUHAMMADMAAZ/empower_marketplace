<x-mail::message :message="$message ?? null">
# Call Requested

{{ $callRequest->callerName() }} ({{ $callRequest->user->email }}) requested a 15-minute compliance call
from their Practice Intake wizard.

<x-mail::panel>
@if($callRequest->callTime())
**Call time:** {{ $callRequest->callTime() }}<br>
@endif
@if($callRequest->secondCallTime())
**Second choice:** {{ $callRequest->secondCallTime() }}<br>
@endif
**Phone:** {{ $callRequest->phone }}<br>
**Topic:** {{ $callRequest->topic }}<br>
@if($callRequest->notes)
**Notes:**<br>
{{ $callRequest->notes }}
@endif
</x-mail::panel>

<x-mail::button :url="route('admin.specialist-calls')">
View Specialist Calls
</x-mail::button>

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
