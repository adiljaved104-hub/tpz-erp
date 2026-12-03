@props(['name'])
{{-- Presentation preferences only. Restricted columns must be omitted by the server. --}}
<div class="relative mb-2 flex justify-end" wire:ignore
    x-data="{
        open: false, columns: [], hidden: [], observer: null,
        key: @js('tpz.b7.columns.'.auth()->id().'.'.$name),
        init() {
            try { const saved = JSON.parse(localStorage.getItem(this.key) || '[]'); this.hidden = Array.isArray(saved) ? saved.filter(v => typeof v === 'string') : []; } catch (_) { this.hidden = []; }
            this.$nextTick(() => {
                this.refreshColumns();
                this.observer = new MutationObserver(() => this.refreshColumns());
                this.observer.observe(this.$root.parentElement, { childList: true, subtree: true });
            });
            this.$watch('hidden', () => { try { localStorage.setItem(this.key, JSON.stringify(this.hidden)); } catch (_) {} this.apply(); });
        },
        destroy() { this.observer?.disconnect(); },
        refreshColumns() {
            const table = this.$root.parentElement.querySelector('table');
            if (!table) return;
            const columns = [...table.querySelectorAll('thead tr:first-child th')].map((th, index) => ({ index, label: th.textContent.trim() || ('Column ' + (index + 1)) }));
            if (JSON.stringify(columns) !== JSON.stringify(this.columns)) this.columns = columns;
            this.apply();
        },
        apply() {
            const table = this.$root.parentElement.querySelector('table');
            if (!table) return;
            [...table.rows].forEach(row => [...row.cells].forEach((cell, index) => {
                if (cell.colSpan !== 1) return;
                cell.style.display = index > 0 &amp;&amp; this.hidden.includes(this.columns[index]?.label) ? 'none' : '';
            }));
        }
    }" x-on:keydown.escape.stop="open = false; $refs.toggle.focus()">
    <x-filament::button size="xs" color="gray" x-ref="toggle" x-on:click="open = !open" x-bind:aria-expanded="open.toString()" aria-label="Choose visible columns">Columns</x-filament::button>
    <div x-show="open" x-cloak x-on:click.outside="open = false" class="absolute right-0 top-full z-20 mt-1 max-h-72 min-w-48 overflow-y-auto rounded-lg border border-gray-200 bg-white p-3 text-xs shadow-lg dark:border-gray-700 dark:bg-gray-900">
        <template x-for="column in columns.filter(column => column.index > 0)" :key="column.index">
            <label class="flex items-center gap-2 py-1">
                <input type="checkbox" :checked="!hidden.includes(column.label)" x-on:change="hidden = $event.target.checked ? hidden.filter(label => label !== column.label) : [...hidden, column.label]" class="rounded border-gray-300" />
                <span x-text="column.label"></span>
            </label>
        </template>
        <button type="button" class="mt-2 text-primary-600" x-on:click="hidden = []">Show all permitted columns</button>
    </div>
</div>
