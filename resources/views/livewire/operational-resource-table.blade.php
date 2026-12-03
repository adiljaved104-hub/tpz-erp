<div class="tpz-operational-resource-table">
    @if($this->workspaceQueues())
        <nav class="mb-3 flex flex-wrap gap-2" aria-label="Operational queues">
            @foreach($this->workspaceQueues() as $queue => $definition)
                <x-filament::button type="button" color="gray" size="xs" wire:click="selectWorkspaceQueue('{{ $queue }}')">{{ $definition[0] }}</x-filament::button>
            @endforeach
        </nav>
    @endif
    {{ $this->table }}
</div>
