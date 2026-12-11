// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Plugin «Servicios generales» · «Req. Serv. Generales» (pedir) y «Gestión Serv. Generales» (bandeja).
// Mismo recorrido que el widget del sistema anterior (sgral_req.js): primero se elige qué se necesita; recién ahí aparecen los campos
// de ese pedido y la elección queda anotada arriba con «Cambiar».
(() => {
  const { h, fecha, aviso, tabla, panel, api, puede } = Nucleo;
  const M = 'm/servicios_generales/';
  const TIPO = { sum: ['Traslados y Suministros', '#1c5fa8', 'Bidones de agua, dispenser, bolsas de residuos y traslados internos.', 'stock'],
    mov: ['Movilidades', '#c0392b', 'Traslado de agentes o bultos fuera de la institución.', 'colmena'],
    lim: ['Limpieza', '#1e8449', 'Trabajos para el servicio de limpieza.', 'solicitud'] };
  const EST = { Solicitado: 'nar', 'En curso': 'ama', Cumplido: 'verde', Rechazado: 'rojo', Cancelado: 'gris' };
  const et = (e) => `<span class="et ${EST[e] || ''}">${h(e)}</span>`;
  const tipoEt = (t) => `<span class="et" style="background:${TIPO[t]?.[1] || '#607d8b'};color:#fff;border-color:transparent">${h(TIPO[t]?.[0] || t)}</span>`;
  const que = (x) => x.tipo === 'sum' ? x.categoria : x.tipo === 'mov' ? `${x.destino} · ${x.traslado}` : 'Limpieza';
  const hoy = () => new Date().toISOString().slice(0, 10);
  let L = null;
  const listas = async () => L || (L = (await api('GET', M + 'listas')));

  if (!document.getElementById('sgCss')) {
    const s = document.createElement('style'); s.id = 'sgCss';
    s.textContent = `.sg-card{max-width:820px;margin:0 auto}.sg-tipos{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin:10px 0}
      .sg-tipo{display:flex;flex-direction:column;align-items:flex-start;gap:6px;text-align:left;font:inherit;background:#fff;border:1.5px solid var(--borde);border-radius:12px;padding:14px 12px;cursor:pointer;transition:transform .12s,box-shadow .12s,border-color .12s;box-shadow:var(--sombra)}
      .sg-tipo:hover{transform:translateY(-2px);border-color:var(--c)}.sg-tipo:focus-visible{outline:3px solid rgba(28,95,168,.35);outline-offset:2px}
      .sg-tipo .ico,.sg-eleg .ico{width:38px;height:38px;border-radius:10px;display:flex;align-items:center;justify-content:center;color:#fff;background:var(--c)}.sg-tipo .ico svg,.sg-eleg .ico svg{width:20px;height:20px}
      .sg-tipo b{font-size:15px}.sg-tipo small{color:var(--gris);line-height:1.3}
      .sg-eleg{display:flex;align-items:center;gap:10px;border:1px solid var(--borde);border-left:5px solid var(--c);border-radius:10px;padding:9px 12px;margin:10px 0 14px;animation:sgIn .18s ease-out}
      .sg-eleg small{display:block;color:var(--gris)}.sg-eleg button{margin-left:auto}
      .sg-form{display:grid;grid-template-columns:1fr 1fr;gap:12px;animation:sgIn .18s ease-out}.sg-form label{display:flex;flex-direction:column;gap:4px;font-weight:600;font-size:13px}.sg-form .ancho{grid-column:1/-1}
      .sg-form textarea{min-height:100px}@keyframes sgIn{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:none}}
      @media(max-width:640px){.sg-form{grid-template-columns:1fr}}`;
    document.head.appendChild(s);
  }

  function ficha(x, alCambiar) {
    const g = L.gestiona, pasos = (L.listas.pasos[x.estado] || []);
    const p = panel('Pedido ' + x.numero, `<p>${tipoEt(x.tipo)} ${et(x.estado)}</p>
      <dl><dt>Pidió</dt><dd>${h(x.solicitante)}${x.servicio ? ' · ' + h(x.servicio) : ''}</dd><dt>Cuándo</dt><dd>${fecha(x.creado)}</dd>
      ${x.tipo === 'sum' ? `<dt>Categoría</dt><dd>${h(x.categoria)}</dd>` : ''}${x.tipo === 'mov' ? `<dt>Destino</dt><dd>${h(x.destino)}</dd><dt>Se traslada</dt><dd>${h(x.traslado)}</dd><dt>Para</dt><dd>${fecha(x.para)}</dd>` : ''}
      ${x.dato ? `<dt>Dato adicional</dt><dd>${h(x.dato)}</dd>` : ''}${x.detalle ? `<dt>Detalle</dt><dd style="white-space:pre-wrap">${h(x.detalle)}</dd>` : ''}
      ${x.nota ? `<dt>Nota de gestión</dt><dd>${h(x.nota)}${x.gestor ? ' (' + h(x.gestor) + ')' : ''}</dd>` : ''}</dl>
      ${g && pasos.length ? `<h3>Gestionar</h3><label class="mini">Nota (obligatoria para rechazar)<textarea id="sgNota" style="min-height:70px"></textarea></label>
        <div class="acciones">${pasos.map((e) => `<button class="b ${e === 'Rechazado' ? 'sec pel' : e === 'Solicitado' ? 'sec' : ''}" data-e="${h(e)}">${e === 'Solicitado' ? 'Volver a «Solicitado»' : 'Pasar a «' + h(e) + '»'}</button>`).join('')}</div>` : ''}
      ${!g && x.estado === 'Solicitado' ? '<div class="acciones"><button class="b sec pel" id="sgCan">Cancelar mi pedido</button></div>' : ''}<div id="sgFMsg"></div>`);
    const hecho = (r) => { Nucleo.cerrar(); alCambiar && alCambiar(r.pedido); };
    document.querySelectorAll('[data-e]').forEach((b) => b.addEventListener('click', async () => {
      try { hecho(await api('POST', `${M}pedidos/${x.id}/estado`, { estado: b.dataset.e, nota: document.getElementById('sgNota').value })); } catch (e) { aviso(document.getElementById('sgFMsg'), 'mal', e.message); } }));
    const c = document.getElementById('sgCan');
    if (c) c.addEventListener('click', async () => { try { hecho(await api('POST', `${M}pedidos/${x.id}/cancelar`)); } catch (e) { aviso(document.getElementById('sgFMsg'), 'mal', e.message); } });
    return p;
  }

  // ---------------------------------------------------------------- Req. Serv. Generales
  Nucleo.pestana({ id: 'sgral_requerimientos', titulo: 'Req. Serv. Generales', orden: 60, cap: 'servicios_generales.pedir', grupo: 'servgen', icono: 'solicitud', desc: 'Traslados, suministros, movilidades y limpieza',
    render: async (el) => {
      await listas(); const T = L.listas.tipos; let tipo = '';
      el.innerHTML = `<div class="tarjeta sg-card"><h2>Req. Serv. Generales</h2><div id="sgPaso"></div><div id="sgMsg"></div></div>
        <div class="tarjeta sg-card"><div class="tcab"><h2>Mis pedidos</h2><span class="mini">Tocá un pedido para ver cómo va.</span></div><div id="sgMios"></div></div>`;
      const mios = async () => {
        const l = (await api('GET', M + 'pedidos?mios=1')).pedidos;
        el.querySelector('#sgMios').innerHTML = l.length ? tabla([{ t: 'N.º', v: (x) => x.numero }, { t: 'Fecha', v: (x) => fecha(x.creado) }, { t: 'Tipo', html: true, v: (x) => tipoEt(x.tipo) }, { t: 'Pedido', v: que },
          { t: 'Estado', html: true, v: (x) => et(x.estado) }], l.slice(0, 50), (x) => ficha(x, mios)) : `<div class="vacio-g">${Nucleo.icono('solicitud')}<b>Todavía no hiciste pedidos</b><span>Elegí arriba qué necesitás.</span></div>`;
      };
      const op = (l, v) => `<option value="" disabled selected>Elegir…</option>` + l.map((x) => `<option ${x === v ? 'selected' : ''}>${h(x)}</option>`).join('');
      const paso = () => {
        const P = el.querySelector('#sgPaso');
        if (!tipo) {
          P.innerHTML = `<p class="mini">¿Qué necesitás?</p><div class="sg-tipos">${Object.keys(T).map((k) => `<button class="sg-tipo" data-t="${k}" style="--c:${TIPO[k][1]}"><span class="ico">${Nucleo.icono(TIPO[k][3])}</span><b>${h(T[k])}</b><small>${h(TIPO[k][2])}</small></button>`).join('')}</div>`;
          P.querySelectorAll('.sg-tipo').forEach((b) => b.addEventListener('click', () => { tipo = b.dataset.t; paso(); }));
          return;
        }
        P.innerHTML = `<div class="sg-eleg" style="--c:${TIPO[tipo][1]}"><span class="ico">${Nucleo.icono(TIPO[tipo][3])}</span><span><b>${h(T[tipo])}</b><small>${h(TIPO[tipo][2])}</small></span><button class="b sec" id="sgCamb">Cambiar</button></div>
          <form class="sg-form" id="sgForm">
            ${tipo === 'sum' ? `<label class="ancho">Categoría *<select name="categoria" required>${op(L.listas.categorias)}</select></label>` : ''}
            ${tipo === 'mov' ? `<label>Destino *<select name="destino" required>${op(L.listas.destinos)}</select></label><label>Qué se traslada *<select name="traslado" required>${op(L.listas.traslados)}</select></label>
              <label class="ancho">Día y hora *<input type="datetime-local" name="para" required min="${hoy()}T00:00"></label>` : ''}
            <label class="ancho">Dato adicional<input name="dato" maxlength="250" placeholder="${tipo === 'mov' ? 'A quién se traslada, dónde esperar…' : 'Lugar, cantidad, a quién avisar…'}"></label>
            <label class="ancho">Detalle${tipo === 'mov' ? '' : ' *'}<textarea name="detalle" maxlength="2000" ${tipo === 'mov' ? '' : 'required'} placeholder="Contá qué necesitás"></textarea></label>
            <div class="acciones ancho"><button class="b" type="submit">Enviar el pedido</button></div></form>`;
        P.querySelector('#sgCamb').addEventListener('click', () => { tipo = ''; paso(); });
        P.querySelector('#sgForm').addEventListener('submit', async (ev) => {
          ev.preventDefault(); const b = ev.target.querySelector('button[type=submit]'); b.disabled = true;
          try {
            const r = await api('POST', M + 'pedidos', { tipo, ...Object.fromEntries(new FormData(ev.target)) });
            tipo = ''; paso(); aviso(el.querySelector('#sgMsg'), 'ok', `Tu pedido quedó registrado con el número ${r.pedido.numero}.`); mios();
          } catch (e) { b.disabled = false; aviso(el.querySelector('#sgMsg'), 'mal', e.message); }
        });
      };
      paso(); mios();
    } });

  // ---------------------------------------------------------------- Gestión Serv. Generales (bandeja)
  Nucleo.pestana({ id: 'sgral_gestion', titulo: 'Gestión Serv. Generales', orden: 61, cap: 'servicios_generales.gestionar', grupo: 'servgen', icono: 'ordenes', desc: 'Bandeja de pedidos y su estado',
    render: async (el) => {
      await listas(); let todos = [];
      el.innerHTML = '<div id="sgBar"></div><div id="sgKpi"></div><div class="tarjeta"><div id="sgL"></div></div>';
      const cuenta = (k, v) => todos.filter((x) => x[k] === v).length;
      const fb = Nucleo.filtros(el.querySelector('#sgBar'), { clave: 'sgral_gestion', titulo: 'Servicios generales', icono: 'ordenes', sub: '— pedidos', periodo: { dias: 30, opciones: [7, 30, 90, 365, 0] },
        selects: [{ id: 'tipo', t: 'Tipo', vacio: 'Todos los tipos', op: Object.entries(L.listas.tipos) }, { id: 'estado', t: 'Estado', vacio: 'Todos los estados', op: L.listas.estados.map((e) => [e, e]) }],
        buscar: { ph: 'Número, servicio, solicitante, detalle…' },
        excel: () => Nucleo.csv('servicios-generales-' + hoy(), [{ t: 'N.º', v: (x) => x.numero }, { t: 'Fecha', v: (x) => x.creado }, { t: 'Tipo', v: (x) => TIPO[x.tipo]?.[0] || x.tipo }, { t: 'Pedido', v: que }, { t: 'Servicio', v: (x) => x.servicio },
          { t: 'Solicitante', v: (x) => x.solicitante }, { t: 'Para', v: (x) => x.para || '' }, { t: 'Dato', v: (x) => x.dato }, { t: 'Detalle', v: (x) => x.detalle || '' }, { t: 'Estado', v: (x) => x.estado }, { t: 'Nota', v: (x) => x.nota }], vistos()),
        actualizar: () => cargar(), alCambiar: (F, q) => (q === 'q' || q === 'tipo' || q === 'estado' ? pintar() : cargar()) });
      const vistos = () => todos.filter((x) => (!fb.F.tipo || x.tipo === fb.F.tipo) && (!fb.F.estado || x.estado === fb.F.estado) && Nucleo.coincide([x.numero, x.servicio, x.solicitante, x.detalle, x.dato, x.categoria, x.destino].join(' '), fb.F.q));
      const pintar = () => {
        const v = vistos(); fb.contador(v.length, v.length === 1 ? 'pedido' : 'pedidos');
        el.querySelector('#sgKpi').innerHTML = Nucleo.kpis([{ t: 'Solicitados', n: cuenta('estado', 'Solicitado'), sub: 'esperan respuesta', icono: 'solicitud', color: '#ef6c00' }, { t: 'En curso', n: cuenta('estado', 'En curso'), sub: 'se están atendiendo', icono: 'ordenes', color: '#f9a825' },
          { t: 'Cumplidos', n: cuenta('estado', 'Cumplido'), sub: 'en el período', icono: 'ordenes', color: '#2e7d32' }, { t: 'Movilidades', n: cuenta('tipo', 'mov'), sub: 'en el período', icono: 'colmena', color: '#c0392b' }]);
        el.querySelector('#sgL').innerHTML = v.length ? tabla([{ t: 'N.º', v: (x) => x.numero }, { t: 'Fecha', v: (x) => fecha(x.creado) }, { t: 'Tipo', html: true, v: (x) => tipoEt(x.tipo) }, { t: 'Pedido', v: que }, { t: 'Servicio', v: (x) => x.servicio },
          { t: 'Solicitante', v: (x) => x.solicitante }, { t: 'Para', v: (x) => (x.para ? fecha(x.para) : '') }, { t: 'Estado', html: true, v: (x) => et(x.estado) }], v.slice(0, 500), (x) => ficha(x, cargar))
          : `<div class="vacio-g">${Nucleo.icono('ordenes')}<b>No hay pedidos en este filtro</b><span>Probá con otro período o tocá «Limpiar».</span></div>`;
      };
      const cargar = async () => { todos = (await api('GET', M + 'pedidos?' + new URLSearchParams({ desde: fb.F.desde || '', hasta: fb.F.hasta || '' }))).pedidos; pintar(); };
      await cargar();
    } });

  // ---------------------------------------------------------------- widget del Inicio
  Nucleo.tablero(async (el) => {
    if (!puede('servicios_generales.gestionar')) { el.remove(); return; }
    const r = (await api('GET', M + 'resumen')).resumen;
    el.innerHTML = `<div class="tarjeta"><h2>Servicios generales</h2><div class="kpis"><div class="kpi"><b>${r.Solicitado}</b><span>pedidos sin atender</span></div><div class="kpi"><b>${r['En curso']}</b><span>en curso</span></div></div>
      ${r.movilidades.length ? '<h3>Próximas movilidades</h3>' + tabla([{ t: 'Para', v: (x) => fecha(x.para) }, { t: 'Destino', v: (x) => x.destino }, { t: 'Se traslada', v: (x) => x.traslado }, { t: 'Servicio', v: (x) => x.servicio }], r.movilidades, () => Nucleo.ir('sgral_gestion')) : ''}
      <p class="mini" style="margin:8px 0 0"><a href="#sgral_gestion">Abrir la bandeja →</a></p></div>`;
  }, { id: 'servicios_generales.resumen', titulo: 'Servicios generales' });
})();
