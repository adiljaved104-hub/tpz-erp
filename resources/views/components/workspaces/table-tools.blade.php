<div class="tpz-b77-table-tools" x-data="{
    tables: [],
    init() {
        this.$nextTick(() => {
            this.tables = [...this.$el.querySelectorAll('table:not(.fi-ta-table)')].filter(t => t.tHead).map((table, i) => ({
                table, id: i, search: '', page: 1, size: 10,
                columns: [...table.tHead.rows[0].cells].map((cell, index) => ({label: cell.textContent.trim() || 'Column '+(index+1), index, visible: true})),
                rows: [...table.tBodies].flatMap(body => [...body.rows]), count: 0
            }));
            this.tables.forEach(t => {
                this.apply(t);
                const observer = new MutationObserver(() => {
                    t.rows = [...t.table.tBodies].flatMap(body => [...body.rows]);
                    this.apply(t);
                });
                [...t.table.tBodies].forEach(body => observer.observe(body, {childList: true}));
                t.observer = observer;
            });
        });
    },
    destroy() { this.tables.forEach(t => t.observer?.disconnect()); },
    apply(t) {
        const needle = t.search.toLowerCase();
        const matched = t.rows.filter(row => row.textContent.toLowerCase().includes(needle));
        t.count = matched.length;
        t.page = Math.max(1, Math.min(t.page, Math.ceil(t.count/t.size) || 1));
        t.rows.forEach(row => row.hidden = true);
        matched.slice((t.page-1)*t.size, t.page*t.size).forEach(row => row.hidden = false);
        [t.table.tHead.rows[0], ...t.rows].forEach(row => {
            if (row.cells.length !== t.columns.length) return;
            t.columns.forEach(c => row.cells[c.index].hidden = !c.visible);
        });
    }
}">
    <template x-for="t in tables" :key="t.id">
        <div class="tpz-b77-table-toolbar">
            <label>Search table <input type="search" x-model="t.search" x-on:input="t.page=1; apply(t)" placeholder="Search visible records..." /></label>
            <details><summary>Columns</summary><div class="tpz-b77-column-menu"><template x-for="c in t.columns" :key="c.index"><label><input type="checkbox" x-model="c.visible" x-on:change="apply(t)" /> <span x-text="c.label"></span></label></template></div></details>
            <label>Rows <select x-model.number="t.size" x-on:change="t.page=1; apply(t)"><option>10</option><option>25</option><option>50</option></select></label>
            <button type="button" x-on:click="t.page--; apply(t)" x-bind:disabled="t.page <= 1">Previous</button>
            <span x-text="t.page+' / '+(Math.ceil(t.count/t.size)||1)"></span>
            <button type="button" x-on:click="t.page++; apply(t)" x-bind:disabled="t.page*t.size >= t.count">Next</button>
            <small>Search and pagination apply to records loaded by this report. Use its date and scope filters for the source dataset.</small>
        </div>
    </template>
    {{ $slot }}
</div>
