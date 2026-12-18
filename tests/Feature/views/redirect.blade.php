<form id="custom" action="{{ $action }}" data-nonce="{{ $nonce }}">
@foreach ($fields as $name => $value)
<input type="hidden" name="{{ $name }}" value="{{ $value }}">
@endforeach
</form>
