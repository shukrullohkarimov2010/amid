@props(['status'])

@if ($status)
    <div {{ $attributes->merge(['class' => 'alert-success font-medium']) }} role="status">
        {{ $status }}
    </div>
@endif
