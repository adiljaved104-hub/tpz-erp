"""Read saved, metadata-only Staging evidence and repository source; never connect to a DB.
Usage: python docs/b9/tools/build_inventory.py <schema-json> <output-directory>
"""
import csv,json,re,sys
from pathlib import Path
from collections import defaultdict
schema=json.loads(Path(sys.argv[1]).read_text(encoding='utf-8-sig'))
out=Path(sys.argv[2]);out.mkdir(parents=True,exist_ok=True)
tables={r['TABLE_NAME']:r for r in schema['tables']}
cols=defaultdict(list);keys=defaultdict(list);indexes=defaultdict(list)
for r in schema['columns']:cols[r['TABLE_NAME']].append(r)
for r in schema['keys']:keys[r['TABLE_NAME']].append(r)
for r in schema['indexes']:indexes[(r['TABLE_NAME'],r['INDEX_NAME'])].append(r)

def domain(t):
    groups=[('Accounting',('accounting_','tax_invoice','invoice_settings','quotations','quotation_')),
      ('PakistanFinance',('pakistan_','pk_','office_finance_')),('People',('employee','attendance','biometric','leave_','historical_leave','holidays','teams','team_','payroll','comp_off_','compensatory_off','hr_','public_holidays','work_schedule','notice_','warning_')),
      ('Inventory',('inventory_','product_inventor','stock_','opening_stock','warehouse','responsibility_')),
      ('ReturnsQC',('customer_return','qc_','damaged_','repair_','internal_repair','warranty_','safe_t','safet_','complaint','marketplace_return')),
      ('Purchasing',('purchase','supplier','business_expense','expenses')),
      ('Sales',('order','web_sales','fulfillment','sales_','manual_sourcing_')),
      ('Catalog',('product','brand','categor','component','upgrade_')),
      ('Marketplace',('marketplace_',)),('Collaboration',('task','conversation','message','ai_assistant','chat_')),
      ('Identity',('user','role','permission','model_has','notifications','notification_','sessions','personal_access','password_','authentication_','login_','mobile_devices'))]
    return next((d for d,prefixes in groups if t.startswith(prefixes)),'Platform')

def write(name,rows,fields):
    with (out/name).open('w',newline='',encoding='utf-8') as f:
        w=csv.DictWriter(f,fieldnames=fields,extrasaction='ignore');w.writeheader();w.writerows(rows)

def snake(s):return re.sub(r'([a-z0-9])([A-Z])',r'\1_\2',re.sub(r'([A-Z]+)([A-Z][a-z])',r'\1_\2',s)).lower()
def plural(s):
    if s.endswith('y') and s[-2] not in 'aeiou':return s[:-1]+'ies'
    return s+'es' if s.endswith(('s','x','ch','sh')) else s+'s'
models=[];relationships=[];modelmap=defaultdict(list);sources=defaultdict(list)
for p in sorted(Path('app/Models').rglob('*.php')):
    s=p.read_text(encoding='utf-8-sig');cl=re.search(r'class\s+(\w+)',s)
    if not cl:continue
    cl=cl.group(1);explicit=re.search(r'\$table\s*=\s*[\'\"](\w+)[\'\"]',s)
    table=explicit.group(1) if explicit else plural(snake(cl))
    matched=table in tables
    models.append({'model':cl,'table':table,'live_table_found':matched,'source':str(p).replace('\\','/')})
    if matched:modelmap[table].append(str(p).replace('\\','/'))
    for m in re.finditer(r'function\s+(\w+)\([^)]*\)[^{]*\{[^}]*?\$this->(belongsToMany|belongsTo|hasMany|hasOne|morphToMany|morphMany|morphOne|morphTo|hasManyThrough|hasOneThrough)\(([^;]*?)\)',s,re.S):
        args=m.group(3);target=re.search(r'([\w\\]+)::class',args)
        relationships.append({'model':cl,'table':table,'method':m.group(1),'kind':m.group(2),'target':target.group(1) if target else 'polymorphic/runtime','arguments':' '.join(args.split()),'source':str(p).replace('\\','/'),'line':s[:m.start()].count('\n')+1})
for p in sorted(Path('database/migrations').glob('*.php')):
    s=p.read_text(encoding='utf-8-sig')
    for m in re.finditer(r"Schema::(?:create|table|rename)\(\s*['\"]([a-z_]+)['\"]",s):
        sources[m.group(1)].append(f'{p.as_posix()}:{s[:m.start()].count(chr(10))+1}')
