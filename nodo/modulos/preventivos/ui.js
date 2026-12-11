// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Módulo preventivos · 2.3.0: Mapa del año, Calendario, Indicadores, Lista, Rutina diaria y Realizados (como el SMP del sistema anterior), con cabecera y árbol por sistema.
// Módulo preventivos · 2.0.0: plan semanal (semana, cronograma anual, relevamiento) y planes especiales (por visita o por uso).
// 1.6.0: activo, frecuencia, tipo, punto de uso y responsable se eligen de listas; formulario plegable.
(() => {
  const { h, fecha, aviso, tabla, panel, form, api, pim, puede, seccion, kpis } = Nucleo;
  const TIPOS = [['preventivo-sistematico', 'Preventivo sistemático (por calendario)'], ['preventivo-condicional', 'Preventivo condicional (por uso o estado)'], ['ensayo-reglamentario', 'Ensayo reglamentario'], ['mejora', 'Mejora']];
  // 2.2.0: solo activos en servicio (ni fuera de circulación ni cargados por error); «código · nombre · lugar», y se guardan para completar sistema y ubicación
  const DEVS = {};
  const todoPim = async (ruta, tope = 20000) => { const o = []; for (let off = 0; ;) { const b = (await pim('GET', `${ruta}${ruta.includes('?') ? '&' : '?'}_count=200&_offset=${off}`)).cuerpo; const e = (b.entry || []).map((x) => x.resource); o.push(...e); off += e.length; if (!e.length || o.length >= (b.total ?? 0) || o.length >= tope) return o; } };   // 1.8.1: el servidor entrega 200 por página
  const opcionesActivo = async () => (await todoPim('Device')).filter((d) => d.status === 'active')
    .map((d) => { DEVS[d.id] = d; return [d.id, [d.identifier?.[0]?.value, d.deviceName?.[0]?.name || d.id, d.location?.display].filter(Boolean).join(' · ')]; }).sort((a, b) => a[1].localeCompare(b[1], 'es', { numeric: true }));
  const organizaciones = async () => ((await pim('GET', 'Organization?_count=300')).cuerpo.entry || []).map((x) => x.resource)
    .map((o) => [o.identifier?.[0]?.value || o.id, `${o.name || o.id}${o.identifier?.[0]?.value ? ' · ' + o.identifier[0].value : ''}`]).sort((a, b) => a[1].localeCompare(b[1]));
  const puntos = async () => { try { const u = (await api('GET', 'm/telemetria/ultimos')).ultimos; return [...new Set(u.map((x) => x.punto))].sort().map((p) => [p, p]); } catch (x) { return []; } };
  async function especiales(el) {
    const [p, c] = await Promise.all([api('GET', 'm/preventivos/planes'), api('GET', 'm/preventivos/calendario?dias=90')]);
    const hoy = new Date().toISOString().slice(0, 10);
    const pausados = p.planes.filter((x) => !+x.habilitado && (x.cada_dias || x.cada_valor));
    el.innerHTML = `<div class="tarjeta"><h2>Planes especiales</h2><p class="mini">Obras especiales, mejorativos del plan y planes por uso (horas de marcha, contadores): por fecha o por uso, con una orden por visita y su lista de tareas. El mantenimiento preventivo de rutina va en «Cronograma anual».</p>${tabla([{ t: 'Plan', v: (x) => x.titulo }, { t: 'Activo', v: (x) => x.activo_nombre || x.activo_id },
        { t: 'Frecuencia', v: (x) => [x.cada_dias ? `cada ${x.cada_dias} días` : '', x.cada_valor ? `cada ${x.cada_valor} de ${x.punto}` : ''].filter(Boolean).join(' · ') },
        { t: 'Próxima', html: true, v: (x) => x.proxima ? `<span class="et ${x.proxima < hoy ? 'rojo' : x.proxima === hoy ? 'nar' : ''}">${h(x.proxima)}</span>` : '—' },
        { t: 'Última', v: (x) => x.ultima || '—' }, { t: 'Estado', html: true, v: (x) => +x.habilitado ? '<span class="et verde">Habilitado</span>' : `<span class="et gris">En pausa${x.cada_dias || x.cada_valor ? '' : ' · sin frecuencia'}</span>` },
        { t: 'Orden abierta', v: (x) => x.orden_abierta || '' }, { t: 'Hechas', v: (x) => x.hechas }], p.planes, detalle)}
      ${puede('preventivos.editar') && pausados.length ? `<div class="acciones"><button class="b sec" id="pHab">Habilitar los ${pausados.length} planes en pausa que tienen frecuencia</button></div>
        <label class="fchk"><input type="checkbox" id="pHabR" checked> Los vencidos pasan a la próxima fecha de su ciclo (si no, cada uno genera su orden en la siguiente pasada, cada 5 minutos)</label><div id="pHabM"></div>` : ''}
      ${puede('preventivos.editar') ? seccion('Nuevo plan', form([{ n: 'titulo', t: 'Título', req: true, ph: 'Ej.: Limpieza de filtros' }, { n: 'activo_id', t: 'Equipo o instalación', tipo: 'opciones', cargar: opcionesActivo, req: true },
        { n: 'tipo_mant', t: 'Tipo', tipo: 'select', op: TIPOS }, { n: 'frecuencia', t: 'Frecuencia (calendario)', tipo: 'lista', lista: 'frecuencia', vacio: '— solo por uso —' },
        { n: 'proxima', t: 'Primera fecha', tipo: 'date', v: new Date().toISOString().slice(0, 10) }, { n: 'anticipacion_dias', t: 'Generar la orden antes', tipo: 'select', op: [['0', 'El mismo día'], ['1', '1 día antes'], ['3', '3 días antes'], ['7', '1 semana antes'], ['15', '15 días antes']] },
        { n: 'punto', t: 'Punto de uso', tipo: 'opciones', cargar: puntos, vacio: '— sin punto (solo calendario) —', ayuda: 'Contador de telemetría, p. ej. horas de marcha' }, { n: 'cada_valor', t: 'Cada cuánto uso', tipo: 'decimal' },
        { n: 'prioridad', t: 'Prioridad', tipo: 'select', op: [['routine', 'Rutina'], ['urgent', 'Urgente'], ['asap', 'Lo antes posible']] }, { n: 'responsable', t: 'Responsable', tipo: 'opciones', cargar: organizaciones, vacio: '— sin asignar —' },
        { n: 'tareas', t: 'Tareas (una por renglón: lista de verificación)', tipo: 'textarea' }], 'Crear plan', async (d, m) => {
          d.cada_dias = d.frecuencia ? +d.frecuencia : null; delete d.frecuencia; d.anticipacion_dias = +d.anticipacion_dias;
          if (!d.cada_dias && !(d.punto && d.cada_valor)) throw new Error('Elegí una frecuencia de calendario o un punto de uso con su cantidad');
          Object.keys(d).forEach((k) => (d[k] === '' || d[k] === null) && delete d[k]); await api('POST', 'm/preventivos/planes', d); aviso(m, 'ok', 'Plan creado.'); setTimeout(() => Nucleo.ir('preventivos'), 700); })) : ''}</div>
      <div class="tarjeta"><h2>Próximos 90 días</h2>${tabla([{ t: 'Fecha', v: (x) => x.fecha }, { t: 'Plan', v: (x) => x.titulo }, { t: 'Activo', v: (x) => x.activo || '' }], c.calendario.slice(0, 60))}</div>`;
    const bh = el.querySelector('#pHab');
    if (bh) bh.onclick = async () => { if (!confirm(`¿Habilitar ${pausados.length} planes? Los vencidos generan su orden en la siguiente pasada.`)) return;
      try { const r = await api('POST', 'm/preventivos/planes/habilitar', { ids: pausados.map((x) => x.id), reprogramar_vencidas: el.querySelector('#pHabR').checked });
        aviso(el.querySelector('#pHabM'), 'ok', `${r.habilitados} planes habilitados${r.reprogramadas ? `; ${r.reprogramadas} vencidos pasaron a su próxima fecha` : ''}.`); setTimeout(() => Nucleo.ir('preventivos'), 900); }
      catch (e) { aviso(el.querySelector('#pHabM'), 'mal', e.message); } };
  }
  async function detalle(x) {
    const p = panel(x.titulo, `<dl><dt>Activo</dt><dd>${h(x.activo_nombre)}</dd><dt>Tipo</dt><dd>${h((TIPOS.find((t) => t[0] === x.tipo_mant) || [0, x.tipo_mant])[1])}</dd><dt>Próxima</dt><dd>${h(x.proxima || '—')}</dd><dt>Tareas</dt><dd style="white-space:pre-wrap">${h(x.tareas || '—')}</dd></dl>
      ${puede('preventivos.editar') ? '<div class="acciones"><button class="b" id="pGen">Generar la orden ahora</button></div>' : ''}<div id="pMsg"></div>
      ${puede('preventivos.editar') ? `<h3 style="margin-top:14px">Frecuencia y estado${x.origen === 'importado' ? ' <span class="et gris">traído de otro sistema</span>' : ''}</h3>` + form([
        { n: 'frecuencia', t: 'Frecuencia', tipo: 'lista', lista: 'frecuencia', vacio: '— sin frecuencia de calendario —', v: x.cada_dias ? String(x.cada_dias) : '' },
        { n: 'proxima', t: 'Próxima fecha', tipo: 'date', v: x.proxima || '' },
        { n: 'habilitado', t: 'Estado', tipo: 'select', op: [['1', 'Habilitado: genera la orden en su fecha'], ['0', 'En pausa: no genera órdenes']], v: String(+x.habilitado) }], 'Guardar', async (d, m) => {
          const c = { cada_dias: d.frecuencia ? +d.frecuencia : null, proxima: d.proxima || null, habilitado: d.habilitado === '1' };
          await api('PUT', `m/preventivos/planes/${x.id}`, c); aviso(m, 'ok', 'Guardado.'); setTimeout(() => { Nucleo.cerrar(); Nucleo.ir('preventivos'); }, 700); }) : ''}`);
    p.insertAdjacentHTML('beforeend', '<h3 style="margin-top:14px">Órdenes de este plan</h3><div id="pOrd"><p class="mini">Cargando…</p></div>');
    api('GET', `m/preventivos/generadas?plan=${x.id}`).then((r) => { const z = p.querySelector('#pOrd'); if (!z) return;
      z.innerHTML = r.generadas.length ? tabla([{ t: 'Programada', v: (g) => g.programada || '—' }, { t: 'Disparo', v: (g) => g.disparo }, { t: 'Estado', v: (g) => ({ abierta: 'Abierta', hecha: 'Hecha', anulada: 'Anulada' })[g.estado] || g.estado },
        { t: 'Tareas', html: true, v: (g) => +g.tareas ? `${+g.hechas} de ${+g.tareas} hechas${+g.no_hechas ? ` · <span class="et rojo">${+g.no_hechas} sin hacer</span>` : ''}` : '—' }], r.generadas, (g) => registro(g, x))
        : '<p class="mini">Todavía no generó órdenes.</p>'; }).catch(() => null);
    const b = p.querySelector('#pGen');
    if (b) b.onclick = async () => { try { const r = await api('POST', `m/preventivos/planes/${x.id}/generar`); aviso(p.querySelector('#pMsg'), 'ok', 'Orden ' + r.orden + ' generada.'); } catch (e) { aviso(p.querySelector('#pMsg'), 'mal', e.message); } };
  }
  // 1.3.0: registro por tarea (una orden por visita; cada tarea queda con su resultado)
  const RES = [['pendiente', 'Pendiente'], ['hecha', 'Hecha'], ['no_hecha', 'No se hizo'], ['no_aplica', 'No aplica']];
  async function registro(g, plan) {
    const r = await api('GET', `m/preventivos/generadas/${g.id}/tareas`); const ed = puede('preventivos.registrar') && r.orden.estado !== 'anulada';
    const p = panel(`Tareas · ${plan.titulo}`, `<p class="mini">Orden programada para el ${h(r.orden.programada ? r.orden.programada.split('-').reverse().join('/') : '—')} · ${h(({ abierta: 'abierta', hecha: 'hecha', anulada: 'anulada' })[r.orden.estado] || r.orden.estado)}. Una tarea que no se hizo necesita el motivo.</p>
      ${r.tareas.length ? `<div class="regt">${r.tareas.map((t) => `<div class="fcampo" data-n="${t.n}" style="border-bottom:1px solid #e3e8ef;padding:6px 0"><label>${t.n}. ${h(t.tarea)}</label>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"><select style="flex:0 0 160px;width:160px;min-height:40px" ${ed ? '' : 'disabled'}>${RES.map(([v, l]) => `<option value="${v}" ${t.resultado === v ? 'selected' : ''}>${l}</option>`).join('')}</select>
        <input style="flex:1 1 220px;min-width:0;min-height:40px" placeholder="Nota u observación (obligatoria si no se hizo)" maxlength="300" value="${h(t.nota || '')}" ${ed ? '' : 'disabled'}></div>
        ${t.usuario ? `<small class="mini">${h(t.usuario)} · ${h(fecha(t.actualizado))}</small>` : ''}</div>`).join('')}</div>
        ${ed ? '<div class="acciones"><button class="b" id="rtG">Guardar</button><button class="b sec" id="rtT">Marcar todas como hechas</button></div>' : ''}` : '<p class="mini">El plan no tiene tareas cargadas.</p>'}<div id="rtM"></div>`);
    const filas = () => [...p.querySelectorAll('.regt [data-n]')].map((d) => ({ n: +d.dataset.n, resultado: d.querySelector('select').value, nota: d.querySelector('input').value }));
    const g1 = p.querySelector('#rtG'); if (g1) g1.onclick = async () => { try { const x = await api('PUT', `m/preventivos/generadas/${g.id}/tareas`, { tareas: filas() }); aviso(p.querySelector('#rtM'), 'ok', `Guardado: ${x.resumen.hecha} de ${x.resumen.total} hechas.`); } catch (e) { aviso(p.querySelector('#rtM'), 'mal', e.message); } };
    const g2 = p.querySelector('#rtT'); if (g2) g2.onclick = () => p.querySelectorAll('.regt select').forEach((s) => { if (s.value === 'pendiente') s.value = 'hecha'; });
  }
  // ================================================================== 2.0.0 · plan preventivo por semanas
  // Semana 1 = la del 1 de enero (lunes a domingo); 53 o 54 por año. Frecuencias en semanas fijas. Una orden por equipo y semana.
  const FRC = { D: ['Diaria', '#7e57c2', '#fff'], SM: ['Semanal', '#ec407a', '#fff'], Q: ['Quincenal', '#ff7043', '#fff'], M: ['Mensual', '#e53935', '#fff'], B: ['Bimestral', '#90caf9', '#0d47a1'],
    T: ['Trimestral', '#fdd835', '#4e342e'], S: ['Semestral', '#bdbdbd', '#212121'], A: ['Anual', '#43a047', '#fff'], '2A': ['Cada 2 años', '#fff59d', '#4e342e'],
    C: ['Cuatrimestral', '#80cbc4', '#004d40'], '11S': ['Cada 11 semanas', '#ce93d8', '#4a148c'] };   // 2.3.0: las del SMP del sistema anterior
  const MESES = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
  const dmy = (x) => (x ? x.slice(0, 10).split('-').reverse().join('/') : '—');
  const hoyIso = () => { const d = new Date(); return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };
  const semanaDe = (iso) => { const d = new Date(iso + 'T12:00:00'); const e = new Date(d.getFullYear(), 0, 1, 12); const dw = (e.getDay() + 6) % 7; return [d.getFullYear(), Math.floor((Math.round((d - e) / 864e5) + dw) / 7) + 1]; };
  const etq = (f) => (f && FRC[f] ? `<span class="pmpf" style="background:${FRC[f][1]};color:${FRC[f][2]}" title="${FRC[f][0]}">${f}</span>` : '<span class="pmpf" style="background:#eceff1;color:#546e7a" title="Sin frecuencia">—</span>');
  const DIAS = ['Lu', 'Ma', 'Mi', 'Ju', 'Vi', 'Sá', 'Do'];
  const RESN = [['pendiente', 'Pendiente'], ['hecha', 'Hecha'], ['no_hecha', 'No se hizo'], ['no_aplica', 'No aplica']];
  const [Y0, W0] = semanaDe(hoyIso());
  const PV = { tab: 'mapa', anio: Y0, semana: W0, cAnio: Y0, f: { sistema: '', ubicacion: '', frecuencia: '', marcas: '', q: '' } };
  function estilos() {
    if (document.getElementById('pmp-css')) return;
    const st = document.createElement('style'); st.id = 'pmp-css';
    st.textContent = `.pmpf{display:inline-block;min-width:26px;padding:1px 5px;border-radius:6px;font-size:11px;font-weight:700;text-align:center}
      .pmpw{overflow-x:auto;max-width:100%;border:1px solid #dfe6ee;border-radius:10px;background:#fff}
      table.pmpg{display:table;width:auto;border-collapse:separate;border-spacing:0;font-size:12px;min-width:100%}
      .pmpg th,.pmpg td{border-bottom:1px solid #eef2f6;border-right:1px solid #f2f5f8;padding:0;text-align:center;white-space:nowrap}
      .pmpg thead th{background:#e8f1fb;color:#0d47a1;font-weight:600;position:sticky;top:0;z-index:1}
      .pmpg .pmpi{position:sticky;left:0;background:#fff;text-align:left;padding:4px 8px;min-width:230px;max-width:300px;white-space:normal;z-index:2;cursor:pointer}
      .pmpg thead .pmpi{background:#e8f1fb;z-index:3}
      .pmpg td.c{width:22px;min-width:22px;height:24px;cursor:default}
      .pmpg td.c.ed{cursor:pointer}.pmpg td.c.ed:hover{background:#e3f2fd}
      .pmpg td.c.on{font-weight:700;font-size:10px}
      .pmpg .act{outline:2px solid #e53935;outline-offset:-2px}
      .pmpg tr.sis td{background:#f5f8fc;text-align:left;font-weight:700;color:#1e3a5f;padding:5px 8px}
      .pmpeq{border-left:4px solid #1e88e5}.pmpeq h3{margin:0 0 4px}.pmpt{display:flex;gap:8px;flex-wrap:wrap;align-items:center;padding:8px 0;border-top:1px solid #eef2f6}
      .pmpt .tx{flex:1 1 260px;min-width:0}.pmpt select{flex:0 0 140px;width:140px;min-height:38px}.pmpt input[type=date]{flex:0 0 150px;width:150px;min-height:38px}.pmpt input.nt{flex:1 1 200px;min-width:0;min-height:38px}
      .pmpd{display:flex;gap:4px;flex:1 1 100%;flex-wrap:wrap}.pmpd label{display:flex;flex-direction:column;align-items:center;min-width:38px;padding:3px 2px;border:1px solid #dfe6ee;border-radius:8px;font-size:11px;color:#455a64;cursor:pointer;background:#fff}
      .pmpd label.hoy{border-color:#1e88e5;box-shadow:0 0 0 1px #1e88e5}.pmpd label.fuera{opacity:.35;cursor:default}.pmpd input{width:20px;height:20px;margin:2px 0 0}.pmpd small{font-size:10px;color:#78909c}
      .pmpsin{background:#fff8e1;border:1px solid #ffe082;border-radius:10px;padding:8px 12px;margin-bottom:10px}
      .pmprel td input,.pmprel td select{width:100%;min-width:90px;min-height:34px}
      .pmpfil{display:flex;flex-wrap:wrap;gap:4px 12px}.pmpfil .fcampo{flex:1 1 140px;min-width:0}.pmpfil .fcampo input,.pmpfil .fcampo select{width:100%}
      .pmpnav{display:flex;gap:6px}.pmpnav .b{flex:1 1 auto;width:auto;min-width:0;padding-left:10px;padding-right:10px}
      @media (max-width:640px){.pmpg .pmpi{min-width:150px;max-width:180px;font-size:11px}.pmpnav{width:100%}
        table.pmprel,table.pmprel tbody,table.pmprel tr,table.pmprel td{display:block;width:100%}table.pmprel{min-width:0}table.pmprel thead{display:none}
        table.pmprel tr{border:1px solid #dfe6ee;border-radius:10px;padding:8px;margin:0 0 8px}table.pmprel td{border:0;padding:3px 0;text-align:left}
        table.pmprel td::before{content:attr(data-l);display:block;font-size:11px;color:#607d8b;font-weight:600}.pmpw.rel{border:0;overflow:visible}}
      :root:fullscreen #main.smpRaiz{position:fixed;inset:0;z-index:34;overflow:auto;padding:10px 12px 12px 70px;max-width:none;width:auto;margin:0;background:var(--fondo,#f3f6fb)}
      .smpRiel{display:none}
      :root:fullscreen #main.smpRaiz>.smpH,:root:fullscreen #main.smpRaiz>.pest{display:none}
      :root:fullscreen #main.smpRaiz .smpw{max-height:calc(100vh - 128px);max-height:calc(100dvh - 128px)}
      :root:fullscreen #main.smpRaiz .smpA{max-height:calc(100dvh - 40px)}
      :root:fullscreen #main.smpRaiz .smpRiel{display:flex;flex-direction:column;position:fixed;left:0;top:0;bottom:0;width:58px;z-index:8;overflow-y:auto;overscroll-behavior:contain;scrollbar-width:none;
        background:var(--gradv,linear-gradient(180deg,var(--az,#0d47a1),var(--az3,#1e88e5) 60%,color-mix(in srgb,var(--az3,#1e88e5) 72%,#fff)));-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px);box-shadow:2px 0 14px rgba(16,38,70,.28)}
      .smpRiel::-webkit-scrollbar{display:none}
      .smpRiel button{flex:0 0 auto;position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:3px;width:100%;min-height:54px;border:0;border-bottom:1px solid color-mix(in srgb,var(--sobre,#fff) 30%,transparent);background:none;color:var(--sobre,#fff);font:inherit;font-size:9.5px;font-weight:600;letter-spacing:.1px;cursor:pointer;padding:4px 1px}
      .smpRiel button svg{width:22px;height:22px;fill:none;stroke:var(--sobre,#fff);stroke-width:1.9;stroke-linecap:round;stroke-linejoin:round}
      .smpRiel button.on{background:rgba(255,255,255,.26)}.smpRiel button.on::before{content:'';position:absolute;left:0;top:9px;bottom:9px;width:3px;border-radius:0 3px 3px 0;background:#fff}
      .smpRiel button.sep{border-bottom:2px solid rgba(255,255,255,.7)}.smpRiel button:focus-visible{outline:2px solid #fff;outline-offset:-3px}
      .smpRiel .rs{margin-top:auto;color:var(--sobre,#fff);font-size:10px;font-weight:700;text-align:center;padding:10px 2px 8px;line-height:1.25}
      @media (hover:hover) and (pointer:fine){
        .smpRiel button{isolation:isolate}
        .smpRiel button::after{content:'';position:absolute;inset:3px 4px;border-radius:6px;background:rgba(255,255,255,0);box-shadow:0 0 0 rgba(8,32,84,0);transform:scale(.9);transition:transform .22s cubic-bezier(.2,.9,.3,1.3),background .18s,box-shadow .22s;z-index:-1;pointer-events:none}
        .smpRiel button svg{transition:transform .22s cubic-bezier(.2,.9,.3,1.3)}.smpRiel button:hover{z-index:2}
        .smpRiel button:hover::after{background:rgba(255,255,255,.24);box-shadow:0 6px 14px rgba(8,32,84,.38),0 1px 0 rgba(255,255,255,.55) inset,0 -1px 0 rgba(8,32,84,.18) inset;transform:translateY(-2px) scale(1)}
        .smpRiel button:hover svg{transform:translateY(-3px) scale(1.22)}
        .smpRiel button:hover+button svg,.smpRiel button:has(+button:hover) svg{transform:translateY(-1px) scale(1.08)}
        .smpRiel button:active::after{transform:translateY(0) scale(.96);box-shadow:0 2px 6px rgba(8,32,84,.3)}
      }
      @media (max-height:800px){.smpRiel button{min-height:clamp(36px,calc((100dvh - 46px)/14),54px);gap:1px;padding:2px 1px}.smpRiel button svg{width:19px;height:19px}.smpRiel .rs{padding:4px 2px}}
      @media (max-height:600px){.smpRiel button{font-size:0;min-height:34px}.smpRiel .rs{font-size:9px}}
      @media (prefers-reduced-motion:reduce){.smpRiel button::after,.smpRiel button svg{transition:none}}
      .smpH{display:flex;gap:10px 16px;align-items:center;flex-wrap:wrap;padding:12px 16px;margin-bottom:12px;border-radius:14px;color:var(--sobre,#fff);background:var(--gradc,linear-gradient(120deg,var(--az,#0d47a1),var(--az3,#1e88e5)))}
      .smpHt{flex:1 1 200px;min-width:0}.smpHt b{display:block;font-size:18px}.smpHt span{font-size:12px;opacity:.85}
      .smpHw{border:1px solid rgba(255,255,255,.45);background:rgba(255,255,255,.16);color:#fff;border-radius:999px;padding:6px 14px;font:inherit;font-weight:700;cursor:pointer}
      .smpHb{display:flex;gap:6px;flex-wrap:wrap}.smpHb button{border:0;background:#fff;color:var(--az,#0d47a1);border-radius:10px;padding:7px 12px;font:inherit;font-weight:700;cursor:pointer}.smpHb button+button{background:rgba(255,255,255,.16);color:#fff;border:1px solid rgba(255,255,255,.45)}
      .smp{display:flex;gap:12px;align-items:flex-start}.smp.sinarbol .smpA{display:none}.smpB{flex:1 1 0;min-width:0}
      .smpA{flex:0 0 auto;width:230px;min-width:170px;max-width:60vw;resize:horizontal;max-height:74vh;overflow:auto;background:#fff;border:1px solid #dfe6ee;border-radius:12px;padding:8px;position:sticky;top:8px}
      .smpA ul{list-style:none;margin:0;padding:0 0 0 10px}.smpA>ul{padding:0}.smpA button{display:flex;gap:6px;justify-content:space-between;align-items:center;width:100%;border:0;background:none;text-align:left;padding:5px 7px;border-radius:8px;font:inherit;font-size:13px;color:#263b52;cursor:pointer}
      .smpA button:hover{background:#eef4fb}.smpA button.on{background:#e3f0ff;color:#0d47a1;font-weight:700}.smpA button span{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.smpA em{font-style:normal;font-size:11px;color:#607d8b;background:#eef2f6;border-radius:999px;padding:0 6px;flex:none}
      .smpbar{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:8px}.smpbar .b{width:auto;min-width:0;padding:6px 10px}.smpan{font-size:18px;color:var(--az,#0d47a1);min-width:48px;text-align:center}
      .smpbar input[type=search]{flex:1 1 180px;min-width:0;min-height:36px;border:1px solid #cfd9e5;border-radius:10px;padding:0 10px;font:inherit}.smpcu{font-size:12px;color:#607d8b}
      .smpmiga{font-size:12px;color:#607d8b;margin:0 0 6px}.smpmiga button{border:0;background:none;color:#1565c0;cursor:pointer;font:inherit;padding:0}
      .smpley{display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-bottom:8px}.smpsep{width:1px;height:20px;background:#cfd9e5;margin:0 4px}
      .smpc{display:inline-flex;gap:5px;align-items:center;border:1px solid #dfe6ee;background:#fff;border-radius:999px;padding:3px 9px 3px 4px;font:inherit;font-size:12px;color:#33475b;cursor:pointer}.smpc.on{border-color:#1565c0;background:#e3f0ff;font-weight:700}
      .smpe{display:inline-grid;place-items:center;min-width:20px;height:20px;border-radius:6px;color:#fff;font-size:12px;font-weight:700;font-style:normal}
      .smpw{max-height:72vh;overflow:auto;overscroll-behavior:contain}.smpg{--mw:300px;--nw:53}.smpg col{width:26px}.smpg col.smpc0{width:var(--mw)}table.smpg{table-layout:fixed;min-width:0;width:max(100%,calc(var(--mw) + var(--nw)*26px))}
      .smpg th.pmpi{font-weight:400;min-width:var(--mw);max-width:var(--mw);width:var(--mw);box-sizing:border-box;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;border-right:2px solid #c7d7ea}
      .smpg thead th{height:22px}.smpg thead tr:nth-child(2) th{top:22px}.smpg thead th.pmpi{padding:0 18px 0 10px;font-weight:600;cursor:default;z-index:5}
      .smpg tbody tr[data-id] th.pmpi{height:38px;padding:3px 8px 3px 36px}.smpg tbody tr[data-id]:hover th.pmpi{background:#f5faff}
      .smpg tbody th.pmpi b{display:block;overflow:hidden;text-overflow:ellipsis;font-weight:600;font-size:12.5px;line-height:1.25}
      .smpg tbody tr[data-id] th.pmpi>span{display:block;overflow:hidden;text-overflow:ellipsis;color:#546e7a;font-size:11.5px;line-height:1.25}
      .smpg tbody tr[data-id] th.pmpi>.pmpf{position:absolute;left:5px;top:50%;transform:translateY(-50%);min-width:24px;padding:2px 2px;box-sizing:border-box}
      .smpg th.pmpi b .smpcr{margin-right:4px}.smpcod{display:inline-block;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:10.5px;font-weight:500;color:#455a64;background:#eef2f6;border-radius:5px;padding:0 5px;margin-right:5px;vertical-align:1px}
      .smpg td.c{height:38px}.smpg tr.gr td{height:30px}
      .smpcg tr.sis th.pmpi{background:#e3f0fd;font-weight:700;color:var(--az,#0d47a1);height:28px;padding:0 8px}.smpcg tr.sis td{background:#f5f8fc;height:28px}.smpcg td.c.on{font-size:10px;font-weight:700}.smpcg thead th.act,.smpcg td.act{outline:0;box-shadow:inset 2px 0 0 #e53935,inset -2px 0 0 #e53935}
      #main.smpRaiz .fbar{position:static}   /* la grilla ya tiene su cabecera fija: la barra de filtros no debe quedar flotando encima */
      .smprz{position:absolute;top:0;right:0;bottom:0;width:16px;cursor:col-resize;touch-action:none;z-index:6;outline:none}
      .smprz::before{content:'';position:absolute;top:3px;right:3px;border-left:6px solid transparent;border-right:6px solid transparent;border-top:9px solid var(--az,#0d47a1);filter:drop-shadow(0 1px 0 #fff)}
      .smprz::after{content:'';position:absolute;top:14px;bottom:3px;right:8px;width:2px;border-radius:1px;background:#9fb3c8;transition:background .15s}
      .smprz:hover::after,.smprz.on::after,.smprz:focus-visible::after{background:var(--az,#0d47a1)}
      body.smprzon,body.smprzon *{cursor:col-resize!important;user-select:none!important}
      @media (pointer:coarse){.smprz{width:26px}.smprz::before{right:8px}.smprz::after{right:13px}}
      .smpg thead th.sw{cursor:pointer;min-width:22px;font-weight:600}.smpg thead th.act,.smpg td.act{box-shadow:inset 2px 0 0 #e53935,inset -2px 0 0 #e53935}.smpg .pm{border-left:1px solid #b9c9db}
      .smpg td.c{cursor:pointer}.smpg td.c.v:hover{background:#e3f2fd}.smpg td.c.dim{opacity:.25}.smpg td.c.on{border-radius:5px}
      .smpg tr.gr{cursor:pointer}.smpg tr.gr th.pmpi{background:#e3f0fd;font-weight:700;color:var(--az,#0d47a1);height:30px;padding:0 8px}.smpg tr.gr td{font-size:10px;color:#fff;font-weight:700}.smpg tr.gr em{font-style:normal;font-size:11px;color:#607d8b;font-weight:400}
      .smpley2{font-size:12px;color:#546e7a;margin:0 0 8px}.smpley2 i{display:inline-block;width:10px;height:10px;border-radius:3px;margin:0 4px 0 10px}.smpley2 i:first-child{margin-left:0}
      .smpcal{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:10px}.smpcm{background:#fff;border:1px solid #dfe6ee;border-radius:12px;padding:10px}.smpcm.act{border-color:#1e88e5;box-shadow:0 0 0 1px #1e88e5}
      .smpcm h3{margin:0 0 6px;display:flex;justify-content:space-between;align-items:baseline;font-size:15px}.smpcm h3 em{font-style:normal;font-size:11px;color:#607d8b;font-weight:400}
      .smpcw{display:grid;grid-template-columns:34px 44px 1fr 40px;gap:6px;align-items:center;width:100%;border:0;background:none;padding:3px 4px;border-radius:8px;font:inherit;font-size:12px;cursor:pointer;text-align:left}.smpcw:hover{background:#eef4fb}.smpcw.hoy{background:#fff3e0}
      .smpcw .ns{font-weight:700;color:#1e3a5f}.smpcw .rg{color:#607d8b}.smpcw .nt{text-align:right;color:#455a64}.br{display:flex;height:10px;border-radius:5px;overflow:hidden;background:#eef2f6}.br i{display:block;height:100%}
      .smpit{padding:6px 0;border-top:1px solid #eef2f6}
      .smpind{display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:12px;margin-top:12px}.smpind .tarjeta{margin:0}.smpind .tarjeta.an{grid-column:1/-1}.smpind h3{margin:0 0 6px}
      .smpsv{width:100%;height:auto;display:block}.smpsv.t2 .gt{font-size:11px}.smpsv .gl{stroke:#e3e9f0;stroke-width:1}.smpsv .gt{font-size:8px;fill:#607d8b}.smpsv .gb{font-weight:700;fill:#e53935}.smpsv .ghoy{fill:#fff3e0}.smpsv .tl{stroke:#5e35b1;stroke-width:1.5;stroke-dasharray:4 3}.smpsv rect[data-w]{cursor:pointer}
      .smphb{display:grid;grid-template-columns:minmax(120px,1fr) 2fr 44px;gap:8px;align-items:center;width:100%;border:0;background:none;padding:5px 4px;border-radius:8px;font:inherit;font-size:13px;cursor:pointer;text-align:left}.smphb:hover{background:#eef4fb}
      .smphb .hn{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.smphb em{font-style:normal;font-size:11px;color:#607d8b;margin-left:6px}.smphb .hp{text-align:right;font-weight:700}
      table.smptq{width:100%;border-collapse:collapse;font-size:13px}.smptq th,.smptq td{padding:5px 8px;border-bottom:1px solid #eef2f6;text-align:center}.smptq tbody th{text-align:left;font-weight:600}
      .smpfq{display:flex;gap:10px;flex-wrap:wrap}.smpfq div{display:flex;gap:6px;align-items:center;border:1px solid #dfe6ee;border-radius:10px;padding:6px 10px}.smpfq span{font-size:12px;color:#607d8b}
      .smpchips{display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin-bottom:8px}.smpchips .b{width:auto;margin-left:auto;padding:6px 12px}.smpchips .chip.activo{background:var(--kc);border-color:var(--kc);color:#fff}
      table.smpl{width:100%;border-collapse:collapse;font-size:13px}.smpl th,.smpl td{padding:6px 8px;border-bottom:1px solid #eef2f6;text-align:left;vertical-align:top}.smpl thead th{background:#e8f1fb;color:#0d47a1;position:sticky;top:0}.smpl tbody tr{cursor:pointer}.smpl tbody tr:hover{background:#f5f9ff}
      table.smprt{width:100%;border-collapse:collapse;font-size:13px}.smprt th,.smprt td{padding:6px 4px;border-bottom:1px solid #eef2f6;text-align:center}.smprt thead th{background:#e8f1fb;color:#0d47a1}.smprt thead small{display:block;font-weight:400;color:#607d8b}
      .smprt tbody th{text-align:left;font-weight:400;padding-left:8px}.smprt tbody th span{color:#546e7a}.smprt .hoy{background:#fff3e0}.smprt .fuera{opacity:.35}.smprt input{width:22px;height:22px}
      .smpcr{display:inline-grid;place-items:center;min-width:18px;height:18px;border-radius:5px;font-style:normal;font-size:11px;font-weight:800;padding:0 3px;flex:none;vertical-align:middle}
      .smpA em.smpcr{border-radius:5px;padding:0 3px;font-size:11px}
      .smpn{display:flex;align-items:center;gap:2px}.smpA .smpn>button{flex:1 1 0;min-width:0;width:auto}.smpA button.vac span{color:#90a4ae;font-style:italic}
      .smpA .smpx{display:flex;flex:none}.smpA.ed{min-width:300px}.smpA .smpx button{width:auto;min-width:22px;height:24px;padding:0 3px;justify-content:center;color:#1565c0;font-weight:700}.smpA .smpx button.si{background:#c62828;color:#fff;font-size:11px;padding:0 6px}
      .smpAh{display:flex;gap:6px;align-items:center;flex-wrap:wrap;padding:2px 2px 8px;margin-bottom:6px;border-bottom:1px solid #eef2f6}.smpA .smpAh button{width:auto;border:1px solid #cfd9e5;padding:3px 8px;font-size:12px;color:#1565c0;font-weight:600}
      .smpsw{display:inline-flex;gap:6px;align-items:center;font-size:13px;font-weight:700;color:#1e3a5f;cursor:pointer;margin-right:auto}
      .smpA .smpsw input{width:34px;height:18px;min-height:0;padding:0;border:0;box-shadow:none;margin:0;appearance:none;-webkit-appearance:none;background:#cfd9e5;border-radius:999px;position:relative;cursor:pointer;transition:background .15s;flex:none}
      .smpsw input::after{content:'';position:absolute;top:2px;left:2px;width:14px;height:14px;border-radius:50%;background:#fff;transition:left .15s}.smpsw input:checked{background:var(--az3,#1e88e5)}.smpsw input:checked::after{left:18px}
      .smpsw input:focus-visible{outline:2px solid #0d47a1;outline-offset:2px}
      .smpA .aviso{margin:0 0 6px;font-size:12px;padding:6px 8px}
      .smpin{width:100%;min-height:30px;border:2px solid #1e88e5;border-radius:8px;padding:0 8px;font:inherit;font-size:13px;margin:2px 0;box-sizing:border-box}
      .smpmiga button.smpiru,.smpmiga span.smpiru{display:inline-flex;gap:5px;align-items:center;border:1px solid #cfd9e5;border-radius:999px;padding:2px 9px;margin-left:8px;background:#fff;color:#1e3a5f;font-weight:600}
      .smpmv{display:flex;gap:8px;align-items:center;justify-content:space-between;padding:6px 0;border-top:1px solid #eef2f6}.smpmv .b{width:auto;flex:none;padding:6px 12px}
      .smpres{background:#f5f8fc;border:1px solid #dfe6ee;border-radius:10px;padding:10px 12px;margin:8px 0;font-size:14px;line-height:1.7}.smpley .mini{margin:0}
      @media (max-width:760px){.smp{display:block}.smpA,.smpA.ed{position:static;max-height:260px;margin-bottom:8px;width:auto!important;min-width:0;max-width:none;resize:none}.smprt tbody th{min-width:150px}}`;
    document.head.appendChild(st);
  }
  Nucleo.pestana({ id: 'preventivos', titulo: 'Preventivos', orden: 30, cap: 'preventivos.ver', icono: 'reloj', desc: 'Mapa del año, calendario, indicadores, rutina diaria, órdenes de la semana y planes especiales', render: async (el) => {
    estilos();
    const tabs = [['mapa', 'Mapa del año'], ['calendario', 'Calendario'], ['indicadores', 'Indicadores'], ['lista', 'Lista'], ['rutina', 'Rutina diaria'], ['semana', 'Órdenes'], ['realizados', 'Realizados'],
      ['cronograma', 'Cronograma anual'], ...(puede('preventivos.relevar') ? [['relevamiento', 'Relevamiento']] : []), ['especiales', 'Planes especiales']];
    if (!tabs.some((t) => t[0] === PV.tab)) PV.tab = 'mapa';
    // 2.3.0: cabecera con la semana en curso, como el SMP del sistema anterior
    const RI = { volver: '<path d="M19 12H5M11 6l-6 6 6 6"/>', arbol: '<rect x="3" y="3" width="7" height="5" rx="1"/><rect x="14" y="10" width="7" height="5" rx="1"/><rect x="14" y="17" width="7" height="4" rx="1"/><path d="M6.5 8v11H14M6.5 12.5H14"/>',
      mapa: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M9 4v16M15 4v16"/>', calendario: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>', indicadores: '<path d="M4 20V10M10 20V4M16 20v-7M21 20H3"/>',
      lista: '<path d="M8 6h13M8 12h13M8 18h13M3.5 6h.01M3.5 12h.01M3.5 18h.01"/>', rutina: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>', semana: '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4V3h6v1M9 10h6M9 14h6"/>',
      realizados: '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l3 3 5-6"/>', cronograma: '<path d="M3 6h18M3 12h18M3 18h18M8 3v18"/>', relevamiento: '<path d="M4 20l4-1 11-11-3-3L5 16z"/>', especiales: '<path d="M12 3l2.6 5.6 6 .7-4.5 4.1 1.3 6-5.4-3.1-5.4 3.1 1.3-6L3.4 9.3l6-.7z"/>',
      buscar: '<circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.2-4.2"/>', nuevo: '<circle cx="12" cy="12" r="9"/><path d="M12 8v8M8 12h8"/>' };
    const RC = { mapa: 'Mapa', calendario: 'Calend.', indicadores: 'Indicad.', lista: 'Lista', rutina: 'Rutina', semana: 'Órdenes', realizados: 'Hechos', cronograma: 'Cronog.', relevamiento: 'Relev.', especiales: 'Espec.' };
    const rb = (k, t, tit, cl) => `<button type="button" data-rl="${k}" class="${cl || ''}" title="${tit}" aria-label="${tit}"><svg viewBox="0 0 24 24" aria-hidden="true">${RI[k]}</svg><span>${t}</span></button>`;
    const riel = `<nav class="smpRiel" aria-label="Menú de Preventivos">${rb('volver', 'Volver', 'Salir de pantalla completa')}${rb('arbol', 'Árbol', 'Mostrar u ocultar el árbol', 'sep')}
      ${tabs.map(([k, t], i) => rb(k, RC[k] || t, t, (k === PV.tab ? 'on' : '') + (i === tabs.length - 1 ? ' sep' : ''))).join('')}${rb('buscar', 'Buscar', 'Buscar equipo, parte o tarea')}${puede('preventivos.editar') ? rb('nuevo', 'Nuevo', 'Nuevo preventivo') : ''}<div class="rs">Sem<br>${W0}</div></nav>`;
    el.innerHTML = `${riel}<div class="smpH"><div class="smpHt"><b>Preventivos</b><span>Plan de mantenimiento preventivo</span></div>
        <button type="button" class="smpHw" id="pvHoy" title="Ir a las órdenes de esta semana">Semana ${W0} · ${rangoTxt(Y0, W0)}</button>
        <div class="smpHb">${puede('preventivos.editar') ? '<button type="button" id="pvNuevo">+ Nuevo preventivo</button>' : ''}<button type="button" id="pvPC" title="Usar toda la pantalla">${document.fullscreenElement ? 'Salir de pantalla completa' : 'Pantalla completa'}</button></div></div>
      <div class="pest">${tabs.map(([k, t]) => `<button data-t="${k}" class="${k === PV.tab ? 'activo' : ''}">${t}</button>`).join('')}</div><div id="pvC"></div>`;
    el.querySelectorAll('.pest button').forEach((b) => b.onclick = () => { PV.tab = b.dataset.t; Nucleo.ir('preventivos'); });
    el.querySelector('#pvHoy').onclick = () => { PV.anio = Y0; PV.semana = W0; PV.tab = 'semana'; Nucleo.ir('preventivos'); };
    const bn = el.querySelector('#pvNuevo'); if (bn) bn.onclick = () => panelTarea(null, Y0, () => Nucleo.ir('preventivos'));
    el.classList.add('smpRaiz'); const pc = el.querySelector('#pvPC');
    // 2.4.0: la pantalla completa es de toda la página (y Preventivos la ocupa entera), así las fichas laterales siguen abriendo encima
    pc.onclick = () => { if (document.fullscreenElement) document.exitFullscreen(); else document.documentElement.requestFullscreen?.().catch(() => {}); };
    if (!window.__pmpPC) { window.__pmpPC = 1; document.addEventListener('fullscreenchange', () => { const b = document.querySelector('#pvPC'); if (b) b.textContent = document.fullscreenElement ? 'Salir de pantalla completa' : 'Pantalla completa'; }); }
    const c = el.querySelector('#pvC');
    el.querySelectorAll('.smpRiel [data-rl]').forEach((b) => b.onclick = () => { const k = b.dataset.rl;
      if (k === 'volver') { if (document.fullscreenElement) document.exitFullscreen(); }
      else if (k === 'nuevo') panelTarea(null, Y0, () => Nucleo.ir('preventivos'));
      else if (k === 'arbol') { const a = el.querySelector('#smpArb'); if (a) a.click(); else { G.arbol = true; PV.tab = 'mapa'; Nucleo.ir('preventivos'); } }
      else if (k === 'buscar') { const q = el.querySelector('#smpQ'); if (q) { q.focus(); q.select(); } else { PV.tab = 'lista'; G.foco = true; Nucleo.ir('preventivos'); } }
      else { PV.tab = k; Nucleo.ir('preventivos'); } });
    if (['mapa', 'calendario', 'indicadores', 'lista', 'realizados'].includes(PV.tab)) return vistaAnio(c, PV.tab);
    if (PV.tab === 'rutina') return vistaRutina(c);
    if (PV.tab === 'semana') return vistaSemana(c);
    if (PV.tab === 'cronograma') return vistaCronograma(c);
    if (PV.tab === 'relevamiento') return vistaRelevamiento(c);
    return especiales(c);
  } });

  // ------------------------------------------------------------------ semana
  async function vistaSemana(c) {
    const r = await api('GET', `m/preventivos/pmp/semana?anio=${PV.anio}&semana=${PV.semana}`); const t = r.totales;
    const ed = puede('preventivos.registrar'); const sinOrden = r.equipos.filter((e) => !e.orden_id).length;
    c.innerHTML = `<div class="tarjeta"><div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;justify-content:space-between">
        <h2 style="margin:0">Semana ${r.semana} de ${r.anio} <small class="mini">· del ${dmy(r.desde)} al ${dmy(r.hasta)}</small></h2>
        <div class="pmpnav"><button class="b sec" id="swA" title="Semana anterior">‹ Anterior</button><button class="b sec" id="swH">Esta semana</button><button class="b sec" id="swS" title="Semana siguiente">Siguiente ›</button></div></div>
      ${kpis([{ t: 'Tareas', n: t.tareas, sub: `${r.equipos.length} equipos`, icono: 'reloj', color: '#1e88e5' }, { t: 'Hechas', n: t.hecha, sub: `${t.a_tiempo} dentro de la semana`, icono: 'ok', color: '#2e7d32' },
        { t: 'Pendientes', n: t.pendiente, icono: 'reloj', color: '#ef6c00' }, { t: 'No se hicieron', n: t.no_hecha, sub: 'con motivo', icono: 'alarmas', color: '#c62828' }, { t: 'No aplica', n: t.no_aplica, icono: 'modulo', color: '#546e7a' }, ...(t.dias_programados ? [{ t: 'Diarias', n: `${t.dias_hechos} de ${t.dias_programados}`, sub: 'días hechos', icono: 'ok', color: '#7e57c2' }] : [])])}
      ${sinOrden ? `<div class="pmpsin">${sinOrden} equipo(s) con tareas marcadas todavía sin orden. Las órdenes se generan solas desde el primer día de la semana${puede('preventivos.editar') ? '; también podés generarlas ahora.' : '.'}
        ${puede('preventivos.editar') ? '<div class="acciones" style="margin:6px 0 0"><button class="b" id="swG">Generar las órdenes de la semana</button></div>' : ''}<div id="swGM"></div></div>` : ''}
      ${r.equipos.length ? '' : '<p class="mini">No hay tareas marcadas para esta semana en el cronograma.</p>'}</div>
      ${r.equipos.map((e, i) => `<div class="tarjeta pmpeq" data-i="${i}"><h3>${h(e.activo_nombre || '')} <small class="mini">${h(e.activo_codigo || '')}</small></h3>
        <div class="mini">${h([e.sistema, e.ubicacion].filter(Boolean).join(' · '))}${e.orden_id ? ` · Orden <b>${h(e.numero || '')}</b> · ${h(({ abierta: 'abierta', hecha: 'cerrada', anulada: 'anulada' })[e.orden_estado] || e.orden_estado || '')}` : ' · <span class="et nar">sin orden todavía</span>'}</div>
        ${e.tareas.map((x) => `<div class="pmpt" data-t="${x.id}"><div class="tx">${etq(x.frecuencia)} <b>${h(x.parte || '')}</b>${x.parte ? ' · ' : ''}${h(x.preventivo)}${x.predictivo ? `<br><small class="mini">Predictivo: ${h(x.predictivo)}</small>` : ''}${x.personal ? `<small class="mini"> · ${h(x.personal)}</small>` : ''}
            ${x.usuario ? `<br><small class="mini">${h(x.usuario)} · ${h(fecha(x.actualizado))}</small>` : ''}</div>
          ${e.orden_id ? `<select ${ed ? '' : 'disabled'}>${RESN.map(([v, l]) => `<option value="${v}" ${x.resultado === v ? 'selected' : ''}>${l}</option>`).join('')}</select>
            ${x.dias ? `<input type="date" hidden value="${h(x.fecha_real || '')}">` : `<input type="date" title="Fecha real en que se hizo" value="${h(x.fecha_real || '')}" max="${hoyIso()}" ${ed ? '' : 'disabled'} ${x.resultado === 'hecha' ? '' : 'style="visibility:hidden"'}>`}
            <input class="nt" placeholder="Nota (obligatoria si no se hizo)" maxlength="300" value="${h(x.nota || '')}" ${ed ? '' : 'disabled'}>
            ${x.dias ? `<div class="pmpd" title="Marcá cada día en que se hizo">${x.dias.map((d, k) => `<label class="${d.en_rango ? '' : 'fuera'} ${d.fecha === hoyIso() ? 'hoy' : ''}" title="${dmy(d.fecha)}${d.en_rango ? '' : ' (fuera del año)'}">${DIAS[k]}<small>${d.fecha.slice(8)}</small><input type="checkbox" data-d="${k}" data-f="${d.fecha}" ${d.hecho ? 'checked' : ''} ${ed && d.en_rango && d.fecha <= hoyIso() ? '' : 'disabled'}></label>`).join('')}</div>` : ''}` : ''}</div>`).join('')}
        ${e.orden_id && ed ? `<div class="acciones"><button class="b" data-g="${e.orden_id}">Guardar</button><button class="b sec" data-todas="${i}">Todas hechas hoy</button></div><div class="mm"></div>` : ''}</div>`).join('')}`;
    const mover = () => { if (PV.semana < r.semanas) PV.semana++; else { PV.anio++; PV.semana = 1; } vistaSemana(c); };
    c.querySelector('#swA').onclick = async () => { if (PV.semana > 1) { PV.semana--; return vistaSemana(c); } PV.anio--; PV.semana = (await api('GET', `m/preventivos/pmp/semana?anio=${PV.anio}&semana=1`)).semanas; vistaSemana(c); };
    c.querySelector('#swS').onclick = mover;
    c.querySelector('#swH').onclick = () => { [PV.anio, PV.semana] = semanaDe(hoyIso()); vistaSemana(c); };
    const g = c.querySelector('#swG'); if (g) g.onclick = async () => { g.disabled = true; try { const x = await api('POST', 'm/preventivos/pmp/semana/generar', { anio: r.anio, semana: r.semana }); aviso(c.querySelector('#swGM'), 'ok', `${x.creadas} órdenes generadas.${x.errores.length ? ' Con problemas: ' + x.errores.map((e) => e.activo + ': ' + e.error).join(' · ') : ''}`); setTimeout(() => vistaSemana(c), 900); } catch (e) { aviso(c.querySelector('#swGM'), 'mal', e.message); g.disabled = false; } };
    c.querySelectorAll('.pmpt select').forEach((s) => s.onchange = () => { const f = s.parentElement.querySelector('input[type=date]'); if (f.hidden) return; f.style.visibility = s.value === 'hecha' ? 'visible' : 'hidden'; if (s.value === 'hecha' && !f.value) f.value = hoyIso() < r.desde ? r.desde : (hoyIso() > r.hasta ? r.hasta : hoyIso()); });
    const diaria = (d) => { const cs = [...d.querySelectorAll('.pmpd input')]; if (!cs.length) return; const en = cs.filter((x) => !x.closest('label').classList.contains('fuera')); const s = d.querySelector('select');
      if (en.every((x) => x.checked) && s.value !== 'no_aplica') s.value = 'hecha'; else if (s.value === 'hecha') s.value = 'pendiente'; };
    c.querySelectorAll('.pmpd input').forEach((x) => x.onchange = () => diaria(x.closest('.pmpt')));
    c.querySelectorAll('[data-todas]').forEach((b) => b.onclick = () => b.closest('.pmpeq').querySelectorAll('.pmpt').forEach((d) => {
      const s = d.querySelector('select'); const hoy = d.querySelector(`.pmpd input[data-f="${hoyIso()}"]`);
      if (d.querySelector('.pmpd')) { if (hoy && !hoy.disabled) { hoy.checked = true; diaria(d); } return; }
      if (s.value === 'pendiente') { s.value = 'hecha'; s.onchange(); } }));
    c.querySelectorAll('[data-g]').forEach((b) => b.onclick = async () => { const card = b.closest('.pmpeq'); const m = card.querySelector('.mm');
      const tareas = [...card.querySelectorAll('.pmpt')].map((d) => ({ tarea_id: +d.dataset.t, resultado: d.querySelector('select').value, fecha_real: d.querySelector('input[type=date]').value || null, nota: d.querySelector('.nt').value,
        ...(d.querySelector('.pmpd') ? { dias: [...d.querySelectorAll('.pmpd input')].map((x) => x.checked) } : {}) }));
      try { const x = await api('PUT', `m/preventivos/pmp/ordenes/${b.dataset.g}`, { tareas }); aviso(m, 'ok', `Guardado${x.pendientes ? `; quedan ${x.pendientes} pendientes` : '; todas resueltas'}.`); if (card.querySelector('.pmpd')) setTimeout(() => vistaSemana(c), 1200); } catch (e) { aviso(m, 'mal', e.message); } });
  }

  // el triángulo que corre la división de la columna de tareas (Mapa del año y Cronograma anual)
  function redimCol(v) { const tb = v.querySelector('.smpg'), rz = v.querySelector('.smprz'), caja = v.querySelector('.smpw'); if (!tb || !rz || !caja) return; const MW0 = window.innerWidth <= 760 ? 170 : 300;
        if (!G.mw) { try { G.mw = +localStorage.getItem('pmp_mapa_w') || 0; } catch (e) { /* sin almacenamiento */ } }
        const pon = (w, guardar) => { w = Math.round(Math.max(130, Math.min(w, 720, Math.max(180, caja.clientWidth - 120)))); tb.style.setProperty('--mw', w + 'px'); if (guardar) { G.mw = w; try { localStorage.setItem('pmp_mapa_w', w); } catch (e) { /* sin almacenamiento: no se recuerda */ } } return w; };
        pon(G.mw || MW0);
        rz.onpointerdown = (ev) => { ev.preventDefault(); ev.stopPropagation(); const x0 = ev.clientX, w0 = rz.parentElement.offsetWidth; let w = w0; rz.setPointerCapture(ev.pointerId); rz.classList.add('on'); document.body.classList.add('smprzon');
          rz.onpointermove = (e2) => { w = pon(w0 + e2.clientX - x0); };
          rz.onpointerup = rz.onpointercancel = () => { rz.onpointermove = rz.onpointerup = rz.onpointercancel = null; rz.classList.remove('on'); document.body.classList.remove('smprzon'); pon(w, true); }; };
        rz.ondblclick = (ev) => { ev.stopPropagation(); pon(MW0, true); }; rz.onclick = (ev) => ev.stopPropagation();
        rz.onkeydown = (ev) => { if (ev.key === 'ArrowLeft' || ev.key === 'ArrowRight') { ev.preventDefault(); pon(rz.parentElement.offsetWidth + (ev.key === 'ArrowRight' ? 16 : -16), true); } }; }
  // ------------------------------------------------------------------ cronograma anual (la grilla de la planilla)
  async function vistaCronograma(c) {
    const f = PV.f; const q = new URLSearchParams({ anio: PV.cAnio, ...Object.fromEntries(Object.entries(f).filter(([, v]) => v)) });
    const r = await api('GET', `m/preventivos/pmp/cronograma?${q}`); const ed = puede('preventivos.editar'); const N = r.semanas;
    const meses = []; r.meses.forEach((m, i) => { if (!meses.length || meses[meses.length - 1].m !== m) meses.push({ m, n: 1, i }); else meses[meses.length - 1].n++; });
    const filasHtml = []; let sis;
    r.tareas.forEach((t) => {
      if ((t.sistema ?? '') !== sis) { sis = t.sistema ?? ''; filasHtml.push(`<tr class="sis"><th class="pmpi">${h(sis || 'Sin sistema')}</th><td colspan="${N}"></td></tr>`); }
      const set = new Set(t.semanas_marcadas); const col = FRC[t.frecuencia] || ['', '#90a4ae', '#fff'];
      let celdas = ''; for (let w = 1; w <= N; w++) { const on = set.has(w); celdas += `<td class="c${ed ? ' ed' : ''}${on ? ' on' : ''}${w === r.actual ? ' act' : ''}" data-w="${w}" ${on ? `style="background:${col[1]};color:${col[2]}"` : ''}>${on ? (t.frecuencia || '•') : ''}</td>`; }
      filasHtml.push(`<tr data-id="${t.id}"><th class="pmpi" title="${h([t.activo_nombre, t.parte].filter(Boolean).join(' · ') + ' — ' + (t.preventivo || '') + (t.ubicacion ? ' (' + t.ubicacion + ')' : ''))}">${etq(t.frecuencia)}<b>${h(t.activo_nombre || '')}${t.parte ? ' · ' + h(t.parte) : ''}</b><span>${h(t.preventivo)}${t.ubicacion ? ' · ' + h(t.ubicacion) : ''}</span></th>${celdas}</tr>`);
    });
    const anios = [Y0 - 1, Y0, Y0 + 1, Y0 + 2];
    c.innerHTML = `<div class="tarjeta"><h2>Cronograma anual ${r.anio} <small class="mini">· ${N} semanas · ${r.tareas.length} tareas${r.actual ? ` · semana actual: ${r.actual}` : ''}</small></h2>
      <div class="mini" style="margin:6px 0">${Object.entries(FRC).map(([k, v]) => `${etq(k)} ${v[0]}`).join(' · ')}${ed ? ' · Tocá una celda para marcar o desmarcar esa semana; tocá la tarea para editarla o marcar el año desde una semana.' : ''}</div>
      <div class="acciones">${ed ? '<button class="b" id="cgN">Nueva tarea</button><button class="b sec" id="cgC">Copiar al año siguiente</button>' : ''}<button class="b sec" id="cgP">Imprimir</button></div><div id="cgM"></div>
      ${ed && r.tareas.length ? `<details class="desp" id="cgLote"><summary><span class="mas">＋</span>Marcar en bloque las ${r.tareas.length} tareas de esta vista</summary><div class="desp-c">
        <p class="mini">Filtrá primero (por ejemplo «Sin frecuencia» y un sistema o un equipo). Con frecuencia, el año ${r.anio} se marca desde la semana de inicio; sin frecuencia, se marca solo esa semana.</p>
        <div class="fgrid pmpfil"><div class="fcampo"><label>Frecuencia</label><select id="lgF"><option value="__igual">— sin cambiar —</option>${Object.entries(FRC).map(([k, v]) => `<option value="${k}">${v[0]}</option>`).join('')}<option value="">Quitar la frecuencia</option></select></div>
          <div class="fcampo"><label>Semana de inicio en ${r.anio}</label><input id="lgW" type="number" min="1" max="${N}" placeholder="1 a ${N}"></div></div>
        <div class="acciones"><button class="b" id="lgOk">Aplicar a las ${r.tareas.length} tareas</button></div><div id="lgM"></div></div></details>` : ''}
      ${r.tareas.length ? `<div class="pmpw smpw"><table class="pmpg smpg smpcg" style="--nw:${N}"><colgroup><col class="smpc0">${'<col>'.repeat(N)}</colgroup><thead><tr><th class="pmpi" rowspan="2">Equipo · parte · preventivo<span class="smprz" role="separator" aria-orientation="vertical" tabindex="0" aria-label="Ancho de la columna: arrastrá, o usá las flechas" title="Arrastrá para ensanchar o achicar la columna · doble clic: ancho original"></span></th>${meses.map((m) => `<th class="pm" colspan="${m.n}">${MESES[m.m - 1].slice(0, m.n > 2 ? 10 : 3)}</th>`).join('')}</tr>
        <tr>${Array.from({ length: N }, (_, i) => `<th class="${i + 1 === r.actual ? 'act' : ''}">${i + 1}</th>`).join('')}</tr></thead><tbody>${filasHtml.join('')}</tbody></table></div>`
        : '<p class="mini">No hay tareas con esos filtros. Se cargan con «Nueva tarea», desde «Relevamiento» o desde Configuración › Migración (hoja de cálculo).</p>'}</div>`;
    const re = () => vistaCronograma(c);
    redimCol(c);
    // 1.8.1 (parte 12): la barra de filtros del sistema anterior (año, sistema, ubicación, frecuencia, semanas, búsqueda)
    const fb = Nucleo.filtros(c, { titulo: 'Cronograma anual', icono: 'preventivos', sub: `— ${r.anio} · ${N} semanas`, memorizar: false,
      selects: [{ id: 'anio', t: 'Año', vacio: String(Y0), op: anios.filter((a) => a !== Y0).map((a) => [String(a), String(a)]) }, { id: 'sistema', t: 'Sistema', vacio: 'Todos los sistemas', op: r.sistemas.map((x) => [x, x]) },
        { id: 'ubicacion', t: 'Ubicación', vacio: 'Todas las ubicaciones', op: r.ubicaciones.map((x) => [x, x]) }, { id: 'frecuencia', t: 'Frecuencia', vacio: 'Toda frecuencia', op: [['-', 'Sin frecuencia'], ...Object.entries(FRC).map(([k, v]) => [k, v[0]])] },
        { id: 'marcas', t: 'Semanas marcadas', vacio: 'Con y sin semanas', op: [['0', 'Sin marcar'], ['1', 'Con semanas marcadas']] }],
      buscar: { ph: 'Equipo, parte o tarea' }, espera: 500, inicial: { anio: r.anio === Y0 ? '' : String(r.anio), sistema: f.sistema || '', ubicacion: f.ubicacion || '', frecuencia: f.frecuencia || '', marcas: f.marcas || '', q: f.q || '' },
      alCambiar: (F, que) => { PV.cAnio = +(F.anio || Y0); Object.assign(f, { sistema: F.sistema, ubicacion: F.ubicacion, frecuencia: F.frecuencia, marcas: F.marcas, q: F.q }); PV.focoQ = que === 'q'; re(); } });
    fb.contador(r.tareas.length, r.tareas.length === 1 ? 'tarea' : 'tareas');
    if (PV.focoQ) { PV.focoQ = false; const qi = fb.el.querySelector('[data-f=q]'); qi.focus(); qi.setSelectionRange(qi.value.length, qi.value.length); }
    c.querySelectorAll('tr[data-id] .pmpi').forEach((td) => td.onclick = () => panelTarea(r.tareas.find((t) => t.id === +td.parentElement.dataset.id), r.anio, re));
    if (ed) c.querySelectorAll('td.c.ed').forEach((td) => td.onclick = async () => {
      const id = +td.parentElement.dataset.id; const t = r.tareas.find((x) => x.id === id);
      try { const x = await api('POST', `m/preventivos/pmp/tareas/${id}/semana`, { anio: r.anio, semana: +td.dataset.w }); t.semanas_marcadas = x.semanas; const on = x.semanas.includes(+td.dataset.w);
        const col = FRC[t.frecuencia] || ['', '#90a4ae', '#fff']; td.classList.toggle('on', on); td.style.background = on ? col[1] : ''; td.style.color = on ? col[2] : ''; td.textContent = on ? (t.frecuencia || '•') : ''; }
      catch (e) { aviso(c.querySelector('#cgM'), 'mal', e.message); } });
    const bn = c.querySelector('#cgN'); if (bn) bn.onclick = () => panelTarea(null, r.anio, re);
    const lg = c.querySelector('#lgOk'); if (lg) lg.onclick = async () => { const fr = c.querySelector('#lgF').value, w = +c.querySelector('#lgW').value || 0; const m = c.querySelector('#lgM');
      if (fr === '__igual' && !w) return aviso(m, 'mal', 'Elegí una frecuencia, una semana de inicio o las dos.');
      if (!confirm(`¿Aplicar a las ${r.tareas.length} tareas de esta vista${fr === '' ? ' sin frecuencia' : fr !== '__igual' ? ` la frecuencia «${FRC[fr][0]}»` : ''}${w ? ` y marcar ${r.anio} desde la semana ${w}` : ''}? Las marcas puestas a mano se respetan.`)) return;
      try { const x = await api('POST', 'm/preventivos/pmp/tareas/lote', { ids: r.tareas.map((t) => t.id), frecuencia: fr, anio: r.anio, semana_inicio: w || null }); aviso(m, 'ok', `${x.tareas} tareas: ${x.frecuencia} con frecuencia nueva, ${x.marcadas} marcadas.`); setTimeout(re, 900); } catch (e) { aviso(m, 'mal', e.message); } };
    const bc = c.querySelector('#cgC'); if (bc) bc.onclick = async () => { if (!confirm(`¿Armar el cronograma de ${r.anio + 1} copiando la semana de inicio de cada tarea de ${r.anio}? Las tareas que ya tienen semanas en ${r.anio + 1} no se tocan.`)) return;
      try { const x = await api('POST', 'm/preventivos/pmp/copiar', { anio: r.anio }); aviso(c.querySelector('#cgM'), 'ok', `Cronograma ${x.anio}: ${x.tareas} tareas copiadas${x.ya_tenian ? `; ${x.ya_tenian} ya tenían semanas y no se tocaron` : ''}.`); } catch (e) { aviso(c.querySelector('#cgM'), 'mal', e.message); } };
    c.querySelector('#cgP').onclick = () => { document.querySelectorAll('.soloimp').forEach((e) => e.remove()); const d = document.createElement('div'); d.className = 'imprimible soloimp';
      d.innerHTML = `<style>@page{size:A3 landscape;margin:8mm}.pmpg{font-size:8px}.pmpg .pmpi{min-width:160px}table.smpg{table-layout:auto;width:100%}.smpg th.pmpi,.smpg tbody tr[data-id] th.pmpi{white-space:normal;max-width:none;width:auto;height:auto;position:static}.smpg tbody tr[data-id] th.pmpi>.pmpf{position:static;transform:none;margin-right:4px}.smpg th.pmpi b,.smpg tbody tr[data-id] th.pmpi>span{display:inline;overflow:visible}.smprz{display:none}.smpg td.c{height:auto}</style><h1>Cronograma de mantenimiento preventivo ${r.anio}</h1><div>${h(Nucleo.sesion?.nodo?.nombre || '')} · ${r.tareas.length} tareas · impreso el ${fecha(new Date().toISOString())}</div>${c.querySelector('.pmpw')?.innerHTML || ''}`;
      document.body.appendChild(d); window.print(); };
  }
  function panelTarea(t, anio, alGuardar, pre) {
    const nueva = !t; t = t || pre || {};
    const p = panel(nueva ? 'Nueva tarea preventiva' : `${t.activo_nombre} · ${t.preventivo}`, form([
      { n: 'activo', t: 'Equipo o instalación (ID unidad)', tipo: 'opciones', cargar: opcionesActivo, req: true, v: t.activo_id || '', vacio: '— elegí de la lista —', ancho: 'todo',
        ayuda: 'Los activos en servicio del Inventario. Si no está, dalo de alta en Inventario (o importá tu planilla) y volvé a abrir esta tarea' },
      { n: 'sistema', t: 'Sistema', v: t.sistema || '', ph: 'Ej.: Eléctrico, Gases medicinales, Contraincendio' }, { n: 'ubicacion', t: 'Ubicación', v: t.ubicacion || '', ph: 'Ej.: Edificio Central' },
      { n: 'instalacion', t: 'Instalación', v: t.instalacion || '' }, { n: 'sector', t: 'Sector', v: t.sector || '' }, { n: 'categoria', t: 'Categoría', v: t.categoria || '' },
      { n: 'parte', t: 'Parte o componente', v: t.parte || '', ph: 'Ej.: Motor / Rodamientos' }, { n: 'preventivo', t: 'Tarea preventiva', req: true, v: t.preventivo || '' },
      { n: 'predictivo', t: 'Predictivo', v: t.predictivo || '' }, { n: 'personal', t: 'Personal', v: t.personal || '', ph: 'Técnico, Operador, Empresa tercerizada' },
      { n: 'hoja_vida', t: 'Hoja de vida', v: t.hoja_vida || '' }, { n: 'inspeccion', t: 'Inspección', v: t.inspeccion || '', ph: 'Ej.: Ruta' }, { n: 'insumos', t: 'Insumos', v: t.insumos || '' },
      { n: 'frecuencia', t: 'Frecuencia', tipo: 'select', op: [['', '— sin frecuencia (marcar a mano) —'], ...Object.entries(FRC).map(([k, v]) => [k, `${v[0]} (cada ${({ D: 1, SM: 1, Q: 2, M: 4, B: 8, T: 13, S: 26, A: 52, '2A': 104, C: 17, '11S': 11 })[k]} semana${k === 'D' || k === 'SM' ? '' : 's'})`])], v: t.frecuencia || '' },
      { n: 'responsable', t: 'Empresa responsable', tipo: 'opciones', cargar: organizaciones, vacio: '— sin asignar —', v: t.responsable || '' },
      ...(nueva ? [{ n: 'semana_inicio', t: `Primera semana en ${anio}`, tipo: 'number', ph: '1 a 53', ayuda: 'Desde ahí se marcan las siguientes según la frecuencia' }]
        : [{ n: 'activa', t: 'Estado', tipo: 'select', op: [['1', 'Activa'], ['0', 'Dada de baja (no genera órdenes)']], v: String(+t.activa) }])], nueva ? 'Crear tarea' : 'Guardar', async (d, m) => {
      const c = { ...d }; if (!nueva) { c.activa = d.activa === '1'; } else { if (d.semana_inicio) { c.anio = anio; c.semana_inicio = +d.semana_inicio; } else delete c.semana_inicio; }
      await api(nueva ? 'POST' : 'PUT', nueva ? 'm/preventivos/pmp/tareas' : `m/preventivos/pmp/tareas/${t.id}`, c); aviso(m, 'ok', 'Guardado.'); setTimeout(() => { Nucleo.cerrar(); alGuardar(); }, 600); },
      { alCargar: (f) => {   // al elegir el activo se completan sistema y ubicación si están vacíos
        const s = f.elements.activo; if (s.options.length <= 1) aviso(f.querySelector('.fmsg'), 'info', 'Todavía no hay activos en servicio: cargalos en Inventario (de a uno o importando una planilla).');
        s.addEventListener('change', () => { const d = DEVS[s.value]; if (!d) return;
          const sis = d.type?.coding?.[0]?.display || d.type?.text || ''; if (sis && !f.elements.sistema.value) f.elements.sistema.value = sis;
          if (d.location?.display && !f.elements.ubicacion.value) f.elements.ubicacion.value = d.location.display; });
      } }));
    if (!nueva && puede('preventivos.editar')) {
      p.insertAdjacentHTML('beforeend', `<h3 style="margin-top:14px">Cronograma ${anio}</h3><p class="mini">Semanas marcadas: ${t.semanas_marcadas.length ? t.semanas_marcadas.join(', ') : 'ninguna'}.</p>
        <div class="fgrid pmpfil"><div class="fcampo"><label>Marcar el año desde la semana</label><input id="ptW" type="number" min="1" max="54" value="${t.semanas_marcadas[0] || ''}"></div></div>
        <div class="acciones"><button class="b sec" id="ptM">Marcar según la frecuencia</button></div><div id="ptMM"></div>`);
      p.querySelector('#ptM').onclick = async () => { try { const x = await api('POST', `m/preventivos/pmp/tareas/${t.id}/marcar`, { anio, semana_inicio: +p.querySelector('#ptW').value }); aviso(p.querySelector('#ptMM'), 'ok', `Semanas: ${x.semanas.join(', ')}.`); alGuardar(); } catch (e) { aviso(p.querySelector('#ptMM'), 'mal', e.message); } };
    }
  }

  // ------------------------------------------------------------------ 2.3.0 · vistas del año, como el SMP del sistema anterior: Mapa del año, Calendario, Indicadores, Lista y Realizados
  const EST = { h: ['✓', 'Hecho', '#2e7d32'], a: ['!', 'Atrasado', '#c62828'], n: ['✗', 'No se hizo', '#6d4c41'], x: ['–', 'No aplica', '#90a4ae'], p: ['•', 'Programado', '#1e88e5'] };
  const RUT = { D: 1, SM: 1 };   // diarias y semanales: van a «Rutina diaria», no al mapa
  const G = { anio: Y0, ruta: [], q: '', frec: {}, est: {}, chip: 'todos', cerr: {}, arbol: window.innerWidth > 760, centrar: true, mw: +(localStorage.getItem('pmp_mapa_w') || 0), crit: {}, editar: false, edit: null, quitar: null, avA: null, aw: +(localStorage.getItem('pmp_arbol_w') || 0) };
  const norm = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  const MES3 = MESES.map((m) => m.slice(0, 3).toLowerCase());
  const rangoSem = (anio, w) => { const e = new Date(anio, 0, 1, 12); const c = (e.getDay() + 6) % 7; let a = new Date(anio, 0, 1 + (w - 1) * 7 - c, 12), b = new Date(anio, 0, 7 + (w - 1) * 7 - c, 12);
    if (a < e) a = e; const u = new Date(anio, 11, 31, 12); if (b > u) b = u; return [a, b]; };
  const rangoTxt = (anio, w) => { const [a, b] = rangoSem(anio, w); return `${a.getDate()}${a.getMonth() !== b.getMonth() ? ' ' + MES3[a.getMonth()] : ''} al ${b.getDate()} ${MES3[b.getMonth()]}`; };
  async function datosAnio() {
    const r = await api('GET', `m/preventivos/pmp/mapa?anio=${G.anio}`); const porId = {};
    r.filas = r.tareas.map((t) => { const f = { t, c: {}, ruta: [t.sistema || 'Sin sistema', t.ubicacion || 'Sin ubicación', t.activo_nombre || t.activo_codigo || 'Sin equipo'],
      idx: norm([t.activo_nombre, t.activo_codigo, t.sistema, t.ubicacion, t.instalacion, t.sector, t.categoria, t.parte, t.preventivo, t.predictivo, t.personal, t.responsable].filter(Boolean).join(' ')) }; porId[t.id] = f; return f; });
    r.celdas.forEach(([id, w, e, fr, us, nt, num, dias]) => { const f = porId[id]; if (f) f.c[w] = { e, fr, us, nt, num, dias }; });
    r.iruM = {}; (r.iru || []).forEach((x) => { r.iruM[x.ruta.join(SEP)] = x; });
    r.filas.forEach((f) => { f.t.semanas_marcadas = Object.keys(f.c).map(Number); const i = iruDe(r, f.ruta); f.crit = i ? i.x.banda : ''; });
    return r;
  }
  const enRuta = (f, ruta) => ruta.every((x, i) => f.ruta[i] === x);
  const visibles = (r, conRutina, sinRuta, sinCrit) => { const pal = norm(G.q).split(/\s+/).filter(Boolean); const ff = Object.keys(G.frec); const fc = sinCrit ? [] : Object.keys(G.crit);
    return r.filas.filter((f) => (conRutina || !RUT[f.t.frecuencia]) && (sinRuta || enRuta(f, G.ruta)) && (!ff.length || G.frec[f.t.frecuencia || '-']) && (!fc.length || G.crit[f.crit]) && pal.every((p) => f.idx.includes(p))); };
  // ---- 2.4.0 · criticidad por rama (IRU) y árbol editable, como el SMP del sistema anterior
  const SEP = '\x1f', SINR = ['Sin sistema', 'Sin ubicación', 'Sin equipo'];
  const CRC = { A: ['#c62828', '#fff', 'inmediata'], B: ['#ef6c00', '#fff', 'lo antes posible'], C: ['#f9a825', '#3e2723', 'urgente'], D: ['#2e7d32', '#fff', 'rutina'] };
  const IRUR = { 1: 5, 2: 4, 3: 2, 4: 1 };
  const iruCalc = (x) => { const tot = +x.f + IRUR[+x.nfpa] + +x.m + +x.a; const b = tot >= 18 ? 'A' : tot >= 14 ? 'B' : tot >= 10 ? 'C' : 'D'; return { r: IRUR[+x.nfpa], total: tot, base: b, banda: x.red && b !== 'D' ? String.fromCharCode(b.charCodeAt(0) + 1) : b }; };
  const iruDe = (r, ruta) => { for (let n = ruta.length; n > 0; n--) { const x = r.iruM[ruta.slice(0, n).join(SEP)]; if (x) return { x, propio: n === ruta.length, de: ruta.slice(0, n) }; } return null; };
  const crI = (b, t) => (b && CRC[b] ? `<em class="smpcr" style="background:${CRC[b][0]};color:${CRC[b][1]}" title="${h(t || `Criticidad ${b} · prioridad ${CRC[b][2]}`)}">${b}</em>` : '');
  const sg = (n) => (n > 0 ? '+' : '') + n;
  const iruTxt = (x) => `F ${x.f} · M ${x.m} · A ${sg(+x.a)}`;
  const reRuta = (de, a) => { if (de.every((x, i) => G.ruta[i] === x)) G.ruta = [...a, ...G.ruta.slice(de.length)]; };
  const grupoDe = (f) => f.ruta[Math.min(G.ruta.length, f.ruta.length - 1)];
  const cuenta = (filas, N) => { const t = Array.from({ length: N + 1 }, () => ({ p: 0, a: 0, h: 0, n: 0 })); filas.forEach((f) => { for (const w in f.c) { const c = f.c[w]; if (t[w] && t[w][c.e] !== undefined) t[w][c.e]++; } }); return t; };
  const irSemana = (anio, w) => { PV.anio = anio; PV.semana = w; PV.tab = 'semana'; Nucleo.cerrar(); Nucleo.ir('preventivos'); };
  function arbolHtml(r) {
    const pe = puede('preventivos.editar'), ed = G.editar && pe, kk = (p) => p.join(SEP), edk = G.edit ? kk(G.edit.ruta) : null;
    const nuevo = () => ({ h: {}, n: 0, t: 0 }); const raiz = nuevo();
    visibles(r, G.tabRut, true).forEach((f) => { let nd = raiz; nd.n++; f.ruta.forEach((k) => { nd = nd.h[k] || (nd.h[k] = nuevo()); nd.n++; }); });
    // editando se ven todas las ramas (también las que el filtro esconde y las vacías); sin filtros, también las vacías
    r.filas.forEach((f) => { let nd = raiz; for (const k of f.ruta) { if (!nd.h[k]) { if (!ed) return; nd.h[k] = nuevo(); } nd = nd.h[k]; nd.t++; } });
    if (ed || !(Object.keys(G.frec).length + Object.keys(G.crit).length + (G.q ? 1 : 0))) (r.nodos || []).forEach((p) => { let nd = raiz; p.forEach((k) => { nd = nd.h[k] || (nd.h[k] = nuevo()); }); });
    const inp = (v, ph) => `<li><input type="text" class="smpin" maxlength="120" value="${h(v)}" placeholder="${h(ph)}" aria-label="${h(ph)}"></li>`;
    const rama = (nd, ruta) => Object.keys(nd.h).sort((a, b) => a.localeCompare(b, 'es', { numeric: true })).map((k) => { const r2 = [...ruta, k], L = r2.length, x = nd.h[k], hijos = Object.keys(x.h).length, k2 = kk(r2);
      if (G.edit && G.edit.tipo === 'ren' && edk === k2) return inp(k, 'Nuevo nombre (Enter guarda, Esc cancela)');
      const act = G.ruta.length >= L && r2.every((y, i) => G.ruta[i] === y), agrega = G.edit && G.edit.tipo === 'add' && edk === k2, propio = r.iruM[k2];
      const tools = ed ? `<span class="smpx">${L < 3 ? '<button type="button" data-ar="ren" title="Renombrar" aria-label="Renombrar">✎</button>' : ''}${L < 3 ? `<button type="button" data-ar="add" title="${L === 1 ? 'Agregar una ubicación adentro' : 'Agregar un preventivo en esta ubicación'}" aria-label="Agregar adentro">＋</button>` : ''}${L > 1 ? '<button type="button" data-ar="mov" title="Mover a otra rama, con todo lo de adentro" aria-label="Mover">⇄</button>' : ''}${!x.t && !hijos ? `<button type="button" data-ar="del" class="${G.quitar === k2 ? 'si' : ''}" title="Quitar la rama vacía" aria-label="Quitar">${G.quitar === k2 ? '¿Quitar?' : '−'}</button>` : ''}</span>` : '';
      return `<li><div class="smpn" data-r="${h(JSON.stringify(r2))}"><button type="button" class="${act && G.ruta.length === L ? 'on' : ''}${x.t ? '' : ' vac'}" data-ruta="${h(JSON.stringify(r2))}"${x.t ? '' : ' title="Rama vacía: todavía no tiene preventivos"'}><span>${hijos ? (act ? '▾ ' : '▸ ') : ''}${h(k)}</span>${propio ? crI(propio.banda, `IRU propio: ${iruTxt(propio)} = ${propio.total} · criticidad ${propio.banda}`) : ''}<em>${x.n}</em></button>${tools}</div>${(act && hijos) || agrega ? `<ul>${agrega ? inp('', 'Nombre de la ubicación') : ''}${rama(x, r2)}</ul>` : ''}</li>`; }).join('');
    const cab = pe ? `<div class="smpAh"><label class="smpsw" title="Agregar, renombrar, mover o quitar ramas del árbol"><input type="checkbox" id="smpEd" role="switch"${G.editar ? ' checked' : ''}><span>Editar</span></label>${ed ? '<button type="button" id="smpAdd" title="Agregar un sistema">＋ Sistema</button>' : ''}<button type="button" id="smpHis" title="Cambios del árbol: quién agregó, renombró, movió o quitó">Cambios</button></div>` : '';
    return `${cab}<div id="smpAm">${G.avA ? `<div class="aviso ${G.avA[0]}">${h(G.avA[1])}</div>` : ''}</div><button type="button" class="tod${G.ruta.length ? '' : ' on'}" data-ruta="[]"><span>Todos los sistemas</span><em>${raiz.n}</em></button><ul>${G.edit && G.edit.tipo === 'add' && !G.edit.ruta.length ? inp('', 'Nombre del sistema') : ''}${rama(raiz, [])}</ul>`;
  }
  function arbolEv(c, r, pintar, re) {
    const A = c.querySelector('.smpA'); if (!A) return; G.avA = null;
    if (window.innerWidth > 760) { if (G.aw) A.style.width = G.aw + 'px';
      if (window.ResizeObserver) new ResizeObserver(() => { const w = Math.round(A.getBoundingClientRect().width); if (w > 0 && Math.abs(w - (G.aw || 230)) > 2) { G.aw = w; try { localStorage.setItem('pmp_arbol_w', w); } catch (e) { /* sin almacenamiento: no se recuerda */ } } }).observe(A); }
    const enviar = async (cuerpo, despues, dondeMsg) => { try { const x = await api('POST', 'm/preventivos/pmp/arbol', cuerpo); G.edit = null; G.quitar = null; if (despues) despues(x); await re(); return true; }
      catch (e) { aviso(dondeMsg || c.querySelector('#smpAm'), 'mal', e.message); return false; } };
    const sw = A.querySelector('#smpEd'); if (sw) sw.onchange = () => { G.editar = sw.checked; G.edit = null; G.quitar = null; pintar(); };
    const hb = A.querySelector('#smpHis'); if (hb) hb.onclick = () => panelCambios();
    const ab = A.querySelector('#smpAdd'); if (ab) ab.onclick = () => { G.edit = { tipo: 'add', ruta: [] }; G.quitar = null; pintar(); };
    A.querySelectorAll('[data-ar]').forEach((b) => b.onclick = (ev) => { ev.stopPropagation(); const ruta = JSON.parse(b.closest('.smpn').dataset.r), k = ruta.join(SEP), t = b.dataset.ar, n = ruta[ruta.length - 1];
      if (t === 'ren') { G.edit = { tipo: 'ren', ruta }; G.quitar = null; pintar(); }
      else if (t === 'add') { if (ruta.length === 1) { G.edit = { tipo: 'add', ruta }; G.ruta = ruta; G.quitar = null; pintar(); } else panelTarea(null, r.anio, re, { sistema: ruta[0] === SINR[0] ? '' : ruta[0], ubicacion: ruta[1] === SINR[1] ? '' : ruta[1] }); }
      else if (t === 'mov') panelMover(r, ruta, enviar);
      else if (G.quitar !== k) { G.quitar = k; pintar(); }
      else enviar({ accion: 'quitar', ruta }, () => { if (ruta.every((x, i) => G.ruta[i] === x)) G.ruta = ruta.slice(0, -1); G.avA = ['ok', `Se quitó «${n}».`]; }); });
    const inp = A.querySelector('.smpin'); if (inp && G.edit) { const e = G.edit; let listo = false; inp.focus(); inp.select();
      inp.onkeydown = async (ev) => { if (ev.key === 'Escape') { ev.preventDefault(); ev.stopPropagation(); listo = true; G.edit = null; pintar(); return; } if (ev.key !== 'Enter') return; ev.preventDefault(); const n = inp.value.trim(); if (!n || listo) return; listo = true;
        const ok = e.tipo === 'add' ? await enviar({ accion: 'agregar', ruta: e.ruta, nombre: n }, (x) => { G.avA = ['ok', `Se agregó «${x.ruta[x.ruta.length - 1]}». Queda vacía hasta que le cargues preventivos.`]; })
          : await enviar({ accion: 'renombrar', ruta: e.ruta, nombre: n }, (x) => { reRuta(e.ruta, [...e.ruta.slice(0, -1), x.nombre]); G.avA = ['ok', `«${e.ruta[e.ruta.length - 1]}» ahora es «${x.nombre}» (${x.tareas} preventivos).`]; });
        if (!ok) { listo = false; inp.focus(); } };
      inp.onblur = () => { setTimeout(() => { if (!listo && G.edit === e && document.activeElement !== inp) { G.edit = null; pintar(); } }, 150); }; }
  }
  function panelMover(r, ruta, enviar) {
    const n = ruta[ruta.length - 1], L = ruta.length, pa = ruta.slice(0, -1).join(SEP), set = {};
    r.filas.forEach((f) => { const p = f.ruta.slice(0, L - 1); set[p.join(SEP)] = p; }); (r.nodos || []).forEach((p) => { if (p.length >= L - 1) { const q = p.slice(0, L - 1); set[q.join(SEP)] = q; } });
    const ds = Object.values(set).filter((p) => p.join(SEP) !== pa && !p.some((x, i) => x === SINR[i])).sort((a, b) => a.join(' ').localeCompare(b.join(' '), 'es', { numeric: true }));
    const p = panel(`Mover «${n}»`, `<p class="mini">Está en <b>${h(ruta.slice(0, -1).join(' › '))}</b>. Se mueve con todo lo que tiene adentro: sus preventivos, lo ya realizado y su IRU. Elegí ${L === 2 ? 'el sistema' : 'la ubicación'} de destino.</p>
      <div class="fcampo"><label for="mvQ">Buscar destino</label><input type="search" id="mvQ" placeholder="Escribí parte del nombre"></div><div id="mvL"></div><div id="mvM"></div>`);
    const lista = () => { const q = norm(p.querySelector('#mvQ').value); const l = ds.filter((d) => norm(d.join(' ')).includes(q));
      p.querySelector('#mvL').innerHTML = l.length ? l.slice(0, 200).map((d) => `<div class="smpmv"><span>${h(d.join(' › '))}</span><button type="button" class="b sec" data-i="${ds.indexOf(d)}">Mover acá</button></div>`).join('')
        : `<p class="mini">${ds.length ? 'Ningún destino coincide.' : 'No hay otro destino todavía: agregalo con «Editar» y el botón ＋.'}</p>`;
      p.querySelectorAll('[data-i]').forEach((b) => b.onclick = async () => { const d = ds[+b.dataset.i]; b.disabled = true;
        const ok = await enviar({ accion: 'mover', ruta, destino: d }, (x) => { reRuta(ruta, [...d, n]); G.avA = ['ok', `«${n}» ahora está en «${d.join(' › ')}» (${x.tareas} preventivos).`]; }, p.querySelector('#mvM'));
        if (ok) Nucleo.cerrar(); else b.disabled = false; }); };
    p.querySelector('#mvQ').oninput = lista; lista();
  }
  async function panelCambios() {
    const p = panel('Cambios del árbol', '<p class="mini">Cargando…</p>');
    try { const { cambios } = await api('GET', 'm/preventivos/pmp/arbol/historial'); const rt = (a) => `«${h((a || []).join(' › '))}»`;
      const que = (x) => { const d = x.despues || {}; return ({ agrego: () => `<b>Agregó</b> ${rt(x.ruta)}`, renombro: () => `<b>Renombró</b> ${rt(x.ruta)} a «${h(x.nombre)}» · ${x.tareas} preventivos`, movio: () => `<b>Movió</b> ${rt(x.ruta)} adentro de ${rt(x.destino)} · ${x.tareas} preventivos`,
        quito: () => `<b>Quitó</b> ${rt(x.ruta)}`, iru: () => `<b>IRU</b> de ${rt(x.ruta)}: ${iruTxt(d)} · NFPA ${d.nfpa}${d.red ? ' · ' + h(d.red) : ''} = ${d.total} · criticidad ${crI(d.banda)}`, iru_quitado: () => `<b>Quitó el IRU</b> de ${rt(x.ruta)}` })[x.accion]?.() || h(x.accion); };
      p.innerHTML = cambios.length ? `<p class="mini">Los últimos ${cambios.length} cambios, lo más nuevo primero.</p><div class="pmpw"><table class="smpl"><thead><tr><th>Cuándo</th><th>Quién</th><th>Qué cambió</th></tr></thead><tbody>${cambios.map((x) => `<tr style="cursor:default"><td style="white-space:nowrap">${dmy(x.ts.slice(0, 10))} ${h(x.ts.slice(11, 16))}</td><td>${h(x.por || '')}</td><td>${que(x)}</td></tr>`).join('')}</tbody></table></div>`
        : '<p class="mini">Todavía no hubo cambios en el árbol.</p>'; }
    catch (e) { aviso(p, 'mal', e.message); }
  }
  function panelIru(r, ruta, re) {
    const i = iruDe(r, ruta), x = i ? i.x : { f: 5, m: 3, a: 0, nfpa: 3, red: '' }, propio = !!(i && i.propio), n = ruta[ruta.length - 1];
    const sel = (id, t, ops, v) => `<div class="fcampo"><label for="${id}">${t}</label><select id="${id}">${ops.map(([k, tx]) => `<option value="${k}"${String(k) === String(v) ? ' selected' : ''}>${h(tx)}</option>`).join('')}</select></div>`;
    const nums = (a, b, ex, signo) => Array.from({ length: b - a + 1 }, (_, j) => [a + j, (signo ? sg(a + j) : String(a + j)) + (ex[a + j] ? ' · ' + ex[a + j] : '')]);
    const opF = nums(1, 10, { 1: 'apoyo, sin efecto en la atención', 5: 'afecta un servicio', 10: 'soporte vital' }), opM = nums(1, 5, { 1: 'casi no pide mantenimiento', 5: 'mantenimiento intensivo' });
    const opA = nums(-2, 2, { '-2': 'sin fallas', 0: 'normal', 2: 'fallas frecuentes' }, true);
    const p = panel(`IRU de «${n}»`, `<p class="mini">Rama: <b>${h(ruta.join(' › '))}</b>. ${i ? (propio ? 'Tiene IRU propio.' : `Hoy hereda el de «${h(i.de.join(' › '))}».`) : 'Todavía no tiene IRU ni lo hereda.'} Lo que guardes vale para esta rama y todo lo de adentro que no tenga el suyo.</p>
      <div class="fgrid">${sel('irF', 'Función (F), de 1 a 10', opF, x.f)}${sel('irN', 'Categoría NFPA 99 (da el riesgo R)', [[1, 'Categoría 1 · la falla puede causar muerte o lesión grave'], [2, 'Categoría 2 · puede causar una lesión menor'], [3, 'Categoría 3 · causa incomodidad, sin lesión'], [4, 'Categoría 4 · sin efecto en la atención']], x.nfpa)}
        ${sel('irM', 'Mantenimiento (M), de 1 a 5', opM, x.m)}${sel('irA', 'Antecedentes (A), de −2 a +2', opA, x.a)}${sel('irD', 'Redundancia', [['', 'Ninguna'], ['N+1', 'N+1 · hay un equipo de reserva (baja una banda)'], ['2N', '2N · todo duplicado (baja una banda)']], x.red || '')}</div>
      <div class="smpres" id="irR" aria-live="polite"></div><p class="mini">Bandas: A desde 18 · B de 14 a 17 · C de 10 a 13 · D menos de 10.</p>
      <div class="acciones"><button type="button" class="b" id="irG">Guardar el IRU</button>${propio ? '<button type="button" class="b sec" id="irQ">Quitar (heredar el de arriba)</button>' : ''}</div><div id="irM2"></div>`);
    const q = (id) => p.querySelector('#' + id), leer = () => ({ f: +q('irF').value, nfpa: +q('irN').value, m: +q('irM').value, a: +q('irA').value, red: q('irD').value });
    const res = () => { const d = leer(), k = iruCalc(d); q('irR').innerHTML = `NFPA ${d.nfpa}: IRU = F ${d.f} + R ${k.r} + M ${d.m} + A ${sg(d.a)} = <b>${k.total}</b> · banda ${crI(k.base)}${k.banda !== k.base ? ` → ${crI(k.banda)} por ${h(d.red)}` : ''} · prioridad <b>${CRC[k.banda][2]}</b>`; };
    p.querySelectorAll('select').forEach((e) => { e.onchange = res; }); res();
    const mandar = async (cuerpo, txt) => { try { await api('PUT', 'm/preventivos/pmp/iru', cuerpo); G.avA = ['ok', txt]; Nucleo.cerrar(); await re(); } catch (e) { aviso(q('irM2'), 'mal', e.message); } };
    q('irG').onclick = () => { const d = leer(); mandar({ ruta, ...d }, `IRU de «${n}» guardado: criticidad ${iruCalc(d).banda}.`); };
    if (propio) q('irQ').onclick = () => mandar({ ruta, borrar: true }, `«${n}» vuelve a heredar el IRU de arriba.`);
  }
  async function vistaAnio(c, cual) {
    let r; try { r = await datosAnio(); } catch (e) { c.innerHTML = `<div class="tarjeta"><p class="mini">No se pudo cargar el año: ${h(e.message)}</p></div>`; return; }
    G.tabRut = cual === 'lista' || cual === 'realizados';
    const frUsadas = [...new Set(r.filas.filter((f) => G.tabRut || !RUT[f.t.frecuencia]).map((f) => f.t.frecuencia || '-'))];
    const pintar = () => {
      const N = r.semanas; const filas = visibles(r, G.tabRut);
      const chipsF = Object.keys(FRC).concat(['-']).filter((k) => frUsadas.includes(k) || G.frec[k]).map((k) => `<button type="button" class="smpc${G.frec[k] ? ' on' : ''}" data-ff="${k}" role="checkbox" aria-checked="${G.frec[k] ? 'true' : 'false'}" title="Mostrar solo ${k === '-' ? 'las que no tienen frecuencia' : FRC[k][0].toLowerCase()} (podés tildar varias)">${k === '-' ? etq('') : etq(k)}<span>${k === '-' ? 'Sin frecuencia' : FRC[k][0]}</span></button>`).join('');
      const chipsE = cual === 'mapa' ? ['h', 'a', 'n', 'x'].map((k) => `<button type="button" class="smpc${G.est[k] ? ' on' : ''}" data-fe="${k}" role="checkbox" aria-checked="${G.est[k] ? 'true' : 'false'}" title="Mostrar solo los renglones con «${EST[k][1]}» en el año"><i class="smpe" style="background:${EST[k][2]}">${EST[k][0]}</i><span>${EST[k][1]}</span></button>`).join('') : '';
      const baseC = visibles(r, G.tabRut, false, true);
      const chipsC = (r.iru || []).length || Object.keys(G.crit).length ? '<span class="smpsep"></span><span class="mini">Criticidad</span>' + ['A', 'B', 'C', 'D'].map((k) => `<button type="button" class="smpc${G.crit[k] ? ' on' : ''}" data-fc="${k}" role="checkbox" aria-checked="${G.crit[k] ? 'true' : 'false'}" title="Mostrar solo criticidad ${k} · prioridad ${CRC[k][2]} (podés tildar varias)">${crI(k)}<span>${baseC.filter((f) => f.crit === k).length}</span></button>`).join('') : '';
      const iM = G.ruta.length ? iruDe(r, G.ruta) : null, iT = iM ? `${crI(iM.x.banda)} IRU: ${iruTxt(iM.x)}` : 'Cargar IRU', iH = iM && !iM.propio ? ` <span class="mini">heredado de «${h(iM.de[iM.de.length - 1])}»</span>` : '';
      const migaIru = !G.ruta.length ? '' : puede('preventivos.editar') ? `<button type="button" class="smpiru" id="smpIru" title="Índice de riesgo de la rama: de ahí sale la criticidad A–D">${iT}</button>${iH}` : iM ? `<span class="smpiru">${iT}</span>${iH}` : '';
      const hayF = Object.keys(G.frec).length + Object.keys(G.est).length + Object.keys(G.crit).length + (G.q ? 1 : 0) + G.ruta.length;
      c.innerHTML = `<div class="smp${G.arbol ? '' : ' sinarbol'}"><aside class="smpA${G.editar && puede('preventivos.editar') ? ' ed' : ''}" aria-label="Árbol por sistema">${arbolHtml(r)}</aside><div class="smpB">
        <div class="smpbar"><button type="button" class="b sec smpn" data-an="-1" aria-label="Año anterior">‹</button><b class="smpan">${r.anio}</b><button type="button" class="b sec smpn" data-an="1" aria-label="Año siguiente">›</button>
          ${r.anio !== Y0 ? `<button type="button" class="b sec" data-an="0">Volver a ${Y0}</button>` : ''}<button type="button" class="b sec" id="smpArb" aria-pressed="${G.arbol}">${G.arbol ? 'Ocultar árbol' : 'Árbol'}</button>
          <input type="search" id="smpQ" placeholder="Buscar equipo, parte o tarea" value="${h(G.q)}" aria-label="Buscar">
          <span class="smpcu" id="smpCu"></span>${hayF ? '<button type="button" class="b sec" id="smpLim">Quitar filtros</button>' : ''}</div>
        ${G.ruta.length ? `<div class="smpmiga">${['Todos', ...G.ruta].map((x, i) => `<button type="button" data-ruta="${h(JSON.stringify(G.ruta.slice(0, i)))}">${h(x)}</button>`).join(' › ')}${migaIru}</div>` : ''}
        <div class="smpley">${chipsF}${chipsE ? '<span class="smpsep"></span>' + chipsE : ''}${chipsC}</div><div id="smpV"></div></div></div>`;
      const v = c.querySelector('#smpV'); const cu = (t) => { c.querySelector('#smpCu').textContent = t; };
      if (!r.filas.length) v.innerHTML = `<div class="tarjeta"><p class="mini"><b>Todavía no hay preventivos cargados.</b> Se cargan con «+ Nuevo preventivo», desde «Relevamiento» o desde Configuración › Migración (hoja de cálculo).</p></div>`;
      else ({ mapa: pMapa, calendario: pCal, indicadores: pInd, lista: pLista, realizados: pReal })[cual](v, r, filas, N, cu);
      c.querySelectorAll('[data-ruta]').forEach((b) => b.onclick = () => { G.ruta = JSON.parse(b.dataset.ruta); G.quitar = null; if (window.innerWidth <= 760 && G.ruta.length === 3 && b.closest('.smpA')) G.arbol = false; pintar(); });
      c.querySelectorAll('[data-fc]').forEach((b) => b.onclick = () => { if (G.crit[b.dataset.fc]) delete G.crit[b.dataset.fc]; else G.crit[b.dataset.fc] = 1; pintar(); });
      const bi = c.querySelector('#smpIru'); if (bi) bi.onclick = () => panelIru(r, G.ruta, re);
      arbolEv(c, r, pintar, re); if (G.foco) { G.foco = false; c.querySelector('#smpQ')?.focus(); }
      c.querySelectorAll('[data-an]').forEach((b) => b.onclick = () => { G.anio = +b.dataset.an ? G.anio + +b.dataset.an : Y0; G.centrar = true; vistaAnio(c, cual); });
      c.querySelectorAll('[data-ff]').forEach((b) => b.onclick = () => { if (G.frec[b.dataset.ff]) delete G.frec[b.dataset.ff]; else G.frec[b.dataset.ff] = 1; pintar(); });
      c.querySelectorAll('[data-fe]').forEach((b) => b.onclick = () => { if (G.est[b.dataset.fe]) delete G.est[b.dataset.fe]; else G.est[b.dataset.fe] = 1; pintar(); });
      c.querySelector('#smpArb').onclick = () => { G.arbol = !G.arbol; pintar(); };
      const lim = c.querySelector('#smpLim'); if (lim) lim.onclick = () => { G.frec = {}; G.est = {}; G.crit = {}; G.q = ''; G.ruta = []; pintar(); };
      const qi = c.querySelector('#smpQ'); let tq; qi.oninput = () => { clearTimeout(tq); tq = setTimeout(() => { G.q = qi.value; pintar(); const n = c.querySelector('#smpQ'); n.focus(); n.setSelectionRange(n.value.length, n.value.length); }, 350); };
    };
    const re = () => vistaAnio(c, cual);
    // ---- Mapa del año: una fila por preventivo, una columna por semana
    function pMapa(v, r, filas0, N, cu) {
      const fe = Object.keys(G.est); const filas = fe.length ? filas0.filter((f) => Object.values(f.c).some((x) => G.est[x.e])) : filas0; const ed = puede('preventivos.editar');
      const nRut = r.filas.filter((f) => RUT[f.t.frecuencia]).length;
      cu(`${filas.length} de ${r.filas.length - nRut} preventivos en el mapa`);
      if (!filas.length) { v.innerHTML = '<div class="tarjeta"><p class="mini"><b>Ningún preventivo coincide.</b> Probá quitando filtros.</p></div>'; return; }
      const meses = []; r.meses.forEach((m) => { if (!meses.length || meses[meses.length - 1].m !== m) meses.push({ m, n: 1 }); else meses[meses.length - 1].n++; });
      const pm = (w) => (w > 1 && r.meses[w - 1] !== r.meses[w - 2] ? ' pm' : '');
      const grupos = {}; filas.forEach((f) => { (grupos[grupoDe(f)] ||= []).push(f); });
      const out = [];
      Object.keys(grupos).sort((a, b) => a.localeCompare(b, 'es', { numeric: true })).forEach((g) => {
        const fs = grupos[g], t = cuenta(fs, N), cer = !!G.cerr[g]; let mx = 1; for (let w = 1; w <= N; w++) mx = Math.max(mx, t[w].p + t[w].a + t[w].h + t[w].n);
        let cg = ''; for (let w = 1; w <= N; w++) { const x = t[w], tot = x.p + x.a + x.h + x.n; cg += `<td class="${w === r.actual ? 'act' : ''}${pm(w)}"${tot ? ` style="background:rgba(${x.a ? '211,47,47' : '21,101,192'},${(0.12 + 0.5 * tot / mx).toFixed(2)})" title="S${w}: ${tot} programados · ${x.h} hechos · ${x.a} atrasados"` : ''}>${tot || ''}</td>`; }
        out.push(`<tr class="gr" data-g="${h(g)}"><th class="pmpi"><span>${cer ? '▸' : '▾'}</span> ${h(g)} <em>${fs.length}</em></th>${cg}</tr>`);
        if (cer) return;
        fs.forEach((f) => { const t2 = f.t, col = FRC[t2.frecuencia] || ['', '#90a4ae', '#fff']; let cs = '';
          for (let w = 1; w <= N; w++) { const x = f.c[w], cl = `${w === r.actual ? 'act' : ''}${pm(w)}`;
            if (!x) cs += `<td class="c v ${cl}" data-w="${w}"></td>`;
            else { const dim = fe.length && !G.est[x.e] ? ' dim' : ''; const st = x.e === 'p' ? `background:repeating-linear-gradient(135deg,color-mix(in srgb,${col[1]} 34%,#fff) 0 3px,color-mix(in srgb,${col[1]} 16%,#fff) 3px 6px);color:${col[2] === '#fff' ? `color-mix(in srgb,${col[1]} 78%,#000)` : col[2]}` : x.e === 'a' ? `background:#fff;color:${EST.a[2]};box-shadow:inset 0 0 0 2px ${EST.a[2]}` : `background:${EST[x.e][2]};color:#fff`;
              cs += `<td class="c on e-${x.e} ${cl}${dim}" data-w="${w}" style="${st}" title="S${w} · ${EST[x.e][1]}${x.num ? ' · orden ' + h(x.num) : ''}">${x.e === 'p' || x.e === 'a' ? h(t2.frecuencia || '•') : EST[x.e][0]}</td>`; } }
          out.push(`<tr data-id="${t2.id}"><th class="pmpi" title="${h([t2.activo_codigo, t2.activo_nombre, t2.parte].filter(Boolean).join(' · ') + '\n' + t2.preventivo)}">${etq(t2.frecuencia)}<b>${crI(f.crit)}${t2.activo_codigo ? `<span class="smpcod">${h(t2.activo_codigo)}</span>` : ''}${h(t2.activo_nombre || '')}${t2.parte ? ' · ' + h(t2.parte) : ''}</b><span>${h(t2.preventivo)}</span></th>${cs}</tr>`); });
      });
      v.innerHTML = `${nRut ? `<p class="mini" style="margin:0 0 6px">${nRut} de rutina (diarias y semanales) se marcan en «Rutina diaria» y no ocupan el mapa.</p>` : ''}
        <div class="pmpw smpw"><table class="pmpg smpg" style="--nw:${N}"><colgroup><col class="smpc0">${'<col>'.repeat(N)}</colgroup><thead><tr><th class="pmpi" rowspan="2">Equipo · parte · tarea<span class="smprz" role="separator" aria-orientation="vertical" tabindex="0" aria-label="Ancho de la columna: arrastrá, o usá las flechas" title="Arrastrá para ensanchar o achicar la columna · doble clic: ancho original"></span></th>${meses.map((m) => `<th class="pm" colspan="${m.n}">${MESES[m.m - 1].slice(0, m.n > 2 ? 10 : 3)}</th>`).join('')}</tr>
        <tr>${Array.from({ length: N }, (_, i) => `<th class="sw${i + 1 === r.actual ? ' act' : ''}${pm(i + 1)}" data-w="${i + 1}" title="Semana ${i + 1} · ${rangoTxt(r.anio, i + 1)}">${i + 1}</th>`).join('')}</tr></thead><tbody>${out.join('')}</tbody></table></div>`;
      redimCol(v);
      const cont = v.querySelector('.smpw'); if (G.centrar && r.actual) { const th = cont.querySelector('th.sw.act'), fx = cont.querySelector('th.pmpi'); if (th && fx) cont.scrollLeft = Math.max(0, th.offsetLeft - fx.offsetWidth - (cont.clientWidth - fx.offsetWidth) * 0.45); G.centrar = false; } else if (G.sl) cont.scrollLeft = G.sl;
      cont.onscroll = () => { G.sl = cont.scrollLeft; };
      v.querySelectorAll('tr.gr').forEach((tr) => tr.onclick = () => { G.cerr[tr.dataset.g] = !G.cerr[tr.dataset.g]; pintar(); });
      v.querySelectorAll('tr[data-id] th.pmpi').forEach((th) => th.onclick = () => panelTarea(r.filas.find((f) => f.t.id === +th.parentElement.dataset.id).t, r.anio, re));
      v.querySelectorAll('thead th.sw').forEach((th) => th.onclick = () => irSemana(r.anio, +th.dataset.w));
      v.querySelectorAll('td.c').forEach((td) => td.onclick = () => panelCelda(r, r.filas.find((f) => f.t.id === +td.parentElement.dataset.id), +td.dataset.w, re));
    }
    function panelCelda(r, f, w, alCambiar) {
      const x = f.c[w], ed = puede('preventivos.editar'), t = f.t; if (!x && !ed) return;
      const p = panel(`Semana ${w} · ${rangoTxt(r.anio, w)}`, `<p><b>${h(t.activo_nombre || '')}</b>${t.parte ? ' · ' + h(t.parte) : ''}<br>${h(t.preventivo)} ${etq(t.frecuencia)}</p>
        ${x ? `<p><span class="smpe" style="background:${EST[x.e][2]}">${EST[x.e][0]}</span> <b>${EST[x.e][1]}</b>${x.fr ? ` el ${dmy(x.fr)}` : ''}${x.us ? ` · ${h(x.us)}` : ''}${x.num ? `<br>Orden <b>${h(x.num)}</b>` : '<br><span class="mini">Todavía sin orden: se genera el lunes de esa semana.</span>'}${x.nt ? `<br><span class="mini">Nota: ${h(x.nt)}</span>` : ''}</p>` : '<p class="mini">Esta semana no está programada para esta tarea.</p>'}
        <div class="acciones">${x ? '<button class="b" id="pcV">Abrir las órdenes de esa semana</button>' : ''}
          ${ed && (!x || ((x.e === 'p' || x.e === 'a') && !x.num)) ? `<button class="b sec" id="pcT">${x ? 'Quitar esta semana' : 'Programar esta semana'}</button>` : ''}
          ${ed && t.frecuencia ? '<button class="b sec" id="pcD">Programar desde acá según la frecuencia</button>' : ''}</div><div id="pcM"></div>`);
      const m = p.querySelector('#pcM'); const hecho = (txt) => { aviso(m, 'ok', txt); setTimeout(() => { Nucleo.cerrar(); alCambiar(); }, 600); };
      const bv = p.querySelector('#pcV'); if (bv) bv.onclick = () => irSemana(r.anio, w);
      const bt = p.querySelector('#pcT'); if (bt) bt.onclick = async () => { try { await api('POST', `m/preventivos/pmp/tareas/${t.id}/semana`, { anio: r.anio, semana: w }); hecho(x ? 'Semana quitada.' : 'Semana programada.'); } catch (e) { aviso(m, 'mal', e.message); } };
      const bd = p.querySelector('#pcD'); if (bd) bd.onclick = async () => { if (!confirm(`¿Programar ${r.anio} desde la semana ${w} según la frecuencia «${FRC[t.frecuencia]?.[0] || t.frecuencia}»? Las marcas puestas a mano se respetan.`)) return;
        try { const z = await api('POST', `m/preventivos/pmp/tareas/${t.id}/marcar`, { anio: r.anio, semana_inicio: w }); hecho(`Semanas: ${z.semanas.join(', ')}.`); } catch (e) { aviso(m, 'mal', e.message); } };
    }
    // ---- Calendario: una tarjeta por mes con una barra por semana
    const barra = (x, mx) => ['h', 'a', 'n', 'p'].map((k) => (x[k] ? `<i style="width:${(100 * x[k] / mx).toFixed(1)}%;background:${EST[k][2]}" title="${EST[k][1]}: ${x[k]}"></i>` : '')).join('');
    const leyE = () => `<p class="smpley2">${['h', 'a', 'n', 'p'].map((k) => `<i style="background:${EST[k][2]}"></i>${({ h: 'Hechos', a: 'Atrasados', n: 'No se hicieron', p: 'Programados' })[k]}`).join(' ')}</p>`;
    function pCal(v, r, filas, N, cu) {
      const t = cuenta(filas, N); let mx = 1; for (let w = 1; w <= N; w++) mx = Math.max(mx, t[w].p + t[w].a + t[w].h + t[w].n); cu(`${filas.length} preventivos`);
      const hoy = new Date(); const secs = [];
      for (let m = 1; m <= 12; m++) { const tm = { p: 0, a: 0, h: 0, n: 0 }; let fm = '';
        for (let w = 1; w <= N; w++) { if (r.meses[w - 1] !== m) continue; const x = t[w], tot = x.p + x.a + x.h + x.n, [a, b] = rangoSem(r.anio, w); ['p', 'a', 'h', 'n'].forEach((k) => { tm[k] += x[k]; });
          fm += `<button type="button" class="smpcw${w === r.actual ? ' hoy' : ''}" data-w="${w}" title="Semana ${w} · ${rangoTxt(r.anio, w)}"><span class="ns">S${String(w).padStart(2, '0')}</span><span class="rg">${a.getDate()}–${b.getDate()}</span><span class="br">${barra(x, mx)}</span><span class="nt">${tot ? `${x.h}/${tot}` : ''}</span></button>`; }
        const totM = tm.p + tm.a + tm.h + tm.n;
        secs.push(`<section class="smpcm${m - 1 === hoy.getMonth() && r.anio === hoy.getFullYear() ? ' act' : ''}"><h3>${MESES[m - 1]}<em>${totM ? `${tm.h} de ${totM} hechos` : 'sin tareas'}</em></h3>${fm}</section>`); }
      v.innerHTML = `${leyE()}<div class="smpcal">${secs.join('')}</div>`;
      v.querySelectorAll('.smpcw').forEach((b) => b.onclick = () => panelSemana(r, filas, +b.dataset.w));
    }
    function panelSemana(r, filas, w) {
      const g = { a: [], p: [], n: [], h: [], x: [] }; filas.forEach((f) => { const x = f.c[w]; if (x && g[x.e]) g[x.e].push(f); });
      const tit = { a: 'Atrasados', p: 'Programados', n: 'No se hicieron', h: 'Hechos', x: 'No aplica' };
      const cuerpo = Object.keys(g).filter((k) => g[k].length).map((k) => `<h3 style="margin:12px 0 4px;color:${EST[k][2]}">${tit[k]} (${g[k].length})</h3>${g[k].map((f) => `<div class="smpit"><b>${h(f.t.activo_nombre || '')}</b>${f.t.parte ? ' · ' + h(f.t.parte) : ''} ${etq(f.t.frecuencia)}<br><span class="mini">${h(f.t.preventivo)}${f.c[w].num ? ' · orden ' + h(f.c[w].num) : ''}</span></div>`).join('')}`).join('');
      const p = panel(`Semana ${w}`, `<p class="mini">${rangoTxt(r.anio, w)} de ${r.anio}.</p>${cuerpo || '<p class="mini">No hay nada programado esta semana.</p>'}<div class="acciones"><button class="b" id="psV">Abrir las órdenes de esa semana</button></div>`);
      p.querySelector('#psV').onclick = () => irSemana(r.anio, w);
    }
    // ---- Indicadores: cumplimiento, carga, tendencia y pronóstico
    function pInd(v, r, filas, N, cu) {
      const t = cuenta(filas, N), T = { p: 0, a: 0, h: 0, n: 0 }; let prox4 = 0, mx = 1; cu(`${filas.length} preventivos`);
      for (let w = 1; w <= N; w++) { ['p', 'a', 'h', 'n'].forEach((k) => { T[k] += t[w][k]; }); if (r.actual && w >= r.actual && w < r.actual + 4) prox4 += t[w].p; mx = Math.max(mx, t[w].p + t[w].a + t[w].h + t[w].n); }
      const venc = T.h + T.a + T.n, cump = venc ? Math.round(100 * T.h / venc) : null;
      const bw = 14, H = 150; let sv = `<svg viewBox="0 0 ${N * bw + 30} ${H + 26}" class="smpsv" role="img" aria-label="Carga y cumplimiento por semana">`;
      for (let i = 0; i <= 4; i++) { const gy = 6 + H - H * i / 4; sv += `<line x1="26" x2="${N * bw + 30}" y1="${gy}" y2="${gy}" class="gl"/><text x="22" y="${gy + 3}" class="gt" text-anchor="end">${Math.round(mx * i / 4)}</text>`; }
      for (let w = 1; w <= N; w++) { const x0 = 28 + (w - 1) * bw; let y = 6 + H;
        if (w === r.actual) sv += `<rect x="${x0 - 1}" y="2" width="${bw}" height="${H + 6}" class="ghoy"/>`;
        ['h', 'n', 'a', 'p'].forEach((k) => { const val = t[w][k]; if (!val) return; const hh = H * val / mx; y -= hh; sv += `<rect data-w="${w}" x="${x0}" y="${y.toFixed(1)}" width="${bw - 2}" height="${hh.toFixed(1)}" fill="${EST[k][2]}"><title>Semana ${w} · ${EST[k][1]}: ${val}</title></rect>`; });
        if (w === 1 || w % 4 === 0 || w === r.actual) sv += `<text x="${x0 + bw / 2 - 1}" y="${H + 20}" class="gt${w === r.actual ? ' gb' : ''}" text-anchor="middle">${w}</text>`; }
      sv += '</svg>';
      const Gr = {}; filas.forEach((f) => { const g = grupoDe(f); const x = Gr[g] ||= { p: 0, a: 0, h: 0, n: 0, tr: [0, 0, 0, 0], k: 0 }; x.k++;
        for (const w in f.c) { const e = f.c[w].e; if (x[e] === undefined) continue; x[e]++; x.tr[Math.floor((r.meses[w - 1] - 1) / 3)]++; } });
      const go = Object.keys(Gr).sort((a, b) => a.localeCompare(b, 'es', { numeric: true })); let mg = 1; go.forEach((g) => { const x = Gr[g]; mg = Math.max(mg, x.p + x.a + x.h + x.n); });
      const ids = new Set(filas.map((f) => f.t.id)); const hoy = new Date(); const base = new Date(hoy.getFullYear(), hoy.getMonth() - 11, 1); const mesN = Array(12).fill(0);
      r.hechos_mes.forEach(([id, ym, n]) => { if (!ids.has(id)) return; const k = (+ym.slice(0, 4) - base.getFullYear()) * 12 + (+ym.slice(5, 7) - 1) - base.getMonth(); if (k >= 0 && k < 12) mesN[k] += n; });
      let sx = 0, sy = 0, sxy = 0, sxx = 0; mesN.forEach((y2, x2) => { sx += x2; sy += y2; sxy += x2 * y2; sxx += x2 * x2; });
      const b1 = (12 * sxy - sx * sy) / (12 * sxx - sx * sx), b0 = (sy - b1 * sx) / 12, pr = [12, 13, 14].map((x2) => Math.max(0, Math.round(b0 + b1 * x2))); const conDatos = mesN.filter((x) => x > 0).length;
      const mt = Math.max(...mesN, ...pr, 1), cw = 30; let sv2 = `<svg viewBox="0 0 ${15 * cw + 10} 150" class="smpsv t2" role="img" aria-label="Hechos por mes y pronóstico">`;
      mesN.concat(pr).forEach((val, k) => { const hh = 110 * val / mt, d2 = new Date(base.getFullYear(), base.getMonth() + k, 1), xx = 8 + k * cw;
        sv2 += `<rect x="${xx}" y="${(120 - hh).toFixed(1)}" width="${cw - 8}" height="${hh.toFixed(1)}" fill="${k < 12 ? EST.h[2] : '#b39ddb'}"><title>${MESES[d2.getMonth()]} ${d2.getFullYear()}: ${val}${k < 12 ? ' hechos' : ' (pronóstico)'}</title></rect><text class="gt" x="${xx + (cw - 8) / 2}" y="${(116 - hh).toFixed(1)}" text-anchor="middle">${val || ''}</text><text class="gt" x="${xx + (cw - 8) / 2}" y="136" text-anchor="middle">${MES3[d2.getMonth()]}</text>`; });
      if (conDatos >= 3) sv2 += `<line class="tl" x1="${8 + (cw - 8) / 2}" y1="${(120 - 110 * Math.max(0, b0) / mt).toFixed(1)}" x2="${8 + 14 * cw + (cw - 8) / 2}" y2="${(120 - 110 * Math.max(0, b0 + b1 * 14) / mt).toFixed(1)}"/>`;
      sv2 += '</svg>';
      let rit = 0, deb = 0, prox13 = 0; if (r.actual) { for (let w = Math.max(1, r.actual - 13); w < r.actual; w++) { rit += t[w].h; deb += t[w].h + t[w].a + t[w].n; } for (let w = r.actual; w <= Math.min(N, r.actual + 12); w++) prox13 += t[w].p; }
      const fq = {}; filas.forEach((f) => { const k = f.t.frecuencia || ''; fq[k] = (fq[k] || 0) + 1; });
      v.innerHTML = `${kpis([{ t: 'Cumplimiento del año', n: cump === null ? '—' : cump + '%', sub: `${T.h} de ${venc} que ya vencieron`, icono: 'ok', color: cump === null ? '#546e7a' : cump >= 80 ? '#2e7d32' : cump >= 50 ? '#ef6c00' : '#c62828' },
          { t: 'Hechos', n: T.h, icono: 'ok', color: '#2e7d32' }, { t: 'Atrasados', n: T.a, icono: 'alarmas', color: '#c62828' }, { t: 'No se hicieron', n: T.n, icono: 'modulo', color: '#6d4c41' },
          { t: 'Próximas 4 semanas', n: prox4, icono: 'reloj', color: '#1e88e5' }, { t: 'Programados hasta fin de año', n: T.p, icono: 'reloj', color: '#1565c0' }])}
        <div class="smpind"><div class="tarjeta an"><h3>Carga y cumplimiento por semana</h3>${leyE()}${sv}<p class="mini">Tocá una barra para ver esa semana.</p></div>
        <div class="tarjeta"><h3>${G.ruta.length ? 'Dentro de ' + h(G.ruta[G.ruta.length - 1]) : 'Por sistema'}</h3>${go.map((g) => { const x = Gr[g], ve = x.h + x.a + x.n, c2 = ve ? Math.round(100 * x.h / ve) : null;
          return `<button type="button" class="smphb" data-g="${h(g)}"><span class="hn">${h(g)}<em>${x.k} prev.</em></span><span class="br">${barra(x, mg)}</span><span class="hp">${c2 === null ? '—' : c2 + '%'}</span></button>`; }).join('')}<p class="mini">El porcentaje es el cumplimiento: hechos sobre lo que ya debía hacerse.</p></div>
        <div class="tarjeta"><h3>Tendencia y pronóstico</h3><p class="smpley2"><i style="background:${EST.h[2]}"></i>Hechos por mes <i style="background:#b39ddb"></i>Pronóstico (3 meses)</p>${sv2}
          <p class="mini">${conDatos >= 3 ? 'La línea es la tendencia de los últimos 12 meses.' : 'Todavía hay pocos meses con registros: el pronóstico es orientativo.'}${r.actual ? ` En las próximas 13 semanas hay <b>${prox13}</b> programados${deb ? `; con el ritmo de las últimas 13 semanas (${Math.round(100 * rit / deb)}% de cumplimiento) se harían unos <b>${Math.round(prox13 * rit / deb)}</b>.` : '.'}` : ''}</p></div>
        <div class="tarjeta"><h3>Carga por trimestre</h3><div class="pmpw"><table class="smptq"><thead><tr><th></th><th>T1</th><th>T2</th><th>T3</th><th>T4</th><th>Año</th></tr></thead><tbody>${go.map((g) => { const x = Gr[g], s = x.tr.reduce((a, b) => a + b, 0), mq = Math.max(...x.tr, 1);
          return `<tr><th>${h(g)}</th>${x.tr.map((q2) => `<td style="background:rgba(21,101,192,${q2 ? (0.1 + 0.45 * q2 / mq).toFixed(2) : 0})">${q2 || ''}</td>`).join('')}<td><b>${s}</b></td></tr>`; }).join('')}</tbody></table></div><p class="mini">Cantidad de intervenciones preventivas por trimestre. Es la base para estimar los insumos del pedido de compras de cada sistema.</p></div>
        <div class="tarjeta"><h3>Por frecuencia</h3><div class="smpfq">${Object.keys(FRC).concat(['']).filter((k) => fq[k]).map((k) => `<div>${etq(k)}<b>${fq[k]}</b><span>${k ? FRC[k][0] : 'Sin frecuencia'}</span></div>`).join('')}</div>${fq[''] ? '<p class="mini">Las que no tienen frecuencia no aparecen programadas: en el Mapa, tocá una semana de su renglón para programarla.</p>' : ''}</div></div>`;
      v.querySelectorAll('rect[data-w]').forEach((x) => x.onclick = () => panelSemana(r, filas, +x.dataset.w));
      v.querySelectorAll('.smphb').forEach((b) => b.onclick = () => { if (G.ruta.length < 2) { G.ruta = [...G.ruta, b.dataset.g]; pintar(); } });
    }
    // ---- Lista: un renglón por preventivo, con chips de estado
    function pLista(v, r, filas, N, cu) {
      const wa = r.actual || (r.anio < Y0 ? N + 1 : 0);
      const inf = filas.map((f) => { const ws = Object.keys(f.c).map(Number).sort((a, b) => a - b); const atr = ws.filter((w) => f.c[w].e === 'a'); const prox = ws.find((w) => f.c[w].e === 'p'); const hs = ws.filter((w) => f.c[w].e === 'h');
        const ult = hs.map((w) => f.c[w].fr).filter(Boolean).sort().pop() || null; return { f, atr, prox, hs, ult, esta: !!(r.actual && f.c[r.actual]), est: atr.length ? 'vencido' : prox === r.actual && prox ? 'semana' : prox ? 'pendiente' : hs.length ? 'hecho' : 'sinprog' }; });
      const CH = [['vencidos', 'Vencidos', (x) => x.atr.length, '#c62828'], ['semana', 'Esta semana', (x) => x.esta, '#ef6c00'], ['pendientes', 'Pendientes', (x) => x.prox, '#1e88e5'], ['hechos', 'Hechos', (x) => x.hs.length, '#2e7d32'], ['sinprog', 'Sin programar', (x) => !Object.keys(x.f.c).length, '#546e7a'], ['todos', 'Todos', () => true, '#37474f']];
      const sel = CH.find((x) => x[0] === G.chip) || CH[5]; const l = inf.filter(sel[2]).sort((a, b) => (b.atr.length - a.atr.length) || ((a.prox || 99) - (b.prox || 99)) || String(a.f.t.activo_nombre).localeCompare(String(b.f.t.activo_nombre), 'es', { numeric: true }));
      cu(`${l.length} de ${filas.length} preventivos`);
      const pas = { vencido: ['rojo', 'Vencido'], semana: ['nar', 'Esta semana'], pendiente: ['ama', 'Pendiente'], hecho: ['verde', 'Al día'], sinprog: ['gris', 'Sin programar'] };
      v.innerHTML = `<div class="smpchips">${CH.map((x) => `<button type="button" class="chip${x[0] === sel[0] ? ' activo' : ''}" data-chip="${x[0]}" style="--kc:${x[3]}">${x[1]} <b>${inf.filter(x[2]).length}</b></button>`).join('')}<button type="button" class="b sec" id="smpX">Excel</button></div>
        ${l.length ? `<div class="pmpw"><table class="smpl"><thead><tr><th>Equipo · parte · tarea</th><th>Frec.</th><th>Estado</th><th>Próxima</th><th>Última hecha</th><th>Atrasadas</th><th>Sistema · ubicación</th></tr></thead><tbody>${l.slice(0, 600).map((x) => { const t = x.f.t;
          return `<tr data-id="${t.id}"><td>${crI(x.f.crit)} <b>${h(t.activo_nombre || '')}</b>${t.parte ? ' · ' + h(t.parte) : ''}<br><span class="mini">${h(t.preventivo)}</span></td><td>${etq(t.frecuencia)}</td><td><span class="et ${pas[x.est][0]}">${pas[x.est][1]}</span></td>
            <td>${x.prox ? `S${x.prox} · ${rangoTxt(r.anio, x.prox)}` : '—'}</td><td>${x.ult ? dmy(x.ult) : '—'}</td><td>${x.atr.length ? `<b style="color:#c62828">${x.atr.length}</b> <span class="mini">(S${x.atr.slice(0, 6).join(', S')}${x.atr.length > 6 ? '…' : ''})</span>` : ''}</td><td class="mini">${h([t.sistema, t.ubicacion].filter(Boolean).join(' · '))}</td></tr>`; }).join('')}</tbody></table></div>${l.length > 600 ? `<p class="mini">Se muestran 600 de ${l.length}: afiná con el árbol, la búsqueda o los chips.</p>` : ''}`
          : '<div class="tarjeta"><p class="mini">Ningún preventivo en este grupo.</p></div>'}`;
      v.querySelectorAll('[data-chip]').forEach((b) => b.onclick = () => { G.chip = b.dataset.chip; pintar(); });
      v.querySelectorAll('tr[data-id]').forEach((tr) => tr.onclick = () => panelTarea(r.filas.find((f) => f.t.id === +tr.dataset.id).t, r.anio, re));
      v.querySelector('#smpX').onclick = () => Nucleo.csv(`preventivos_${r.anio}.csv`, [{ t: 'Equipo', v: (x) => x.f.t.activo_nombre }, { t: 'Código', v: (x) => x.f.t.activo_codigo }, { t: 'Parte', v: (x) => x.f.t.parte }, { t: 'Tarea', v: (x) => x.f.t.preventivo }, { t: 'Frecuencia', v: (x) => FRC[x.f.t.frecuencia]?.[0] || '' },
        { t: 'Criticidad', v: (x) => x.f.crit }, { t: 'Estado', v: (x) => pas[x.est][1] }, { t: 'Próxima semana', v: (x) => x.prox || '' }, { t: 'Última hecha', v: (x) => x.ult || '' }, { t: 'Atrasadas', v: (x) => x.atr.length }, { t: 'Sistema', v: (x) => x.f.t.sistema }, { t: 'Ubicación', v: (x) => x.f.t.ubicacion }], l);
    }
    // ---- Realizados: lo hecho en el año, lo más nuevo primero
    function pReal(v, r, filas, N, cu) {
      const l = []; filas.forEach((f) => { for (const w in f.c) if (f.c[w].e === 'h') l.push({ f, w: +w, x: f.c[w] }); });
      l.sort((a, b) => String(b.x.fr || '').localeCompare(String(a.x.fr || '')) || b.w - a.w); cu(`${l.length} realizados en ${r.anio}`);
      v.innerHTML = `<div class="smpchips"><button type="button" class="b sec" id="smpX">Excel</button></div>${l.length ? `<div class="pmpw"><table class="smpl"><thead><tr><th>Fecha real</th><th>Semana</th><th>Equipo · parte · tarea</th><th>Frec.</th><th>Quién</th><th>Orden</th><th>Nota</th></tr></thead><tbody>${l.slice(0, 800).map(({ f, w, x }) => `<tr data-w="${w}"><td>${dmy(x.fr)}</td><td>S${w}${x.fr && semanaDe(x.fr)[1] !== w ? ' <span class="et nar" title="Se hizo fuera de su semana">fuera de semana</span>' : ''}</td>
          <td><b>${h(f.t.activo_nombre || '')}</b>${f.t.parte ? ' · ' + h(f.t.parte) : ''}<br><span class="mini">${h(f.t.preventivo)}</span></td><td>${etq(f.t.frecuencia)}</td><td>${h(x.us || '')}</td><td>${h(x.num || '')}</td><td class="mini">${h(x.nt || '')}</td></tr>`).join('')}</tbody></table></div>${l.length > 800 ? `<p class="mini">Se muestran los 800 más nuevos de ${l.length}; el Excel los trae todos.</p>` : ''}`
        : `<div class="tarjeta"><p class="mini">Todavía no hay preventivos registrados como hechos en ${r.anio}. Se registran en «Órdenes» o en «Rutina diaria».</p></div>`}`;
      v.querySelectorAll('tr[data-w]').forEach((tr) => tr.onclick = () => irSemana(r.anio, +tr.dataset.w));
      v.querySelector('#smpX').onclick = () => Nucleo.csv(`preventivos_realizados_${r.anio}.csv`, [{ t: 'Fecha real', v: (z) => z.x.fr }, { t: 'Semana', v: (z) => z.w }, { t: 'Equipo', v: (z) => z.f.t.activo_nombre }, { t: 'Parte', v: (z) => z.f.t.parte }, { t: 'Tarea', v: (z) => z.f.t.preventivo },
        { t: 'Frecuencia', v: (z) => FRC[z.f.t.frecuencia]?.[0] || '' }, { t: 'Quién', v: (z) => z.x.us }, { t: 'Orden', v: (z) => z.x.num }, { t: 'Nota', v: (z) => z.x.nt }], l);
    }
    pintar();
  }

  // ------------------------------------------------------------------ 2.3.0 · Rutina diaria: diarias y semanales de la semana, con un casillero por día (lunes a domingo)
  async function vistaRutina(c) {
    const r = await api('GET', `m/preventivos/pmp/semana?anio=${PV.anio}&semana=${PV.semana}`); const ed = puede('preventivos.registrar'); const hoy = hoyIso();
    const [lun] = rangoSem(r.anio, r.semana); const l0 = new Date(lun); l0.setDate(l0.getDate() - ((l0.getDay() + 6) % 7));
    const dias = Array.from({ length: 7 }, (_, i) => { const d = new Date(l0); d.setDate(d.getDate() + i); const f = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; return { f, en: f >= r.desde && f <= r.hasta }; });
    const filas = []; r.equipos.forEach((e) => e.tareas.forEach((t) => { if (RUT[t.frecuencia]) filas.push({ e, t }); }));
    const sinOrden = filas.filter((x) => !x.e.orden_id).length; let hechos = 0, total = 0;
    const cuerpo = filas.map(({ e, t }, i) => { const cs = dias.map((d, k) => { const on = t.frecuencia === 'D' ? !!t.dias?.[k]?.hecho : (t.resultado === 'hecha' && t.fecha_real === d.f); if (d.en && t.frecuencia === 'D') { total++; hechos += on ? 1 : 0; }
        return `<td class="${d.f === hoy ? 'hoy' : ''}${d.en ? '' : ' fuera'}"><input type="checkbox" data-i="${i}" data-k="${k}" aria-label="${DIAS[k]} ${d.f.slice(8)}" ${on ? 'checked' : ''} ${ed && e.orden_id && d.en && d.f <= hoy && t.resultado !== 'no_aplica' ? '' : 'disabled'}></td>`; }).join('');
      if (t.frecuencia === 'SM') { total++; hechos += t.resultado === 'hecha' ? 1 : 0; }
      return `<tr><th>${etq(t.frecuencia)} <b>${h(e.activo_nombre || '')}</b>${t.parte ? ' · ' + h(t.parte) : ''}<br><span>${h(t.preventivo)}</span>${e.orden_id ? '' : '<br><span class="et nar">sin orden todavía</span>'}${t.resultado === 'no_aplica' ? '<br><span class="et gris">no aplica</span>' : ''}${t.resultado === 'no_hecha' ? `<br><span class="et rojo">no se hizo</span> <span class="mini">${h(t.nota || '')}</span>` : ''}</th>${cs}</tr>`; }).join('');
    c.innerHTML = `<div class="tarjeta"><div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;justify-content:space-between">
        <h2 style="margin:0">Rutina diaria <small class="mini">· semana ${r.semana} de ${r.anio} · del ${dmy(r.desde)} al ${dmy(r.hasta)}</small></h2>
        <div class="pmpnav"><button class="b sec" id="rtA">‹ Anterior</button><button class="b sec" id="rtH">Esta semana</button><button class="b sec" id="rtS">Siguiente ›</button></div></div>
      <p class="mini" style="margin:6px 0">Lo que se hace todos los días o una vez por semana. Tildá el día en que se hizo: se guarda al instante${Nucleo.sesion?.usuario?.usuario ? ` a nombre de <b>${h(Nucleo.sesion.usuario.usuario)}</b>` : ''}. Las diarias quedan hechas con todos sus días; las semanales, con un día. «No se hizo» y «No aplica» se cargan en «Órdenes».</p>
      ${total ? `<p class="mini"><b>${hechos} de ${total}</b> casilleros hechos esta semana.</p>` : ''}
      ${sinOrden ? `<div class="pmpsin">${sinOrden} tarea(s) de rutina todavía sin orden: no se pueden tildar hasta que se generen las órdenes de la semana.${puede('preventivos.editar') ? '<div class="acciones" style="margin:6px 0 0"><button class="b" id="rtG">Generar las órdenes de la semana</button></div>' : ''}</div>` : ''}<div id="rtM"></div>
      ${filas.length ? `<div class="pmpw"><table class="smprt"><thead><tr><th>Equipo · tarea</th>${dias.map((d, k) => `<th class="${d.f === hoy ? 'hoy' : ''}${d.en ? '' : ' fuera'}">${DIAS[k]}<small>${d.f.slice(8)}</small></th>`).join('')}</tr></thead><tbody>${cuerpo}</tbody></table></div>`
        : '<p class="mini">No hay tareas diarias ni semanales programadas para esta semana. Se cargan con frecuencia «Diaria» o «Semanal» en «+ Nuevo preventivo».</p>'}</div>`;
    const m = c.querySelector('#rtM');
    c.querySelector('#rtA').onclick = async () => { if (PV.semana > 1) PV.semana--; else { PV.anio--; PV.semana = (await api('GET', `m/preventivos/pmp/semana?anio=${PV.anio}&semana=1`)).semanas; } vistaRutina(c); };
    c.querySelector('#rtS').onclick = () => { if (PV.semana < r.semanas) PV.semana++; else { PV.anio++; PV.semana = 1; } vistaRutina(c); };
    c.querySelector('#rtH').onclick = () => { [PV.anio, PV.semana] = semanaDe(hoyIso()); vistaRutina(c); };
    const g = c.querySelector('#rtG'); if (g) g.onclick = async () => { g.disabled = true; try { const x = await api('POST', 'm/preventivos/pmp/semana/generar', { anio: r.anio, semana: r.semana }); aviso(m, 'ok', `${x.creadas} órdenes generadas.`); setTimeout(() => vistaRutina(c), 800); } catch (e) { aviso(m, 'mal', e.message); g.disabled = false; } };
    c.querySelectorAll('.smprt input').forEach((x) => x.onchange = async () => { const { e, t } = filas[+x.dataset.i]; const fila = [...c.querySelectorAll(`.smprt input[data-i="${x.dataset.i}"]`)]; let cuerpoT;
      if (t.frecuencia === 'D') { const ds = fila.map((y) => y.checked); cuerpoT = { tarea_id: t.id, resultado: dias.every((d, k) => !d.en || ds[k]) ? 'hecha' : 'pendiente', dias: ds, nota: t.nota || '' }; }
      else { if (x.checked) fila.forEach((y) => { if (y !== x) y.checked = false; }); cuerpoT = { tarea_id: t.id, resultado: x.checked ? 'hecha' : 'pendiente', fecha_real: x.checked ? dias[+x.dataset.k].f : null, nota: t.nota || '' }; }
      try { await api('PUT', `m/preventivos/pmp/ordenes/${e.orden_id}`, { tareas: [cuerpoT] }); vistaRutina(c); } catch (err) { x.checked = !x.checked; aviso(m, 'mal', err.message); } });
  }

  // ------------------------------------------------------------------ relevamiento en recorrida (funciona sin señal: lo cargado queda en este dispositivo hasta enviarlo)
  const LK = 'iproy_pmp_relevamientos', LC = 'iproy_pmp_catalogos';
  const leerL = (k, def) => { try { return JSON.parse(localStorage.getItem(k) || '') || def; } catch (x) { return def; } };
  const guardarL = (k, v) => { try { localStorage.setItem(k, JSON.stringify(v)); return true; } catch (x) { return false; } };
  const uuid = () => (crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (ch) => { const r = Math.random() * 16 | 0; return (ch === 'x' ? r : (r & 0x3 | 0x8)).toString(16); }));
  async function catalogosRel() {
    try { const [pl, cs] = await Promise.all([api('GET', 'm/preventivos/pmp/plantillas'), pim('GET', 'CodeSystem/pim-sistema')]);
      const v = { plantillas: pl.plantillas, clases: (cs.cuerpo.concept || []).map((x) => [x.code, x.display]), guardado: new Date().toISOString() }; guardarL(LC, v); return v; }
    catch (x) { return leerL(LC, { plantillas: [], clases: [], guardado: null }); }
  }
  async function vistaRelevamiento(c, abrir) {
    const cat = await catalogosRel(); const loc = leerL(LK, []); let srv = null;
    try { srv = (await api('GET', 'm/preventivos/pmp/relevamientos')).relevamientos; } catch (x) { srv = null; }
    const gm = puede('preventivos.editar'); const yo = Nucleo.sesion?.usuario?.usuario || '';
    const pend = (srv || []).filter((r) => r.estado === 'enviado'); const mios = (srv || []).filter((r) => r.usuario === yo || !gm);
    c.innerHTML = `${srv === null ? '<div class="pmpsin">Sin conexión con el nodo: podés seguir relevando; todo queda guardado en este dispositivo y lo enviás al volver la señal.</div>' : ''}
      <div class="tarjeta"><h2>Relevamiento en recorrida</h2><p class="mini">Cargá cada equipo o instalación con sus partes y tareas preventivas. Elegí una plantilla por tipo de equipo para empezar; todo es editable. Lo que envíes lo revisa un Gestor antes de pasar al plan.</p>
        <div class="acciones"><button class="b" id="rvN">Nuevo relevamiento</button></div>
        ${loc.length ? `<h3>En este dispositivo (sin enviar)</h3>${tabla([{ t: 'Unidad', v: (x) => [x.datos.unidad.codigo, x.datos.unidad.nombre].filter(Boolean).join(' · ') || '(sin nombre)' }, { t: 'Tareas', v: (x) => x.datos.tareas.filter((t) => t.preventivo).length }, { t: 'Guardado', v: (x) => fecha(x.guardado) }], loc, (x) => editor(c, x))}` : ''}
        ${mios.length ? `<h3>Enviados</h3>${tabla([{ t: 'Unidad', v: (x) => x.titulo }, { t: 'Tareas', v: (x) => x.tareas }, { t: 'Estado', html: true, v: (x) => `<span class="et ${({ enviado: 'nar', aprobado: 'verde', rechazado: 'rojo' })[x.estado]}">${({ enviado: 'en revisión', aprobado: 'aprobado', rechazado: 'para corregir' })[x.estado]}</span>${x.nota_revision ? ' ' + h(x.nota_revision) : ''}` }, { t: 'Enviado', v: (x) => fecha(x.actualizado || x.creado) }], mios, async (x) => { if (x.estado === 'rechazado') { const r = (await api('GET', `m/preventivos/pmp/relevamientos/${x.id}`)).relevamiento; editor(c, { uid: r.uid, datos: r.datos, guardado: new Date().toISOString(), nota: r.nota_revision }); } })}` : ''}</div>
      ${gm && pend.length ? `<div class="tarjeta"><h2>Para revisar <small class="mini">· ${pend.length}</small></h2>${tabla([{ t: 'Unidad', v: (x) => x.titulo }, { t: 'Relevó', v: (x) => x.usuario }, { t: 'Tareas', v: (x) => x.tareas }, { t: 'Enviado', v: (x) => fecha(x.actualizado || x.creado) }], pend, (x) => revisar(c, x.id))}</div>` : ''}`;
    c.querySelector('#rvN').onclick = () => editor(c, { uid: uuid(), datos: { unidad: {}, tareas: [] }, guardado: null });
    if (abrir) editor(c, abrir);
  }
  function editor(c, b) {
    const cat = leerL(LC, { plantillas: [], clases: [] }); const d = b.datos; d.tareas = d.tareas || []; d.unidad = d.unidad || {};
    const guardarLocal = () => { const l = leerL(LK, []).filter((x) => x.uid !== b.uid); b.guardado = new Date().toISOString(); l.unshift(b); return guardarL(LK, l); };
    const pintar = () => {
      const u = d.unidad; const F = (n, t, ph) => `<div class="fcampo"><label>${t}</label><input data-u="${n}" value="${h(u[n] || '')}" placeholder="${h(ph || '')}"></div>`;
      c.innerHTML = `<div class="tarjeta"><h2>${u.nombre || u.codigo ? h([u.codigo, u.nombre].filter(Boolean).join(' · ')) : 'Nuevo relevamiento'}</h2>
        ${b.nota ? `<div class="pmpsin">Para corregir: ${h(b.nota)}</div>` : ''}<p class="mini" id="rvEst">${navigator.onLine ? '' : 'Sin señal: se guarda en este dispositivo. '}${b.guardado ? 'Guardado en este dispositivo el ' + fecha(b.guardado) + '.' : ''}</p>
        <h3>Unidad</h3><div class="fgrid pmpfil">${F('codigo', 'Código (ID unidad)', 'Ej.: GAS-001-TAN-1')}${F('nombre', 'Nombre', 'Ej.: Tanque de oxígeno 1')}${F('sistema', 'Sistema', 'Ej.: Gases medicinales')}${F('ubicacion', 'Ubicación', 'Ej.: Edificio Central')}
          ${F('instalacion', 'Instalación')}${F('sector', 'Sector')}${F('categoria', 'Categoría')}
          <div class="fcampo"><label>Clase de sistema (PIM)</label><select data-u="clase"><option value="">— elegir —</option>${cat.clases.map(([k, v]) => `<option value="${h(k)}" ${u.clase === k ? 'selected' : ''}>${h(v)}</option>`).join('')}</select></div>
          ${F('responsable', 'Empresa responsable (código)')}</div>
        <h3>Tareas</h3><div class="fgrid pmpfil"><div class="fcampo"><label>Plantilla por tipo de equipo</label><select id="rvP"><option value="">— elegir —</option>${cat.plantillas.map((p, i) => `<option value="${i}">${h(p.nombre)} (${p.partes.length} tareas)</option>`).join('')}</select></div></div>
        <div class="acciones"><button class="b sec" id="rvPA">Agregar las tareas de la plantilla</button><button class="b sec" id="rvT">Agregar una tarea</button></div>
        <div class="pmpw rel"><table class="pmpg pmprel"><thead><tr><th>Parte o componente</th><th>Tarea preventiva</th><th>Predictivo</th><th>Personal</th><th>Frecuencia</th><th>Semana inicio</th><th>Insumos</th><th></th></tr></thead><tbody>
        ${d.tareas.map((t, i) => `<tr data-i="${i}"><td data-l="Parte o componente"><input data-k="parte" value="${h(t.parte || '')}"></td><td data-l="Tarea preventiva"><input data-k="preventivo" value="${h(t.preventivo || '')}"></td><td data-l="Predictivo"><input data-k="predictivo" value="${h(t.predictivo || '')}"></td>
          <td data-l="Personal"><input data-k="personal" value="${h(t.personal || '')}"></td><td data-l="Frecuencia"><select data-k="frecuencia"><option value="">—</option>${Object.entries(FRC).map(([k, v]) => `<option value="${k}" ${t.frecuencia === k ? 'selected' : ''}>${v[0]}</option>`).join('')}</select></td>
          <td data-l="Semana de inicio"><input data-k="semana_inicio" type="number" min="1" max="54" value="${h(t.semana_inicio || '')}" style="min-width:70px"></td><td data-l="Insumos"><input data-k="insumos" value="${h(t.insumos || '')}"></td><td><button class="b sec" data-q="${i}" title="Quitar esta tarea">✕ Quitar</button></td></tr>`).join('') || '<tr><td colspan="8" class="mini">Sin tareas: elegí una plantilla o agregá una tarea.</td></tr>'}</tbody></table></div>
        <div class="acciones"><button class="b sec" id="rvG">Guardar en este dispositivo</button><button class="b" id="rvE">Enviar a revisión</button><button class="b sec" id="rvV">Volver</button>${b.guardado ? '<button class="b sec" id="rvB">Descartar este borrador</button>' : ''}</div><div id="rvM"></div></div>`;
      c.querySelectorAll('[data-u]').forEach((x) => x.oninput = x.onchange = () => { d.unidad[x.dataset.u] = x.value; guardarLocal(); });
      c.querySelectorAll('tr[data-i] [data-k]').forEach((x) => x.oninput = x.onchange = () => { d.tareas[+x.closest('tr').dataset.i][x.dataset.k] = x.value; guardarLocal(); });
      c.querySelectorAll('[data-q]').forEach((x) => x.onclick = () => { d.tareas.splice(+x.dataset.q, 1); guardarLocal(); pintar(); });
      c.querySelector('#rvPA').onclick = () => { const p = cat.plantillas[+c.querySelector('#rvP').value]; if (!p) return; p.partes.forEach((x) => d.tareas.push({ parte: x.parte, preventivo: x.preventivo, frecuencia: x.frecuencia || '' })); guardarLocal(); pintar(); };
      c.querySelector('#rvT').onclick = () => { d.tareas.push({ parte: '', preventivo: '', frecuencia: '' }); guardarLocal(); pintar(); };
      c.querySelector('#rvG').onclick = () => aviso(c.querySelector('#rvM'), guardarLocal() ? 'ok' : 'mal', guardarLocal() ? 'Guardado en este dispositivo.' : 'No se pudo guardar en este dispositivo (memoria del navegador llena o bloqueada).');
      c.querySelector('#rvV').onclick = () => vistaRelevamiento(c);
      const bb = c.querySelector('#rvB'); if (bb) bb.onclick = () => { if (!confirm('¿Descartar este borrador? Se borra de este dispositivo.')) return; guardarL(LK, leerL(LK, []).filter((x) => x.uid !== b.uid)); vistaRelevamiento(c); };
      c.querySelector('#rvE').onclick = async () => { guardarLocal(); const m = c.querySelector('#rvM');
        try { await api('POST', 'm/preventivos/pmp/relevamientos', { uid: b.uid, datos: d }); guardarL(LK, leerL(LK, []).filter((x) => x.uid !== b.uid)); aviso(m, 'ok', 'Enviado a revisión.'); setTimeout(() => vistaRelevamiento(c), 900); }
        catch (e) { aviso(m, 'mal', (navigator.onLine ? e.message : 'Sin conexión') + '. Quedó guardado en este dispositivo: enviálo cuando vuelva la señal.'); } };
    };
    pintar();
  }
  async function revisar(c, id) {
    const r = (await api('GET', `m/preventivos/pmp/relevamientos/${id}`)).relevamiento; const u = r.datos.unidad;
    const p = panel(`Revisar · ${r.titulo}`, `<dl><dt>Relevó</dt><dd>${h(r.usuario)} · ${fecha(r.actualizado || r.creado)}</dd>${['codigo', 'nombre', 'sistema', 'ubicacion', 'instalacion', 'sector', 'categoria', 'clase', 'responsable'].filter((k) => u[k]).map((k) => `<dt>${({ codigo: 'Código', nombre: 'Nombre', sistema: 'Sistema', ubicacion: 'Ubicación', instalacion: 'Instalación', sector: 'Sector', categoria: 'Categoría', clase: 'Clase PIM', responsable: 'Responsable' })[k]}</dt><dd>${h(u[k])}</dd>`).join('')}</dl>
      ${tabla([{ t: 'Parte', v: (x) => x.parte || '' }, { t: 'Tarea', v: (x) => x.preventivo }, { t: 'Frecuencia', html: true, v: (x) => etq(x.frecuencia) }, { t: 'Semana inicio', v: (x) => x.semana_inicio || '' }, { t: 'Personal', v: (x) => x.personal || '' }], r.datos.tareas)}
      <p class="mini">Al aprobar: si el código no existe en PIM se crea el equipo (con la sigla del establecimiento) y las tareas pasan al plan; las que tienen semana de inicio quedan marcadas en el cronograma del año elegido.</p>
      <div class="fgrid pmpfil"><div class="fcampo"><label>Año del cronograma</label><input id="raA" type="number" value="${Y0}"></div><div class="fcampo"><label>Nota (obligatoria para devolver)</label><input id="raN" maxlength="300"></div></div>
      <div class="acciones"><button class="b" id="raOk">Aprobar y pasar al plan</button><button class="b sec" id="raNo">Devolver para corregir</button></div><div id="raM"></div>`);
    const fin = (txt) => { aviso(p.querySelector('#raM'), 'ok', txt); setTimeout(() => { Nucleo.cerrar(); vistaRelevamiento(c); }, 900); };
    p.querySelector('#raOk').onclick = async () => { try { const x = (await api('POST', `m/preventivos/pmp/relevamientos/${id}/aprobar`, { anio: +p.querySelector('#raA').value, nota: p.querySelector('#raN').value })).relevamiento; fin(`Aprobado: ${x.resultado.tareas.length} tareas en el plan${x.resultado.activo_creado ? '; equipo nuevo creado en PIM' : ''}.`); } catch (e) { aviso(p.querySelector('#raM'), 'mal', e.message); } };
    p.querySelector('#raNo').onclick = async () => { try { await api('POST', `m/preventivos/pmp/relevamientos/${id}/rechazar`, { nota: p.querySelector('#raN').value }); fin('Devuelto para corregir.'); } catch (e) { aviso(p.querySelector('#raM'), 'mal', e.message); } };
  }
})();
