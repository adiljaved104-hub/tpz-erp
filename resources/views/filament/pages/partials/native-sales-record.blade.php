<x-filament-panels::page>
    <div class="tpz-native-sales-record" @if($workspaceEditRequested) wire:init="startWorkspaceEdit" @endif>
        @if($editAction = $this->nativeEditAction())
            @php($this->hasActionsModalRendered = true)
            {{-- The original mounted Action owns validation, idempotency and saving.
                 Render its schema inline in this ONE drawer, never in an overlapping popup. --}}
            <form wire:submit="callMountedAction" class="tpz-native-sales-edit" data-native-sales-editor>
                <div class="tpz-native-sales-edit-notice">{{ $editAction->getModalDescription() }}</div>
                @if($editAction->getName() === 'editWebSale')
                    <section class="tpz-native-sales-edit-context"><h3>Products — unchanged</h3>
                        <x-products.operational-order-items :items="$this->getRecord()->items()->select(['id','order_id','product_id','sku','product_name','ordered_quantity'])->orderBy('line_number')->get()" :show-images="true" />
                    </section>
                @endif
                {{ $this->getMountedActionSchema(mountedAction: $editAction) }}
                <footer class="tpz-native-sales-edit-footer">
                    <x-filament::button type="button" color="gray" wire:click="unmountAction">Cancel</x-filament::button>
                    @foreach($editAction->getModalFooterActions() as $footerAction)@if($footerAction->getName() !== 'cancel'){{ $footerAction }}@endif @endforeach
                </footer>
            </form>
        @else
            {{ $this->content }}
        @endif
    </div>
</x-filament-panels::page>
