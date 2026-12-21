@php
    // Everything shown here is worked out in App\Services\OrderFormDetails. Optional rows are left out
    // when they have no value; the required ones are checked before this view is rendered.
    $label = 'font-size: 10px; color: #4b5563;';
    $value = 'font-size: 10px; color: #4b5563;';
    $money = fn (float $amount) => '$'.number_format($amount, 2);
    $discount = $d['discount'];
    $acceptance = $d['acceptance'];
@endphp
<table width="100%" cellpadding="0" cellspacing="0">
    <tr>
        <td><img src="{{ public_path('images/Empower x CareCloud 2 1 logo updated 30-11-26.png') }}" height="40"></td>
    </tr>
</table>

<table width="100%" cellpadding="11" cellspacing="0" style="margin-top: 14px;">
    <tr>
        <td width="50%" style="background-color: #009ade; vertical-align: top;">
            <span style="color: #ffffff; font-size: 24px; font-weight: bold;">ORDER FORM</span><br />
            <span style="color: #ffffff; font-size: 4px;">&nbsp;</span><br />
            <span style="color: #ffffff; font-size: 11px; font-weight: bold; line-height: 1.5;">{{ mb_strtoupper($d['clientName']) }}</span><br />
            <span style="color: #ffffff; font-size: 10px; line-height: 1.5;">{{ $d['clientEmail'] }}</span>
        </td>
        <td width="50%" style="background-color: #009ade; text-align: right; vertical-align: top;">
            <span style="color: #ffffff; font-size: 10px; line-height: 1.55;">Reference: {{ $d['reference'] }}<br />Order created: {{ $d['createdOn']->format('F j, Y') }}<br />Quote expires: N/A (order placed online)<br />Order created by: Empower Marketplace<br />{{ $d['supportEmail'] }}</span>
        </td>
    </tr>
</table>
<table width="100%" cellpadding="0" cellspacing="0"><tr><td style="font-size: 4px;">&nbsp;</td></tr></table>

<p style="font-size: 11px; font-weight: bold; color: #1f2937; margin: 0 0 6px;">Your Practice At A Glance</p>
<table width="100%" cellpadding="5" cellspacing="0" style="border: 1px solid #94a3b8;">
                <tr><td width="34%" style="{{ $label }}">Bill-to Account:</td><td width="66%" style="{{ $value }}">{{ $d['billTo'] }}</td></tr>
                <tr><td style="{{ $label }}">Practice Address:</td><td style="{{ $value }}">{{ $d['address'] }}</td></tr>
                @if($d['phone'])
                <tr><td style="{{ $label }}">Practice Phone:</td><td style="{{ $value }}">{{ $d['phone'] }}</td></tr>
                @endif
                @if($d['specialty'])
                <tr><td style="{{ $label }}">Specialty:</td><td style="{{ $value }}">{{ $d['specialty'] }}</td></tr>
                @endif
                <tr><td style="{{ $label }}">Core Product:</td><td style="{{ $value }}">{{ $d['product'] }}</td></tr>
                <tr><td style="{{ $label }}">Total Billable Providers:</td><td style="{{ $value }}">{{ $d['providers'] }}</td></tr>
                <tr><td style="{{ $label }}">Source System:</td><td style="{{ $value }}">{{ $d['source'] }}</td></tr>
                <tr><td style="{{ $label }}">Practice ID:</td><td style="{{ $value }}">{{ $d['practiceId'] }}</td></tr>
                <tr><td style="{{ $label }}">Subscribed By:</td><td style="{{ $value }}">{{ $d['subscribedBy'] }}</td></tr>
                @if($d['billingAddress'])
                <tr><td style="{{ $label }}">Billing Address:</td><td style="{{ $value }}">{{ $d['billingAddress'] }}</td></tr>
                @endif
                <tr><td style="{{ $label }}">Payment Term:</td><td style="{{ $value }}">{{ $d['paymentTerm'] }}</td></tr>
                <tr><td style="{{ $label }}">Billing Cycle:</td><td style="{{ $value }}">{{ $d['cycleLabel'] }}</td></tr>
                <tr><td style="{{ $label }}">First Billing Cycle:</td><td style="{{ $value }}">{{ $d['firstBilling'] }}</td></tr>
                <tr><td style="{{ $label }}">Initial Term:</td><td style="{{ $value }}">{{ $d['initialTerm'] }}</td></tr>
                <tr><td style="{{ $label }}">Term Start:</td><td style="{{ $value }}">{{ $d['termStart']->format('F j, Y') }}</td></tr>
                <tr><td style="{{ $label }}">Renewal Date:</td><td style="{{ $value }}">{{ $d['renewalDate']->format('F j, Y') }}</td></tr>
                @if($d['comments'])
                <tr><td style="{{ $label }}">Comments:</td><td style="{{ $value }}">{{ $d['comments'] }}</td></tr>
                @endif