# Prefix overlap is a review candidate, not evidence an index is unused.
index_rows=[];overlap=defaultdict(list)
for (table,name),rows in indexes.items():
    rows=sorted(rows,key=lambda r:r['SEQ_IN_INDEX']);names=[r['COLUMN_NAME'] for r in rows]
    alternatives=[]
    if rows[0]['NON_UNIQUE'] and None not in names:
        for (other_table,other_name),other in indexes.items():
            if other_table!=table or other_name==name:continue
            other=sorted(other,key=lambda r:r['SEQ_IN_INDEX']);ons=[r['COLUMN_NAME'] for r in other]
            if len(ons)>=len(names) and ons[:len(names)]==names:alternatives.append(other_name)
    if alternatives:overlap[table].append(name)
    index_rows.append({'table':table,'index':name,'unique':not rows[0]['NON_UNIQUE'],'columns':';'.join(str(n) for n in names),'prefix_overlap_candidates':';'.join(alternatives)})
identifiers=[];fk_pairs={(r['TABLE_NAME'],r['COLUMN_NAME']) for r in schema['keys'] if r['REFERENCED_TABLE_NAME']}
for t,cs in cols.items():
    for c in cs:
        if not c['COLUMN_NAME'].endswith('_id') or (t,c['COLUMN_NAME']) in fk_pairs:continue
        n=c['COLUMN_NAME'];all_names={x['COLUMN_NAME'] for x in cs}
        kind='logical/external or opaque identifier; inspect writer before proposing FK'
        if n[:-3]+'_type' in all_names or n in ['source_id','linked_record_id','context_id','target_record_id','source_record_id','linked_source_record_id','linked_line_id']:
            kind='polymorphic/logical reference candidate; ordinary FK cannot cover multiple target tables'
        if (t,n)==('sessions','user_id'):kind='framework session ownership; decide cleanup/lifecycle semantics before optional FK'
        identifiers.append({'table':t,'column':n,'type':c['COLUMN_TYPE'],'classification':kind,'priority':'P2','impact':'reference/lifecycle validation','migration_risk':'medium; data and deletion-policy preflight required'})
jsons=[]
for t,cs in cols.items():
    for c in cs:
        if c['COLUMN_TYPE']!='json':continue
        n=c['COLUMN_NAME']
        temporal=any(x in n for x in ['snapshot','old_values','new_values','definition','record_payload','raw_metadata','evidence','context','details'])
        candidate=(t,n) in [('stock_request_items','proposed_sources'),('sales_configurations','target_storage_layout'),('components','attributes')]
        jsons.append({'table':t,'column':n,'classification':'retain versioned historical/audit document' if temporal else ('relational candidate only if independently queried and mutable' if candidate else 'atomic configuration/document; no automatic split'),'priority':'P2' if candidate else 'P3','migration_risk':'high' if temporal else 'medium','source':';'.join(sources[t])})
matrix=[]
for t in sorted(tables):
    cs=cols[t];ks=keys[t];idx=[x for x in index_rows if x['table']==t]
    js=[c['COLUMN_NAME'] for c in cs if c['COLUMN_TYPE']=='json']
    pk=[k['COLUMN_NAME'] for k in ks if k['CONSTRAINT_NAME']=='PRIMARY']
    uq=[x['index']+'('+x['columns']+')' for x in idx if x['unique']]
    loose=[x['column'] for x in identifiers if x['table']==t]
    snapshots=[c['COLUMN_NAME'] for c in cs if any(x in c['COLUMN_NAME'] for x in ['snapshot','_before','_after','unit_cost','product_name','seller_','customer_name','customer_address'])]
    d=domain(t);risk='high' if d in ['Inventory','Accounting','ReturnsQC','People','PakistanFinance'] else 'medium'
    observations=[]
    if loose:observations.append('Review logical IDs: '+','.join(loose))
    if overlap[t]:observations.append('Index prefix overlap candidates: '+','.join(overlap[t]))
    if js:observations.append('Classify JSON document vs relational facts: '+','.join(js))
    if snapshots:observations.append('Retain temporal/document values: '+','.join(snapshots))
    if t=='products':observations.append('brand/category text plus FK: migration compatibility projection, not duplicate product records; versioned cutover only')
    if t in ['product_inventories','inventory_allocation_balances']:observations.append('Keep physical stock and custody projection distinct; never add allocation totals to physical stock')
    if not observations:observations.append('No structural normalization defect established; verify business-key functional dependencies and runtime access before change')
    matrix.append({'table':t,'domain':d,'columns':len(cs),'estimated_rows_not_exact':tables[t]['TABLE_ROWS'],'data_bytes':tables[t]['DATA_LENGTH'],'index_bytes':tables[t]['INDEX_LENGTH'],'primary_key':';'.join(pk),'unique_keys':';'.join(uq),'foreign_key_columns':sum(bool(k['REFERENCED_TABLE_NAME']) for k in ks),'1NF':'scalar SQL columns; JSON must be judged at document boundary' if js else 'structurally atomic SQL columns; text contents not inspected','2NF':'not certified: surrogate/composite keys listed; business functional dependencies require domain review','3NF':'intentional temporal facts/projections present; preserve historical semantics' if snapshots else 'not certified: no automatic transitive-dependency proof','review':'; '.join(observations),'priority':'P2' if loose or t=='products' else 'P3','operational_impact':d+' readers/writers and authorization','migration_risk':risk,'models':';'.join(modelmap[t]),'migration_sources':';'.join(dict.fromkeys(sources[t]))})
