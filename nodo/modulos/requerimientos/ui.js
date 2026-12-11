// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Módulo requerimientos · «Req. Mantenimiento», «Req. Ing. Clinica» y «Ver Sábanas», todo por la API PIM.
//   Instalación  → ServiceRequest sobre el Location del servicio, con la clase de sistema PIM (Anexo B) como código.
//   Equipo médico → ServiceRequest sobre el Device, con el motivo de la lista del nodo.
(() => {
  const { h, fecha, aviso, tabla, panel, cerrar, api, pim, puede, kpis, alClicKpi, csv, icono, form } = Nucleo;
  const $ = (s, r = document) => r.querySelector(s); const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const NS = 'https://iproy.com.ar/fhir';
  // familias de la clase de sistema (prefijo del código PIM) con el nombre que usa un servicio para pedir
  const FAM = { GAS: 'Gases medicinales y gas natural', ELE: 'Electricidad e iluminación', HVAC: 'Climatización', FIL: 'Filtración de aire', EST: 'Esterilización y vapor', AGU: 'Agua e instalaciones sanitarias',
    DES: 'Desagües', FRIO: 'Frío de conservación', INC: 'Incendio', TRV: 'Ascensores', COM: 'Comunicaciones', EDI: 'Edificio, aberturas y obra civil', PIS: 'Pisos', TIC: 'Sistemas y datos' };
  // estados PIM (Tabla 9-2) agrupados como los ve un servicio o una empresa
  const GRUPO = { solicitada: 'Pendiente', 'en-revision': 'Revisión', asignada: 'En Proceso', aceptada: 'En Proceso', lista: 'En Proceso', 'en-ejecucion': 'En Proceso', 'en-espera': 'Atención', finalizada: 'Finalizado', conformada: 'Finalizado', rechazada: 'Denegado', anulada: 'Denegado' };
  const GRUPOS = [['Finalizado', '#2e7d32', 'ok'], ['En Proceso', '#1565c0', 'reloj'], ['Atención', '#ef6c00', 'alarmas'], ['Revisión', '#6a1b9a', 'filtro'], ['Pendiente', '#546e7a', 'ordenes'], ['Denegado', '#b71c1c', 'candado']];
  const TXT = { solicitada: 'Solicitada', 'en-revision': 'En revisión', asignada: 'Asignada', aceptada: 'Aceptada', lista: 'Lista para ejecutar', 'en-ejecucion': 'En ejecución', 'en-espera': 'En espera', finalizada: 'Finalizada', conformada: 'Conformada', rechazada: 'Rechazada', anulada: 'Anulada' };
  const SIG = { solicitada: ['en-revision', 'asignada', 'rechazada', 'anulada'], 'en-revision': ['asignada', 'rechazada', 'anulada'], asignada: ['aceptada', 'en-revision', 'anulada'], aceptada: ['lista', 'en-ejecucion', 'en-espera', 'anulada'],
    lista: ['en-ejecucion', 'en-espera', 'anulada'], 'en-ejecucion': ['en-espera', 'finalizada'], 'en-espera': ['en-ejecucion', 'aceptada', 'anulada'], finalizada: ['conformada', 'en-ejecucion'] };
  const CON_MOTIVO = ['en-espera', 'rechazada', 'anulada', 'en-revision'];
  const est = (t) => t.businessStatus?.coding?.[0]?.code || t.status;
  const todo = async (ruta, tope = 2000) => { const o = []; let off = 0; for (;;) { const b = (await pim('GET', `${ruta}${ruta.includes('?') ? '&' : '?'}_count=200&_offset=${off}`)).cuerpo; const e = (b.entry || []).map((x) => x.resource); o.push(...e); off += e.length; if (!e.length || o.length >= (b.total ?? 0) || o.length >= tope) break; } return o; };
  const codLocal = (l) => (l?.identifier || []).find((i) => (i.system || '').endsWith('/sid/local'))?.value || '';
  const codActivo = (d) => (d?.identifier || []).find((i) => (i.system || '').endsWith('/sid/activo'))?.value || d?.identifier?.[0]?.value || '';
  const nomActivo = (d) => d.deviceName?.[0]?.name || d.modelNumber || d.id;
  /** Categoría de riesgo NFPA 99 del equipo o sistema (1 = la falla puede causar muerte o lesión grave … 4 = sin efecto sobre el paciente). */
  const riesgoDe = (d) => { const c = (d?.extension || []).find((x) => (x.url || '').endsWith('pim-categoria-riesgo'))?.valueCoding?.code; return c ? +c : null; };
  const etRiesgo = (n) => n ? `<span class="et ${n === 1 ? 'rojo' : n === 2 ? 'nar' : n === 3 ? 'ama' : 'gris'}" title="Categoría de riesgo NFPA 99">NFPA 99 · ${n}</span>` : '';
  const numCorto = (n) => String(n || '').replace(/^.*?-0*(\d+)$/, '$1');
  /** Código a la vista: número – servicio – (clase de sistema | código del equipo). El tercer tramo dice si es instalación o equipo médico. */
  const codigoOrden = (num, servicio, tercero) => [numCorto(num), servicio || 'S/S', tercero || 'S/C'].join('-');
  let cache = null;
  async function base() {
    if (cache) return cache;
    const [yo, locs, cs, L] = await Promise.all([api('GET', 'm/requerimientos/yo'), todo('Location'), pim('GET', 'CodeSystem/pim-sistema').then((r) => r.cuerpo.concept || []).catch(() => []), Nucleo.listas(['categoria_solicitud', 'tipo_mantenimiento'])]);
    const vals = (k) => (L[k]?.valores || []).filter((v) => v.activo !== 0);
    const servicios = locs.filter((l) => l.status !== 'inactive' && !(l.meta?.profile || []).some((p) => p.endsWith('pim-establecimiento'))).map((l) => ({ id: l.id, nombre: l.name, codigo: codLocal(l) })).sort((a, b) => a.nombre.localeCompare(b.nombre));
    cache = { yo, servicios, motivos: vals('categoria_solicitud'), tipos: vals('tipo_mantenimiento'), sistemas: cs.map((c) => ({ codigo: c.code, nombre: c.display || c.code, fam: c.code.split('-')[0] })) };
    setTimeout(() => { cache = null; }, 120000);   // dos minutos: un alta de servicio aparece sin reingresar
    return cache;
  }
  const opServicio = (B, v) => `<option value="">— Seleccione un servicio —</option>${B.servicios.map((s) => `<option value="${h(s.id)}" ${s.id === v ? 'selected' : ''}>${h(s.nombre)}</option>`).join('')}`;
  // PIM: en instalaciones el riesgo ante la falla es la categoría NFPA 99 del sistema (perfil pim-sistema). Para que llegue a la orden,
  // el pedido puede nombrar la instalación concreta (Device) además de la categoría.
  const esSistema = (d) => (d?.meta?.profile || []).some((x) => x.endsWith('pim-sistema'));
  const campoInstalacion = '<div class="fcampo" data-todo="1"><label>Instalación (opcional)</label><select name="instalacion" disabled><option value="">— Primero elegí la categoría —</option></select><small class="fayuda" data-ri></small></div>';
  const enlazarInstalacion = (f) => { const sc = f.categoria, si = f.instalacion; if (!sc || !si) return () => null; let lista = [];
    const nota = () => { const d = lista.find((x) => x.id === si.value); const n = f.querySelector('[data-ri]'); if (n) n.innerHTML = d ? (etRiesgo(riesgoDe(d)) || 'Sin categoría de riesgo cargada') : (lista.length ? 'Si sabés cuál es, elegila: la orden queda unida a esa instalación y a su categoría de riesgo.' : ''); };
    sc.onchange = async () => { si.disabled = true; si.innerHTML = '<option value="">Cargando…</option>'; lista = [];
      try { if (sc.value) lista = (await todo('Device?type=' + encodeURIComponent(sc.value), 400)).filter((d) => d.status === 'active' && esSistema(d)).sort((a, b) => codActivo(a).localeCompare(codActivo(b))); } catch (x) { lista = []; }
      si.innerHTML = `<option value="">${lista.length ? '— Toda la categoría —' : (sc.value ? '— No hay instalaciones cargadas en esta categoría —' : '— Primero elegí la categoría —')}</option>` + lista.map((d) => `<option value="${h(d.id)}">${h(codActivo(d))} · ${h(nomActivo(d))}</option>`).join('');
      si.disabled = !lista.length; nota(); };
    si.onchange = nota;
    return () => lista.find((x) => x.id === si.value) || null; };
  const opSistema = (B) => `<option value="">— Seleccione una categoría —</option>${Object.keys(FAM).filter((f) => B.sistemas.some((s) => s.fam === f)).map((f) => `<optgroup label="${h(FAM[f])}">${B.sistemas.filter((s) => s.fam === f).map((s) => `<option value="${h(s.codigo)}">${h(s.nombre)}</option>`).join('')}</optgroup>`).join('')}
    ${B.sistemas.filter((s) => !FAM[s.fam]).map((s) => `<option value="${h(s.codigo)}">${h(s.nombre)}</option>`).join('')}`;
  /** Bloque «servicio»: fijo si el usuario tiene uno asignado y no es transversal; si no, lo elige (y se recuerda el último). */
  const bloqueServicio = (B, etiqueta) => { const fijo = B.yo.servicio && !B.yo.transversal; const v = fijo ? B.yo.servicio : (B.yo.ultimo || B.yo.servicio || '');
    return fijo ? `<label>${etiqueta}</label><input value="${h(B.yo.servicio_nombre || '')}" disabled><input type="hidden" name="servicio" value="${h(B.yo.servicio)}">`
      : `<label>${etiqueta} <b class="req">*</b></label><select name="servicio" required>${opServicio(B, v)}</select>`; };
  const enviado = (el, r, cod, otra) => { el.innerHTML = `<div class="tarjeta" style="text-align:center"><div style="font-size:42px;color:#2e7d32">${icono('ok')}</div><h2>¡Solicitud enviada!</h2>
      <p>Orden <b>${h(r.orden || '—')}</b> · código <b>${h(cod)}</b></p><p class="mini">Solicitud ${h(r.solicitud)}. Podés seguirla en «Ver Sábanas».</p><div class="acciones" style="justify-content:center"><button class="b" id="rOtra">Nueva Solicitud</button></div></div>`;
    $('#rOtra', el).onclick = otra; };
  async function crear(sr, B, servicioId) {
    const r = await pim('POST', 'ServiceRequest', sr);
    if (!(B.yo.servicio && !B.yo.transversal)) api('PUT', 'm/requerimientos/yo/ultimo', { local_id: servicioId }).then(() => { if (cache) cache.yo.ultimo = servicioId; }).catch(() => {});
    // la cabecera X-PIM-Task trae la referencia (Task/<id>); el número a la vista se lee de la orden
    const ref = r.cab.get('X-PIM-Task') || ''; let orden = '';
    if (ref) { try { orden = (await pim('GET', ref)).cuerpo.identifier?.[0]?.value || ''; } catch (x) { /* el solicitante puede no tener lectura de órdenes: queda el número de solicitud */ } }
    return { solicitud: r.cuerpo.identifier?.[0]?.value || r.cuerpo.id, orden };
  }

  // ---------------------------------------------------------------- Req. Mantenimiento (instalaciones)
  Nucleo.pestana({ id: 'sg_requerimientos', titulo: 'Req. Mantenimiento', orden: 21, cap: 'pim.solicitar', grupo: 'mant', icono: 'solicitud', desc: 'Pedir un trabajo sobre una instalación', render: async function pintar(el) {
    const B = await base(); const u = Nucleo.sesion.usuario;
    el.innerHTML = `<div class="tarjeta"><h2>Req. Mantenimiento</h2><form class="form" id="rmF"><div class="fgrid">
      <div class="fcampo"><label>Nombre y apellido</label><input value="${h(u.nombre || u.usuario)}" disabled>${B.yo.transversal ? '<small class="fayuda">Transversal: podés pedir para cualquier servicio</small>' : ''}</div>
      <div class="fcampo">${bloqueServicio(B, 'Servicio')}</div>
      <div class="fcampo" data-todo="1"><label>Categoria <b class="req">*</b></label><select name="categoria" required>${opSistema(B)}</select></div>
      ${campoInstalacion}
      <div class="fcampo" data-todo="1"><label>Detalle del trabajo <b class="req">*</b></label><textarea name="detalle" required maxlength="5000" placeholder="Contá qué pasa y dónde."></textarea></div></div>
      <div class="acciones"><button class="b" type="submit">Enviar Pedido</button></div><div class="fmsg"></div></form></div>`;
    const instRM = enlazarInstalacion($('#rmF', el));
    $('#rmF', el).onsubmit = async (e) => { e.preventDefault(); const f = e.target; const m = $('.fmsg', f); const b = $('button[type=submit]', f);
      try { const s = B.servicios.find((x) => x.id === f.servicio.value); const c = B.sistemas.find((x) => x.codigo === f.categoria.value);
        if (!s) throw new Error('Elegí el servicio'); if (!c) throw new Error('Elegí la categoría');
        b.disabled = true;
        const di = instRM();
        const r = await crear({ resourceType: 'ServiceRequest', status: 'active', intent: 'order', ...(di ? { subject: { reference: 'Device/' + di.id, display: nomActivo(di) }, locationReference: [{ reference: 'Location/' + s.id }] } : { subject: { reference: 'Location/' + s.id, display: s.nombre } }),
          code: { coding: [{ system: NS + '/CodeSystem/pim-sistema', code: c.codigo, display: c.nombre }], text: c.nombre }, note: [{ text: f.detalle.value.trim() }], requester: { display: u.nombre || u.usuario } }, B, s.id);
        enviado(el, r, codigoOrden(r.orden, s.codigo, di ? codActivo(di) : c.codigo), () => pintar(el));
      } catch (x) { aviso(m, 'mal', x.message); } finally { b.disabled = false; } };
  } });

  // ---------------------------------------------------------------- Req. Ing. Clinica (equipo médico o instalación, excluyentes)
  Nucleo.pestana({ id: 'bio_nuevo_req', titulo: 'Req. Ing. Clinica', orden: 22, cap: 'pim.solicitar', grupo: 'mant', icono: 'inventario', desc: 'Equipo médico o instalación', render: async function pintar(el) {
    const B = await base(); const u = Nucleo.sesion.usuario; let modo = ''; let equipos = null; let elegido = null;
    el.innerHTML = `<div class="tarjeta"><h2>Req. Ing. Clinica</h2><form class="form" id="rbF"><div class="fgrid">
      <div class="fcampo"><label>Solicitante</label><input value="${h(u.nombre || u.usuario)}" disabled></div><div class="fcampo">${bloqueServicio(B, 'Servicio solicitante')}</div></div>
      <div class="kpis" id="rbM" style="margin:12px 0"></div><div id="rbC"></div>
      <div class="fcampo" data-todo="1"><label>Detalle del trabajo <b class="req">*</b></label><textarea name="detalle" required maxlength="5000"></textarea></div>
      <div class="acciones"><button class="b" type="submit">Enviar Pedido</button></div><div class="fmsg"></div></form></div>`;
    const f = $('#rbF', el); const c = $('#rbC', el);
    const pintaModo = () => { $('#rbM', el).innerHTML = kpis([{ t: 'Equipamiento médico PMA', n: '', sub: 'Un equipo del inventario', icono: 'inventario', color: '#c2185b', k: 'pma', activo: modo === 'pma' }, { t: 'Instalaciones Hospitalarias', n: '', sub: 'Un sistema del edificio', icono: 'modulo', color: '#1565c0', k: 'inst', activo: modo === 'inst' }]);
      alClicKpi($('#rbM', el), async (k) => { modo = k; elegido = null; pintaModo(); await pintaCuerpo(); }); };
    let instRB = () => null;
    const pintaCuerpo = async () => {
      if (modo === 'inst') { c.innerHTML = `<div class="fgrid"><div class="fcampo" data-todo="1"><label>Categoria <b class="req">*</b></label><select name="categoria" required>${opSistema(B)}</select></div>${campoInstalacion}</div>`; instRB = enlazarInstalacion(f); return; }
      if (modo !== 'pma') { c.innerHTML = '<p class="mini">Elegí arriba si el pedido es por un equipo médico o por una instalación.</p>'; return; }
      if (!equipos) { c.innerHTML = '<p class="mini">Cargando equipos…</p>'; equipos = (await todo('Device')).filter((d) => d.status === 'active'); }
      const conSrv = [...new Set(equipos.map((d) => d.location?.display).filter(Boolean))].sort();
      c.innerHTML = `<div class="fgrid"><div class="fcampo"><label>Equipo (PMA) <b class="req">*</b></label><input type="search" id="rbQ" placeholder="Código, equipo, marca, modelo o serie" autocomplete="off"></div>
        <div class="fcampo"><label>Dónde está</label><select id="rbS"><option value="">Todos los servicios (${equipos.length})</option>${conSrv.map((s) => `<option>${h(s)}</option>`).join('')}</select></div>
        <div class="fcampo" data-todo="1"><div id="rbL"></div></div>
        <div class="fcampo" data-todo="1"><label>Qué le pasa <b class="req">*</b></label><select name="motivo" required><option value="">— Elegí —</option>${B.motivos.map((v) => `<option value="${h(v.codigo)}">${h(v.texto)}</option>`).join('')}</select></div></div>`;
      const lista = () => { const t = $('#rbQ', c).value.trim().toLowerCase(); const s = $('#rbS', c).value;
        const l = equipos.filter((d) => (!s || d.location?.display === s) && (!t || [nomActivo(d), codActivo(d), d.manufacturer, d.modelNumber, d.serialNumber].filter(Boolean).join(' ').toLowerCase().includes(t))).slice(0, 12);
        $('#rbL', c).innerHTML = elegido ? `<p><span class="et verde">Elegido</span> <b>${h(nomActivo(elegido))}</b> · ${h(codActivo(elegido))} · ${h(elegido.location?.display || 'sin ubicación')} ${etRiesgo(riesgoDe(elegido))} <button type="button" class="b sec" id="rbX">✕ Cambiar</button></p>`
          : (l.length ? tabla([{ t: 'Código', v: (d) => codActivo(d) }, { t: 'Equipo', v: (d) => nomActivo(d) }, { t: 'Marca y modelo', v: (d) => [d.manufacturer, d.modelNumber].filter(Boolean).join(' ') }, { t: 'Serie', v: (d) => d.serialNumber || '' }, { t: 'Servicio', v: (d) => d.location?.display || '' }, { t: 'Riesgo', html: true, v: (d) => etRiesgo(riesgoDe(d)) }], l, (d) => { elegido = d; lista(); })
            : '<p class="mini">Ningún equipo coincide. Si no figura, pedí su alta en Inventario.</p>');
        const x = $('#rbX', c); if (x) x.onclick = () => { elegido = null; lista(); }; };
      $('#rbQ', c).oninput = lista; $('#rbS', c).onchange = lista; lista();
    };
    pintaModo(); await pintaCuerpo();
    f.onsubmit = async (e) => { e.preventDefault(); const m = $('.fmsg', f); const b = $('button[type=submit]', f);
      try { const s = B.servicios.find((x) => x.id === f.servicio.value); if (!s) throw new Error('Elegí el servicio solicitante'); if (!modo) throw new Error('Elegí si es un equipo médico o una instalación');
        const sr = { resourceType: 'ServiceRequest', status: 'active', intent: 'order', note: [{ text: f.detalle.value.trim() }], requester: { display: u.nombre || u.usuario } }; let tercero;
        if (modo === 'pma') { if (!elegido) throw new Error('Elegí el equipo de la lista'); const mo = B.motivos.find((v) => v.codigo === f.motivo.value); if (!mo) throw new Error('Elegí qué le pasa');
          sr.subject = { reference: 'Device/' + elegido.id, display: nomActivo(elegido) }; sr.locationReference = [{ reference: 'Location/' + s.id }]; sr.code = { coding: [{ code: mo.codigo }], text: mo.texto }; tercero = codActivo(elegido); }
        else { const ci = B.sistemas.find((x) => x.codigo === f.categoria.value); if (!ci) throw new Error('Elegí la categoría');
          const di = instRB(); if (di) { sr.subject = { reference: 'Device/' + di.id, display: nomActivo(di) }; sr.locationReference = [{ reference: 'Location/' + s.id }]; } else sr.subject = { reference: 'Location/' + s.id, display: s.nombre };
          sr.code = { coding: [{ system: NS + '/CodeSystem/pim-sistema', code: ci.codigo, display: ci.nombre }], text: ci.nombre }; tercero = di ? codActivo(di) : ci.codigo; }
        b.disabled = true; const r = await crear(sr, B, s.id); enviado(el, r, codigoOrden(r.orden, s.codigo, tercero), () => pintar(el));
      } catch (x) { aviso(m, 'mal', x.message); } finally { b.disabled = false; } };
  } });

  // ---------------------------------------------------------------- Ver Sábanas (órdenes por empresa)
  // Clon de «Ver Sábanas» del sistema anterior (pedidos-req.js) con la estética de iProy: selector de empresa que se recuerda,
  // banda de título con el total, barra con meses (varios a la vez, para certificar), tipo de tarea, búsqueda, contador,
  // Excel y actualizar; tabla de 6 columnas compuestas (ORDEN · FECHA INGRESO · DETALLE · TIPO / FALLA · ESTADO / OBS. ·
  // FECHA FIN / ENVÍO). Los cambios de una fila se juntan y se mandan con el avión de papel en UNA transición PIM
  // (estado, motivo, tipo de mantenimiento, modo de falla ISO 14224 y la fecha de fin como nota). «Cargar más» trae el resto.
  // Misma sábana, tres accesos: todas las órdenes, solo equipamiento médico («Ver Sábanas Bio») y la del pañol.
  const estiloSab = () => { if (document.getElementById('sab-css')) return; const s = document.createElement('style'); s.id = 'sab-css'; s.textContent = `
.sbx{display:flex;flex-direction:column;gap:12px}
.sbx-emp{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:8px 14px;border:1px solid var(--borde);border-radius:12px;background:rgba(255,255,255,.9)}
.sbx-emp label{font-weight:700;font-size:13px;color:var(--gris);white-space:nowrap}.sbx-emp select{min-width:220px;width:auto;flex:0 1 320px}
.sbx-emp .sbx-badge{font-size:12px;color:var(--az3);background:color-mix(in srgb,var(--az3) 10%,#fff);border:1px solid color-mix(in srgb,var(--az3) 25%,#fff);border-radius:999px;padding:3px 10px}
.sbx-cab{border:1px solid var(--borde);border-radius:14px;background:linear-gradient(135deg,#fff 40%,color-mix(in srgb,var(--az3) 9%,#fff));box-shadow:var(--sombra);position:sticky;top:58px;z-index:9}
.sbx-cab-in{display:flex;align-items:center;gap:14px;padding:10px 14px;flex-wrap:wrap}
.sbx-brand{display:flex;align-items:center;gap:12px;min-width:220px}
.sbx-ico{width:42px;height:42px;border-radius:12px;display:grid;place-items:center;color:var(--az3);background:color-mix(in srgb,var(--az3) 13%,#fff);border:1px solid color-mix(in srgb,var(--az3) 25%,#fff)}
.sbx-ico svg{width:22px;height:22px}.sbx-tit{font-weight:800;font-size:16px;line-height:1.2}.sbx-sub{font-size:12px;color:var(--gris)}
.sbx-fil{display:flex;align-items:center;gap:8px;flex:1;flex-wrap:wrap}
.sbx-fil select,.sbx-fil input{width:auto;padding:6px 10px;border-radius:9px;font-size:13.5px}.sbx-fil input{flex:1 1 180px;min-width:150px}
.sbx-mbtn{position:relative;display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border:1px solid var(--borde);border-radius:9px;background:#fff;cursor:pointer;font-size:13.5px}
.sbx-mbtn.dot::after,.sbx-fil select.dot+i,.sbx-dot{content:"";position:absolute;top:-3px;right:-3px;width:9px;height:9px;border-radius:50%;background:#fbc02d;border:1.5px solid #fff}
.sbx-cont{font-size:12.5px;font-weight:700;color:var(--az3);background:color-mix(in srgb,var(--az3) 9%,#fff);border:1px solid color-mix(in srgb,var(--az3) 22%,#fff);border-radius:8px;padding:5px 10px;white-space:nowrap}
.sbx-esp{flex:1}.sbx-xls{background:#107c41!important;border-color:#107c41!important;color:#fff!important}
.sbx-ref svg{transition:transform .5s}.sbx-ref.gira svg{animation:sbxg .8s linear infinite}@keyframes sbxg{to{transform:rotate(360deg)}}
.sbx-pmes{position:fixed;z-index:9990;background:#fff;border:1px solid var(--borde);border-radius:12px;box-shadow:var(--sombra2);padding:8px;min-width:240px;max-height:320px;overflow:auto;display:none}
.sbx-pmes.ver{display:block}.sbx-pmes label{display:flex;gap:8px;align-items:center;padding:4px 6px;border-radius:7px;cursor:pointer;font-size:13.5px}.sbx-pmes label:hover{background:var(--cel)}
.sbx-pmes hr{border:0;border-top:1px solid var(--borde);margin:4px 0}
.sbx-pmes label{white-space:nowrap}.sbx-pmes input[type=checkbox]{width:16px;height:16px;min-width:16px;flex:0 0 16px;margin:0;padding:0;box-shadow:none}
.sbx-banner{display:none;align-items:center;gap:10px;padding:8px 14px;border:1px solid color-mix(in srgb,var(--az3) 25%,#fff);background:color-mix(in srgb,var(--az3) 7%,#fff);color:var(--az3);font-weight:600;border-radius:10px}
.sbx-banner.ver{display:flex}.sbx-spin{width:16px;height:16px;border:2px solid color-mix(in srgb,var(--az3) 25%,#fff);border-top-color:var(--az3);border-radius:50%;animation:sbxg .7s linear infinite}
.sbx-wrap{overflow-x:auto;background:#fff;border:1px solid var(--borde);border-radius:14px;box-shadow:var(--sombra)}
.sbx-t{width:100%;border-collapse:separate;border-spacing:0;table-layout:fixed;font-size:13.4px}
.sbx-t thead th{background:color-mix(in srgb,var(--az3) 8%,#fff);color:var(--txt);padding:10px 8px;font-size:11.5px;letter-spacing:.04em;font-weight:700;text-align:center;border-bottom:1px solid var(--borde);position:sticky;top:0;z-index:2;white-space:normal;line-height:1.25}
.sbx-t tbody td{padding:9px 8px;border-bottom:1px solid #edf1f7;vertical-align:middle}
.sbx-t tbody tr:hover{background:color-mix(in srgb,var(--az3) 4%,#fff)}
.sbx-t .c-ord{width:86px;text-align:center}.sbx-t .c-fec{width:104px;text-align:center}.sbx-t .c-det{width:auto;text-align:left}
.sbx-t .c-tip,.sbx-t .c-est,.sbx-t .c-env{width:150px}
.sbx-num{display:block;font-weight:800;font-family:ui-monospace,Consolas,monospace;color:var(--az3);font-size:13.5px}
.sbx-cod{display:block;font-size:10.5px;color:var(--gris);margin:2px 0 6px;word-break:break-all}
.sbx-b3{border:0;border-radius:9px;width:38px;height:32px;display:inline-grid;place-items:center;cursor:pointer;color:#fff;transition:transform .12s,box-shadow .12s,filter .12s}
.sbx-b3 svg{width:17px;height:17px}.sbx-b3:hover{transform:translateY(-1px);filter:brightness(1.05)}.sbx-b3:active{transform:translateY(1px)}
.sbx-imp{background:linear-gradient(165deg,#66bb6a,#2e7d32);box-shadow:0 3px 0 #1b5e20,0 5px 12px rgba(46,125,50,.3)}
.sbx-env{background:linear-gradient(165deg,#42a5f5,#1565c0);box-shadow:0 3px 0 #0d47a1,0 5px 12px rgba(21,101,192,.3);width:100%;height:34px}
.sbx-env:disabled{background:#cfd8e3;box-shadow:none;cursor:default;transform:none}.sbx-env.ok{background:linear-gradient(165deg,#66bb6a,#2e7d32);box-shadow:0 3px 0 #1b5e20}
.sbx-env.err{background:linear-gradient(165deg,#ef5350,#c62828);box-shadow:0 3px 0 #8e0000}.sbx-env.pend{animation:sbxp 1.6s ease-in-out infinite}
@keyframes sbxp{50%{box-shadow:0 3px 0 #0d47a1,0 0 0 5px color-mix(in srgb,#1565c0 25%,transparent)}}
.sbx-fec{font-weight:600;white-space:nowrap;font-size:12.5px}.sbx-hora{display:block;font-size:11px;color:var(--gris)}
.sbx-card{border:1px solid var(--borde);border-radius:11px;padding:9px 11px;display:flex;flex-direction:column;gap:5px;background:linear-gradient(135deg,#fbfcfe,#f3f6fb)}
.sbx-row{display:flex;gap:8px;align-items:flex-start;font-size:12.4px;color:var(--gris);line-height:1.35}.sbx-row svg{width:14px;height:14px;flex:none;margin-top:2px;color:var(--az3)}
.sbx-row[hidden]{display:none}.sbx-row.det{color:var(--txt);font-weight:600;font-size:13px}.sbx-row .et{margin-left:2px}
.sbx-cmp{display:flex;flex-direction:column;gap:6px}.sbx-cmp select,.sbx-cmp input{width:100%;font-size:12.5px;padding:5px 6px;border-radius:7px;box-sizing:border-box}
.sbx-est{font-weight:700;text-align:center}.sbx-est.g-fin{background:#e8f5e9;color:#2e7d32;border-color:#a5d6a7}.sbx-est.g-proc{background:#e3f2fd;color:#1565c0;border-color:#90caf9}
.sbx-est.g-aten{background:#fff3e0;color:#e65100;border-color:#ffcc80}.sbx-est.g-rev{background:#f3e5f5;color:#6a1b9a;border-color:#ce93d8}.sbx-est.g-pend{background:#eceff1;color:#455a64;border-color:#b0bec5}.sbx-est.g-den{background:#ffebee;color:#b71c1c;border-color:#ef9a9a}
.sbx-falla{border-color:color-mix(in srgb,var(--az3) 45%,#fff)!important;background:color-mix(in srgb,var(--az3) 5%,#fff)!important;color:var(--az3)}
.sbx-camb{outline:2px solid #fbc02d;outline-offset:1px}
.sbx-fila-ok{background:#f7faf7}.sbx-fila-ok td{color:var(--gris)}
.sbx-urg .c-ord .sbx-num::after{content:" ●";color:#d81b60;font-size:11px}
.sbx-vacio{display:flex;flex-direction:column;align-items:center;gap:8px;padding:46px 20px;color:var(--gris);text-align:center;border:2px dashed var(--borde);border-radius:14px;margin:14px;background:linear-gradient(135deg,#fbfcfe,#f3f6fb)}
.sbx-vacio svg{width:46px;height:46px;opacity:.45;animation:sbxf 3s ease-in-out infinite}@keyframes sbxf{50%{transform:translateY(-8px)}}
.sbx-vacio b{font-size:18px;color:var(--txt)}
.sbx-sk td div{height:38px;border-radius:8px;background:linear-gradient(90deg,#e8edf4 0%,#f4f7fb 50%,#e8edf4 100%);background-size:200% 100%;animation:sbxs 1.4s infinite}@keyframes sbxs{0%{background-position:200% 0}100%{background-position:-200% 0}}
.sbx-mas{display:flex;justify-content:center;padding:4px}.sbx-fin{text-align:center;color:var(--gris);font-style:italic;padding:8px;font-size:13px}
.sbx-pag{display:flex;gap:8px;align-items:center;justify-content:center;flex-wrap:wrap;font-size:13px;color:var(--gris)}
@media (max-width:900px){.sbx-cab{position:static}.sbx-t .c-tip,.sbx-t .c-est,.sbx-t .c-env{width:128px}}
@media (max-width:768px){.sbx-wrap{background:none;border:0;box-shadow:none}.sbx-t thead{display:none}.sbx-t,.sbx-t tbody{display:block}
.sbx-t tbody tr{display:block;margin:0 0 12px;padding:10px 12px;border:1px solid var(--borde);border-radius:14px;background:#fff;box-shadow:var(--sombra)}
.sbx-t tbody td{display:block;width:auto!important;border-bottom:1px dashed #edf1f7;padding:7px 0;text-align:left!important}
.sbx-t tbody td::before{content:attr(data-l);display:block;font-size:10.5px;font-weight:700;letter-spacing:.05em;color:var(--gris);text-transform:uppercase;margin-bottom:4px}
.sbx-t tbody td.c-ord{display:flex;align-items:center;gap:10px}.sbx-t tbody td.c-ord::before{flex:1;margin:0}.sbx-t td:last-child{border:0}
.sbx-t td.c-env .sbx-cmp{flex-direction:row;align-items:center}.sbx-t td.c-env .sbx-env{width:52px;height:44px;flex:none}}
`; document.head.appendChild(s); };
  const AVION = '<svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 3 10 14"/><path d="m21 3-7 18-4-7-7-4z"/></svg>';
  const GCLS = { Finalizado: 'g-fin', 'En Proceso': 'g-proc', 'Atención': 'g-aten', 'Revisión': 'g-rev', Pendiente: 'g-pend', Denegado: 'g-den' };
  const MESN = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
  const nomMes = (m, largo) => { const [a, n] = m.split('-'); const t = MESN[+n - 1] || m; return (largo ? t : t.slice(0, 3)) + ' ' + a; };
  const dma = (iso) => { if (!iso) return ''; const d = new Date(iso); return isNaN(d) ? '' : `${String(d.getDate()).padStart(2, '0')}/${String(d.getMonth() + 1).padStart(2, '0')}/${d.getFullYear()}`; };
  const hm = (iso) => { if (!iso) return ''; const d = new Date(iso); return isNaN(d) ? '' : d.toLocaleTimeString('es-AR', { hour: '2-digit', minute: '2-digit', hour12: false }); };
  for (const SB of [{ id: 'sg_sabanas_ver', titulo: 'Ver Sábanas', orden: 23, icono: 'ordenes', desc: 'Órdenes por empresa, con cambios en la fila', bio: false, archivo: 'sabana-ordenes' },
    { id: 'sabanas_bio', titulo: 'Ver Sábanas Bio', orden: 24, icono: 'inventario', desc: 'Órdenes de equipamiento médico por empresa', bio: true, archivo: 'sabana-bio' },
    { id: 'panol_ver_sabanas', titulo: 'Ver Sábanas', orden: 31, icono: 'stock', desc: 'Órdenes por empresa con lo entregado por el pañol', bio: false, archivo: 'sabana-panol', grupo: 'panol' }])
  Nucleo.pestana({ id: SB.id, titulo: SB.titulo, orden: SB.orden, cap: SB.grupo === 'panol' ? 'stock.ver' : 'pim.usar', grupo: SB.grupo || 'mant', icono: SB.icono, desc: SB.desc, render: async (el) => {
    estiloSab();
    const B = await base(); const POR = B.yo.cfg.por_pagina || 50; const LOTE = B.yo.cfg.max_ordenes || 1000; const opera = puede('pim.ordenes.operar');
    const [orgs, devs, LF] = await Promise.all([todo('Organization', 500), todo('Device', 20000), Nucleo.listas(['modo_falla']).catch(() => ({}))]); const tipos = B.tipos;
    const fallas = (LF.modo_falla?.valores || []).filter((v) => v.activo !== 0);
    const sisDev = Object.fromEntries(devs.map((d) => [d.id, esSistema(d)]));
    const codDev = Object.fromEntries(devs.map((d) => [d.id, codActivo(d)])); const rieDev = Object.fromEntries(devs.map((d) => [d.id, riesgoDe(d)])); const codSrv = Object.fromEntries(B.servicios.map((s) => [s.id, s.codigo]));
    const empresas = orgs.filter((o) => !(o.meta?.profile || []).some((p) => p.endsWith('pim-organismo'))).map((o) => ({ id: o.id, nombre: o.name || o.id, baja: o.active === false })).sort((a, b) => a.nombre.localeCompare(b.nombre));   // 1.8.1: también las dadas de baja (contratos anteriores: sus órdenes siguen en el histórico)
    const codOrg = Object.fromEntries(orgs.map((o) => [o.id, (o.identifier || []).find((i) => (i.system || '').endsWith('/sid/empresa'))?.value || o.identifier?.[0]?.value || '']));
    const LK = 'iproy_sab_' + SB.id; const guarda = (k, v) => { try { localStorage.setItem(LK + k, JSON.stringify(v)); } catch { /* sin almacenamiento */ } };
    const lee = (k, d) => { try { const v = JSON.parse(localStorage.getItem(LK + k)); return v ?? d; } catch { return d; } };
    const F = { empresa: lee('_emp', ''), meses: lee('_meses', []), tipo: '', q: '', grupo: '' };
    if (F.empresa && !['*', '-'].includes(F.empresa) && !empresas.some((e) => e.id === F.empresa)) F.empresa = '';
    let T = []; let pag = 0; let total = 0; let offset = 0; let cargando = false; const P = {}; const enviadas = new Set(); const sol = {};
    const mesDe = (t) => (t.authoredOn || '').slice(0, 7);
    const tipoDe = (t) => (t.extension || []).find((x) => (x.url || '').endsWith('pim-tipo-mantenimiento'))?.valueCoding?.code || '';
    const fallaDe = (t) => (t.extension || []).find((x) => (x.url || '').endsWith('pim-modo-falla'))?.valueCoding?.code || '';
    const ref = (r) => (r?.reference || '').split('/')[1] || '';
    const tercero = (t) => t.focus ? (codDev[ref(t.focus)] || 'S/C') : (t.code?.coding?.[0]?.code || 'S/C');
    const cod = (t) => codigoOrden(t.identifier?.[0]?.value, codSrv[ref(t.location)], tercero(t));
    const esEquipo = (t) => !!t.focus && !sisDev[ref(t.focus)];
    const nomEmp = () => F.empresa === '*' ? 'Todas las empresas' : F.empresa === '-' ? 'Sin empresa' : (empresas.find((e) => e.id === F.empresa)?.nombre || '');
    el.innerHTML = `<div class="sbx">
      <div class="sbx-emp"><label>${icono('usuarios')} Empresa:</label><select id="vE"><option value="">Seleccionar empresa…</option><option value="*">Todas las empresas</option><option value="-">— Sin empresa —</option>${empresas.filter((o) => !o.baja).map((o) => `<option value="${h(o.id)}">${h(o.nombre)}</option>`).join('')}${empresas.some((o) => o.baja) ? `<optgroup label="Empresas anteriores">${empresas.filter((o) => o.baja).map((o) => `<option value="${h(o.id)}">${h(o.nombre)}</option>`).join('')}</optgroup>` : ''}</select>
        <span class="sbx-badge" id="vEb">Sin empresa seleccionada</span></div>
      <div class="sbx-cab"><div class="sbx-cab-in"><div class="sbx-brand"><div class="sbx-ico">${icono(SB.icono)}</div><div><div class="sbx-tit" id="vTit">${h(SB.titulo)}</div><div class="sbx-sub" id="vSub">— órdenes</div></div></div>
        <div class="sbx-fil"><button class="sbx-mbtn" id="vMb" type="button" title="Elegir uno o varios meses (para certificar)">Todos los meses ▾</button>
          <select id="vT" title="Tipo de tarea"><option value="">Tipo de Tarea</option>${tipos.map((v) => `<option value="${h(v.codigo)}">${h(v.texto)}</option>`).join('')}</select>
          <input id="vQ" type="search" placeholder="Buscar orden, servicio, detalle…" autocomplete="off"><span class="sbx-cont" id="vN">— órdenes</span><span class="sbx-esp"></span>
          <button class="b sec" id="vL" type="button">Limpiar</button>${opera ? `<button class="b sec" id="vR" type="button">${icono('usuarios')} Operarios</button>` : ''}
          <button class="b sbx-xls" id="vX" type="button">${icono('bajar')} Excel</button><button class="ib sbx-ref" id="vRf" type="button" title="Actualizar desde el inicio">${icono('hist')}</button></div></div></div>
      <div class="sbx-pmes" id="vMM"></div>
      <div id="vK"></div><div class="sbx-banner" id="vBn"><div class="sbx-spin"></div><span>Cargando órdenes…</span></div><div id="vMsg"></div>
      <div class="sbx-wrap"><table class="sbx-t"><colgroup><col class="c-ord"><col class="c-fec"><col class="c-det"><col class="c-tip"><col class="c-est"><col class="c-env"></colgroup>
        <thead><tr><th class="c-ord">ORDEN</th><th class="c-fec">FECHA INGRESO</th><th class="c-det">DETALLE DEL PEDIDO</th><th class="c-tip">TIPO / FALLA</th><th class="c-est">ESTADO / OBS.</th><th class="c-env">FECHA FIN / ENVÍO</th></tr></thead><tbody id="vB"></tbody></table></div>
      <div id="vPg"></div><div class="sbx-mas" id="vMas"></div><div class="sbx-fin" id="vFin"></div></div>`;
    const vacio = (ic, tit, txt) => `<tr><td colspan="6" style="padding:0;border:0"><div class="sbx-vacio">${icono(ic)}<b>${h(tit)}</b><span>${h(txt)}</span></div></td></tr>`;
    const banner = (txt) => { const b = $('#vBn', el); b.classList.toggle('ver', !!txt); if (txt) b.querySelector('span').textContent = txt; };
    const esqueleto = () => { $('#vB', el).innerHTML = Array.from({ length: 7 }, () => `<tr class="sbx-sk">${'<td><div></div></td>'.repeat(6)}</tr>`).join(''); };
    // ------------------------------------------------ meses (uno o varios: certificación)
    const textoMeses = () => { const n = F.meses.length; const b = $('#vMb', el); b.textContent = (n === 0 ? 'Todos los meses' : n === 1 ? nomMes(F.meses[0], true) : `${n} meses`) + ' ▾'; b.classList.toggle('dot', n > 0); };
    const pintaMeses = () => { const ms = [...new Set(T.map(mesDe).filter(Boolean))].sort().reverse(); F.meses = F.meses.filter((m) => ms.includes(m) || !T.length);
      $('#vMM', el).innerHTML = ms.length ? `<label><input type="checkbox" id="vMt" ${F.meses.length ? '' : 'checked'}> <b>Todos los meses</b></label><hr>${ms.map((m) => `<label><input type="checkbox" class="vMc" value="${m}" ${F.meses.includes(m) ? 'checked' : ''}> ${h(nomMes(m, true))}</label>`).join('')}` : '<p class="mini" style="margin:6px">Sin meses todavía</p>';
      const mt = $('#vMt', el); if (mt) mt.onchange = () => { F.meses = []; $$('.vMc', el).forEach((x) => { x.checked = false; }); mt.checked = true; cambiaMeses(); };
      $$('.vMc', el).forEach((x) => x.onchange = () => { F.meses = $$('.vMc:checked', el).map((y) => y.value); if (mt) mt.checked = !F.meses.length; cambiaMeses(); }); textoMeses(); };
    const cambiaMeses = () => { guarda('_meses', F.meses); textoMeses(); pag = 0; pinta(); };
    const cierraMeses = () => { const p = el.isConnected && $('#vMM', el); if (p) p.classList.remove('ver'); else { document.removeEventListener('click', fuera); removeEventListener('scroll', cierraMeses, true); } };   // 1.8.1: al salir de la pantalla se suelta solo
    $('#vMb', el).onclick = (e) => { e.stopPropagation(); const p = $('#vMM', el); if (p.classList.contains('ver')) return cierraMeses(); const r = e.currentTarget.getBoundingClientRect();
      p.classList.add('ver'); p.style.top = (r.bottom + 6) + 'px'; p.style.left = Math.max(8, Math.min(r.left, innerWidth - p.offsetWidth - 8)) + 'px'; };
    const fuera = (e) => { if (!el.isConnected) { document.removeEventListener('click', fuera); removeEventListener('scroll', cierraMeses, true); return; } if (!e.target.closest('#vMM')) cierraMeses(); };
    document.addEventListener('click', fuera); addEventListener('scroll', cierraMeses, { passive: true, capture: true });
    // ------------------------------------------------ filtros
    const mesOk = (t) => !F.meses.length || F.meses.includes(mesDe(t));
    const textoDe = (t) => [t.identifier?.[0]?.value, cod(t), t.location?.display, t.focus?.display, t.description, t.code?.text, t.owner?.display, solDe(t)].filter(Boolean).join(' ');
    const filtradas = () => { const q = sinAc(F.q).split(/\s+/).filter(Boolean);
      return T.filter((t) => mesOk(t) && (!F.tipo || tipoDe(t) === F.tipo) && (!F.grupo || GRUPO[est(t)] === F.grupo) && (!q.length || (() => { const s = sinAc(textoDe(t)); return q.every((w) => s.includes(w)); })())); };
    const sinAc = (s) => String(s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    // ------------------------------------------------ celdas (como pedidos-req.js)
    const celOrden = (t) => `<span class="sbx-num">#${h(numCorto(t.identifier?.[0]?.value) || '—')}</span><span class="sbx-cod">${h(cod(t))}</span><button class="sbx-b3 sbx-imp vimp" data-id="${t.id}" type="button" title="Imprimir orden">${icono('imprimir')}</button>`;
    const celFecha = (t) => `<span class="sbx-fec">${dma(t.authoredOn) || '—'}</span><span class="sbx-hora">${hm(t.authoredOn)}</span>`;
    const solDe = (t) => sol[ref(t.basedOn?.[0])] || (t.reasonCode?.text || '').replace(/^Solicitado por:\s*/i, '');
    const celDetalle = (t) => { const s = solDe(t);
      return `<div class="sbx-card"><div class="sbx-row det" title="Detalle">${icono('ordenes')}<span>${h(t.description || t.code?.text || t.focus?.display || '—')}</span></div>
        <div class="sbx-row" title="${esEquipo(t) ? 'Equipo médico' : 'Instalación'}">${icono(esEquipo(t) ? 'inventario' : 'sistema')}<span><span class="et ${esEquipo(t) ? 'ama' : ''}">${esEquipo(t) ? 'Equipo' : 'Instalación'}</span> ${h(t.focus?.display || t.code?.text || '')} ${t.focus ? etRiesgo(rieDev[ref(t.focus)]) : ''}</span></div>
        <div class="sbx-row" title="Servicio">${icono('inicio')}<span>${h(t.location?.display || '—')}</span></div>
        <div class="sbx-row" title="Solicitante">${icono('perfil')}<span class="vsol" data-sr="${h(ref(t.basedOn?.[0]))}">${h(s || '—')}</span></div>
        ${F.empresa === '*' ? `<div class="sbx-row" title="Empresa">${icono('usuarios')}<span>${h(t.owner?.display || 'Sin empresa')}</span></div>` : ''}
        ${opera && t.owner ? `<div class="sbx-row" title="Operarios">${icono('usuarios')}<span><span class="vo" data-id="${t.id}"></span> <button class="b sec vob" data-id="${t.id}" type="button" style="padding:2px 8px;font-size:12px">Operarios</button></span></div>` : ''}
        ${verPanol ? `<div class="sbx-row" title="Entregado por el pañol" hidden>${icono('stock')}<span class="vp" data-id="${t.id}"></span></div>` : ''}</div>`; };
    const puedeT = (t) => opera && !!SIG[est(t)] && !enviadas.has(t.id);
    const celTipo = (t) => { const p = P[t.id] || {}; const dis = puedeT(t) ? '' : 'disabled'; const tv = p.tipo ?? tipoDe(t); const fv = p.falla ?? fallaDe(t);
      return `<div class="sbx-cmp"><select class="vt ${p.tipo !== undefined ? 'sbx-camb' : ''}" data-id="${t.id}" ${dis} title="Tipo de mantenimiento"><option value="">— Tipo —</option>${tipos.map((v) => `<option value="${h(v.codigo)}" ${tv === v.codigo ? 'selected' : ''}>${h(v.texto)}</option>`).join('')}</select>
        <select class="vf sbx-falla ${p.falla !== undefined ? 'sbx-camb' : ''}" data-id="${t.id}" ${dis} title="Modo de falla (ISO 14224) · obligatorio para finalizar un correctivo">${fv ? `<option value="${h(fv)}" selected>★ ${h(fv)}${fallas.find((x) => x.codigo === fv) ? ' · ' + h(fallas.find((x) => x.codigo === fv).texto) : ''}</option>` : '<option value="" selected>— Sin falla —</option>'}<option disabled>────────────</option>${fallas.filter((v) => v.codigo !== fv).map((v) => `<option value="${h(v.codigo)}">${h(v.codigo)} · ${h(v.texto)}</option>`).join('') || '<option disabled>(sin códigos)</option>'}</select></div>`; };
    const celEstado = (t) => { const p = P[t.id] || {}; const e = est(t); const g = GRUPO[p.estado || e]; const dis = puedeT(t) ? '' : 'disabled';
      return `<div class="sbx-cmp"><input class="vn ${p.nota ? 'sbx-camb' : ''}" data-id="${t.id}" placeholder="Anotar…" maxlength="255" ${dis} value="${h(p.nota ?? '')}" title="${h(t.statusReason?.text || '')}">
        <select class="ve sbx-est ${GCLS[g] || ''} ${p.estado ? 'sbx-camb' : ''}" data-id="${t.id}" ${dis}><option value="">${h(TXT[e] || e)}</option>${(SIG[e] || []).map((x) => `<option value="${x}" ${p.estado === x ? 'selected' : ''}>→ ${h(TXT[x])}</option>`).join('')}</select>
        ${t.statusReason?.text ? `<span class="mini" title="Último motivo">${h(t.statusReason.text.slice(0, 60))}</span>` : ''}</div>`; };
    const celEnvio = (t) => { const p = P[t.id] || {}; const ok = enviadas.has(t.id); const fin = p.fin ?? (t.executionPeriod?.end || '').slice(0, 10); const hay = Object.keys(p).length > 0;
      return `<div class="sbx-cmp"><input type="date" class="vd ${p.fin !== undefined ? 'sbx-camb' : ''}" data-id="${t.id}" value="${h(fin)}" max="${new Date().toISOString().slice(0, 10)}" ${puedeT(t) ? '' : 'disabled'} title="Fecha en que la empresa terminó el trabajo">
        <button class="sbx-b3 sbx-env vsend ${ok ? 'ok' : hay ? 'pend' : ''}" data-id="${t.id}" type="button" ${ok || !hay || !opera ? 'disabled' : ''} title="${ok ? 'Fila enviada' : hay ? 'Enviar los cambios de la fila' : 'Sin cambios para enviar'}">${ok ? icono('ok') : AVION}</button></div>`; };
    const COLS = [['c-ord', 'Orden', celOrden], ['c-fec', 'Fecha ingreso', celFecha], ['c-det', 'Detalle del pedido', celDetalle], ['c-tip', 'Tipo / falla', celTipo], ['c-est', 'Estado / obs.', celEstado], ['c-env', 'Fecha fin / envío', celEnvio]];
    const fila = (t) => `<tr data-id="${t.id}" class="${enviadas.has(t.id) ? 'sbx-fila-ok' : ''} ${['urgent', 'asap', 'stat'].includes(t.priority) ? 'sbx-urg' : ''}">${COLS.map(([c, l, f]) => `<td class="${c}" data-l="${l}">${f(t)}</td>`).join('')}</tr>`;
    const verPanol = puede('reportes.empresa');
    const dur = (m) => m == null ? '' : m < 60 ? `${m} min` : `${Math.floor(m / 60)} h ${String(m % 60).padStart(2, '0')} min`;
    async function operariosDe(t) { const org = codOrg[ref(t.owner)]; const num = t.identifier?.[0]?.value; if (!org) return aviso($('#vMsg', el), 'mal', 'La empresa de esta orden no tiene código.');
      const p = panel('Operarios · orden ' + numCorto(num), '<div id="opC"><p class="mini">Cargando…</p></div>'); const c = p.querySelector('#opC');
      const pintaO = async (msg) => { let ops, tr; try { [ops, tr] = await Promise.all([api('GET', 'm/requerimientos/operarios?org=' + encodeURIComponent(org)).then((r) => r.operarios), api('GET', 'm/requerimientos/trabajos?ordenes=' + t.id).then((r) => r.trabajos)]); } catch (x) { c.innerHTML = `<div class="aviso mal">${h(x.message)}</div>`; return; }
        const libres = ops.filter((o) => !tr.some((w) => w.operario_id === o.id));
        c.innerHTML = `<p class="mini">${h(t.owner?.display || '')} · ${h(cod(t))}</p>${tabla([{ t: 'Operario', v: (w) => w.operario }, { t: 'Inicio', v: (w) => w.inicio ? fecha(w.inicio) : '—' }, { t: 'Fin', v: (w) => w.fin ? fecha(w.fin) : '—' }, { t: 'Duración', v: (w) => dur(w.minutos) },
            { t: '', html: true, v: (w) => `${!w.inicio ? `<button class="b sec opI" data-id="${w.id}">Iniciar</button> ` : ''}${w.inicio && !w.fin ? `<button class="b opF" data-id="${w.id}">Terminar</button> ` : ''}<button class="b sec opQ" data-id="${w.id}" title="Quitar de la orden">✕</button>` }], tr)}
          <h3>Sumar un operario</h3><div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"><select id="opS" style="flex:1 1 200px;width:auto"><option value="">— Elegí —</option>${libres.map((o) => `<option value="${o.id}">${h(o.nombre)}</option>`).join('')}</select>
            <label class="fchk" style="margin:0"><input type="checkbox" id="opAh" checked> empieza ahora</label><button class="b" id="opA">Sumar</button></div>
          <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px"><input id="opN" maxlength="80" placeholder="Operario nuevo de ${h(t.owner?.display || 'la empresa')}" style="flex:1 1 200px;width:auto"><button class="b sec" id="opNG">Agregar a la lista</button></div><div id="opM"></div>`;
        const m = c.querySelector('#opM'); if (msg) aviso(m, msg[0], msg[1]);
        const hacer = async (f, ok) => { try { await f(); await pintaO(['ok', ok]); pinta(); } catch (x) { aviso(m, 'mal', x.message); } };
        c.querySelector('#opA').onclick = () => { const id = +c.querySelector('#opS').value; if (!id) return aviso(m, 'mal', 'Elegí un operario de la lista.'); hacer(() => api('POST', 'm/requerimientos/trabajos', { orden: t.id, numero: num, operario_id: id, ...(c.querySelector('#opAh').checked ? { inicio: 'ahora' } : {}) }), 'Operario sumado a la orden.'); };
        c.querySelector('#opNG').onclick = () => { const n = c.querySelector('#opN').value.trim(); if (!n) return aviso(m, 'mal', 'Escribí el nombre.'); hacer(() => api('POST', 'm/requerimientos/operarios', { org, nombre: n }), 'Operario agregado a la lista de la empresa.'); };
        c.querySelectorAll('.opI').forEach((b) => b.onclick = () => hacer(() => api('PUT', 'm/requerimientos/trabajos/' + b.dataset.id, { inicio: 'ahora' }), 'Inicio registrado.'));
        c.querySelectorAll('.opF').forEach((b) => b.onclick = () => hacer(() => api('PUT', 'm/requerimientos/trabajos/' + b.dataset.id, { fin: 'ahora' }), 'Fin registrado.'));
        c.querySelectorAll('.opQ').forEach((b) => b.onclick = () => hacer(() => api('POST', `m/requerimientos/trabajos/${b.dataset.id}/borrar`, {}), 'Operario quitado de la orden.')); };
      await pintaO(); }
    async function reporteOperarios() { const org = F.empresa && F.empresa !== '*' && F.empresa !== '-' ? codOrg[F.empresa] : ''; let r; try { r = await api('GET', 'm/requerimientos/operarios/reporte' + (org ? '?org=' + encodeURIComponent(org) : '')); } catch (x) { return aviso($('#vMsg', el), 'mal', x.message); }
      const p = panel('Operarios · últimos 30 días', `<p class="mini">${org ? h(empresas.find((e) => e.id === F.empresa)?.nombre || org) : 'Todas las empresas'} · del ${h(r.desde)} al ${h(r.hasta)}</p><h3>Por operario</h3>
        ${tabla([{ t: 'Operario', v: (o) => o.operario }, { t: 'Empresa', v: (o) => o.org }, { t: 'Órdenes', v: (o) => o.ordenes }, { t: 'Tiempo total', v: (o) => dur(o.minutos) }, { t: 'Promedio por orden', v: (o) => dur(o.promedio) }], r.por_operario)}
        <h3>Registro de trabajos (${r.registro.length})</h3>${tabla([{ t: 'Orden', v: (w) => numCorto(w.numero) }, { t: 'Operario', v: (w) => w.operario }, { t: 'Inicio', v: (w) => w.inicio ? fecha(w.inicio) : '—' }, { t: 'Fin', v: (w) => w.fin ? fecha(w.fin) : '—' }, { t: 'Duración', v: (w) => dur(w.minutos) }], r.registro.slice(0, 200))}
        <div class="acciones"><button class="b sec" id="roX">${icono('bajar')} Excel</button></div>`);
      p.querySelector('#roX').onclick = () => csv('operarios', [{ t: 'Orden', v: (w) => numCorto(w.numero) }, { t: 'Número PIM', v: (w) => w.numero }, { t: 'Empresa', v: (w) => w.org }, { t: 'Operario', v: (w) => w.operario }, { t: 'Inicio', v: (w) => w.inicio || '' }, { t: 'Fin', v: (w) => w.fin || '' }, { t: 'Minutos', v: (w) => w.minutos ?? '' }], r.registro); }
    // ------------------------------------------------ pintar
    const pinta = () => {
      const sinG = T.filter((t) => mesOk(t) && (!F.tipo || tipoDe(t) === F.tipo)); const cta = {}; sinG.forEach((t) => { const g = GRUPO[est(t)]; cta[g] = (cta[g] || 0) + 1; });
      $('#vK', el).innerHTML = T.length ? kpis([...GRUPOS.map(([g, color, ic]) => ({ t: g, n: cta[g] || 0, k: g, color, icono: ic, activo: F.grupo === g })), { t: 'Total', n: sinG.length, k: '__t', color: '#37474f', icono: 'ordenes', activo: !F.grupo }]) : '';
      alClicKpi($('#vK', el), (k) => { F.grupo = k === '__t' ? '' : k; pag = 0; pinta(); });
      const l = filtradas(); const pags = Math.max(1, Math.ceil(l.length / POR)); pag = Math.min(pag, pags - 1); const ver = l.slice(pag * POR, pag * POR + POR);
      $('#vN', el).textContent = `${l.length} orden${l.length === 1 ? '' : 'es'}`; $('#vSub', el).textContent = `${T.length} registros${total > T.length ? ` de ${total}` : ''}`;
      $('#vQ', el).parentElement.querySelector('#vT').classList.toggle('sbx-camb', !!F.tipo);
      if (!F.empresa) { $('#vB', el).innerHTML = vacio('usuarios', 'Seleccioná una empresa', 'Elegí una empresa del selector de arriba para ver sus órdenes. Se cargan solas y la próxima vez se recuerda.'); $('#vPg', el).innerHTML = ''; return; }
      if (!T.length) { if (!cargando) $('#vB', el).innerHTML = vacio('ordenes', 'Sin órdenes', 'No hay órdenes registradas para esta empresa.'); $('#vPg', el).innerHTML = ''; return; }
      $('#vMsg', el).dataset.det = ''; if (l.length && !l.some((t) => t.description) && !$('#vMsg', el).innerHTML) $('#vMsg', el).innerHTML = '<p class="mini">El detalle escrito de los pedidos está guardado pero no se muestra: se activa en Configuración › Migración › Ajustes («exponer detalle»).</p>';
      $('#vB', el).innerHTML = ver.length ? ver.map(fila).join('') : vacio('filtro', 'No hay órdenes en este filtro', 'Probá cambiar los meses, el tipo de tarea o la búsqueda.');
      $('#vPg', el).innerHTML = pags > 1 ? `<div class="sbx-pag"><button class="ib" id="vA" title="Página anterior" ${pag ? '' : 'disabled'}>${icono('izq')}</button> ${pag * POR + 1}–${pag * POR + ver.length} de ${l.length} · pág. ${pag + 1}/${pags} <button class="ib" id="vS" title="Página siguiente" ${pag < pags - 1 ? '' : 'disabled'}>${icono('der')}</button></div>` : '';
      const a = $('#vA', el); if (a) a.onclick = () => { pag--; pinta(); el.scrollIntoView({ block: 'start' }); }; const s = $('#vS', el); if (s) s.onclick = () => { pag++; pinta(); el.scrollIntoView({ block: 'start' }); };
      // solicitante: está en la solicitud (ServiceRequest.reasonCode «Solicitado por: …»); se pide solo para la página visible
      const faltan = [...new Set(ver.map((t) => ref(t.basedOn?.[0])).filter((x) => x && !(x in sol)))];
      if (faltan.length) pim('GET', `ServiceRequest?_id=${faltan.join(',')}&_count=${faltan.length}`).then((r) => { faltan.forEach((x) => { sol[x] = ''; });
        for (const e of r.cuerpo.entry || []) { const sr = e.resource; const t = (sr.reasonCode || []).map((c) => c.text || '').find((x) => /^Solicitado por:/i.test(x)); sol[sr.id] = t ? t.replace(/^Solicitado por:\s*/i, '') : (sr.requester?.display || ''); }
        $$('.vsol', el).forEach((c) => { if (sol[c.dataset.sr]) c.textContent = sol[c.dataset.sr]; }); }).catch(() => null);
      if (opera && ver.some((t) => t.owner)) api('GET', 'm/requerimientos/trabajos?ordenes=' + ver.filter((t) => t.owner).map((t) => t.id).join(',')).then((r) => { const por = {}; for (const w of r.trabajos) (por[w.orden] = por[w.orden] || []).push(w);
        $$('.vo', el).forEach((c) => { const l = por[c.dataset.id] || []; c.innerHTML = l.map((w) => `<span class="et ${w.fin ? 'verde' : w.inicio ? 'ama' : ''}" title="${w.fin ? 'Terminó' : w.inicio ? 'Trabajando' : 'Asignado'}">${h(w.operario)}</span>`).join(' '); }); }).catch(() => null);
      if (verPanol && ver.length) api('GET', 'm/reportes/insumos?ordenes=' + ver.map((t) => t.id).join(',')).then((r) => {
        $$('.vp', el).forEach((c) => { const l = r.insumos[c.dataset.id] || []; c.innerHTML = l.length ? l.map((x) => `<span class="et gris" title="${h([x.descripcion, x.observacion].filter(Boolean).join(' · '))}">${h(String(x.cantidad).replace('.', ','))} ${h(x.unidad || '')} ${h(x.codigo)}</span>`).join(' ') : ''; c.parentElement.hidden = !l.length; }); }).catch(() => null);
      $$('.vimp', el).forEach((b) => b.onclick = () => imprimir(T.find((x) => x.id === b.dataset.id)));
      $$('.vob', el).forEach((b) => b.onclick = () => operariosDe(T.find((x) => x.id === b.dataset.id)));
      // cambios de la fila: se juntan y se envían con el avión de papel (como «Enviar fila» del sistema anterior)
      const marca = (id, k, v, base) => { const p = P[id] = P[id] || {}; if (v === base || v === '') delete p[k]; else p[k] = v; if (!Object.keys(p).length) delete P[id];
        pinta(); };
      $$('.vt', el).forEach((x) => x.onchange = () => { const t = T.find((y) => y.id === x.dataset.id); marca(t.id, 'tipo', x.value, tipoDe(t)); });
      $$('.vf', el).forEach((x) => x.onchange = () => { const t = T.find((y) => y.id === x.dataset.id); marca(t.id, 'falla', x.value, fallaDe(t)); });
      $$('.ve', el).forEach((x) => x.onchange = () => marca(x.dataset.id, 'estado', x.value, ''));
      $$('.vn', el).forEach((x) => x.onchange = () => marca(x.dataset.id, 'nota', x.value.trim(), ''));
      $$('.vd', el).forEach((x) => x.onchange = () => { const t = T.find((y) => y.id === x.dataset.id); marca(t.id, 'fin', x.value, (t.executionPeriod?.end || '').slice(0, 10)); });
      $$('.vsend', el).forEach((b) => b.onclick = () => enviar(b.dataset.id, b));
    };
    async function enviar(id, btn) {
      const t = T.find((x) => x.id === id); const p = P[id] || {}; const msg = $('#vMsg', el); const n = numCorto(t.identifier?.[0]?.value);
      if (p.estado && CON_MOTIVO.includes(p.estado) && !p.nota) return aviso(msg, 'mal', `Orden ${n}: para pasar a «${TXT[p.estado]}» escribí el motivo en «Anotar…».`);
      const tipoF = p.tipo ?? tipoDe(t); if (p.estado === 'finalizada' && tipoF.startsWith('correctivo') && !(p.falla ?? fallaDe(t))) return aviso(msg, 'mal', `Orden ${n}: un correctivo se finaliza con el modo de falla (segunda lista de «Tipo / falla»).`);
      const par = []; if (p.estado) par.push({ name: 'estado', valueCode: p.estado }); if (p.estado && p.nota) par.push({ name: 'motivo', valueString: p.nota });
      if (p.tipo) par.push({ name: 'tipoMantenimiento', valueCode: p.tipo }); if (p.falla) par.push({ name: 'modoFalla', valueCode: p.falla });
      if (p.nota && !p.estado) par.push({ name: 'nota', valueString: p.nota });
      if (p.fin) par.push({ name: 'nota', valueString: `Fecha de fin informada: ${dma(p.fin + 'T12:00:00')}` });
      btn.disabled = true; btn.innerHTML = '<span class="sbx-spin" style="border-color:#fff6;border-top-color:#fff"></span>';
      try { const r = await pim('POST', `Task/${id}/$transicion`, { resourceType: 'Parameters', parameter: par }, { 'If-Match': `W/"${t.meta.versionId}"` });
        Object.assign(t, r.cuerpo?.resourceType === 'Task' ? r.cuerpo : (await pim('GET', 'Task/' + id)).cuerpo); delete P[id]; enviadas.add(id);
        aviso(msg, 'ok', `Orden ${n} enviada${p.estado ? `: pasó a «${TXT[p.estado]}»` : ''}.`); }
      catch (x) { btn.classList.add('err'); btn.innerHTML = icono('alarmas'); aviso(msg, 'mal', `Orden ${n}: ${x.message}`); setTimeout(pinta, 3500); return; }
      pinta(); }
    function imprimir(t) { const e = est(t); document.querySelectorAll('.soloimp').forEach((x) => x.remove()); const f = (a, v) => `<tr><th>${a}</th><td>${v || '&nbsp;'}</td></tr>`;
      const d = document.createElement('div'); d.className = 'imprimible soloimp'; const ops = $(`.vo[data-id="${t.id}"]`, el)?.innerText.trim() || '';
      d.innerHTML = `<h1>Orden de trabajo ${h(numCorto(t.identifier?.[0]?.value))}</h1><div>${h(Nucleo.sesion?.nodo?.nombre || '')} · ${h(cod(t))} · impresa el ${fecha(new Date().toISOString())}</div>
        <table>${f('Estado', h(GRUPO[e] || '') + ' · ' + h(TXT[e] || e) + (t.statusReason?.text ? ' · ' + h(t.statusReason.text) : ''))}${f('Servicio', h(t.location?.display || ''))}${f('Solicitante', h(solDe(t)))}${f(esEquipo(t) ? 'Equipo médico' : 'Instalación', h(t.focus?.display || t.code?.text || '') + (t.focus && codDev[ref(t.focus)] ? ' · ' + h(codDev[ref(t.focus)]) : ''))}
        ${t.focus && rieDev[ref(t.focus)] ? f('Categoría de riesgo NFPA 99', String(rieDev[ref(t.focus)])) : ''}${f('Detalle', h(t.description || '').replace(/\n/g, '<br>'))}${f('Empresa o área', h(t.owner?.display || ''))}${f('Operarios', h(ops))}${f('Pañol', h($(`.vp[data-id="${t.id}"]`, el)?.innerText.trim() || ''))}
        ${f('Tipo', h(Nucleo.textoLista('tipo_mantenimiento', tipoDe(t)) || ''))}${fallaDe(t) ? f('Modo de falla', h(fallaDe(t))) : ''}${f('Creada', fecha(t.authoredOn))}${f('Inicio', t.executionPeriod?.start ? fecha(t.executionPeriod.start) : '')}${f('Finalizada', t.executionPeriod?.end ? fecha(t.executionPeriod.end) : '')}</table>
        <table>${f('Trabajo realizado', '<br><br><br>')}${f('Materiales', '<br><br>')}${f('Observaciones', '<br><br>')}</table><div class="firmas"><div>Realizó</div><div>Conformidad del sector</div><div>Supervisó</div></div>`;
      document.body.appendChild(d); window.print(); }
    // ------------------------------------------------ carga: un lote de LOTE órdenes, el resto con «Cargar más»
    const consulta = () => 'Task?_sort=-authored-on' + (F.empresa !== '*' && F.empresa !== '-' ? '&owner=Organization/' + encodeURIComponent(F.empresa) : '');
    const botonMas = () => { const r = Math.max(0, total - offset); $('#vMas', el).innerHTML = F.empresa && r > 0 ? `<button class="b" id="vMs" type="button" ${cargando ? 'disabled' : ''}>${icono('abajo')} Cargar más (${r} órdenes restantes)</button>` : '';
      $('#vFin', el).textContent = F.empresa && T.length && r === 0 && !cargando ? '✓ Todos los registros cargados' : ''; const b = $('#vMs', el); if (b) b.onclick = () => lote(); };
    async function lote() { if (cargando) return; cargando = true; botonMas(); const hasta = offset + LOTE; const ref0 = F.empresa;
      try { while (offset < hasta) { const b = (await pim('GET', `${consulta()}&_count=${Math.min(200, hasta - offset)}&_offset=${offset}`)).cuerpo; if (ref0 !== F.empresa) return;
          const e = (b.entry || []).map((x) => x.resource); total = b.total ?? total; offset += e.length;
          T.push(...(F.empresa === '-' ? e.filter((t) => !t.owner) : e).filter((t) => !SB.bio || esEquipo(t)));
          if (!e.length || offset >= total) break; banner(`Cargando en segundo plano… ${offset}/${total}`); pintaMeses(); pinta(); } }
      catch (x) { aviso($('#vMsg', el), 'mal', 'No se pudieron cargar las órdenes: ' + x.message); }
      finally { if (ref0 === F.empresa) { cargando = false; banner(''); pintaMeses(); pinta(); botonMas(); $('#vRf', el).classList.remove('gira'); } } }
    const leer = () => { T = []; offset = 0; total = 0; pag = 0; cargando = false; Object.keys(P).forEach((k) => delete P[k]); enviadas.clear();
      $('#vEb', el).textContent = F.empresa ? nomEmp() : 'Sin empresa seleccionada'; $('#vTit', el).textContent = F.empresa ? `${SB.titulo} · ${nomEmp()}` : SB.titulo;
      if (!F.empresa) { $('#vK', el).innerHTML = ''; pintaMeses(); pinta(); botonMas(); return; } esqueleto(); banner('Cargando órdenes…'); lote(); };
    // ------------------------------------------------ eventos de la barra
    $('#vE', el).value = F.empresa; $('#vE', el).onchange = (e) => { F.empresa = e.target.value; F.grupo = ''; guarda('_emp', F.empresa); leer(); };
    $('#vT', el).onchange = (e) => { F.tipo = e.target.value; pag = 0; pinta(); };
    let tm; $('#vQ', el).oninput = (e) => { clearTimeout(tm); tm = setTimeout(() => { F.q = e.target.value.trim(); pag = 0; pinta(); }, 200); };
    $('#vL', el).onclick = () => { Object.assign(F, { meses: [], tipo: '', q: '', grupo: '' }); guarda('_meses', []); $('#vT', el).value = ''; $('#vQ', el).value = ''; pintaMeses(); pag = 0; pinta(); };
    $('#vRf', el).onclick = () => { if (cargando || !F.empresa) return; $('#vRf', el).classList.add('gira'); leer(); };
    if ($('#vR', el)) $('#vR', el).onclick = reporteOperarios;
    $('#vX', el).onclick = () => csv(SB.archivo + (F.empresa && F.empresa !== '*' ? '-' + (codOrg[F.empresa] || nomEmp()) : ''), [{ t: 'N°', v: (t) => filtradas().indexOf(t) + 1 }, { t: 'Fecha', v: (t) => dma(t.authoredOn) }, { t: 'Orden', v: (t) => numCorto(t.identifier?.[0]?.value) }, { t: 'Código', v: cod },
      { t: 'Servicio', v: (t) => t.location?.display || '' }, { t: 'Detalle', v: (t) => t.description || t.code?.text || '' }, { t: 'Solicitante', v: solDe }, { t: 'Clase', v: (t) => esEquipo(t) ? 'Equipo médico' : 'Instalación' },
      { t: 'Sobre', v: (t) => t.focus?.display || '' }, { t: 'Riesgo NFPA 99', v: (t) => (t.focus && rieDev[ref(t.focus)]) || '' }, { t: 'Estado', v: (t) => TXT[est(t)] || est(t) }, { t: 'Grupo', v: (t) => GRUPO[est(t)] },
      { t: 'Tipo-Man', v: (t) => Nucleo.textoLista('tipo_mantenimiento', tipoDe(t)) || '' }, { t: 'Modo de falla', v: fallaDe }, { t: 'Obs.', v: (t) => t.statusReason?.text || '' }, { t: 'Fecha-Fin', v: (t) => dma(t.executionPeriod?.end) }, { t: 'Empresa', v: (t) => t.owner?.display || '' }], filtradas());
    if (!F.empresa && !opera && empresas.length === 0) F.empresa = '*';
    leer();
  } });

  // ---------------------------------------------------------------- Configuración › Requerimientos: el servicio de cada usuario
  Nucleo.configuracion({ id: 'requerimientos', titulo: 'Requerimientos', render: async (c) => {
    const [B, j] = await Promise.all([base(), api('GET', 'm/requerimientos/usuarios')]);
    c.innerHTML = `<div class="tarjeta"><h2>Servicio de cada usuario</h2><p class="mini">Con un servicio asignado, los pedidos de esa persona salen siempre a nombre de ese servicio. Sin servicio, o con la función «transversal», lo elige en cada pedido y el sistema recuerda el último.</p>
      ${tabla([{ t: 'Usuario', v: (u) => u.usuario }, { t: 'Nombre', v: (u) => u.nombre }, { t: 'Rol', v: (u) => u.rol }, { t: 'Servicio', html: true, v: (u) => `<select class="rU" data-u="${h(u.usuario)}"><option value="">— Lo elige al pedir —</option>${B.servicios.map((s) => `<option value="${h(s.id)}" ${u.local_id === s.id ? 'selected' : ''}>${h(s.nombre)}</option>`).join('')}</select>` }], j.usuarios.filter((u) => u.activo))}<div id="rUm"></div></div>
      <div class="tarjeta"><h2>Código de la orden</h2><p class="mini">Se arma solo: <b>número – código del servicio – tercer tramo</b>. En una instalación el tercer tramo es la clase de sistema PIM (por ejemplo GAS-O2, ELE-EMER); en un equipo médico es el código del equipo en el inventario. Así el código dice a simple vista si la orden es de instalaciones o de equipamiento. El número oficial de la orden sigue siendo el de PIM.</p></div>`;
    $$('.rU', c).forEach((s) => s.onchange = async () => { const sv = B.servicios.find((x) => x.id === s.value);
      try { await api('PUT', `m/requerimientos/usuarios/${encodeURIComponent(s.dataset.u)}/servicio`, { local_id: s.value, local_nombre: sv?.nombre || '' }); aviso($('#rUm', c), 'ok', `Servicio de ${s.dataset.u} guardado.`); cache = null; } catch (x) { aviso($('#rUm', c), 'mal', x.message); } });
  } });
  // ---------------------------------------------------------------- Configuración › Correos de servicios (1.5.0)
  // El aviso de un pedido va al correo del servicio que lo hizo: acá se ve qué correo usa cada servicio y de dónde sale, y se carga o cambia.
  const SC = { q: '', solo: '' };
  const ORI = { configurado: ['Cargado acá', 'et'], usuarios: ['Deducido de sus usuarios', 'et verde'], defecto: ['Sin correo propio', 'et ama'], ninguno: ['Sin correo', 'et rojo'] };
  Nucleo.configuracion({ id: 'req_correos', titulo: 'Correos de servicios', render: async (c) => {
    let J; try { J = await api('GET', 'm/requerimientos/correos'); } catch (x) { c.innerHTML = `<div class="tarjeta"><h2>Correos de servicios</h2><div class="aviso mal">${h(x.message)}</div></div>`; return; }
    const norm = (t) => String(t ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    const okMail = (e) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(e);
    const pintar = () => {
      const q = norm(SC.q); let n = 0;
      const filas = J.filas.map((f, i) => { if (SC.solo && (SC.solo === 'sin' ? !['defecto', 'ninguno'].includes(f.origen) : f.origen !== SC.solo)) return ''; if (q && !norm(f.servicio + ' ' + f.email + ' ' + f.codigo).includes(q)) return ''; n++;
        const o = ORI[f.origen] || ORI.ninguno, conf = f.origen === 'configurado';
        return `<div class="scF cfil" data-i="${i}" style="--cols:minmax(150px,1.1fr) minmax(210px,1.6fr) auto">
          <div><b>${h(f.servicio)}</b>${f.baja ? ' <span class="et gris">ya no está en el directorio</span>' : ''}<br><span class="mini">${f.codigo ? 'Código ' + h(f.codigo) + ' · ' : ''}${f.usuarios} usuario${f.usuarios === 1 ? '' : 's'}</span></div>
          <div><input type="email" maxlength="160" value="${h(conf ? f.email : '')}" placeholder="${h(f.email || 'correo@…')}" aria-label="Correo de ${h(f.servicio)}">
            <span class="${o[1]}" style="margin-top:4px">${o[0]}${conf || !f.email ? '' : ': ' + h(f.email)}</span></div>
          <div class="acciones" style="margin:0"><button class="b" data-a="g">Guardar</button>${conf ? '<button class="b sec" data-a="q" title="Volver al correo automático">Quitar</button>' : ''}</div></div>`; }).join('');
      const sin = J.filas.filter((f) => ['defecto', 'ninguno'].includes(f.origen)).length;
      c.innerHTML = `<div class="tarjeta"><h2>Correos de servicios</h2>
        <p class="mini">Cuando un servicio hace un pedido, el aviso puede ir al correo de ese servicio. Si cargás un correo acá, se usa siempre ese. Si lo dejás vacío, se usa el de un usuario activo de ese servicio y, si no hay, el correo por defecto.</p>
        ${J.avisa === false ? `<div class="aviso info">Todavía no hay ninguna regla que mande el aviso al servicio. Creala en <b>Avisos › Reglas</b>: fuente «Solicitud nueva», canal Correo y, en «A quién», escribí <code>{servicio}</code>.</div>` : J.avisa === null ? '<div class="aviso info">Para que estos correos se usen hace falta el módulo «Notificaciones».</div>' : ''}
        <div class="acciones" style="margin:0 0 10px;align-items:end"><div class="fcampo" style="flex:1;min-width:220px;margin:0"><label>Correo por defecto</label><input type="email" id="scDef" maxlength="160" value="${h(J.defecto)}" placeholder="Para los servicios sin correo propio"></div><button class="b sec" id="scDefG">Guardar</button></div>
        <div class="acciones" style="margin:0 0 6px"><input type="search" id="scQ" placeholder="Buscar servicio o correo…" value="${h(SC.q)}" style="flex:1;min-width:180px">
          <select id="scSolo" style="width:auto"><option value="">Todos</option><option value="sin" ${SC.solo === 'sin' ? 'selected' : ''}>Sin correo propio</option><option value="configurado" ${SC.solo === 'configurado' ? 'selected' : ''}>Cargados acá</option><option value="usuarios" ${SC.solo === 'usuarios' ? 'selected' : ''}>Deducidos</option></select>
          <span class="mini" id="scCnt">${n} de ${J.filas.length} servicios · ${sin} sin correo propio</span></div>
        <div id="scM"></div><div id="scL">${filas || '<p class="mini">Sin resultados.</p>'}</div></div>`;
      const m = $('#scM', c);
      const iq = $('#scQ', c); iq.oninput = () => { SC.q = iq.value; const p = iq.selectionStart; pintar(); const x = $('#scQ', c); x.focus(); try { x.setSelectionRange(p, p); } catch { /* */ } };
      $('#scSolo', c).onchange = (e) => { SC.solo = e.target.value; pintar(); };
      $('#scDefG', c).onclick = async () => { const e = $('#scDef', c).value.trim(); if (e && !okMail(e)) return aviso(m, 'mal', 'El correo no es válido.');
        try { await api('PUT', 'm/requerimientos/correos/' + encodeURIComponent('*'), { email: e }); J = await api('GET', 'm/requerimientos/correos'); pintar(); aviso($('#scM', c), 'ok', e ? 'Correo por defecto guardado.' : 'Ya no hay correo por defecto.'); } catch (x) { aviso(m, 'mal', x.message); } };
      $$('#scL button[data-a]', c).forEach((b) => b.onclick = async () => { const fl = b.closest('.scF'), f = J.filas[+fl.dataset.i], e = b.dataset.a === 'q' ? '' : fl.querySelector('input').value.trim();
        if (e && !okMail(e)) return aviso(m, 'mal', 'El correo no es válido.'); if (!e && b.dataset.a === 'g' && f.origen !== 'configurado') return aviso(m, 'mal', 'Escribí el correo de ' + f.servicio + '.');
        b.disabled = true;
        try { await api('PUT', 'm/requerimientos/correos/' + encodeURIComponent(f.local_id), { email: e, servicio: f.servicio }); J = await api('GET', 'm/requerimientos/correos'); pintar(); aviso($('#scM', c), 'ok', e ? `${f.servicio}: correo guardado.` : `${f.servicio}: vuelve al correo automático.`); }
        catch (x) { b.disabled = false; aviso(m, 'mal', 'No se guardó: ' + x.message); } });
    };
    pintar();
  } });
})();