</table>

<br pagebreak="true" />

<p style="margin-top: 4px; margin-bottom: 4px; font-size: 12px; font-weight: bold; color: #1f2937;">Products &amp; Services</p>

<table width="100%" cellpadding="6" cellspacing="0" border="1" style="border: 1px solid #94a3b8;">
    <tr style="background-color: #f1f5f9;">
        <td width="38%" style="font-size: 10px; font-weight: bold; color: #1f2937;">Item</td>
        <td width="12%" style="font-size: 10px; font-weight: bold; color: #1f2937; text-align: center;">Quantity</td>
        <td width="12%" style="font-size: 10px; font-weight: bold; color: #1f2937;">UOM</td>
        <td width="19%" style="font-size: 10px; font-weight: bold; color: #1f2937; text-align: right;">Price</td>
        <td width="19%" style="font-size: 10px; font-weight: bold; color: #1f2937; text-align: right;">Total</td>
    </tr>
    <tr style="border-bottom: 1px solid #009ade;">
        <td style="font-size: 10px; color: #4b5563;">{{ $d['itemName'] }}</td>
        <td style="font-size: 10px; color: #4b5563; text-align: center;">{{ $d['quantity'] }}</td>
        <td style="font-size: 10px; color: #4b5563;">provider</td>
        <td style="font-size: 10px; color: #4b5563; text-align: right;">{{ $money($d['perUnit']) }} / {{ $d['period'] }}</td>
        <td style="font-size: 10px; color: #4b5563; text-align: right;">{{ $money($d['lineTotal']) }} / {{ $d['period'] }}</td>
    </tr>
    @if($discount)
    <tr style="border-bottom: 1px solid #009ade;">
        @if($discount['percent'])
        <td colspan="3" style="font-size: 10px; color: #4b5563;">Discount: {{ $discount['code'] }} ({{ $discount['percent'] }}% off)</td>
        <td style="font-size: 10px; color: #4b5563; text-align: right;">-{{ $discount['percent'] }}%</td>
        <td style="font-size: 10px; color: #4b5563; text-align: right;">-{{ $money($discount['amount']) }} / {{ $d['period'] }}</td>
        @else
        <td colspan="4" style="font-size: 10px; color: #4b5563;">Free trial: {{ $discount['code'] }}</td>
        <td style="font-size: 10px; color: #4b5563; text-align: right;">-{{ $money($discount['amount']) }}</td>
        @endif
    </tr>
    @endif
    <tr style="border-bottom: 1px solid #009ade;">
        <td colspan="4" style="font-size: 10px; font-weight: bold; color: #1f2937;">{{ $d['isTrial'] ? 'Due today (free trial)' : 'Total charged' }}@if($d['partnerInvoice'] && ! $d['isTrial']) <span style="font-weight: normal;">(will be charged with {{ $d['partnerInvoice'] }} invoice)</span>@endif</td>
        <td style="font-size: 10px; font-weight: bold; color: #1f2937; text-align: right;">{{ $money($d['totalCharged']) }}@if($discount && $discount['percent'] && ! $d['isTrial']) / {{ $d['period'] }}@endif</td>
    </tr>
