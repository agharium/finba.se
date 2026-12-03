<x-filament::dropdown placement="bottom-start">
    <x-slot name="trigger">
        <x-filament::button color="gray" icon="heroicon-o-wallet" size="sm">
            {{ $account->name }}
        </x-filament::button>
    </x-slot>

    <x-filament::dropdown.list>
        @foreach ($accounts as $entry)
            <form method="POST" action="{{ route('financial-account.select') }}">
                @csrf
                <input type="hidden" name="account" value="{{ $entry->id }}">
                <input type="hidden" name="page" value="{{ request()->route()?->getName() }}">
                <x-filament::dropdown.list.item type="submit" :icon="$entry->is($account) ? 'heroicon-o-check' : null">
                    {{ $entry->name }}
                </x-filament::dropdown.list.item>
            </form>
        @endforeach
    </x-filament::dropdown.list>
</x-filament::dropdown>
