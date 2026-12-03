<x-filament-panels::page>
    @if ($account)
        <x-filament::section :heading="$account->name">
            <h2 class="font-medium">Participantes</h2>
            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($members as $member)
                    <li wire:key="member-{{ $member->id }}" class="flex items-center justify-between gap-2 py-2">
                        <span>{{ $member->name }} · {{ $member->pivot->role === 'MASTER' ? 'Administrador' : 'Participante' }}</span>
                        @if ($admin && $member->pivot->role === 'MEMBER')
                            <x-filament::button color="danger" size="sm" wire:click="removeMember('{{ $member->id }}')" wire:confirm="Remover este participante?">Remover</x-filament::button>
                        @endif
                    </li>
                @endforeach
            </ul>

            @if ($admin && $invitations->isNotEmpty())
                <h2 class="mt-4 font-medium">Convites</h2>
                <ul class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($invitations as $invitation)
                        <li wire:key="invite-{{ $invitation->id }}" class="flex items-center justify-between gap-2 py-2">
                            <span>{{ $invitation->email }} · {{ $invitation->accepted_at ? 'Aceito' : ($invitation->revoked_at ? 'Revogado' : (now()->gte($invitation->expires_at) ? 'Expirado' : 'Pendente')) }}</span>
                            @if (!$invitation->accepted_at && !$invitation->revoked_at && now()->lt($invitation->expires_at))
                            <x-filament::button color="gray" size="sm" wire:click="revokeInvitation('{{ $invitation->id }}')">Revogar</x-filament::button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