</table>
@if($discount && $discount['note'])
<p style="font-size: 9px; line-height: 1.5; color: #4b5563; margin-top: 6px;">
    Discount {{ $discount['code'] }} was applied on {{ $discount['note']['appliedOn']->format('F j, Y') }}. It applies for the first 12-month term, until {{ $discount['note']['until']->format('F j, Y') }}. After that, the standard price of {{ $money($discount['note']['standard']) }} / {{ $d['period'] }} applies.
</p>
@endif

<p style="font-size: 11px; font-weight: bold; color: #1f2937; margin-top: 16px;">Terms</p>
<p style="font-size: 9px; line-height: 1.5; color: #4b5563;">
    If applicable and quoted above, fees for Professional Services and/or Integration Services are due immediately and prior to CareCloud commencing any work. If applicable, Lab interface fees, if quoted at $0 on this Order Form are subject to approval by Client’s lab(s). If Client’s lab(s) do not approve Client’s interface(s), Client will have the option to cover the cost of the Lab Interface or proceed without a Lab Interface. Any products, work or services beyond the scope of any Overview are not included in this Order Form and will be quoted on a separate SOW or addendum.
</p>
<p style="font-size: 9px; line-height: 1.5; color: #4b5563;">
    By signing this Order Form, Client agrees to pay the fees as quoted above for the period of the Initial Term and, as applicable, any Renewal Term. This Order Form is governed by CareCloud Inc.'s Master Service Agreement ("MSA") and Business Associate Agreement ("BAA") found at [<a href="https://carecloud.app.box.com/v/carecloudmsa314">https://carecloud.app.box.com/v/carecloudmsa314</a>] and the Product Specific Terms ("PST") found at [<a href="https://carecloud.app.box.com/v/ProactiveComplianceTerms">https://carecloud.app.box.com/v/ProactiveComplianceTerms</a>]. The MSA, BAA, and PST are incorporated by reference and are made a part hereof. This Order Form may be superseded by a subsequent order form executed by Client and CareCloud.
</p>

<p style="font-size: 11px; font-weight: bold; color: #1f2937; margin-top: 14px; margin-bottom: 4px;">Acceptance</p>
@if($acceptance)
<table width="100%" cellpadding="6" cellspacing="0" style="border: 1px solid #94a3b8;">
    <tr>
        <td width="50%" style="vertical-align: top; border-right: 1px solid #94a3b8;">
            <p style="font-size: 8px; color: #6b7280; margin: 0;">Accepted by (Client)</p>
            <p style="font-size: 14px; color: #1f2937; margin: 4px 0;"><i>{{ $acceptance['name'] }}</i></p>
            <p style="font-size: 10px; color: #4b5563; margin: 0;">{{ $acceptance['name'] }}@if($acceptance['title']), {{ $acceptance['title'] }}@endif</p>
            <p style="font-size: 10px; color: #4b5563; margin: 2px 0 0;">{{ $acceptance['email'] }}</p>
        </td>
        <td width="50%" style="vertical-align: top;">
            <p style="font-size: 8px; color: #6b7280; margin: 0;">Accepted on</p>
            <p style="font-size: 11px; font-weight: bold; color: #1f2937; margin: 2px 0 6px;">{{ $acceptance['at']->timezone(config('app.timezone'))->format('F j, Y, g:i A T') }}</p>
            <p style="font-size: 8px; color: #6b7280; margin: 0;">Method</p>
            <p style="font-size: 10px; color: #4b5563; margin: 2px 0 0;">Electronically accepted on Empower Marketplace by ticking &ldquo;I agree to this Order Form, the MSA, BAA and PST&rdquo;</p>
        </td>
    </tr>
</table>
@else
<p style="font-size: 10px; color: #4b5563;">Not recorded online: this order was placed before online acceptance of the Terms was recorded.</p>
@endif

<p style="font-size: 16px; font-weight: bold; color: #334155; margin-top: 18px;">Questions? Contact us</p>
<p style="font-size: 10px; color: #4b5563;">{{ $d['supportEmail'] }}</p>
