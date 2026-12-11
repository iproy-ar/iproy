// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Módulo reportes · «Auditoría» (todas las órdenes, filtros, calificación, impresión, CSV) y «Reporte de la empresa».
(() => {
  const { h, fecha, aviso, tabla, panel, api, puede, kpis, alClicKpi, csv, icono, seccion } = Nucleo;
  const COL = { solicitada: '', 'en-revision': 'ama', asignada: '', aceptada: '', lista: '', 'en-ejecucion': 'nar', 'en-espera': 'ama', finalizada: 'verde', conformada: 'verde', rechazada: 'gris', anulada: 'gris' };
  const PRI = { stat: 'rojo', asap: 'rojo', urgent: 'nar', routine: '' };
  /** 1.8.1: sin «datos.costos» el servidor no manda costos; acá se sacan sus columnas y gráficos. */
  const SC = () => !!(Nucleo.oculto && Nucleo.oculto('datos.costos'));
  const et = (x) => `<span class="et ${COL[x.estado] || ''}">${h(x.estado_t)}</span>`;
  const pri = (x) => x.prioridad ? `<span class="et ${PRI[x.prioridad] || ''}">${h(x.prioridad_t)}</span>` : '';
  const estr = (n) => n ? `<span class="estr" title="${n} de 5">${'★'.repeat(n)}${'☆'.repeat(5 - n)}</span>` : '<span class="estr vacia">☆☆☆☆☆</span>';
  const horas = (v) => v == null ? '—' : v >= 48 ? (v / 24).toFixed(1).replace('.', ',') + ' días' : String(v).replace('.', ',') + ' h';
  const movil = () => innerWidth < 700;
  const dia = (d) => { const p = (n) => String(n).padStart(2, '0'); return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`; };
  const hoy = () => dia(new Date());
  const menos = (n) => { const d = new Date(); d.setDate(d.getDate() - n); return dia(d); };
  const RAP = { hoy: ['Hoy', () => [hoy(), hoy()]], '7': ['7 días', () => [menos(6), hoy()]], '30': ['30 días', () => [menos(29), hoy()]], mes: ['Este mes', () => [hoy().slice(0, 8) + '01', hoy()]], anio: ['Este año', () => [hoy().slice(0, 5) + '01-01', hoy()]] };
  const rapidos = (f) => `<div class="rapidos">${Object.entries(RAP).map(([k, [t, fn]]) => { const [a, b] = fn(); return `<button type="button" data-r="${k}" class="${f.desde === a && f.hasta === b ? 'activo' : ''}">${t}</button>`; }).join('')}</div>`;
  const num = (v) => Number(v || 0).toLocaleString('es-AR', { maximumFractionDigits: 2 });
  const durac = (m) => m == null ? '—' : m < 60 ? `${m} min` : `${Math.floor(m / 60)} h ${String(m % 60).padStart(2, '0')} min`;
  const dmy = (s) => s ? `${s.slice(8, 10)}/${s.slice(5, 7)}/${s.slice(0, 4)}` : '';
  let vista = puede('reportes.auditoria') ? 'auditoria' : 'empresa';
  const fA0 = () => ({ desde: menos(29), hasta: hoy(), fecha: 'creada', org: '', estado: '', grupo: '', prioridad: '', tipo: '', q: '' });
  let focoQ = false; let fA = fA0(), fE = { org: '', desde: menos(29), hasta: hoy(), clave: '', dia: '' }, S = null;

  Nucleo.tablero(async (el) => {
    if (!puede('reportes.auditoria')) { el.remove(); return; }
    const r = (await api('GET', 'm/reportes/auditoria?' + new URLSearchParams({ desde: menos(29), hasta: hoy() }))).resumen;
    el.innerHTML = `<div class="tarjeta"><h2>Órdenes de los últimos 30 días</h2>${kpis([{ t: 'Órdenes', n: r.total, sub: 'creadas', icono: 'ordenes', color: '#1e88e5', k: 'todas' },
      { t: 'Abiertas', n: r.abiertas, sub: r.urgentes_abiertas ? `${r.urgentes_abiertas} urgentes` : 'en curso', icono: 'reloj', color: '#fb8c00', k: 'abiertas' },
      { t: 'Terminadas', n: r.terminadas, sub: r.horas_resolucion != null ? 'resolución ' + horas(r.horas_resolucion) : 'finalizadas', icono: 'ok', color: '#43a047', k: 'terminadas' },
      { t: 'Sin calificar', n: r.sin_calificar, sub: 'terminadas', icono: 'estrella', color: '#f9a825', k: 'sin-calificar' }])}</div>`;
    alClicKpi(el, (k) => { vista = 'auditoria'; fA = { ...fA0(), grupo: k === 'todas' ? '' : k }; Nucleo.ir('reportes'); });
  }, { id: 'reportes.resumen', titulo: 'Órdenes (30 días)' });

  Nucleo.pestana({ id: 'reportes', titulo: 'Reportes', orden: 60, cap: 'reportes.empresa', render: async (el) => {
    S = S || (await api('GET', 'm/reportes/situacion')).situacion;
    const orgs = (await api('GET', 'm/reportes/organizaciones')).organizaciones;
    const todo = puede('reportes.auditoria');
    el.innerHTML = `${todo ? '<div class="subp" id="rSub"></div>' : ''}<div id="rC"></div>`;
    const pintar = () => {
      if (todo) { el.querySelector('#rSub').innerHTML = [['auditoria', 'Auditoría'], ['empresa', 'Reporte de la empresa']].map(([v, t]) => `<button data-v="${v}" class="${vista === v ? 'activo' : ''}">${t}</button>`).join('');
        el.querySelectorAll('#rSub button').forEach((b) => b.onclick = () => { vista = b.dataset.v; pintar(); }); }
      (vista === 'auditoria' && todo ? verAuditoria : verEmpresa)(el.querySelector('#rC'));
    };
    const op = (o, v, vacio) => `<option value="">${vacio}</option>` + Object.entries(o).map(([k, t]) => `<option value="${h(k)}" ${k === v ? 'selected' : ''}>${h(t)}</option>`).join('');
    const opOrg = (v, vacio, sin) => (vacio ? `<option value="">${vacio}</option>` : '') + orgs.map((o) => `<option value="${h(o.id)}" ${o.id === v ? 'selected' : ''}>${h(o.nombre)} (${o.ordenes})</option>`).join('')
      + (sin && S.sin_empresa ? `<option value="-" ${v === '-' ? 'selected' : ''}>Sin empresa asignada (${S.sin_empresa})</option>` : '');
    const enlazarRapidos = (c, f) => c.querySelectorAll('.rapidos button').forEach((b) => b.onclick = () => { [f.desde, f.hasta] = RAP[b.dataset.r][1](); f.dia = ''; pintar(); });

    // ------------------------------------------------------------------ auditoría
    async function verAuditoria(c) {
      // 1.8.1 (parte 11): la barra de filtros del sistema anterior (período en panel, listas con punto, búsqueda, contador, Excel); cada cambio aplica solo
      c.innerHTML = `<div id="aBar"></div><div id="aK"><p class="mini">Cargando…</p></div><div class="tarjeta" style="margin-top:12px"><div id="aT2"></div></div>`;
      const g = (i) => c.querySelector(i);
      const OPD = [1, 7, 30, 90, 365]; const dias = fA.hasta === hoy() ? (OPD.find((d) => fA.desde === menos(d - 1)) || 0) : 0;
      const ops = (o) => Object.entries(o); let jj = null;
      const fb = Nucleo.filtros(g('#aBar'), { titulo: 'Auditoría', icono: 'reportes', sub: `— ${dmy(fA.desde)} a ${dmy(fA.hasta)}`, memorizar: false, periodo: { dias: 30, opciones: OPD },
        selects: [{ id: 'fecha', t: 'Fecha de', vacio: 'Fecha de creación', op: [['finalizada', 'Fecha de finalización'], ['movida', 'Último movimiento']] },
          { id: 'org', t: 'Empresa o área', vacio: 'Todas las empresas', op: [...orgs.map((o) => [o.id, o.nombre, o.ordenes]), ...(S.sin_empresa ? [['-', 'Sin empresa asignada', S.sin_empresa]] : [])] },
          { id: 'estado', t: 'Estado', vacio: 'Todos los estados', op: ops(S.estados) }, { id: 'prioridad', t: 'Prioridad', vacio: 'Toda prioridad', op: ops(S.prioridades) }, { id: 'tipo', t: 'Tipo', vacio: 'Todos los tipos', op: ops(S.tipos) }],
        buscar: { ph: 'Número, trabajo, equipo o lugar' }, espera: 600,
        inicial: { dias, desde: fA.desde, hasta: fA.hasta, fecha: fA.fecha === 'creada' ? '' : fA.fecha, org: fA.org, estado: fA.estado, prioridad: fA.prioridad, tipo: fA.tipo, q: fA.q },
        excel: () => jj && csv(`auditoria_${jj.desde}_a_${jj.hasta}`, colsCsv, jj.ordenes), actualizar: () => pintar(),
        extra: puede('reportes.informe') ? `<button type="button" class="b sec" id="aInf" title="Informe en Word con membrete (lo habilita el administrador)">${icono('bajar')} Informe</button>` : '',
        alCambiar: (F, que) => { fA = que === 'limpiar' ? fA0() : { ...fA, desde: F.desde || fA.desde, hasta: F.hasta || hoy(), fecha: F.fecha || 'creada', org: F.org, estado: F.estado, prioridad: F.prioridad, tipo: F.tipo, q: F.q }; if (fA.estado) fA.grupo = ''; focoQ = que === 'q'; pintar(); } });
      if (g('#aInf')) g('#aInf').onclick = async (e) => { if (!jj) return; const bt = e.currentTarget; bt.disabled = true;
        try { const tx = (id) => { const s = fb.el.querySelector(`select[data-s=${id}]`); return s && s.value ? s.options[s.selectedIndex].text.replace(/\s*\(\d+\)$/, '') : ''; };
          await Nucleo.informeOrdenes({ titulo: 'Informe de auditoría de órdenes', archivo: `informe_auditoria_${jj.desde}_a_${jj.hasta}`, desde: jj.desde, hasta: jj.hasta, ordenes: jj.ordenes, total: jj.total,
            filtros: [tx('org'), tx('estado'), tx('prioridad'), tx('tipo'), fA.q ? `«${fA.q}»` : ''].filter(Boolean) }); } catch (x) { window.alert(x.message); } bt.disabled = false; };
      if (focoQ) { focoQ = false; const qi = fb.el.querySelector('[data-f=q]'); qi.focus(); qi.setSelectionRange(qi.value.length, qi.value.length); }
      const j = await api('GET', 'm/reportes/auditoria?' + new URLSearchParams(Object.fromEntries(Object.entries(fA).filter(([, v]) => v))));
      if (!g('#aK')) return;   // mientras se esperaba la respuesta se cambió de vista: no hay dónde pintar
      jj = j; const R = j.resumen, gr = fA.estado ? '-' : fA.grupo;
      g('#aK').innerHTML = kpis([{ t: 'Órdenes', n: R.total, sub: `${dmy(j.desde)} a ${dmy(j.hasta)}`, icono: 'ordenes', color: '#1e88e5', k: 'todas', activo: gr === '' },
        { t: 'Abiertas', n: R.abiertas, sub: R.en_espera ? `${R.en_espera} en espera` : 'en curso', icono: 'reloj', color: '#fb8c00', k: 'abiertas', activo: gr === 'abiertas' },
        { t: 'Urgentes abiertas', n: R.urgentes_abiertas, sub: 'urgente o más', icono: 'alarmas', color: '#e53935', k: 'urgentes', activo: gr === 'urgentes' },
        { t: 'Terminadas', n: R.terminadas, sub: R.sin_conformar ? `${R.sin_conformar} sin conformar` : 'finalizadas', icono: 'ok', color: '#43a047', k: 'terminadas', activo: gr === 'terminadas' },
        { t: 'Sin calificar', n: R.sin_calificar, sub: R.estrellas != null ? `promedio ${String(R.estrellas).replace('.', ',')} ★` : 'terminadas', icono: 'estrella', color: '#f9a825', k: 'sin-calificar', activo: gr === 'sin-calificar' },
        { t: 'Rechazadas o anuladas', n: R.rechazadas, sub: 'no se hicieron', icono: 'candado', color: '#546e7a', k: 'rechazadas', activo: gr === 'rechazadas' },
        { t: 'Resolución promedio', n: horas(R.horas_resolucion), sub: R.horas_respuesta != null ? 'respuesta ' + horas(R.horas_respuesta) : 'de creada a finalizada', icono: 'hist', color: '#00897b' }]);
      alClicKpi(g('#aK'), (k) => { fA = { ...fA, estado: '', grupo: k === 'todas' ? '' : k }; pintar(); });
      fb.contador(j.total, j.total > j.ordenes.length ? `órdenes · se ven ${j.ordenes.length}: acotá el período` : (j.total === 1 ? 'orden' : 'órdenes'));
      g('#aT2').innerHTML = j.ordenes.length ? tabla([{ t: 'Orden', v: (x) => x.numero || x.id }, { t: 'Creada', v: (x) => fecha(x.creada) }, { t: 'Trabajo', v: (x) => x.titulo || '' }, { t: 'Equipo o lugar', v: (x) => [x.activo, x.lugar].filter(Boolean).join(' · ') },
        { t: 'Empresa o área', v: (x) => x.org || '' }, { t: 'Estado', html: true, v: et }, { t: 'Prioridad', html: true, v: pri }, { t: 'Resolución', v: (x) => x.horas_resolucion != null ? horas(x.horas_resolucion) : '' }, { t: 'Calificación', html: true, v: (x) => ['finalizada', 'conformada'].includes(x.estado) ? estr(x.estrellas) : '' }], j.ordenes, (x) => detalle(x.id))
        : `<div class="vacio-g">${icono('ordenes')}<b>No hay órdenes con esos filtros</b><span>Probá con otro período o tocá «Limpiar».</span></div>`;
    }
    const colsCsv = [{ t: 'Orden', v: (x) => x.numero || x.id }, { t: 'Creada', v: (x) => x.creada }, { t: 'Inicio', v: (x) => x.inicio || '' }, { t: 'Finalizada', v: (x) => x.fin || '' }, { t: 'Trabajo', v: (x) => x.titulo || '' }, { t: 'Detalle del requerimiento', v: (x) => x.detalle || '' },
      { t: 'Equipo', v: (x) => x.activo || '' }, { t: 'Lugar', v: (x) => x.lugar || '' }, { t: 'Empresa o área', v: (x) => x.org || '' }, { t: 'Estado', v: (x) => x.estado_t }, { t: 'Motivo', v: (x) => x.motivo || '' }, { t: 'Prioridad', v: (x) => x.prioridad_t }, { t: 'Tipo', v: (x) => x.tipo_t },
      { t: 'Horas hasta iniciar', v: (x) => x.horas_respuesta ?? '' }, { t: 'Horas hasta finalizar', v: (x) => x.horas_resolucion ?? '' }, { t: 'Estrellas', v: (x) => x.estrellas ?? '' }, { t: 'Nota de la calificación', v: (x) => x.calif_nota || '' }];

    async function detalle(id) {
      const x = (await api('GET', 'm/reportes/ordenes/' + encodeURIComponent(id))).orden;
      const term = ['finalizada', 'conformada'].includes(x.estado), cal = puede('reportes.calificar') && term;
      const fila = (t, v) => v ? `<dt>${t}</dt><dd>${v}</dd>` : '';
      const p = panel('Orden ' + (x.numero || x.id), `<dl>${fila('Estado', et(x) + (x.motivo ? ' · ' + h(x.motivo) : ''))}${fila('Trabajo', h(x.titulo || ''))}${fila('Detalle', h(x.detalle || '').replace(/\n/g, '<br>'))}${fila('Equipo', h(x.activo || ''))}${fila('Lugar', h(x.lugar || ''))}
        ${fila('Empresa o área', h(x.org || ''))}${fila('Prioridad', pri(x))}${fila('Tipo', h(x.tipo_t))}${fila('Creada', fecha(x.creada))}${fila('Inicio', x.inicio ? fecha(x.inicio) + ` · a las ${horas(x.horas_respuesta)}` : '')}${fila('Finalizada', x.fin ? fecha(x.fin) + ` · a las ${horas(x.horas_resolucion)}` : '')}</dl>
        <h3>Recorrido</h3>${tabla([{ t: 'Fecha', v: (m) => fecha(m.ts) }, { t: 'Pasó de', v: (m) => m.de_t || '(alta)' }, { t: 'A', v: (m) => m.a_t }], x.movimientos)}
        ${term ? `<h3>Calificación</h3>${cal ? `<div class="estrb" id="dE">${[1, 2, 3, 4, 5].map((n) => `<button type="button" data-n="${n}" class="${n <= (x.estrellas || 0) ? 'on' : ''}" aria-label="${n} estrella${n > 1 ? 's' : ''}">★</button>`).join('')}</div>
          <label style="margin-top:8px">Nota (opcional)</label><input id="dN" maxlength="300" value="${h(x.calif_nota || '')}"><div class="acciones"><button class="b" id="dG">Guardar calificación</button>${x.estrellas ? '<button class="b sec" id="dB">Quitar</button>' : ''}</div>`
          : `<p>${estr(x.estrellas)} ${h(x.calif_nota || '')}</p>`}${x.calif_por ? `<p class="mini">Calificó ${h(x.calif_por)} el ${fecha(x.calif_ts)}</p>` : ''}` : ''}
        <div class="acciones"><button class="b sec" id="dI">${icono('imprimir')} Imprimir la orden</button></div><div id="dM"></div>`);
      let n = x.estrellas || 0;
      p.querySelectorAll('#dE button').forEach((b) => b.onclick = () => { n = +b.dataset.n; p.querySelectorAll('#dE button').forEach((y) => y.classList.toggle('on', +y.dataset.n <= n)); });
      const guardar = async (d) => { try { await api('POST', `m/reportes/ordenes/${encodeURIComponent(id)}/calificar`, d); aviso(p.querySelector('#dM'), 'ok', 'Guardado.'); setTimeout(() => { Nucleo.cerrar(); pintar(); }, 500); } catch (e) { aviso(p.querySelector('#dM'), 'mal', e.message); } };
      if (p.querySelector('#dG')) p.querySelector('#dG').onclick = () => n ? guardar({ estrellas: n, nota: p.querySelector('#dN').value }) : aviso(p.querySelector('#dM'), 'mal', 'Elegí de 1 a 5 estrellas.');
      if (p.querySelector('#dB')) p.querySelector('#dB').onclick = () => guardar({ borrar: true });
      p.querySelector('#dI').onclick = () => imprimir(x);
    }
    function imprimir(x) {
      document.querySelectorAll('.soloimp').forEach((e) => e.remove());
      const s = Nucleo.sesion, f = (t, v) => `<tr><th>${t}</th><td>${v || '&nbsp;'}</td></tr>`;
      const d = document.createElement('div'); d.className = 'imprimible soloimp';
      d.innerHTML = `<h1>Orden de trabajo ${h(x.numero || x.id)}</h1><div>${h(s?.nodo?.nombre || '')} · impresa el ${fecha(new Date().toISOString())}</div>
        <table>${f('Estado', h(x.estado_t) + (x.motivo ? ' · ' + h(x.motivo) : ''))}${f('Trabajo', h(x.titulo || ''))}${f('Detalle', h(x.detalle || '').replace(/\n/g, '<br>'))}${f('Equipo', h(x.activo || ''))}${f('Lugar', h(x.lugar || ''))}${f('Empresa o área', h(x.org || ''))}
        ${f('Prioridad', h(x.prioridad_t))}${f('Tipo', h(x.tipo_t))}${f('Creada', fecha(x.creada))}${f('Inicio', x.inicio ? fecha(x.inicio) : '')}${f('Finalizada', x.fin ? fecha(x.fin) : '')}</table>
        <table><tr><th style="width:auto">Fecha</th><th style="width:auto">Pasó de</th><th style="width:auto">A</th></tr>${x.movimientos.map((m) => `<tr><td>${fecha(m.ts)}</td><td>${h(m.de_t || '(alta)')}</td><td>${h(m.a_t)}</td></tr>`).join('')}</table>
        <table>${f('Trabajo realizado', '<br><br><br>')}${f('Materiales', '<br><br>')}${f('Observaciones', '<br><br>')}</table><div class="firmas"><div>Realizó</div><div>Conformidad del sector</div><div>Supervisó</div></div>`;
      document.body.appendChild(d); print();
    }

    // ------------------------------------------------------------------ reporte de la empresa
    async function verEmpresa(c) {
      if (!fE.org && orgs.length) fE.org = orgs[0].id;
      if (!fE.org) { c.innerHTML = '<div class="tarjeta"><p class="mini">Todavía no hay órdenes asignadas a una empresa o área.</p></div>'; return; }
      const filtros = `${rapidos(fE)}<div class="filtros">${todo || orgs.length > 1 ? `<div style="flex:2 1 220px"><label>Empresa o área</label><select id="eO">${opOrg(fE.org, '', todo)}</select></div>` : ''}
        <div><label>Desde</label><input type="date" id="eD" value="${fE.desde}" max="${hoy()}"></div><div><label>Hasta</label><input type="date" id="eH" value="${fE.hasta}" max="${hoy()}"></div><button class="b" id="eAp">Aplicar</button></div>`;
      c.innerHTML = `<div class="tarjeta">${movil() ? seccion(`Filtros · ${dmy(fE.desde)} a ${dmy(fE.hasta)}`, filtros, false) : filtros}<h2 id="eTit" style="margin:4px 0 0"></h2>
        <div class="acciones" style="margin-top:8px"><button class="b sec" id="eImp">${icono('imprimir')} Imprimir el reporte</button><button class="b sec" id="eDoc">${icono('bajar')} Reporte en Word (.docx)</button><button class="b sec" id="eCert">${icono('ok')} Certificación mensual</button></div></div><div id="eK" style="margin-top:12px"></div><div id="eC"></div>`;
      const g = (i) => c.querySelector(i);
      enlazarRapidos(c, fE);
      g('#eAp').onclick = () => { fE = { org: g('#eO')?.value ?? fE.org, desde: g('#eD').value || fE.desde, hasta: g('#eH').value || fE.hasta, clave: '', dia: '' }; pintar(); };
      if (g('#eO')) g('#eO').onchange = () => g('#eAp').click();
      let j; try { j = await api('GET', 'm/reportes/empresa?' + new URLSearchParams({ org: fE.org, desde: fE.desde, hasta: fE.hasta })); } catch (e) { g('#eK').innerHTML = `<div class="aviso mal">${h(e.message)}</div>`; return; }
      if (!g('#eTit')) return;   // se cambió de vista o de empresa mientras se esperaba la respuesta
      const R = j.resumen;
      g('#eTit').textContent = `${j.empresa.nombre} · ${dmy(j.desde)} a ${dmy(j.hasta)}`;
      const pintarDetalle = () => {
        g('#eK').innerHTML = kpis([{ t: 'Recibidas', n: R.recibidas, sub: 'en el período', icono: 'solicitud', color: '#1e88e5', k: 'ingresaron', activo: fE.clave === 'ingresaron' },
          { t: 'Terminadas', n: R.terminadas, sub: 'en el período', icono: 'ok', color: '#43a047', k: 'finalizaron', activo: fE.clave === 'finalizaron' },
          { t: 'Pendientes hoy', n: R.pendientes, sub: R.urgentes ? `${R.urgentes} urgentes` : 'sin terminar', icono: 'reloj', color: '#fb8c00' },
          { t: 'En espera', n: R.en_espera, sub: 'hoy', icono: 'candado', color: '#8e24aa', k: 'en_espera', activo: fE.clave === 'en_espera' },
          { t: 'Pendientes viejas', n: R.pendientes_viejas, sub: 'más de 30 días', icono: 'alarmas', color: '#e53935' },
          { t: 'Resolución promedio', n: horas(R.horas_resolucion), sub: R.horas_respuesta != null ? 'respuesta ' + horas(R.horas_respuesta) : 'de creada a finalizada', icono: 'hist', color: '#00897b' },
          { t: 'Calificación', n: R.estrellas != null ? String(R.estrellas).replace('.', ',') + ' ★' : '—', sub: `${R.calificadas} calificadas`, icono: 'estrella', color: '#f9a825' }]);
        alClicKpi(g('#eK'), (k) => { fE.clave = fE.clave === k ? '' : k; fE.dia = ''; pintarDetalle(); g('#eMov')?.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
        const maxC = Math.max(1, ...j.clases.map((x) => x.recibidas)), maxP = Math.max(1, ...j.pendientes.map((x) => x.n));
        const CC = { correctivo: '#e53935', preventivo: '#43a047', otros: '#1e88e5', 'sin-clasificar': '#90a4ae' };
        const movs = j.movimientos.filter((m) => (!fE.clave || m.clave === fE.clave) && (!fE.dia || m.ts.slice(0, 10) === fE.dia));
        const totC = j.clases.reduce((a, x) => a + x.recibidas, 0);
        g('#eC').innerHTML = `<div class="grid2" style="margin-top:12px"><div class="tarjeta"><h2>Preventivo y correctivo</h2>${totC ? `<div class="barras">${j.clases.filter((x) => x.recibidas).map((x) => `<div class="br" style="--bc:${CC[x.clase]}"><span>${h(x.nombre)}</span><i style="width:${Math.round(x.recibidas / maxC * 100)}%"></i><b>${x.recibidas} · ${Math.round(x.recibidas / totC * 100)} %</b></div>`).join('')}</div>
            <p class="mini" style="margin:8px 0 0">Órdenes recibidas en el período. Terminadas: ${j.clases.filter((x) => x.recibidas).map((x) => `${h(x.nombre.toLowerCase())} ${x.terminadas} de ${x.recibidas}`).join(' · ')}.</p>` : '<p class="mini">Sin órdenes recibidas en el período.</p>'}</div>
          <div class="tarjeta"><h2>Pendientes hoy, por estado</h2>${j.pendientes.length ? `<div class="barras">${j.pendientes.map((x) => `<div class="br" style="--bc:#fb8c00"><span>${h(x.estado_t)}</span><i style="width:${Math.round(x.n / maxP * 100)}%"></i><b>${x.n}</b></div>`).join('')}</div>` : '<p class="mini">✔ No tiene órdenes pendientes.</p>'}</div></div>
          <div class="tarjeta"><h2>Movimientos diarios</h2>${j.dias.length ? tabla([{ t: 'Día', v: (d) => dmy(d.dia) }, { t: 'Ingresaron', v: (d) => d.ingresaron || '' }, { t: 'Iniciaron', v: (d) => d.iniciaron || '' }, { t: 'Finalizaron', v: (d) => d.finalizaron || '' },
            { t: 'A espera', v: (d) => d.en_espera || '' }, { t: 'Otros cambios', v: (d) => d.otros || '' }, { t: 'Total', v: (d) => d.total }], j.dias, (d) => { fE.dia = fE.dia === d.dia ? '' : d.dia; fE.clave = ''; pintarDetalle(); g('#eMov')?.scrollIntoView({ behavior: 'smooth', block: 'start' }); }) : '<p class="mini">Sin movimientos en el período.</p>'}</div>
          <div class="tarjeta"><h2>Insumos de pañol entregados a sus órdenes</h2>${j.insumos.length ? tabla([{ t: 'Insumo', v: (x) => x.codigo }, { t: 'Descripción', v: (x) => x.descripcion || '' }, { t: 'Cantidad', v: (x) => num(x.cantidad) + ' ' + (x.unidad || '') },
              { t: 'Órdenes', v: (x) => x.ordenes }, ...(SC() ? [] : [{ t: 'Costo estimado', v: (x) => x.costo != null ? '$ ' + num(x.costo) : '—' }])], j.insumos.slice(0, 30)) + `<p class="mini">Ranking del período por cantidad: sirve para prever compras.${SC() ? '' : ' Costo según el último precio de ingreso del insumo.'}</p><div class="acciones"><button class="b sec" id="eInsX">${icono('bajar')} CSV de insumos</button></div>` : '<p class="mini">Sin egresos de pañol ligados a órdenes de esta empresa en el período.</p>'}</div>
          <div class="tarjeta" id="eMov"><h2>Detalle de movimientos${fE.dia ? ' · ' + dmy(fE.dia) : ''}${fE.clave ? ' · ' + { ingresaron: 'ingresos', finalizaron: 'finalizaciones', en_espera: 'pases a espera' }[fE.clave] : ''}</h2>
            <div class="herr"><span class="cuenta">${movs.length} movimiento${movs.length === 1 ? '' : 's'}${fE.dia || fE.clave ? ` de ${j.movimientos.length} del período` : ''}</span>${fE.dia || fE.clave ? '<button class="b sec" id="eVer">Ver todo el período</button>' : ''}<span class="sep"></span>
            <button class="b sec" id="eCsv">${icono('bajar')} CSV del período</button></div>
            ${movs.length ? tabla([{ t: 'Fecha', v: (m) => fecha(m.ts) }, { t: 'Movimiento', v: (m) => m.movimiento }, { t: 'Orden', v: (m) => m.numero || m.id }, { t: 'Trabajo', v: (m) => m.titulo || '' }, { t: 'Equipo o lugar', v: (m) => [m.activo, m.lugar].filter(Boolean).join(' · ') },
              { t: 'Estado actual', html: true, v: et }], movs.slice(0, 500), (m) => detalle(m.id)) + (movs.length > 500 ? '<p class="mini">Se muestran los 500 más nuevos; el CSV los trae todos.</p>' : '') : '<p class="mini">Sin movimientos para mostrar.</p>'}</div>`;
        if (g('#eVer')) g('#eVer').onclick = () => { fE.dia = ''; fE.clave = ''; pintarDetalle(); };
        if (g('#eInsX')) g('#eInsX').onclick = () => csv(`insumos_${(j.empresa.codigo || j.empresa.nombre)}_${j.desde}_a_${j.hasta}`, [{ t: 'Código', v: (x) => x.codigo }, { t: 'Descripción', v: (x) => x.descripcion || '' }, { t: 'Unidad', v: (x) => x.unidad || '' }, { t: 'Cantidad', v: (x) => x.cantidad }, { t: 'Órdenes', v: (x) => x.ordenes }, ...(SC() ? [] : [{ t: 'Costo estimado', v: (x) => x.costo ?? '' }])], j.insumos);
        // el CSV trae siempre el período completo, con el detalle del requerimiento
        g('#eCsv').onclick = () => csv(`movimientos_${(j.empresa.codigo || j.empresa.nombre)}_${j.desde}_a_${j.hasta}`, [{ t: 'Fecha', v: (m) => m.ts }, { t: 'Movimiento', v: (m) => m.movimiento }, { t: 'Orden', v: (m) => m.numero || m.id }, { t: 'Trabajo', v: (m) => m.titulo || '' },
          { t: 'Detalle del requerimiento', v: (m) => m.detalle || '' }, { t: 'Equipo', v: (m) => m.activo || '' }, { t: 'Lugar', v: (m) => m.lugar || '' }, { t: 'Prioridad', v: (m) => m.prioridad_t }, { t: 'Tipo', v: (m) => m.tipo_t }, { t: 'Orden creada', v: (m) => m.creada }, { t: 'Estado actual', v: (m) => m.estado_t }], j.movimientos);
      };
      pintarDetalle();
      g('#eImp').onclick = () => imprimirDoc(documento(j, null, false));
      g('#eDoc').onclick = async (e) => { e.target.disabled = true; try { await bajarDocx(modelo(j, null, false), `reporte_${(j.empresa.codigo || j.empresa.nombre).replace(/[^\w-]+/g, '_')}_${j.desde}_${j.hasta}`); } catch (x) { aviso(g('#eC'), 'mal', x.message); } e.target.disabled = false; };
      g('#eCert').onclick = () => certificacion(j);
    }
    // documento del reporte (para imprimir o para Word): resumen, preventivo/correctivo, pendientes, insumos y, si hay, operarios
    function documento(j, ops, cert) {
      const R = j.resumen, f = (a, v) => `<tr><th>${a}</th><td>${v ?? '—'}</td></tr>`, t = (cab, filas) => `<table><tr>${cab.map((x) => `<th style="width:auto">${x}</th>`).join('')}</tr>${filas.map((r) => `<tr>${r.map((x) => `<td>${x ?? ''}</td>`).join('')}</tr>`).join('')}</table>`;
      const nodo = Nucleo.sesion?.nodo?.nombre || '';
      return `<h1>${cert ? 'Certificación de servicios' : 'Reporte de la empresa'} · ${h(j.empresa.nombre)}</h1><div>${h(nodo)} · período ${dmy(j.desde)} a ${dmy(j.hasta)} · emitido el ${fecha(new Date().toISOString())}</div>
        <h2>Resumen</h2><table>${f('Órdenes recibidas', R.recibidas)}${f('Órdenes terminadas', R.terminadas)}${f('Pendientes a la fecha', R.pendientes + (R.urgentes ? ` (${R.urgentes} urgentes)` : ''))}${f('En espera', R.en_espera)}${f('Pendientes de más de 30 días', R.pendientes_viejas)}
          ${f('Resolución promedio', horas(R.horas_resolucion))}${f('Respuesta promedio', horas(R.horas_respuesta))}${f('Calificación promedio', R.estrellas != null ? String(R.estrellas).replace('.', ',') + ' de 5 (' + R.calificadas + ' calificadas)' : 'sin calificaciones')}</table>
        <h2>Preventivo y correctivo</h2>${t(['Clase', 'Recibidas', 'Terminadas'], j.clases.filter((x) => x.recibidas).map((x) => [h(x.nombre), x.recibidas, x.terminadas]))}
        <h2>Pendientes por estado</h2>${j.pendientes.length ? t(['Estado', 'Órdenes'], j.pendientes.map((x) => [h(x.estado_t), x.n])) : '<p>Sin pendientes.</p>'}
        <h2>Insumos de pañol entregados</h2>${j.insumos.length ? t(['Insumo', 'Descripción', 'Cantidad', 'Órdenes'], j.insumos.slice(0, 40).map((x) => [h(x.codigo), h(x.descripcion || ''), num(x.cantidad) + ' ' + h(x.unidad || ''), x.ordenes])) : '<p>Sin egresos ligados a órdenes.</p>'}
        ${ops ? `<h2>Operarios</h2>${ops.por_operario.length ? t(['Operario', 'Órdenes', 'Tiempo total', 'Promedio por orden'], ops.por_operario.map((o) => [h(o.operario), o.ordenes, durac(o.minutos), durac(o.promedio)])) : '<p>Sin trabajos registrados.</p>'}` : ''}
        ${cert ? `<h2>Conformidad</h2><table>${f('Observaciones', '<br><br><br>')}</table><div class="firmas"><div>Por la empresa</div><div>Auditoría de mantenimiento</div><div>Responsable técnico</div></div>` : ''}`;
    }
    // Ola P (P4): el mismo contenido como modelo para el .docx nativo (texto plano, sin HTML)
    function modelo(j, ops, cert) {
      const R = j.resumen; const nodo = Nucleo.sesion?.nodo?.nombre || ''; const T = (cab, filas) => ({ tipo: 'tabla', cab, filas });
      const b = [{ tipo: 'h2', texto: 'Resumen' }, T(null, [['Órdenes recibidas', R.recibidas], ['Órdenes terminadas', R.terminadas], ['Pendientes a la fecha', R.pendientes + (R.urgentes ? ` (${R.urgentes} urgentes)` : '')], ['En espera', R.en_espera],
          ['Pendientes de más de 30 días', R.pendientes_viejas], ['Resolución promedio', horas(R.horas_resolucion)], ['Respuesta promedio', horas(R.horas_respuesta)],
          ['Calificación promedio', R.estrellas != null ? String(R.estrellas).replace('.', ',') + ' de 5 (' + R.calificadas + ' calificadas)' : 'sin calificaciones']].map((f) => f.map((x) => (x ?? '—') === '' ? '—' : String(x ?? '—')))),
        { tipo: 'h2', texto: 'Preventivo y correctivo' }, j.clases.some((x) => x.recibidas) ? T(['Clase', 'Recibidas', 'Terminadas'], j.clases.filter((x) => x.recibidas).map((x) => [x.nombre, x.recibidas, x.terminadas])) : { tipo: 'p', texto: 'Sin órdenes recibidas en el período.' },
        { tipo: 'h2', texto: 'Pendientes por estado' }, j.pendientes.length ? T(['Estado', 'Órdenes'], j.pendientes.map((x) => [x.estado_t, x.n])) : { tipo: 'p', texto: 'Sin pendientes.' },
        { tipo: 'h2', texto: 'Insumos de pañol entregados' }, j.insumos.length ? T(['Insumo', 'Descripción', 'Cantidad', 'Órdenes'], j.insumos.slice(0, 40).map((x) => [x.codigo, x.descripcion || '', num(x.cantidad) + ' ' + (x.unidad || ''), x.ordenes])) : { tipo: 'p', texto: 'Sin egresos ligados a órdenes.' }];
      if (ops) b.push({ tipo: 'h2', texto: 'Operarios' }, ops.por_operario.length ? T(['Operario', 'Órdenes', 'Tiempo total', 'Promedio por orden'], ops.por_operario.map((o) => [o.operario, o.ordenes, durac(o.minutos), durac(o.promedio)])) : { tipo: 'p', texto: 'Sin trabajos registrados.' });
      if (cert) b.push({ tipo: 'h2', texto: 'Conformidad' }, T(null, [['Observaciones', '\n\n\n']]), { tipo: 'firmas', items: ['Por la empresa', 'Auditoría de mantenimiento', 'Responsable técnico'] });
      return { titulo: `${cert ? 'Certificación de servicios' : 'Reporte de la empresa'} · ${j.empresa.nombre}`, subtitulo: `${nodo} · período ${dmy(j.desde)} a ${dmy(j.hasta)} · emitido el ${fecha(new Date().toISOString())}`, bloques: b };
    }
    async function bajarDocx(mod, archivo) {
      const r = await api('POST', 'm/reportes/docx', { modelo: mod, archivo }); const bin = Uint8Array.from(atob(r.base64), (c) => c.charCodeAt(0));
      const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([bin], { type: r.tipo })); a.download = r.nombre; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 2000);
    }
    function imprimirDoc(html) { document.querySelectorAll('.soloimp').forEach((e) => e.remove()); const d = document.createElement('div'); d.className = 'imprimible soloimp'; d.innerHTML = html; document.body.appendChild(d); window.print(); }
    async function certificacion(j) {
      const m0 = j.hasta.slice(0, 7);
      const p = panel('Certificación mensual · ' + j.empresa.nombre, `<p class="mini">Resumen del mes para certificar los servicios de la empresa: órdenes, preventivo y correctivo, pendientes, insumos y operarios, con espacio para las firmas.</p>
        <label>Mes</label><input type="month" id="cM" value="${m0}" max="${hoy().slice(0, 7)}"><div class="acciones"><button class="b" id="cV">Armar la certificación</button></div><div id="cR"></div>`);
      p.querySelector('#cV').onclick = async () => { const r = p.querySelector('#cR'); const m = p.querySelector('#cM').value || m0; const [y, mm] = m.split('-').map(Number);
        const desde = `${m}-01`, hasta = dia(new Date(y, mm, 0)) > hoy() ? hoy() : dia(new Date(y, mm, 0)); r.innerHTML = '<p class="mini">Armando…</p>';
        try { const jm = await api('GET', 'm/reportes/empresa?' + new URLSearchParams({ org: j.empresa.id, desde, hasta }));
          const ops = j.empresa.codigo ? await api('GET', 'm/requerimientos/operarios/reporte?' + new URLSearchParams({ org: j.empresa.codigo, desde, hasta })).catch(() => null) : null;
          const doc = documento(jm, ops, true);
          r.innerHTML = `<div class="tarjeta" style="max-height:340px;overflow:auto;font-size:13px">${doc}</div><div class="acciones"><button class="b" id="cI">${icono('imprimir')} Imprimir o guardar en PDF</button><button class="b sec" id="cW">${icono('bajar')} Descargar en Word (.docx)</button></div>`;
          r.querySelector('#cI').onclick = () => imprimirDoc(doc);
          r.querySelector('#cW').onclick = async (e) => { e.target.disabled = true; try { await bajarDocx(modelo(jm, ops, true), `certificacion_${(jm.empresa.codigo || jm.empresa.nombre).replace(/[^\w-]+/g, '_')}_${m}`); } catch (x) { aviso(r, 'mal', x.message); } e.target.disabled = false; };
        } catch (x) { aviso(r, 'mal', x.message); } };
    }
    pintar();
  } });
  // ══════════════════════════════════ 1.7.0 · Informes: tarjetero con el informe quincenal y el trimestral ══════════════════════════════════
  // Como «Informes» del sistema anterior: todos los informes en un lugar. Los periódicos se arman al momento con m/reportes/informes/datos
  // (números ya calculados) y, si el módulo de stock está activo, con la reposición de «Pedir Insumos»; los de cada área abren su acceso.
  const nfI = (v, d = 0) => (v == null || isNaN(v) ? '—' : Number(v).toLocaleString('es-AR', { minimumFractionDigits: d, maximumFractionDigits: d }));
  const pctI = (v, d = 0) => (v == null || isNaN(v) ? '—' : nfI(v * 100, d) + ' %');
  const MES_I = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
  const mesI = (m) => `${MES_I[+m.slice(5, 7)]} de ${m.slice(0, 4)}`, mesC = (m) => `${MES_I[+m.slice(5, 7)].slice(0, 3)} ${m.slice(2, 4)}`;
  const PAL_I = ['#1c5fa8', '#e65100', '#0e9f8e', '#6a3fc7', '#c62828', '#9a6700', '#1e7b3a', '#52647b', '#d81b60', '#00838f', '#9e9e9e', '#795548'];
  const lienzo = (w, hh) => { const cv = document.createElement('canvas'); cv.width = w; cv.height = hh; const g = cv.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, w, hh); return [cv, g]; };
  /** Una o dos tortas lado a lado, con su leyenda. tortas: [{titulo, items: [[etiqueta, valor]]}] → bloque «imagen» del Word (o null si no hay datos). */
  const tortaI = (tortas, pie, fmt) => {
    const ts = tortas.map((t) => { const it = (t.items || []).filter((x) => x[1] > 0).slice(0, 12); return { titulo: t.titulo, items: it, tot: it.reduce((a, x) => a + x[1], 0) }; }).filter((t) => t.items.length);
    if (!ts.length) return null;
    const n = ts.length, colW = n === 1 ? 1100 : 700, W = colW * n, filas = Math.max(...ts.map((t) => t.items.length)), R0 = 165;
    const H = n === 1 ? Math.max(70 + 2 * R0 + 30, 70 + filas * 32 + 30) : 70 + 2 * R0 + 36 + filas * 31 + 20, [cv, g] = lienzo(W, H);
    ts.forEach((t, k) => {
      const x0 = k * colW, cx = n === 1 ? x0 + 40 + R0 : x0 + colW / 2, cy = 60 + R0; let a = -Math.PI / 2;
      g.font = 'bold 22px Arial'; g.fillStyle = '#000'; g.textAlign = n === 1 ? 'left' : 'center'; g.fillText(t.titulo, n === 1 ? x0 + 20 : cx, 32);
      t.items.forEach((it, j) => { const ang = 2 * Math.PI * it[1] / t.tot;
        g.beginPath(); g.moveTo(cx, cy); g.arc(cx, cy, R0, a, a + ang); g.closePath(); g.fillStyle = PAL_I[j % PAL_I.length]; g.fill(); g.strokeStyle = '#fff'; g.lineWidth = 2; g.stroke();
        const pc = it[1] / t.tot; if (pc >= 0.06) { const m = a + ang / 2; g.fillStyle = '#fff'; g.font = 'bold 16px Arial'; g.textAlign = 'center'; g.fillText(Math.round(pc * 100) + '%', cx + Math.cos(m) * R0 * 0.66, cy + Math.sin(m) * R0 * 0.66 + 6); }
        a += ang; });
      const lx = n === 1 ? x0 + 2 * R0 + 90 : x0 + 30, ly = n === 1 ? 70 : 60 + 2 * R0 + 36; g.font = '19px Arial'; g.textAlign = 'left';
      t.items.forEach((it, j) => { const y = ly + j * (n === 1 ? 32 : 31); g.fillStyle = PAL_I[j % PAL_I.length]; g.fillRect(lx, y - 13, 16, 16);
        g.fillStyle = '#222'; let lab = String(it[0]); const mx = n === 1 ? 50 : 38; if (lab.length > mx) lab = lab.slice(0, mx - 1) + '…';
        g.fillText(`${lab}  ${fmt ? fmt(it[1]) : nfI(it[1])} (${nfI(it[1] / t.tot * 100)} %)`, lx + 24, y); });
    });
    return { tipo: 'imagen', base64: cv.toDataURL('image/png'), ancho_cm: n === 1 ? 13 : 16.5, pie: pie || '' };
  };
  /** Gráfico de líneas. o: {titulo, unidad, rotulos: [texto por punto], series: [{n, v: [valores o null], c, dash?, escalon?}], dec?} */
  const lineasI = (o, pie) => {
    const W = 1100, H = 470, mL = 70, mR = 24, mT = 56, mB = 78, [cv, g] = lienzo(W, H), todos = o.series.flatMap((s) => s.v.filter((x) => x != null));
    if (!todos.length) return null;
    let mx = Math.max(...todos, 1), mn = Math.min(...todos, 0); if (o.max != null) mx = o.max; if (o.ajustar) { const lo = Math.min(...todos), d = Math.max(mx - lo, 5); mn = Math.max(0, Math.floor(lo - d * 0.25)); mx = Math.ceil(mx + d * 0.1); } const paso = (mx - mn) / 5 || 1, N = Math.max(...o.series.map((s) => s.v.length));
    const X = (i) => mL + (W - mL - mR) * (N > 1 ? i / (N - 1) : 0.5), Y = (v) => H - mB - (H - mT - mB) * (v - mn) / (mx - mn || 1);
    g.font = 'bold 20px Arial'; g.fillStyle = '#000'; g.fillText(o.titulo, 20, 30); g.font = '14px Arial'; g.fillStyle = '#555'; g.fillText(o.unidad || '', 20, 50);
    g.strokeStyle = '#dfe5ec'; g.lineWidth = 1; g.fillStyle = '#444'; g.textAlign = 'right';
    for (let k = 0; k <= 5; k++) { const v = mn + paso * k, y = Y(v); g.beginPath(); g.moveTo(mL, y); g.lineTo(W - mR, y); g.stroke(); g.fillText(nfI(v, o.dec || 0), mL - 8, y + 5); }
    g.textAlign = 'center'; const cada = Math.max(1, Math.ceil(N / 13)); (o.rotulos || []).forEach((t, i) => { if (i % cada === 0 || i === N - 1) g.fillText(t, X(i), H - mB + 20); });
    if (o.corte != null) { g.strokeStyle = '#999'; g.setLineDash([4, 4]); g.beginPath(); g.moveTo(X(o.corte), mT); g.lineTo(X(o.corte), H - mB); g.stroke(); g.setLineDash([]); g.fillStyle = '#777'; g.fillText('hoy', X(o.corte), mT - 6); }
    o.series.forEach((s) => { g.strokeStyle = s.c; g.lineWidth = 3; g.setLineDash(s.dash ? [9, 6] : []); g.beginPath(); let ini = true, ant = null;
      s.v.forEach((v, i) => { if (v == null) return; if (ini) { g.moveTo(X(i), Y(v)); ini = false; } else { if (s.escalon) g.lineTo(X(i), Y(ant)); g.lineTo(X(i), Y(v)); } ant = v; });
      g.stroke(); g.setLineDash([]); });
    let lx = mL; g.textAlign = 'left'; g.font = '15px Arial';
    o.series.filter((s) => s.n).forEach((s) => { g.fillStyle = s.c; g.fillRect(lx, H - 28, 22, 5); g.fillStyle = '#222'; g.fillText(s.n, lx + 28, H - 20); lx += 44 + g.measureText(s.n).width; });
    return { tipo: 'imagen', base64: cv.toDataURL('image/png'), ancho_cm: 16.5, pie: pie || '' };
  };
  /**
   * Solicitud de compra con lo que calcula «Pedir Insumos» (m/stock/analitica): punto de pedido = consumo diario × plazo + stock de seguridad.
   * Entra todo insumo con consumo cuyo disponible (existencia + en pedido) llega al punto de pedido dentro del horizonte (15 o 90 días);
   * cantidad = punto de pedido + consumo del horizonte − disponible. «Pedir»: Ya, o el mes en que se llega al punto de pedido.
   */
  const compraI = (A, horizonte) => {
    const F = [];
    for (const x of A.items || []) { if (!(x.diario > 0)) continue;
      const disp = x.existencia + x.en_pedido, dias = (disp - x.rop) / x.diario; if (dias > horizonte) continue;
      let q = x.rop + x.diario * horizonte - disp; q = x.unidad === 'u' ? Math.ceil(q - 0.3) : Math.ceil(q * 10) / 10; if (!(q > 0)) continue;
      F.push({ cod: x.codigo, desc: x.descripcion, cat: x.categoria, uni: x.unidad, q, stock: x.existencia, ped: x.en_pedido, precio: x.precio, sub: q * (x.precio || 0), abc: x.abc, cuando: dias <= 0 ? 'Ya' : 'Mes ' + Math.min(3, Math.ceil(dias / 30)),
        origen: x.sin_stock ? 'Sin stock' : dias <= 0 ? 'Punto de pedido' : 'Reposición' }); }
    const oA = { A: 0, B: 1, C: 2, N: 3 }; F.sort((a, b) => (a.cuando === 'Ya' ? 0 : 1) - (b.cuando === 'Ya' ? 0 : 1) || oA[a.abc] - oA[b.abc] || b.sub - a.sub);
    const cat = new Map(); F.forEach((f) => cat.set(f.cat, (cat.get(f.cat) || 0) + (f.sub || 0)));
    return { filas: F, total: F.reduce((a, f) => a + f.sub, 0), sinPrecio: F.filter((f) => f.precio == null).length, porCat: [...cat.entries()].sort((a, b) => b[1] - a[1]), P: A.parametros, z: A.z, ventana: (A.ventana || []).length, bajoMin: (A.kpis || {}).bajo_minimo || 0 };
  };
  /** Bloques del Word. R = m/reportes/informes/datos; C = compraI(...) o null (sin módulo de stock o sin permiso para verlo). */
  const documentoI = (R, C, perTxt) => {
    const esT = R.tipo === 'trimestral', b = R.backlog, s = R.semanal, km = R.km, P = R.periodo, cr = R.criticas, sinCostos = SC(), B = [], corte = dmy(R.corte);
    const T = (cab, filas, anchos) => ({ tipo: 'tabla', cab, filas, anchos }), p = (texto, fuerte) => B.push(fuerte ? { tipo: 'p', fuerte, texto } : { tipo: 'p', texto });
    const img = (x) => { if (x) B.push(x); }, h2 = (t) => B.push({ tipo: 'h2', texto: t }), h3 = (t) => B.push({ tipo: 'h3', texto: t });
    const mas30 = b.bucket['Más de 30 días'] || 0, sube = s.saldo >= 0, pr8 = s.proyeccion[7] || [b.total, b.total, b.total];
    B.push({ tipo: 'nota', numero: '', iniciador: Nucleo.sesion?.usuario?.nombre || Nucleo.sesion?.usuario?.usuario || '', destinatario: 'Dirección',
      extracto: `${esT ? 'Informe trimestral' : 'Informe quincenal'} de mantenimiento${C ? ' y solicitud de compra de insumos' : ''} – ${dmy(R.desde)} al ${dmy(R.hasta)}` });
    const K = [{ t: `Órdenes nuevas del ${esT ? 'trimestre' : 'período'}`, v: nfI(P.nuevas), s: `${dmy(R.desde)} – ${dmy(R.hasta)}` }, { t: `Órdenes cerradas del ${esT ? 'trimestre' : 'período'}`, v: nfI(P.cerradas), s: 'por fecha de fin' },
      { t: 'Pendientes al corte', v: nfI(b.total), s: 'al ' + corte }, { t: 'Antigüedad mediana', v: nfI(b.mediana) + ' días', s: 'del backlog' }, { t: 'Pendientes en áreas críticas', v: nfI(cr.total), s: `${nfI(cr.mas30)} con más de 30 días` }];
    if (C) K.push(sinCostos ? { t: 'Solicitud de compra', v: nfI(C.filas.length), s: 'códigos a pedir' } : { t: 'Solicitud de compra', v: '$ ' + nfI(C.total), s: `${C.filas.length} códigos` });
    else K.push({ t: 'En espera por insumos', v: nfI(R.insumos.en_espera), s: 'órdenes detenidas' });
    B.push({ tipo: 'kpis', items: K });

    h2('Resumen');
    const E = [`El backlog ${sube ? 'crece' : 'baja'}${Math.abs(s.saldo) < 0.5 ? ' muy poco' : ' de forma sostenida'}. Ingresan ${nfI(s.recta_ingresadas.media, 1)} órdenes por semana y se cierran ${nfI(s.recta_cerradas.media, 1)}: saldo neto ${sube ? '+' : ''}${nfI(s.saldo, 1)} por semana. Al corte hay ${nfI(b.total)} pendientes; la proyección al ${dmy(s.fin_proyeccion)} es ${nfI(pr8[0])} (entre ${nfI(pr8[1])} y ${nfI(pr8[2])}, 95 %).`,
      `Dos velocidades de resolución. El ${pctI(1 - km.S['7'])} de las órdenes se cierra en 7 días o menos, pero el ${pctI(km.S['90'], 1)} sigue abierta a los 90 días (Kaplan–Meier). El ${pctI(mas30 / (b.total || 1))} del backlog supera los 30 días.`,
      `Áreas críticas. ${nfI(cr.total)} pendientes, ${nfI(cr.mas30)} con más de 30 días; se espera que ${nfI(cr.esperadas, 1)} sigan abiertas dentro de 30 días si no se interviene.`,
      `Insumos. ${nfI(R.insumos.en_espera)} órdenes están en espera con una nota de falta de insumo, repuesto o compra.`];
    if (C) E.push(`Solicitud de compra. ${C.filas.length} códigos del stock del pañol${sinCostos ? '' : ` por $ ${nfI(C.total)} (cantidad × precio unitario cargado)`} para cubrir ${esT ? 'el próximo trimestre' : 'la próxima quincena'} más el plazo de entrega.`);
    if (esT && R.meses.length) E.push('Evolución del trimestre. ' + R.meses.map((m) => `${mesI(m.mes)}: ${m.nuevas} nuevas y ${m.cerradas} cerradas`).join(' · ') + `. Backlog al cierre del trimestre: ${nfI(R.meses[R.meses.length - 1].backlog)}.`);
    B.push({ tipo: 'lista', items: E });

    h2('1. Situaciones críticas y riesgo operativo');
    p(`Pendientes al ${corte} cuyo servicio está en la lista de áreas críticas del nodo (${cr.areas.join(', ')}): ${nfI(cr.total)} órdenes. «Abiertas esperadas a 30 días» suma, orden por orden, la probabilidad de que siga abierta dentro de 30 días según la curva de resolución.`);
    if (cr.serv.length) B.push(T(['Servicio', 'Pendientes', 'Más de 30 días', 'Abiertas esperadas a 30 días'], cr.serv.map((x) => [x[0], nfI(x[1]), nfI(x[2]), nfI(x[3], 1)]), [46, 16, 18, 20]));
    if (cr.top.length) { h3('Las 10 de mayor riesgo (prioridad × antigüedad × probabilidad)');
      B.push(T(['Orden', 'Servicio', 'Trabajo', 'Prioridad', 'Días', 'P(abierta a 30 d)', 'Índice'], cr.top.map((r) => [r.o, r.srv, r.det, r.pri || '—', nfI(r.edad), nfI(r.p30, 2), nfI(r.score)]), [14, 18, 28, 12, 8, 10, 10]));
      p('Índice = peso de la prioridad (Emergencia 3 · Muy urgente 2 · Urgente 1 · Normal 0,5) × días de antigüedad × probabilidad de seguir abierta a 30 días.'); }
    else p('No hay órdenes pendientes en las áreas críticas.');

    h2(`2. Actividad del ${esT ? 'trimestre' : 'período'} (${dmy(R.desde)} – ${dmy(R.hasta)})`);
    p(`Ingresaron ${nfI(P.nuevas)} órdenes y se cerraron ${nfI(P.cerradas)} (por fecha de fin, cualquiera sea su fecha de ingreso). De las nuevas, el ${pctI(P.finalizadas_de_nuevas / (P.nuevas || 1))} ya está terminada al corte.`);
    img(tortaI([{ titulo: 'Nuevas por tipo de mantenimiento', items: P.tipo }, { titulo: 'Nuevas por servicio', items: P.serv }], 'Órdenes ingresadas en el período.'));
    img(tortaI([{ titulo: 'Nuevas por empresa o área', items: P.emp }, { titulo: 'Cerradas por empresa o área', items: P.cerr_emp }], 'Órdenes ingresadas y cerradas en el período, por empresa o área.'));
    img(tortaI([{ titulo: 'Estado actual de las órdenes nuevas', items: P.estado }], `Destino de las órdenes ingresadas en el período, al ${corte}.`));
    if (esT && R.meses.length) { h3('Comparación mes a mes');
      B.push(T(['Mes', 'Nuevas', 'Cerradas', 'Cierre / ingreso', 'Backlog a fin de mes', 'Mediana de resolución', 'Preventivas', 'En áreas críticas'],
        R.meses.map((m) => [mesI(m.mes), nfI(m.nuevas), nfI(m.cerradas), pctI(m.tasa), nfI(m.backlog), m.mediana_resolucion == null ? '—' : nfI(m.mediana_resolucion, 1) + ' d', nfI(m.preventivos), nfI(m.criticas)]), [20, 10, 11, 12, 13, 13, 11, 10]));
      R.meses.forEach((m) => img(tortaI([{ titulo: `Nuevas por empresa · ${mesI(m.mes)}`, items: m.emp }, { titulo: `Cerradas por empresa · ${mesI(m.mes)}`, items: m.cerr_emp }]))); }

    h2(`3. Backlog general al corte (${corte})`);
    p(`${nfI(b.total)} órdenes pendientes (solicitadas, en revisión, asignadas, en ejecución o en espera). Edad media ${nfI(b.media, 1)} días, mediana ${nfI(b.mediana, 1)}, máxima ${nfI(b.max)}.`);
    img(tortaI([{ titulo: 'Pendientes por antigüedad', items: Object.entries(b.bucket) }, { titulo: 'Pendientes por estado', items: b.estado }]));
    img(tortaI([{ titulo: 'Pendientes por empresa o área', items: b.emp }, { titulo: 'Pendientes por servicio', items: b.serv }], `Composición del backlog al ${corte}.`));
    img(tortaI([{ titulo: 'Pendientes por prioridad', items: b.pri }]));

    h2('4. Tendencias, pronósticos y previsibilidad');
    h3('4.1 Demanda y capacidad semanal');
    const d0 = new Date(s.inicio + 'T12:00:00'), rot = (k) => { const x = new Date(d0.getTime() + k * 7 * 864e5); return `${x.getDate()}/${x.getMonth() + 1}`; }, NW = s.semanas, ra = s.recta_ingresadas, rc = s.recta_cerradas;
    img(lineasI({ titulo: 'Órdenes por semana (lunes a domingo)', unidad: 'órdenes', rotulos: s.ingresadas.map((_, k) => rot(k)), series: [{ n: 'Ingresadas', v: s.ingresadas, c: '#1c5fa8' }, { n: 'Cerradas', v: s.cerradas, c: '#1e7b3a' }] },
      `Órdenes ingresadas y cerradas por semana, las ${NW} semanas completas desde el ${rot(0)}.`));
    if (ra.b1 != null) p(`Ingresadas: ${ra.b1 >= 0 ? '+' : ''}${nfI(ra.b1, 2)} órdenes por semana cada semana (R² = ${nfI(ra.r2, 2)}); cerradas: ${rc.b1 >= 0 ? '+' : ''}${nfI(rc.b1, 2)} (R² = ${nfI(rc.r2, 2)}). Pronóstico de ingresos para la próxima semana: ${nfI(ra.sig)} (intervalo de predicción al 95 %: ${nfI(ra.lo)} a ${nfI(ra.hi)}).${s.dispersion == null ? '' : ` Dispersión de los ingresos (varianza / media) = ${nfI(s.dispersion, 2)}${s.dispersion > 1.5 ? ': la demanda llega en rachas.' : ': demanda pareja.'}`}`, 'Recta de tendencia.');
    h3('4.2 Backlog proyectado');
    img(lineasI({ titulo: 'Backlog proyectado a 8 semanas', unidad: 'órdenes pendientes', rotulos: ['hoy'].concat(s.proyeccion.map((_, k) => rot(NW + k + 1))), ajustar: true,
      series: [{ n: 'Proyección', v: [s.backlog].concat(s.proyeccion.map((x) => x[0])), c: '#e65100' }, { n: 'Banda 95 %', v: [s.backlog].concat(s.proyeccion.map((x) => x[2])), c: '#c9a227', dash: true }, { n: '', v: [s.backlog].concat(s.proyeccion.map((x) => x[1])), c: '#c9a227', dash: true }] }));
    p(`Backlog(h) = backlog de hoy + h × saldo medio ± 1,96 × desvío × √h, con saldo medio ${nfI(s.saldo, 2)} y desvío ${nfI(s.desvio_saldo, 2)} (ingresos menos cierres por semana). Tasa de cierre de las ${NW} semanas: ${pctI(s.tasa_cierre)}.`, 'Paseo aleatorio con deriva.');
    if (s.little) p(`Con ${nfI(s.little.L)} pendientes y ${nfI(s.little.lambda, 1)} ingresos por semana, el tiempo medio que una orden pasa en el sistema es de unos ${nfI(s.little.W)} días.`, 'Ley de Little (L = λ · W).');
    h3('4.3 Tiempo de resolución (Kaplan–Meier)');
    const ejeD = [...Array(181).keys()]; let ix = 0, sv = 1; const curvaD = ejeD.map((t) => { while (ix < km.curva.length && km.curva[ix][0] <= t) { sv = km.curva[ix][1]; ix++; } return sv; });
    img(lineasI({ titulo: 'Probabilidad de seguir abierta S(t)', unidad: 'fracción de las órdenes · días desde la solicitud', dec: 2, max: 1, rotulos: ejeD.map(String), series: [{ n: 'Órdenes de los últimos 365 días', v: curvaD, c: '#1c5fa8', escalon: true }] }, 'Curva de supervivencia: de 0 a 180 días desde la solicitud.'));
    B.push(T(['Días desde la solicitud', '1', '7', '14', '30', '60', '90', '180'], [['Sigue abierta, S(t)'].concat(['1', '7', '14', '30', '60', '90', '180'].map((t) => nfI(km.S[t], 2)))], [30, 10, 10, 10, 10, 10, 10, 10]));
    p(`${nfI(km.n)} órdenes y ${nfI(km.cierres)} cierres; mediana ${km.mediana == null ? 'no alcanzada' : km.mediana + ' días'}. Aplicando P = S(edad + 30) / S(edad) a cada pendiente, se espera que ${nfI(R.esperadas_30)} de las ${nfI(b.total)} sigan abiertas dentro de 30 días.`, 'Resultado.');
    h3('4.4 Previsión de demanda por clase de sistema');
    const F = R.familias;
    if (F.filas.length) { img(tortaI([{ titulo: 'Pronóstico ' + mesI(F.proximos[0]), items: F.filas.map((f) => [f.fam, Math.round(f.f1)]) }, { titulo: 'Pronóstico ' + mesI(F.proximos[1]), items: F.filas.map((f) => [f.fam, Math.round(f.f2)]) }], 'Órdenes esperadas por clase de sistema en los dos próximos meses.'));
      B.push(T(['Clase de sistema'].concat(F.meses.map(mesC), [mesC(F.proximos[0]) + ' (esperado)', 'Rango 90 %']), F.filas.map((f) => [f.fam].concat(f.serie.map((v) => nfI(v)), [nfI(f.f1), `${f.lo1} a ${f.hi1}`])), [26, 8, 8, 8, 8, 8, 8, 13, 13]));
      const tr = F.filas.filter((f) => f.pendiente != null);
      p(tr.length ? 'Clases con tendencia clara: ' + tr.map((f) => `${f.fam} (${f.pendiente >= 0 ? '+' : ''}${nfI(f.pendiente, 1)} órdenes por mes)`).join('; ') + '. El resto se mantiene en su media.' : 'Ninguna clase muestra una tendencia clara: el pronóstico es la media de los últimos 6 meses.');
      p('Serie de los 6 últimos meses completos. Se usa la recta si explica el 60 % o más de la variación y cambia medio punto o más por mes; si no, la media. El rango es el de Poisson al 90 % (aproximación normal).'); }
    else p('Todavía no hay 6 meses de órdenes para prever la demanda por clase de sistema.');
    h3('4.5 Fallas recurrentes (correctivos)');
    const Q = R.recurrentes;
    if (Q.filas.length) B.push(T(['Servicio', 'Clase de sistema', 'Correctivos', 'Por mes (λ)', 'P(1 o más en 30 d)', 'P(3 o más en 30 d)', 'Días entre fallas'], Q.filas.map((x) => [x.srv, x.fam, nfI(x.n), nfI(x.lambda, 1), pctI(x.p1), pctI(x.p3), nfI(x.mtbf)]), [24, 20, 11, 10, 12, 12, 11]));
    p(`λ = correctivos × 30 / ${Q.dias} días; las probabilidades salen de la distribución de Poisson. Estas combinaciones son candidatas a un plan en Preventivos. Preventivas en la ventana: ${nfI(Q.preventivos)} de ${nfI(Q.total)} órdenes (${pctI(Q.preventivos / (Q.total || 1), 1)}).`);

    let n = 5;
    if (C) { h2(`${n++}. Solicitud de compra de insumos: ${esT ? 'plan del próximo trimestre' : 'próxima quincena'}`);
      p(`Lista para cubrir ${esT ? 'los próximos 90 días' : 'la próxima quincena'} más el plazo de entrega (${nfI(C.P.plazo)} días, nivel de servicio ${nfI(C.P.nivel, 1)} %), con el código y la descripción del stock del pañol. Ya está descontada la existencia y lo que figura en pedidos sin recibir.`);
      p(`Punto de pedido = consumo diario × plazo + stock de seguridad (z = ${nfI(C.z, 2)} sobre el desvío del consumo mensual de los últimos ${C.ventana} meses). Entra cada insumo cuyo disponible llega al punto de pedido dentro de ${esT ? '90' : '15'} días; cantidad = punto de pedido + consumo de ${esT ? '90' : '15'} días − disponible. Es el mismo cálculo de «Pedir Insumos».`, 'Método.');
      if (!sinCostos) img(tortaI([{ titulo: 'Costo estimado por categoría del stock ($)', items: C.porCat }], 'Costo estimado de la solicitud por categoría.', (v) => '$ ' + nfI(v)));
      if (C.filas.length) { const cab = ['N.º', 'Código', 'Insumo', 'Un.', 'Cant.', 'Stock'].concat(sinCostos ? [] : ['Precio unit.', 'Subtotal'], ['Origen · ABC'], esT ? ['Pedir'] : []);
        const fl = C.filas.slice(0, 450).map((f, i) => [String(i + 1), f.cod, f.desc + (f.ped ? ` · en pedido ${nfI(f.ped)}` : ''), f.uni, nfI(f.q, f.q % 1 ? 1 : 0), nfI(f.stock, f.stock % 1 ? 1 : 0)].concat(sinCostos ? [] : [f.precio == null ? 'sin precio' : '$ ' + nfI(f.precio), '$ ' + nfI(f.sub)], [`${f.origen} · ${f.abc}`], esT ? [f.cuando] : []));
        if (!sinCostos) fl.push(['', '', 'TOTAL ESTIMADO', '', '', '', '', '$ ' + nfI(C.total), ''].concat(esT ? [''] : []));
        B.push(T(cab, fl, sinCostos ? (esT ? [6, 16, 34, 9, 10, 10, 15, 8] : [6, 17, 38, 9, 10, 10, 16]) : (esT ? [5, 14, 24, 5, 7, 7, 9, 11, 11, 7] : [5, 15, 27, 5, 7, 7, 10, 12, 12])));
        p(`${C.filas.length} códigos${sinCostos ? '' : `, total estimado $ ${nfI(C.total)}`}${C.sinPrecio && !sinCostos ? `; ${C.sinPrecio} sin precio cargado (subtotal 0): completarlos antes de tramitar` : ''}.` + (esT ? ' «Pedir»: Ya = el disponible está en el punto de pedido o por debajo; Mes n = mes del trimestre en que se llega a ese punto.' : '') + ' Origen: «Sin stock», «Punto de pedido» (ya se llegó) o «Reposición» (se llega dentro del horizonte); la letra es la clase ABC por valor de consumo de 12 meses.', 'Solicitud propuesta:'); }
      else p('Con el consumo registrado y la existencia actual no hace falta pedir nada en este horizonte.');
      if (C.bajoMin) p(`Además hay ${nfI(C.bajoMin)} insumos por debajo de su mínimo cargado: están en «Pedir Insumos › Faltantes».`); }

    h2(`${n++}. Acciones sugeridas`);
    const acc = [`Sumar al menos ${nfI(Math.max(Math.ceil(s.saldo), 0))} cierres por semana y revisar cada semana las ${nfI(mas30)} órdenes de más de 30 días, empezando por las 10 de mayor riesgo. Frena el crecimiento del backlog.`];
    if (C && C.filas.length) acc.push(`Tramitar la solicitud de compra (${C.filas.length} códigos). Destraba las órdenes en espera por insumos y repone lo de consumo regular.`);
    if (R.insumos.en_espera) acc.push(`Revisar las ${nfI(R.insumos.en_espera)} órdenes en espera por insumos (Anexo B) y cargar el pedido de pañol de cada una.`);
    if (Q.filas.length) acc.push('Armar planes preventivos para las combinaciones de servicio y clase de sistema con más correctivos. Reduce las fallas que se repiten.');
    B.push({ tipo: 'lista', items: acc });
    B.push({ tipo: 'h2', texto: 'Observaciones' }, { tipo: 'tabla', filas: [['\n\n\n']] }, { tipo: 'firmas', items: ['Elaboró', 'Responsable técnico'] });
    if (cr.filas.length) { B.push({ tipo: 'salto' }); h2('Anexo A. Áreas críticas: detalle completo');
      B.push(T(['Orden', 'Servicio', 'Trabajo', 'Empresa o área', 'Prioridad', 'Días', 'P(30 d)'], cr.filas.map((r) => [r.o, r.srv, r.det, r.emp, r.pri || '—', nfI(r.edad), nfI(r.p30, 2)]), [14, 18, 28, 16, 10, 7, 7])); }
    if (R.insumos.filas.length) { h2('Anexo B. Órdenes en espera con nota de falta de insumo');
      B.push(T(['Orden', 'Servicio', 'Trabajo', 'Nota', 'Días'], R.insumos.filas.map((r) => [r.o, r.srv, r.det, r.nota, nfI(r.edad)]), [14, 20, 28, 31, 7]));
      if (R.insumos.en_espera > R.insumos.filas.length) p(`Se muestran las ${R.insumos.filas.length} más antiguas de ${R.insumos.en_espera}.`); }
    return { titulo: esT ? 'Informe trimestral de mantenimiento' : 'Informe quincenal de mantenimiento',
      subtitulo: `${Nucleo.sesion?.nodo?.nombre || ''} · ${esT ? 'trimestre informado' : 'quincena informada'}: ${perTxt} · backlog y pronósticos al ${corte}`, bloques: B };
  };
  /** Ventana del informe periódico: elegir el período, generar el Word y ver los números principales. */
  const ventanaI = async (tipo) => {
    const esT = tipo === 'trimestral', ops = (await api('GET', 'm/reportes/informes/periodos'))[tipo], conStock = puede('stock.ver') && Nucleo.tieneAcceso('panol_insumos');
    panel(esT ? 'Informe trimestral' : 'Informe quincenal', `<p class="mini" style="margin:0 0 10px">Word con el membrete del nodo: resumen, áreas críticas, actividad${esT ? ' mes a mes' : ''}, backlog, tendencias y pronósticos${conStock ? `, y la <b>solicitud de compra de insumos con código</b> para ${esT ? 'el próximo trimestre (con el mes en que conviene pedir)' : 'la próxima quincena'}` : ''}.</p>
      <div class="fcampo"><label for="infPer">${esT ? 'Trimestre' : 'Quincena'}</label><select id="infPer">${ops.map((o, i) => `<option value="${i}">${h(o.txt)}</option>`).join('')}</select></div>
      <div id="infEst" class="mini" style="margin:10px 0"></div><div id="infRes"></div>
      <div class="acciones"><button type="button" class="b" id="infSi">${icono('bajar')} Generar Word</button></div>`);
    const $ = (s) => document.querySelector('#pCuerpo ' + s), est = (t) => { $('#infEst').textContent = t; };
    $('#infSi').onclick = async () => {
      const bt = $('#infSi'), per = ops[+$('#infPer').value]; bt.disabled = true;
      try {
        est('Leyendo las órdenes y calculando…');
        const R = await api('GET', 'm/reportes/informes/datos?' + new URLSearchParams({ tipo, desde: per.desde, hasta: per.hasta })); let C = null;
        if (conStock) { est('Calculando la solicitud de compra…'); try { C = compraI(await api('GET', 'm/stock/analitica?ciclo=' + (esT ? 90 : 15)), esT ? 90 : 15); } catch (e) { C = null; } }
        est('Armando el documento…');
        await Nucleo.word(documentoI(R, C, per.txt), `informe_${tipo}_${per.desde}_a_${per.hasta}`);
        est(''); $('#infRes').innerHTML = kpis([{ t: 'Nuevas', n: nfI(R.periodo.nuevas), sub: 'en el período', icono: 'ordenes', color: '#1e88e5' }, { t: 'Cerradas', n: nfI(R.periodo.cerradas), sub: 'en el período', icono: 'ok', color: '#43a047' },
          { t: 'Pendientes', n: nfI(R.backlog.total), sub: 'al ' + dmy(R.corte), icono: 'reloj', color: '#fb8c00' }, { t: 'Áreas críticas', n: nfI(R.criticas.total), sub: 'pendientes', icono: 'alarmas', color: '#e53935' }]
          .concat(C ? [{ t: 'A pedir', n: nfI(C.filas.length), sub: 'códigos de insumos', icono: 'stock', color: '#6d4c41' }] : []));
        aviso($('#infEst'), 'ok', 'Listo: se descargó el Word.');
      } catch (e) { aviso($('#infEst'), 'mal', e.message || 'No se pudo armar el informe'); }
      bt.disabled = false;
    };
  };
  /** Tarjetas: g grupo, t título, d descripción, ic ícono; abre la ventana (per) o va a otro acceso (ir) si quien mira lo tiene (cap). */
  const TARJ_I = [
    { g: 'Periódicos a la Dirección', id: 'quincenal', ic: 'calendario', t: 'Informe quincenal', d: 'Quincena cerrada: actividad, backlog, riesgos, tendencias y solicitud de compra de insumos con código.', per: 'quincenal' },
    { g: 'Periódicos a la Dirección', id: 'mensual', ic: 'calendario', t: 'Informe mensual por empresa', d: 'El de Reportes › Reporte de la empresa: elegís la empresa y el mes y descargás el Word.', ir: 'reportes', cap: 'reportes.empresa', antes: () => { vista = 'empresa'; } },
    { g: 'Periódicos a la Dirección', id: 'trimestral', ic: 'calendario', t: 'Informe trimestral', d: 'Trimestre cerrado comparado mes a mes, tendencias y plan de compras del próximo trimestre con código y cuándo pedir.', per: 'trimestral' },
    { g: 'Por área', id: 'auditoria', ic: 'filtro', t: 'Auditoría de órdenes', d: 'Todas las órdenes con filtros y el botón «Informe» en Word.', ir: 'reportes', cap: 'reportes.auditoria', antes: () => { vista = 'auditoria'; } },
    { g: 'Por área', id: 'mant', ic: 'filtro', t: 'Auditoría Mant', d: 'Trabajos, tiempos, pendientes y valoración de las instalaciones.', ir: 'audit_sabanas', cap: 'reportes.auditoria' },
    { g: 'Por área', id: 'bio', ic: 'inventario', t: 'Auditor Bio', d: 'Lo mismo para el equipamiento médico.', ir: 'bio_auditor', cap: 'reportes.auditoria' },
    { g: 'Por área', id: 'prev', ic: 'reloj', t: 'Preventivos', d: 'Cumplimiento del año, atrasados y carga por semana (solapa Indicadores).', ir: 'preventivos', cap: 'preventivos.ver' },
    { g: 'Compras y pañol', id: 'panol', ic: 'stock', t: 'Compras de pañol', d: 'Faltantes, reposición sugerida y pedidos con su nota en Word (Pedir Insumos).', ir: 'panol_insumos', cap: 'stock.ver' },
    { g: 'Compras y pañol', id: 'prevc', ic: 'stock', t: 'Previsión de compras', d: 'Qué comprar el mes que viene y en el trimestre, con corto plazo, planificadas y la solicitud en Word.', ir: 'compras_prev', cap: 'stock.compras' },
    { g: 'Compras y pañol', id: 'rstock', ic: 'stock', t: 'Reportes de Stock', d: 'Existencias, movimientos, valorizado y gráficos.', ir: 'rpt_stock', cap: 'stock.ver' },
    { g: 'IoT y energía', id: 'iot', ic: 'paneles', t: 'Paneles IoT', d: 'Cada panel tiene su botón «Informe».', ir: 'paneles', cap: 'paneles.ver' },
    { g: 'Tendencias', id: 'tend', ic: 'reportes', t: 'Tendencias y Pronóstico', d: 'Backlog, tiempos, comparación de empresas y pronóstico, con filtros.', ir: 'rpt_tendencias', cap: 'reportes.auditoria' },
    { g: 'Tendencias', id: 'gral', ic: 'reportes', t: 'Reporte General', d: 'Estados, tipos, servicios, empresas, actividad y costos.', ir: 'rpt_general', cap: 'reportes.auditoria' }];
  const cssI = () => { if (document.getElementById('inf-css')) return; const st = document.createElement('style'); st.id = 'inf-css';
    st.textContent = '.infg{margin:16px 0 8px;font-size:11.5px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#52647b}'
      + '.infgrid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,270px),1fr));gap:12px}'
      + '.infc{position:relative;display:flex;gap:12px;text-align:left;width:100%;font:inherit;border-radius:14px;padding:14px;background:linear-gradient(160deg,#fff,#eef5fd);border:1.5px solid var(--borde);box-shadow:0 6px 18px -12px rgba(30,80,140,.4);cursor:pointer;transition:transform .15s,box-shadow .15s}'
      + '.infc:hover,.infc:focus-visible{transform:translateY(-2px);box-shadow:0 12px 24px -12px rgba(30,80,140,.5);outline:none;border-color:var(--az3,#4f9dff)}'
      + '.infic{width:42px;height:42px;flex:0 0 42px;border-radius:12px;display:grid;place-items:center;color:#fff;background:linear-gradient(135deg,#4f9dff,var(--az,#1c5fa8))}.infic svg{width:22px;height:22px}'
      + '.infc b{display:block;font-size:14.5px;color:var(--az,#0f2c52);margin-bottom:3px}.infc small{display:block;font-size:12.5px;color:#52647b;line-height:1.35}'
      + '.infw{position:absolute;top:8px;right:10px;font-size:10px;font-weight:800;color:#1c5fa8;background:#e2efff;border-radius:8px;padding:2px 6px}'
      + '@media (prefers-reduced-motion:reduce){.infc{transition:none}.infc:hover{transform:none}}';
    document.head.appendChild(st); };
  Nucleo.pestana({ id: 'rpt_informes', titulo: 'Informes', orden: 63, cap: 'reportes.informes', grupo: 'adm', icono: 'reportes', desc: 'Informe quincenal, trimestral y los de cada área, en un solo lugar', render: async (el) => {
    cssI(); const L = TARJ_I.filter((c) => c.per || Nucleo.tieneAcceso(c.ir)); let g = '', o = `<div class="sab"><div class="tarjeta"><h2>Informes</h2><p class="mini" style="margin:0">Todos los informes del sistema en un solo lugar. Los periódicos se arman con los datos del momento y salen en Word con el membrete del nodo; los de cada área abren el informe de su acceso.</p><div id="infMsg"></div>`;
    L.forEach((c) => { if (c.g !== g) { if (g) o += '</div>'; g = c.g; o += `<div class="infg">${h(g)}</div><div class="infgrid">`; }
      o += `<button type="button" class="infc" data-inf="${c.id}">${c.per ? '<span class="infw">WORD</span>' : ''}<span class="infic">${icono(c.ic)}</span><span><b>${h(c.t)}</b><small>${h(c.d)}</small></span></button>`; });
    el.innerHTML = o + '</div></div></div>';
    el.querySelectorAll('.infc').forEach((bt) => bt.onclick = async () => { const c = TARJ_I.find((x) => x.id === bt.dataset.inf);
      if (c.per) { try { await ventanaI(c.per); } catch (e) { aviso(el.querySelector('#infMsg'), 'mal', e.message); } return; }
      if (c.antes) c.antes(); Nucleo.ir(c.ir); });
  } });
})();

// ================================================================== 1.2 · Tendencias y Pronóstico · Reporte General (grupo Administración, como en el sistema anterior)
(() => {
  const { h, api, kpis, csv, icono, grafico, tabla, fecha, listas, aviso } = Nucleo;
  const n1 = (v, d = 1) => (v == null ? '—' : Number(v).toLocaleString('es-AR', { maximumFractionDigits: d }));
  const mesTxt = (m) => { const [a, b] = String(m).split('-'); return ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'][+b - 1] + ' ' + a.slice(2); };
  const dia = (d) => { const p = (n) => String(n).padStart(2, '0'); return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`; };
  const hoy = () => dia(new Date()); const menos = (n) => { const d = new Date(); d.setDate(d.getDate() - n); return dia(d); };
  const dmy = (s) => (s ? `${s.slice(8, 10)}/${s.slice(5, 7)}/${s.slice(0, 4)}` : '');
  const plata = (v) => '$ ' + Number(v || 0).toLocaleString('es-AR', { maximumFractionDigits: 0 });
  const imprimirDoc = (html) => { document.querySelectorAll('.soloimp').forEach((e) => e.remove()); const d = document.createElement('div'); d.className = 'imprimible soloimp'; d.innerHTML = html; document.body.appendChild(d); window.print(); };
  const RAP = (contrato) => [['15d', '15 días', () => [menos(14), hoy()]], ['3m', '3 meses', () => [menos(91), hoy()]], ['12m', '12 meses', () => [menos(364), hoy()]],
    ...(contrato ? [['contrato', 'Desde cambio de contrato', () => [contrato, hoy()]]] : []), ['todo', 'Todo', () => [menos(1825), hoy()]]];
  async function barraFiltros(el, f, cfg) {
    const tar = await api('GET', 'm/reportes/tareas').then((r) => r.tareas).catch(() => []);
    const [orgs, srv] = await Promise.all([api('GET', 'm/reportes/organizaciones').then((r) => r.organizaciones).catch(() => []), api('GET', 'm/reportes/servicios').then((r) => r.servicios).catch(() => [])]);
    return `<div class="tarjeta"><div class="filtros"><div><label>Desde</label><input type="date" id="tfD" value="${f.desde}"></div><div><label>Hasta</label><input type="date" id="tfH" value="${f.hasta}"></div>
      <div style="min-width:170px"><label>Servicio</label><select id="tfS"><option value="">Todos</option>${srv.map((s) => `<option ${s === f.servicio ? 'selected' : ''}>${h(s)}</option>`).join('')}</select></div>
      ${orgs.length > 1 ? `<div style="min-width:170px"><label>Empresa o área</label><select id="tfE"><option value="">Todas</option>${orgs.map((o) => `<option value="${h(o.id)}" ${o.id === f.org ? 'selected' : ''}>${h(o.nombre)}</option>`).join('')}</select></div>` : ''}
      ${tar.length ? `<div style="min-width:170px"><label>Tipo de tarea (PIM)</label><select id="tfT"><option value="">Todos</option>${tar.map((t) => `<option value="${h(t.codigo)}" ${t.codigo === f.tarea ? 'selected' : ''}>${h(t.nombre)}</option>`).join('')}</select></div>` : ''}
      <div><label>Rápidos</label><div class="rapidos">${RAP(cfg.contrato).map(([k, t]) => `<button type="button" data-r="${k}">${t}</button>`).join('')}</div></div></div></div>`;
  }
  function enlazarFiltros(el, f, re) {
    const v = (id) => el.querySelector(id)?.value ?? '';
    el.querySelectorAll('#tfD,#tfH,#tfS,#tfE,#tfT').forEach((x) => x.onchange = () => { Object.assign(f, { desde: v('#tfD'), hasta: v('#tfH'), servicio: v('#tfS'), org: v('#tfE'), tarea: v('#tfT') }); re(); });
    el.querySelectorAll('.rapidos button').forEach((b) => b.onclick = () => { const r = RAP(f._contrato).find((x) => x[0] === b.dataset.r); [f.desde, f.hasta] = r[2](); re(); });
  }

  // ---------------------------------------------------------------- Tendencias y Pronóstico
  const FT = { desde: menos(364), hasta: hoy(), servicio: '', org: '', vista: 'panorama' };
  const VISTAS_T = [['panorama', 'Panorama'], ['empresas', 'Comparar empresas'], ['series', 'Series y pronóstico'], ['preventivo', 'Preventivo / Predictivo'], ['insumos', 'Insumos y compras']];
  Nucleo.pestana({ id: 'rpt_tendencias', titulo: 'Tendencias y Pronóstico', orden: 61, cap: 'reportes.auditoria', grupo: 'adm', icono: 'reportes', desc: 'Backlog, tiempos, comparación de empresas y pronóstico', render: async function pintar(el) {
    el.innerHTML = '<div class="sab kfit"><p class="mini">Calculando…</p></div>';
    const q = new URLSearchParams(Object.fromEntries(Object.entries(FT).filter(([k, v]) => v && k !== 'vista' && k[0] !== '_')));
    const T = await api('GET', 'm/reportes/tendencias?' + q); FT._contrato = T.contrato; const K = T.kpis;
    el.innerHTML = `<div class="sab kfit">${await barraFiltros(el, FT, T)}
      ${kpis([{ t: 'Ingresadas', n: n1(K.ingresadas, 0), sub: `${dmy(T.desde)} – ${dmy(T.hasta)}`, icono: 'ordenes', color: '#1e88e5' }, { t: 'Cerradas', n: n1(K.cerradas, 0), sub: 'finalizadas o conformadas', icono: 'ok', color: '#43a047' },
        { t: 'Backlog al corte', n: n1(K.backlog, 0), sub: `abiertas al ${dmy(T.hasta)}`, icono: 'reloj', color: '#fb8c00' }, { t: 'Resolución mediana', n: K.mediana_dias == null ? '—' : n1(K.mediana_dias) + ' d', sub: `p90 ${K.p90_dias == null ? '—' : n1(K.p90_dias) + ' d'}`, icono: 'hist', color: '#8e24aa' },
        { t: 'Correctivo', n: K.correctivo_pct == null ? '—' : n1(K.correctivo_pct) + ' %', sub: 'de lo clasificado', icono: 'alarmas', color: '#e53935' }, { t: 'Denegadas', n: n1(K.denegadas, 0), sub: 'rechazadas', icono: 'candado', color: '#546e7a' },
        { t: 'Backlog con pedido de insumos', n: n1(K.backlog_insumos, 0), sub: 'en espera por insumos', icono: 'stock', color: '#6d4c41' }])}
      <div class="pest">${VISTAS_T.map(([k, t]) => `<button data-v="${k}" class="${k === FT.vista ? 'activo' : ''}">${t}</button>`).join('')}</div><div id="tvC"></div>
      <div class="acciones"><button class="b sec" id="tvCsv">${icono('bajar')} CSV</button><button class="b sec" id="tvImp">${icono('imprimir')} Imprimir</button></div></div>`;
    enlazarFiltros(el, FT, () => pintar(el));
    el.querySelectorAll('.pest button').forEach((b) => b.onclick = () => { FT.vista = b.dataset.v; pintar(el); });
    const c = el.querySelector('#tvC'); const M = T.series.map((s) => mesTxt(s.mes)); let csvDef = null;
    if (FT.vista === 'panorama') {
      c.innerHTML = `<div class="grid2 ggraf"><div class="tarjeta"><h2>Ingresadas, cerradas y backlog por mes</h2>${grafico({ tipo: 'columnas', etiquetas: M, series: [{ n: 'Ingresadas', valores: T.series.map((s) => s.ingresadas) }, { n: 'Cerradas', valores: T.series.map((s) => s.cerradas), color: '#43a047' }] })}
          ${grafico({ tipo: 'lineas', etiquetas: M, leyenda: true, alto: 170, series: [{ n: 'Backlog a fin de mes', valores: T.series.map((s) => s.backlog), color: '#fb8c00' }] })}</div>
        <div class="tarjeta"><h2>Servicios con más pendientes</h2>${tabla([{ t: 'Servicio', html: true, v: (s) => (s.critica ? '<span class="et rojo" title="Área crítica">crítica</span> ' : '') + h(s.servicio) }, { t: 'Ingresadas', v: (s) => s.ingresadas }, { t: 'Pendientes', v: (s) => s.pendientes }], T.servicios)}</div>
        <div class="tarjeta"><h2>Clase de trabajo</h2>${grafico({ tipo: 'torta', etiquetas: ['Correctivo', 'Preventivo', 'Otros', 'Sin clasificar'], series: [{ n: 'Órdenes', valores: [T.clases.correctivo, T.clases.preventivo, T.clases.otros, T.clases['sin-clasificar']] }] })}</div></div>`;
      csvDef = ['tendencias_mensual', [{ t: 'Mes', v: (s) => s.mes }, { t: 'Ingresadas', v: (s) => s.ingresadas }, { t: 'Cerradas', v: (s) => s.cerradas }, { t: 'Backlog fin de mes', v: (s) => s.backlog }, { t: 'Preventivo', v: (s) => s.preventivo }, { t: 'Correctivo', v: (s) => s.correctivo }], T.series];
    } else if (FT.vista === 'empresas') {
      const E = T.empresas;
      c.innerHTML = `<div class="tarjeta"><h2>Comparar empresas</h2>${E.length ? grafico({ tipo: 'barras', etiquetas: E.slice(0, 12).map((e) => e.nombre), series: [{ n: 'Ingresadas', valores: E.slice(0, 12).map((e) => e.ingresadas) }] })
        + tabla([{ t: 'Empresa o área', v: (e) => e.nombre }, { t: 'Ingresadas', v: (e) => e.ingresadas }, { t: 'Terminadas', v: (e) => e.terminadas }, { t: 'Pendientes', v: (e) => e.pendientes },
          { t: 'Días promedio', v: (e) => n1(e.dias_promedio) }, { t: 'Correctivo', v: (e) => (e.correctivo_pct == null ? '—' : n1(e.correctivo_pct) + ' %') }, { t: 'Denegadas', v: (e) => e.denegadas }], E) : '<p class="mini">Tu usuario ve una sola empresa.</p>'}</div>
        ${E.length ? await tarjetaTraspaso(T) : ''}`;
      enlazarTraspaso(c, () => pintar(el));
      csvDef = ['tendencias_empresas', [{ t: 'Empresa', v: (e) => e.nombre }, { t: 'Ingresadas', v: (e) => e.ingresadas }, { t: 'Terminadas', v: (e) => e.terminadas }, { t: 'Pendientes', v: (e) => e.pendientes }, { t: 'Días promedio', v: (e) => e.dias_promedio ?? '' }, { t: 'Correctivo %', v: (e) => e.correctivo_pct ?? '' }, { t: 'Denegadas', v: (e) => e.denegadas }], E];
    } else if (FT.vista === 'series') {
      const P = T.pronostico, Mo = P.modelo, tf = P.timesfm, sem = P.freq === 'W'; const per = sem ? (x) => dmy(x).slice(0, 5) : mesTxt;
      const et = [...P.meses_base, ...P.meses].map(per); const nb = P.base.length;
      c.innerHTML = `<div class="tarjeta"><h2>Órdenes ingresadas por ${sem ? 'semana' : 'mes'} y pronóstico a ${sem ? '12 semanas' : '6 meses'}</h2>
        <div class="chips" style="margin-bottom:8px"><button class="chip ${sem ? '' : 'activo'}" data-fq="M">Mensual</button><button class="chip ${sem ? 'activo' : ''}" data-fq="W">Semanal</button></div>${Mo ? grafico({ tipo: 'lineas', etiquetas: et, leyenda: true, series: [
          { n: 'Real', valores: [...P.base, ...P.meses.map(() => 0)].slice(0, nb) },
          { n: 'Pronóstico (p50)', color: '#8e24aa', punteada: true, desde: nb - 1, valores: [...P.base, ...Mo.p50] },
          { n: 'Banda p10', color: '#ce93d8', punteada: true, desde: nb, valores: [...P.base.map(() => 0), ...Mo.p10] }, { n: 'Banda p90', color: '#ce93d8', punteada: true, desde: nb, valores: [...P.base.map(() => 0), ...Mo.p90] },
          ...(tf && tf.n ? [{ n: 'Google TimesFM (p50)', color: '#0d47a1', punteada: true, desde: nb - 1, valores: [...P.base, ...tf.p50.map((v) => v ?? 0)] }] : [])] })
          + `<p class="mini">${h(Mo.modelo)} · α ${Mo.parametros.alfa} · β ${Mo.parametros.beta} · γ ${Mo.parametros.gamma} · φ ${Mo.parametros.fi}${P.control ? ` · control con ${sem ? 'las últimas 8 semanas' : 'los últimos 3 meses'}: error medio ${n1(P.control.mae)} órdenes (WAPE ${n1(P.control.wape)} %), ${Math.round(P.control.cobertura * 100)} % dentro de la banda` : ''}.
            ${tf && tf.n ? `<span class="et azul">Google TimesFM</span> ${h(tf.modelo)} · corrida del ${fecha(tf.corrida)}${tf.desactualizado ? ` · <b style="color:#b26a00">con datos hasta ${h(String(tf.ultimo_dato).slice(0, 7))}: conviene correrlo de nuevo</b>` : ''}`
              : `Google TimesFM: <i>${P.serie_clave ? 'sin corrida guardada para esta serie' : 'no aplica con este filtro (se corre sobre el total, un servicio, un tipo de tarea, servicio × tarea o una empresa)'}</i> · se calcula con <code>herramientas/pronosticos/timesfm_iproy.py</code> (el instalador lo programa).`}</p>`
          + tabla([{ t: sem ? 'Semana del' : 'Mes', v: (r) => per(r[0]) }, { t: 'Holt-Winters', v: (r) => n1(r[1], 0) }, { t: 'HW p10–p90', v: (r) => `${n1(r[2], 0)} – ${n1(r[3], 0)}` },
              ...(tf && tf.n ? [{ t: 'TimesFM p50', html: true, v: (r) => (r[4] == null ? '—' : `<b>${n1(r[4], 0)}</b>`) }, { t: 'TimesFM p10–p90', v: (r) => (r[5] == null ? '—' : `${n1(r[5], 0)} – ${n1(r[6], 0)}`) }] : [])],
            P.meses.map((m, i) => [m, Mo.p50[i], Mo.p10[i], Mo.p90[i], tf?.p50?.[i], tf?.p10?.[i], tf?.p90?.[i]]))
        : `<p class="mini">Hacen falta al menos 3 ${sem ? 'semanas' : 'meses'} completos para pronosticar.</p>`}</div>`;
      c.querySelectorAll('[data-fq]').forEach((b) => b.onclick = () => { FT.freq = b.dataset.fq; pintar(el); });
      csvDef = ['pronostico_ordenes', [{ t: 'Mes', v: (r) => r[0] }, { t: 'Real', v: (r) => r[1] ?? '' }, { t: 'HW_p10', v: (r) => r[2] ?? '' }, { t: 'HW_p50', v: (r) => r[3] ?? '' }, { t: 'HW_p90', v: (r) => r[4] ?? '' },
          { t: 'TimesFM_p10', v: (r) => r[5] ?? '' }, { t: 'TimesFM_p50', v: (r) => r[6] ?? '' }, { t: 'TimesFM_p90', v: (r) => r[7] ?? '' }],
        [...P.meses_base.map((m, i) => [m, P.base[i]]), ...(Mo ? P.meses.map((m, i) => [m, null, Mo.p10[i], Mo.p50[i], Mo.p90[i], tf?.p10?.[i], tf?.p50?.[i], tf?.p90?.[i]]) : [])]];
    } else if (FT.vista === 'preventivo') {
      const S = T.series;
      c.innerHTML = `<div class="grid2 ggraf"><div class="tarjeta"><h2>Preventivo y correctivo por mes</h2>${grafico({ tipo: 'apiladas', etiquetas: M, series: [{ n: 'Correctivo', valores: S.map((s) => s.correctivo), color: '#e53935' }, { n: 'Preventivo', valores: S.map((s) => s.preventivo), color: '#43a047' }] })}</div>
        <div class="tarjeta"><h2>Cumplimiento del preventivo</h2>${tabla([{ t: 'Mes', v: (s) => mesTxt(s.mes) }, { t: 'Preventivos', v: (s) => s.preventivo }, { t: 'Cumplidos', v: (s) => s.prev_cumplido }, { t: '%', v: (s) => (s.preventivo ? n1(s.prev_cumplido / s.preventivo * 100, 0) + ' %' : '—') }], S)}
          <p class="mini">Preventivo incluye el sistemático, el condicional y el predictivo. La meta habitual es que el correctivo baje mientras el preventivo se cumple.</p></div></div>`;
      csvDef = ['preventivo_correctivo', [{ t: 'Mes', v: (s) => s.mes }, { t: 'Preventivo', v: (s) => s.preventivo }, { t: 'Cumplidos', v: (s) => s.prev_cumplido }, { t: 'Correctivo', v: (s) => s.correctivo }], S];
    } else if (SC()) {   // 1.8.1: sin costos, solo cantidades
      c.innerHTML = `<div class="grid2 ggraf"><div class="tarjeta"><h2>Órdenes con insumos del pañol, por mes</h2>${grafico({ tipo: 'columnas', etiquetas: T.insumos_mes.map((x) => mesTxt(x.m)), series: [{ n: 'Órdenes', valores: T.insumos_mes.map((x) => +x.ords), color: '#6d4c41' }] })}</div>
        <div class="tarjeta"><h2>Insumos más entregados</h2>${tabla([{ t: 'Código', v: (x) => x.codigo }, { t: 'Descripción', v: (x) => x.descripcion || '' }, { t: 'Cantidad', v: (x) => `${n1(x.cantidad, 3)} ${x.unidad || ''}` }], T.insumos_top)}<p class="mini">Tu perfil no ve costos.</p></div></div>`;
      csvDef = ['insumos_ordenes', [{ t: 'Código', v: (x) => x.codigo }, { t: 'Descripción', v: (x) => x.descripcion }, { t: 'Cantidad', v: (x) => x.cantidad }], T.insumos_top];
    } else {
      c.innerHTML = `<div class="grid2 ggraf"><div class="tarjeta"><h2>Costo de insumos entregados a órdenes</h2>${grafico({ tipo: 'columnas', etiquetas: T.insumos_mes.map((x) => mesTxt(x.m)), series: [{ n: 'Costo', valores: T.insumos_mes.map((x) => x.costo), color: '#6d4c41' }], fmt: plata })}</div>
        <div class="tarjeta"><h2>Insumos de mayor costo</h2>${tabla([{ t: 'Código', v: (x) => x.codigo }, { t: 'Descripción', v: (x) => x.descripcion || '' }, { t: 'Cantidad', v: (x) => `${n1(x.cantidad, 3)} ${x.unidad || ''}` }, { t: 'Costo', v: (x) => plata(x.costo) }], T.insumos_top)}</div></div>`;
      csvDef = ['insumos_ordenes', [{ t: 'Código', v: (x) => x.codigo }, { t: 'Descripción', v: (x) => x.descripcion }, { t: 'Cantidad', v: (x) => x.cantidad }, { t: 'Costo', v: (x) => x.costo }], T.insumos_top];
    }
    el.querySelector('#tvCsv').onclick = () => csvDef && csv(...csvDef);
    el.querySelector('#tvImp').onclick = () => imprimirDoc(`<h1>Tendencias y Pronóstico · ${h(VISTAS_T.find((v) => v[0] === FT.vista)[1])}</h1><div>${h(Nucleo.sesion?.nodo?.nombre || '')} · ${dmy(T.desde)} – ${dmy(T.hasta)}${FT.servicio ? ' · ' + h(FT.servicio) : ''} · impreso el ${fecha(new Date().toISOString())}</div>
      <table>${[['Ingresadas', K.ingresadas], ['Cerradas', K.cerradas], ['Backlog al corte', K.backlog], ['Resolución mediana (días)', n1(K.mediana_dias)], ['Resolución p90 (días)', n1(K.p90_dias)], ['Correctivo %', n1(K.correctivo_pct)], ['Denegadas', K.denegadas], ['Backlog con pedido de insumos', K.backlog_insumos]].map(([a, b]) => `<tr><th>${a}</th><td>${b ?? '—'}</td></tr>`).join('')}</table>${c.innerHTML}`);
  } });

  // ---------------------------------------------------------------- traspaso de contrato (en «Comparar empresas»)
  async function tarjetaTraspaso(T) {
    const X = T.traspaso || {}; const orgs = await api('GET', 'm/reportes/organizaciones').then((r) => r.organizaciones).catch(() => []);
    const op = (sel) => orgs.map((o) => `<option value="${h(o.id)}" ${o.id === sel ? 'selected' : ''}>${h(o.nombre)}</option>`).join('');
    const d = (v) => (v == null ? '—' : n1(v) + ' d');
    let h2 = `<div class="tarjeta"><h2>Traspaso de contrato</h2><div class="filtros"><div><label>Desde (corte)</label><input type="date" id="trC" value="${h(X.corte || FT.corte || '')}"></div>
      <div style="min-width:180px"><label>Empresa entrante</label><select id="trE"><option value="">— elegí —</option>${op(X.entrante || FT.entrante)}</select></div>
      <div style="min-width:180px"><label>Saliente (referencia)</label><select id="trS"><option value="">— ninguna —</option>${op(X.saliente || FT.saliente)}</select></div></div>`;
    if (!X.corte || X.falta) return h2 + `<p class="mini">${X.falta ? h(X.falta) : 'Elegí la fecha del cambio de contrato y la empresa entrante (se pueden dejar fijas en Configuración › Reportes).'}</p></div>`;
    const ent = h(X.entrante_nombre || 'la entrante'), sal = h(X.saliente_nombre || 'la saliente');
    h2 += kpis([{ t: 'Heredadas', n: n1(X.heredadas, 0), sub: `abiertas al traspaso · hoy siguen ${n1(X.heredadas_abiertas, 0)}`, icono: 'reloj', color: '#fb8c00' },
      { t: `Heredadas cerradas por ${X.entrante_nombre || 'entrante'}`, n: n1(X.heredadas_cerradas_entrante, 0), sub: `prom. ${d(X.heredadas_entrante_media)} · mediana ${d(X.heredadas_entrante_mediana)}`, icono: 'ok', color: '#1e88e5' },
      { t: 'Heredadas cerradas por otras', n: n1(X.heredadas_cerradas_otras, 0), sub: X.saliente ? `${n1(X.heredadas_cerradas_saliente, 0)} por ${X.saliente_nombre}` : '', icono: 'hist', color: '#546e7a' },
      { t: `Propias de ${X.entrante_nombre || 'la entrante'}`, n: n1(X.propias, 0), sub: `cerradas ${n1(X.propias_cerradas, 0)}${X.propias ? ` (${Math.round(X.propias_cerradas / X.propias * 100)} %)` : ''}`, icono: 'ordenes', color: '#43a047' },
      { t: 'Resolución de las propias', n: d(X.propias_media), sub: `mediana ${d(X.propias_mediana)}`, icono: 'reloj', color: '#43a047' },
      ...(X.saliente ? [{ t: `${X.saliente_nombre} (histórico)`, n: d(X.saliente_media), sub: `mediana ${d(X.saliente_mediana)} · 12 meses previos ${d(X.saliente_12m_media)}`, icono: 'hist', color: '#8e24aa' }] : [])]);
    h2 += grafico({ tipo: 'apiladas', etiquetas: X.meses.map(mesTxt), series: [{ n: 'Backlog heredado', valores: X.backlog_heredado, color: '#ffa726' }, { n: 'Backlog nuevo (desde el traspaso)', valores: X.backlog_nuevo, color: '#42a5f5' }] })
      + grafico({ tipo: 'lineas', etiquetas: X.meses.map(mesTxt), leyenda: true, alto: 170, series: [{ n: `Cerradas por ${X.entrante_nombre || 'la entrante'} por mes`, valores: X.cerradas_entrante, color: '#1e88e5' }] })
      + `<p class="mini">«Heredadas» = creadas antes del ${dmy(X.corte)} y abiertas ese día; tienen tiempos largos por definición (se miden desde su alta original), por eso se separan de las «propias» (creadas desde el traspaso y asignadas a ${ent}). La comparación con ${sal} usa sus órdenes anteriores al corte.</p></div>`;
    return h2;
  }
  function enlazarTraspaso(c, re) {
    const C = c.querySelector('#trC'); if (!C) return;
    const ok = () => { FT.corte = C.value; FT.entrante = c.querySelector('#trE').value; FT.saliente = c.querySelector('#trS').value; re(); };
    [C, c.querySelector('#trE'), c.querySelector('#trS')].forEach((x) => { x.onchange = ok; });
  }
  // Configuración › Reportes: fecha del cambio de contrato, empresas, áreas críticas
  Nucleo.configuracion({ id: 'reportes', titulo: 'Reportes', render: async (c) => {
    const [k, orgs] = await Promise.all([api('GET', 'm/reportes/contrato').then((r) => r.contrato), api('GET', 'm/reportes/organizaciones').then((r) => r.organizaciones)]);
    const op = (v) => orgs.map((o) => `<option value="${h(o.codigo || o.id)}" ${v && (v === o.codigo || v === o.id) ? 'selected' : ''}>${h(o.nombre)}</option>`).join('');
    c.innerHTML = `<div class="tarjeta"><h2>Tendencias y Pronóstico</h2><p class="mini">El cambio de contrato agrega el rápido «Desde cambio de contrato» y fija el traspaso en «Comparar empresas». Las áreas críticas se marcan en la lista de servicios con pendientes.</p>
      <div class="fgrid"><div class="fcampo"><label>Fecha del cambio de contrato</label><input type="date" id="cfF" value="${h(k.fecha_contrato || '')}"></div>
        <div class="fcampo"><label>Empresa entrante</label><select id="cfE"><option value="">— ninguna —</option>${op(k.contrato_entrante)}</select></div>
        <div class="fcampo"><label>Empresa saliente</label><select id="cfS"><option value="">— ninguna —</option>${op(k.contrato_saliente)}</select></div>
        <div class="fcampo" data-todo="1"><label>Áreas críticas (una por renglón, como se llaman los servicios)</label><textarea id="cfA" rows="5">${h((k.areas_criticas || []).join('\n'))}</textarea></div></div>
      <div class="acciones"><button class="b" id="cfG">Guardar</button></div><div id="cfM"></div></div>`;
    c.querySelector('#cfG').onclick = async () => { try { await api('PUT', 'm/reportes/contrato', { fecha_contrato: c.querySelector('#cfF').value, contrato_entrante: c.querySelector('#cfE').value, contrato_saliente: c.querySelector('#cfS').value,
        areas_criticas: c.querySelector('#cfA').value.split('\n') }); aviso(c.querySelector('#cfM'), 'ok', 'Guardado.'); } catch (e) { aviso(c.querySelector('#cfM'), 'mal', e.message); } };
  } });

  // ---------------------------------------------------------------- Reporte General
  const FG = { desde: hoy().slice(0, 5) + '01-01', hasta: hoy(), servicio: '', org: '' };
  Nucleo.pestana({ id: 'rpt_general', titulo: 'Reporte General', orden: 62, cap: 'reportes.auditoria', grupo: 'adm', icono: 'reportes', desc: 'Estados, tipos, servicios, empresas, actividad y costos', render: async function pintar(el) {
    el.innerHTML = '<div class="sab kfit"><p class="mini">Calculando…</p></div>';
    const G = await api('GET', 'm/reportes/general?' + new URLSearchParams(Object.fromEntries(Object.entries(FG).filter(([k, v]) => v && k[0] !== '_')))); const K = G.kpis;
    el.innerHTML = `<div class="sab kfit">${await barraFiltros(el, FG, {})}
      ${kpis([{ t: 'Órdenes', n: n1(K.total, 0), sub: `${dmy(G.desde)} – ${dmy(G.hasta)}`, icono: 'ordenes', color: '#1e88e5' }, { t: 'Abiertas', n: n1(K.abiertas, 0), sub: `${n1(K.en_espera, 0)} en espera`, icono: 'reloj', color: '#fb8c00' },
        { t: 'Terminadas', n: n1(K.terminadas, 0), sub: K.tasa_finalizacion == null ? '' : `${n1(K.tasa_finalizacion)} % del total`, icono: 'ok', color: '#43a047' }, { t: 'MTTR', n: K.mttr_horas == null ? '—' : (K.mttr_horas >= 48 ? n1(K.mttr_horas / 24) + ' d' : n1(K.mttr_horas) + ' h'), sub: 'tiempo medio de resolución', icono: 'hist', color: '#8e24aa' },
        { t: 'Rechazadas', n: n1(K.rechazadas, 0), sub: 'denegadas', icono: 'candado', color: '#546e7a' }])}
      <div class="grid2 ggraf">
        <div class="tarjeta"><h2>Distribución de estados</h2>${grafico({ tipo: 'torta', etiquetas: G.estados.map((x) => x.texto), series: [{ n: 'Órdenes', valores: G.estados.map((x) => x.n) }] })}</div>
        <div class="tarjeta"><h2>Tipo de mantenimiento</h2>${grafico({ tipo: 'torta', etiquetas: G.tipos.map((x) => x.texto), series: [{ n: 'Órdenes', valores: G.tipos.map((x) => x.n) }] })}</div>
        <div class="tarjeta"><h2>Servicios con más órdenes</h2>${grafico({ tipo: 'barras', etiquetas: G.servicios.map((x) => x.servicio), series: [{ n: 'Órdenes', valores: G.servicios.map((x) => x.n) }] })}</div>
        <div class="tarjeta"><h2>Órdenes por empresa</h2>${grafico({ tipo: 'barras', etiquetas: G.empresas.map((x) => x.empresa), series: [{ n: 'Órdenes', valores: G.empresas.map((x) => x.n), color: '#00897b' }] })}</div>
        <div class="tarjeta"><h2>Órdenes por día (últimos 60 días)</h2>${grafico({ tipo: 'columnas', etiquetas: G.dias.map((x) => dmy(x.dia).slice(0, 5)), series: [{ n: 'Órdenes', valores: G.dias.map((x) => x.n) }] })}</div>
        <div class="tarjeta"><h2>Tasa de finalización semanal</h2>${grafico({ tipo: 'lineas', etiquetas: G.semanas.map((x) => dmy(x.desde).slice(0, 5)), leyenda: true, fmt: (v) => n1(v, 0) + ' %', series: [{ n: '% terminadas de lo que ingresó en la semana', valores: G.semanas.map((x) => x.tasa), color: '#43a047' }] })}</div>
        <div class="tarjeta"><h2>Solicitudes acumuladas y distribución mensual</h2>${grafico({ tipo: 'columnas', etiquetas: G.meses.map((x) => mesTxt(x.mes)), series: [{ n: 'Ingresadas', valores: G.meses.map((x) => x.n) }, { n: 'Terminadas', valores: G.meses.map((x) => x.terminadas), color: '#43a047' }] })}
          ${grafico({ tipo: 'lineas', etiquetas: G.meses.map((x) => mesTxt(x.mes)), leyenda: true, alto: 160, series: [{ n: 'Acumuladas', valores: G.meses.map((x) => x.acumuladas), color: '#8e24aa' }] })}</div>
        <div class="tarjeta"><h2>MTTR por servicio</h2>${tabla([{ t: 'Servicio', v: (x) => x.servicio }, { t: 'Órdenes', v: (x) => x.n }, { t: 'MTTR', v: (x) => (x.mttr_horas == null ? '—' : x.mttr_horas >= 48 ? n1(x.mttr_horas / 24) + ' d' : n1(x.mttr_horas) + ' h') }], G.servicios)}</div>
        <div class="tarjeta"><h2>Equipos e instalaciones</h2>${grafico({ tipo: 'torta', etiquetas: G.clases.map((x) => (x.clase === 'equipo' ? 'Equipos médicos' : 'Instalaciones')), series: [{ n: 'Órdenes', valores: G.clases.map((x) => x.n) }] })}</div>
        ${SC() ? '' : `<div class="tarjeta"><h2>Costo de insumos por categoría</h2>${grafico({ tipo: 'torta', etiquetas: G.insumos.por_categoria.map((x) => Nucleo.textoLista('stock_categoria', x.categoria) || x.categoria), series: [{ n: 'Costo', valores: G.insumos.por_categoria.map((x) => x.costo) }], fmt: plata })}</div>
        <div class="tarjeta"><h2>Órdenes con más costo de insumos</h2>${grafico({ tipo: 'barras', etiquetas: G.insumos.por_ot.map((x) => x.numero || x.orden_id), series: [{ n: 'Costo', valores: G.insumos.por_ot.map((x) => x.costo), color: '#6d4c41' }], fmt: plata })}</div>
        <div class="tarjeta"><h2>Evolución del costo de insumos</h2>${grafico({ tipo: 'lineas', etiquetas: G.insumos.por_mes.map((x) => mesTxt(x.mes)), leyenda: true, fmt: plata, series: [{ n: 'Costo mensual', valores: G.insumos.por_mes.map((x) => x.costo), color: '#6d4c41' }] })}</div>`}
      </div><div class="acciones"><button class="b sec" id="rgCsv">${icono('bajar')} CSV mensual</button><button class="b sec" id="rgImp">${icono('imprimir')} Imprimir</button></div></div>`;
    enlazarFiltros(el, FG, () => pintar(el));
    el.querySelector('#rgCsv').onclick = () => csv('reporte_general', [{ t: 'Mes', v: (x) => x.mes }, { t: 'Ingresadas', v: (x) => x.n }, { t: 'Terminadas', v: (x) => x.terminadas }, { t: 'Acumuladas', v: (x) => x.acumuladas }], G.meses);
    el.querySelector('#rgImp').onclick = () => imprimirDoc(`<h1>Reporte General</h1><div>${h(Nucleo.sesion?.nodo?.nombre || '')} · ${dmy(G.desde)} – ${dmy(G.hasta)} · impreso el ${fecha(new Date().toISOString())}</div>${el.querySelector('.ggraf').outerHTML}`);
  } });
})();
