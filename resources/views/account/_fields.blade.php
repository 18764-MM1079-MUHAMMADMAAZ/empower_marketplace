{{-- A read-only field grid for My Account (v5). $rows: [[label, value|list|null], ...]; empty values show "—", a list shows one item per line. --}}
<dl class="mt-3 grid grid-cols-1 sm:grid-cols-[repeat(auto-fit,minmax(12rem,1fr))] gap-x-8 gap-y-5">
    @foreach($rows as [$fieldLabel, $fieldValue])
    <div>
        <dt class="mb-1 text-xs text-[#5d6e7f]">{{ $fieldLabel }}</dt>
        <dd class="font-medium break-words {{ filled($fieldValue) ? 'text-[#173045]' : 'text-[#8592a1]' }}">@if(! filled($fieldValue)){{ '—' }}@elseif(is_array($fieldValue))@foreach($fieldValue as $line)<span class="block">{{ $line }}</span>@endforeach@else{{ $fieldValue }}@endif</dd>
    </div>
    @endforeach
</dl>
