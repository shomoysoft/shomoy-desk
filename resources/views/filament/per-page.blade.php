{{-- How many rows a table shows. Above the table when it has a toolbar, otherwise next to the page numbers. --}}
@props([
    'current',
    'options' => [],
    'property' => 'tableRecordsPerPage',
])

@php
    $label = fn (int | string $option): string => $option === 'all' ? __('filament::components/pagination.fields.records_per_page.options.all') : (string) $option;
@endphp

@if (count($options) > 1)
    <div class="fi-pagination-records-per-page-select-ctn">
        <x-filament::dropdown placement="bottom-end" width="per-page-menu">
            <x-slot name="trigger">
                <x-filament::button color="gray" size="sm" icon="heroicon-m-chevron-down" icon-position="after">
                    {{ __('filament::components/pagination.fields.records_per_page.label') }}: {{ $label($current) }}
                </x-filament::button>
            </x-slot>

            <x-filament::dropdown.list>
                @foreach ($options as $option)
                    <x-filament::dropdown.list.item
                        :color="(string) $current === (string) $option ? 'primary' : 'gray'"
                        :wire:click="'$set(\'' . $property . '\', \'' . $option . '\')'"
                        x-on:click="close"
                    >
                        {{ $label($option) }}
                    </x-filament::dropdown.list.item>
                @endforeach
            </x-filament::dropdown.list>
        </x-filament::dropdown>
    </div>
@endif
