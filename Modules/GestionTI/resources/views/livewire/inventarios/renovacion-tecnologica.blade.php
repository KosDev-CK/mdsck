<div>
    @push('page-title')
        Renovación tecnológica
    @endpush

    @push('page-actions')
        <x-ui.help-button />
    @endpush

    {{-- Todo el dashboard lo pinta JS (filtros/agrupaciones en el navegador sobre
         ~3 mil filas); wire:ignore evita que Livewire lo pise al re-renderizar. --}}
    <div id="obs" wire:ignore>
        <style>
            #obs{--ink:#1c2530;--muted:#5f6b7a;--line:#e4e8ee;--card:#fff;--soft:#eef1f6;--hover:#f2f7ff;--sel:#fff6d6;
                --head:var(--color-primary);--p1:#C62828;--p2:#E65100;--p3:#F9A825;--p4:#5B7DB1;--ok:#2E7D32;color:var(--ink);font-size:14px;line-height:1.4}
            .dark #obs{--ink:#e5e7eb;--muted:#9ca3af;--line:#374151;--card:#111827;--soft:#1f2937;--hover:#1f2937;--sel:#3b3216}
            #obs *{box-sizing:border-box}
            #obs .card,#obs .panel,#obs .kpi,#obs .filterbar{background:var(--card);border:1px solid var(--line);border-radius:12px}
            #obs .banner{background:var(--head);color:#fff;border-radius:14px;padding:18px 24px;margin-bottom:16px;display:flex;flex-wrap:wrap;gap:12px;justify-content:space-between;align-items:center}
            #obs .banner h1{font-size:20px;font-weight:800}#obs .banner p{opacity:.92;font-size:13px;margin-top:4px}
            #obs .btn{background:var(--head);color:#fff;border:none;border-radius:9px;padding:9px 18px;font-size:13px;font-weight:700;cursor:pointer}
            #obs .btn.ghost{background:transparent;color:var(--ink);border:1.5px solid var(--line)}
            #obs .banner .btn{background:#fff;color:#1c2530}
            #obs .btn[disabled]{opacity:.6;cursor:wait}
            #obs .spin{display:inline-block;animation:obsspin 1s linear infinite}@keyframes obsspin{to{transform:rotate(360deg)}}
            #obs select,#obs input[type=text],#obs input[type=number]{font-size:13px;padding:8px 10px;border:1.5px solid var(--line);border-radius:9px;background:var(--card);color:var(--ink)}
            #obs label.lbl,#obs .lbl{display:block;font-size:10.5px;font-weight:700;color:var(--muted);text-transform:uppercase;margin-bottom:3px;letter-spacing:.3px}
            #obs .toolbar{display:flex;flex-wrap:wrap;gap:14px;align-items:flex-end;margin:0 0 12px}
            #obs .toggle{display:inline-flex;border:1.5px solid var(--line);border-radius:9px;overflow:hidden}
            #obs .toggle button{background:var(--card);border:none;padding:8px 14px;font-size:13px;font-weight:700;cursor:pointer;color:var(--muted)}
            #obs .toggle button.on{background:var(--head);color:#fff}
            #obs .filterbar{padding:10px 14px;margin-bottom:12px;display:flex;flex-wrap:wrap;gap:10px 12px;align-items:flex-end}
            #obs .fsum{margin-left:auto;font-size:12px;color:var(--muted);text-align:right}
            #obs .ms{position:relative}
            #obs .ms>button{min-width:150px;display:flex;justify-content:space-between;align-items:center;gap:10px;background:var(--card);border:1.5px solid var(--line);border-radius:9px;padding:7px 10px;font-size:13px;color:var(--ink);cursor:pointer;text-align:left}
            #obs .ms>button.act{border-color:var(--head);font-weight:700}
            #obs .ms>button:after{content:"▾";color:var(--muted);font-size:11px}
            #obs .ms .pnl{display:none;position:absolute;top:100%;left:0;margin-top:4px;min-width:230px;background:var(--card);border:1px solid var(--line);border-radius:10px;box-shadow:0 8px 24px rgba(0,0,0,.18);z-index:40;padding:6px;max-height:320px;overflow:auto}
            #obs .ms.open .pnl{display:block}
            #obs .ms .pnl .top{display:flex;gap:12px;padding:4px 6px 6px;border-bottom:1px solid var(--line);margin-bottom:4px;font-size:12px}
            #obs .ms .pnl .top a{color:var(--head);cursor:pointer;font-weight:700}
            #obs .ms .pnl label{display:flex;align-items:center;gap:8px;padding:4px 6px;font-size:13px;cursor:pointer;border-radius:6px}
            #obs .ms .pnl label:hover{background:var(--hover)}#obs .ms .pnl label small{margin-left:auto;color:var(--muted)}
            #obs .kpis{display:grid;grid-template-columns:repeat(6,1fr);gap:12px;margin-bottom:16px}
            #obs .kpi{padding:14px 16px;position:relative;overflow:hidden}#obs .kpi .bar{position:absolute;left:0;top:0;bottom:0;width:6px}
            #obs .kpi h3{font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.4px;font-weight:700;margin-bottom:6px}
            #obs .kpi .num{font-size:28px;font-weight:800;font-variant-numeric:tabular-nums}#obs .kpi .sub{font-size:12px;color:var(--muted)}
            #obs .calc{background:var(--head);color:#fff;border-radius:12px;padding:18px 22px;margin-bottom:16px}
            #obs .calc h2{font-size:15px;font-weight:800;margin-bottom:10px}
            #obs .calc .inputs{display:flex;flex-wrap:wrap;gap:14px;margin-bottom:10px}
            #obs .calc .ci label{font-size:11px;opacity:.85;display:block;margin-bottom:3px}
            #obs .calc input[type=number]{font-size:16px;font-weight:800;width:130px;text-align:right;border:2px solid #ffe08a;background:#fffbe9;color:#7a5a00}
            #obs .calc .scope{display:flex;flex-wrap:wrap;gap:6px 16px;align-items:center;font-size:12.5px;margin:2px 0 12px}
            #obs .calc .scope label{display:inline-flex;align-items:center;gap:6px;cursor:pointer}
            #obs .calc .big{font-size:32px;font-weight:800}#obs .calc .desc{font-size:13.5px;opacity:.92;margin-top:8px}
            #obs .calc .desc b{background:rgba(255,255,255,.16);padding:2px 8px;border-radius:6px;font-weight:700;display:inline-block;margin:2px 0}
            #obs .grid2{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px}
            #obs .panel{padding:18px;margin-bottom:16px}#obs .grid2 .panel{margin-bottom:0}
            #obs .panel h2{font-size:15px;font-weight:800;margin-bottom:4px}
            #obs .panel .sub{font-size:12px;color:var(--muted);margin-bottom:12px}
            #obs .legend{display:flex;flex-wrap:wrap;gap:6px 14px;font-size:12px;margin-bottom:10px}
            #obs .legend span{display:inline-flex;align-items:center;gap:6px}#obs .legend i{width:11px;height:11px;border-radius:3px;display:inline-block}
            #obs .brow{display:grid;grid-template-columns:120px 1fr 70px;gap:10px;align-items:center;margin:7px 0;font-size:13px}
            #obs .brow .lab{font-weight:700}#obs .brow .val{text-align:right;font-variant-numeric:tabular-nums;color:var(--muted)}
            #obs .track{background:var(--soft);border-radius:6px;height:22px;display:flex;overflow:hidden}
            #obs .seg{height:100%;display:flex;align-items:center;justify-content:center;color:#fff;font-size:11px;font-weight:700;border-right:2px solid var(--card);min-width:0;overflow:hidden}
            #obs .seg:last-child{border-right:none}#obs .seg.dark,#obs .tag.dark{color:#3a2a00}
            #obs .fbar{height:22px;background:var(--head);border-radius:0 6px 6px 0;min-width:2px}
            #obs .tablewrap{max-height:560px;overflow:auto;border:1px solid var(--line);border-radius:10px}
            #obs table{width:100%;border-collapse:collapse;font-size:12.5px}
            #obs th{background:var(--head);color:#fff;position:sticky;top:0;font-size:11px;text-transform:uppercase;letter-spacing:.3px;cursor:pointer;white-space:nowrap;text-align:left;padding:9px 10px}
            #obs td{padding:7px 10px;border-bottom:1px solid var(--line);white-space:nowrap}
            #obs td.num,#obs th.num{text-align:right;font-variant-numeric:tabular-nums}
            #obs tbody tr:hover{background:var(--hover)}#obs tr.sel{background:var(--sel)}
            #obs .tag{display:inline-block;padding:2px 9px;border-radius:20px;color:#fff;font-size:11px;font-weight:700}
            #obs .mini{display:flex;height:10px;border-radius:5px;overflow:hidden;min-width:120px;background:var(--soft)}#obs .mini b{display:block;height:100%}
            #obs .chip{display:inline-flex;align-items:center;gap:8px;background:var(--sel);border:1px solid #f0d77a;border-radius:20px;padding:4px 12px;font-size:12px;font-weight:700}
            #obs .chip span{cursor:pointer;font-size:15px;line-height:1}
            #obs .meta{font-size:12px;color:var(--muted);margin:6px 0}
            #obs .rules table{margin-top:8px}#obs .rules th{cursor:default}
            #obs a.cod{color:var(--head);font-weight:700;text-decoration:underline}
            #obs .loading{padding:40px;text-align:center;color:var(--muted);font-size:14px}
            @media(max-width:1000px){#obs .kpis{grid-template-columns:repeat(2,1fr)}#obs .grid2{grid-template-columns:1fr}#obs .brow{grid-template-columns:90px 1fr 60px}}
        </style>

        <div class="banner">
            <div>
                <h1>Renovación tecnológica — obsolescencia de hardware</h1>
                <p id="obsInfo">Calculando con los datos actuales del inventario…</p>
            </div>
            <button class="btn" id="obsRefresh" type="button"><span id="obsRefreshIcon">↻</span> Actualizar</button>
        </div>

        <div id="obsLoading" class="loading">Cargando inventario…</div>

        <div id="obsBody" style="display:none">
            <div class="filterbar" id="fbar">
                <div id="facets" style="display:contents"></div>
                <div><span class="lbl">&nbsp;</span><button class="btn ghost" id="fReset" type="button">↺ Restablecer</button></div>
                <div class="fsum" id="fsum"></div>
            </div>
            <div class="meta" style="margin:-4px 2px 14px">Filtros combinables por factor de puntaje (uno o varios valores). Por defecto se muestran todos, es decir, el parque completo.</div>

            <div class="kpis" id="kpis"></div>

            <div class="calc">
                <h2>💰 Calculadora de presupuesto — costo por tipo de activo</h2>
                <div class="inputs" id="costInputs"></div>
                <div class="scope" id="calcScope"><span style="opacity:.85">Incluir en el presupuesto:</span></div>
                <div style="font-size:13px;opacity:.85">Inversión estimada para renovar los equipos con obsolescencia (según los filtros activos y las prioridades incluidas):</div>
                <div class="big" id="budget">$0</div>
                <div class="desc" id="breakdown"></div>
            </div>

            <div class="grid2">
                <div class="panel"><h2>Factores de obsolescencia</h2><div class="sub">Equipos que presentan cada condición (un equipo puede sumar varias).</div><div id="factors"></div></div>
                <div class="panel"><h2>Prioridad por rango de antigüedad</h2><div class="sub">Rangos: &lt;3, 3-5, 5-8, 8-10, &gt;10 años y sin fecha.</div><div class="legend" id="legend"></div><div id="bands"></div></div>
            </div>

            <div class="panel">
                <h2>Prioridad de renovación por <span id="grpName"></span></h2>
                <div class="sub">Ordenable por columna. Clic en una fila para filtrar el listado de abajo por ese grupo.</div>
                <div class="toolbar">
                    <div><span class="lbl">Separar por</span><div class="toggle" id="grpToggle"></div></div>
                    <div><label class="lbl" for="grpTipo">Tipo de equipo</label><select id="grpTipo"><option value="__ALL__">Todos</option></select></div>
                    <div style="flex:1;min-width:200px"><label class="lbl" for="grpSearch">Buscar grupo</label><input type="text" id="grpSearch" style="width:100%" placeholder="Filtrar por nombre…"></div>
                </div>
                <div class="tablewrap"><table id="grpTbl"><thead><tr>
                    <th data-k="g">Grupo</th><th class="num" data-k="total">Equipos</th>
                    <th class="num" data-k="P1" style="background:var(--p1)">P1 Crítica</th><th class="num" data-k="P2" style="background:var(--p2)">P2 Alta</th>
                    <th class="num" data-k="P3" style="background:var(--p3);color:#3a2a00">P3 Media</th><th class="num" data-k="P4" style="background:var(--p4)">P4 Baja</th>
                    <th class="num" data-k="OK" style="background:var(--ok)">Sin obsol.</th><th class="num" data-k="pct">% a renovar</th><th>Distribución</th>
                </tr></thead><tbody id="grpBody"></tbody><tfoot id="grpFoot"></tfoot></table></div>
            </div>

            <div class="panel">
                <h2>Listado priorizado de equipos</h2>
                <div class="sub">Ordenado por puntaje (mayor = más urgente). Incluye el motivo de cada prioridad. El botón descarga lo que esté filtrado.</div>
                <div class="toolbar">
                    <div style="flex:1;min-width:220px"><label class="lbl" for="lSearch">Buscar (nombre, no. empleado, código, serie, ubicación, modelo…)</label><input type="text" id="lSearch" style="width:100%" placeholder="Escribe para filtrar…"></div>
                    <div><button class="btn" id="lExport" type="button">⬇ Descargar Excel</button></div>
                </div>
                <div id="chipBox" style="margin-bottom:6px"></div><div class="meta" id="lMeta"></div>
                <div class="tablewrap" style="max-height:640px"><table id="lTbl"><thead><tr>
                    <th data-k="prio">Prioridad</th><th class="num" data-k="pts">Puntaje</th><th data-k="cod">Código</th><th data-k="ub">Ubicación</th><th data-k="loc">Localidad</th>
                    <th data-k="nom">Asignado a</th><th data-k="id">No. Emp.</th><th data-k="tipo">Tipo</th><th data-k="marca">Marca</th><th data-k="mod">Modelo</th>
                    <th data-k="proc">Proc.</th><th data-k="ram">RAM</th><th data-k="disco">Disco</th><th data-k="so">S.O.</th><th class="num" data-k="ant">Años</th><th data-k="band">Rango</th><th data-k="motivos">Motivos</th>
                </tr></thead><tbody id="lBody"></tbody></table></div>
            </div>

            <div class="panel rules"><h2>Metodología de puntaje y prioridad</h2>
                <div class="sub">Reglas fijas aplicadas a todos los equipos. Si un equipo no tiene el dato (RAM, capacidad de disco, fecha de adquisición o S.O.) suma 1 punto y se marca como «sin dato». Si el tipo de disco (SSD/HDD) no está definido no suma: se completa al validar el activo.</div>
                <table><thead><tr><th>Factor</th><th>Condición</th><th class="num">Puntos</th></tr></thead><tbody>
                    <tr><td>Antigüedad</td><td>&lt;3 años 0 · 3-5 años 1 · 5-8 años 2 · 8-10 años 4 · &gt;10 años 6 (desde la fecha de adquisición)</td><td class="num">0 – 6</td></tr>
                    <tr><td>Disco mecánico</td><td>Tipo de disco «Mecánico (HDD)»</td><td class="num">2</td></tr>
                    <tr><td>Memoria RAM</td><td>8 a &lt;16 GB = 2 · menos de 8 GB = 3</td><td class="num">2 – 3</td></tr>
                    <tr><td>Capacidad de disco</td><td>Menor a 512 GB (con varios discos cuenta el mayor)</td><td class="num">2</td></tr>
                    <tr><td>Sistema operativo</td><td>Windows 7/8 = 5 · Windows 10 = 3 · Windows 11 Home = 3 · S.O. sin dato = 1</td><td class="num">0 – 5</td></tr>
                </tbody></table>
                <table><thead><tr><th>Prioridad</th><th>Criterio</th></tr></thead><tbody>
                    <tr><td><span class="tag" style="background:var(--p1)">P1 · Crítica</span></td><td>Puntaje ≥ 10, o más de 10 años de antigüedad, o Windows 7/8 (sin soporte)</td></tr>
                    <tr><td><span class="tag" style="background:var(--p2)">P2 · Alta</span></td><td>Puntaje 7 a 9</td></tr>
                    <tr><td><span class="tag dark" style="background:var(--p3)">P3 · Media</span></td><td>Puntaje 4 a 6</td></tr>
                    <tr><td><span class="tag" style="background:var(--p4)">P4 · Baja</span></td><td>Puntaje 1 a 3</td></tr>
                    <tr><td><span class="tag" style="background:var(--ok)">Sin obsolescencia</span></td><td>Puntaje 0 (cumple todos los criterios)</td></tr>
                </tbody></table>
            </div>
        </div>
    </div>

    <x-ui.help-modal titulo="Renovación tecnológica" :pdf-url="route('gestionti.ayuda.pdf', 'renovacion-tecnologica')">
        @include('gestionti::ayuda.contenido', ['contenido' => \Modules\GestionTI\Support\Ayuda\AyudaCatalog::contenido('renovacion-tecnologica')])
    </x-ui.help-modal>

    @script
    <script>
    const FICHA_URL = @js(auth()->user()?->can('screens.gestionti-ficha-activo.manage') ? route('gestionti.ficha-activo.show', ['asset' => '__ID__']) : null);
    const root = document.getElementById('obs');
    const $ = id => root.querySelector('#' + id);

    const PR = ['P1','P2','P3','P4','OK'];
    const PN = {P1:'P1 · Crítica',P2:'P2 · Alta',P3:'P3 · Media',P4:'P4 · Baja',OK:'Sin obsolescencia'};
    const PC = {P1:'#C62828',P2:'#E65100',P3:'#F9A825',P4:'#5B7DB1',OK:'#2E7D32'};
    const BANDS = ['< 3 años','3 - 5 años','5 - 8 años','8 - 10 años','> 10 años','Sin fecha'];
    const GROUPS = [{k:'ub',l:'Ubicación'},{k:'loc',l:'Localidad'},{k:'emp',l:'Empresa'},{k:'area',l:'Área'},{k:'tipo',l:'Tipo de equipo'}];
    const nf = n => Number(n).toLocaleString('es-MX');
    const pct = (a,b) => b ? (100*a/b).toFixed(1)+'%' : '0%';
    const esc = v => String(v==null?'':v).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    const tag = p => `<span class="tag${p==='P3'?' dark':''}" style="background:${PC[p]}">${PN[p]}</span>`;
    const fmt = n => '$' + Math.round(n).toLocaleString('es-MX');

    let DATA = [], GENERADO = '';
    let grpTipo = '__ALL__', grpKey = 'ub', grpFilter = null;
    let gSort = {k:'P1',d:-1}, lSort = {k:'pts',d:-1};
    const FACETS = [
        {k:'band',l:'Antigüedad',order:BANDS},
        {k:'socat',l:'Sistema operativo',order:['Windows 7','Windows 8','Windows 10','Windows 11 Home','Windows 11','macOS/iOS','Otro/Sin dato']},
        {k:'rcat',l:'Memoria RAM',order:['< 8 GB','8 a < 16 GB','≥ 16 GB','Sin dato']},
        {k:'dcap',l:'Capacidad de disco',order:['< 512 GB','≥ 512 GB','Sin dato']},
        {k:'dtipo',l:'Tipo de disco',order:['SSD','HDD','Sin dato']},
        {k:'prio',l:'Prioridad',order:PR,labels:PN},
        {k:'tipo',l:'Tipo de equipo',order:null},
    ];
    FACETS.forEach(f => { f.vals = []; f.sel = new Set(); f.known = new Set(); });

    let costs = {};
    try { costs = JSON.parse(localStorage.getItem('renov_costos') || '{}') || {}; } catch (e) { costs = {}; }
    const calcPrio = new Set(['P1','P2','P3','P4']);
    let TIPOS = [];

    const passFacets = r => FACETS.every(f => f.sel.has(r[f.k]));
    const facetsActive = () => FACETS.filter(f => f.sel.size !== f.vals.length).length;
    const base = () => DATA.filter(passFacets);
    const counts = rs => { const c = {P1:0,P2:0,P3:0,P4:0,OK:0}; rs.forEach(r => c[r.prio]++); return c; };

    // ---- Facetas (conservan la selección del usuario al actualizar los datos) ----
    function buildFacets() {
        FACETS.forEach(f => {
            const present = [...new Set(DATA.map(r => r[f.k]))];
            const vals = f.order ? [...f.order.filter(v => present.includes(v)), ...present.filter(v => !f.order.includes(v)).sort()] : present.sort();
            const sel = new Set(vals.filter(v => f.sel.has(v) || !f.known.has(v)));
            f.vals = vals; f.sel = sel; f.known = new Set(vals);
        });
        $('facets').innerHTML = FACETS.map(f => `<div class="ms" id="ms_${f.k}"><span class="lbl">${f.l}</span><button type="button"><span></span></button><div class="pnl"><div class="top"><a data-a="all">Todos</a><a data-a="none">Ninguno</a></div>${f.vals.map((v,i) => `<label><input type="checkbox" data-i="${i}" ${f.sel.has(v)?'checked':''}><span>${esc(f.labels?f.labels[v]:v)}</span><small>${nf(DATA.filter(r => r[f.k]===v).length)}</small></label>`).join('')}</div></div>`).join('');
        FACETS.forEach(f => {
            const box = $('ms_' + f.k);
            box.querySelector('button').onclick = e => { const o = box.classList.contains('open'); root.querySelectorAll('.ms.open').forEach(x => x.classList.remove('open')); if (!o) box.classList.add('open'); e.stopPropagation(); };
            box.querySelector('.pnl').onclick = e => e.stopPropagation();
            box.querySelectorAll('input').forEach(c => c.onchange = () => { const v = f.vals[+c.dataset.i]; c.checked ? f.sel.add(v) : f.sel.delete(v); grpFilter = null; refresh(); });
            box.querySelectorAll('.top a').forEach(a => a.onclick = () => { const all = a.dataset.a === 'all'; f.sel = new Set(all ? f.vals : []); box.querySelectorAll('input').forEach(c => c.checked = all); grpFilter = null; refresh(); });
        });
        // Tipos de equipo (calculadora y selector del grupo)
        TIPOS = [...new Set(DATA.map(r => r.tipo))].sort();
        TIPOS.forEach(t => { if (costs[t] == null) costs[t] = 18000; });
        $('costInputs').innerHTML = TIPOS.map(t => `<div class="ci"><label>Costo ${esc(t)} (MXN)</label><input type="number" data-tipo="${esc(t)}" value="${costs[t]}" min="0" step="500"></div>`).join('');
        $('costInputs').querySelectorAll('input').forEach(i => i.oninput = () => { costs[i.dataset.tipo] = parseFloat(i.value) || 0; try { localStorage.setItem('renov_costos', JSON.stringify(costs)); } catch (e) {} renderCalc(base()); });
        const gt = $('grpTipo'); const cur = gt.value;
        gt.innerHTML = '<option value="__ALL__">Todos</option>' + TIPOS.map(t => `<option value="${esc(t)}">${esc(t)}</option>`).join('');
        gt.value = TIPOS.includes(cur) ? cur : '__ALL__'; grpTipo = gt.value;
    }

    function renderCalc(rs) {
        const nv = rs.filter(r => calcPrio.has(r.prio));
        const per = TIPOS.map(t => { const n = nv.filter(r => r.tipo === t).length; return {t, n, c: n * (costs[t] || 0)}; }).filter(x => x.n > 0);
        const total = per.reduce((a, x) => a + x.c, 0);
        $('budget').textContent = fmt(total);
        $('breakdown').innerHTML = (per.length ? 'Desglose por tipo: ' + per.map(x => `<b>${esc(x.t)}: ${nf(x.n)} × ${fmt(costs[x.t]||0)} = ${fmt(x.c)}</b>`).join(' + ') + ` = <b>${fmt(total)}</b>` : 'Sin equipos con los filtros y prioridades seleccionados.') + ` · ${nf(nv.length)} equipos`;
    }
    function renderKPIs(rs) {
        const c = counts(rs), n = rs.length, obs = n - c.OK;
        const k = [['Equipos analizados',nf(n),'#64748b','100%'],['Con obsolescencia',nf(obs),'#64748b',pct(obs,n)+' del parque'],
            ['P1 · Crítica',nf(c.P1),PC.P1,pct(c.P1,n)],['P2 · Alta',nf(c.P2),PC.P2,pct(c.P2,n)],['P3 · Media',nf(c.P3),'#b8860b',pct(c.P3,n)],['P4 · Baja',nf(c.P4),PC.P4,pct(c.P4,n)]];
        $('kpis').innerHTML = k.map(([t,v,c2,s]) => `<div class="kpi"><div class="bar" style="background:${c2}"></div><h3>${t}</h3><div class="num" style="color:${c2}">${v}</div><div class="sub">${s}</div></div>`).join('');
    }
    function renderFactors(rs) {
        const n = rs.length || 1, f = [['Disco HDD',rs.filter(r=>r.f_hdd).length],['RAM menor a 16 GB',rs.filter(r=>r.f_ram).length],
            ['Disco menor a 512 GB',rs.filter(r=>r.f_disco).length],['Tipo de disco sin definir (no suma)',rs.filter(r=>r.dtipo==='Sin dato').length],['S.O. menor a Win 11',rs.filter(r=>r.f_so).length],
            ['  de ellos: Win 7 / 8',rs.filter(r=>r.socat==='Windows 7'||r.socat==='Windows 8').length],['Windows 11 Home',rs.filter(r=>r.socat==='Windows 11 Home').length],
            ['Antigüedad 3 años o más',rs.filter(r=>['3 - 5 años','5 - 8 años','8 - 10 años','> 10 años'].includes(r.band)).length]];
        const mx = Math.max(1, ...f.map(x => x[1]));
        $('factors').innerHTML = f.map(([l,v]) => `<div class="brow" style="grid-template-columns:170px 1fr 110px" title="${esc(l.trim())}: ${nf(v)} (${pct(v,n)})"><div class="lab">${esc(l)}</div><div><div class="fbar" style="width:${100*v/mx}%"></div></div><div class="val"><b style="color:var(--ink)">${nf(v)}</b> · ${pct(v,n)}</div></div>`).join('');
    }
    function renderBands(rs) {
        $('legend').innerHTML = PR.map(p => `<span><i style="background:${PC[p]}"></i>${PN[p]}</span>`).join('');
        $('bands').innerHTML = BANDS.map(b => { const g = rs.filter(r => r.band === b), c = counts(g), t = g.length;
            const segs = PR.map(p => c[p] ? `<div class="seg${p==='P3'?' dark':''}" style="width:${100*c[p]/t}%;background:${PC[p]}" title="${b} · ${PN[p]}: ${nf(c[p])} (${pct(c[p],t)})">${100*c[p]/t>=9?nf(c[p]):''}</div>` : '').join('');
            return `<div class="brow"><div class="lab">${b}</div><div class="track">${segs}</div><div class="val"><b style="color:var(--ink)">${nf(t)}</b></div></div>`; }).join('');
    }
    function aggregate(rs, key) {
        const m = new Map();
        rs.forEach(r => { const g = r[key] || '(sin dato)'; if (!m.has(g)) m.set(g, {g,total:0,P1:0,P2:0,P3:0,P4:0,OK:0}); const o = m.get(g); o.total++; o[r.prio]++; });
        return [...m.values()].map(o => ({...o, pct: o.total ? 100*(o.total-o.OK)/o.total : 0}));
    }
    function renderGroups(rs) {
        $('grpName').textContent = GROUPS.find(g => g.k === grpKey).l.toLowerCase();
        const q = $('grpSearch').value.toLowerCase().trim();
        if (grpTipo !== '__ALL__') rs = rs.filter(r => r.tipo === grpTipo);
        let a = aggregate(rs, grpKey); if (q) a = a.filter(o => o.g.toLowerCase().includes(q));
        a.sort((x, y) => { const k = gSort.k; let u = x[k], v = y[k]; if (k === 'g') return String(u).localeCompare(String(v), 'es') * gSort.d; return (u - v) * gSort.d || x.g.localeCompare(y.g, 'es'); });
        $('grpBody').innerHTML = a.map(o => `<tr data-g="${esc(o.g)}" class="${grpFilter===o.g?'sel':''}" style="cursor:pointer"><td><b>${esc(o.g)}</b></td><td class="num">${nf(o.total)}</td>
            <td class="num">${o.P1||''}</td><td class="num">${o.P2||''}</td><td class="num">${o.P3||''}</td><td class="num">${o.P4||''}</td><td class="num">${o.OK||''}</td><td class="num"><b>${o.pct.toFixed(0)}%</b></td>
            <td><div class="mini">${PR.map(p => o[p] ? `<b style="width:${100*o[p]/o.total}%;background:${PC[p]}" title="${PN[p]}: ${o[p]}"></b>` : '').join('')}</div></td></tr>`).join('');
        const t = {total:0,P1:0,P2:0,P3:0,P4:0,OK:0}; a.forEach(o => { for (const k in t) t[k] += o[k]; });
        $('grpFoot').innerHTML = `<tr style="background:var(--soft);font-weight:800"><td>Total (${nf(a.length)} grupos)</td><td class="num">${nf(t.total)}</td><td class="num">${t.P1}</td><td class="num">${t.P2}</td><td class="num">${t.P3}</td><td class="num">${t.P4}</td><td class="num">${t.OK}</td><td class="num">${pct(t.total-t.OK,t.total)}</td><td></td></tr>`;
        $('grpBody').querySelectorAll('tr').forEach(tr => tr.onclick = () => { const g = tr.dataset.g; grpFilter = (grpFilter === g) ? null : g; refresh(); if (grpFilter) $('lTbl').scrollIntoView({behavior:'smooth',block:'start'}); });
    }
    function listRows(rs) {
        const q = $('lSearch').value.toLowerCase().trim();
        if (grpFilter !== null) { rs = rs.filter(r => (r[grpKey] || '(sin dato)') === grpFilter); if (grpTipo !== '__ALL__') rs = rs.filter(r => r.tipo === grpTipo); }
        if (q) rs = rs.filter(r => [r.nom,r.id,r.cod,r.serie,r.ub,r.loc,r.marca,r.mod,r.area,r.emp].some(v => v && String(v).toLowerCase().includes(q)));
        const k = lSort.k, d = lSort.d;
        return rs.slice().sort((x, y) => { let u = x[k], v = y[k]; if (k === 'prio') { u = PR.indexOf(u); v = PR.indexOf(v); return (u - v) * (-d) || (y.pts - x.pts); }
            if (u == null) u = (typeof v === 'number' ? -1 : ''); if (v == null) v = (typeof u === 'number' ? -1 : '');
            const c = (typeof u === 'number' && typeof v === 'number') ? (u - v) : String(u).localeCompare(String(v), 'es'); return c * d || (y.pts - x.pts); });
    }
    function renderList(rs) {
        const L = listRows(rs);
        $('chipBox').innerHTML = grpFilter !== null ? `<span class="chip">${esc(GROUPS.find(g => g.k === grpKey).l)}: ${esc(grpFilter)}${grpTipo!=='__ALL__'?' · '+esc(grpTipo):''} <span id="chipX" title="Quitar filtro">✕</span></span>` : '';
        const x = $('chipX'); if (x) x.onclick = () => { grpFilter = null; refresh(); };
        $('lMeta').textContent = nf(L.length) + ' de ' + nf(rs.length) + ' equipos';
        const cod = r => FICHA_URL ? `<a class="cod" href="${FICHA_URL.replace('__ID__', r.aid)}">${esc(r.cod)}</a>` : esc(r.cod);
        $('lBody').innerHTML = L.slice(0, 1500).map(r => `<tr><td>${tag(r.prio)}</td><td class="num"><b>${r.pts}</b></td><td>${cod(r)}</td><td>${esc(r.ub)}</td><td>${esc(r.loc)}</td><td>${esc(r.nom)}</td><td>${esc(r.id)}</td><td>${esc(r.tipo)}</td><td>${esc(r.marca)}</td><td>${esc(r.mod)}</td><td>${esc(r.proc)}</td><td>${esc(r.ram)}</td><td>${esc(r.disco)}</td><td>${esc(r.so)}</td><td class="num">${r.ant==null?'—':r.ant}</td><td>${esc(r.band)}</td><td style="white-space:normal;min-width:260px">${esc(r.motivos)}</td></tr>`).join('')
            + (L.length > 1500 ? `<tr><td colspan="17" class="meta">Se muestran los primeros 1,500; afina los filtros o usa «Descargar Excel» para ver los ${nf(L.length)}.</td></tr>` : '');
    }
    function renderFilterSummary(rs) { const k = facetsActive(); $('fsum').innerHTML = `<b>${nf(rs.length)}</b> de ${nf(DATA.length)} equipos` + (k ? `<br>${k} filtro${k>1?'s':''} activo${k>1?'s':''}` : '<br>Sin filtros (parque completo)'); }
    function renderFacetButtons() { FACETS.forEach(f => { const b = $('ms_' + f.k).querySelector('button'); const n = f.sel.size, t = f.vals.length; b.classList.toggle('act', n !== t); b.firstChild.textContent = n === t ? 'Todos' : (n === 0 ? 'Ninguno' : (n === 1 ? (f.labels ? f.labels[[...f.sel][0]] : [...f.sel][0]) : n + ' de ' + t)); }); }
    function refresh() { const rs = base(); renderFilterSummary(rs); renderFacetButtons(); renderKPIs(rs); renderCalc(rs); renderFactors(rs); renderBands(rs); renderGroups(rs); renderList(rs); }

    // ---- Controles estáticos (se enlazan una sola vez) ----
    $('calcScope').insertAdjacentHTML('beforeend', ['P1','P2','P3','P4'].map(p => `<label><input type="checkbox" data-p="${p}" checked>${PN[p]}</label>`).join(''));
    $('calcScope').querySelectorAll('input').forEach(c => c.onchange = () => { c.checked ? calcPrio.add(c.dataset.p) : calcPrio.delete(c.dataset.p); renderCalc(base()); });
    $('grpToggle').innerHTML = GROUPS.map((g, i) => `<button type="button" data-k="${g.k}" class="${i?'':'on'}">${g.l}</button>`).join('');
    $('grpToggle').querySelectorAll('button').forEach(b => b.onclick = () => { grpKey = b.dataset.k; grpFilter = null; $('grpToggle').querySelectorAll('button').forEach(x => x.classList.toggle('on', x === b)); refresh(); });
    $('grpTbl').querySelectorAll('th[data-k]').forEach(th => th.onclick = () => { const k = th.dataset.k; if (gSort.k === k) gSort.d *= -1; else gSort = {k, d: k === 'g' ? 1 : -1}; renderGroups(base()); });
    $('lTbl').querySelectorAll('th[data-k]').forEach(th => th.onclick = () => { const k = th.dataset.k; if (lSort.k === k) lSort.d *= -1; else lSort = {k, d: (k === 'pts' || k === 'ant') ? -1 : 1}; renderList(base()); });
    $('grpTipo').onchange = () => { grpTipo = $('grpTipo').value; refresh(); };
    $('grpSearch').oninput = () => renderGroups(base());
    $('lSearch').oninput = () => renderList(base());
    $('fReset').onclick = () => { grpTipo = '__ALL__'; $('grpTipo').value = '__ALL__'; FACETS.forEach(f => { f.sel = new Set(f.vals); root.querySelectorAll('#ms_' + f.k + ' input').forEach(c => c.checked = true); }); grpFilter = null; refresh(); };
    root.addEventListener('click', () => root.querySelectorAll('.ms.open').forEach(x => x.classList.remove('open')));
    $('lExport').onclick = () => {
        const L = listRows(base()), H = ['Prioridad','Puntaje','Código','Empresa','Ubicación','Localidad','Área','Asignado a','No. Empleado','Tipo','Marca','Modelo','Procesador','RAM','Disco','S.O.','Años','Rango antigüedad','Motivos'];
        let t = '<table border="1"><tr>' + H.map(h => `<th>${h}</th>`).join('') + '</tr>';
        L.forEach(r => { t += '<tr>' + [PN[r.prio],r.pts,r.cod,r.emp,r.ub,r.loc,r.area,r.nom,r.id,r.tipo,r.marca,r.mod,r.proc,r.ram,r.disco,r.so,r.ant==null?'':r.ant,r.band,r.motivos].map(v => `<td>${esc(v)}</td>`).join('') + '</tr>'; }); t += '</table>';
        const doc = '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40"><head><meta charset="UTF-8"></head><body>' + t + '</body></html>';
        const u = URL.createObjectURL(new Blob(['﻿' + doc], {type: 'application/vnd.ms-excel'})); const a = document.createElement('a');
        a.href = u; a.download = 'Priorizacion_Renovacion.xls'; document.body.appendChild(a); a.click(); document.body.removeChild(a); setTimeout(() => URL.revokeObjectURL(u), 2000);
    };

    // ---- Carga / actualización contra la BD ----
    async function cargar() {
        const btn = $('obsRefresh'), ico = $('obsRefreshIcon');
        btn.disabled = true; ico.classList.add('spin');
        try {
            const r = await $wire.datos();
            DATA = r.filas; GENERADO = r.generado;
            buildFacets();
            $('obsLoading').style.display = 'none'; $('obsBody').style.display = '';
            $('obsInfo').innerHTML = `Priorización por antigüedad, disco, RAM y sistema operativo · ${nf(DATA.length)} equipos de cómputo vigentes · datos de la BD al ${esc(GENERADO)}`;
            refresh();
        } catch (e) {
            $('obsLoading').style.display = ''; $('obsLoading').textContent = 'No se pudo cargar el inventario. Intenta «Actualizar» de nuevo.';
        } finally {
            btn.disabled = false; ico.classList.remove('spin');
        }
    }
    $('obsRefresh').onclick = cargar;
    cargar();
    </script>
    @endscript
</div>
