{{-- A form of the browser itself: what is downloaded is what is chosen when the button is pressed --}}
@php
    $text = \Modules\ActivityReport\Filament\Support\EditionSpreadsheet::text(...);
    $option = 'display: flex; align-items: flex-start; gap: 0.75rem; font-size: 0.875rem; line-height: 1.25rem';
@endphp
<form method="get" action="{{ $address }}" style="display: grid; gap: 1.5rem">
    <fieldset style="display: grid; gap: 0.75rem">
        <legend style="font-size: 0.875rem; font-weight: 500; margin-bottom: 0.75rem">{{ $text('edition') }}</legend>
        @foreach (\Modules\ActivityReport\Domain\Review\Edition::cases() as $edition)
            <label style="{{ $option }}">
                <x-filament::input.radio style="margin-top: 0.125rem; flex-shrink: 0" name="edicion" :value="$edition->value" :checked="$edition === \Modules\ActivityReport\Domain\Review\Edition::External" />
                <span>{{ __('activity-report::messages.draft.editions.'.$edition->value) }}</span>
            </label>
        @endforeach
    </fieldset>

    <div style="display: grid; gap: 0.5rem">
        <label style="{{ $option }}">
            <x-filament::input.checkbox style="margin-top: 0.125rem; flex-shrink: 0" name="incluidas" value="1" aria-describedby="spreadsheet-within-help" />
            <span>{{ $text('with_those_within') }}</span>
        </label>
        <p id="spreadsheet-within-help" class="fi-modal-description" style="margin: 0 0 0 1.75rem">{{ $text('with_those_within_help') }}</p>
    </div>

    <div>
        <x-filament::button type="submit" icon="heroicon-o-arrow-down-tray">{{ $text('download') }}</x-filament::button>
    </div>
</form>
