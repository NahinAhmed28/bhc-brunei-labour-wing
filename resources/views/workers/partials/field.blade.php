{{-- One worker form field with its label and its own validation message.
     Params: $name, $label, $type (text|email|date|number|select|textarea), $options (for select), $col, $required, $help, $placeholder --}}
@php
    $type ??= 'text';
    $col ??= 'col-md-4';
    $required ??= false;
    $id = 'worker-'.str_replace('_', '-', $name);
    $current = $worker->getAttribute($name);
    if ($current instanceof \DateTimeInterface) {
        $current = $current->format('Y-m-d');
    }
    $value = old($name, $current);
    $invalid = $errors->has($name) ? ' is-invalid' : '';
    $describedBy = trim(($errors->has($name) ? $id.'-error ' : '').(isset($help) ? $id.'-help' : ''));
@endphp
<div class="{{ $col }}">
    <label class="form-label" for="{{ $id }}">{{ $label }}{{ $required ? ' *' : '' }}</label>
    @if($type === 'select')
        <select class="form-select{{ $invalid }}" id="{{ $id }}" name="{{ $name }}" @required($required) @if($describedBy) aria-describedby="{{ $describedBy }}" @endif @if($invalid) aria-invalid="true" @endif>
            @unless($required)<option value="">Select</option>@endunless
            {{-- $options is either a list of stored values, or [stored value => label]. --}}
            @php($optionValues = array_is_list($options) ? $options : array_keys($options))
            @foreach($optionValues as $optionValue)
                <option value="{{ $optionValue }}" @selected((string) $value === (string) $optionValue)>{{ array_is_list($options) ? \App\Models\Worker::optionLabel($optionValue) : $options[$optionValue] }}</option>
            @endforeach
            {{-- Keep a stored value that is not in the list, so saving never silently changes it. --}}
            @if(filled($value) && ! in_array((string) $value, array_map('strval', $optionValues), true))
                <option value="{{ $value }}" selected>{{ $value }}</option>
            @endif
        </select>
    @elseif($type === 'textarea')
        <textarea class="form-control{{ $invalid }}" id="{{ $id }}" name="{{ $name }}" rows="{{ $rows ?? 3 }}" @required($required) @if($describedBy) aria-describedby="{{ $describedBy }}" @endif @if($invalid) aria-invalid="true" @endif>{{ $value }}</textarea>
    @else
        <input class="form-control{{ $invalid }}" id="{{ $id }}" type="{{ $type }}" name="{{ $name }}" value="{{ $value }}" @required($required) @if($type === 'number') step="0.01" min="0" @endif @isset($placeholder) placeholder="{{ $placeholder }}" @endisset @if($describedBy) aria-describedby="{{ $describedBy }}" @endif @if($invalid) aria-invalid="true" @endif>
    @endif
    @error($name)<div class="invalid-feedback" id="{{ $id }}-error">{{ $message }}</div>@enderror
    @isset($help)<div class="form-text" id="{{ $id }}-help">{{ $help }}</div>@endisset
</div>