write('table-normalization-matrix.csv',matrix,list(matrix[0]))
write('columns.csv',schema['columns'],['TABLE_NAME','COLUMN_NAME','ORDINAL_POSITION','COLUMN_TYPE','IS_NULLABLE','COLUMN_KEY','EXTRA'])
write('foreign-keys-and-keys.csv',schema['keys'],list(schema['keys'][0]))
write('foreign-key-rules.csv',schema['rules'],list(schema['rules'][0]))
write('indexes.csv',index_rows,list(index_rows[0]))
write('unconstrained-identifiers.csv',identifiers,list(identifiers[0]))
write('json-classification.csv',jsons,list(jsons[0]))
write('models.csv',models,list(models[0]));write('model-relationships.csv',relationships,list(relationships[0]))
# All current table nodes and grouped FK edges. Relationship IDs are in CSV.
er=['erDiagram','    %% Metadata-only Staging observation; no proposed data changes.']
for t in sorted(tables):
    er.append('    '+t+' {')
    for c in cols[t]:
        name=c['COLUMN_NAME'];flags=' PK' if name in [k['COLUMN_NAME'] for k in keys[t] if k['CONSTRAINT_NAME']=='PRIMARY'] else (' FK' if (t,name) in fk_pairs else '')
        if flags:er.append('        '+re.sub(r'[^a-zA-Z0-9_]','_',c['COLUMN_TYPE'])+' '+name+flags)
    er.append('    }')
fkgroups=defaultdict(list)
for k in schema['keys']:
    if k['REFERENCED_TABLE_NAME']:fkgroups[(k['TABLE_NAME'],k['CONSTRAINT_NAME'],k['REFERENCED_TABLE_NAME'])].append(k)
for (child,name,parent),group in fkgroups.items():
    nullable=any(c['IS_NULLABLE']=='YES' for c in cols[child] if c['COLUMN_NAME'] in [k['COLUMN_NAME'] for k in group])
    er.append(f'    {parent} '+('|o' if nullable else '||')+f'--o{{ {child} : "'+','.join(k['COLUMN_NAME'] for k in group)+'"')
(out/'current-schema.mmd').write_text('\n'.join(er)+'\n')
# Proposed full ER deliberately retains existing edges; no invented FK target.
overlay = [line for line in Path('docs/b9/proposed-target.mmd').read_text().splitlines() if 'inventory_analytics_' in line]
(out/'proposed-schema.mmd').write_text('\n'.join(er[:1]+['    %% Proposed preservation baseline plus conceptual H2 overlay; no executable DDL.']+er[2:]+['    %% H2 internal composite constraints remain authoritative in its reviewed schema specification.']+overlay)+'\n')
deps=defaultdict(int)
for child,name,parent in fkgroups:
    if domain(child)!=domain(parent):deps[(domain(child),domain(parent))]+=1
flow=['flowchart LR']+[f'    {a} -->|"{n} FK definitions"| {b}' for (a,b),n in sorted(deps.items())]
(out/'module-dependencies.mmd').write_text('\n'.join(flow)+'\n')
stats={'observed_at':schema['observed_at'],'tables':len(tables),'columns':len(schema['columns']),'primary_key_tables':sum(bool([k for k in keys[t] if k['CONSTRAINT_NAME']=='PRIMARY']) for t in tables),'foreign_key_definitions':len(fkgroups),'indexes':len(index_rows),'unconstrained_identifier_columns':len(identifiers),'json_columns':len(jsons),'prefix_overlap_candidates':sum(len(x) for x in overlap.values()),'models':len(models),'mapped_models':sum(m['live_table_found'] for m in models),'model_relationship_methods_extracted':len(relationships),'migrations_applied':len(schema['migrations']),'total_allocated_data_bytes':sum(t['DATA_LENGTH'] for t in tables.values()),'total_allocated_index_bytes':sum(t['INDEX_LENGTH'] for t in tables.values())}
(out/'coverage.json').write_text(json.dumps(stats,indent=2)+'\n');print(json.dumps(stats))
