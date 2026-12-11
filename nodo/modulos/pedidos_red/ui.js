// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Módulo pedidos_red · 1.1.0: pedir un trabajo a otro nodo de la colmena y seguir su estado. 1.1.0: el equipo, la instalación o el lugar
// se elige de la lista del otro nodo (buscador por cualquier palabra, filtro por lugar y por clase) o se busca en vivo; se pueden ver sus últimas órdenes.
(() => {
  const { h, fecha, aviso, tabla, api, puede, kpis } = Nucleo;
  const EST = { enviando: ['enviando…', 'gris'], 'en-cola': ['esperando camino', 'nar'], 'por-hub': ['en camino por el hub', 'nar'], error: ['no salió', 'rojo'], rechazado: ['rechazado por el otro nodo', 'rojo'],
    solicitada: ['solicitada', 'ama'], 'en-revision': ['en revisión', 'ama'], asignada: ['asignada', 'azul'], 'en-ejecucion': ['en ejecución', 'azul'], 'en-espera': ['en espera', 'nar'],
    finalizada: ['finalizada', 'verde'], cerrada: ['cerrada', 'verde'], rechazada: ['rechazada', 'rojo'], anulada: ['anulada', 'gris'] };
  const et = (e) => { const [t, c] = EST[e] || [e, 'gris']; return `<span class="et ${c}">${h(t)}</span>`; };
  const S = { par: '', elegido: null, res: [], lugar: '', tipo: '' };
  const CLASES = { '': 'Todo', lugar: 'Lugares', sistema: 'Instalaciones', 'equipo-medico': 'Equipos médicos', activo: 'Otros activos' };
  const hace = (t) => { if (!t) return ''; const m = Math.round((Date.now() - new Date(t.replace(' ', 'T')).getTime()) / 60000); return m < 2 ? 'recién' : m < 60 ? `hace ${m} min` : m < 1440 ? `hace ${Math.round(m / 60)} h` : `el ${fecha(t)}`; };

  Nucleo.pestana({ id: 'pedidos_red', titulo: 'Pedidos a otros nodos', orden: 82, cap: 'pedidos_red.ver', grupo: 'red', icono: 'colmena',
    desc: 'Pedir un trabajo a otra institución de la colmena y seguir su orden', render: async (el) => {
      const [n, l] = await Promise.all([api('GET', 'm/pedidos_red/nodos'), api('GET', 'm/pedidos_red/pedidos')]);
      const ped = puede('pedidos_red.pedir'); const P = l.pedidos;
      if (!S.par && n.nodos.length) S.par = n.nodos[0].par;
      const abiertos = P.filter((p) => !['finalizada', 'cerrada', 'rechazada', 'anulada', 'rechazado', 'error'].includes(p.estado)).length;
      el.innerHTML = `${ped ? `<div class="tarjeta"><h2>Pedir un trabajo a otro nodo</h2>
        ${n.nodos.length ? `<p class="mini">El pedido se crea en el Servidor PIM del otro nodo, que le da su número de orden y lo asigna. Para poder pedir, el otro nodo tiene que haberle dado a este el rol <b>SO</b> (solicitante) en Colmena.</p>
          <div class="fgrid prfil"><div class="fcampo"><label>Nodo</label><select id="prN">${n.nodos.map((x) => `<option value="${h(x.par)}" ${x.par === S.par ? 'selected' : ''}>${h(x.nombre || x.par)} · ${h(x.par)}</option>`).join('')}</select></div></div>
          <div id="prCat" class="mini"></div>
          <h3 class="prpaso">1 · ¿Dónde o sobre qué equipo? <small class="mini">Escribí cualquier parte del nombre, del código o del lugar (por ejemplo «autoclave»). El trabajo se escribe en el paso 2.</small></h3>
          <div class="fgrid prfil"><div class="fcampo" style="flex:2 1 280px"><label>Buscar</label><input id="prQ" placeholder="Ej.: autoclave, quirófano 2, GAS-001" autocomplete="off"></div>
            <div class="fcampo"><label>Lugar</label><div class="fbus"><input placeholder="Todos los lugares"></div><select id="prL"><option value="">Todos los lugares</option></select></div></div>
          <div class="chips prcl" id="prT">${Object.entries(CLASES).map(([k, t]) => `<button type="button" data-t="${k}" class="b sec ${S.tipo === k ? 'activo' : ''}">${t}</button>`).join('')}</div>
          <div class="acciones"><button class="b sec" id="prB" title="Busca en el otro nodo ahora, sin usar la lista guardada">Buscar en vivo en ese nodo</button></div><div id="prR"></div>
          <div id="prF" hidden><div class="fgrid prfil"><div class="fcampo" style="flex-basis:100%"><label>2 · Trabajo a pedir</label><textarea id="prD" maxlength="2000" placeholder="Qué hay que hacer, dónde y cualquier dato útil"></textarea></div>
            <div class="fcampo"><label>Prioridad</label><select id="prP">${Object.entries(n.prioridades).map(([k, v]) => `<option value="${k}">${h(v)}</option>`).join('')}</select></div></div>
            <div class="acciones"><button class="b" id="prE">Enviar el pedido</button></div></div><div id="prM"></div>`
          : '<p class="mini">Este nodo no tiene vínculos activos en la colmena. Se arman en Colmena › «Pedir un vínculo».</p>'}</div>` : ''}
        <div class="tarjeta"><h2>Pedidos hechos <small class="mini">· ${P.length}</small></h2>
          ${kpis([{ t: 'Abiertos', n: abiertos, icono: 'reloj', color: '#1e88e5' }, { t: 'Finalizados', n: P.filter((p) => ['finalizada', 'cerrada'].includes(p.estado)).length, icono: 'ok', color: '#2e7d32' },
            { t: 'Con problema', n: P.filter((p) => ['rechazado', 'error', 'rechazada'].includes(p.estado)).length, icono: 'alarmas', color: '#c62828' }])}
          <div class="acciones"><button class="b sec" id="prA">Actualizar los estados</button></div><div id="prAM"></div>
          ${tabla([{ t: 'Orden', html: true, v: (p) => p.numero ? `<b>${h(p.numero)}</b>` : '<span class="mini">sin número todavía</span>' }, { t: 'Nodo', v: (p) => p.par_nombre || p.par },
            { t: 'Equipo o lugar', v: (p) => [p.activo_nombre, p.activo_codigo].filter(Boolean).join(' · ') || p.activo_ref }, { t: 'Pedido', v: (p) => p.detalle.length > 90 ? p.detalle.slice(0, 90) + '…' : p.detalle },
            { t: 'Estado', html: true, v: (p) => et(p.estado) + (p.motivo ? `<br><small class="mini">${h(p.motivo)}</small>` : '') + (p.error ? `<br><small class="mini">${h(p.error)}</small>` : '') },
            { t: 'Responsable', v: (p) => p.responsable || '' }, { t: 'Pedido el', v: (p) => `${fecha(p.creado)} · ${p.creado_por}` }, { t: 'Consultado', v: (p) => p.consultado ? fecha(p.consultado) : '' }], P,
            async (p) => { const m = el.querySelector('#prAM'); try { aviso(m, 'info', `Consultando la orden en ${p.par_nombre || p.par}…`); const x = (await api('POST', `m/pedidos_red/pedidos/${p.id}/actualizar`)).pedido; aviso(m, 'ok', `${x.numero || 'Sin número'}: ${(EST[x.estado] || [x.estado])[0]}.`); setTimeout(() => Nucleo.ir('pedidos_red'), 900); } catch (e) { aviso(m, 'mal', e.message); } })}
          <p class="mini">Tocá un pedido para consultar su estado ahora. El nodo los consulta solo cada 10 minutos mientras estén abiertos.</p></div>`;
      if (!document.getElementById('pr-css')) { const st = document.createElement('style'); st.id = 'pr-css'; st.textContent = '.prfil{display:flex;flex-wrap:wrap;gap:4px 12px}.prfil .fcampo{flex:1 1 220px;min-width:0}.prfil .fcampo input,.prfil .fcampo select,.prfil .fcampo textarea{width:100%}.prfil textarea{min-height:90px}.prres .clic{cursor:pointer}.prpaso{font-size:.95rem;margin:14px 0 4px}.prpaso small{display:block;font-weight:400}.prcl{display:flex;flex-wrap:wrap;gap:6px;margin:6px 0}.prcl .activo{background:var(--az3,#1e88e5);color:#fff}#prCat{margin:6px 0}'; document.head.appendChild(st); }
      el.querySelector('#prA').onclick = async () => { const m = el.querySelector('#prAM'); aviso(m, 'info', 'Consultando…'); let ok = 0;
        for (const p of P.filter((x) => !['finalizada', 'cerrada', 'rechazada', 'anulada', 'rechazado', 'error'].includes(x.estado))) { try { await api('POST', `m/pedidos_red/pedidos/${p.id}/actualizar`); ok++; } catch (x) { /* sigue con los demás */ } }
        aviso(m, 'ok', `${ok} pedidos consultados.`); setTimeout(() => Nucleo.ir('pedidos_red'), 700); };
      if (!ped || !n.nodos.length) return;
      const q = el.querySelector('#prQ'), selL = el.querySelector('#prL'), r = el.querySelector('#prR'), cat = el.querySelector('#prCat');
      let CAT = null, tmr = null, nPed = 0;
      const pintarCat = (c) => { CAT = c;
        cat.innerHTML = c.estado === 'listo' || (c.elementos && c.estado !== 'bajando') ? `Lista de ese nodo: <b>${c.elementos.toLocaleString('es-AR')}</b> lugares, instalaciones y equipos (${c.lugares} lugares) · actualizada ${hace(c.actualizado)} <button class="b sec mini" id="prC">Actualizar la lista</button>${c.estado === 'error' ? `<div class="aviso mal">La última actualización falló: ${h(c.error || '')}</div>` : ''}`
          : c.estado === 'bajando' ? `Trayendo la lista de ese nodo… ${c.bajados != null ? c.bajados.toLocaleString('es-AR') + (c.total ? ' de ' + c.total.toLocaleString('es-AR') : '') : ''} <button class="b sec mini" id="prC" data-seguir="1">Seguir</button>`
          : `${c.estado === 'error' ? `<div class="aviso mal">No se pudo traer la lista: ${h(c.error || '')}</div>` : 'Todavía no se trajo la lista de equipos y lugares de ese nodo.'} <button class="b mini" id="prC">Traer la lista</button>`;
        const b = cat.querySelector('#prC'); if (b) b.onclick = () => traerCat(!!b.dataset.seguir); };
      const traerCat = async (seguir) => { aviso(cat, 'info', 'Trayendo la lista del otro nodo (por el hub puede tardar un poco)…');
        try { pintarCat((await api('POST', 'm/pedidos_red/catalogo/actualizar', { par: S.par, seguir })).catalogo); await lugares(); buscarLista(); if (CAT.estado === 'bajando') setTimeout(() => S.par && traerCat(true), 4000); }
        catch (e) { aviso(cat, 'mal', e.message); } };
      const lugares = async () => { const l = (await api('GET', `m/pedidos_red/lugares?par=${encodeURIComponent(S.par)}`)).lugares;
        selL.innerHTML = '<option value="">Todos los lugares</option>' + l.map((x) => `<option value="${h(x.ref)}" data-r="${h([x.codigo, x.dentro_de].filter(Boolean).join(' '))}" ${x.ref === S.lugar ? 'selected' : ''}>${h(x.nombre)}${x.dentro_de ? ' · ' + h(x.dentro_de) : ''} (${x.equipos})</option>`).join('');
        Nucleo.combo(selL, selL.parentElement.querySelector('.fbus input')); };
      const elegir = (x) => { S.elegido = x;
        r.innerHTML = `<div class="aviso ok">Elegido: <b>${h(x.nombre)}</b>${x.codigo ? ' · ' + h(x.codigo) : ''} <span class="mini">(${h(x.clase || '')}${x.lugar ? ' · ' + h(x.lugar) : ''})</span>
          <button class="b sec" id="prX" style="margin-left:8px">Cambiar</button> <button class="b sec" id="prH">Ver sus últimas órdenes</button></div><div id="prHo"></div>`;
        el.querySelector('#prX').onclick = () => { S.elegido = null; el.querySelector('#prF').hidden = true; buscarLista(); };
        el.querySelector('#prH').onclick = async () => { const o = el.querySelector('#prHo'); aviso(o, 'info', 'Consultando en el otro nodo…');
          try { const l = (await api('GET', `m/pedidos_red/historial?par=${encodeURIComponent(S.par)}&ref=${encodeURIComponent(x.ref)}`)).ordenes;
            o.innerHTML = l.length ? tabla([{ t: 'Orden', v: (z) => z.numero }, { t: 'Estado', html: true, v: (z) => et(z.estado) }, { t: 'Qué', v: (z) => z.que }, { t: 'Responsable', v: (z) => z.responsable }, { t: 'Creada', v: (z) => z.creada ? fecha(z.creada) : '' }], l)
              : '<p class="mini">Ese nodo no tiene órdenes de ese equipo o lugar (o no se las muestra a este nodo).</p>'; } catch (e) { aviso(o, 'mal', e.message); } };
        el.querySelector('#prF').hidden = false; el.querySelector('#prD').focus(); };
      const mostrar = (l, extra) => { S.res = l;
        r.innerHTML = l.length ? `<div class="prres">${tabla([{ t: 'Nombre', v: (x) => x.nombre }, { t: 'Código', v: (x) => x.codigo || '' }, { t: 'Clase', v: (x) => x.clase }, { t: 'Lugar', v: (x) => x.lugar || '' }], l, elegir)}</div><p class="mini">${extra || ''}Tocá el que corresponde.</p>`
          : `<p class="mini">${extra || ''}No hay nada con esas palabras${S.lugar ? ' en ese lugar' : ''}. Probá con menos palabras o con otra (por ejemplo solo «autoclave»).</p>`; };
      const buscarLista = async () => { if (S.elegido) return; const mio = ++nPed;
        if (!CAT || !CAT.elementos) { r.innerHTML = q.value.trim().length >= 2 ? '<p class="mini">Sin la lista de ese nodo: tocá «Buscar en vivo en ese nodo» o traé la lista.</p>' : ''; return; }
        try { const j = await api('GET', `m/pedidos_red/catalogo?${new URLSearchParams({ par: S.par, q: q.value, lugar: S.lugar, tipo: S.tipo, limite: 80 })}`);
          if (mio !== nPed || S.elegido) return; pintarCat(j.catalogo);
          mostrar(j.resultados, j.parcial ? 'Ninguno tiene todas las palabras; estos tienen alguna (el trabajo se escribe en el paso 2). ' : j.coincidencias > j.resultados.length ? `Se ven ${j.resultados.length} de ${j.coincidencias.toLocaleString('es-AR')}: escribí algo más para achicar la lista. ` : `${j.coincidencias.toLocaleString('es-AR')} encontrados. `); }
        catch (e) { aviso(r, 'mal', e.message); } };
      const enVivo = async () => { S.elegido = null; el.querySelector('#prF').hidden = true; aviso(r, 'info', 'Buscando en el otro nodo…');
        try { mostrar((await api('GET', `m/pedidos_red/buscar?par=${encodeURIComponent(S.par)}&q=${encodeURIComponent(q.value.trim())}`)).resultados, 'Búsqueda en vivo. '); }
        catch (e) { aviso(r, 'mal', e.message); } };
      const cargarNodo = async () => { S.elegido = null; S.lugar = ''; el.querySelector('#prF').hidden = true; r.innerHTML = '';
        try { const j = await api('GET', `m/pedidos_red/catalogo?${new URLSearchParams({ par: S.par, limite: 1 })}`); pintarCat(j.catalogo);
          if (j.catalogo.elementos) { await lugares(); buscarLista(); } else if (j.catalogo.estado === 'vacio') traerCat(false); else if (j.catalogo.estado === 'bajando') setTimeout(() => traerCat(true), 3000); }
        catch (e) { aviso(cat, 'mal', e.message); } };
      el.querySelector('#prN').onchange = (e) => { S.par = e.target.value; cargarNodo(); };
      q.oninput = () => { S.elegido = null; el.querySelector('#prF').hidden = true; clearTimeout(tmr); tmr = setTimeout(buscarLista, 220); };
      q.onkeydown = (e) => { if (e.key === 'Enter') { e.preventDefault(); clearTimeout(tmr); CAT && CAT.elementos ? buscarLista() : enVivo(); } };
      selL.onchange = () => { S.lugar = selL.value; S.elegido = null; el.querySelector('#prF').hidden = true; buscarLista(); };
      el.querySelectorAll('#prT button').forEach((b) => b.onclick = () => { S.tipo = b.dataset.t; el.querySelectorAll('#prT button').forEach((x) => x.classList.toggle('activo', x === b)); S.elegido = null; el.querySelector('#prF').hidden = true; buscarLista(); });
      el.querySelector('#prB').onclick = enVivo;
      cargarNodo();
      el.querySelector('#prE').onclick = async () => { const m = el.querySelector('#prM'); const b = el.querySelector('#prE'); if (!S.elegido) return aviso(m, 'mal', 'Elegí primero el equipo o la instalación.');
        b.disabled = true; aviso(m, 'info', 'Enviando al otro nodo…');
        try { const x = (await api('POST', 'm/pedidos_red/pedidos', { par: S.par, activo: S.elegido.ref, activo_nombre: S.elegido.nombre, activo_codigo: S.elegido.codigo, detalle: el.querySelector('#prD').value, prioridad: el.querySelector('#prP').value })).pedido;
          aviso(m, x.estado === 'rechazado' || x.estado === 'error' ? 'mal' : 'ok', x.numero ? `Pedido creado en ${x.par_nombre || x.par}: orden ${x.numero} (${(EST[x.estado] || [x.estado])[0]}).` : x.error || `Pedido ${(EST[x.estado] || [x.estado])[0]}: el número llega cuando el otro nodo responda.`);
          if (x.estado !== 'rechazado' && x.estado !== 'error') setTimeout(() => Nucleo.ir('pedidos_red'), 1600); else b.disabled = false; }
        catch (e) { aviso(m, 'mal', e.message); b.disabled = false; } };
    } });
})();
