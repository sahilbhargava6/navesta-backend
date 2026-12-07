<x-filament-panels::page>
    {{-- Inline styles: a Filament panel without a custom theme doesn't compile arbitrary Tailwind classes --}}
    <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px;">
        <p style="font-size: 0.875rem; opacity: 0.75; max-width: 46rem; margin: 0;">
            Every table, as it is right now. Nothing can be changed here. Encrypted values are shown decrypted;
            passwords, sign-in tokens and authenticator secrets are hidden. Search looks at the stored text, so it can't find encrypted values.
        </p>
        <div style="width: 16rem;">
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="databaseTable" aria-label="Table">
                    @foreach ($this->tableNames() as $name)
                        <option value="{{ $name }}">{{ $name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>
    </div>

    {{ $this->table }}
</x-filament-panels::page>
