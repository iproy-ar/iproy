// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Módulo stock · pestaña «Stock» con subpestañas Insumos / Ingreso / Egreso / Movimientos / Proveedores y widget del inicio.
// Casi todo se elige de listas: categoría y subcategoría (dan el código {n}-CAT-SUB), marca, unidad, depósito, origen, motivo,
// proveedor, orden de trabajo y servicio de destino. Lo único que se escribe es la descripción del insumo y los números de comprobante.
(() => {
  const { h, aviso, tabla, panel, form, api, pim, puede, seccion, kpis, listas, textoLista, numero } = Nucleo;
  const LISTAS_STOCK = ['stock_categoria', 'stock_subcategoria', 'unidad', 'fabricante', 'stock_deposito', 'stock_origen', 'stock_motivo_egreso', 'especialidad'];
  const fmt = (n) => (n == null || n === '' ? '—' : Number(n).toLocaleString('es-AR', { maximumFractionDigits: 3 }));
  const plata = (n) => (n == null || n === '' ? '—' : '$ ' + Number(n).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
  const enCampo = (n) => (n == null || n === '' ? '' : String(+n).replace('.', ','));
  const hoy = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  /** 1.8.1: quien no tiene «datos.costos» no ve precios, importes ni valores (el servidor tampoco se los manda). */
  const SC = () => !!(Nucleo.oculto && Nucleo.oculto('datos.costos'));
  const existencia = (i) => `<span class="et ${+i.existencia <= 0 ? 'rojo' : +i.minimo > 0 && +i.existencia < +i.minimo ? 'nar' : 'verde'}">${fmt(i.existencia)} ${h(i.unidad)}</span>`;
  let sub = 'insumos'; let filtro = { cat: '', q: '', bajo: false, todos: false };

  // ---------------------------------------------------------------- opciones que vienen de otros lados
  const proveedores = async () => (await api('GET', 'm/stock/proveedores')).proveedores.map((p) => [p.id, p.nombre + (p.especialidad ? ' · ' + textoLista('especialidad', p.especialidad) : '')]);
  const ordenesAbiertas = async () => ((await pim('GET', 'Task?status=requested,received,accepted,ready,in-progress,on-hold&_count=200&_sort=-authored-on')).cuerpo.entry || [])
    .map((x) => x.resource).map((t) => [t.id, `${t.identifier?.[0]?.value || t.id} · ${t.focus?.display || t.description || ''}`.slice(0, 120)]);
  const todoPim = async (ruta, tope = 20000) => { const o = []; for (let off = 0; ;) { const b = (await pim('GET', `${ruta}${ruta.includes('?') ? '&' : '?'}_count=200&_offset=${off}`)).cuerpo; const e = (b.entry || []).map((x) => x.resource); o.push(...e); off += e.length; if (!e.length || o.length >= (b.total ?? 0) || o.length >= tope) return o; } };   // 1.8.1: el servidor entrega 200 por página
  const servicios = async () => (await todoPim('Location')).filter((l) => l.status !== 'inactive')
    .map((l) => [l.id, l.name || l.id]).sort((a, b) => a[1].localeCompare(b[1]));

  Nucleo.tablero(async (el) => {
    if (!Nucleo.puede('stock.ver')) { el.remove(); return; }   // 1.8.1: quien no ve el pañol no recibe el aviso «no tiene la capacidad» en su inicio
    const r = (await api('GET', 'm/stock/resumen')).resumen;
    el.innerHTML = kpis([{ t: 'Insumos', n: r.insumos, sub: 'activos en el pañol', icono: 'stock', color: '#1e88e5' },
      { t: 'Bajo mínimo', n: r.bajo_minimo, sub: 'conviene reponer', icono: 'alarmas', color: r.bajo_minimo ? '#fb8c00' : '#43a047' },
      { t: 'Sin existencia', n: r.sin_existencia, sub: 'en cero', icono: 'reloj', color: r.sin_existencia ? '#e53935' : '#43a047' },
      { t: 'Movimientos', n: r.mov_30, sub: 'comprobantes en 30 días', icono: 'hist', color: '#8e24aa' }]);
    el.querySelectorAll('.kpi').forEach((k, i) => { k.style.cursor = 'pointer'; k.onclick = () => { sub = 'insumos'; filtro.bajo = i === 1; Nucleo.ir('stock'); }; });
  }, { id: 'stock.resumen', titulo: 'Stock del pañol' });

  Nucleo.pestana({ id: 'stock', titulo: 'Stock', orden: 25, cap: 'stock.ver', render: async (el) => {
    const tabs = [['insumos', 'Insumos'], ...(puede('stock.mover') ? [['ingreso', 'Ingreso'], ['egreso', 'Egreso']] : []), ['movimientos', 'Movimientos'], ['proveedores', 'Proveedores']];
    if (!tabs.some((t) => t[0] === sub)) sub = 'insumos';
    el.innerHTML = `<div class="pest">${tabs.map(([k, t]) => `<button data-s="${k}" class="${k === sub ? 'activo' : ''}">${t}</button>`).join('')}</div><div id="stC"></div>`;
    el.querySelectorAll('.pest button').forEach((b) => b.onclick = () => { sub = b.dataset.s; Nucleo.ir('stock'); });
    await listas(LISTAS_STOCK);
    await VISTAS[sub](el.querySelector('#stC'));
  } });

  // 1.2 · accesos del grupo Pañol (mismos nombres que en el sistema anterior)
  Nucleo.pestana({ id: 'panol_stock', titulo: 'Ingreso de Stock', orden: 26, cap: 'stock.mover', grupo: 'panol', icono: 'stock', desc: 'Remito, orden de compra, expediente y renglones',
    render: async (el) => { await listas(LISTAS_STOCK); await movimiento(el, true); } });

  const VISTAS = {
    // ---------------------------------------------------------------- insumos
    async insumos(c) {
      const [r, l] = await Promise.all([api('GET', 'm/stock/resumen'), api('GET', 'm/stock/insumos' + (filtro.todos ? '?todos=1' : ''))]);
      const R = r.resumen; const todos = l.insumos;
      const cats = (await listas(['stock_categoria'])).stock_categoria.valores;
      c.innerHTML = `${kpis([{ t: 'Insumos', n: R.insumos, sub: 'activos', icono: 'stock', color: '#1e88e5' }, { t: 'Bajo mínimo', n: R.bajo_minimo, sub: 'conviene reponer', icono: 'alarmas', color: '#fb8c00' },
          { t: 'Sin existencia', n: R.sin_existencia, sub: 'en cero', icono: 'reloj', color: '#e53935' }, ...(SC() ? [] : [{ t: 'Valor estimado', n: plata(R.valor), sub: 'existencia × último precio', icono: 'diario', color: '#43a047' }])])}
        <div id="sBar"></div><div class="tarjeta">
          <div id="sLista"></div>
          ${puede('stock.editar') ? seccion('Nuevo insumo', formInsumo()) : ''}</div>`;
      let tope = 500;   // 1.8.1: de a 500 filas, con «Mostrar más»
      // 1.8.1 (parte 11): la barra de filtros del sistema anterior (categoría, interruptores, búsqueda por palabras sin acentos, contador y Excel)
      const cuenta = {}; todos.forEach((i) => { cuenta[i.categoria] = (cuenta[i.categoria] || 0) + 1; });
      const COLX = [{ t: 'Código', v: (i) => i.codigo }, { t: 'Descripción', v: (i) => i.descripcion }, { t: 'Modelo', v: (i) => i.modelo || '' }, { t: 'Rubro', v: (i) => textoLista('stock_subcategoria', i.subcategoria) },
        { t: 'Marca', v: (i) => textoLista('fabricante', i.marca) }, { t: 'Existencia', v: (i) => i.existencia }, { t: 'Mínimo', v: (i) => i.minimo }, { t: 'Depósito', v: (i) => textoLista('stock_deposito', i.deposito) }];
      const vistos = () => todos.filter((i) => (!filtro.cat || i.categoria === filtro.cat) && (!filtro.bajo || (+i.minimo > 0 && +i.existencia < +i.minimo))
        && Nucleo.coincide(`${i.codigo} ${i.descripcion} ${i.modelo || ''} ${textoLista('fabricante', i.marca)}`, filtro.q));
      const fb = Nucleo.filtros(c.querySelector('#sBar'), { clave: 'stock_insumos', titulo: 'Insumos del pañol', icono: 'stock', sub: `— ${todos.length.toLocaleString('es-AR')} insumos`,
        selects: [{ id: 'cat', t: 'Categoría', vacio: 'Todas las categorías', op: cats.map((v) => [v.codigo, v.texto, cuenta[v.codigo] || 0]) }],
        chips: [{ id: 'bajo', t: 'Solo bajo mínimo', tip: 'Insumos con existencia por debajo de su mínimo' }, ...(puede('stock.editar') ? [{ id: 'todos', t: 'Ver desactivados' }] : [])],
        buscar: { ph: 'Código, descripción, medida o marca…' }, inicial: { cat: filtro.cat || '', bajo: !!filtro.bajo, todos: !!filtro.todos, q: filtro.q || '' }, memorizar: false,
        excel: () => Nucleo.csv('insumos-' + hoy(), COLX, vistos()), actualizar: () => Nucleo.ir('stock'),
        alCambiar: (F, que) => { const recarga = !!F.todos !== !!filtro.todos; Object.assign(filtro, { cat: F.cat, bajo: F.bajo, todos: F.todos, q: F.q }); tope = 500; if (recarga) Nucleo.ir('stock'); else pintar(); } });
      const pintar = () => {
        const v = vistos(); fb.contador(v.length, v.length === 1 ? 'insumo' : 'insumos');
        c.querySelector('#sLista').innerHTML = (v.length ? '' : `<div class="vacio-g">${Nucleo.icono('stock')}<b>No hay insumos en este filtro</b><span>Probá con otra palabra o tocá «Limpiar».</span></div>`) + (!v.length ? '' : `<p class="mini">${v.length} de ${todos.length} insumos${v.length > tope ? ` · se ven ${tope}` : ''}</p>` + tabla([{ t: 'Código', v: (i) => i.codigo },
          { t: 'Descripción', html: true, v: (i) => `${h(i.descripcion)}${i.modelo ? ` <small class="mini">${h(i.modelo)}</small>` : ''}${+i.activo ? '' : ' <span class="et gris">desactivado</span>'}` },
          { t: 'Rubro', v: (i) => textoLista('stock_subcategoria', i.subcategoria) }, { t: 'Marca', v: (i) => textoLista('fabricante', i.marca) },
          { t: 'Existencia', html: true, v: existencia }, { t: 'Mínimo', v: (i) => (+i.minimo ? fmt(i.minimo) : '') }, { t: 'Depósito', v: (i) => textoLista('stock_deposito', i.deposito) }], v.slice(0, tope), detalleInsumo)
          + (v.length > tope ? `<p style="text-align:center;margin:10px 0"><button class="b sec" id="sMas">Mostrar ${Math.min(500, v.length - tope)} más (${v.length - tope} restantes)</button></p>` : ''));
        const mas = c.querySelector('#sMas'); if (mas) mas.onclick = () => { tope += 500; pintar(); };
      };
      pintar();
    },
    ingreso: (c) => movimiento(c, true),
    egreso: (c) => movimiento(c, false),
    // ---------------------------------------------------------------- movimientos (agrupados por comprobante)
    async movimientos(c) {
      c.innerHTML = '<div id="mBar"></div><div class="tarjeta"><div id="mL"></div></div>';
      let G = [];
      const motivo = (x) => (x.tipo === 'ingreso' ? textoLista('stock_origen', x.origen) : textoLista('stock_motivo_egreso', x.motivo));
      const det = (x) => [x.proveedor, x.orden_numero, x.destino_nombre, x.comprobante].filter(Boolean).join(' · ');
      const vistos = () => G.filter((x) => Nucleo.coincide(`${x.clave} ${motivo(x)} ${det(x)} ${x.usuario || ''} ${x.lineas.map((l) => l.codigo + ' ' + (l.descripcion || '')).join(' ')}`, fb.F.q));
      const fb = Nucleo.filtros(c.querySelector('#mBar'), { clave: 'stock_mov', titulo: 'Movimientos', icono: 'hist', sub: '— comprobantes del pañol', periodo: { dias: 90, opciones: [7, 30, 90, 365] },
        selects: [{ id: 'tipo', t: 'Tipo', vacio: 'Ingresos y egresos', op: [['ingreso', 'Ingresos'], ['egreso', 'Egresos']] }], buscar: { ph: 'Comprobante, insumo, proveedor, orden…' },
        excel: () => Nucleo.csv('movimientos-' + hoy(), [{ t: 'Comprobante', v: (x) => x.clave }, { t: 'Fecha', v: (x) => x.fecha }, { t: 'Tipo', v: (x) => x.tipo }, { t: 'Motivo', v: motivo }, { t: 'Detalle', v: det }, { t: 'Renglones', v: (x) => x.lineas.map((l) => `${l.codigo} × ${l.cantidad}`).join(' | ') }, { t: 'Usuario', v: (x) => x.usuario || '' }], vistos()),
        actualizar: () => cargar(), alCambiar: (F, que) => (que === 'q' ? pintarM() : cargar()) });
      const cargar = async () => {
        const q = new URLSearchParams({ tipo: fb.F.tipo || '', desde: fb.F.desde, hasta: fb.F.hasta });
        const m = (await api('GET', 'm/stock/movimientos?' + q)).movimientos;
        const g = []; const idx = {};
        m.forEach((x) => { if (!idx[x.clave]) { idx[x.clave] = { ...x, lineas: [] }; g.push(idx[x.clave]); } idx[x.clave].lineas.push(x); });
        G = g; pintarM(); };
      const pintarM = () => { const g = vistos(); fb.contador(g.length, g.length === 1 ? 'comprobante' : 'comprobantes');
        c.querySelector('#mL').innerHTML = !g.length ? `<div class="vacio-g">${Nucleo.icono('hist')}<b>No hay movimientos en este filtro</b><span>Probá con otro período o tocá «Limpiar».</span></div>` : tabla([{ t: 'Comprobante', v: (x) => x.clave }, { t: 'Fecha', v: (x) => x.fecha.split('-').reverse().join('/') },
          { t: 'Tipo', html: true, v: (x) => `<span class="et ${x.tipo === 'ingreso' ? 'verde' : 'nar'}">${x.tipo === 'ingreso' ? 'Ingreso' : 'Egreso'}</span>` },
          { t: 'Motivo', v: (x) => x.tipo === 'ingreso' ? textoLista('stock_origen', x.origen) : textoLista('stock_motivo_egreso', x.motivo) },
          { t: 'Detalle', v: (x) => [x.proveedor, x.orden_numero, x.destino_nombre, x.comprobante].filter(Boolean).join(' · ') },
          { t: 'Renglones', v: (x) => x.lineas.length === 1 ? `${x.codigo} × ${fmt(x.cantidad)}` : `${x.lineas.length} insumos` }, { t: 'Usuario', v: (x) => x.usuario || '' }], g, detalleMov);
      };
      await cargar();
    },
    // ---------------------------------------------------------------- proveedores
    async proveedores(c) {
      const p = (await api('GET', 'm/stock/proveedores' + (puede('stock.editar') ? '?todos=1' : ''))).proveedores;
      c.innerHTML = `<div class="tarjeta"><h2>Proveedores</h2>${tabla([{ t: 'Nombre', html: true, v: (x) => h(x.nombre) + (+x.activo ? '' : ' <span class="et gris">desactivado</span>') },
        { t: 'Rubro', v: (x) => textoLista('especialidad', x.especialidad) }, { t: 'Contacto', v: (x) => x.contacto || '' }, { t: 'Teléfono', v: (x) => x.telefono || '' },
        { t: 'Correo', v: (x) => x.email || '' }, { t: 'Último ingreso', v: (x) => x.ultimo_ingreso ? x.ultimo_ingreso.split('-').reverse().join('/') : '' }], p, puede('stock.editar') ? editarProveedor : null)}
        ${puede('stock.editar') ? seccion('Nuevo proveedor', form(camposProveedor({}), 'Guardar proveedor', async (d, m) => {
          await api('POST', 'm/stock/proveedores', d); aviso(m, 'ok', 'Proveedor guardado.'); setTimeout(() => Nucleo.ir('stock'), 700); })) : ''}</div>`;
    },
  };

  // ---------------------------------------------------------------- formularios de insumo
  /** Alta de insumo. Con alCrear(insumo) no navega: devuelve el insumo creado (alta desde el ingreso, 1.3). */
  function formInsumo(alCrear) {
    return form([{ n: 'categoria', t: 'Categoría', tipo: 'lista', lista: 'stock_categoria', sigla: true, req: true },
      { n: 'subcategoria', t: 'Subcategoría', tipo: 'lista', lista: 'stock_subcategoria', padre: 'categoria', sigla: true, req: true },
      { n: 'descripcion', t: 'Descripción', req: true, ph: 'Ej.: Lámpara LED' }, { n: 'modelo', t: 'Medida o modelo', ph: 'Ej.: 9 W E27 luz fría' },
      { n: 'marca', t: 'Marca', tipo: 'lista', lista: 'fabricante', vacio: '— sin marca —' }, { n: 'unidad', t: 'Unidad', tipo: 'lista', lista: 'unidad', v: 'u', otro: false },
      { n: 'minimo', t: 'Stock mínimo', tipo: 'decimal', ayuda: 'Avisa cuando hay menos' }, ...(SC() ? [] : [{ n: 'precio', t: 'Último precio unitario', tipo: 'decimal', unidad: '$' }]),
      { n: 'deposito', t: 'Depósito', tipo: 'lista', lista: 'stock_deposito', v: 'PANOL' },
      { n: 'existencia_inicial', t: 'Existencia actual', tipo: 'decimal', ayuda: 'Si ya hay en el pañol: queda como ajuste de inventario' }], 'Crear insumo', async (d, m) => {
      Object.keys(d).forEach((k) => (d[k] === '' || d[k] === null) && delete d[k]);
      const r = await api('POST', 'm/stock/insumos', d);
      aviso(m, 'ok', `Insumo creado con el código ${r.insumo.codigo}.`); if (alCrear) alCrear(r.insumo); else setTimeout(() => Nucleo.ir('stock'), 1100);
    }, { extra: '<span class="mini cod-prev"></span>', alCargar: (f) => {
      const prev = f.querySelector('.cod-prev');
      const ver = async () => { const ca = f.elements.categoria.value, su = f.elements.subcategoria.value;
        if (!ca || !su || ca === '__otro' || su === '__otro') { prev.textContent = 'El código se arma con la categoría y la subcategoría.'; return; }
        try { prev.innerHTML = `Código que se asignará: <b>${h((await api('GET', `m/stock/codigo?categoria=${encodeURIComponent(ca)}&subcategoria=${encodeURIComponent(su)}`)).codigo)}</b>`; } catch (x) { prev.textContent = ''; } };
      f.elements.categoria.addEventListener('change', ver); f.elements.subcategoria.addEventListener('change', ver); ver();
    } });
  }

  async function detalleInsumo(i) {
    const p = panel(`${i.codigo} · ${i.descripcion}`, '<p class="mini">Cargando…</p>');
    const j = await api('GET', 'm/stock/insumos/' + i.id); const x = j.insumo;
    p.innerHTML = `<dl><dt>Rubro</dt><dd>${h(textoLista('stock_categoria', x.categoria))} › ${h(textoLista('stock_subcategoria', x.subcategoria))}</dd>
        <dt>Medida o modelo</dt><dd>${h(x.modelo || '—')}</dd><dt>Marca</dt><dd>${h(textoLista('fabricante', x.marca) || '—')}</dd>
        <dt>Existencia</dt><dd>${existencia(x)}${+x.minimo ? ` <small class="mini">mínimo ${fmt(x.minimo)}</small>` : ''}</dd>${SC() ? '' : `<dt>Último precio</dt><dd>${plata(x.precio)}</dd>`}
        <dt>Depósito</dt><dd>${h(textoLista('stock_deposito', x.deposito) || '—')}</dd></dl>
      <h3 class="sub-t">Movimientos (ficha)</h3>${tabla([{ t: 'Fecha', v: (m) => m.fecha.split('-').reverse().join('/') }, { t: 'Comprobante', v: (m) => m.clave },
        { t: 'Cantidad', html: true, v: (m) => `<b style="color:${m.tipo === 'ingreso' ? '#2e7d32' : '#e65100'}">${m.tipo === 'ingreso' ? '+' : '−'}${fmt(m.cantidad)}</b>` }, { t: 'Saldo', v: (m) => fmt(m.saldo) },
        { t: 'Detalle', v: (m) => [m.tipo === 'ingreso' ? textoLista('stock_origen', m.origen) : textoLista('stock_motivo_egreso', m.motivo), m.proveedor, m.orden_numero, m.destino_nombre].filter(Boolean).join(' · ') }], j.movimientos)}
      ${puede('stock.editar') ? seccion('Editar insumo', form([{ n: 'descripcion', t: 'Descripción', req: true, v: x.descripcion }, { n: 'modelo', t: 'Medida o modelo', v: x.modelo || '' },
        { n: 'marca', t: 'Marca', tipo: 'lista', lista: 'fabricante', v: x.marca || '', vacio: '— sin marca —' }, { n: 'unidad', t: 'Unidad', tipo: 'lista', lista: 'unidad', v: x.unidad, otro: false },
        { n: 'minimo', t: 'Stock mínimo', tipo: 'decimal', v: enCampo(x.minimo) }, ...(SC() ? [] : [{ n: 'precio', t: 'Último precio unitario', tipo: 'decimal', unidad: '$', v: enCampo(x.precio) }]),
        { n: 'deposito', t: 'Depósito', tipo: 'lista', lista: 'stock_deposito', v: x.deposito || '' }, { n: 'activo', t: 'Estado', tipo: 'check', v: +x.activo, ayudaCheck: 'Activo (se puede mover)' }],
        'Guardar cambios', async (d, m) => { d.activo = d.activo ? 1 : 0; await api('PUT', 'm/stock/insumos/' + x.id, d); aviso(m, 'ok', 'Guardado.'); setTimeout(() => Nucleo.ir('stock'), 700); })) : ''}`;
  }

  // ---------------------------------------------------------------- ingreso / egreso con renglones
  async function movimiento(c, ing) {
    const ins = (await api('GET', 'm/stock/insumos')).insumos;
    if (!ins.length) { c.innerHTML = `<div class="tarjeta"><h2>${ing ? 'Ingreso' : 'Egreso'}</h2><p class="mini">Todavía no hay insumos. Crealos en «Insumos › ＋ Nuevo insumo».</p></div>`; return; }
    const cab = ing
      ? [{ n: 'fecha', t: 'Fecha', tipo: 'date', v: hoy(), req: true }, { n: 'origen', t: 'Origen', tipo: 'lista', lista: 'stock_origen', req: true, v: 'COMPRA' },
        { n: 'proveedor', t: 'Proveedor', tipo: 'opciones', cargar: proveedores, vacio: '— sin proveedor —', ayuda: 'Los proveedores se cargan en su subpestaña' },
        { n: 'comprobante', t: 'Remito o factura N.º', ph: 'Ej.: R 0001-00012345' }, { n: 'orden_compra', t: 'Orden de compra N.º', ph: 'Opcional' },
        { n: 'expediente', t: 'Expediente', ph: 'Ej.: 1234-567-2026' }, { n: 'resolucion', t: 'Resolución o disposición', ph: 'Opcional' },
        { n: 'observacion', t: 'Observación', ph: 'Opcional', ancho: 'todo' }]
      : [{ n: 'fecha', t: 'Fecha', tipo: 'date', v: hoy(), req: true }, { n: 'motivo', t: 'Motivo', tipo: 'lista', lista: 'stock_motivo_egreso', req: true, v: 'OT' },
        { n: 'orden', t: 'Orden de trabajo', tipo: 'opciones', cargar: ordenesAbiertas, vacio: '— sin orden —', ayuda: 'Obligatoria si el motivo es una orden' },
        { n: 'destino', t: 'Servicio o lugar de destino', tipo: 'opciones', cargar: servicios, vacio: '— sin destino —' },
        { n: 'solicitante', t: 'Quién retira', ph: 'Nombre y apellido' }, { n: 'comprobante', t: 'Vale N.º', ph: 'Opcional' }, { n: 'observacion', t: 'Observación', ph: 'Opcional', ancho: 'todo' }];
    c.innerHTML = `<div class="tarjeta"><h2>${ing ? 'Ingreso al pañol' : 'Egreso del pañol'}</h2><p class="mini">${ing ? (SC() ? 'Un comprobante puede tener varios renglones. El precio lo completa quien ve los costos.' : 'Un comprobante puede tener varios renglones. El precio actualiza el «último precio» del insumo.') : 'No se puede sacar más de lo que hay.'}</p>
      ${form(cab, ing ? 'Registrar ingreso' : 'Registrar egreso', async (d, m, f) => {
        const lineas = [...f.querySelectorAll('.lin')].map((l, i) => { const s = l.querySelector('select').value; if (!s) return null;
          const q = numero(l.querySelector('.lin-cant input').value); const p = ing && l.querySelector('.lin-pre input') ? numero(l.querySelector('.lin-pre input').value) : null;
          if (q === null || Number.isNaN(q) || q <= 0) throw new Error(`Renglón ${i + 1}: escribí la cantidad`); if (Number.isNaN(p)) throw new Error(`Renglón ${i + 1}: el precio no es un número`);
          return { insumo: +s, cantidad: q, precio: p }; }).filter(Boolean);
        if (!lineas.length) throw new Error('Elegí al menos un insumo');
        const opt = (n) => f.elements[n]?.selectedOptions?.[0]; d.tipo = ing ? 'ingreso' : 'egreso'; d.lineas = lineas;
        if (!ing) { if (d.orden) d.orden_numero = opt('orden').text.split(' · ')[0]; if (d.destino) d.destino_nombre = opt('destino').text; }
        Object.keys(d).forEach((k) => (d[k] === '' || d[k] === null) && delete d[k]);
        const r = await api('POST', 'm/stock/movimientos', d);
        const bajos = r.renglones.filter((x) => x.bajo_minimo).map((x) => x.codigo);
        aviso(m, 'ok', `Registrado: ${r.clave} (${r.renglones.length} renglón/es).${bajos.length ? ' Quedan bajo el mínimo: ' + bajos.join(', ') + '.' : ''}`);
        f.querySelector('.lin-l').innerHTML = ''; renglon(f, ins, ing); f.reset(); f.elements.fecha.value = hoy();
      }, { alCargar: (f) => {
        f.querySelector('.fgrid').insertAdjacentHTML('afterend', `<div class="lineas" data-ing="${ing ? 1 : ''}"><div class="lin-cab"><b>Renglones</b> <small class="mini">Elegí el insumo (podés buscarlo) y la cantidad.</small></div>
          <div class="lin-l"></div><div class="lin-pie"><button type="button" class="b sec lin-mas">＋ Agregar renglón</button><span class="mini lin-tot"></span></div></div>`);
        f.querySelector('.lin-mas').onclick = () => renglon(f, ins, ing); renglon(f, ins, ing);
        if (ing) { filtroRubro(f); altasRapidas(f, ins); }
      } })}</div>`;
  }
  /** 1.3: «＋ Insumo nuevo» y «＋ Proveedor nuevo» sin salir del ingreso (como el sistema anterior): lo creado queda elegido y el formulario no se pierde. */
  function altasRapidas(f, ins) {
    const pie = f.querySelector('.lin-pie');
    if (puede('stock.editar')) {
      pie.insertAdjacentHTML('afterbegin', '<button type="button" class="b sec lin-nuevo">＋ Insumo nuevo</button>');
      pie.querySelector('.lin-nuevo').onclick = () => {
        const pnl = panel('Insumo nuevo', formInsumo((i) => {
          ins.push(i);
          const txt = `${i.codigo} · ${i.descripcion}${i.modelo ? ' ' + i.modelo : ''} (hay ${fmt(i.existencia)} ${i.unidad})`;
          f.querySelectorAll('.lin select').forEach((sel) => { const o = new Option(txt, i.id); o.dataset.u = i.unidad; o.dataset.e = i.existencia; o.dataset.p = i.precio ?? ''; sel.add(o); });
          let lin = [...f.querySelectorAll('.lin')].find((l) => !l.querySelector('select').value);
          if (!lin) { f.querySelector('.lin-mas').click(); lin = [...f.querySelectorAll('.lin')].pop(); }
          const sel = lin.querySelector('select'); sel.value = String(i.id); sel.dispatchEvent(new Event('change'));
          setTimeout(() => Nucleo.cerrar(), 900);
        }));
        listas(LISTAS_STOCK).then(() => null); pnl.querySelector('form')?.elements.descripcion?.focus();
      };
    }
    const sel = f.elements.proveedor;
    if (sel && puede('stock.editar')) {
      sel.closest('.fcampo').insertAdjacentHTML('beforeend', '<button type="button" class="b sec prov-nuevo" style="margin-top:6px">＋ Proveedor nuevo</button>');
      f.querySelector('.prov-nuevo').onclick = () => {
        const pnl = panel('Proveedor nuevo', form(camposProveedor({}), 'Guardar proveedor', async (d, m) => {
          const r = await api('POST', 'm/stock/proveedores', d); const pv = r.proveedor;
          sel.add(new Option(pv.nombre + (pv.especialidad ? ' · ' + textoLista('especialidad', pv.especialidad) : ''), pv.id)); sel.value = String(pv.id);
          const rb = f.querySelector('select.rubro'); if (rb) { rb.value = ''; [...sel.options].forEach((o) => { o.hidden = false; }); }
          aviso(m, 'ok', 'Proveedor guardado y elegido en el ingreso.'); setTimeout(() => Nucleo.cerrar(), 900);
        }));
        pnl.querySelector('form')?.elements.nombre?.focus();
      };
    }
  }
  /** 1.2: «Rubro del proveedor» arriba del proveedor (como «Especialidad» en el sistema anterior): achica la lista de proveedores. */
  async function filtroRubro(f) {
    const sel = f.elements.proveedor; if (!sel) return;
    const prov = (await api('GET', 'm/stock/proveedores')).proveedores; const rub = [...new Set(prov.map((p) => p.especialidad).filter(Boolean))];
    if (!rub.length) return;
    const caja = document.createElement('div'); caja.className = 'fcampo';
    caja.innerHTML = `<label>Rubro del proveedor</label><select class="rubro"><option value="">Todos los rubros</option>${rub.map((r) => `<option value="${h(r)}">${h(textoLista('especialidad', r))}</option>`).join('')}</select>`;
    sel.closest('.fcampo').before(caja);
    caja.querySelector('select').onchange = (e) => { const r = e.target.value; const ok = new Set(prov.filter((p) => !r || p.especialidad === r).map((p) => String(p.id)));
      [...sel.options].forEach((o) => { o.hidden = !!o.value && !ok.has(o.value); }); if (sel.selectedOptions[0]?.hidden) sel.value = ''; };
  }
  function renglon(f, ins, ing) {
    const d = document.createElement('div'); d.className = 'lin';
    d.innerHTML = `<div class="lin-ins"><input type="search" placeholder="Escribí código, descripción o medida del insumo…" aria-label="Buscar insumo"><select aria-label="Insumo"><option value="">— elegí el insumo —</option>
        ${ins.map((i) => `<option value="${i.id}" data-u="${h(i.unidad)}" data-e="${i.existencia}" data-p="${i.precio ?? ''}">${h(i.codigo)} · ${h(i.descripcion)}${i.modelo ? ' ' + h(i.modelo) : ''} (hay ${fmt(i.existencia)} ${h(i.unidad)})</option>`).join('')}</select><small class="mini lin-av"></small></div>
      <div class="fnum lin-cant"><input inputmode="decimal" placeholder="Cantidad" aria-label="Cantidad" autocomplete="off"><span>u</span></div>
      ${ing && !SC() ? '<div class="fnum lin-pre"><input inputmode="decimal" placeholder="Precio unitario" aria-label="Precio unitario" autocomplete="off"><span>$</span></div>' : ''}
      <button type="button" class="b sec lin-x" title="Quitar renglón" aria-label="Quitar renglón">✕</button>`;
    f.querySelector('.lin-l').appendChild(d);
    const [q, s] = [d.querySelector('input[type=search]'), d.querySelector('select')]; const cant = d.querySelector('.lin-cant input'); const pre = d.querySelector('.lin-pre input');
    const total = () => { const ls = [...f.querySelectorAll('.lin')]; let t = 0; ls.forEach((l) => { const a = numero(l.querySelector('.lin-cant input').value), b = ing ? numero(l.querySelector('.lin-pre input').value) : null; if (a && b) t += a * b; });
      f.querySelector('.lin-tot').textContent = `${ls.filter((l) => l.querySelector('select').value).length} renglón/es${ing && t ? ' · total ' + plata(t) : ''}`; };
    const revisar = () => { const o = s.selectedOptions[0]; d.querySelector('.lin-cant span').textContent = o?.dataset.u || 'u';
      const av = d.querySelector('.lin-av'); const n = numero(cant.value);
      av.textContent = !ing && o?.value && n > +o.dataset.e ? `Solo hay ${fmt(o.dataset.e)} ${o.dataset.u}` : ''; av.style.color = '#c62828'; total(); };
    Nucleo.combo(s, q);   // 1.8.1: se escribe y aparecen los insumos que coinciden (como en el sistema anterior, sin recorrer 1000+ con el mouse)
    s.onchange = () => { const o = s.selectedOptions[0]; if (ing && pre && !pre.value && o?.dataset.p) pre.value = enCampo(o.dataset.p); revisar(); if (o?.value) cant.focus(); };
    cant.oninput = revisar; if (pre) pre.oninput = total;
    d.querySelector('.lin-x').onclick = () => { if (f.querySelectorAll('.lin').length > 1) d.remove(); else { s.value = ''; cant.value = ''; if (pre) pre.value = ''; q.value = ''; s.dispatchEvent(new Event('change')); } total(); };
    total();
  }

  function detalleMov(x) {
    panel(`${x.clave} · ${x.tipo === 'ingreso' ? 'Ingreso' : 'Egreso'}`, `<dl><dt>Fecha</dt><dd>${h(x.fecha.split('-').reverse().join('/'))}</dd>
      <dt>${x.tipo === 'ingreso' ? 'Origen' : 'Motivo'}</dt><dd>${h(x.tipo === 'ingreso' ? textoLista('stock_origen', x.origen) : textoLista('stock_motivo_egreso', x.motivo))}</dd>
      ${x.proveedor ? `<dt>Proveedor</dt><dd>${h(x.proveedor)}</dd>` : ''}${x.comprobante ? `<dt>Comprobante</dt><dd>${h(x.comprobante)}</dd>` : ''}
      ${x.orden_compra ? `<dt>Orden de compra</dt><dd>${h(x.orden_compra)}</dd>` : ''}${x.expediente ? `<dt>Expediente</dt><dd>${h(x.expediente)}</dd>` : ''}${x.resolucion ? `<dt>Resolución</dt><dd>${h(x.resolucion)}</dd>` : ''}
      ${x.orden_numero ? `<dt>Orden de trabajo</dt><dd>${h(x.orden_numero)}</dd>` : ''}${x.destino_nombre ? `<dt>Destino</dt><dd>${h(x.destino_nombre)}</dd>` : ''}
      ${x.solicitante ? `<dt>Retiró</dt><dd>${h(x.solicitante)}</dd>` : ''}${x.observacion ? `<dt>Observación</dt><dd>${h(x.observacion)}</dd>` : ''}<dt>Registró</dt><dd>${h(x.usuario || '—')}</dd></dl>
      <h3 class="sub-t">Renglones</h3>${tabla([{ t: 'Insumo', v: (l) => `${l.codigo} · ${l.descripcion}` }, { t: 'Cantidad', v: (l) => `${fmt(l.cantidad)} ${l.unidad}` },
        ...(SC() ? [] : [{ t: 'Precio', v: (l) => (l.precio != null ? plata(l.precio) : '') }]), { t: 'Saldo', v: (l) => fmt(l.saldo) }], x.lineas)}`);
  }

  const camposProveedor = (p) => [{ n: 'nombre', t: 'Nombre o razón social', req: true, v: p.nombre || '' }, { n: 'especialidad', t: 'Rubro', tipo: 'lista', lista: 'especialidad', v: p.especialidad || '', vacio: '— sin rubro —' },
    { n: 'contacto', t: 'Contacto', v: p.contacto || '', ph: 'Persona o área' }, { n: 'telefono', t: 'Teléfono', tipo: 'tel', v: p.telefono || '' },
    { n: 'email', t: 'Correo', tipo: 'email', v: p.email || '' }, { n: 'direccion', t: 'Dirección', v: p.direccion || '' }];
  function editarProveedor(p) {
    const el = panel(p.nombre, '');
    el.innerHTML = form([...camposProveedor(p), { n: 'activo', t: 'Estado', tipo: 'check', v: +p.activo, ayudaCheck: 'Activo' }], 'Guardar cambios', async (d, m) => {
      d.activo = d.activo ? 1 : 0; await api('PUT', 'm/stock/proveedores/' + p.id, d); aviso(m, 'ok', 'Guardado.'); setTimeout(() => Nucleo.ir('stock'), 700); });
  }
})();

// ================================================================== 1.2 · Pañol: Pedir Insumos, Reportes de Stock e Imprimir Orden
// Equivalen a pedidos_panol.js, rpt_stock.js e impri_paniol.js del sistema anterior. Los cálculos (reposición, ABC, Holt) los hace el servidor (m/stock/analitica).
(() => {
  const { h, aviso, tabla, panel, api, pim, puede, kpis, alClicKpi, listas, textoLista, numero, csv, icono, grafico, fecha } = Nucleo;
  const fmt = (n, d = 1) => (n == null || n === '' ? '—' : Number(n).toLocaleString('es-AR', { maximumFractionDigits: d }));
  const plata = (n) => (n == null || n === '' ? '—' : '$ ' + Number(n).toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
  const mesTxt = (m) => { const [a, b] = String(m).split('-'); return ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'][+b - 1] + ' ' + a.slice(2); };
  const dmy = (f) => (f ? String(f).slice(0, 10).split('-').reverse().join('/') : '');
  const hoy = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  const cat = (c) => textoLista('stock_categoria', c) || c;
  const abc = (c) => `<span class="et ${c === 'A' ? 'rojo' : c === 'B' ? 'nar' : c === 'C' ? 'verde' : 'gris'}" title="Clase ${c}">${c}</span>`;
  const imprimirDoc = (html) => { document.querySelectorAll('.soloimp').forEach((e) => e.remove()); const d = document.createElement('div'); d.className = 'imprimible soloimp'; d.innerHTML = html; document.body.appendChild(d); window.print(); };
  const LISTAS = ['stock_categoria', 'stock_subcategoria', 'especialidad', 'stock_origen', 'stock_motivo_egreso'];
  const S = { tab: 'faltantes', A: null, par: {}, borrador: [], f: { falt: 'criticos', q: '', cat: '', repSolo: true, repClase: '', segEst: '', segQ: '', td: {} }, ultimo: null };
  const PRIO = [['routine', 'Normal'], ['urgent', 'Urgente'], ['asap', 'Lo antes posible'], ['stat', 'Inmediata']];   // request-priority FHIR (PIM)
  const BANDA = { stat: 'A', asap: 'B', urgent: 'C', routine: 'D' };   // ConceptMap pim-banda-a-prioridad, al revés (la letra del número de pedido)
  const etBanda = (l) => `<span class="et ${l === 'A' ? 'rojo' : l === 'B' ? 'nar' : l === 'C' ? 'ama' : 'gris'}" title="Banda PIM ${h(l || '')}">${h(l || '—')}</span>`;
  const TABS = [['faltantes', 'Faltantes'], ['tendencias', 'Tendencias'], ['reposicion', 'Reposición'], ['pedido', 'Armar pedido', 1], ['seguimiento', 'Seguimiento'], ['conteo', 'Conteo cíclico', 1]];

  async function analitica(forzar) {
    if (S.A && !forzar) return S.A;
    S.A = await api('GET', 'm/stock/analitica?' + new URLSearchParams(S.par)); S.par = { ...S.A.parametros, ...S.par }; return S.A;
  }
  /** Órdenes abiertas para elegir en el pedido; primero las en espera (las «frenadas»). */
  const ordenesSelect = async () => { const l = ((await pim('GET', 'Task?status=requested,received,accepted,ready,in-progress,on-hold&_count=200&_sort=-_lastUpdated')).cuerpo.entry || []).map((x) => x.resource);
    l.sort((a, b) => (b.status === 'on-hold') - (a.status === 'on-hold'));
    return l.map((t) => [t.id, `${t.status === 'on-hold' ? '⏸ ' : ''}${t.identifier?.[0]?.value || t.id} · ${t.focus?.display || t.description || t.code?.text || ''}${t.priority ? ' · ' + (PRIO.find((p) => p[0] === t.priority)?.[1] || '') : ''}`.slice(0, 140)]); };
  async function frenadas() {   // órdenes en espera; «por insumos» cuando el motivo lo dice [supuesto: el sistema anterior lo marcaba con una casilla]
    try { const [l, n] = await Promise.all([pim('GET', 'Task?business-status=en-espera&_count=500&_sort=-_lastUpdated'), pim('GET', 'Task?business-status=en-espera&_summary=count')]);
      const t = (l.cuerpo.entry || []).map((x) => x.resource); const re = /insum|repuest|material|pañol|panol|compra|proveedor/i;
      return { total: n.cuerpo.total ?? t.length, revisadas: t.length, insumos: t.filter((x) => re.test(JSON.stringify([x.statusReason, x.businessStatus, x.note]))) };
    } catch (e) { return null; }
  }

  /** Enlace que abre el pedido (lo lleva el QR): la dirección pública del nodo si está configurada; si no, la de esta pantalla. */
  const enlaceApp = (p) => p.enlace || `${location.origin}${location.pathname}#panol_insumos?pedido=${encodeURIComponent(p.numero)}`;
  /** 1.4.0: lo que lleva el QR. Con la hoja pública habilitada (stock › hoja_publica), la hoja de solo lectura que se abre sin usuario; si no, el pedido dentro de la aplicación. */
  const enlace = (p) => (p.hoja_publica && p.clave ? (p.hoja || `${location.origin}/api/hoja/stock/${p.clave}`) : enlaceApp(p));
  function render(soloLectura) {
    return async (el) => {
      const pq = Nucleo.parametros.get('pedido');   // llegó por el QR o el enlace del correo
      if (pq) { S.tab = 'seguimiento'; S.abrir = pq; Nucleo.limpiarParametros(); }
      const opera = !soloLectura && puede('stock.mover');
      const tabs = TABS.filter((t) => !t[2] || opera); if (!tabs.some((t) => t[0] === S.tab)) S.tab = 'faltantes';
      await listas(LISTAS);
      el.innerHTML = `<div class="sab kfit"><div class="pest">${tabs.map(([k, t]) => `<button data-s="${k}" class="${k === S.tab ? 'activo' : ''}">${t}${k === 'pedido' && S.borrador.length ? ` <span class="et azul">${S.borrador.length}</span>` : ''}</button>`).join('')}
        <button class="b sec" id="ppAct" style="margin-left:auto" title="Volver a leer los datos">${icono('hist')} Actualizar</button></div><div id="ppC"><p class="mini">Calculando…</p></div></div>`;
      el.querySelectorAll('.pest button[data-s]').forEach((b) => b.onclick = () => { S.tab = b.dataset.s; render(soloLectura)(el); });
      el.querySelector('#ppAct').onclick = async () => { S.A = null; render(soloLectura)(el); };
      const c = el.querySelector('#ppC');
      try { await analitica(); await V[S.tab](c, opera, () => render(soloLectura)(el)); } catch (e) { c.innerHTML = `<div class="aviso error">${h(e.message)}</div>`; }
    };
  }
  const filtroCat = (id, v) => `<div style="min-width:170px"><label>Categoría</label><select id="${id}"><option value="">Todas</option>${S.A.categorias.map((k) => `<option value="${h(k)}" ${k === v ? 'selected' : ''}>${h(cat(k))}</option>`).join('')}</select></div>`;
  const alBorrador = (items) => { let n = 0; items.forEach((x) => { if (S.borrador.some((b) => b.id === x.id)) return; S.borrador.push({ id: x.id, codigo: x.codigo, descripcion: x.descripcion, unidad: x.unidad, cantidad: x.sugerido || 1, nota: '' }); n++; }); return n; };

  const V = {
    // ---------------------------------------------------------------- 1 · Faltantes
    async faltantes(c, opera, redibujar) {
      const A = S.A, K = A.kpis, f = S.f; const fr = await frenadas();
      const val = (k) => ({ criticos: (x) => x.critico, sinstock: (x) => x.sin_stock, minimo: (x) => x.bajo_minimo, negativos: (x) => x.negativo, todos: () => true })[k];
      c.innerHTML = kpis([{ t: 'Sin stock con consumo', n: K.sin_stock, sub: 'en cero y se usan', icono: 'alarmas', color: '#e53935', k: 'sinstock', activo: f.falt === 'sinstock' },
        { t: 'Críticos', n: K.criticos, sub: `se acaban antes de ${A.parametros.plazo} días`, icono: 'reloj', color: '#fb8c00', k: 'criticos', activo: f.falt === 'criticos' },
        { t: 'Órdenes frenadas', n: fr ? fr.insumos.length : '—', sub: fr ? `por insumos · de ${fr.total} en espera${fr.revisadas < fr.total ? ` (vistas las ${fr.revisadas} más recientes)` : ''}` : 'no se pudo leer', icono: 'ordenes', color: '#8e24aa', k: 'frenadas' },
        { t: 'Bajo mínimo', n: K.bajo_minimo, sub: 'existencia < mínimo', icono: 'stock', color: '#1e88e5', k: 'minimo', activo: f.falt === 'minimo' },
        SC() ? { t: 'A reponer', n: K.sugeridos, sub: 'insumos sugeridos', icono: 'diario', color: '#43a047', k: 'reponer' }
          : { t: 'Valor a reponer', n: plata(K.valor_reponer), sub: `${K.sugeridos} insumos sugeridos${K.sin_precio ? ` · ${K.sin_precio} sin precio` : ''}`, icono: 'diario', color: '#43a047', k: 'reponer' }])
        + `<div class="tarjeta"><h2>Faltantes del pañol</h2><div class="filtros"><div class="chips">${[['criticos', 'Críticos'], ['sinstock', 'Sin stock'], ['minimo', 'Bajo mínimo'], ['negativos', 'Negativos'], ['todos', 'Todos']]
          .map(([k, t]) => `<button class="chip ${f.falt === k ? 'activo' : ''}" data-f="${k}">${t}</button>`).join('')}</div>${filtroCat('fCat', f.cat)}
          <div style="flex:1;min-width:180px"><label>Buscar</label><input id="fQ" type="search" value="${h(f.q)}" placeholder="Código o descripción"></div></div><div id="fL"></div>
          <div class="acciones"><button class="b sec" id="fCsv">${icono('bajar')} CSV</button>${opera ? '<button class="b" id="fPed">Pasar los sugeridos al pedido</button>' : ''}</div><div id="fM"></div></div>`;
      let vis = [];
      const pintar = () => { const t = f.q.trim().toLowerCase();
        vis = A.items.filter(val(f.falt)).filter((x) => (!f.cat || x.categoria === f.cat) && (!t || `${x.codigo} ${x.descripcion}`.toLowerCase().includes(t)))
          .sort((a, b) => (a.cobertura ?? 1e9) - (b.cobertura ?? 1e9));
        c.querySelector('#fL').innerHTML = `<p class="mini">${vis.length} insumos · consumo medido en ${A.ventana.map(mesTxt).join(', ')}</p>` + tabla([{ t: 'Código', v: (x) => x.codigo }, { t: 'Descripción', v: (x) => x.descripcion },
          { t: 'Categoría', v: (x) => cat(x.categoria) }, { t: 'Stock', html: true, v: (x) => `<b style="color:${x.existencia <= 0 ? '#c62828' : x.critico ? '#e65100' : 'inherit'}">${fmt(x.existencia, 3)}</b> ${h(x.unidad)}` },
          { t: 'Mínimo', v: (x) => (x.minimo ? fmt(x.minimo, 3) : '') }, { t: 'Consumo/mes', v: (x) => fmt(x.mensual) }, { t: 'Cobertura', v: (x) => (x.cobertura == null ? (x.existencia > 0 ? 'sin consumo' : '—') : fmt(x.cobertura, 0) + ' días') },
          { t: 'En pedido', v: (x) => (x.en_pedido ? fmt(x.en_pedido) : '') }, { t: 'Sugerido', html: true, v: (x) => (x.sugerido ? `<b>${fmt(x.sugerido)}</b>` : '') }, { t: 'ABC', html: true, v: (x) => abc(x.abc) }], vis.slice(0, 500)); };
      pintar();
      c.querySelectorAll('.chip').forEach((b) => b.onclick = () => { f.falt = b.dataset.f; c.querySelectorAll('.chip').forEach((x) => x.classList.toggle('activo', x === b)); pintar(); });
      alClicKpi(c, (k) => { if (k === 'frenadas') return verFrenadas(fr); if (k === 'reponer') { S.tab = 'reposicion'; return redibujar(); } f.falt = k; c.querySelectorAll('.chip').forEach((x) => x.classList.toggle('activo', x.dataset.f === k)); pintar(); });
      c.querySelector('#fCat').onchange = (e) => { f.cat = e.target.value; pintar(); }; c.querySelector('#fQ').oninput = (e) => { f.q = e.target.value; pintar(); };
      c.querySelector('#fCsv').onclick = () => csv('faltantes_panol', [{ t: 'Código', v: (x) => x.codigo }, { t: 'Descripción', v: (x) => x.descripcion }, { t: 'Categoría', v: (x) => cat(x.categoria) },
        { t: 'Stock', v: (x) => x.existencia }, { t: 'Unidad', v: (x) => x.unidad }, { t: 'Mínimo', v: (x) => x.minimo }, { t: 'Consumo/mes', v: (x) => x.mensual }, { t: 'Cobertura días', v: (x) => x.cobertura ?? '' },
        { t: 'En pedido', v: (x) => x.en_pedido }, { t: 'Sugerido', v: (x) => x.sugerido }, ...(SC() ? [] : [{ t: 'Precio', v: (x) => x.precio ?? '' }]), { t: 'ABC', v: (x) => x.abc }], vis);
      const bp = c.querySelector('#fPed'); if (bp) bp.onclick = () => { const n = alBorrador(vis.filter((x) => x.sugerido > 0)); aviso(c.querySelector('#fM'), n ? 'ok' : 'error', n ? `${n} insumos pasaron a «Armar pedido».` : 'No hay sugeridos nuevos en esta lista.'); };
    },
    // ---------------------------------------------------------------- 2 · Tendencias (Holt a = 0,5 · b = 0,3)
    async tendencias(c) {
      const f = S.f.td; const q = new URLSearchParams({ ...S.par, ...f });
      const T = await api('GET', 'm/stock/tendencias?' + q); const M = T.disponibles;
      const op = (sel) => M.map((m) => `<option value="${m}" ${m === sel ? 'selected' : ''}>${mesTxt(m)}</option>`).join('');
      const sel = (id, v, ops) => `<select id="${id}">${ops.map(([k, t]) => `<option value="${k}" ${k === v ? 'selected' : ''}>${t}</option>`).join('')}</select>`;
      const un = T.metrica === 'valor' ? plata : (v) => fmt(v);
      const opc = [...S.A.categorias.map((k) => [k, 'Categoría · ' + cat(k)]), ...S.A.items.filter((x) => x.consumo12 > 0 || Object.keys(x.ing).length).map((x) => [x.codigo, x.codigo + ' · ' + x.descripcion])];
      c.innerHTML = `<div class="tarjeta"><h2>Tendencias del pañol</h2><div class="filtros">
          <div><label>Desde</label><select id="tD">${op(T.meses[0])}</select></div><div><label>Hasta</label><select id="tH">${op(T.meses[T.meses.length - 1])}</select></div>
          <div><label>Movimiento</label>${sel('tS', T.serie, [['egr', 'Consumo (egresos)'], ['ing', 'Ingresos']])}</div><div><label>Medir en</label>${sel('tM', T.metrica, (SC() ? [['cant', 'Cantidad']] : [['cant', 'Cantidad'], ['valor', 'Valor ($)']]))}</div>
          <div><label>Agrupar por</label>${sel('tV', T.vista, [['categoria', 'Categoría'], ['insumo', 'Insumo']])}</div>
          <div style="flex:2;min-width:220px"><label>Insumo o categoría del gráfico</label><select id="tC"><option value="">Todo el pañol</option>${opc.map(([k, t]) => `<option value="${h(k)}" ${k === T.grafico.cual ? 'selected' : ''}>${h(t)}</option>`).join('')}</select></div></div>
        ${grafico({ tipo: 'lineas', titulo: 'Serie mensual y proyección', etiquetas: [...T.grafico.meses, ...T.grafico.proyeccion.meses].map(mesTxt), fmt: un, leyenda: true,
          series: [{ n: T.serie === 'ing' ? 'Ingresos' : 'Consumo', valores: [...T.grafico.valores, ...T.grafico.proyeccion.valores.map(() => 0)].slice(0, T.grafico.meses.length) },
            { n: 'Proyección (Holt)', punteada: true, color: '#fb8c00', desde: T.grafico.meses.length - 1, valores: [...T.grafico.valores, ...T.grafico.proyeccion.valores] }] })}
        <p class="mini">Tendencia: ${T.grafico.pendiente >= 0 ? 'sube' : 'baja'} ${un(Math.abs(T.grafico.pendiente))} por mes (recta de mínimos cuadrados). La proyección usa Holt con a = 0,5 y b = 0,3.</p></div>
        <div class="tarjeta"><h2>${T.vista === 'categoria' ? 'Por categoría' : 'Por insumo'} · ${mesTxt(T.meses[0])} – ${mesTxt(T.meses[T.meses.length - 1])}</h2>
        ${tabla([{ t: T.vista === 'categoria' ? 'Categoría' : 'Insumo', v: (r) => (T.vista === 'categoria' ? cat(r.nombre) : r.nombre) }, { t: 'Período', v: (r) => un(r.periodo) }, { t: 'Anterior', v: (r) => (r.anterior == null ? '—' : un(r.anterior)) },
          { t: 'Variación', html: true, v: (r) => (r.variacion == null ? '—' : `<b style="color:${r.variacion > 0 ? '#e65100' : '#2e7d32'}">${r.variacion > 0 ? '+' : ''}${fmt(r.variacion)} %</b>`) },
          { t: 'Prom./mes', v: (r) => un(r.promedio) }, { t: 'Tendencia/mes', v: (r) => (r.tendencia > 0 ? '+' : '') + un(r.tendencia) }, { t: 'Proy. 3 meses', v: (r) => un(r.proyeccion3) }], T.filas)}
        <div class="acciones"><button class="b sec" id="tCsv">${icono('bajar')} CSV</button></div></div>`;
      const re = () => { Object.assign(f, { desde: c.querySelector('#tD').value, hasta: c.querySelector('#tH').value, serie: c.querySelector('#tS').value, metrica: c.querySelector('#tM').value, vista: c.querySelector('#tV').value, cual: c.querySelector('#tC').value }); V.tendencias(c); };
      c.querySelectorAll('select').forEach((x) => x.onchange = re);
      c.querySelector('#tCsv').onclick = () => csv('tendencias_panol', [{ t: 'Grupo', v: (r) => r.nombre }, { t: 'Período', v: (r) => r.periodo }, { t: 'Anterior', v: (r) => r.anterior ?? '' }, { t: 'Variación %', v: (r) => r.variacion ?? '' },
        { t: 'Promedio mensual', v: (r) => r.promedio }, { t: 'Tendencia mensual', v: (r) => r.tendencia }, { t: 'Proyección 3 meses', v: (r) => r.proyeccion3 }], T.filas);
    },
    // ---------------------------------------------------------------- 3 · Reposición (punto de pedido, stock de seguridad, ABC)
    async reposicion(c, opera, redibujar) {
      const A = S.A, P = A.parametros, f = S.f;
      c.innerHTML = `<div class="tarjeta"><h2>Parámetros de reposición</h2><div class="filtros">
          <div><label>Plazo de entrega (días)</label><input id="rL" inputmode="numeric" value="${P.plazo}"></div><div><label>Nivel de servicio (%)</label><select id="rN">${[90, 95, 97.5, 99].map((n) => `<option ${+P.nivel === n ? 'selected' : ''}>${n}</option>`).join('')}</select></div>
          <div><label>Ciclo de pedido (días)</label><input id="rC" inputmode="numeric" value="${P.ciclo}"></div><div><label>Meses de consumo</label><select id="rV">${[1, 2, 3, 6, 12].map((n) => `<option ${+P.ventana === n ? 'selected' : ''}>${n}</option>`).join('')}</select></div>
          <div style="align-self:end"><button class="b sec" id="rRe">Recalcular</button></div></div>
          <p class="mini">z = ${A.z} · stock de seguridad = z × desvío diario × √plazo · punto de pedido = consumo diario × plazo + seguridad · se sugiere pedir cuando existencia + en pedido ≤ punto de pedido, hasta el punto + consumo de un ciclo. Consumo = egresos para órdenes, consumo de servicios y bajas (${A.ventana.map(mesTxt).join(', ')}).</p></div>
        <div class="tarjeta"><h2>Reposición sugerida</h2><div class="filtros"><label class="fchk"><input type="checkbox" id="rS" ${f.repSolo ? 'checked' : ''}> Solo con sugerido</label>
          <div><label>Clase ABC</label><select id="rA"><option value="">Todas</option>${['A', 'B', 'C', 'N'].map((k) => `<option ${f.repClase === k ? 'selected' : ''}>${k}</option>`).join('')}</select></div>${filtroCat('rCat', f.cat)}
          <div style="flex:1;min-width:160px"><label>Buscar</label><input id="rQ" type="search" value="${h(f.q)}"></div></div><div id="rLst"></div>
          <div class="acciones"><button class="b sec" id="rCsv">${icono('bajar')} CSV</button>${opera ? '<button class="b" id="rPed">Pasar al pedido</button>' : ''}</div><div id="rM"></div></div>`;
      let vis = [];
      const pintar = () => { const t = f.q.trim().toLowerCase();
        vis = A.items.filter((x) => (!f.repSolo || x.sugerido > 0) && (!f.repClase || x.abc === f.repClase) && (!f.cat || x.categoria === f.cat) && (!t || `${x.codigo} ${x.descripcion}`.toLowerCase().includes(t)))
          .sort((a, b) => 'ABCN'.indexOf(a.abc) - 'ABCN'.indexOf(b.abc) || b.valor12 - a.valor12);
        c.querySelector('#rLst').innerHTML = `<p class="mini">${vis.length} insumos${SC() ? '' : ` · valor sugerido ${plata(vis.reduce((s, x) => s + x.sugerido * (x.precio || 0), 0))}`}</p>` + tabla([{ t: 'Código', v: (x) => x.codigo }, { t: 'Descripción', v: (x) => x.descripcion },
          { t: 'ABC', html: true, v: (x) => abc(x.abc) }, { t: 'Stock', v: (x) => `${fmt(x.existencia, 3)} ${x.unidad}` }, { t: 'En pedido', v: (x) => (x.en_pedido ? fmt(x.en_pedido) : '') }, { t: 'Consumo/mes', v: (x) => fmt(x.mensual) },
          { t: 'Seguridad', v: (x) => fmt(x.ss) }, { t: 'Punto de pedido', v: (x) => fmt(x.rop) }, { t: 'Objetivo', v: (x) => fmt(x.objetivo) }, { t: 'Sugerido', html: true, v: (x) => (x.sugerido ? `<b>${fmt(x.sugerido)}</b>` : '') },
          { t: 'Cobertura', v: (x) => (x.cobertura == null ? '—' : fmt(x.cobertura, 0) + ' d') }], vis.slice(0, 500)); };
      pintar();
      const nuevoPar = () => { S.par = { plazo: c.querySelector('#rL').value, nivel: c.querySelector('#rN').value, ciclo: c.querySelector('#rC').value, ventana: c.querySelector('#rV').value }; S.A = null; redibujar(); };
      c.querySelector('#rRe').onclick = nuevoPar; c.querySelectorAll('#rN,#rV').forEach((x) => x.onchange = nuevoPar);
      c.querySelector('#rS').onchange = (e) => { f.repSolo = e.target.checked; pintar(); }; c.querySelector('#rA').onchange = (e) => { f.repClase = e.target.value; pintar(); };
      c.querySelector('#rCat').onchange = (e) => { f.cat = e.target.value; pintar(); }; c.querySelector('#rQ').oninput = (e) => { f.q = e.target.value; pintar(); };
      c.querySelector('#rCsv').onclick = () => csv('reposicion_panol', [{ t: 'Código', v: (x) => x.codigo }, { t: 'Descripción', v: (x) => x.descripcion }, { t: 'ABC', v: (x) => x.abc }, { t: 'Stock', v: (x) => x.existencia },
        { t: 'En pedido', v: (x) => x.en_pedido }, { t: 'Consumo mensual', v: (x) => x.mensual }, { t: 'Stock de seguridad', v: (x) => x.ss }, { t: 'Punto de pedido', v: (x) => x.rop }, { t: 'Objetivo', v: (x) => x.objetivo },
        { t: 'Sugerido', v: (x) => x.sugerido }, ...(SC() ? [] : [{ t: 'Precio', v: (x) => x.precio ?? '' }])], vis);
      const bp = c.querySelector('#rPed'); if (bp) bp.onclick = () => { const n = alBorrador(vis.filter((x) => x.sugerido > 0)); aviso(c.querySelector('#rM'), n ? 'ok' : 'error', n ? `${n} insumos pasaron a «Armar pedido».` : 'No hay sugeridos nuevos.'); };
    },
    // ---------------------------------------------------------------- 4 · Armar pedido
    async pedido(c, opera, redibujar) {
      const prov = (await api('GET', 'm/stock/proveedores')).proveedores; const A = S.A;
      const it = S.borrador;
      c.innerHTML = `<div class="tarjeta"><h2>Armar pedido de insumos</h2>
        <div class="fgrid"><div class="fcampo" data-todo="1"><label>Para la orden de trabajo</label><select id="pOr"><option value="">— sin orden (prioridad a mano) —</option></select>
            <small class="fayuda">Con una orden, PIM sugiere la prioridad: la de la orden o, si no tiene, el IRU o la categoría NFPA 99 de su equipo o instalación.</small></div>
          <div class="fcampo"><label>Prioridad</label><select id="pPr">${PRIO.map(([k, t]) => `<option value="${k}">${t} (banda ${BANDA[k]})</option>`).join('')}</select></div>
          <div class="fcampo" id="pMpC" style="display:none"><label>Motivo de otra prioridad <b class="req">*</b></label><input id="pMp" maxlength="300" placeholder="Por qué no se sigue la sugerida"></div>
          <div class="fcampo" data-todo="1"><div id="pSug" class="mini"></div></div>
          <div class="fcampo"><label>Se necesita para</label><input type="date" id="pNe"></div><div class="fcampo"><label>Destino</label><input id="pDe" placeholder="Ej.: Pañol central"></div>
          <div class="fcampo"><label>Proveedor sugerido</label><select id="pPv"><option value="">— sin proveedor —</option>${prov.map((p) => `<option value="${p.id}">${h(p.nombre)}</option>`).join('')}</select></div>
          <div class="fcampo" data-todo="1"><label>Motivo <b class="req">*</b></label><input id="pMo" placeholder="Ej.: Reposición mensual · insumos críticos"></div>
          <div class="fcampo" data-todo="1"><label>Observaciones</label><textarea id="pOb" rows="2"></textarea></div></div>
        <h3 class="sub-t">Renglones (${it.length})</h3><div id="pIt"></div>
        <div class="filtros"><div style="flex:1;min-width:220px"><label>Agregar insumo</label><select id="pAd"><option value="">— elegí —</option>${A.items.map((x) => `<option value="${x.id}">${h(x.codigo)} · ${h(x.descripcion)} (hay ${fmt(x.existencia, 3)} ${h(x.unidad)})</option>`).join('')}</select></div></div>
        <div class="acciones"><button class="b" id="pOk">Registrar el pedido</button><button class="b sec" id="pVac">Vaciar</button></div><div id="pM"></div><div id="pRes"></div></div>`;
      const pintar = () => { c.querySelector('#pIt').innerHTML = it.length ? tabla([{ t: 'Código', v: (x) => x.codigo }, { t: 'Descripción', v: (x) => x.descripcion },
          { t: 'Cantidad', html: true, v: (x) => `<input class="pCa" data-id="${x.id}" inputmode="decimal" value="${String(x.cantidad).replace('.', ',')}" style="width:90px"> ${h(x.unidad)}` },
          { t: 'Nota', html: true, v: (x) => `<input class="pNo" data-id="${x.id}" value="${h(x.nota)}" style="min-width:140px">` }, { t: '', html: true, v: (x) => `<button class="b sec pX" data-id="${x.id}" title="Quitar">✕</button>` }], it)
          : '<p class="mini">Sin renglones. Pasalos desde «Faltantes» o «Reposición», o agregalos acá abajo.</p>';
        c.querySelectorAll('.pCa').forEach((e) => e.oninput = () => { it.find((x) => x.id === +e.dataset.id).cantidad = numero(e.value); });
        c.querySelectorAll('.pNo').forEach((e) => e.oninput = () => { it.find((x) => x.id === +e.dataset.id).nota = e.value; });
        c.querySelectorAll('.pX').forEach((b) => b.onclick = () => { it.splice(it.findIndex((x) => x.id === +b.dataset.id), 1); pintar(); }); };
      pintar();
      c.querySelector('#pAd').onchange = (e) => { const x = A.items.find((y) => y.id === +e.target.value); if (x) alBorrador([{ ...x, sugerido: x.sugerido || 1 }]); e.target.value = ''; pintar(); };
      c.querySelector('#pVac').onclick = () => { it.splice(0); pintar(); };
      let sug = null; const prS = c.querySelector('#pPr');
      const otra = () => { c.querySelector('#pMpC').style.display = sug?.prioridad && prS.value !== sug.prioridad ? '' : 'none'; };
      prS.onchange = otra;
      ordenesSelect().then((l) => { c.querySelector('#pOr').insertAdjacentHTML('beforeend', l.map(([id, t]) => `<option value="${h(id)}">${h(t)}</option>`).join('')); }).catch(() => null);
      c.querySelector('#pOr').onchange = async (e) => { const v = e.target.value; const box = c.querySelector('#pSug'); sug = null;
        if (v) { try { sug = (await api('GET', 'm/stock/pedidos/sugerencia?orden=' + encodeURIComponent(v))).sugerencia; } catch (x) { box.textContent = x.message; } }
        if (sug?.prioridad) { prS.value = sug.prioridad; box.innerHTML = `Sugerida por PIM: <b>${h(PRIO.find((p) => p[0] === sug.prioridad)[1])}</b> ${etBanda(sug.letra)} · ${h(sug.fundamento)}${sug.activo_nombre ? ' · ' + h(sug.activo_nombre) : ''}`; }
        else if (v) box.textContent = 'La orden no tiene prioridad ni su activo IRU o categoría NFPA 99: elegila a mano.'; else box.textContent = '';
        otra(); };
      c.querySelector('#pOk').onclick = async () => {
        const m = c.querySelector('#pM');
        try { const r = await api('POST', 'm/stock/pedidos', { prioridad: prS.value, orden: c.querySelector('#pOr').value, motivo_prioridad: c.querySelector('#pMp').value, necesario: c.querySelector('#pNe').value, destino: c.querySelector('#pDe').value, proveedor: c.querySelector('#pPv').value,
            motivo: c.querySelector('#pMo').value, observaciones: c.querySelector('#pOb').value, lineas: it.map((x) => ({ insumo: x.id, cantidad: x.cantidad, nota: x.nota })) });
          it.splice(0); S.A = null; S.ultimo = r.pedido; pintar(); aviso(m, 'ok', `Pedido ${r.pedido.numero} registrado.`);
          c.querySelector('#pRes').innerHTML = `<div class="acciones"><button class="b sec" id="pImp">${icono('imprimir')} Imprimir ${h(r.pedido.numero)}</button></div>`;
          c.querySelector('#pImp').onclick = () => imprimirPedido(r.pedido);
          Nucleo.qr(enlace(r.pedido)).then((svg) => { c.querySelector('#pRes').insertAdjacentHTML('beforeend', `<div style="width:120px">${svg}</div>`); }).catch(() => null);
        } catch (e) { aviso(m, 'error', e.message); }
      };
    },
    // ---------------------------------------------------------------- 5 · Seguimiento (Solicitado / Recibido parcial / Recibido / Anulado)
    async seguimiento(c, opera) {
      const f = S.f;
      const P = (await api('GET', 'm/stock/pedidos?' + new URLSearchParams({ estado: f.segEst, q: f.segQ }))).pedidos;
      const cls = { Solicitado: 'azul', 'Recibido parcial': 'nar', Recibido: 'verde', Anulado: 'gris' };
      c.innerHTML = `<div class="tarjeta"><h2>Seguimiento de pedidos</h2><div class="filtros"><div class="chips">${[['', 'Todos'], ['Solicitado', 'Solicitados'], ['Recibido parcial', 'Recibidos parcial'], ['Recibido', 'Recibidos'], ['Anulado', 'Anulados']]
          .map(([k, t]) => `<button class="chip ${f.segEst === k ? 'activo' : ''}" data-e="${k}">${t}</button>`).join('')}</div>
          <div style="flex:1;min-width:180px"><label>Buscar</label><input id="sQ" type="search" value="${h(f.segQ)}" placeholder="Número, motivo o insumo"></div></div>
        ${tabla([{ t: 'Pedido', v: (p) => p.numero }, { t: 'Fecha', v: (p) => dmy(p.creado) }, { t: 'Estado', html: true, v: (p) => `<span class="et ${cls[p.estado]}">${h(p.estado)}</span>` },
          { t: 'Prioridad', html: true, v: (p) => `${etBanda(p.letra)} ${h(p.prioridad_texto || p.prioridad)}` }, { t: 'Orden', v: (p) => p.orden_numero || '' }, { t: 'Motivo', v: (p) => p.motivo || '' }, { t: 'Renglones', v: (p) => p.lineas.length }, { t: 'Proveedor', v: (p) => p.proveedor || '' }], P, (p) => verPedido(p, opera, () => V.seguimiento(c, opera)))}</div>`;
      c.querySelectorAll('.chip').forEach((b) => b.onclick = () => { f.segEst = b.dataset.e; V.seguimiento(c, opera); });
      if (S.abrir) { const num = S.abrir; S.abrir = null;
        const x = P.find((y) => y.numero === num) || (await api('GET', 'm/stock/pedidos?q=' + encodeURIComponent(num))).pedidos.find((y) => y.numero === num);
        if (x) verPedido(x, opera, () => V.seguimiento(c, opera)); else aviso(c.querySelector('.tarjeta'), 'error', `No se encontró el pedido ${num}.`); }
      c.querySelector('#sQ').onchange = (e) => { f.segQ = e.target.value; V.seguimiento(c, opera); };
    },
    // ---------------------------------------------------------------- 6 · Conteo cíclico (A cada 30 días, B 90, C 180)
    async conteo(c, opera) {
      const lote = S.f.lote || 15; const C = await api('GET', 'm/stock/conteo?' + new URLSearchParams({ ...S.par, lote }));
      const ajusta = puede('stock.editar');
      c.innerHTML = kpis([{ t: 'Exactitud de inventario', n: C.exactitud == null ? '—' : fmt(C.exactitud, 0) + ' %', sub: `conteos sin diferencia · 90 días (${C.contados_90})`, icono: 'ok', color: C.exactitud != null && C.exactitud < 90 ? '#e53935' : '#43a047' },
        { t: 'Pendientes clase A', n: C.pendientes.A, sub: `cada ${C.frecuencia.A} días`, icono: 'reloj', color: '#e53935' }, { t: 'Pendientes clase B', n: C.pendientes.B, sub: `cada ${C.frecuencia.B} días`, icono: 'reloj', color: '#fb8c00' },
        { t: 'Pendientes clase C', n: C.pendientes.C, sub: `cada ${C.frecuencia.C} días`, icono: 'reloj', color: '#1e88e5' }])
        + `<div class="tarjeta"><h2>Lote a contar (${C.lote.length} de ${C.total})</h2><p class="mini">Se cuenta un grupo chico por vez, más seguido los de clase A. Contá físicamente y cargá la cantidad. ${ajusta ? 'Si marcás «Ajustar el stock», las diferencias se registran como ajuste de inventario.' : 'El conteo no cambia el stock: las diferencias quedan para que el administrador las ajuste.'}</p>
          <div class="filtros"><div><label>Insumos por lote</label><select id="cLo">${[10, 15, 25, 40].map((n) => `<option ${lote === n ? 'selected' : ''}>${n}</option>`).join('')}</select></div></div>
          ${tabla([{ t: 'Código', v: (x) => x.codigo }, { t: 'Descripción', v: (x) => x.descripcion }, { t: 'Clase', html: true, v: (x) => abc(x.abc) }, { t: 'Último conteo', v: (x) => (x.ultimo ? dmy(x.ultimo) : 'nunca') },
            { t: 'Stock sistema', v: (x) => `${fmt(x.existencia, 3)} ${x.unidad}` }, { t: 'Contado', html: true, v: (x) => `<input class="cCo" data-id="${x.id}" data-s="${x.existencia}" inputmode="decimal" style="width:90px">` },
            { t: 'Diferencia', html: true, v: (x) => `<b class="cDi" data-id="${x.id}"></b>` }, { t: 'Nota', html: true, v: (x) => `<input class="cNo" data-id="${x.id}" style="min-width:120px">` }], C.lote)}
          <div class="acciones">${ajusta ? '<label class="fchk"><input type="checkbox" id="cAj"> Ajustar el stock con las diferencias</label>' : ''}<button class="b" id="cOk">Guardar el conteo</button></div><div id="cM"></div></div>
        <div class="tarjeta"><h2>Conteos recientes</h2>${tabla([{ t: 'Fecha', v: (r) => dmy(r.fecha) }, { t: 'Insumo', v: (r) => `${r.codigo} · ${r.descripcion}` }, { t: 'Sistema', v: (r) => fmt(r.sistema, 3) }, { t: 'Contado', v: (r) => fmt(r.contado, 3) },
          { t: 'Diferencia', html: true, v: (r) => `<b style="color:${+r.diferencia ? '#c62828' : '#2e7d32'}">${+r.diferencia > 0 ? '+' : ''}${fmt(r.diferencia, 3)}</b>` }, { t: 'Ajuste', v: (r) => r.ajuste || '' }, { t: 'Usuario', v: (r) => r.usuario || '' }], C.recientes.slice(0, 40))}</div>`;
      c.querySelector('#cLo').onchange = (e) => { S.f.lote = +e.target.value; V.conteo(c, opera); };
      c.querySelectorAll('.cCo').forEach((e) => e.oninput = () => { const n = numero(e.value), d = c.querySelector(`.cDi[data-id="${e.dataset.id}"]`);
        d.textContent = n == null || Number.isNaN(n) ? '' : (n - +e.dataset.s > 0 ? '+' : '') + fmt(n - +e.dataset.s, 3); d.style.color = n - +e.dataset.s ? '#c62828' : '#2e7d32'; });
      c.querySelector('#cOk').onclick = async () => {
        const ren = [...c.querySelectorAll('.cCo')].filter((e) => e.value.trim() !== '').map((e) => ({ insumo: +e.dataset.id, contado: numero(e.value), nota: c.querySelector(`.cNo[data-id="${e.dataset.id}"]`).value }));
        try { const r = await api('POST', 'm/stock/conteo', { renglones: ren, ajustar: !!c.querySelector('#cAj')?.checked });
          aviso(c.querySelector('#cM'), 'ok', `Conteo guardado: ${r.renglones.length} insumos, ${r.renglones.filter((x) => x.diferencia).length} con diferencia${r.ajustes.length ? ' · ajustes ' + r.ajustes.join(', ') : ''}.`);
          S.A = null; setTimeout(() => V.conteo(c, opera), 900);
        } catch (e) { aviso(c.querySelector('#cM'), 'error', e.message); }
      };
    },
  };

  function verFrenadas(fr) {
    if (!fr) return;
    panel('Órdenes frenadas por insumos', fr.insumos.length ? tabla([{ t: 'Orden', v: (t) => t.identifier?.[0]?.value || t.id }, { t: 'Trabajo', v: (t) => t.description || t.focus?.display || '' },
      { t: 'Empresa', v: (t) => t.owner?.display || '' }, { t: 'Motivo', v: (t) => t.statusReason?.text || t.businessStatus?.text || '' }, { t: 'Desde', v: (t) => fecha(t.lastModified || t.authoredOn) }], fr.insumos)
      : `<p class="mini">Ninguna de las ${fr.total} órdenes en espera menciona insumos, repuestos o compras en el motivo.</p>`);
  }
  async function verPedido(p, opera, volver) {
    try { p = (await api('GET', 'm/stock/pedidos/' + p.id)).pedido; } catch (e) { /* sin el detalle se muestra lo de la lista */ }
    const activo = p.estado === 'Solicitado' || p.estado === 'Recibido parcial';
    const el = panel(`${p.numero} · ${p.estado}`, `<dl><dt>Prioridad</dt><dd>${etBanda(p.letra)} ${h(p.prioridad_texto || p.prioridad)}${p.fundamento ? ` <small class="mini">sugerida por PIM: ${h(PRIO.find((x) => x[0] === p.prioridad_sugerida)?.[1] || '')} · ${h(p.fundamento)}</small>` : ''}${p.motivo_prioridad ? `<br><small>Otra prioridad porque: ${h(p.motivo_prioridad)}</small>` : ''}</dd>
        ${p.orden_numero ? `<dt>Orden de trabajo</dt><dd>${h(p.orden_numero)}${p.activo_nombre ? ' · ' + h(p.activo_nombre) : ''}</dd>` : ''}${p.enviado ? `<dt>Enviado</dt><dd>${dmy(p.enviado)} a ${h(p.enviado_a || '')}</dd>` : ''}<dt>Motivo</dt><dd>${h(p.motivo || '')}</dd>${p.destino ? `<dt>Destino</dt><dd>${h(p.destino)}</dd>` : ''}
        ${p.necesario ? `<dt>Se necesita para</dt><dd>${dmy(p.necesario)}</dd>` : ''}${p.proveedor ? `<dt>Proveedor</dt><dd>${h(p.proveedor)}</dd>` : ''}${p.observaciones ? `<dt>Observaciones</dt><dd>${h(p.observaciones)}</dd>` : ''}
        <dt>Pidió</dt><dd>${h(p.creado_por || '—')} · ${dmy(p.creado)}</dd></dl>
      ${p.seguimiento?.length ? `<h3 class="sub-t">Seguimiento</h3><ul class="segui">${p.seguimiento.map((e) => `<li><b>${h(e.paso)}</b> <span>${fecha(e.fecha.replace(' ', 'T'))}${e.quien ? ' · ' + h(e.quien) : ''}</span>${e.detalle ? `<div>${h(e.detalle)}</div>` : ''}</li>`).join('')}</ul>` : ''}
      ${tabla([{ t: 'Renglón', v: (l) => l.renglon }, { t: 'Código', v: (l) => l.codigo }, { t: 'Descripción', v: (l) => l.descripcion }, { t: 'Pedido', v: (l) => `${fmt(l.cantidad, 3)} ${l.unidad}` },
        { t: 'Recibido', html: true, v: (l) => (activo && opera ? `<input class="vRe" data-l="${l.id}" inputmode="decimal" value="${+l.recibido ? String(+l.recibido).replace('.', ',') : ''}" style="width:90px">` : fmt(l.recibido, 3)) }], p.lineas)}
      ${activo && opera ? `<div class="fgrid"><div class="fcampo"><label class="fchk"><input type="checkbox" id="vIng" checked> Ingresar al stock lo que llega</label></div>
          <div class="fcampo"><label>Remito o factura N.º</label><input id="vRem"></div><div class="fcampo"><label>Orden de compra N.º</label><input id="vOc"></div></div>
        <div class="acciones"><button class="b" id="vRec">Registrar lo recibido</button><button class="b sec" id="vComp">Recibido completo</button><button class="b sec" id="vAn">Anular</button></div>` : ''}
      <div class="qrp" style="display:flex;gap:12px;align-items:center;margin:10px 0"><div id="vQr" style="width:120px;height:120px;flex:0 0 120px"></div><small class="mini">${p.hoja_publica ? 'Código QR del pedido: abre una hoja de solo lectura con el estado y el seguimiento, sin usuario ni contraseña y sin precios (para el proveedor o quien recibe el papel).' : 'Código QR del pedido: abre esta ficha desde el papel o el celular (pide usuario).'}<br><a href="${h(enlace(p))}" target="_blank" rel="noopener">${h(enlace(p))}</a></small></div>
      <div class="acciones"><button class="b sec" id="vImp">${icono('imprimir')} Imprimir</button><button class="b sec" id="vDoc">${icono('bajar')} Nota de pedido (.docx)</button><button class="b sec" id="vXl">${icono('bajar')} Planilla (.xlsx)</button></div>
      ${opera ? `<h3 class="sub-t">Enviar por correo</h3><div class="filtros"><div style="flex:1;min-width:220px"><label>Para</label><input id="vPara" value="${h(p.proveedor_email || '')}" placeholder="correo del proveedor (separá varios con coma)"></div>
        <label class="fchk"><input type="checkbox" id="vPl" checked> Adjuntar la planilla .xlsx</label><div style="align-self:end"><button class="b sec" id="vEnv">${icono('avisos')} Enviar</button></div></div>` : ''}<div id="vM"></div>`);
    el.querySelector('#vImp').onclick = () => imprimirPedido(p);
    el.querySelector('#vDoc').onclick = async (e) => { const bt = e.currentTarget; bt.disabled = true; try { Nucleo.bajarB64(await api('GET', `m/stock/pedidos/${p.id}/docx`)); } catch (x) { aviso(el.querySelector('#vM'), 'error', x.message); } bt.disabled = false; };
    Nucleo.qr(enlace(p)).then((svg) => { const q = el.querySelector('#vQr'); if (q) q.innerHTML = svg; }).catch(() => null);
    el.querySelector('#vXl').onclick = async () => { try { const r = await api('GET', `m/stock/pedidos/${p.id}/planilla`); const a = document.createElement('a');
      a.href = 'data:' + r.tipo + ';base64,' + r.base64; a.download = r.nombre; document.body.appendChild(a); a.click(); a.remove(); } catch (e) { aviso(el.querySelector('#vM'), 'error', e.message); } };
    if (el.querySelector('#vEnv')) el.querySelector('#vEnv').onclick = async () => { const b = el.querySelector('#vEnv'); b.disabled = true;
      try { const r = await api('POST', `m/stock/pedidos/${p.id}/enviar`, { para: el.querySelector('#vPara').value, planilla: el.querySelector('#vPl').checked });
        aviso(el.querySelector('#vM'), r.sin_qr ? 'info' : 'ok', `Enviado a ${r.enviados} destinatario/s.${r.sin_qr ? ' Salió sin el código QR ni el enlace: cargá la «Dirección de la app» en Configuración › Correo y recuperación.' : ''}`); } catch (e) { aviso(el.querySelector('#vM'), 'error', e.message); } b.disabled = false; };
    const enviar = async (accion, extra = {}) => {
      try { const r = await api('POST', `m/stock/pedidos/${p.id}/estado`, { accion, ingresar: el.querySelector('#vIng')?.checked, remito: el.querySelector('#vRem')?.value, orden_compra: el.querySelector('#vOc')?.value,
          recibidos: [...el.querySelectorAll('.vRe')].filter((e) => e.value !== '').map((e) => ({ linea: +e.dataset.l, recibido: numero(e.value) })), ...extra });
        S.A = null; aviso(el.querySelector('#vM'), 'ok', `${p.numero}: ${r.pedido.estado}${r.ingreso ? ' · ingreso ' + r.ingreso.clave : ''}.`); setTimeout(() => { Nucleo.cerrar(); volver(); }, 1100);
      } catch (e) { aviso(el.querySelector('#vM'), 'error', e.message); }
    };
    if (el.querySelector('#vRec')) {
      el.querySelector('#vRec').onclick = () => enviar('recibir'); el.querySelector('#vComp').onclick = () => enviar('completo');
      el.querySelector('#vAn').onclick = () => { const m = window.prompt('Motivo de la anulación'); if (m) enviar('anular', { motivo: m }); };
    }
  }
  async function imprimirPedido(p) {
    const s = Nucleo.sesion; let qr = ''; try { qr = await Nucleo.qr(enlace(p)); } catch (x) { /* sin QR se imprime igual */ }
    imprimirDoc(`${await Nucleo.membrete()}<div style="display:flex;gap:16px;align-items:flex-start"><div style="flex:1"><h1>Pedido de insumos ${h(p.numero)}</h1><div>${h(s?.nodo?.nombre || '')} · impreso el ${fecha(new Date().toISOString())}</div></div>
        ${qr ? `<div style="width:110px;text-align:center;font-size:10px">${qr}<div>Escaneá para ver el pedido y su estado</div></div>` : ''}</div>
      <table><tr><th>Estado</th><td>${h(p.estado)}</td></tr><tr><th>Prioridad</th><td>${h(p.prioridad_texto || p.prioridad)} (banda ${h(p.letra || '')})${p.fundamento ? ' · sugerida por PIM: ' + h(p.fundamento) : ''}${p.motivo_prioridad ? ' · otra prioridad porque: ' + h(p.motivo_prioridad) : ''}</td></tr>
        ${p.orden_numero ? `<tr><th>Orden de trabajo</th><td>${h(p.orden_numero)}${p.activo_nombre ? ' · ' + h(p.activo_nombre) : ''}</td></tr>` : ''}<tr><th>Motivo</th><td>${h(p.motivo || '')}</td></tr><tr><th>Destino</th><td>${h(p.destino || '')}</td></tr>
        <tr><th>Se necesita para</th><td>${dmy(p.necesario)}</td></tr><tr><th>Proveedor sugerido</th><td>${h(p.proveedor || '')}</td></tr><tr><th>Observaciones</th><td>${h(p.observaciones || '')}</td></tr></table>
      <table><tr><th style="width:auto">#</th><th style="width:auto">Código</th><th style="width:auto">Descripción</th><th style="width:auto">Cantidad</th>${SC() ? '' : '<th style="width:auto">Precio ref.</th>'}<th style="width:auto">Recibido</th></tr>
        ${p.lineas.map((l) => `<tr><td>${l.renglon}</td><td>${h(l.codigo)}</td><td>${h(l.descripcion)}${l.nota ? ' · ' + h(l.nota) : ''}</td><td>${fmt(l.cantidad, 3)} ${h(l.unidad)}</td>${SC() ? '' : `<td>${l.precio != null ? plata(l.precio) : ''}</td>`}<td>${+l.recibido ? fmt(l.recibido, 3) : ''}</td></tr>`).join('')}</table>
      <div class="firmas"><div>Pidió</div><div>Autorizó</div><div>Recibió</div></div>`);
  }

  Nucleo.pestana({ id: 'panol_insumos', titulo: 'Pedir Insumos', orden: 27, cap: 'stock.ver', grupo: 'panol', icono: 'stock', desc: 'Faltantes, tendencias, reposición, pedidos y conteo', render: render(false) });
  Nucleo.pestana({ id: 'empr_insumos', titulo: 'Pedir Insumos', orden: 28, cap: 'stock.ver', grupo: 'mant', icono: 'stock', desc: 'Faltantes, tendencias y reposición (solo lectura)', render: render(true), sinCap: 'stock.mover' });

  // ================================================================== Reportes de Stock
  const RS = { tipo: 'graficos', f: { desde: hoy().slice(0, 8) + '01', hasta: hoy(), categoria: '', subcategoria: '', proveedor: '', q: '', orden: '' }, cot: '' };
  const TIPOS_RS = [['graficos', 'Gráficos'], ['bajo_minimo', 'Stock bajo mínimo'], ['ingresos', 'Ingresos del período'], ['egresos', 'Egresos del período'], ['categoria', 'Por categoría'], ['por_ot', 'Egresos por OT'], ['inventario', 'Inventario total']];
  Nucleo.pestana({ id: 'rpt_stock', titulo: 'Reportes de Stock', orden: 29, cap: 'stock.ver', grupo: 'panol', icono: 'reportes', desc: 'Seis reportes, gráficos, impresión y planilla', render: async function pintar(el) {
    await listas(LISTAS); const prov = (await api('GET', 'm/stock/proveedores')).proveedores; const f = RS.f;
    const cats = Nucleo.listas ? (await listas(['stock_categoria'])).stock_categoria.valores : [];
    const subs = (await listas(['stock_subcategoria'])).stock_subcategoria.valores.filter((v) => !f.categoria || v.padre_codigo === f.categoria || String(v.codigo).startsWith(f.categoria + '-'));
    el.innerHTML = `<div class="sab kfit"><div class="pest">${TIPOS_RS.map(([k, t]) => `<button data-t="${k}" class="${k === RS.tipo ? 'activo' : ''}">${t}</button>`).join('')}</div>
      <div class="tarjeta"><div class="filtros"><div><label>Desde</label><input type="date" id="rsD" value="${f.desde}"></div><div><label>Hasta</label><input type="date" id="rsH" value="${f.hasta}"></div>
        <div style="min-width:160px"><label>Categoría</label><select id="rsC"><option value="">Todas</option>${cats.map((v) => `<option value="${h(v.codigo)}" ${v.codigo === f.categoria ? 'selected' : ''}>${h(v.texto)}</option>`).join('')}</select></div>
        <div style="min-width:160px"><label>Subcategoría</label><select id="rsS"><option value="">Todas</option>${subs.map((v) => `<option value="${h(v.codigo)}" ${v.codigo === f.subcategoria ? 'selected' : ''}>${h(v.texto)}</option>`).join('')}</select></div>
        <div style="min-width:160px"><label>Proveedor</label><select id="rsP"><option value="">Todos</option>${prov.map((p) => `<option value="${p.id}" ${String(p.id) === String(f.proveedor) ? 'selected' : ''}>${h(p.nombre)}</option>`).join('')}</select></div>
        <div style="flex:1;min-width:150px"><label>Buscar</label><input id="rsQ" type="search" value="${h(f.q)}" placeholder="Código o descripción"></div>
        <div style="width:120px"><label>Cotización US$</label><input id="rsU" inputmode="decimal" value="${h(RS.cot)}" placeholder="Opcional"></div></div></div><div id="rsR"><p class="mini">Cargando…</p></div></div>`;
    el.querySelectorAll('.pest button').forEach((b) => b.onclick = () => { RS.tipo = b.dataset.t; pintar(el); });
    const leer = () => { Object.assign(f, { desde: el.querySelector('#rsD').value, hasta: el.querySelector('#rsH').value, categoria: el.querySelector('#rsC').value, subcategoria: el.querySelector('#rsS').value, proveedor: el.querySelector('#rsP').value, q: el.querySelector('#rsQ').value }); RS.cot = el.querySelector('#rsU').value; };
    el.querySelectorAll('#rsD,#rsH,#rsP,#rsQ,#rsU').forEach((x) => x.onchange = () => { leer(); cuerpo(); });
    el.querySelector('#rsC').onchange = () => { leer(); f.subcategoria = ''; pintar(el); }; el.querySelector('#rsS').onchange = () => { leer(); cuerpo(); };
    const usd = () => { const c = numero(RS.cot); return c > 0 ? c : null; };
    const $ = (v) => plata(v) + (usd() ? ` <small class="mini">US$ ${fmt(v / usd(), 2)}</small>` : '');
    const r = el.querySelector('#rsR');
    async function cuerpo() {
      const q = new URLSearchParams(Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '')));
      if (RS.tipo === 'graficos') {
        const G = await api('GET', 'm/stock/reportes/graficos?' + q); const K = G.kpis; const pl = (v) => plata(v).replace(',00', '');
        if (G.sin_costos) {   // 1.8.1: sin «datos.costos», los mismos gráficos en cantidades y sin los de dinero
          r.innerHTML = kpis([{ t: 'OTs con movimiento', n: K.ots, sub: 'órdenes con egresos', icono: 'ordenes', color: '#1e88e5' },
              { t: 'Insumo más usado', n: K.insumo_top ? K.insumo_top.codigo : '—', sub: K.insumo_top ? `${K.insumo_top.descripcion} · ${fmt(K.insumo_top.cantidad)} ${K.insumo_top.unidad}` : '', icono: 'estrella', color: '#8e24aa' },
              { t: 'Proveedor con más ingresos', n: K.proveedor_top ? K.proveedor_top.nombre : '—', sub: K.proveedor_top ? `${K.proveedor_top.ingresos} comprobantes` : '', icono: 'usuarios', color: '#00897b' }])
            + `<p class="mini">Tu perfil no ve costos: los gráficos van en cantidades.</p><div class="grid2 ggraf"><div class="tarjeta"><h2>Egresos por categoría (cantidad)</h2><div class="filtros"><div style="flex:1"><label>Solo la orden</label><input id="rsO" value="${h(f.orden)}" placeholder="Número de orden (opcional)"></div></div>
                ${grafico({ tipo: 'torta', etiquetas: G.egresos_categoria.map((x) => cat(x.categoria)), series: [{ n: 'Egresos', valores: G.egresos_categoria.map((x) => +x.cantidad) }] })}</div>
              <div class="tarjeta"><h2>Top insumos (cantidad egresada)</h2>${grafico({ tipo: 'barras', etiquetas: G.top_insumos.map((x) => `${x.codigo} · ${x.descripcion}`), series: [{ n: 'Cantidad', valores: G.top_insumos.map((x) => x.cantidad), color: '#8e24aa' }] })}</div>
              <div class="tarjeta"><h2>Insumos por categoría</h2>${grafico({ tipo: 'torta', etiquetas: G.stock_categoria.map((x) => cat(x.categoria)), series: [{ n: 'Insumos', valores: G.stock_categoria.map((x) => +x.insumos) }] })}</div></div>`;
          r.querySelector('#rsO').onchange = (e) => { f.orden = e.target.value.trim(); cuerpo(); };
          return;
        }
        r.innerHTML = kpis([{ t: 'Total ingresos', n: plata(K.ingresos), sub: usd() ? `US$ ${fmt(K.ingresos / usd(), 0)}` : `${dmy(G.desde)} – ${dmy(G.hasta)}`, icono: 'stock', color: '#43a047' },
            { t: 'Total egresos', n: plata(K.egresos), sub: usd() ? `US$ ${fmt(K.egresos / usd(), 0)}` : 'a precio del egreso', icono: 'stock', color: '#fb8c00' },
            { t: 'OTs con movimiento', n: K.ots, sub: 'órdenes con egresos', icono: 'ordenes', color: '#1e88e5' },
            { t: 'Insumo más usado', n: K.insumo_top ? K.insumo_top.codigo : '—', sub: K.insumo_top ? `${K.insumo_top.descripcion} · ${fmt(K.insumo_top.cantidad)} ${K.insumo_top.unidad}` : '', icono: 'estrella', color: '#8e24aa' },
            { t: 'Proveedor top', n: K.proveedor_top ? K.proveedor_top.nombre : '—', sub: K.proveedor_top ? plata(K.proveedor_top.importe) : '', icono: 'usuarios', color: '#00897b' }])
          + `<div class="grid2 ggraf"><div class="tarjeta"><h2>Egresos por categoría</h2><div class="filtros"><div style="flex:1"><label>Solo la orden</label><input id="rsO" value="${h(f.orden)}" placeholder="Número de orden (opcional)"></div></div>
              ${grafico({ tipo: 'torta', etiquetas: G.egresos_categoria.map((x) => cat(x.categoria)), series: [{ n: 'Egresos', valores: G.egresos_categoria.map((x) => x.importe) }], fmt: pl })}</div>
            <div class="tarjeta"><h2>Top 10 órdenes por costo</h2>${grafico({ tipo: 'barras', etiquetas: G.top_ot.map((x) => (x.orden_numero || x.orden) + (x.destino ? ' · ' + x.destino : '')), series: [{ n: 'Costo', valores: G.top_ot.map((x) => x.importe), color: '#fb8c00' }], fmt: pl })}</div>
            <div class="tarjeta"><h2>Ingresos y egresos por mes</h2>${grafico({ tipo: 'columnas', etiquetas: G.por_mes.map((x) => mesTxt(x.mes)), series: [{ n: 'Ingresos', valores: G.por_mes.map((x) => x.ingresos), color: '#43a047' }, { n: 'Egresos', valores: G.por_mes.map((x) => x.egresos), color: '#fb8c00' }], fmt: pl })}</div>
            <div class="tarjeta"><h2>Top proveedores</h2>${grafico({ tipo: 'barras', etiquetas: G.top_proveedores.map((x) => x.nombre), series: [{ n: 'Comprado', valores: G.top_proveedores.map((x) => x.importe), color: '#00897b' }], fmt: pl })}</div>
            <div class="tarjeta"><h2>Top insumos (cantidad egresada)</h2>${grafico({ tipo: 'barras', etiquetas: G.top_insumos.map((x) => `${x.codigo} · ${x.descripcion}`), series: [{ n: 'Cantidad', valores: G.top_insumos.map((x) => x.cantidad), color: '#8e24aa' }] })}</div>
            <div class="tarjeta"><h2>Stock por categoría (valor)</h2>${grafico({ tipo: 'torta', etiquetas: G.stock_categoria.map((x) => cat(x.categoria)), series: [{ n: 'Valor', valores: G.stock_categoria.map((x) => x.valor) }], fmt: pl })}</div></div>`;
        r.querySelector('#rsO').onchange = (e) => { f.orden = e.target.value.trim(); cuerpo(); };
        return;
      }
      const R = await api('GET', `m/stock/reportes/${RS.tipo}?` + q);
      const num = ['existencia', 'minimo', 'cantidad', 'falta', 'renglones', 'insumos', 'bajo_minimo'], din = ['precio', 'valor', 'importe', 'costo'];
      const cols = Object.entries(R.columnas).map(([k, t]) => ({ t, k, html: din.includes(k), v: (x) => (din.includes(k) ? (x[k] == null ? '—' : $(x[k])) : num.includes(k) ? fmt(x[k], 3)
        : ['fecha', 'primera', 'ultima'].includes(k) ? dmy(x[k]) : k === 'categoria' ? cat(x[k]) : k === 'subcategoria' ? textoLista('stock_subcategoria', x[k]) : k === 'origen' ? textoLista('stock_origen', x[k]) : k === 'motivo' ? textoLista('stock_motivo_egreso', x[k]) : (x[k] ?? '')) }));
      r.innerHTML = `<div class="tarjeta"><h2>${h(R.titulo)}${R.desde ? ` · ${dmy(R.desde)} – ${dmy(R.hasta)}` : ''}</h2><p class="mini">${R.totales.renglones} renglones${R.totales.valor != null ? ` · total ${$(R.totales.valor)}` : ''}</p>${tabla(cols, R.filas)}
        <div class="acciones"><button class="b sec" id="rsI">${icono('imprimir')} Imprimir</button>${puede('reportes.informe') ? `<button class="b sec" id="rsW" title="Informe en Word con membrete (lo habilita el administrador)">${icono('bajar')} Informe (.docx)</button>` : ''}<button class="b sec" id="rsX">${icono('bajar')} Planilla (CSV)</button></div></div>`;
      r.querySelector('#rsX').onclick = () => csv('stock_' + RS.tipo, Object.entries(R.columnas).map(([k, t]) => ({ t, v: (x) => x[k] ?? '' })), R.filas);
      const plano = (c, x) => String(c.html ? String(c.v(x)).replace(/<small[^>]*>.*?<\/small>/g, '').replace(/<[^>]+>/g, '') : c.v(x)).replace(/&nbsp;/g, ' ').trim();
      if (r.querySelector('#rsW')) r.querySelector('#rsW').onclick = async (e) => { const bt = e.currentTarget; bt.disabled = true;
        try { const cw = cols.slice(0, 10);
          await Nucleo.word({ titulo: R.titulo, subtitulo: `${Nucleo.sesion?.nodo?.nombre || ''}${R.desde ? ` · período ${dmy(R.desde)} a ${dmy(R.hasta)}` : ''} · emitido el ${fecha(new Date().toISOString())}`,
            bloques: [{ tipo: 'nota', numero: '', iniciador: 'Pañol', extracto: R.titulo }, { tipo: 'kpis', items: [{ t: 'Renglones', v: String(R.totales.renglones) }, ...(R.totales.valor != null ? [{ t: 'Total', v: plata(R.totales.valor), s: usd() ? `US$ ${fmt(R.totales.valor / usd(), 2)}` : '' }] : [])] },
              R.filas.length ? { tipo: 'tabla', cab: cw.map((c) => c.t), filas: R.filas.slice(0, 500).map((x) => cw.map((c) => plano(c, x))) } : { tipo: 'p', texto: 'Sin renglones con esos filtros.' },
              { tipo: 'h2', texto: 'Observaciones' }, { tipo: 'tabla', filas: [['\n\n\n']] }, { tipo: 'firmas', items: ['Encargado del pañol', 'Responsable técnico'] }] }, `informe_stock_${RS.tipo}`); } catch (x) { window.alert(x.message); } bt.disabled = false; };
      r.querySelector('#rsI').onclick = async () => imprimirDoc(`${await Nucleo.membrete()}<h1>${h(R.titulo)}</h1><div>${h(Nucleo.sesion?.nodo?.nombre || '')}${R.desde ? ` · ${dmy(R.desde)} – ${dmy(R.hasta)}` : ''} · impreso el ${fecha(new Date().toISOString())}</div>
        <table><tr>${cols.map((c) => `<th style="width:auto">${h(c.t)}</th>`).join('')}</tr>${R.filas.map((x) => `<tr>${cols.map((c) => `<td>${c.html ? c.v(x) : h(c.v(x))}</td>`).join('')}</tr>`).join('')}</table>
        <p><b>Total:</b> ${R.totales.renglones} renglones${R.totales.valor != null ? ` · ${plata(R.totales.valor)}${usd() ? ` (US$ ${fmt(R.totales.valor / usd(), 2)} a ${RS.cot})` : ''}` : ''}</p>`);
    }
    await cuerpo();
  } });

  // ================================================================== Imprimir Orden de pañol (vale de egreso por orden, con firmas)
  Nucleo.pestana({ id: 'panol_imprimir', titulo: 'Imprimir Orden', orden: 30, cap: 'stock.ver', grupo: 'panol', icono: 'imprimir', desc: 'Vale del pañol por orden de trabajo, con firmas', render: async (el) => {
    const desde = new Date(Date.now() - 180 * 864e5).toISOString().slice(0, 10);
    const m = (await api('GET', `m/stock/movimientos?tipo=egreso&desde=${desde}`)).movimientos.filter((x) => x.orden);
    const g = {}; m.forEach((x) => { (g[x.orden] = g[x.orden] || { orden: x.orden, numero: x.orden_numero, destino: x.destino_nombre, fecha: x.fecha, solicitante: x.solicitante, lineas: [] }).lineas.push(x); });
    const L = Object.values(g).sort((a, b) => (a.fecha < b.fecha ? 1 : -1));
    el.innerHTML = `<div class="sab kfit"><div class="tarjeta"><h2>Imprimir orden de pañol</h2><p class="mini">Órdenes con egresos del pañol en los últimos 180 días. Tocá una para ver e imprimir el vale (código, descripción, cantidad, stock disponible y firmas).</p>
      <div class="filtros"><div style="flex:1;min-width:200px"><label>Buscar</label><input id="ioQ" type="search" placeholder="Número de orden, servicio o insumo"></div></div><div id="ioL"></div></div></div>`;
    const pintar = () => { const t = el.querySelector('#ioQ').value.trim().toLowerCase();
      el.querySelector('#ioL').innerHTML = tabla([{ t: 'Orden', v: (o) => o.numero || o.orden }, { t: 'Último egreso', v: (o) => dmy(o.fecha) }, { t: 'Servicio', v: (o) => o.destino || '' }, { t: 'Retiró', v: (o) => o.solicitante || '' },
        { t: 'Renglones', v: (o) => o.lineas.length }], L.filter((o) => !t || `${o.numero} ${o.destino} ${o.lineas.map((l) => l.codigo + ' ' + l.descripcion).join(' ')}`.toLowerCase().includes(t)), (o) => vale(o)); };
    el.querySelector('#ioQ').oninput = pintar; pintar();
    async function vale(o) {
      let T = null; try { T = (await pim('GET', 'Task/' + o.orden)).cuerpo; } catch (e) { /* la orden puede no estar en este nodo */ }
      const ins = (await api('GET', 'm/stock/insumos')).insumos; const ex = Object.fromEntries(ins.map((i) => [i.codigo, i.existencia]));
      const f = (t, v) => `<tr><th>${t}</th><td>${v || '&nbsp;'}</td></tr>`;
      const doc = `<h1>Orden de pañol · ${h(o.numero || o.orden)}</h1><div>${h(Nucleo.sesion?.nodo?.nombre || '')} · impresa el ${fecha(new Date().toISOString())}</div>
        <table>${f('N.º de orden', h(o.numero || ''))}${f('Servicio', h(o.destino || T?.location?.display || ''))}${f('Solicitante', h(T?.requester?.display || o.solicitante || ''))}${f('Empresa asignada', h(T?.owner?.display || ''))}
          ${f('Fecha de inicio', T?.executionPeriod?.start ? fecha(T.executionPeriod.start) : '')}${f('Tarea', h(T?.description || T?.focus?.display || ''))}</table>
        <table><tr><th style="width:auto">Comprobante</th><th style="width:auto">Fecha</th><th style="width:auto">Código</th><th style="width:auto">Descripción</th><th style="width:auto">Cantidad</th><th style="width:auto">Stock disp.</th></tr>
          ${o.lineas.map((l) => `<tr><td>${h(l.clave)}</td><td>${dmy(l.fecha)}</td><td>${h(l.codigo)}</td><td>${h(l.descripcion)}</td><td>${fmt(l.cantidad, 3)} ${h(l.unidad)}</td><td>${fmt(ex[l.codigo], 3)}</td></tr>`).join('')}</table>
        <div class="firmas"><div>Entregado</div><div>Recibido</div><div>Conformidad del Servicio</div><div>Auditoría de Mantenimiento</div></div>`;
      const p = panel('Orden de pañol ' + (o.numero || ''), `<div style="font-size:13px">${doc}</div><div class="acciones"><button class="b" id="ioI">${icono('imprimir')} Imprimir</button></div>`);
      p.querySelector('#ioI').onclick = () => imprimirDoc(doc);
    }
  } });
})();


// ====================================================================== 1.5.0 · Previsión de compras
// Como «Previsión de compras» del sistema anterior: qué comprar el mes que viene y en el trimestre, y cómo repartirlo entre el corto plazo
// (caja chica), las compras planificadas y lo que excede el presupuesto. El cálculo es del servidor (m/stock/compras/plan).
(() => {
  const { h, api, puede, panel, aviso, icono, csv } = Nucleo;
  const E = { j: null, hor: 'mes', filtro: 'caja', busca: '', cat: '', par: null };
  const MES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'], MESL = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
  const CLASE = { suave: 'Regular', erratica: 'Errática', intermitente: 'Intermitente', irregular: 'Irregular', sin_consumo: 'Sin consumo' };
  const ALC = { plan: 'Compras planificadas (con refuerzo y anticipo)', caja: 'Corto plazo (caja chica)', todo: 'Todo lo necesario y lo sugerido', exp: 'Lo que excede el presupuesto' };
  const num = (v, d) => { if (v == null || !isFinite(v)) return '–'; d = d != null ? d : (Math.round(v) === v ? 0 : 1); return Number(v).toLocaleString('es-AR', { minimumFractionDigits: d, maximumFractionDigits: d }); };
  const pesos = (v) => (v == null || !isFinite(v) ? '–' : '$ ' + num(Math.round(v)));
  const corto = (v) => { const a = Math.abs(v); return a >= 1e6 ? num(v / 1e6, 1) + ' M' : a >= 1e4 ? num(v / 1e3, 0) + ' k' : num(v); };
  const pct = (v, d) => (v == null ? '–' : num(100 * v, d == null ? 0 : d) + ' %');
  const mesTxt = (ym) => (ym ? MES[+ym.slice(5, 7) - 1] + '-' + ym.slice(2, 4) : '');
  const uPlan = (i, k) => (i.plan[k] || 0) + (i.ref[k] || 0) + (i.ant[k] || 0);   // planificada = necesario + refuerzo + anticipo
  const ks = () => (E.hor === 'tri' ? [0, 1, 2] : [0]), suma = (f) => ks().reduce((a, k) => a + f(k), 0);
  const css = () => { if (document.getElementById('cp-css')) return; const st = document.createElement('style'); st.id = 'cp-css';
    st.textContent = '.cpcab{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:10px}.cpcab h2{margin:0 auto 0 0;font-size:16px;color:var(--az)}.cpcab .subp{margin:0}'
      + '.cppar{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin-bottom:12px}.cppar>div{flex:1 1 170px;min-width:0}.cppar label{display:block;font-size:11.5px;font-weight:700;color:#52647b;margin-bottom:3px}.cppar input,.cppar select{width:100%}.cppar small{display:block;font-size:11px;color:#64748b;margin-top:2px;min-height:14px}'
      + '.cpnota{font-size:12.5px;background:#eef5ff;border:1px solid #cfe0f5;border-radius:10px;padding:8px 10px;margin-bottom:12px;color:#1e3a5f}.cpnota.ama{background:#fff8e1;border-color:#ffe0a3;color:#6d4c00}'
      + '.cpks{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:10px;margin-bottom:12px}.cpk{background:#fff;border:1px solid var(--borde);border-left:4px solid var(--az3,#4f9dff);border-radius:12px;padding:10px 12px;min-width:0}'
      + '.cpk.verde{border-left-color:#43a047}.cpk.ambar{border-left-color:#fb8c00}.cpk.rojo{border-left-color:#e53935}.cpk .l{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.03em;color:#52647b}.cpk .v{font-size:20px;font-weight:800;color:var(--az);margin:2px 0}.cpk .s{font-size:11.5px;color:#64748b;line-height:1.3}'
      + '.cpbar{height:5px;border-radius:4px;background:#e8eef6;margin-top:6px;overflow:hidden}.cpbar i{display:block;height:100%;background:linear-gradient(90deg,#4f9dff,var(--az,#1c5fa8))}'
      + '.cpgr{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));gap:12px;margin-bottom:12px}.cpgr .tarjeta{margin:0}.cpgr h3{margin:0;font-size:13.5px;color:var(--az)}.cpgr .s{font-size:11.5px;color:#64748b;margin:2px 0 6px}.cpgr svg{width:100%;height:auto;display:block}'
      + '.cpley{display:flex;flex-wrap:wrap;gap:10px;font-size:11.5px;margin-top:4px}'
      + '.cptb{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:8px}.cptb .subp{margin:0}.cptb input,.cptb select{flex:1 1 160px;max-width:260px}.cptb span{margin-left:auto;font-size:12px;color:#64748b}'
      + '.cpt{width:100%;border-collapse:collapse;font-size:12.5px}.cpt th{position:sticky;top:0;background:#f2f6fb;text-align:left;padding:6px 8px;font-size:11.5px;color:#52647b;border-bottom:1px solid var(--borde);white-space:nowrap}.cpt td{text-align:left;padding:6px 8px;border-bottom:1px solid #eef2f7;vertical-align:top}'
      + '.cpt td.n,.cpt th.n{text-align:right;white-space:nowrap}.cpt tbody tr{cursor:pointer}.cpt tbody tr:hover,.cpt tbody tr:focus{background:#f5f9ff;outline:none}.cpt small{color:#64748b}'
      + '.cpch{display:inline-block;font-size:10.5px;font-weight:700;border-radius:8px;padding:1px 6px;margin:2px 4px 0 0;background:#e8eef6;color:#3d4f66}.cpch.cr{background:#fde2e1;color:#b3261e}.cpch.up{background:#fff1d6;color:#9a5b00}.cpch.dn{background:#dff3e4;color:#1e7b3a}'
      + '.cpacu{display:inline-block;width:70px;height:6px;border-radius:4px;background:#e8eef6;overflow:hidden}.cpacu i{display:block;height:100%;background:#4f9dff}'
      + '.cpdl{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:8px;margin-top:10px;font-size:12px;color:#64748b}.cpdl b{color:#1b2a3d;font-size:13px}'
      + '.cpop{display:block;margin:4px 0;font-size:13px}.cpdet{margin-top:12px;font-size:12.5px}.cpdet summary{cursor:pointer;font-weight:700;color:var(--az)}.cpdet li{margin:5px 0;line-height:1.4}'
      + '@media (max-width:760px){.cpt .opt{display:none}.cptb input,.cptb select{max-width:none}}';
    document.head.appendChild(st); };
  // ───────────── gráficos (SVG) ─────────────
  const T = (x, y, t, a = '') => `<text x="${x}" y="${y}" font-size="10.5" fill="#64748b" ${a}>${h(t)}</text>`;
  const histograma = (mc, pres, corte) => { const c = (mc.hist || {}).conteos || [], w = (mc.hist || {}).ancho || 1, n = c.length; if (!n) return '<p class="mini">Sin simulación.</p>';
    const W = 420, H = 190, L = 8, R = 8, Tp = 10, B = 24, pw = W - L - R, ph = H - Tp - B, bw = pw / n, mx = Math.max(...c), tot = c.reduce((a, b) => a + b, 0), X = (v) => L + Math.min(1, v / (w * n)) * pw;
    let o = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Distribución del gasto necesario">`;
    c.forEach((k, i) => { const hh = mx ? k / mx * ph : 0; o += `<rect x="${(L + i * bw + 0.5).toFixed(1)}" y="${(Tp + ph - hh).toFixed(1)}" width="${Math.max(1, bw - 1).toFixed(1)}" height="${hh.toFixed(1)}" rx="2" fill="${(i + 1) * w > pres ? '#ef9a9a' : '#64b5f6'}"><title>${pesos(i * w)} a ${pesos((i + 1) * w)}: ${num(100 * k / (tot || 1), 1)} % de las simulaciones</title></rect>`; });
    o += `<line x1="${L}" x2="${W - R}" y1="${Tp + ph}" y2="${Tp + ph}" stroke="#cbd5e1"/>`;
    [[mc.p50, '#0d47a1', '4 3', 1.4], [mc.p80, '#6a1b9a', '4 3', 1.4], [corte, '#ef6c00', '4 3', 1.4], [pres, '#c62828', '', 2]].forEach(([v, col, da, sw]) => { if (v != null) o += `<line x1="${X(v).toFixed(1)}" x2="${X(v).toFixed(1)}" y1="${Tp - 4}" y2="${Tp + ph}" stroke="${col}" stroke-width="${sw}" stroke-dasharray="${da}"/>`; });
    for (let k = 0; k <= 4; k++) o += T(L + pw * k / 4, H - 7, corto(w * n * k / 4), `text-anchor="${k === 0 ? 'start' : k === 4 ? 'end' : 'middle'}"`);
    return o + `</svg><div class="cpley"><span style="color:#0d47a1">┆ P50 ${corto(mc.p50)}</span><span style="color:#6a1b9a">┆ P80 ${corto(mc.p80)}</span><span style="color:#ef6c00">┆ Corto plazo ${corto(corte)}</span><span style="color:#c62828">│ Presupuesto ${corto(pres)}</span></div>`; };
  const ejeY = (mx, Y, L, W, R, f) => [0, 1, 2, 3].map((k) => { const v = mx * k / 3; return `<line x1="${L}" x2="${W - R}" y1="${Y(v).toFixed(1)}" y2="${Y(v).toFixed(1)}" stroke="#e8eef6"/>` + T(L - 5, Y(v) + 3.5, f(v), 'text-anchor="end"'); }).join('');
  const barrasBanda = (filas, media, ic) => { const n = filas.length; if (!n) return '<p class="mini">Sin datos.</p>';
    const W = 420, H = 190, L = 44, R = 8, Tp = 10, B = 24, pw = W - L - R, ph = H - Tp - B, bw = pw / n, mx = Math.max(ic[1], ...filas.map((f) => f[1]), 1) * 1.08, Y = (v) => Tp + ph - v / mx * ph;
    let o = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Consumo mensual valorizado">` + ejeY(mx, Y, L, W, R, corto);
    o += `<rect x="${L}" y="${Y(ic[1]).toFixed(1)}" width="${pw}" height="${Math.max(1, Y(ic[0]) - Y(ic[1])).toFixed(1)}" fill="#1565c0" opacity=".09"/><line x1="${L}" x2="${W - R}" y1="${Y(media).toFixed(1)}" y2="${Y(media).toFixed(1)}" stroke="#1565c0" stroke-dasharray="5 4"/>`;
    const cada = Math.ceil(n / 12);
    filas.forEach((f, i) => { o += `<rect x="${(L + i * bw + bw * 0.18).toFixed(1)}" y="${Y(f[1]).toFixed(1)}" width="${(bw * 0.64).toFixed(1)}" height="${(Y(0) - Y(f[1])).toFixed(1)}" rx="3" fill="#1e88e5" opacity=".85"><title>${mesTxt(f[0])}: ${pesos(f[1])}</title></rect>` + (i % cada === 0 ? T(L + i * bw + bw / 2, H - 7, mesTxt(f[0]), 'text-anchor="middle"') : ''); });
    return o + '</svg>'; };
  const calibracion = (c) => { const P = c.por_mes || []; if (!P.length) return '<p class="mini">Hace falta más historia (4 meses completos o más) para medir el acierto.</p>';
    const W = 420, H = 190, L = 34, R = 8, Tp = 10, B = 24, pw = W - L - R, ph = H - Tp - B, bw = pw / P.length, Y = (v) => Tp + ph - v * ph;
    let o = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Calibración">` + [0, 0.5, 1].map((v) => `<line x1="${L}" x2="${W - R}" y1="${Y(v)}" y2="${Y(v)}" stroke="#e8eef6"/>` + T(L - 5, Y(v) + 3.5, num(v * 100) + '%', 'text-anchor="end"')).join('');
    o += `<line x1="${L}" x2="${W - R}" y1="${Y(c.nivel).toFixed(1)}" y2="${Y(c.nivel).toFixed(1)}" stroke="#c62828" stroke-dasharray="5 4"/>` + T(W - R, Y(c.nivel) - 4, 'pedido ' + num(c.nivel * 100) + ' %', 'text-anchor="end" fill="#c62828" font-weight="600"').replace('fill="#64748b" ', '');
    P.forEach((m, i) => { o += `<rect x="${(L + i * bw + bw * 0.22).toFixed(1)}" y="${Y(m.cobertura || 0).toFixed(1)}" width="${(bw * 0.56).toFixed(1)}" height="${(Y(0) - Y(m.cobertura || 0)).toFixed(1)}" rx="3" fill="#2e7d32" opacity=".8"><title>${mesTxt(m.mes)}: ${pct(m.cobertura, 1)} dentro del cuantil · ${num(m.pruebas)} insumos · gasto previsto ${corto(m.gasto_prev)}, real ${corto(m.gasto_real)}</title></rect>` + T(L + i * bw + bw / 2, H - 7, mesTxt(m.mes), 'text-anchor="middle"'); });
    return o + '</svg>'; };
  const trimestre = (T3, tope, meses, plan) => { const M = T3.meses, pres = tope + plan, W = 420, H = 190, L = 44, R = 8, Tp = 10, B = 24, pw = W - L - R, ph = H - Tp - B, bw = pw / 3, mx = Math.max(pres, ...M.map((m) => m.necesario + m.refuerzo + m.anticipo), 1) * 1.1, Y = (v) => Tp + ph - v / mx * ph;
    let o = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Trimestre">` + ejeY(mx, Y, L, W, R, corto);
    M.forEach((m, i) => { const x = L + i * bw + bw * 0.22, w = bw * 0.56, pl = m.planificada || 0, r = (y0, y1, col) => `<rect x="${x.toFixed(1)}" y="${Y(y1).toFixed(1)}" width="${w.toFixed(1)}" height="${Math.max(0, Y(y0) - Y(y1)).toFixed(1)}" fill="${col}" rx="2"/>`;
      o += `<g><title>${mesTxt(meses[i])}: corto plazo ${pesos(m.caja)} · planificadas ${pesos(pl)} (refuerzo ${pesos(m.refuerzo)}, anticipo ${pesos(m.anticipo)}) · excede ${pesos(m.expediente)} · saldo ${pesos(m.libre_plan)}</title>` + r(0, m.caja, '#1e88e5') + r(m.caja, m.caja + pl, '#26a69a') + r(m.caja + pl, m.caja + pl + m.expediente, '#ffb74d') + '</g>' + T(x + w / 2, H - 7, mesTxt(meses[i]), 'text-anchor="middle"'); });
    o += `<line x1="${L}" x2="${W - R}" y1="${Y(tope).toFixed(1)}" y2="${Y(tope).toFixed(1)}" stroke="#c62828" stroke-width="1.6"/>` + (plan ? `<line x1="${L}" x2="${W - R}" y1="${Y(pres).toFixed(1)}" y2="${Y(pres).toFixed(1)}" stroke="#00695c" stroke-width="1.6" stroke-dasharray="5 3"/>` : '');
    return o + `</svg><div class="cpley"><span style="color:#1e88e5">■ Corto plazo</span><span style="color:#26a69a">■ Planificadas</span><span style="color:#ef8f00">■ Excede</span><span style="color:#c62828">— corto plazo ${corto(tope)}</span><span style="color:#00695c">┄ presupuesto ${corto(pres)}</span></div>`; };
  const abanico = (d) => { const n = d.serie.length, xs = d.meses.concat(d.futuro.map((q) => q.mes)), N = xs.length, fut = d.futuro.map((q, k) => { const a = k ? d.futuro[k - 1] : { p50: 0, p80: 0, p95: 0 }; return { p50: q.p50 - a.p50, p80: q.p80 - a.p80, p95: q.p95 - a.p95 }; });
    const W = 620, H = 200, L = 34, R = 8, Tp = 10, B = 24, pw = W - L - R, ph = H - Tp - B, bw = pw / N, mx = Math.max(1, ...d.serie, ...fut.map((q) => q.p95), d.minimo || 0) * 1.1, Y = (v) => Tp + ph - v / mx * ph, cada = Math.ceil(N / 14);
    let o = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Consumo del insumo y pronóstico" style="width:100%;height:auto">` + ejeY(mx, Y, L, W, R, (v) => num(v, v < 10 ? 1 : 0));
    d.serie.forEach((v, i) => { o += `<rect x="${(L + i * bw + bw * 0.2).toFixed(1)}" y="${Y(v).toFixed(1)}" width="${(bw * 0.6).toFixed(1)}" height="${(Y(0) - Y(v)).toFixed(1)}" rx="3" fill="#1e88e5"><title>${mesTxt(d.meses[i])}: ${num(v)}</title></rect>`; });
    fut.forEach((q, k) => { const x = L + (n + k) * bw + bw * 0.2, w = bw * 0.6; o += `<rect x="${x.toFixed(1)}" y="${Y(q.p95).toFixed(1)}" width="${w.toFixed(1)}" height="${(Y(0) - Y(q.p95)).toFixed(1)}" rx="3" fill="#ffb74d" opacity=".35"/><rect x="${x.toFixed(1)}" y="${Y(q.p80).toFixed(1)}" width="${w.toFixed(1)}" height="${(Y(0) - Y(q.p80)).toFixed(1)}" rx="3" fill="#fb8c00" opacity=".55"/><line x1="${x.toFixed(1)}" x2="${(x + w).toFixed(1)}" y1="${Y(q.p50).toFixed(1)}" y2="${Y(q.p50).toFixed(1)}" stroke="#6d2a00" stroke-width="2"/>`; });
    if (d.minimo != null) o += `<line x1="${L}" x2="${W - R}" y1="${Y(d.minimo).toFixed(1)}" y2="${Y(d.minimo).toFixed(1)}" stroke="#c62828" stroke-dasharray="4 3"/>`;
    xs.forEach((m, i) => { if (i % cada === 0 || i >= n) o += T(L + i * bw + bw / 2, H - 7, mesTxt(m), 'text-anchor="middle"'); });
    return '<p class="mini" style="margin:8px 0 2px">Azul: consumo real por mes. Naranja: lo que puede consumirse cada mes que viene (mediana en línea, 80 % y 95 % en barras). Línea roja: mínimo.</p>' + o + '</svg>'; };
  // ───────────── datos y armado ─────────────
  const leerPar = (el) => { const v = (id) => el.querySelector(id).value, inf = v('#cpInf'); return { nivel: +v('#cpNivel'), inflacion: inf === '' ? '' : +String(inf).replace(',', '.') / 100, tope: +v('#cpTope'), plan: +v('#cpPlan') }; };
  const cargar = async (el, par) => { const cu = el.querySelector('#cpCu'); cu.innerHTML = '<p class="mini">Calculando la previsión…</p>';
    try { const q = new URLSearchParams(); Object.entries(par || {}).forEach(([k, v]) => { if (v !== '' && v != null && isFinite(v)) q.set(k, v); });
      E.j = await api('GET', 'm/stock/compras/plan' + (q.toString() ? '?' + q : '')); const P = E.j.parametros; E.par = { nivel: P.nivel, inflacion: P.inflacion, tope: P.tope, plan: P.plan };
      el.querySelector('#cpNivel').value = String(P.nivel); el.querySelector('#cpInf').value = String(Math.round(P.inflacion * 1000) / 10); el.querySelector('#cpTope').value = P.tope; el.querySelector('#cpPlan').value = P.plan;
      const ii = E.j.inflacion_interna || {}; el.querySelector('#cpInfN').textContent = ii.tasa != null ? `Con los ingresos del pañol: ${num(ii.tasa * 100, 1)} % mensual (${ii.pares} pares de precios).` : 'Pocos precios repetidos para estimarla acá.';
      el.querySelector('#cpPlanN').textContent = `Presupuesto: ${pesos(P.tope + P.plan)} por mes.`; pintar(el);
    } catch (e) { aviso(cu, 'mal', e.message || 'No se pudo calcular la previsión'); } };
  const kpi = (l, v, s, cl, frac) => `<div class="cpk ${cl || ''}"><div class="l">${h(l)}</div><div class="v">${v}</div><div class="s">${h(s)}</div>${frac != null ? `<div class="cpbar"><i style="width:${Math.min(100, Math.round(frac * 100))}%"></i></div>` : ''}</div>`;
  const visibles = () => { const b = E.busca.trim().toLowerCase(); return E.j.items.filter((i) => { const cj = suma((k) => i.caja[k]), ex = suma((k) => i.exp[k]), nec = suma((k) => i.nec[k]), pl = suma((k) => uPlan(i, k));
    if (E.filtro === 'caja' && !cj) return false; if (E.filtro === 'plan' && !pl) return false; if (E.filtro === 'exp' && !ex) return false; if (E.filtro === 'todo' && !nec && !pl) return false; if (E.filtro === 'riesgo' && !(i.pfalta > 0.2)) return false;
    if (E.cat && i.cat !== E.cat) return false; return !b || (i.codigo + ' ' + i.desc).toLowerCase().includes(b); }); };
  function pintar(el) { const j = E.j, cu = el.querySelector('#cpCu'), P = j.parametros, tri = E.hor === 'tri', R = tri ? j.trimestral : j.mensual, MC = tri ? j.montecarlo.trimestre : j.montecarlo.mes, tope = tri ? P.tope * 3 : P.tope;
    const plan = P.plan || 0, topeP = tri ? plan * 3 : R.tope_plan, pres = tope + (tri ? plan * 3 : plan), per = tri ? mesTxt(P.meses_plan[0]) + ' a ' + mesTxt(P.meses_plan[2]) : mesTxt(P.meses_plan[0]), I = j.inferencia, C = j.calibracion, H = P.historia;
    const cob = C.cobertura, okCal = cob != null && Math.abs(cob - P.nivel) <= 0.07, nComprar = j.items.filter((i) => suma((k) => i.nec[k]) > 0).length;
    if (!H.meses) { cu.innerHTML = '<div class="cpnota ama">Todavía no hay un mes completo de movimientos del pañol: la previsión necesita al menos un mes cerrado de entregas.</div>'; return; }
    cu.innerHTML = `<div class="cpnota ${H.meses < 12 ? 'ama' : ''}"><b>Base de cálculo:</b> ${H.meses} ${H.meses === 1 ? 'mes completo' : 'meses completos'} de entregas del pañol (${mesTxt(H.desde)} a ${mesTxt(H.hasta)}), existencia de hoy más lo que está en pedido, y precio del insumo × inflación. ${H.meses < 12 ? 'Con menos de un año de historia no se puede medir la estacionalidad y los intervalos son anchos; la calibración muestra cuánto acertó el método con los datos reales.' : ''}</div>
      <div class="cpks">${kpi(`Necesario al ${num(P.nivel * 100)} % · ${per}`, pesos(R.necesario), `${num(nComprar)} insumos a comprar${tri ? ' en 3 meses' : ''}`, '')
        + kpi('Corto plazo (caja chica)', pesos(R.caja), `de ${pesos(tope)} · libre ${pesos(tope - R.caja)}`, tope && R.caja / tope > 0.95 ? 'ambar' : 'verde', tope ? R.caja / tope : 0)
        + kpi('Compras planificadas', pesos(R.planificada), `de ${pesos(topeP)} · necesario ${corto(R.plan_nec)} · refuerzo ${corto(R.refuerzo)} · anticipo ${corto(R.anticipo)} · saldo ${corto(R.libre_plan)}`, topeP && R.planificada / topeP > 0.95 ? 'ambar' : 'verde', topeP ? R.planificada / topeP : 0)
        + kpi('Excede el presupuesto', pesos(R.expediente), R.expediente > 0 ? 'no entra en ' + pesos(pres) : 'todo entra en ' + pesos(pres), R.expediente > 0 ? 'ambar' : 'verde')
        + kpi('P(necesidad > presupuesto)', pct(MC.p_supera_total), `P(> corto plazo) ${pct(MC.p_supera)} · ${num(P.sims)} simulaciones`, MC.p_supera_total > 0.5 ? 'rojo' : MC.p_supera_total > 0.2 ? 'ambar' : 'verde')
        + kpi('Gasto probable', pesos(MC.p50), `P80 ${corto(MC.p80)} · P95 ${corto(MC.p95)}`, '')
        + kpi('Acierto del método', pct(cob, 0), `pedido ${num(P.nivel * 100)} % · ${num(C.pruebas)} pruebas`, cob == null ? '' : okCal ? 'verde' : 'ambar')}</div>
      <div class="cpgr"><div class="tarjeta"><h3>Distribución del gasto necesario</h3><div class="s">${per} · rojo: por encima del presupuesto</div>${histograma(MC, pres, tope)}</div>
        ${tri ? `<div class="tarjeta"><h3>Trimestre: corto plazo, planificadas y excedente</h3><div class="s">Mes a mes, contra el corto plazo y el presupuesto mensual</div>${trimestre(j.trimestral, P.tope, P.meses_plan, plan)}</div>`
          : `<div class="tarjeta"><h3>Consumo valorizado por mes</h3><div class="s">Media ${corto(I.media)} · IC 95 % ${corto(I.ic95[0])}–${corto(I.ic95[1])} · tendencia: ${h(I.tendencia.tendencia)}${I.tendencia.p != null ? ` (p = ${num(I.tendencia.p, 2)})` : ''}</div>${barrasBanda(I.consumo_mensual, I.media, I.ic95)}</div>`}
        <div class="tarjeta"><h3>Calibración (origen rodante)</h3><div class="s">Insumos cuyo consumo real quedó debajo del cuantil pronosticado</div>${calibracion(C)}</div></div>
      <div class="tarjeta"><div class="cptb"><div class="subp" id="cpFil">${[['caja', 'Corto plazo'], ['plan', 'Planificadas'], ['exp', 'Excede'], ['todo', 'Todo lo necesario'], ['riesgo', 'Todos con riesgo']].map(([k, t]) => `<button type="button" data-f="${k}" class="${E.filtro === k ? 'activo' : ''}">${t}</button>`).join('')}</div>
        <input id="cpBus" type="search" placeholder="Buscar insumo o código" value="${h(E.busca)}" aria-label="Buscar insumo o código"><select id="cpCat" aria-label="Categoría"><option value="">Todas las categorías</option>${[...new Set(j.items.map((i) => i.cat).filter(Boolean))].sort().map((c) => `<option ${c === E.cat ? 'selected' : ''}>${h(c)}</option>`).join('')}</select><span id="cpCuenta"></span></div><div id="cpTab" style="overflow-x:auto"></div></div>
      <details class="cpdet"><summary>Cómo se calcula</summary><ul>
        <li><b>Clase de demanda</b> (Syntetos-Boylan): con el intervalo medio entre consumos y su variabilidad: regular, errática, intermitente o irregular. En este pañol: ${Object.entries(I.clases || {}).map(([k, v]) => `${num(v)} ${(CLASE[k] || k).toLowerCase()}`).join(', ') || 'sin insumos con consumo'}.</li>
        <li><b>Consumo pronosticado</b>: Croston-SBA para los intermitentes e irregulares; suavizado exponencial para el resto (α = 0,2). Se informa el IC 95 % de la media (t de Student) y la tendencia (Mann-Kendall, α = 0,05).</li>
        <li><b>Cuánto comprar</b>: la demanda del período sigue una binomial negativa (o Poisson si no hay sobredispersión). Se compra hasta el cuantil del nivel de servicio + el mínimo − el disponible al empezar el mes (existencia + en pedido). P(faltante) = probabilidad de que el consumo supere ese disponible sin comprar.</li>
        <li><b>Presupuesto</b>: ${pesos(P.tope + plan)} por mes = corto plazo o caja chica ${pesos(P.tope)} + compras planificadas ${pesos(plan)}. Primero se llena el corto plazo con lo más urgente; lo que sigue va a planificadas; lo que no entra queda como excedente. El saldo de planificadas pasa al mes siguiente dentro del trimestre.</li>
        <li><b>Si sobra saldo de planificadas</b>, se propone <b>refuerzo</b> (llevar la cobertura del trimestre al 95 %) y después <b>anticipo</b> (el consumo pronosticado de 3 meses más, solo en insumos de consumo regular). Son compras sugeridas.</li>
        <li><b>Prioridad</b>: P(faltante) × 2 si una orden de trabajo espera ese insumo en un pedido pendiente (${num(I.ord_frenadas)} órdenes hoy), atenuada por el tamaño de la compra (√ del costo).</li>
        <li><b>Gasto probable</b>: ${num(P.sims)} simulaciones (semilla fija) de la demanda de todos los insumos y de la inflación (± 0,6 puntos). Comprar todo al ${num(P.nivel * 100)} % por insumo cuesta más que el P${num(P.nivel * 100)} del total: los cuantiles no se suman.</li>
        <li><b>Calibración</b>: con los meses anteriores se pronostica cada mes ya cerrado y se cuenta cuántas veces el consumo real quedó debajo del cuantil. Si el método es bueno, da cerca del nivel pedido.</li></ul></details>`;
    cu.querySelectorAll('#cpFil button').forEach((b) => b.onclick = () => { E.filtro = b.dataset.f; cu.querySelectorAll('#cpFil button').forEach((x) => x.classList.toggle('activo', x === b)); tabla(el); });
    cu.querySelector('#cpBus').oninput = (e) => { E.busca = e.target.value; tabla(el); }; cu.querySelector('#cpCat').onchange = (e) => { E.cat = e.target.value; tabla(el); };
    tabla(el); }
  function tabla(el) { const j = E.j, tri = E.hor === 'tri', P = j.parametros, F = visibles(), w = el.querySelector('#cpTab'); el.querySelector('#cpCuenta').textContent = `${num(F.length)} de ${num(j.items.length)} insumos`;
    if (!F.length) { w.innerHTML = '<p class="mini">No hay insumos con este filtro.</p>'; return; }
    let acu = 0, o = `<table class="cpt"><thead><tr><th>#</th><th>Insumo</th><th class="n opt">Existencia</th><th class="n">Consumo / mes</th><th class="n opt">Cuantil ${num(P.nivel * 100)} %</th>${tri ? P.meses_plan.map((m) => `<th class="n">Comprar ${mesTxt(m)}</th>`).join('') : '<th class="n">Comprar</th>'}<th class="n">Precio</th><th class="n">P(faltante)</th><th class="n">Corto plazo</th>${tri ? '' : '<th class="opt">Acum.</th>'}<th class="n">Planificada</th><th class="n">Excede</th></tr></thead><tbody>`;
    F.forEach((i) => { const cj = suma((k) => i.caja[k] * i.pp[k]), ex = suma((k) => i.exp[k] * i.pp[k]), pl = suma((k) => uPlan(i, k) * i.pp[k]), hayR = ks().some((k) => i.ref[k] > 0), hayA = ks().some((k) => i.ant[k] > 0); acu += cj;
      const t = i.tendencia === 'sube' ? `<span class="cpch up" title="Mann-Kendall p = ${num(i.p_tend, 3)}">▲ sube</span>` : i.tendencia === 'baja' ? `<span class="cpch dn" title="Mann-Kendall p = ${num(i.p_tend, 3)}">▼ baja</span>` : '';
      o += `<tr data-c="${h(i.codigo)}" tabindex="0"><td class="n">${i.orden[0] || ''}</td><td><b>${h(i.desc)}</b><br><small>${h(i.codigo)} · ${h(i.pres || '')}</small><br>${i.critico ? `<span class="cpch cr" title="${num(i.frenadas)} órdenes de trabajo esperan este insumo">frena órdenes</span>` : ''}<span class="cpch">${h(CLASE[i.clase] || i.clase)}</span>${t}</td>
        <td class="n opt">${num(i.stock)}${i.en_pedido ? `<br><small>+ ${num(i.en_pedido)} en pedido</small>` : ''}${i.minimo != null ? `<br><small>mín ${num(i.minimo)}</small>` : ''}</td><td class="n">${num(i.pron, 1)}<br><small>IC ${num(i.ic95[0], 1)}–${num(i.ic95[1], 1)}</small></td><td class="n opt">${num(tri ? i.q3 : i.q1)}</td>
        ${tri ? [0, 1, 2].map((k) => `<td class="n">${i.nec[k] ? `<b>${num(i.nec[k])}</b>` : '–'}</td>`).join('') : `<td class="n"><b>${num(i.nec[0])}</b></td>`}<td class="n">${pesos(i.pp[0])}</td><td class="n">${pct(i.pfalta, 0)}</td>
        <td class="n">${cj ? `${pesos(cj)}<br><small>${num(suma((k) => i.caja[k]))} u.</small>` : '–'}</td>${tri ? '' : `<td class="opt"><span class="cpacu" title="${pesos(acu)} de ${pesos(P.tope)}"><i style="width:${P.tope ? Math.min(100, Math.round(100 * acu / P.tope)) : 0}%"></i></span></td>`}
        <td class="n">${pl ? `${pesos(pl)}<br><small>${num(suma((k) => uPlan(i, k)))} u.</small>${hayR ? '<br><span class="cpch" title="Refuerzo: lleva la cobertura del trimestre al 95 %">refuerzo</span>' : ''}${hayA ? '<br><span class="cpch" title="Anticipo: consumo pronosticado de 3 meses más">anticipo</span>' : ''}` : '–'}</td><td class="n">${ex ? `${pesos(ex)}<br><small>${num(suma((k) => i.exp[k]))} u.</small>` : '–'}</td></tr>`; });
    w.innerHTML = o + '</tbody></table>' + (j.sin_precio.length ? `<div class="cpnota ama" style="margin-top:8px">${num(j.sin_precio.length)} insumo(s) necesarios sin precio cargado: no entran en el presupuesto hasta tener precio (${j.sin_precio.slice(0, 5).map((x) => h(x.desc)).join(', ')}).</div>` : '');
    w.querySelectorAll('tbody tr').forEach((tr) => { const f = () => detalle(tr.dataset.c); tr.onclick = f; tr.onkeydown = (ev) => { if (ev.key === 'Enter') f(); }; }); }
  async function detalle(cod) { const it = E.j.items.find((i) => i.codigo === cod); if (!it) return; const dd = (t, v) => `<div>${h(t)}<br><b>${h(v)}</b></div>`;
    panel(it.desc, `<p class="mini" style="margin:0">${h(it.codigo)} · ${h(it.cat)} · ${h(it.pres)}</p><div id="cpDg"><p class="mini">Leyendo la serie…</p></div><div class="cpdl">
      ${dd('Clase de demanda', `${CLASE[it.clase] || it.clase} (${num(it.con_consumo)} de ${num(it.n)} meses con consumo)`)}${dd('Consumo medio / mes', `${num(it.media, 2)} · IC 95 % ${num(it.ic95[0], 2)}–${num(it.ic95[1], 2)}`)}${dd('Pronóstico / mes', num(it.pron, 2))}${dd('Tendencia', it.tendencia + (it.p_tend != null ? ` (p = ${num(it.p_tend, 3)})` : ''))}
      ${dd('Existencia hoy / en pedido / al empezar el mes', `${num(it.stock)} / ${num(it.en_pedido)} / ${num(it.stock_ini, 1)}`)}${dd('Mínimo', it.minimo == null ? 'sin mínimo' : num(it.minimo))}${dd('P(faltante) 1 mes / 3 meses', `${pct(it.pfalta, 1)} / ${pct(it.pfalta3, 1)}`)}${dd('Comprar (mes 1, 2, 3)', it.nec.join(' · '))}
      ${dd('Corto plazo (mes 1, 2, 3)', it.caja.join(' · '))}${dd('Planificada necesaria (mes 1, 2, 3)', it.plan.join(' · '))}${dd('Refuerzo al 95 % (mes 1, 2, 3)', it.ref.join(' · '))}${dd('Anticipo 3 meses más (mes 1, 2, 3)', it.ant.join(' · '))}${dd('Excede (mes 1, 2, 3)', it.exp.join(' · '))}
      ${dd('Precio proyectado', it.pp.map(pesos).join(' · '))}${dd('Frena órdenes', it.critico ? `sí: ${num(it.frenadas)} órdenes esperan este insumo` : 'no')}</div>`);
    try { const d = (await api('GET', 'm/stock/compras/item?codigo=' + encodeURIComponent(cod))).item; const c = document.querySelector('#pCuerpo #cpDg'); if (c) c.innerHTML = abanico(d); } catch (e) { aviso(document.querySelector('#pCuerpo #cpDg'), 'mal', e.message); } }
  // ───────────── salidas ─────────────
  const exportar = () => { const j = E.j; if (!j) return; const tri = E.hor === 'tri', P = j.parametros, n2 = (v) => (v == null ? '' : Math.round(v * 100) / 100);
    const cols = [{ t: 'Prioridad', v: (i) => i.orden[0] || '' }, { t: 'Código', v: (i) => i.codigo }, { t: 'Insumo', v: (i) => i.desc }, { t: 'Categoría', v: (i) => i.cat }, { t: 'Clase', v: (i) => CLASE[i.clase] || i.clase }, { t: 'Frena órdenes', v: (i) => (i.critico ? 'sí' : 'no') },
      { t: 'Existencia', v: (i) => i.stock }, { t: 'En pedido', v: (i) => i.en_pedido }, { t: 'Mínimo', v: (i) => i.minimo ?? '' }, { t: 'Consumo pronosticado/mes', v: (i) => n2(i.pron) }, { t: 'IC95 inf', v: (i) => n2(i.ic95[0]) }, { t: 'IC95 sup', v: (i) => n2(i.ic95[1]) }, { t: 'Tendencia', v: (i) => i.tendencia }, { t: `Cuantil ${Math.round(P.nivel * 100)}%`, v: (i) => (tri ? i.q3 : i.q1) }];
    ks().forEach((k) => { const s = tri ? ' ' + P.meses_plan[k] : ''; cols.push({ t: 'Comprar' + s, v: (i) => i.nec[k] }, { t: 'Corto plazo (u.)' + s, v: (i) => i.caja[k] }, { t: 'Planificada (u.)' + s, v: (i) => uPlan(i, k) }, { t: 'Excede (u.)' + s, v: (i) => i.exp[k] }); });
    cols.push({ t: 'Precio proyectado', v: (i) => n2(i.pp[0]) }, { t: 'P(faltante)', v: (i) => n2(i.pfalta) }, { t: 'Costo corto plazo', v: (i) => n2(suma((k) => i.caja[k] * i.pp[k])) }, { t: 'Costo planificada', v: (i) => n2(suma((k) => uPlan(i, k) * i.pp[k])) }, { t: 'Costo excede', v: (i) => n2(suma((k) => i.exp[k] * i.pp[k])) });
    csv(`prevision_compras_${tri ? 'trimestre' : 'mes'}_${P.meses_plan[0]}`, cols, visibles()); };
  const imprimir = async () => { const j = E.j; if (!j) return; const tri = E.hor === 'tri', P = j.parametros, R = tri ? j.trimestral : j.mensual, F = visibles(), per = tri ? mesTxt(P.meses_plan[0]) + ' a ' + mesTxt(P.meses_plan[2]) : mesTxt(P.meses_plan[0]);
    document.querySelectorAll('.soloimp').forEach((e) => e.remove()); const d = document.createElement('div'); d.className = 'imprimible soloimp';
    d.innerHTML = `${await Nucleo.membrete()}<h1>Previsión de compras · ${h(per)}</h1><p>Nivel de servicio ${num(P.nivel * 100)} % · inflación ${num(P.inflacion * 100, 1)} % mensual · corto plazo ${pesos(P.tope)} y planificadas ${pesos(P.plan)} por mes. Necesario ${pesos(R.necesario)}: corto plazo ${pesos(R.caja)}, planificadas ${pesos(R.planificada)}, excede ${pesos(R.expediente)}.</p>
      <table><tr><th>#</th><th>Código</th><th>Insumo</th><th>Existencia</th><th>Consumo/mes</th><th>Comprar</th><th>Precio</th><th>P(faltante)</th><th>Corto plazo</th><th>Planificada</th><th>Excede</th></tr>
      ${F.map((i) => `<tr><td>${i.orden[0] || ''}</td><td>${h(i.codigo)}</td><td>${h(i.desc)}</td><td>${num(i.stock)}</td><td>${num(i.pron, 1)}</td><td>${num(suma((k) => i.nec[k]))}</td><td>${pesos(i.pp[0])}</td><td>${pct(i.pfalta)}</td><td>${pesos(suma((k) => i.caja[k] * i.pp[k]))}</td><td>${pesos(suma((k) => uPlan(i, k) * i.pp[k]))}</td><td>${pesos(suma((k) => i.exp[k] * i.pp[k]))}</td></tr>`).join('')}</table>`;
    document.body.appendChild(d); window.print(); };
  /** Renglones de la solicitud: qué incluir (plan | caja | todo | exp) y por cuántos meses (1 o 3). Precio unitario = costo / cantidad. */
  const pedidoArmar = (items, alcance, meses) => { const r2 = (x) => Math.round(x * 100) / 100, R = [];
    items.forEach((it) => { const u = [0, 1, 2].map((k) => (alcance === 'plan' ? uPlan(it, k) : alcance === 'caja' ? it.caja[k] : alcance === 'todo' ? it.nec[k] + it.ref[k] + it.ant[k] : it.exp[k]));
      let q = 0, costo = 0; for (let k = 0; k < meses; k++) { q += u[k]; costo += u[k] * it.pp[k]; } if (!q) return; const pu = r2(costo / q);
      R.push({ codigo: it.codigo, desc: it.desc, cat: it.cat || 'SIN CATEGORÍA', pres: it.pres, q, pu, subtotal: r2(q * pu) }); });
    R.sort((a, b) => a.cat.localeCompare(b.cat) || b.subtotal - a.subtotal || a.codigo.localeCompare(b.codigo)); R.forEach((r, i) => { r.n = i + 1; });
    const rd = new Map(); R.forEach((r) => { const d = rd.get(r.cat) || [0, 0]; d[0]++; d[1] += r.subtotal; rd.set(r.cat, d); });
    return { renglones: R, rubros: [...rd.entries()].map(([k, d]) => [k, d[0], r2(d[1])]).sort((a, b) => b[2] - a[2]), total: r2(R.reduce((a, r) => a + r.subtotal, 0)) }; };
  const periodoTxt = (P, meses) => { const a = P.meses_plan[0], b = P.meses_plan[meses - 1], m = (ym) => MESL[+ym.slice(5, 7) - 1]; return meses === 1 ? `${m(a)} de ${a.slice(0, 4)}` : a.slice(0, 4) === b.slice(0, 4) ? `${m(a)} a ${m(b)} de ${a.slice(0, 4)}` : `${m(a)} de ${a.slice(0, 4)} a ${m(b)} de ${b.slice(0, 4)}`; };
  const pedidoAbrir = (tipo) => { const j = E.j; if (!j) return; const alc0 = E.filtro === 'exp' || E.filtro === 'todo' ? E.filtro : 'plan', P = j.parametros;
    panel(tipo === 'doc' ? 'Solicitud de compra (Word)' : 'Listado de compra (Excel)', `<p class="mini" style="margin:0 0 6px"><b>Qué incluir</b></p>${Object.entries(ALC).map(([k, t]) => `<label class="cpop"><input type="radio" name="cpAlc" value="${k}" ${k === alc0 ? 'checked' : ''}> ${h(t)}</label>`).join('')}
      <p class="mini" style="margin:10px 0 6px"><b>Período</b></p><label class="cpop"><input type="radio" name="cpPer" value="1" ${E.hor === 'tri' ? '' : 'checked'}> Mes que viene (${mesTxt(P.meses_plan[0])})</label><label class="cpop"><input type="radio" name="cpPer" value="3" ${E.hor === 'tri' ? 'checked' : ''}> Trimestre (${mesTxt(P.meses_plan[0])} a ${mesTxt(P.meses_plan[2])})</label>
      <div id="cpPedRes" class="cpnota" style="margin-top:10px"></div><div class="acciones"><button type="button" class="b" id="cpPedOk">${icono('bajar')} Descargar</button></div>`);
    const c = document.querySelector('#pCuerpo'), leer = () => { const a = c.querySelector('input[name=cpAlc]:checked').value, m = +c.querySelector('input[name=cpPer]:checked').value; return { a, m, p: pedidoArmar(j.items, a, m) }; };
    const ver = () => { const x = leer(); c.querySelector('#cpPedRes').innerHTML = x.p.renglones.length ? `<b>${num(x.p.renglones.length)}</b> renglones · <b>${pesos(x.p.total)}</b> · ${num(x.p.rubros.length)} rubros` : 'No hay nada para comprar con esta elección.'; c.querySelector('#cpPedOk').disabled = !x.p.renglones.length; };
    c.querySelectorAll('input[type=radio]').forEach((r) => r.onchange = ver); ver();
    c.querySelector('#cpPedOk').onclick = async () => { const x = leer(), bt = c.querySelector('#cpPedOk'), per = periodoTxt(P, x.m), nom = `solicitud_compra_${x.a}_${P.meses_plan[0]}${x.m === 3 ? '_trimestre' : ''}`; bt.disabled = true;
      try { if (tipo === 'doc') await Nucleo.word({ titulo: 'Solicitud de compra de insumos', subtitulo: `${Nucleo.sesion?.nodo?.nombre || ''} · ${per} · ${ALC[x.a]}`, bloques: [
          { tipo: 'nota', numero: '', iniciador: Nucleo.sesion?.usuario?.nombre || Nucleo.sesion?.usuario?.usuario || '', destinatario: 'Compras', extracto: `Solicitud de compra de insumos para mantenimiento · ${per}` },
          { tipo: 'p', texto: `Se solicita la compra de los insumos del listado, necesarios para cubrir el consumo previsto de ${per} con un nivel de servicio del ${num(P.nivel * 100)} %. Las cantidades salen de la previsión de compras del pañol (consumo de ${P.historia.meses} meses completos, existencia actual y lo que ya está en pedido); los precios son los cargados en el stock, proyectados con una inflación mensual del ${num(P.inflacion * 100, 1)} %.` },
          { tipo: 'kpis', items: [{ t: 'Renglones', v: num(x.p.renglones.length), s: `${num(x.p.rubros.length)} rubros` }, { t: 'Total estimado', v: pesos(x.p.total), s: 'cantidad × precio proyectado' }, { t: 'Período', v: x.m === 1 ? mesTxt(P.meses_plan[0]) : `${mesTxt(P.meses_plan[0])} a ${mesTxt(P.meses_plan[2])}`, s: ALC[x.a].split(' (')[0] }] },
          { tipo: 'h2', texto: 'Resumen por rubro' }, { tipo: 'tabla', cab: ['Rubro', 'Renglones', 'Subtotal'], filas: x.p.rubros.map((r) => [r[0], num(r[1]), pesos(r[2])]).concat([['TOTAL', num(x.p.renglones.length), pesos(x.p.total)]]), anchos: [50, 20, 30] },
          { tipo: 'h2', texto: 'Listado de insumos' }, { tipo: 'tabla', cab: ['N.º', 'Código', 'Insumo', 'Rubro', 'Unidad', 'Cantidad', 'Precio unit.', 'Subtotal'], filas: x.p.renglones.slice(0, 480).map((r) => [r.n, r.codigo, r.desc, r.cat, r.pres, num(r.q), '$ ' + num(r.pu, 2), '$ ' + num(r.subtotal, 2)]).concat([['', '', 'TOTAL ESTIMADO', '', '', '', '', '$ ' + num(x.p.total, 2)]]), anchos: [6, 14, 30, 10, 8, 9, 11, 12] },
          { tipo: 'p', texto: 'Los precios son estimados y sirven para reservar el crédito: el valor final surge de las cotizaciones.' }, { tipo: 'firmas', items: ['Pañol', 'Responsable técnico', 'Autoriza'] }] }, nom);
        else csv(nom, [{ t: 'N.º', v: (r) => r.n }, { t: 'Código', v: (r) => r.codigo }, { t: 'Insumo', v: (r) => r.desc }, { t: 'Rubro', v: (r) => r.cat }, { t: 'Unidad', v: (r) => r.pres }, { t: 'Cantidad', v: (r) => r.q }, { t: 'Precio unitario', v: (r) => r.pu }, { t: 'Subtotal', v: (r) => r.subtotal }], x.p.renglones);
        Nucleo.cerrar();
      } catch (e) { bt.disabled = false; aviso(c.querySelector('#cpPedRes'), 'mal', 'No se pudo armar: ' + (e.message || e)); } }; };
  Nucleo.pestana({ id: 'compras_prev', titulo: 'Previsión de compras', orden: 25.5, cap: 'stock.compras', grupo: 'panol', icono: 'stock', desc: 'Qué comprar el mes que viene y en el trimestre, con presupuesto', render: async (el) => { css();
    if (Nucleo.oculto && Nucleo.oculto('datos.costos')) { el.innerHTML = '<div class="tarjeta"><p class="mini">La previsión de compras trabaja con precios y tu perfil no ve costos.</p></div>'; return; }
    const sol = puede('stock.solicitud');
    el.innerHTML = `<div class="sab"><div class="tarjeta"><div class="cpcab"><h2>Previsión de compras · corto plazo y planificadas</h2><div class="subp" id="cpHor" role="tablist" aria-label="Horizonte"><button type="button" data-h="mes" class="${E.hor === 'mes' ? 'activo' : ''}">Mes que viene</button><button type="button" data-h="tri" class="${E.hor === 'tri' ? 'activo' : ''}">Trimestre</button></div>
        <button type="button" class="b sec" id="cpCsv">${icono('bajar')} Excel</button><button type="button" class="b sec" id="cpImp">${icono('imprimir')} Imprimir</button>${sol ? `<button type="button" class="b sec" id="cpDoc" title="Nota de solicitud de compra">${icono('bajar')} Solicitud (Word)</button><button type="button" class="b sec" id="cpXls" title="Listado del pedido">${icono('bajar')} Listado (Excel)</button>` : ''}</div>
      <div class="cppar"><div><label for="cpNivel">Nivel de servicio</label><select id="cpNivel">${[0.7, 0.8, 0.85, 0.9, 0.95, 0.99].map((n) => `<option value="${n}">${Math.round(n * 100)} %</option>`).join('')}</select><small>Probabilidad de no quedarse sin stock en el período.</small></div>
        <div><label for="cpInf">Inflación mensual (%)</label><input id="cpInf" type="number" step="0.1" min="-5" max="30"><small id="cpInfN"></small></div>
        <div><label for="cpTope">Corto plazo (caja chica) por mes ($)</label><input id="cpTope" type="number" step="100000" min="0"><small>Compras rápidas, con poca planificación.</small></div>
        <div><label for="cpPlan">Compras planificadas por mes ($)</label><input id="cpPlan" type="number" step="100000" min="0"><small id="cpPlanN"></small></div>
        <div style="flex:0 0 auto"><button type="button" class="b" id="cpCalc">Recalcular</button>${puede('stock.editar') ? ' <button type="button" class="b sec" id="cpGua" title="Deja estos valores como los de inicio para todos">Guardar valores</button>' : ''}<small id="cpGuaN"></small></div></div>
      <div id="cpCu"></div></div></div>`;
    el.querySelectorAll('#cpHor button').forEach((b) => b.onclick = () => { E.hor = b.dataset.h; el.querySelectorAll('#cpHor button').forEach((x) => x.classList.toggle('activo', x === b)); if (E.j) pintar(el); });
    el.querySelector('#cpCalc').onclick = () => cargar(el, leerPar(el)); el.querySelector('#cpCsv').onclick = exportar; el.querySelector('#cpImp').onclick = imprimir;
    if (sol) { el.querySelector('#cpDoc').onclick = () => pedidoAbrir('doc'); el.querySelector('#cpXls').onclick = () => pedidoAbrir('xls'); }
    const g = el.querySelector('#cpGua'); if (g) g.onclick = async () => { try { await api('PUT', 'm/stock/compras/parametros', leerPar(el)); el.querySelector('#cpGuaN').textContent = 'Guardados como valores de inicio.'; } catch (e) { el.querySelector('#cpGuaN').textContent = e.message; } };
    await cargar(el, E.par);
  } });
})();
