// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Módulo dash_graficas · 1.0.0: «Dash-gráficas» como en el sistema anterior (tableros propios, agregar gráfico, ampliar, mover, CSV,
// imprimir, duplicar, compartir) más la colmena: el auditor central elige como origen de un gráfico a otro nodo, o a varios para
// compararlos, y tiene la vista «Red de nodos». Dibuja con Nucleo.grafico (SVG propio, sin bibliotecas ni Internet).
(() => {
  const { h, fecha, aviso, api, puede, kpis, grafico, csv, panel, cerrar } = Nucleo;
  const M = 'm/dash_graficas';
  const TIPO_G = { barras: 'columnas', lineas: 'lineas', area: 'lineas', apiladas: 'apiladas', hbarras: 'barras', anillo: 'torta' };
  const TAM = { 1: 'Chico', 2: 'Mediano', 3: 'Grande' };
  const S = { cat: null, tabs: [], actual: null, vista: 'tab', memo: {} };
  const num = (v, u) => (v == null ? '—' : Number(v).toLocaleString('es-AR', { maximumFractionDigits: 1 }) + (u === '%' ? ' %' : ''));
  const hace = (t) => { if (!t) return 'sin datos todavía'; const m = Math.round((Date.now() - new Date(String(t).replace(' ', 'T')).getTime()) / 60000); return m < 2 ? 'recién' : m < 60 ? `hace ${m} min` : m < 1440 ? `hace ${Math.round(m / 60)} h` : fecha(t); };
  const ind = (id) => S.cat.indicadores.find((x) => x.id === id) || { titulo: id, mensual: true, desc: '' };
  const nomOrigen = (o) => o === 'local' ? `Este nodo (${S.cat.nodo.id})` : (S.cat.nodos.find((n) => n.id === o)?.nombre || o) + ` · ${o}`;
  const css = () => { if (document.getElementById('dg-css')) return; const st = document.createElement('style'); st.id = 'dg-css';
    st.textContent = `.dg-bar{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:0 0 10px}.dg-bar .esp{flex:1}.dg-bar .activo{background:var(--az3,#1e88e5);color:#fff}
    .dg-info{background:#e8f1fd;border:1px solid #cfe0f7;border-radius:10px;padding:8px 12px;font-size:13px;margin-bottom:12px}
    .dg-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}.dg-c{background:#fff;border-radius:14px;box-shadow:0 1px 4px #0001;padding:12px 14px;display:flex;flex-direction:column;min-width:0}
    .dg-c.t2{grid-column:span 2}.dg-c.t3{grid-column:span 3}.dg-c.arr{opacity:.5}.dg-ch{display:flex;gap:8px;align-items:flex-start}.dg-ch .asa{cursor:grab;color:#90a4ae;user-select:none}
    .dg-ch .tt{flex:1;min-width:0}.dg-ch b{display:block;font-size:15px}.dg-ch small{color:#607d8b}.dg-ch button{border:0;background:none;cursor:pointer;color:#78909c;font-size:16px;padding:2px 5px}
    .dg-cb{flex:1;margin-top:6px;min-height:120px}.dg-cb .graf svg,.dg-prev .graf svg{max-height:270px;width:100%;display:block;margin:auto}#aC .graf svg{max-height:440px}.dg-pie{display:flex;gap:6px;flex-wrap:wrap;font-size:12px;color:#607d8b;margin-top:6px;align-items:center}.dg-pie .esp{flex:1}
    .dg-or{border-radius:20px;padding:1px 8px;background:#e0f2f1;color:#00695c}.dg-or.mal{background:#fdecea;color:#b71c1c}.dg-or.esp2{background:#fff3e0;color:#e65100}
    .dg-menu{position:absolute;background:#fff;border-radius:10px;box-shadow:0 4px 16px #0003;z-index:50;padding:4px;min-width:200px}.dg-menu button{display:block;width:100%;text-align:left;border:0;background:none;padding:7px 10px;cursor:pointer;border-radius:6px}.dg-menu button:hover{background:#eef4fb}
    .dg-tab{width:100%;border-collapse:collapse;font-size:13px}.dg-tab td,.dg-tab th{padding:4px 6px;border-bottom:1px solid #eceff1;text-align:right}.dg-tab td:first-child,.dg-tab th:first-child{text-align:left}
    .dg-org{display:flex;flex-wrap:wrap;gap:4px 14px}.dg-prev{border:1px dashed #cfd8dc;border-radius:12px;padding:10px;margin-top:10px}
    @media (max-width:900px){.dg-grid{grid-template-columns:1fr}.dg-c.t2,.dg-c.t3{grid-column:auto}}
    @media print{.dg-bar,.dg-ch button,.dg-ch .asa,.barra,.menu,.lateral,header,nav{display:none!important}.dg-c{break-inside:avoid;box-shadow:none;border:1px solid #ddd}}`; document.head.appendChild(st); };

  /** Dibuja una serie en el tipo elegido. */
  function dibujar(s, tipo, alto) {
    if (s.origenes?.length && !s.series.length) return '';
    if (tipo === 'tabla') return `<div style="overflow:auto"><table class="dg-tab"><tr><th></th>${s.series.map((x) => `<th>${h(x.n)}</th>`).join('')}</tr>${s.x.map((e, i) => `<tr><td>${h(e)}</td>${s.series.map((x) => `<td>${num(x.v[i], s.unidad)}</td>`).join('')}</tr>`).join('')}</table></div>`;
    let g = TIPO_G[tipo] || 'columnas';
    if ((g === 'barras' || g === 'torta') && s.series.length > 1) g = 'columnas';
    return grafico({ tipo: g, etiquetas: s.x, series: s.series.map((x) => ({ n: x.n, valores: x.v })), fmt: (v) => num(v, s.unidad), alto: alto || 220, titulo: s.titulo, leyenda: s.series.length > 1 });
  }
  const pieOrigen = (s) => (s.origenes || []).map((o) => o.error ? `<span class="dg-or mal" title="${h(o.error)}">${h(o.nombre)}: ${h(o.error.length > 70 ? o.error.slice(0, 68) + '…' : o.error)}</span>`
    : `<span class="dg-or ${o.pendiente ? 'esp2' : ''}" title="Leído ${h(hace(o.actualizado))}${o.aviso ? ' · ' + h(o.aviso) : ''}">${h(o.nombre)}${o.origen !== 'local' ? ' · ' + h(hace(o.actualizado)) : ''}${o.pendiente ? ' · esperando respuesta' : ''}</span>`).join('');
  async function serie(it, nuevo) {
    const k = [it.ind, it.meses, (it.origen || ['local']).join(',')].join('|');
    if (!nuevo && S.memo[k] && Date.now() - S.memo[k].t < 120000) return S.memo[k].s;
    const s = (await api('GET', `${M}/serie?${new URLSearchParams({ ind: it.ind, meses: it.meses, origen: (it.origen || ['local']).join(',') })}`)).serie;
    S.memo[k] = { s, t: Date.now() }; return s;
  }
  /** Llena una tarjeta; si algún nodo todavía no respondió (hub), vuelve a mirar unas veces. */
  async function llenar(card, it, intento = 0) {
    const b = card.querySelector('.dg-cb'), sub = card.querySelector('.tt small'), pie = card.querySelector('.dg-pie .or');
    try { const s = await serie(it, intento > 0); card._s = s;
      sub.textContent = s.sub || ''; b.innerHTML = dibujar(s, it.tipo) || '<p class="mini">Sin datos de ese origen todavía.</p>'; pie.innerHTML = pieOrigen(s);
      if (s.origenes.some((o) => o.pendiente) && intento < 8 && document.body.contains(card)) setTimeout(() => llenar(card, it, intento + 1), 6000 + intento * 2000); }
    catch (e) { b.innerHTML = `<div class="aviso mal">${h(e.message)}</div>`; }
  }
  function tarjeta(it, i, propio) {
    const d = document.createElement('div'); d.className = `dg-c t${it.tam || 1}`; d.dataset.i = i;
    d.innerHTML = `<div class="dg-ch">${propio ? '<span class="asa" title="Arrastrá para mover" draggable="true">⠿</span>' : ''}<div class="tt"><b>${h(it.titulo || ind(it.ind).titulo)}</b><small></small></div>
      <button data-a="ampliar" title="Ampliar">⤢</button>${propio ? '<button data-a="editar" title="Editar">✎</button><button data-a="menu" title="Más">⋮</button>' : '<button data-a="csv" title="Bajar CSV">⇩</button>'}</div>
      <div class="dg-cb"><p class="mini">Cargando…</p></div><div class="dg-pie"><span>${h(ind(it.ind).desc)}</span><span class="esp"></span><span class="or"></span></div>`;
    llenar(d, it); return d;
  }

  // ---------------------------------------------------------------- editor de un gráfico (agregar o editar), con vista previa
  function editor(it, alGuardar) {
    const c = S.cat, x = { ind: 'ord_realizadas', meses: 12, tipo: '', tam: 1, titulo: '', origen: ['local'], inicio: false, ...(it || {}) };
    const grupos = [...new Set(c.indicadores.map((i) => i.grupo))];
    const p = panel(it ? 'Editar gráfico' : 'Agregar gráfico', `<div class="fgrid">
      <div class="fcampo" style="grid-column:span 12"><label>Dato</label><select id="eI">${grupos.map((g) => `<optgroup label="${h(g)}">${c.indicadores.filter((i) => i.grupo === g).map((i) => `<option value="${i.id}" ${i.id === x.ind ? 'selected' : ''}>${h(i.titulo)}</option>`).join('')}</optgroup>`).join('')}</select><small class="mini" id="eD"></small></div>
      <div class="fcampo" style="grid-column:span 4"><label>Período</label><select id="eM">${c.meses.map((m) => `<option value="${m}" ${+m === +x.meses ? 'selected' : ''}>Últimos ${m} meses</option>`).join('')}</select></div>
      <div class="fcampo" style="grid-column:span 4"><label>Tipo de gráfico</label><select id="eT">${Object.entries(c.tipos).map(([k, t]) => `<option value="${k}">${h(t)}</option>`).join('')}</select></div>
      <div class="fcampo" style="grid-column:span 4"><label>Tamaño</label><select id="eZ">${Object.entries(TAM).map(([k, t]) => `<option value="${k}" ${+k === +x.tam ? 'selected' : ''}>${t}</option>`).join('')}</select></div>
      <div class="fcampo" style="grid-column:span 12"><label>Título (opcional)</label><input id="eN" maxlength="80" value="${h(x.titulo)}" placeholder="El del dato"></div>
      ${c.auditor ? `<div class="fcampo" style="grid-column:span 12"><label>Origen de los datos <span class="mini" style="font-weight:400">(auditor central: marcá varios nodos para compararlos en el mismo gráfico)</span></label>
        <div class="dg-org" id="eO">${['local', ...c.nodos.map((n) => n.id)].map((o) => `<label><input type="checkbox" value="${h(o)}" ${x.origen.includes(o) ? 'checked' : ''}> ${h(nomOrigen(o))}</label>`).join('')}</div>
        ${c.nodos.length ? '' : '<small class="mini">Este nodo no tiene vínculos activos en la colmena.</small>'}</div>` : ''}
      <div class="fcampo" style="grid-column:span 12"><label><input type="checkbox" id="eH" ${x.inicio ? 'checked' : ''}> Mostrarlo también en el inicio (hasta 4)</label></div></div>
      <div class="dg-prev"><b class="mini">Vista previa</b><div id="eP"></div></div><div class="acciones"><button class="b" id="eG">${it ? 'Guardar' : 'Agregar al tablero'}</button></div><div id="eMsg"></div>`);
    const $ = (s) => p.querySelector(s);
    const leer = () => ({ ind: $('#eI').value, meses: +$('#eM').value, tipo: $('#eT').value, tam: +$('#eZ').value, titulo: $('#eN').value.trim(), inicio: $('#eH').checked,
      origen: c.auditor ? [...p.querySelectorAll('#eO input:checked')].map((i) => i.value) : ['local'] });
    let tp = x.tipo || ind(x.ind).tipo, tmr;
    const prev = async () => { const y = leer(); const I = ind(y.ind); $('#eD').textContent = I.desc; $('#eM').disabled = !I.mensual;
      if (!y.origen.length) { $('#eP').innerHTML = '<p class="mini">Elegí al menos un origen.</p>'; return; }
      $('#eP').innerHTML = '<p class="mini">Cargando…</p>';
      try { const s = await serie(y); $('#eP').innerHTML = (dibujar(s, y.tipo, 200) || '<p class="mini">Sin datos de ese origen todavía.</p>') + `<div class="dg-pie">${h(s.sub)}<span class="esp"></span>${pieOrigen(s)}</div>`; }
      catch (e) { aviso($('#eP'), 'mal', e.message); } };
    $('#eT').value = tp;
    $('#eI').onchange = () => { $('#eT').value = ind($('#eI').value).tipo; prev(); };
    p.querySelectorAll('select,input').forEach((e) => { if (e.id !== 'eI') e.addEventListener('change', () => { clearTimeout(tmr); tmr = setTimeout(prev, 150); }); });
    $('#eG').onclick = async () => { const y = leer(); if (!y.origen.length) return aviso($('#eMsg'), 'mal', 'Elegí al menos un origen');
      try { await alGuardar(y); cerrar(); } catch (e) { aviso($('#eMsg'), 'mal', e.message); } };
    prev();
  }

  // ---------------------------------------------------------------- red de nodos (auditor central)
  async function verRed(c, renovar) {
    c.innerHTML = '<div class="tarjeta"><p class="mini">Consultando los nodos de la colmena…</p></div>';
    try { const l = (await api('GET', `${M}/red${renovar ? '?renovar=1' : ''}`)).nodos;
      const k = (f, c2) => (f.kpi ? c2(f.kpi) : '—');
      c.innerHTML = `<div class="tarjeta"><h2>Red de nodos <small class="mini">· auditoría central · últimos 12 meses cerrados</small></h2>
        <p class="mini">Indicadores agregados (sin textos ni personas) que cada nodo devuelve con el rol que le dio a este. Cada consulta queda en el diario firmado. Lo que llega por el hub puede tardar: se muestra lo último recibido, con su hora.</p>
        ${kpis([{ t: 'Nodos', n: l.length, sub: 'este y los vinculados', icono: 'colmena', color: '#00897b' }, { t: 'Abiertas hoy', n: l.reduce((a, f) => a + (f.kpi?.abiertas || 0), 0), sub: 'en toda la red', icono: 'reloj', color: '#fb8c00' },
          { t: 'Realizadas', n: l.reduce((a, f) => a + (f.kpi?.realizadas_12 || 0), 0), sub: '12 meses, toda la red', icono: 'ok', color: '#43a047' }, { t: 'Sin respuesta', n: l.filter((f) => !f.kpi).length, sub: 'nodos', icono: 'alarmas', color: '#c62828' }])}
        <div style="overflow:auto"><table class="dg-tab"><tr><th>Nodo</th><th>Abiertas hoy</th><th>Urgentes</th><th>Ingresadas*</th><th>Realizadas*</th><th>Backlog*</th><th>Realizadas 12 m</th><th>% preventivo</th><th>Días para cerrar</th><th>Activos</th><th>Lugares</th><th style="text-align:left">Datos</th></tr>
        ${l.map((f) => `<tr><td><b>${h(f.nombre)}</b><br><small class="mini">${h(f.id === 'local' ? 'este nodo' : f.id + (f.via ? ' · ' + f.via : '') + (f.ultimo_contacto ? ' · contacto ' + hace(f.ultimo_contacto) : ''))}</small></td>
          <td>${k(f, (x) => num(x.abiertas))}</td><td>${k(f, (x) => num(x.urgentes))}</td><td>${k(f, (x) => num(x.ingresadas_mes))}</td><td>${k(f, (x) => num(x.realizadas_mes))}</td><td>${k(f, (x) => num(x.backlog))}</td>
          <td>${k(f, (x) => num(x.realizadas_12))}</td><td>${k(f, (x) => num(x.pct_prev, '%'))}</td><td>${k(f, (x) => num(x.dias_cierre))}</td><td>${k(f, (x) => num(x.activos))}</td><td>${k(f, (x) => num(x.lugares))}</td>
          <td style="text-align:left">${f.error ? `<span class="dg-or mal">${h(f.error)}</span>` : `<span class="dg-or ${f.pendiente ? 'esp2' : ''}">${h(hace(f.actualizado))}${f.pendiente ? ' · esperando' : ''}</span>`}</td></tr>`).join('')}</table></div>
        <p class="mini">* del último mes cerrado${l.find((f) => f.kpi)?.kpi.mes ? ' (' + h(l.find((f) => f.kpi).kpi.mes) + ')' : ''}.</p>
        <div class="acciones"><button class="b sec" id="rR">Volver a consultar todos</button> <button class="b" id="rG">Agregar un gráfico que compare los nodos</button></div></div>`;
      c.querySelector('#rR').onclick = () => verRed(c, true);
      c.querySelector('#rG').onclick = () => { const t = S.tabs.find((x) => x.propio && x.id === S.actual) || S.tabs.find((x) => x.propio);
        editor({ ind: 'ord_realizadas', meses: 12, tipo: 'lineas', tam: 2, origen: l.filter((f) => !f.error || f.kpi).map((f) => f.id) }, async (y) => { await guardarItems(t, [...t.items, y]); S.vista = 'tab'; S.actual = t.id; Nucleo.ir('dash_graficas'); }); };
      if (l.some((f) => f.pendiente)) setTimeout(() => { if (S.vista === 'red' && document.body.contains(c)) verRed(c); }, 8000);
    } catch (e) { aviso(c, 'mal', e.message); }
  }

  async function guardarItems(t, items) { const r = (await api('PUT', `${M}/tableros/${t.id}`, { items })).tablero; Object.assign(t, r); return r; }

  Nucleo.pestana({ id: 'dash_graficas', titulo: 'Dash-gráficas', orden: 58, cap: 'dash_graficas.ver', grupo: 'adm', icono: 'reportes',
    desc: 'Tus tableros de gráficos; el auditor central compara nodos de la colmena', render: async function pintar(el) {
      css(); S.cat = S.cat || await api('GET', `${M}/catalogo`); S.tabs = (await api('GET', `${M}/tableros`)).tableros;
      if (!S.tabs.find((t) => t.id === S.actual)) S.actual = S.tabs[0]?.id;
      const t = S.tabs.find((x) => x.id === S.actual);
      el.innerHTML = `<div class="dg-bar">${S.tabs.map((x) => `<button class="b sec ${S.vista === 'tab' && x.id === S.actual ? 'activo' : ''}" data-t="${x.id}">${h(x.nombre)}${x.propio ? '' : ' <small>(de ' + h(x.de) + ')</small>'}</button>`).join('')}
          <button class="b sec" id="dN">＋ Nuevo tablero</button>${S.cat.auditor ? `<button class="b sec ${S.vista === 'red' ? 'activo' : ''}" id="dR">Red de nodos</button>` : ''}<span class="esp"></span>
          ${S.vista === 'tab' && t?.propio ? '<button class="b" id="dA">＋ Agregar gráfico</button>' : ''}<button class="b sec" id="dF" title="Volver a leer los datos">↻</button></div>
        ${S.vista === 'tab' && t ? `<div class="dg-bar">${t.propio ? `<button class="b sec" data-x="ren">Renombrar</button><button class="b sec" data-x="dup">Duplicar</button>${S.cat.compartir ? '<button class="b sec" data-x="comp">Compartir</button>' : ''}<button class="b sec" data-x="imp">Imprimir</button><button class="b sec" data-x="bor" style="color:#c62828">Borrar tablero</button>`
          : '<button class="b sec" data-x="dup">Copiar a mis tableros</button><button class="b sec" data-x="imp">Imprimir</button>'}</div>
        <div class="dg-info">Tus datos: <b>${h(nomOrigen('local'))}</b>${S.cat.auditor ? ' · como <b>auditor central</b> podés elegir otros nodos de la colmena como origen de cada gráfico, o compararlos.' : '.'}${t.roles.length ? ` · Compartido con: ${t.roles.map((r) => h(S.cat.roles[r] || r)).join(', ')}.` : ''}</div>
        <div class="dg-grid" id="dG"></div><div id="dMsg"></div>` : '<div id="dRed"></div>'}`;
      el.querySelectorAll('[data-t]').forEach((b) => b.onclick = () => { S.vista = 'tab'; S.actual = +b.dataset.t; pintar(el); });
      el.querySelector('#dN').onclick = async () => { const n = prompt('Nombre del tablero nuevo', 'Tablero nuevo'); if (!n) return; const r = (await api('POST', `${M}/tableros`, { nombre: n, items: [] })).tablero; S.vista = 'tab'; S.actual = r.id; pintar(el); };
      if (el.querySelector('#dR')) el.querySelector('#dR').onclick = () => { S.vista = 'red'; pintar(el); };
      el.querySelector('#dF').onclick = () => { S.memo = {}; S.cat = null; pintar(el); };
      if (S.vista === 'red') return verRed(el.querySelector('#dRed'));
      if (!t) return;
      const G = el.querySelector('#dG'), msg = el.querySelector('#dMsg');
      const guardar = async (items) => { try { await guardarItems(t, items); pintar(el); } catch (e) { aviso(msg, 'mal', e.message); } };
      if (el.querySelector('#dA')) el.querySelector('#dA').onclick = () => editor(null, async (y) => { await guardarItems(t, [...t.items, y]); pintar(el); });
      el.querySelectorAll('[data-x]').forEach((b) => b.onclick = async () => {
        try { const x = b.dataset.x;
          if (x === 'ren') { const n = prompt('Nombre del tablero', t.nombre); if (n) { await api('PUT', `${M}/tableros/${t.id}`, { nombre: n }); pintar(el); } }
          if (x === 'dup') { const r = (await api('POST', `${M}/tableros/${t.id}/duplicar`)).tablero; S.actual = r.id; pintar(el); }
          if (x === 'imp') window.print();
          if (x === 'bor' && confirm(`¿Borrar el tablero «${t.nombre}»?`)) { await api('DELETE', `${M}/tableros/${t.id}`); S.actual = null; pintar(el); }
          if (x === 'comp') { const p = panel('Compartir el tablero', `<p class="mini">Lo ven en solo lectura las personas con estos roles (pueden copiarlo a sus tableros). Los gráficos con datos de otros nodos solo los ve un auditor central.</p>
              <div class="dg-org">${Object.entries(S.cat.roles).map(([k, v]) => `<label><input type="checkbox" value="${k}" ${t.roles.includes(k) ? 'checked' : ''}> ${h(v)}</label>`).join('')}</div><div class="acciones"><button class="b" id="cG">Guardar</button></div><div id="cM"></div>`);
            p.querySelector('#cG').onclick = async () => { try { await api('PUT', `${M}/tableros/${t.id}`, { roles: [...p.querySelectorAll('input:checked')].map((i) => i.value) }); cerrar(); pintar(el); } catch (e) { aviso(p.querySelector('#cM'), 'mal', e.message); } }; }
        } catch (e) { aviso(msg, 'mal', e.message); } });
      if (!t.items.length) G.innerHTML = `<div class="tarjeta" style="grid-column:1/-1"><p class="mini">${t.propio ? 'Este tablero está vacío: tocá «＋ Agregar gráfico».' : 'Este tablero no tiene gráficos que puedas ver.'}</p></div>`;
      t.items.forEach((it, i) => G.appendChild(tarjeta(it, i, t.propio)));
      // acciones de cada tarjeta
      G.onclick = (e) => { const b = e.target.closest('button[data-a]'); if (!b) return; const card = b.closest('.dg-c'), i = +card.dataset.i, it = t.items[i];
        if (b.dataset.a === 'ampliar') { const p = panel(it.titulo || ind(it.ind).titulo, `<div id="aC"></div>`); const s = card._s; p.querySelector('#aC').innerHTML = s ? dibujar(s, it.tipo, 380) + `<p class="mini">${h(s.sub)} · ${h(s.desc)}</p><div class="dg-pie">${pieOrigen(s)}</div>` + dibujar(s, 'tabla') : '<p class="mini">Cargando…</p>'; }
        if (b.dataset.a === 'csv' && card._s) { const s = card._s; csv(it.titulo || s.titulo, [{ t: s.mensual ? 'Mes' : 'Categoría', v: (r) => r.x }, ...s.series.map((x, j) => ({ t: x.n, v: (r) => r.v[j] }))], s.x.map((x, k) => ({ x, v: s.series.map((y) => y.v[k]) }))); }
        if (b.dataset.a === 'editar') editor(it, async (y) => { const l = [...t.items]; l[i] = y; await guardar(l); });
        if (b.dataset.a === 'menu') { document.querySelector('.dg-menu')?.remove(); const m = document.createElement('div'); m.className = 'dg-menu'; const r = b.getBoundingClientRect();
          m.style.top = (r.bottom + window.scrollY) + 'px'; m.style.left = Math.max(8, r.right - 210 + window.scrollX) + 'px';
          m.innerHTML = `<button data-m="antes" ${i ? '' : 'disabled'}>← Mover antes</button><button data-m="despues" ${i < t.items.length - 1 ? '' : 'disabled'}>Mover después →</button>
            <button data-m="tam">Tamaño: ${TAM[it.tam || 1]} → ${TAM[(it.tam || 1) % 3 + 1]}</button><button data-m="inicio">${it.inicio ? '✓ ' : ''}En el inicio</button><button data-m="csv">Bajar CSV</button><button data-m="quitar" style="color:#c62828">Quitar del tablero</button>`;
          document.body.appendChild(m); setTimeout(() => document.addEventListener('click', () => m.remove(), { once: true }), 0);
          m.onclick = (ev) => { const a = ev.target.dataset.m; if (!a) return; const l = [...t.items];
            if (a === 'antes') [l[i - 1], l[i]] = [l[i], l[i - 1]]; if (a === 'despues') [l[i + 1], l[i]] = [l[i], l[i + 1]];
            if (a === 'tam') l[i] = { ...it, tam: (it.tam || 1) % 3 + 1 }; if (a === 'inicio') l[i] = { ...it, inicio: !it.inicio };
            if (a === 'csv') { card.querySelector('[data-a="ampliar"]'); const s = card._s; if (s) csv(it.titulo || s.titulo, [{ t: s.mensual ? 'Mes' : 'Categoría', v: (r) => r.x }, ...s.series.map((x, j) => ({ t: x.n, v: (r) => r.v[j] }))], s.x.map((x, k) => ({ x, v: s.series.map((y) => y.v[k]) }))); return; }
            if (a === 'quitar' && !confirm('¿Quitar este gráfico del tablero?')) return; if (a === 'quitar') l.splice(i, 1);
            guardar(l); }; } };
      // arrastrar para mover
      if (t.propio) { let de = null;
        G.querySelectorAll('.asa').forEach((a) => { a.ondragstart = (e) => { de = +a.closest('.dg-c').dataset.i; a.closest('.dg-c').classList.add('arr'); e.dataTransfer.effectAllowed = 'move'; }; a.ondragend = () => a.closest('.dg-c')?.classList.remove('arr'); });
        G.querySelectorAll('.dg-c').forEach((c) => { c.ondragover = (e) => { if (de !== null) e.preventDefault(); };
          c.ondrop = (e) => { e.preventDefault(); const a = +c.dataset.i; if (de === null || a === de) return; const l = [...t.items]; const [x] = l.splice(de, 1); l.splice(a, 0, x); de = null; guardar(l); }; }); }
    } });

  // ---------------------------------------------------------------- en el inicio: los gráficos marcados (hasta 4)
  Nucleo.tablero(async (el) => {
    if (!puede('dash_graficas.ver')) { el.remove(); return; }
    css(); S.cat = S.cat || await api('GET', `${M}/catalogo`);
    const l = (await api('GET', `${M}/inicio`)).items; if (!l.length) { el.remove(); return; }
    el.innerHTML = '<div class="dg-grid"></div>'; const G = el.firstChild;
    l.forEach((it, i) => { const c = tarjeta({ ...it, tam: 1 }, i, false); c.querySelectorAll('.dg-ch button').forEach((b) => b.remove()); G.appendChild(c); });
    Nucleo.principalMini?.(G, 'dash');   // 1.8.1 (parte 12): flotando, 2 a 4 gráficos van como «principal + miniaturas» (como el sistema anterior)
  }, { id: 'dash_graficas.inicio', titulo: 'Dash-gráficas' });
})();
