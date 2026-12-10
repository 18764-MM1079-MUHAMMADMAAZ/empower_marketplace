<x-mail::message :message="$message ?? null">
# Package change requested

{{ $request->requestedBy?->name ?? 'An admin' }} asked to change the package of **{{ $request->account->displayName() }}** (practice ID {{ $request->account->pid }}).

<x-mail::panel>
**Package:** {{ $request->from?->name ?? 'No plan yet' }} → **{{ $request->to->name }}**<br>
**Billing:** {{ $request->billing_cycle ? ucfirst($request->billing_cycle) : 'No change' }}<br>
**Takes effect:** {{ $request->effective === 'next' ? 'On the next billed date' : 'Now' }}<br>
**Reason:** {{ $request->reason }}<br>
@if($request->note)
**Note:**<br>
{{ $request->note }}
@endif
</x-mail::panel>

Nothing has been charged or changed. To make the change, update the order, then press **Mark done** on the account page (or **Cancel request**).

<x-mail::button :url="route('admin.accounts.show', $request->account)">
Open the account
</x-mail::button>

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
