// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Módulo intercambio · solapa «Intercambio» de Configuración: traer un paquete de otro sistema (subir, verificar, simular y cargar su
// traducción paso por paso), exportar las bases del nodo y armar el paquete de vuelta con lo que cambió acá.
(() => {
  const { h, fecha, aviso, tabla, api, kpis } = Nucleo;
  const $ = (s, r = document) => r.querySelector(s); const $$ = (s, r = document) => [...r.querySelectorAll(s)];
  const PARTE = 1100000;   // bytes por pedido: en base64 quedan por debajo de los 2 MB que acepta el núcleo
  const E = { sub: 'traer', id: null, ocupado: false, log: {} };
  const num = (n) => Number(n || 0).toLocaleString('es-AR');
  const peso = (b) => { b = Number(b || 0); return b >= 1073741824 ? (b / 1073741824).toFixed(2).replace('.', ',') + ' GB' : b >= 1048576 ? (b / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; };
  const b64 = (buf) => { let s = ''; const u = new Uint8Array(buf); for (let i = 0; i < u.length; i += 0x8000) s += String.fromCharCode.apply(null, u.subarray(i, i + 0x8000)); return btoa(s); };
  const CUENTA = [['nuevo', 'Nuevos'], ['cambio', 'Cambian'], ['igual', 'Iguales'], ['propio', 'Propios del nodo'], ['completado', 'Completados (vacíos)'], ['error', 'Con error'], ['sin_referencia', 'Sin referencia']];
  const resumen = (c) => CUENTA.filter(([k]) => c && c[k]).map(([k, t]) => `${t}: <b>${num(c[k])}</b>`).join(' · ') || 'sin filas';

  Nucleo.configuracion({ id: 'intercambio', titulo: 'Intercambio', render: async (c) => {
    const S = await api('GET', 'm/intercambio/estado');
    const traidos = S.paquetes.filter((p) => p.tipo === 'imp'), hechos = S.paquetes.filter((p) => p.tipo !== 'imp');
    c.innerHTML = `<div class="subp" id="ixS">${[['traer', 'Traer de otro sistema'], ['exportar', `Exportar ${hechos.length || ''}`]].map(([k, t]) => `<button data-s="${k}" class="${E.sub === k ? 'activo' : ''}">${t}</button>`).join('')}</div><div id="ixC"></div>`;
    $$('#ixS button', c).forEach((b) => b.onclick = () => { if (E.ocupado) return; E.sub = b.dataset.s; Nucleo.ir('configuracion'); });
    const z = $('#ixC', c);
    const ocupar = (si) => { E.ocupado = si; $$('button.b', z).forEach((b) => b.disabled = si); };

    if (E.sub === 'traer') {
      if (!E.id && traidos.length) E.id = traidos[0].id;
      z.innerHTML = `<div class="tarjeta"><h2>1 · Elegir el paquete</h2><p class="mini">Un paquete de intercambio es el archivo .zip que exporta otro sistema de mantenimiento con todas sus bases. Acá se sube, se verifica que llegó entero y después se cargan sus datos. No trae claves: nadie entra con la contraseña del otro sistema.</p>
          <input type="file" id="ixArc" accept=".zip,application/zip"> <button class="b" id="ixSub">Subir y verificar</button><div id="ixM1"></div>
          ${traidos.length ? `<h3>Paquetes ya subidos</h3>${tabla([{ t: 'Subido', v: (p) => fecha(p.creado) }, { t: 'Archivo', v: (p) => p.archivo || '' }, { t: 'Origen', v: (p) => p.origen || '' }, { t: 'Tamaño', v: (p) => peso(p.bytes) },
            { t: '', html: true, v: (p) => `<button class="b sec ixVer" data-id="${p.id}">${p.id === E.id ? 'Abierto' : 'Abrir'}</button> <button class="b peligro ixQ" data-id="${p.id}" title="Quitar del nodo">✕</button>` }], traidos)}` : ''}</div><div id="ixP"></div>`;
      const pintar = async () => {
        const zp = $('#ixP', z); if (!E.id) { zp.innerHTML = ''; return; }
        let P; try { P = (await api('GET', 'm/intercambio/paquete/' + E.id)).paquete; } catch (x) { zp.innerHTML = ''; E.id = null; return; }
        if (P.fase !== 'verificado') { zp.innerHTML = `<div class="tarjeta"><h2>2 · Verificación</h2><p class="mini">Este paquete no terminó de verificarse.</p><div class="acciones"><button class="b" id="ixRe">Verificar ahora</button></div><div id="ixM2"></div></div>`;
          $('#ixRe', zp).onclick = () => verificar(E.id).then(pintar).catch((x) => aviso($('#ixM2', zp), 'mal', x.message)); return; }
        const I = P.informe, porBase = {}; I.tablas.forEach((t) => { (porBase[t.b] = porBase[t.b] || { n: 0, f: 0 }); porBase[t.b].n++; porBase[t.b].f += t.filas; });
        zp.innerHTML = `<div class="tarjeta"><h2>2 · Qué trae</h2><p>Origen: <b>${h(P.origen || '')}</b>. ${num(I.tablas.length)} tablas y ${num(I.filas)} filas en ${Object.keys(porBase).length} bases. ${I['dañadas'] ? `<b class="req">${I['dañadas']} archivos no coinciden con su huella: el paquete llegó dañado y no se carga.</b>` : 'Todos los archivos coinciden con su huella SHA-256.'}</p>
            ${kpis(Object.entries(porBase).map(([k, v]) => ({ t: k, n: num(v.f), sub: v.n + ' tablas', icono: 'modulo', color: '#1565c0' })))}
            <details class="desp"><summary><span class="mas">＋</span>Ver las tablas</summary><div class="desp-c" style="max-height:340px;overflow:auto">${tabla([{ t: 'Base', v: (t) => t.b }, { t: 'Tabla', v: (t) => t.t }, { t: 'Filas', v: (t) => num(t.filas) }, { t: 'Archivo', html: true, v: (t) => t.ok ? '<span class="et verde">correcto</span>' : '<span class="et rojo">dañado</span>' }], I.tablas)}</div></details></div>
          <div class="tarjeta"><h2>3 · Cargar en este nodo</h2>${P.pasos.length ? `<p class="mini">El paquete dice cómo leer sus tablas. Cada paso se puede simular (no escribe nada) y después cargar. El orden importa: primero servicios y empresas, después equipos e instalaciones y por último órdenes y preventivos. Repetir una carga no duplica: solo entra lo que cambió.</p>
            ${tabla([{ t: 'Paso', v: (p) => p.n + 1 }, { t: 'Qué carga', html: true, v: (p) => `<b>${h(p.titulo)}</b><br><span class="mini">${h(p.tabla)}</span>` },
              { t: 'Último resultado', html: true, v: (p) => `<span id="ixR${p.n}">${p.falta_modulo ? `<span class="et gris">falta el módulo ${h(p.falta_modulo)}</span>` : !p.conocido ? '<span class="et gris">este nodo no conoce ese destino</span>' : p.ultimo ? `${p.ultimo.simulada ? '<span class="et gris">Simulación</span>' : '<span class="et verde">Carga</span>'} ${resumen(p.ultimo.cuenta)}` : '<span class="mini">sin correr</span>'}</span>` },
              { t: '', html: true, v: (p) => p.conocido && !p.falta_modulo ? `<button class="b sec ixSi" data-n="${p.n}">Simular</button> <button class="b ixCa" data-n="${p.n}">Cargar</button>` : '' }], P.pasos)}
            <div class="acciones"><button class="b sec" id="ixSiT">Simular todo</button><button class="b" id="ixCaT">Cargar todo</button></div><div id="ixM3"></div><div id="ixDet"></div>
            <h3>Tomar el control de las órdenes</h3><p class="mini">Lo que se trae de otro sistema queda de <b>solo lectura</b>: ese sistema sigue siendo el dueño y cada carga nueva lo actualiza. Cuando este nodo pase a ser el lugar de trabajo, tomá el control: las órdenes traídas se pueden atender y cerrar acá, y una carga posterior ya no las pisa. No se puede deshacer.</p>
            <div class="acciones"><button class="b sec" id="ixTcA">Tomar el control de las órdenes abiertas</button><button class="b sec" id="ixTcT">…de todas</button></div><div id="ixM6"></div>`
            : '<p>Este paquete no trae traducción: el nodo lo verificó y lo guarda, pero no sabe a qué corresponde cada tabla. Pedile al otro sistema una versión que exporte <code>traduccion.json</code>, o cargá las tablas una por una desde Migración (planillas del paquete).</p>'}</div>`;
        const correr = async (n, simular) => {
          const el = $('#ixR' + n, zp); let desde = 0, r, ultimo;
          do { el.innerHTML = `<span class="mini">${simular ? 'Simulando' : 'Cargando'}… ${desde ? 'fila ' + num(desde) : ''}</span>`; r = await api('POST', 'm/intercambio/traducir', { id: E.id, paso: n, simular, desde }); ultimo = r; desde = r.sigue; } while (r.sigue !== null && r.sigue !== undefined);
          el.innerHTML = `${simular ? '<span class="et gris">Simulación</span>' : '<span class="et verde">Carga</span>'} ${resumen(r.total.cuenta)}`; E.log[n] = ultimo; detalle(); return r; };
        const detalle = () => { const d = $('#ixDet', zp); if (!d) return;
          d.innerHTML = Object.entries(E.log).map(([n, r]) => { const p = P.pasos[n]; const se = Object.entries(r.sin_equivalencia || {}); const us = r.usuarios || [];
            return (r.errores && r.errores.length) || se.length || us.length || r.listas_nuevas ? `<details class="desp"><summary><span class="mas">＋</span>${h(p.titulo)}: detalle</summary><div class="desp-c">
              ${se.map(([l, v]) => `<p><b>Sin equivalencia (${h(l)})</b>: ${Object.entries(v).map(([k, c]) => `${h(k)} (${num(c)})`).join(' · ')}</p>`).join('')}
              ${se.length ? '<p class="mini">Las equivalencias se completan en Configuración › Migración › Equivalencias y se vuelve a correr el paso.</p>' : ''}
              ${r.listas_nuevas && Object.keys(r.listas_nuevas).length ? `<p>Valores de listas que ${r.simulada ? 'se crearían' : 'se crearon'}: ${Object.entries(r.listas_nuevas).map(([k, c]) => `${h(k)} (${num(c)})`).join(' · ')}</p>` : ''}
              ${r.ajustes ? `<p>Existencias: ${num(r.ajustes.suben)} suben y ${num(r.ajustes.bajan)} bajan${r.simulada ? '' : ` (${num(r.ajustes.comprobantes)} comprobantes de ajuste)`}.</p>` : ''}
              ${us.length ? `<p>Usuarios ${r.simulada ? 'que se crearían' : 'creados'} (sin clave: ponésela en Usuarios o que cada uno use «Olvidé mi contraseña»):</p>${tabla([{ t: 'Usuario', v: (u) => u.usuario }, { t: 'Nombre', v: (u) => u.nombre }, { t: 'Rol', v: (u) => u.rol }], us)}` : ''}
              ${r.errores && r.errores.length ? `<h3>Primeros errores</h3>${tabla([{ t: 'Fila del origen', v: (e) => e.fila }, { t: 'Motivo', v: (e) => e.motivo }], r.errores)}` : ''}</div></details>` : ''; }).join(''); };
        const uno = async (n, simular) => { if (E.ocupado) return; if (!simular && !confirm(`Se van a cargar en este nodo los datos de «${P.pasos[n].titulo}». No se borra nada y se puede repetir. ¿Continuar?`)) return;
          ocupar(true); try { await correr(n, simular); $('#ixM3', zp).innerHTML = ''; } catch (x) { aviso($('#ixM3', zp), 'mal', x.message); } ocupar(false); };
        const todos = async (simular) => { if (E.ocupado) return; if (!simular && !confirm('Se van a cargar en este nodo TODOS los pasos, en orden. No se borra nada y se puede repetir. ¿Continuar?')) return;
          ocupar(true); const m = $('#ixM3', zp);
          try { for (const p of P.pasos) { if (!p.conocido || p.falta_modulo) continue; aviso(m, 'info', `${simular ? 'Simulando' : 'Cargando'} «${p.titulo}» (paso ${p.n + 1} de ${P.pasos.length})…`); await correr(p.n, simular); }
            aviso(m, 'ok', simular ? 'Simulación terminada: no se escribió nada. Revisá los resultados y, si están bien, «Cargar todo».' : 'Carga terminada. Ya se puede trabajar con estos datos.'); }
          catch (x) { aviso(m, 'mal', x.message); } ocupar(false); };
        $$('.ixSi', zp).forEach((b) => b.onclick = () => uno(+b.dataset.n, true)); $$('.ixCa', zp).forEach((b) => b.onclick = () => uno(+b.dataset.n, false));
        const st = $('#ixSiT', zp); if (st) { st.onclick = () => todos(true); $('#ixCaT', zp).onclick = () => todos(false); }
        const control = async (cuales) => { if (E.ocupado) return; const m = $('#ixM6', zp);
          try { const s = await api('POST', 'm/intercambio/control', { cuales, simular: true });
            if (!s.quedan) { aviso(m, 'info', 'No hay órdenes traídas pendientes de adoptar.'); return; }
            if (!confirm(`${num(s.quedan)} órdenes traídas van a pasar a gestionarse en este nodo. Las próximas cargas desde el otro sistema ya no las van a actualizar. No se puede deshacer. ¿Continuar?`)) return;
            ocupar(true); let r, n = 0; do { r = await api('POST', 'm/intercambio/control', { cuales, simular: false }); n += r.adoptadas; aviso(m, 'info', `Adoptando… ${num(n)} de ${num(s.quedan)}`); } while (r.quedan > 0 && r.adoptadas > 0);
            ocupar(false); aviso(m, 'ok', `${num(n)} órdenes pasaron a gestionarse en este nodo.`); }
          catch (x) { ocupar(false); aviso(m, 'mal', x.message); } };
        const ta = $('#ixTcA', zp); if (ta) { ta.onclick = () => control('abiertas'); $('#ixTcT', zp).onclick = () => control('todas'); }
        detalle();
      };
      const verificar = async (id) => { let r; do { r = await api('POST', 'm/intercambio/verificar', { id }); aviso($('#ixM1', z), 'info', `Verificando: archivo ${num(r.hechos)} de ${num(r.archivos)}…`); } while (r.fase !== 'verificado'); $('#ixM1', z).innerHTML = ''; return r; };
      $('#ixSub', z).onclick = async () => { const f = $('#ixArc', z).files[0], m = $('#ixM1', z); if (!f) { aviso(m, 'mal', 'Elegí primero el archivo .zip.'); return; } if (E.ocupado) return;
        ocupar(true); E.log = {};
        try { let id = '';
          for (let i = 0; i < f.size; i += PARTE) { aviso(m, 'info', `Subiendo al nodo… ${Math.round(i * 100 / f.size)} % de ${peso(f.size)}`); id = (await api('POST', 'm/intercambio/subir', { id, nombre: f.name, b64: b64(await f.slice(i, i + PARTE).arrayBuffer()) })).id; }
          await api('POST', 'm/intercambio/abrir', { id }); await verificar(id); E.id = id; ocupar(false); Nucleo.ir('configuracion'); }
        catch (x) { ocupar(false); aviso(m, 'mal', x.message); } };
      $$('.ixVer', z).forEach((b) => b.onclick = () => { if (E.ocupado) return; E.id = b.dataset.id; E.log = {}; Nucleo.ir('configuracion'); });
      $$('.ixQ', z).forEach((b) => b.onclick = async () => { if (E.ocupado || !confirm('¿Quitar este paquete del nodo? Lo ya cargado queda; el archivo se borra y no se puede deshacer.')) return;
        try { await api('POST', 'm/intercambio/quitar', { id: b.dataset.id }); if (E.id === b.dataset.id) E.id = null; Nucleo.ir('configuracion'); } catch (x) { aviso($('#ixM1', z), 'mal', x.message); } });
      await pintar();
    }

    if (E.sub === 'exportar') {
      const tot = Object.values(S.bases).reduce((a, b) => ({ t: a.t + b.tablas, f: a.f + b.filas, y: a.y + b.bytes, x: a.x + b.fuera }), { t: 0, f: 0, y: 0, x: 0 });
      z.innerHTML = `<div class="tarjeta"><h2>Exportar este nodo</h2><p class="mini">Arma un .zip con las bases del nodo: la estructura, los datos de cada tabla en MySQL comprimido y una planilla por base. Sirve para llevar los datos a otro sistema, para analizarlos en una planilla o como copia de lectura. No reemplaza al respaldo del nodo (ese incluye claves y se restaura completo). El paquete no lleva claves ni tokens.</p>
          <p>Hay ${num(tot.t)} tablas con unas ${num(tot.f)} filas (${peso(tot.y)}). ${num(tot.x)} no van en la exportación común: historial de mediciones y del bus (van si marcás la casilla), colas internas y claves (no van nunca).</p>
          <label class="fchk"><input type="checkbox" id="ixCr"> Incluir el historial de mediciones y eventos (archivo más grande)</label>
          <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px"><input id="ixEt" maxlength="80" placeholder="Nota para reconocer el paquete (opcional)" style="flex:1 1 240px;width:auto"><button class="b" id="ixEx">Exportar</button></div><div id="ixM4"></div></div>
        ${S.origenes.length ? `<div class="tarjeta"><h2>Paquete de vuelta</h2><p class="mini">Para un sistema del que ya trajiste datos: arma un paquete solo con las órdenes traídas de ahí que alguien cambió en este nodo, con las columnas y los valores que ese sistema dijo aceptar. Allá se importa en modo «actualizar». Las órdenes nacidas en este nodo no van.</p>
          ${tabla([{ t: 'Sistema', v: (o) => o.sistema }, { t: 'Traducción guardada', v: (o) => fecha(o.guardado) }, { t: '', html: true, v: (o) => `<button class="b ixVu" data-k="${h(o.clave)}">Armar paquete de vuelta</button>` }], S.origenes)}<div id="ixM5"></div></div>` : ''}
        <div class="tarjeta"><h2>Paquetes exportados</h2>${hechos.length ? tabla([{ t: 'Fecha', v: (p) => fecha(p.creado) }, { t: 'Quién', v: (p) => p.por }, { t: 'Qué es', html: true, v: (p) => `${p.motivo === 'vuelta' ? '<span class="et azul">vuelta</span> ' : ''}${h(p.etiqueta || '')}${p.opciones && p.opciones.crudo ? ' <span class="et gris">con historial</span>' : ''}` },
            { t: 'Filas', v: (p) => num(p.filas) }, { t: 'Tamaño', v: (p) => p.fase === 'listo' ? peso(p.bytes) : 'sin terminar' },
            { t: '', html: true, v: (p) => `${p.fase === 'listo' ? `<a class="b sec" href="api/m/intercambio/descargar/${p.id}" download>Descargar</a>` : `<button class="b sec ixSe" data-id="${p.id}">Continuar</button>`} <button class="b peligro ixQ" data-id="${p.id}" title="Quitar del nodo">✕</button>` }], hechos) : '<p class="mini">Todavía no se exportó ningún paquete.</p>'}</div>`;
      const pasos = async (id) => { const m = $('#ixM4', z); let r;
        do { r = await api('POST', 'm/intercambio/paso', { id }); aviso(m, 'info', r.fase === 'datos' ? `Exportando: tabla ${num(r.tablas_listas + 1)} de ${num(r.tablas)} · ${num(r.filas)} filas…` : r.fase === 'xlsx' ? 'Armando las planillas…' : 'Armando el .zip…'); if (r.ocupado) await new Promise((ok) => setTimeout(ok, 1500)); } while (r.fase !== 'listo');
        return r; };
      const exportar = async (id) => { if (E.ocupado) return; ocupar(true);
        try { if (!id) id = (await api('POST', 'm/intercambio/exportar', { crudo: $('#ixCr', z).checked, etiqueta: $('#ixEt', z).value })).id; await pasos(id); ocupar(false); Nucleo.ir('configuracion'); }
        catch (x) { ocupar(false); aviso($('#ixM4', z), 'mal', x.message); } };
      $('#ixEx', z).onclick = () => exportar(null);
      $$('.ixSe', z).forEach((b) => b.onclick = () => exportar(b.dataset.id));
      $$('.ixVu', z).forEach((b) => b.onclick = async () => { if (E.ocupado) return; ocupar(true); const m = $('#ixM5', z);
        try { const r = await api('POST', 'm/intercambio/vuelta', { sistema: b.dataset.k }); ocupar(false);
          if (!r.ordenes) aviso(m, 'info', 'No hay órdenes traídas de ese sistema que se hayan cambiado en este nodo: el paquete salió vacío.'); else Nucleo.ir('configuracion'); }
        catch (x) { ocupar(false); aviso(m, 'mal', x.message); } });
      $$('.ixQ', z).forEach((b) => b.onclick = async () => { if (E.ocupado || !confirm('¿Quitar este paquete del nodo? No se puede deshacer.')) return;
        try { await api('POST', 'm/intercambio/quitar', { id: b.dataset.id }); Nucleo.ir('configuracion'); } catch (x) { aviso($('#ixM4', z), 'mal', x.message); } });
    }
  } });
})();
