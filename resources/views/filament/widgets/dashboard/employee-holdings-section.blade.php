                @if($employee_holdings->isNotEmpty())
                    <x-filament::section compact heading="Employee Stock Holdings (Main Warehouse)" icon="heroicon-o-user-group">
                        <x-slot name="afterHeader"><button type="button" class="tpz-b74-link" wire:click="mountAction('employeeHoldings')">View Details</button></x-slot>
                        <div class="tpz-b74-employee-grid">
                            @foreach($employee_holdings as $holding)
                                <button type="button" class="tpz-b74-employee-card" wire:key="employee-holding-{{ $holding['employee_id'] }}" wire:click="mountAction('employeeHoldings', { employeeId: {{ $holding['employee_id'] }} })">
                                    <span class="tpz-b74-avatar">{{ $holding['initials'] }}</span><strong>{{ $holding['name'] }}</strong>
                                    <span class="tpz-b74-holder-quantities"><span><small>Allocated</small><b>{{ number_format($holding['allocated']) }}</b></span><span><small>Reserved</small><b>{{ number_format($holding['reserved']) }}</b></span><span><small>Available</small><b class="tpz-b74-available">{{ number_format($holding['available']) }}</b></span></span>
                                </button>
                            @endforeach
                        </div>
                    </x-filament::section>
                @endif
