<x-mail::message>
@foreach ($parts as [$type, $text])
@if ($type === 'button')
<x-mail::button :url="route('portal')">
{{ $text }}
</x-mail::button>
@else
{!! nl2br(e($text)) !!}

@endif
@endforeach
</x-mail::message>
