<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
// SPDX-FileCopyrightText: 2026 Proyecto iProy y colaboradores
// Aplicación de gestión del nodo: una sola página. Tablero con accesos rápidos por categoría, widgets de los módulos,
// barra superior con navegación, menú lateral, perfil del usuario (fondo propio) y configuración institucional (logo y fondos).
header('Cache-Control: no-store');
header('X-Frame-Options: SAMEORIGIN');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; frame-ancestors 'self'");
$p = json_decode((string) @file_get_contents(dirname(__DIR__, 2) . '/producto.json'), true) ?: ['nombre' => 'iProy'];
$c = ($p['colores'] ?? []) + ['primario' => '#0d47a1', 'secundario' => '#1e88e5', 'claro' => '#e3f0fd'];
$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$v = $e($p['version'] ?? '1');
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($p['nombre']) ?></title>
<link rel="icon" href="logo.png">
<link rel="manifest" href="manifest.php">
<meta name="theme-color" content="<?= $e($c['primario']) ?>">
<link rel="apple-touch-icon" href="logo.png">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="<?= $e($p['nombre']) ?>">
<style>
:root{--az:<?= $e($c['primario']) ?>;--az3:<?= $e($c['secundario']) ?>;--cel:<?= $e($c['claro']) ?>;--fondo:#f3f6fb;--borde:#dde6f1;--txt:#16263a;--gris:#5f6f84;--ok:#2e7d32;--mal:#c62828;--ama:#ef6c00;
--sombra:0 1px 2px rgba(16,38,70,.06),0 4px 14px rgba(16,38,70,.06);--sombra2:0 10px 28px rgba(16,38,70,.16);--r:14px;--op:.82;--grad:linear-gradient(135deg,var(--az3),var(--az));--sobre:#fff}
.colprev{border-radius:14px;padding:16px 18px;color:var(--sobre);background:var(--gradc,var(--grad));display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin:12px 0;border:1px solid var(--borde)}.colprev b{font-size:16px}.colprev span{opacity:.9;font-size:13px;flex:1}
.colmodo{display:flex;gap:8px;flex-wrap:wrap;margin:6px 0 12px}.colpre{display:flex;gap:8px;flex-wrap:wrap}.colpre button{display:inline-flex;align-items:center;gap:7px;border:1px solid var(--borde);background:#fff;border-radius:999px;padding:4px 12px 4px 5px;font:inherit;font-size:12.5px;cursor:pointer}.colpre button:hover{border-color:var(--az3)}.colpre i{width:26px;height:20px;border-radius:999px;border:1px solid rgba(0,0,0,.12)}
.colpar{display:flex;gap:8px;align-items:center}.colpar input[type=color]{width:52px;min-width:52px;padding:2px;cursor:pointer}.colpar input[type=text]{font-family:ui-monospace,Menlo,monospace}
*{box-sizing:border-box}html,body{height:100%}
body{margin:0;font:14.5px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans",sans-serif;color:var(--txt);background:var(--fondo) center/cover fixed no-repeat}
button{font:inherit}a{color:var(--az3)}
svg.i{width:20px;height:20px;stroke:currentColor;fill:none;stroke-width:2;stroke-linecap:round;stroke-linejoin:round;flex:none}
/* ---------- capa sobre el fondo elegido (como los temas de Gmail) ---------- */
#capa{min-height:100vh;background:rgba(243,246,251,var(--op))}
/* ---------- barra superior ---------- */
.barra{position:sticky;top:0;z-index:15;display:flex;align-items:center;gap:12px;padding:10px 18px;background:rgba(255,255,255,.92);backdrop-filter:blur(10px);border-bottom:1px solid var(--borde)}
.ib{display:inline-grid;place-items:center;width:36px;height:36px;border-radius:10px;border:1px solid var(--borde);background:#fff;color:var(--txt);cursor:pointer;transition:background .15s,transform .15s}
.ib:hover{background:var(--cel)}.ib:active{transform:scale(.95)}.ib:disabled{opacity:.4;cursor:default}.ib.sin{border:0;background:transparent}
.tit{min-width:0}.tit b{display:block;font-size:17px;line-height:1.15;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.tit small{color:var(--gris);font-size:12.5px}
.navb{display:flex;gap:6px}
.der{margin-left:auto;display:flex;align-items:center;gap:10px}
.pildora{display:inline-flex;align-items:center;gap:7px;border:1px solid #b7dfbd;background:#eef9ef;color:#1b5e20;border-radius:999px;padding:5px 12px;font-weight:600;font-size:13px;cursor:pointer}
.pildora::before{content:"";width:8px;height:8px;border-radius:50%;background:#2e7d32;box-shadow:0 0 0 3px rgba(46,125,50,.15)}
.menuu{position:absolute;right:18px;top:56px;background:#fff;border:1px solid var(--borde);border-radius:12px;box-shadow:var(--sombra2);padding:6px;min-width:220px;display:none;z-index:30}
.menuu.abierto{display:block}.menuu button,.menuu a{display:flex;gap:10px;align-items:center;width:100%;border:0;background:none;padding:9px 10px;border-radius:8px;cursor:pointer;color:var(--txt);text-align:left;text-decoration:none;font:inherit;box-sizing:border-box}
.menuu button:hover,.menuu a:hover{background:var(--cel)}.menuu hr{border:0;border-top:1px solid var(--borde);margin:4px 0}
/* ---------- menú lateral ---------- */
.lateral{position:fixed;inset:0 auto 0 0;width:290px;max-width:86vw;background:#fff;z-index:40;transform:translateX(-102%);transition:transform .25s ease;box-shadow:var(--sombra2);display:flex;flex-direction:column}
.lateral.abierto{transform:none}
.lateral .cab{display:flex;gap:10px;align-items:center;padding:16px;border-bottom:1px solid var(--borde)}
.lateral .cab img{width:42px;height:42px;object-fit:contain;border-radius:10px;background:#fff;border:1px solid var(--borde)}
.lateral .cab b{display:block;line-height:1.15}.lateral .cab small{color:var(--gris)}
.lateral nav{overflow-y:auto;padding:8px;flex:1}
.lateral h6{margin:12px 8px 4px;font-size:11px;letter-spacing:.06em;text-transform:uppercase;color:var(--gris);display:flex;align-items:center;gap:6px}
.lateral h6 i{width:7px;height:7px;border-radius:50%}
.lateral nav button{display:flex;gap:10px;align-items:center;width:100%;border:0;background:none;padding:8px 10px;border-radius:9px;cursor:pointer;color:var(--txt);text-align:left}
.lateral nav button:hover,.lateral nav button.activo{background:var(--cel);color:var(--az)}
.velo{position:fixed;inset:0;background:rgba(16,38,70,.28);z-index:35;display:none}.velo.abierto{display:block}
/* ---------- contenido ---------- */
main{padding:22px 22px 10px;max-width:1360px;margin:0 auto;min-width:0}
.saludo h1{margin:0;font-size:24px;letter-spacing:-.01em}.saludo p{margin:4px 0 0;color:var(--gris)}
.secc{margin:22px 0 10px;font-size:12px;letter-spacing:.07em;text-transform:uppercase;color:var(--gris);font-weight:700}
/* tarjetas KPI estilo «Resumen» */
.kpis{display:grid;grid-template-columns:repeat(auto-fill,minmax(178px,1fr));gap:10px}
.kpi{position:relative;display:flex;gap:10px;align-items:center;padding:9px 12px;border-radius:var(--r);border:1px solid var(--borde);background:linear-gradient(150deg,#fff 35%,color-mix(in srgb,var(--kc,var(--az3)) 16%,#fff) 100%);box-shadow:var(--sombra);transition:transform .18s,box-shadow .18s}
.kpi:hover{transform:translateY(-3px);box-shadow:var(--sombra2)}
.kpi.kclic{cursor:pointer}.kpi.kclic:focus-visible{outline:2px solid var(--kc,var(--az3));outline-offset:2px}.kpi.activo{border-color:var(--kc,var(--az3));box-shadow:0 0 0 2px color-mix(in srgb,var(--kc,var(--az3)) 35%,transparent),var(--sombra)}
.chips{display:flex;flex-wrap:wrap;gap:6px}.chips label{display:inline-flex;align-items:center;gap:6px;border:1px solid var(--borde);border-radius:999px;padding:5px 11px;background:#fff;cursor:pointer;font-weight:600;font-size:13px;color:var(--gris);margin:0}.chips label:has(input:checked){background:var(--cel);border-color:var(--az3);color:var(--az)}.chips input{width:auto;margin:0}
.senales{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,230px),1fr));gap:12px}
.senal{position:relative;border:1px solid var(--borde);border-left:5px solid var(--sc,#43a047);border-radius:var(--r);background:linear-gradient(150deg,#fff 40%,color-mix(in srgb,var(--sc,#43a047) 10%,#fff));padding:11px 13px 9px;cursor:pointer;box-shadow:var(--sombra);transition:transform .18s,box-shadow .18s;text-align:left;font:inherit;color:inherit;width:100%}
.senal:hover{transform:translateY(-2px);box-shadow:var(--sombra2)}.senal:focus-visible{outline:2px solid var(--sc,#43a047);outline-offset:2px}
.senal .st{display:flex;justify-content:space-between;gap:8px;align-items:start}.senal .st b{font-size:13.5px;color:var(--az);line-height:1.25}.senal .sv{font-size:28px;font-weight:700;line-height:1.15;color:color-mix(in srgb,var(--sc,#43a047) 55%,#102a43);margin:4px 0 0;font-variant-numeric:tabular-nums}
.senal .sv small{font-size:14px;font-weight:600;color:var(--gris);margin-left:4px}.senal .sp{font-size:11.5px;color:var(--gris);display:flex;justify-content:space-between;gap:8px;margin-top:2px}.senal svg.chispa{display:block;width:100%;height:34px;margin-top:6px}
.curva{width:100%;height:auto;display:block;touch-action:pan-y}.curva text{font-size:11px;fill:#607d8b}.lect{display:flex;gap:14px;flex-wrap:wrap;font-size:13px;color:var(--gris);min-height:20px;margin:4px 0 0}.lect b{color:var(--az)}
.editor-s{display:grid;gap:8px}.editor-s .es{display:grid;grid-template-columns:auto 1fr;gap:8px 10px;align-items:start;border:1px solid var(--borde);border-radius:10px;padding:8px 10px;background:#fff}.editor-s .es.on{border-color:var(--az3);background:var(--cel)}
.editor-s .es input[type=checkbox]{width:auto;margin-top:4px}.editor-s .ec{display:none;grid-template-columns:2fr 1fr 1fr;gap:6px;margin-top:6px}.editor-s .es.on .ec{display:grid}.editor-s .ec input{min-width:0}
button.chip{border:1px solid var(--borde);background:#fff;color:#33475b;border-radius:999px;padding:5px 12px;font:inherit;font-size:13px;font-weight:600;cursor:pointer;transition:background .15s,box-shadow .15s}button.chip:hover{box-shadow:0 2px 6px rgba(16,42,67,.12)}.cfil{display:grid;grid-template-columns:var(--cols,1fr 2fr auto);gap:8px 10px;align-items:center;padding:8px 4px;border-top:1px solid var(--borde);min-width:0}.cfil>*{min-width:0;overflow-wrap:anywhere}
@media(max-width:700px){.cfil{grid-template-columns:1fr}}
button.chip.activo{background:var(--az3);border-color:var(--az3);color:#fff}
.grid2.ggraf{grid-template-columns:repeat(auto-fill,minmax(min(100%,420px),1fr))}.ggraf .tarjeta{margin:0}.sab.kfit .kpis{grid-template-columns:repeat(auto-fit,minmax(min(100%,175px),1fr))}.graf svg{width:100%;height:auto;display:block;max-height:330px}.graf-g{stroke:#e3e9f1;stroke-width:1}.graf-e{font-size:13px;fill:#5b6b82}.graf-c{font-size:14px;font-weight:800;fill:#22324a}.graf-t{display:flex;gap:14px;align-items:center;flex-wrap:wrap}.graf-t svg{width:170px;flex:0 0 170px}.graf-ley{display:flex;flex-wrap:wrap;gap:6px 14px;font-size:12.5px;color:#43536b;margin-top:6px}.graf-ley span{display:inline-flex;align-items:center;gap:6px}.graf-ley i{width:11px;height:11px;border-radius:3px;display:inline-block}.graf-t .graf-ley{flex-direction:column;flex:1;min-width:160px}.graf rect,.graf path{transition:opacity .15s}.graf rect:hover,.graf path:hover{opacity:.78}
.barras{display:grid;gap:7px}.barras .br{display:grid;grid-template-columns:minmax(110px,190px) 1fr auto;gap:10px;align-items:center;font-size:13.5px}.barras .br i{display:block;height:14px;border-radius:7px;background:linear-gradient(90deg,var(--bc,var(--az3)),color-mix(in srgb,var(--bc,var(--az3)) 60%,#fff));min-width:3px}.barras .br b{font-variant-numeric:tabular-nums}.barras .br span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.rapidos{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 10px}.rapidos button{border:1px solid var(--borde);background:#fff;border-radius:999px;padding:5px 12px;cursor:pointer;font-weight:600;font-size:12.5px;color:var(--gris)}.rapidos button.activo{background:var(--cel);border-color:var(--az3);color:var(--az)}
.estr{color:#f9a825;letter-spacing:1px;white-space:nowrap}.estr.vacia{color:#b0bec5}.estrb{display:inline-flex;gap:2px}.estrb button{border:0;background:none;font-size:30px;line-height:1;cursor:pointer;color:#cfd8dc;padding:0 2px}.estrb button.on{color:#f9a825}
.sinred{position:fixed;left:50%;bottom:14px;transform:translateX(-50%);z-index:90;background:#fff8e1;border:1px solid #ffca28;color:#6d4c00;border-radius:999px;padding:7px 16px;font-size:13px;font-weight:600;box-shadow:var(--sombra2);max-width:calc(100vw - 24px);text-align:center}
.soloimp{display:none}@media print{.soloimp{display:block;padding:18px;font-size:13px;color:#000}.soloimp h1{font-size:19px;margin:0 0 4px}.soloimp table{width:100%;border-collapse:collapse;margin:8px 0}.soloimp td,.soloimp th{border:1px solid #999;padding:5px 8px;text-align:left;vertical-align:top}.soloimp th{width:28%;background:#eee}.soloimp .firmas{display:flex;gap:40px;margin-top:60px}.soloimp .firmas div{flex:1;border-top:1px solid #000;padding-top:4px;text-align:center;font-size:12px}}
@media (max-width:640px){.barras .br{grid-template-columns:minmax(80px,120px) 1fr auto}}
.herr{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 12px}.herr .b{display:inline-flex;gap:6px;align-items:center}.herr .b svg{width:15px;height:15px}.herr .sep{flex:1}.herr .cuenta{font-size:12.5px;color:var(--gris)}
.kpi .ico{width:34px;height:34px;border-radius:10px;display:grid;place-items:center;color:#fff;background:linear-gradient(135deg,var(--kc,var(--az3)),color-mix(in srgb,var(--kc,var(--az3)) 70%,#000));flex:none;box-shadow:0 4px 10px color-mix(in srgb,var(--kc,var(--az3)) 35%,transparent)}
.kpi .ico svg{width:17px;height:17px}.kpi .tx{min-width:0;flex:1}.kpi b{overflow-wrap:anywhere}.kpi.klargo b{font-size:16.5px}.kpi.klargo2 b{font-size:14px}.kpi small{display:block;font-size:10.5px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;color:color-mix(in srgb,var(--kc,var(--az)) 75%,#000)}
.kpi b{display:block;font-size:20px;line-height:1.1;color:color-mix(in srgb,var(--kc,var(--az)) 70%,#000)}.kpi span{font-size:11.5px;color:var(--gris);display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.widget{margin-bottom:14px}
.tarjeta{background:#fff;border:1px solid var(--borde);border-radius:var(--r);padding:16px;margin-bottom:14px;box-shadow:var(--sombra);min-width:0;overflow-x:auto}
.tarjeta h2{font-size:15.5px;margin:0 0 12px;color:var(--az)}
/* accesos rápidos */
.buscar{display:flex;gap:12px;flex-wrap:wrap;align-items:center;margin-bottom:12px}
.caja{position:relative;flex:0 1 420px}.caja svg{position:absolute;left:12px;top:50%;transform:translateY(-50%);color:var(--gris)}
.caja input{padding-left:40px;border-radius:12px;background:#fff;min-height:42px}.caja kbd{position:absolute;right:10px;top:50%;transform:translateY(-50%);border:1px solid var(--borde);border-radius:6px;padding:0 6px;font-size:12px;color:var(--gris);background:#f7f9fc}
.recientes{display:flex;gap:8px;flex-wrap:wrap;align-items:center;font-size:13px;color:var(--gris)}
.chipr{display:inline-flex;gap:6px;align-items:center;border:1px solid var(--borde);background:#fff;border-radius:999px;padding:5px 12px;cursor:pointer;color:var(--txt);transition:border-color .15s,box-shadow .15s}
.chipr:hover{border-color:var(--az3);box-shadow:0 2px 8px rgba(30,136,229,.15)}.chipr svg{width:15px;height:15px}
.tile{position:relative}.tile .pin{position:absolute;top:6px;right:6px;width:24px;height:24px;display:grid;place-items:center;border-radius:8px;color:#9aa8b8;opacity:0;transition:opacity .15s,background .15s,color .15s}.tile .pin svg{width:15px;height:15px;transform:rotate(35deg)}
.tile:hover .pin,.tile:focus-within .pin,.tile .pin.on{opacity:1}.tile .pin:hover{background:#eaf2fb;color:var(--az)}.tile .pin.on{color:var(--az)}.tile .pin.on svg{transform:none;fill:currentColor}
.grupos.mios{grid-template-columns:1fr}.grupos.mios .grupo{--gc:var(--az)}.grupos[hidden]{display:none}.secc-acc .plegar.on{background:var(--az);color:#fff}.secc-acc .plegar svg{width:14px;height:14px}
@media (hover:none){.tile .pin{opacity:.55}}
.grupos{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,430px),1fr));gap:4px 28px}
.grupo h3{display:flex;align-items:center;gap:8px;margin:14px 0 8px;font-size:12.5px;color:var(--gris);font-weight:700}
.grupo h3 i{width:8px;height:8px;border-radius:50%;background:var(--gc)}.grupo h3 em{flex:1;height:1px;background:var(--borde)}.grupo h3 span{font-style:normal;font-weight:600;color:#9aa8b9}
.tiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:12px}
.tile{display:flex;align-items:center;gap:12px;padding:12px 14px;min-height:62px;border-radius:var(--r);border:1px solid var(--borde);background:#fff;cursor:pointer;text-align:left;color:var(--txt);font-weight:650;box-shadow:var(--sombra);transition:transform .18s,box-shadow .18s,border-color .18s}
.tile .ico{width:36px;height:36px;border-radius:10px;display:grid;place-items:center;color:#fff;background:linear-gradient(135deg,var(--gc),color-mix(in srgb,var(--gc) 68%,#000));flex:none;transition:transform .2s}
.tile .ico svg{width:19px;height:19px}.tile small{display:block;font-weight:400;color:var(--gris);font-size:12px;line-height:1.25}
.tile:hover{transform:translateY(-3px);box-shadow:var(--sombra2);border-color:color-mix(in srgb,var(--gc) 45%,var(--borde))}.tile:hover .ico{transform:scale(1.08) rotate(-3deg)}
.tile:focus-visible,.chipr:focus-visible,.ib:focus-visible{outline:3px solid color-mix(in srgb,var(--az3) 45%,transparent);outline-offset:2px}
.tile.oculto{display:none}
/* tablas, formularios y avisos */
table{width:100%;border-collapse:collapse;font-size:14px}
th{text-align:left;color:var(--gris);font-weight:600;border-bottom:2px solid var(--borde);padding:8px 7px;white-space:nowrap}
td{border-bottom:1px solid #edf2f8;padding:8px 7px;vertical-align:top}
tr.clic{cursor:pointer}tr.clic:hover{background:var(--cel)}
.et{display:inline-block;border-radius:999px;padding:1px 9px;font-size:12px;font-weight:600;background:var(--cel);color:var(--az3);white-space:nowrap}
.et.rojo{background:#fde7e7;color:var(--mal)}.et.nar{background:#fff1e0;color:var(--ama)}.et.ama{background:#fff8d6;color:#8a6d00}.et.verde{background:#e8f5e9;color:var(--ok)}.et.gris{background:#eceff1;color:#455a64}
.filtros{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;align-items:end}
label{display:block;font-size:12.5px;color:var(--gris);margin-bottom:3px;font-weight:600}
input,select,textarea{font:inherit;color:var(--txt);border:1px solid var(--borde);border-radius:10px;padding:8px 11px;background:#fff;min-height:40px;width:100%}
input:focus,select:focus,textarea:focus{outline:none;border-color:var(--az3);box-shadow:0 0 0 4px color-mix(in srgb,var(--az3) 16%,transparent)}
textarea{min-height:80px}input[type=range]{padding:0;min-height:0;accent-color:var(--az3)}
.grid2{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,220px),1fr));gap:12px}
/* ---------- formularios simétricos (1.6.0): 12 pistas; cada fila se completa, etiquetas de un renglón ---------- */
.form{min-width:0}.fgrid{display:grid;grid-template-columns:repeat(12,minmax(0,1fr));gap:12px 14px}.fcampo{min-width:0;display:flex;flex-direction:column;grid-column:span 12}
.fcampo>label{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.fcampo .req{color:var(--mal)}
.fayuda{display:block;margin-top:4px;font-size:12px;line-height:1.3;color:var(--gris)}
.fnum{display:flex;align-items:stretch}.fnum input{border-top-right-radius:0;border-bottom-right-radius:0}.fnum input:only-child{border-radius:10px}
.fnum span{display:grid;place-items:center;padding:0 10px;border:1px solid var(--borde);border-left:0;border-radius:0 10px 10px 0;background:var(--cel);color:var(--gris);font-size:13px;white-space:nowrap}
.fbus{margin-bottom:6px}.fbus input{min-height:34px;padding:6px 10px;font-size:13px;background:#f8fbff}
/* 1.8.1 · lista con buscador (autocompletar) */
.combo{position:relative}.combo-on>select{position:absolute!important;width:1px!important;height:1px!important;padding:0!important;margin:0!important;border:0!important;opacity:0;pointer-events:none;clip:rect(0 0 0 0);overflow:hidden}
.combo-on>.fbus{margin-bottom:0}.combo-on>.fbus input,.lin-ins.combo-on>input[type=search]{min-height:40px;font-size:14px;background:#fff}
.combo-l{position:absolute;z-index:40;left:0;right:0;top:calc(100% + 4px);max-height:300px;overflow:auto;margin:0;padding:4px;list-style:none;background:#fff;border:1px solid var(--borde);border-radius:10px;box-shadow:0 10px 28px rgba(16,42,67,.16)}
.lin-ins>.combo-l{top:44px}.combo-l li{padding:7px 10px;border-radius:7px;font-size:13.5px;line-height:1.3;cursor:pointer;color:#22324a}
.combo-l li.act,.combo-l li:hover{background:color-mix(in srgb,var(--az3) 12%,#fff)}.combo-l li.sel{font-weight:700}
.combo-l li.combo-mas{cursor:default;color:var(--gris);font-size:12px;background:none}.combo-mal{border-color:var(--mal)!important}
.fchk{display:flex;align-items:center;gap:8px;min-height:40px;font-weight:500;color:var(--txt)}.fchk input{width:18px;height:18px;min-height:0}
.fotro{margin-top:8px;padding:10px;border:1px dashed var(--az3);border-radius:10px;background:var(--cel)}.fotro-in{display:flex;gap:8px;flex-wrap:wrap}.fotro-in input{flex:1 1 180px}.fotro-in input.sig{flex:0 1 90px;text-transform:uppercase}
.fmsg:empty{display:none}
/* bloque plegable «＋ Nuevo …» */
details.desp{border:1px solid var(--borde);border-radius:12px;background:#fbfdff;margin-top:14px}
details.desp>summary{list-style:none;cursor:pointer;display:flex;align-items:center;gap:10px;padding:11px 14px;font-weight:650;color:var(--az);border-radius:12px}
details.desp>summary::-webkit-details-marker{display:none}details.desp>summary:hover{background:var(--cel)}
details.desp .mas{display:grid;place-items:center;width:26px;height:26px;border-radius:8px;background:var(--grad);color:var(--sobre);font-weight:700;transition:transform .2s}
details.desp[open] .mas{transform:rotate(45deg)}.desp-c{padding:4px 14px 14px}
/* encabezado de tarjeta con acciones a la derecha */
.tcab{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px}.tcab h2{margin:0;flex:1;min-width:180px}
/* subpestañas dentro de un módulo */
.subp{display:flex;gap:6px;overflow-x:auto;margin:0 0 14px;padding-bottom:2px;scrollbar-width:thin}.subp button{flex:none;border:1px solid var(--borde);background:#fff;border-radius:999px;padding:7px 14px;cursor:pointer;font-weight:600;color:var(--gris);display:inline-flex;gap:6px;align-items:center}
.subp button.activo{background:var(--grad);border-color:transparent;color:var(--sobre)}.subp button em{font-style:normal;font-size:11.5px;background:rgba(0,0,0,.08);border-radius:999px;padding:0 7px}
.lineas td input,.lineas td select{min-height:36px}
.rolc{border:1px solid var(--borde);border-radius:12px;padding:10px 12px;background:#fbfdff}
.cats{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,230px),1fr));gap:10px}
.cat{text-align:left;border:1px solid var(--borde);background:#fff;border-radius:12px;padding:10px 12px;cursor:pointer;display:flex;flex-direction:column;gap:2px;transition:border-color .15s,box-shadow .15s}
.cat:hover{border-color:var(--az3)}.cat.sel{border-color:var(--az3);box-shadow:0 0 0 3px color-mix(in srgb,var(--az3) 22%,transparent)}
.cat small{color:var(--gris);font-size:11.5px}.cat span{font-size:12px;color:var(--gris)}.cat em{font-style:normal;font-weight:700;color:var(--az)}
button.b{border:0;border-radius:10px;padding:9px 16px;min-height:40px;font-weight:600;cursor:pointer;background:var(--grad);color:var(--sobre);display:inline-flex;align-items:center;gap:8px;justify-content:center;transition:filter .15s,transform .15s}
button.b:hover{filter:brightness(1.07)}button.b:active{transform:scale(.98)}
button.b.sec{background:#fff;color:var(--az3);border:1px solid var(--az3)}button.b.peligro{background:#fff;color:var(--mal);border:1px solid #e57373}
button.b:disabled{opacity:.5;cursor:default}
.acciones{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
.aviso{border-radius:10px;padding:10px 12px;margin:10px 0;font-size:14px}
.aviso.ok{background:#e8f5e9;color:var(--ok);border:1px solid #a5d6a7}.aviso.mal{background:#fdecea;color:var(--mal);border:1px solid #f5b5b1}.aviso.info{background:var(--cel);color:var(--az);border:1px solid var(--borde)}
/* 1.8.1 (parte 22) · ficha lateral: cabecera fija, cuerpo con su propio desplazamiento, la página de atrás quieta */
html.conpanel{overflow:hidden}
.panel{position:fixed;inset:0 0 0 auto;width:min(100%,clamp(560px,46vw,820px));display:flex;flex-direction:column;background:#fff;border-left:1px solid var(--borde);border-radius:20px 0 0 20px;
  box-shadow:-22px 0 56px rgba(16,38,70,.24),-2px 0 8px rgba(16,38,70,.10);overflow:hidden;z-index:45;padding:0;transform:translateX(104%);transition:transform .25s ease;visibility:hidden}
.panel.abierto{transform:none;visibility:visible}
.panel-cab{flex:none;display:flex;align-items:center;gap:10px;padding:14px 20px;border-bottom:1px solid var(--borde);background:linear-gradient(180deg,color-mix(in srgb,var(--az3) 10%,#fff),#fff);box-shadow:0 4px 14px rgba(16,38,70,.07);position:relative;z-index:2}
.panel-cab h2{margin:0;flex:1;min-width:0;color:var(--az);font-size:19px;line-height:1.25;overflow-wrap:anywhere}.panel-cab .b{flex:none;width:auto}
#pCuerpo{flex:1 1 auto;min-height:0;overflow-y:auto;overflow-x:hidden;overscroll-behavior:contain;-webkit-overflow-scrolling:touch;padding:18px 20px 64px;container-type:inline-size;scrollbar-width:thin;scrollbar-color:color-mix(in srgb,var(--az3) 45%,#fff) transparent;outline:none}
#pCuerpo::-webkit-scrollbar{width:10px}#pCuerpo::-webkit-scrollbar-thumb{background:color-mix(in srgb,var(--az3) 40%,#fff);border-radius:999px;border:2px solid #fff}
.panel-mas{position:absolute;left:0;right:0;bottom:0;height:44px;pointer-events:none;border-radius:0 0 0 20px;background:linear-gradient(180deg,rgba(255,255,255,0),rgba(16,38,70,.16));opacity:0;transition:opacity .2s;z-index:1}
.panel-mas::after{content:'▾  hay más abajo';position:absolute;left:20px;bottom:8px;font-size:11.5px;font-weight:700;color:var(--az);background:#fff;border:1px solid var(--borde);border-radius:999px;padding:2px 12px;box-shadow:0 2px 8px rgba(16,38,70,.16)}
.panel.hay-mas .panel-mas{opacity:1}
#pCuerpo>dl,#pCuerpo>form>dl{background:color-mix(in srgb,var(--az3) 4%,#fff);border:1px solid var(--borde);border-radius:14px;padding:14px 16px;box-shadow:0 1px 2px rgba(16,38,70,.05),0 6px 16px rgba(16,38,70,.05);grid-template-columns:minmax(110px,28%) 1fr;gap:8px 14px}
#pCuerpo dt{font-weight:600}
#pCuerpo h3{margin:20px 0 12px;padding-top:16px;border-top:1px solid var(--borde);font-size:15.5px;color:var(--az)}#pCuerpo>h3:first-child{margin-top:0;padding-top:0;border-top:0}
#pCuerpo input,#pCuerpo select,#pCuerpo textarea{box-shadow:0 1px 2px rgba(16,38,70,.05)}
#pCuerpo .acciones{margin-top:16px}#pCuerpo .tarjeta{box-shadow:0 1px 2px rgba(16,38,70,.05),0 6px 16px rgba(16,38,70,.06)}
@container (max-width:430px){#pCuerpo>dl,#pCuerpo>form>dl{grid-template-columns:1fr;gap:2px 0}#pCuerpo dd{margin-bottom:8px}}
@media (max-width:700px){.panel{width:100%;border-radius:0;border-left:0}.panel-cab{padding:12px 14px}#pCuerpo{padding:14px 14px 64px}.panel-mas{border-radius:0}}
@media (prefers-reduced-motion:reduce){.panel{transition:none}}
dl{display:grid;grid-template-columns:160px 1fr;gap:6px 10px;margin:0}dt{color:var(--gris);font-size:13px}dd{margin:0;overflow-wrap:anywhere}
.mini{font-size:12.5px;color:var(--gris)}
/* malla de la colmena (1.7.0): interruptor del hub propio y selector del modo de red */
.malla-ctl{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,320px),1fr));gap:14px;margin-top:6px;padding:14px;border:1px solid var(--borde);border-radius:12px;background:#fbfdff}
.malla-sw{display:flex;gap:12px;align-items:flex-start}.malla-h{font-size:13px;color:var(--gris);margin:16px 0 8px}
button.conm{flex:none;width:52px;height:30px;border-radius:999px;border:0;background:#b0bec5;position:relative;cursor:pointer;transition:background .2s;padding:0;margin-top:2px}
button.conm span{position:absolute;top:3px;left:3px;width:24px;height:24px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.3);transition:left .2s}
button.conm.si{background:var(--ok)}button.conm.si span{left:25px}button.conm:focus-visible{outline:3px solid color-mix(in srgb,var(--az3) 45%,transparent);outline-offset:2px}
.seg3{display:grid;grid-template-columns:repeat(3,1fr);border:1px solid var(--borde);border-radius:10px;overflow:hidden;background:#fff}
.seg3 button{border:0;border-right:1px solid var(--borde);background:#fff;padding:8px 6px;cursor:pointer;font-weight:650;color:var(--txt);min-height:52px;font-size:13.5px}
.seg3 button:last-child{border-right:0}.seg3 button small{display:block;font-weight:400;font-size:11px;color:var(--gris);margin-top:2px}.seg3 button:hover{background:var(--cel)}
.seg3 button.sel{color:#fff}.seg3 button.sel small{color:rgba(255,255,255,.9)}.seg3 button.sel.malla{background:var(--ok)}.seg3 button.sel.central{background:var(--ama)}.seg3 button.sel.aislado{background:var(--mal)}
code,pre{font-size:12.5px;background:var(--cel);padding:1px 5px;border-radius:5px}pre{padding:10px;overflow:auto;max-height:340px}
/* ---------- ingreso ---------- */
.ingreso{min-height:100vh;display:grid;place-items:center;padding:24px;background:center/cover no-repeat}
.vidrio{width:min(400px,100%);background:rgba(255,255,255,.88);backdrop-filter:blur(14px);border:1px solid rgba(255,255,255,.7);border-radius:22px;padding:28px 26px;box-shadow:0 20px 50px rgba(16,38,70,.25);animation:sube .45s ease}
@keyframes sube{from{opacity:0;transform:translateY(14px)}}
.vidrio .logo{display:block;margin:0 auto 10px;max-width:180px;max-height:96px;object-fit:contain}
.vidrio h1{text-align:center;font-size:19px;margin:6px 0 2px}.vidrio .sub{text-align:center;color:var(--gris);margin:0 0 18px;font-size:13.5px}
.campo{position:relative;margin-bottom:12px}.campo>svg{position:absolute;left:12px;bottom:11px;color:var(--gris)}.campo input{padding-left:40px}
.campo .ojo{position:absolute;right:6px;bottom:4px;border:0;background:none;cursor:pointer;color:var(--gris);padding:6px;display:grid;place-items:center}.campo input[type=password],.campo input[name=c]{padding-right:42px}
.vidrio .pie2{text-align:center;font-size:12px;color:var(--gris);margin-top:16px}
.enlace{display:block;margin:12px auto 0;border:0;background:none;color:var(--az3);font-weight:600;cursor:pointer;font-size:13.5px;text-decoration:underline;text-underline-offset:3px}
.rec-t{text-align:center;font-size:17px;margin:4px 0 10px;color:var(--az)}.rec-p{justify-content:center;flex-wrap:wrap;overflow:visible;gap:6px}.rec-p button{font-size:12.5px;padding:6px 11px}
.pasos p{margin:0 0 10px;font-size:13.5px}.pasos pre{white-space:pre-wrap;word-break:break-all}
.codigos{display:grid;grid-template-columns:repeat(2,1fr);gap:8px;margin:10px 0;font:600 16px/1.2 ui-monospace,Menlo,Consolas,monospace;letter-spacing:.06em}
.codigos span{border:1px dashed var(--az3);border-radius:8px;padding:8px;text-align:center;background:#fff}
.membrete{display:flex;gap:12px;align-items:center;border-bottom:2px solid #1e3a5f;padding-bottom:8px;margin-bottom:12px}.membrete img{height:54px;max-width:150px;object-fit:contain}.membrete b{display:block;font-size:16px;color:#1e3a5f}.membrete small{color:#555;font-size:11px}
    /* 1.8.1 (parte 14): plugins */
    .plugs{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:10px;margin:8px 0}
    .plug,.plrev{border:1px solid var(--borde,#d9dee3);border-left:4px solid #00838f;border-radius:10px;padding:10px 12px;background:rgba(127,127,127,.04)}
    .plug p,.plrev p{margin:6px 0}.plugc{display:flex;flex-wrap:wrap;gap:6px;align-items:center}
    .plrev{margin-top:8px}.plrev.mal{border-left-color:var(--mal,#c62828)}.plrev.ok{border-left-color:var(--ok,#2e7d32)}
    .plrev dl{display:grid;grid-template-columns:max-content 1fr;gap:3px 12px;margin:8px 0}.plrev dt{font-weight:600}.plrev dd{margin:0}.plrev ul{margin:4px 0 0 18px;padding:0}
.segui{list-style:none;margin:6px 0 10px;padding:0 0 0 12px;border-left:3px solid #c9d6e6}.segui li{margin:0 0 8px;padding-left:10px;position:relative}.segui li::before{content:'';position:absolute;left:-19px;top:5px;width:10px;height:10px;border-radius:50%;background:#1565c0;border:2px solid #fff}.segui b{font-size:13.5px}.segui span{color:#5f6b7a;font-size:12px}.segui div{color:#43536b;font-size:12.5px}
@media print{body *{visibility:hidden}.imprimible,.imprimible *{visibility:visible}.imprimible{position:absolute;left:0;top:0;width:100%}}
/* ---------- configuración, perfil y galería de fondos ---------- */
.candado{max-width:400px;margin:8vh auto;text-align:center}.candado .ico{width:52px;height:52px;border-radius:14px;display:grid;place-items:center;margin:0 auto 10px;color:#fff;background:linear-gradient(135deg,#37577a,#1c3550)}
.candado h2{margin:0 0 4px;color:var(--txt)}.candado p{color:var(--gris);margin:0 0 16px}
.pest{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px}.pest button{border:1px solid var(--borde);background:#fff;border-radius:999px;padding:7px 14px;cursor:pointer;font-weight:600;color:var(--gris)}
.pest button.activo{background:var(--az3);border-color:var(--az3);color:#fff}
.galeria{display:grid;grid-template-columns:repeat(auto-fill,minmax(112px,1fr));gap:10px}
.mini-fondo{aspect-ratio:16/10;border-radius:12px;border:2px solid transparent;cursor:pointer;background:center/cover;position:relative;box-shadow:var(--sombra);transition:transform .15s}
.mini-fondo:hover{transform:scale(1.04)}.mini-fondo.sel{border-color:var(--az3);box-shadow:0 0 0 3px color-mix(in srgb,var(--az3) 30%,transparent)}
.mini-fondo span{position:absolute;left:6px;bottom:5px;font-size:11px;font-weight:700;background:rgba(255,255,255,.85);border-radius:6px;padding:1px 6px;color:var(--txt)}
.mini-fondo.subir{display:grid;place-items:center;background:#fff;border:2px dashed var(--borde);color:var(--gris);font-size:12px;text-align:center}
.vista-logo{display:flex;gap:16px;align-items:center;flex-wrap:wrap}.vista-logo .marco{width:120px;height:120px;border-radius:16px;border:1px dashed var(--borde);display:grid;place-items:center;background:repeating-conic-gradient(#f3f6fb 0 25%,#fff 0 50%) 0/18px 18px}
.vista-logo img{max-width:104px;max-height:104px;object-fit:contain}
.orden-w{list-style:none;padding:0;margin:0}.orden-w li{display:flex;align-items:center;gap:10px;padding:8px 10px;border:1px solid var(--borde);border-radius:10px;margin-bottom:6px;background:#fff}
.orden-w li b{flex:1;font-weight:600}.orden-w input{width:auto;min-height:0}
/* ---------- resumen compacto y plegable ---------- */
.secc-btn{display:flex;align-items:center;justify-content:space-between}.plegar{border:0;background:none;color:var(--gris);font-size:12px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;display:inline-flex;gap:4px;align-items:center;cursor:pointer;border-radius:8px;padding:3px 8px}
.plegar:hover{background:var(--cel);color:var(--az)}.plegar svg{width:15px;height:15px}
#wids{display:grid;gap:10px;transition:opacity .2s}#wids.plegado{display:none}#wids .widget{margin:0}
/* ---------- «vista menú»: encabezado de color con los módulos arriba ---------- */
.cabm{position:sticky;top:0;z-index:15;color:var(--sobre);background:var(--gradc,linear-gradient(115deg,var(--az) 0%,var(--az3) 55%,#4fc3f7 100%));box-shadow:0 6px 20px color-mix(in srgb,var(--az) 30%,transparent);padding:12px 18px 0}
.cabm::after{content:"";position:absolute;right:0;top:-130px;width:260px;height:260px;border-radius:50%;background:radial-gradient(circle,rgba(255,255,255,.22),transparent 70%);pointer-events:none;animation:latido 7s ease-in-out infinite}
@keyframes latido{50%{transform:translate(-30px,20px) scale(1.12)}}
.cabm-fila{display:flex;align-items:center;gap:12px;flex-wrap:wrap;position:relative;z-index:3}
.cabm-logo{width:46px;height:46px;object-fit:contain;border-radius:12px;background:#fff;padding:4px;box-shadow:0 4px 12px rgba(0,0,0,.15);transition:transform .3s}.cabm-logo:hover{transform:rotate(-6deg) scale(1.06)}
.cabm-tit h1{margin:0;font-size:20px;line-height:1.15}.cabm-tit small{opacity:.88;font-size:12.5px}
.chipm{background:rgba(255,255,255,.18);border:1px solid rgba(255,255,255,.45);border-radius:999px;padding:3px 12px;font-size:12.5px}
.pildora.claro{background:rgba(255,255,255,.95)}
.navm{display:flex;gap:4px;margin-top:12px;overflow-x:auto;scrollbar-width:thin;position:relative;z-index:1}
.navm button{position:relative;display:inline-flex;align-items:center;gap:6px;border:0;background:transparent;color:#eef6ff;padding:10px 11px 11px;font-size:14px;border-radius:12px 12px 0 0;cursor:pointer;font-weight:650;white-space:nowrap;transition:background .2s,color .2s,transform .2s}
.navm button svg{width:18px;height:18px;transition:transform .25s}
.navm button::after{content:"";position:absolute;left:14px;right:14px;bottom:4px;height:3px;border-radius:3px;background:var(--gc);transform:scaleX(0);transition:transform .25s ease;filter:brightness(1.6) saturate(1.3)}
.navm button:hover{background:rgba(255,255,255,.16);transform:translateY(-2px)}.navm button:hover svg{transform:scale(1.15) rotate(-6deg)}.navm button:hover::after{transform:scaleX(1)}
.navm button.activo{background:var(--fondo);color:var(--az);transform:none;box-shadow:0 -4px 12px rgba(0,0,0,.06)}.navm button.activo::after{transform:scaleX(1);background:var(--gc);filter:none;bottom:0;left:0;right:0;height:3px;border-radius:0}
.navm button.activo svg{color:var(--gc)}.navm button[data-p=inicio].activo svg{color:var(--az3)}
.v-menu .menuu{top:64px}
/* 1.7.0: módulos agrupados por tipo con submenú; «Menú» único cuando no entran a lo ancho */
.navm .chev{width:14px;height:14px;opacity:.8;margin-left:-2px;transition:transform .2s}.navm [aria-expanded=true] .chev{transform:rotate(180deg)}
.navm .navtodo{display:none}.navm .navtodo.activo svg{color:var(--az3)}.navm.compacto .navg,.navm.compacto .navi{display:none}.navm.compacto .navtodo{display:inline-flex}
.navtodo small{font-weight:600;font-size:13px;opacity:.9;max-width:46vw;overflow:hidden;text-overflow:ellipsis}.navtodo small:not(:empty)::before{content:"· "}
.navd{position:absolute;z-index:20;background:#fff;color:var(--txt);border:1px solid var(--borde);border-radius:14px;box-shadow:0 14px 34px rgba(16,42,67,.22);padding:8px;max-height:min(72vh,580px);overflow:auto;animation:navd .16s ease-out}
.navd[hidden]{display:none}@keyframes navd{from{opacity:0;transform:translateY(-6px)}}
.navd-tit{display:flex;align-items:center;gap:8px;font-size:11.5px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:var(--gris);padding:6px 10px 8px}.navd-tit i{width:8px;height:8px;border-radius:50%;background:var(--gc)}
.navd-items{display:grid;gap:2px}.navd-items.dos{grid-template-columns:1fr 1fr}
.navd-items button{display:flex;gap:10px;align-items:flex-start;border:0;background:none;text-align:left;padding:9px 10px;border-radius:10px;cursor:pointer;color:var(--txt);font:inherit;transition:background .15s}
.navd-items button svg{width:20px;height:20px;flex:none;color:var(--gc);margin-top:1px}
.navd-items button b{display:block;font-size:14px;font-weight:650}.navd-items button small{display:block;color:var(--gris);font-size:12px;line-height:1.25;margin-top:1px}
.navd-items button:hover{background:var(--cel)}.navd-items button.activo{background:var(--cel);box-shadow:inset 3px 0 0 var(--gc)}.navd-items button.activo b{color:var(--az)}
.navd-g{border-bottom:1px solid var(--borde)}.navd-g:last-child{border-bottom:0}
.navd-g summary{list-style:none;display:flex;align-items:center;gap:10px;padding:12px 10px;cursor:pointer;font-weight:700;color:var(--az);border-radius:10px}
.navd-g summary::-webkit-details-marker{display:none}.navd-g summary:hover{background:var(--cel)}
.navd-g summary svg{width:20px;height:20px;color:var(--gc);flex:none}.navd-g summary span{flex:1}
.navd-g summary em{font-style:normal;font-size:12px;color:var(--gris);background:var(--cel);border-radius:999px;padding:0 8px}
.navd-g summary .chev{width:16px;height:16px;color:var(--gris);transition:transform .2s}.navd-g[open] summary .chev{transform:rotate(180deg)}
.navd-g .navd-items{padding:0 0 8px 8px}
@media (max-width:600px){.navd-items.dos{grid-template-columns:1fr}}
/* aviso de versión nueva (1.7.0) */
.aviso-act{position:fixed;right:16px;bottom:16px;z-index:50;display:flex;align-items:center;gap:10px;background:#fff;border:1px solid var(--borde);border-left:4px solid var(--ok);border-radius:12px;box-shadow:var(--sombra2);padding:10px 12px;max-width:calc(100vw - 32px);animation:navd .2s ease-out}
.aviso-act>svg{width:22px;height:22px;color:var(--ok);flex:none}.aviso-act .b{min-height:34px;padding:6px 12px}
/* lateral de la vista widgets: un grupo por tipo, plegable */
.lateral details.lgrupo{margin:1px 0}
.lateral details.lgrupo summary{list-style:none;display:flex;align-items:center;gap:8px;padding:10px;border-radius:9px;cursor:pointer;font-size:11.5px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:var(--gris)}
.lateral details.lgrupo summary::-webkit-details-marker{display:none}.lateral details.lgrupo summary:hover{background:var(--cel);color:var(--az)}
.lateral details.lgrupo summary i{width:8px;height:8px;border-radius:50%;background:var(--gc);flex:none}
.lateral details.lgrupo summary em{margin-left:auto;font-style:normal;font-weight:700;letter-spacing:0;background:var(--cel);border-radius:999px;padding:0 7px}
.lateral details.lgrupo summary .chev{width:15px;height:15px;transition:transform .2s}.lateral details.lgrupo[open] summary .chev{transform:rotate(180deg)}
.lateral details.lgrupo[open] summary{color:var(--az)}.lateral details.lgrupo button{padding-left:24px}
/* selector de vista */
.vistas{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:12px}
.vista-op{text-align:left;border:2px solid var(--borde);background:#fff;border-radius:14px;padding:12px;cursor:pointer;transition:transform .15s,box-shadow .15s,border-color .15s}
.vista-op:hover{transform:translateY(-3px);box-shadow:var(--sombra2)}.vista-op.sel{border-color:var(--az3);box-shadow:0 0 0 3px color-mix(in srgb,var(--az3) 25%,transparent)}
.vista-op b{display:block;margin-top:8px}.vista-op small{color:var(--gris);font-size:12px;line-height:1.3;display:block}
.vmini{display:block;height:84px;border-radius:10px;background:#f3f6fb;border:1px solid var(--borde);position:relative;overflow:hidden}
.vmini i{position:absolute;display:block;border-radius:4px}
.vmini.widgets i:nth-child(1){left:0;right:0;top:0;height:12px;background:#fff;border-bottom:1px solid var(--borde)}
.vmini.widgets i:nth-child(2){left:8px;top:20px;width:30%;height:18px;background:linear-gradient(135deg,#bbdefb,#e3f2fd)}
.vmini.widgets i:nth-child(3){left:38%;top:20px;width:30%;height:18px;background:linear-gradient(135deg,#ffe0b2,#fff3e0)}
.vmini.widgets i:nth-child(4){left:8px;right:8px;top:46px;height:30px;background:repeating-linear-gradient(90deg,#fff 0 30%,transparent 30% 34%);border-radius:6px}
.vmini.menu i:nth-child(1){left:0;right:0;top:0;height:30px;border-radius:0;background:linear-gradient(115deg,var(--az),var(--az3),#4fc3f7)}
.vmini.menu i:nth-child(2){left:8px;top:21px;width:60%;height:6px;background:repeating-linear-gradient(90deg,rgba(255,255,255,.85) 0 14%,transparent 14% 18%)}
.vmini.menu i:nth-child(3){left:8px;right:8px;top:38px;height:16px;background:#fff}
.vmini.menu i:nth-child(4){left:8px;right:8px;top:58px;height:18px;background:#fff}
footer{text-align:center;font-size:12px;color:var(--gris);padding:16px}
footer a{color:var(--az3)}
@media (max-width:760px){.navb{display:none}main{padding:12px}dl{grid-template-columns:1fr}table:not(.resp){display:block;overflow-x:auto}.tit small{display:none}.saludo h1{font-size:20px}
  .tarjeta{padding:14px 12px}.barra{padding:8px 12px}}
/* 1.6.0: stock — renglones de ingreso y egreso */
.sub-t{font-size:15px;color:var(--az);margin:16px 0 8px}.cod-prev{align-self:center}
.lineas{border:1px dashed #9cc3ec;border-radius:12px;padding:10px;margin:4px 0 12px;background:#f6faff}.lin-cab{margin-bottom:8px;color:var(--az)}
.lin{display:grid;grid-template-columns:minmax(0,1fr) 150px 150px 42px;gap:8px;align-items:start;margin-bottom:8px}
.lineas:not([data-ing="1"]) .lin{grid-template-columns:minmax(0,1fr) 170px 42px}
.lin-ins{display:flex;flex-direction:column;gap:4px;min-width:0}.lin-ins select{min-width:0}.lin-x{padding:9px 0;min-width:42px}
.lin-pie{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
/* Paneles tipo sábana (clase .sab en el contenedor del panel): columnas centradas, filas con realce, tarjetas compactas y sombras suaves */
.sab .kpis{grid-template-columns:repeat(auto-fill,minmax(138px,1fr));gap:8px;margin-bottom:12px}
.sab .kpi{padding:7px 11px;gap:9px;border-radius:12px;border-color:color-mix(in srgb,var(--kc,var(--az3)) 24%,var(--borde));background:linear-gradient(160deg,#fff 45%,color-mix(in srgb,var(--kc,var(--az3)) 11%,#fff) 100%);
  box-shadow:0 1px 2px rgba(16,42,67,.05),0 4px 14px rgba(16,42,67,.05);transition:transform .16s ease,box-shadow .16s ease,border-color .16s ease}
.sab .kpi:hover{transform:translateY(-2px);border-color:color-mix(in srgb,var(--kc,var(--az3)) 55%,var(--borde));box-shadow:0 2px 4px rgba(16,42,67,.07),0 12px 24px color-mix(in srgb,var(--kc,var(--az3)) 20%,transparent)}
.sab .kpi.activo{box-shadow:0 0 0 2px color-mix(in srgb,var(--kc,var(--az3)) 40%,transparent),0 8px 20px color-mix(in srgb,var(--kc,var(--az3)) 22%,transparent)}
.sab .kpi .ico{width:28px;height:28px;border-radius:9px}.sab .kpi .ico svg{width:15px;height:15px}
.sab .kpi b{font-size:17px}.sab .kpi small{font-size:9.5px;letter-spacing:.06em}
.sab .tarjeta{box-shadow:0 1px 2px rgba(16,42,67,.04),0 8px 26px rgba(16,42,67,.06);transition:box-shadow .2s ease}
.sab .tarjeta:hover{box-shadow:0 1px 3px rgba(16,42,67,.06),0 12px 32px rgba(16,42,67,.09)}
.sab tbody tr{transition:background-color .12s ease,box-shadow .12s ease}
.sab tbody tr:hover{background:#f2f7ff;box-shadow:inset 3px 0 0 var(--az3)}
.sab .b{transition:transform .12s ease,box-shadow .12s ease}.sab .b:hover:not(:disabled){transform:translateY(-1px);box-shadow:0 5px 12px rgba(16,42,67,.16)}
.sab select,.sab input{transition:border-color .12s ease,box-shadow .12s ease}.sab select:hover,.sab input:hover{border-color:color-mix(in srgb,var(--az3) 55%,var(--borde))}
.sab .et{box-shadow:0 1px 2px rgba(16,42,67,.12)}
.sab .nord{font-size:15px;color:var(--az);font-variant-numeric:tabular-nums}
@media (min-width:641px){.sab th,.sab td{text-align:center;vertical-align:middle}.sab td:nth-child(2){white-space:nowrap}.sab th{background:#f7fafd}.sab thead th:first-child{border-top-left-radius:10px}.sab thead th:last-child{border-top-right-radius:10px}}
@media (prefers-reduced-motion:reduce){.sab .kpi,.sab .b,.sab tbody tr,.sab .tarjeta{transition:none}.sab .kpi:hover,.sab .b:hover:not(:disabled){transform:none}}
/* 1.6.0: celular — indicadores de a dos, tablas como tarjetas, botones a todo el ancho */
@media (max-width:640px){
  .kpis{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}.kpi{padding:8px 9px;gap:8px}.kpi .ico{width:30px;height:30px}.kpi b{font-size:18px}.kpi span{white-space:normal;line-height:1.2}.kpis>.kpi:last-child:nth-child(odd),.tiles>.tile:last-child:nth-child(odd){grid-column:1/-1}
  .tiles{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}.tile{flex-direction:column;align-items:flex-start;gap:8px;padding:11px;min-height:0}.tile small{display:none}
  table.resp,table.resp tbody{display:block}table.resp thead{display:none}
  table.resp tr{display:block;padding:10px 12px;margin-bottom:8px;border:1px solid var(--borde);border-radius:12px;background:#fff;box-shadow:var(--sombra)}
  table.resp td{border:0;padding:3px 0;display:flex;gap:10px;align-items:baseline;overflow-wrap:anywhere}
  table.resp td::before{content:attr(data-l);flex:0 0 38%;color:var(--gris);font-size:12px;font-weight:600}
  table.resp td:first-child::before{display:none}table.resp td:first-child{font-weight:700;color:var(--az);font-size:15px;padding-bottom:5px;margin-bottom:3px;border-bottom:1px solid #edf2f8}
  table.resp td.vacio{display:none}table.resp td>*{min-width:0;max-width:100%}table.resp td>.tv{flex:1}table.resp .et{white-space:normal}
  .lin{grid-template-columns:minmax(0,1fr) minmax(0,1fr) 42px;background:#fff;border:1px solid var(--borde);border-radius:10px;padding:8px}
  .lineas:not([data-ing="1"]) .lin{grid-template-columns:minmax(0,1fr) 42px}.lin-ins{grid-column:1/-1}.lin-pie .b{width:100%}
  .tarjeta{overflow-x:visible}.acciones .b{flex:1 1 100%}.filtros>*{flex:1 1 100%}.filtros .b{width:100%}
  .pest{flex-wrap:nowrap;overflow-x:auto}.pest button{flex:none}.pest.rec-p{flex-wrap:wrap;overflow:visible}
}
/* ---------- 1.8.1 (parte 10) · kit de widgets al estilo del sistema anterior ---------- */
/* entrada suave de cada pantalla */
#main.entra>*{animation:entra .28s ease-out both}#main.entra>*:nth-child(2){animation-delay:.04s}#main.entra>*:nth-child(3){animation-delay:.08s}
@keyframes entra{from{opacity:0;transform:translateY(6px)}}
.tarjeta{transition:box-shadow .2s,border-color .2s}.tarjeta:hover{box-shadow:0 2px 4px rgba(16,38,70,.05),0 8px 22px rgba(16,38,70,.09)}
table tbody tr{transition:background-color .15s}
/* barra de filtros (audit_or del sistema anterior con la estética de iProy) */
.fbar{position:sticky;top:0;z-index:12;margin:0 0 12px;border-radius:16px;border:1px solid color-mix(in srgb,var(--az3) 22%,var(--borde));background:linear-gradient(135deg,rgba(255,255,255,.95),color-mix(in srgb,var(--az3) 6%,rgba(255,255,255,.92)));-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px);box-shadow:var(--sombra);transition:box-shadow .2s}
.fbar.pegada{box-shadow:0 10px 26px rgba(16,42,67,.16)}
.fbar-in{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:9px 12px}
.fbar-marca{display:flex;align-items:center;gap:10px;margin-right:4px;min-width:0}.fbar-marca b{display:block;font-size:15px;color:var(--az);line-height:1.15}.fbar-marca small{display:block;font-size:11.5px;color:var(--gris)}
.fbar-ico{width:36px;height:36px;border-radius:11px;display:grid;place-items:center;color:#fff;background:linear-gradient(135deg,var(--az3),color-mix(in srgb,var(--az3) 65%,#000));box-shadow:0 4px 12px color-mix(in srgb,var(--az3) 35%,transparent);flex:none}.fbar-ico svg{width:19px;height:19px}
.fbar-ctl{display:flex;align-items:center;gap:8px;flex-wrap:wrap;flex:1;min-width:0}
.fbar-esp{flex:1}
.fbar-b,.fbar-sel select,.fbar-q{height:36px;border-radius:11px;border:1px solid var(--borde);background:#fff;font:inherit;font-size:13px;color:var(--txt);transition:border-color .15s,box-shadow .15s,background-color .15s}
.fbar-b{display:inline-flex;align-items:center;gap:6px;padding:0 11px;cursor:pointer;position:relative}.fbar-b svg{width:16px;height:16px;color:var(--az3)}
.fbar-b:hover,.fbar-sel select:hover,.fbar-q:hover{border-color:color-mix(in srgb,var(--az3) 50%,var(--borde))}
.fbar-sel{position:relative;display:inline-flex}.fbar-sel select{padding:0 26px 0 10px;max-width:220px;min-width:120px;cursor:pointer}
.fdot{position:absolute;top:-3px;right:-3px;width:9px;height:9px;border-radius:50%;background:#fb8c00;border:2px solid #fff;display:none;pointer-events:none}
.fbar-b.on .fdot,.fbar-sel.on .fdot{display:block}.fbar-b.on,.fbar-sel.on select{border-color:color-mix(in srgb,var(--az3) 60%,var(--borde));background:color-mix(in srgb,var(--az3) 7%,#fff);font-weight:650}
.fbar-chip{height:36px;padding:0 12px;border-radius:18px;border:1px solid var(--borde);background:#fff;font:inherit;font-size:12.5px;font-weight:600;color:var(--gris);cursor:pointer;transition:all .15s;white-space:nowrap}.fbar-chip:hover{border-color:var(--az3);color:var(--az)}.fbar-chip.on{background:var(--az3);border-color:var(--az3);color:#fff;box-shadow:0 3px 10px color-mix(in srgb,var(--az3) 35%,transparent)}
.fbar-q{display:flex;align-items:center;gap:6px;padding:0 10px;flex:1 1 220px;min-width:180px}.fbar-q svg{width:16px;height:16px;color:var(--gris);flex:none}
.fbar-q input{border:0;outline:0;background:transparent;min-height:0;height:100%;padding:0;flex:1;width:100%;font:inherit;font-size:13px;box-shadow:none}
.fbar-q:focus-within,.fbar-sel select:focus-visible,.fbar-b:focus-visible{border-color:var(--az3);box-shadow:0 0 0 3px color-mix(in srgb,var(--az3) 22%,transparent);outline:0}
.fbar-cont{font-size:12px;font-weight:700;color:var(--az);background:color-mix(in srgb,var(--az3) 10%,#fff);border:1px solid color-mix(in srgb,var(--az3) 25%,var(--borde));border-radius:20px;padding:4px 10px;white-space:nowrap}.fbar-cont:empty{display:none}
.fbar button.b{height:36px;min-height:0;padding:0 12px;display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:650;border-radius:11px;width:auto}.fbar .b svg{width:15px;height:15px}
.fbar button.b.fbar-xls{background:linear-gradient(135deg,#2e7d32,#1b5e20);color:#fff;border:0}.fbar-ref{width:36px;height:36px}
.fbar-per{position:relative}
.fbar-pop{position:absolute;top:calc(100% + 6px);left:0;z-index:30;min-width:260px;padding:10px;border-radius:14px;border:1px solid var(--borde);background:#fff;box-shadow:0 16px 40px rgba(16,42,67,.2);animation:entra .15s ease-out}
.fbar-ats{display:grid;grid-template-columns:1fr 1fr;gap:6px;margin-bottom:10px}.fbar-ats button{border:1px solid var(--borde);background:#f7fafd;border-radius:9px;padding:7px 8px;font:inherit;font-size:12.5px;cursor:pointer;text-align:left}
.fbar-ats button:hover{border-color:var(--az3)}.fbar-ats button.sel{background:var(--az3);border-color:var(--az3);color:#fff;font-weight:700}
.fbar-fe{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:8px}.fbar-fe label{font-size:11.5px;color:var(--gris);font-weight:600}.fbar-fe input{width:100%;margin-top:3px}.fbar-pop .b{width:100%}
.fbar-mas{display:none;align-items:center;gap:6px;height:36px;padding:0 12px;border-radius:11px;border:1px solid var(--borde);background:#fff;font:inherit;font-size:13px;font-weight:650;cursor:pointer;margin-left:auto}.fbar-mas svg{width:16px;height:16px}.fbar-mas.on{border-color:var(--az3);color:var(--az)}.fbar-mas em{font-style:normal}
.vh{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
@media (max-width:760px){
  .fbar-mas{display:inline-flex}.fbar-ctl{display:none;flex-basis:100%}.fbar.abierta .fbar-ctl{display:flex}
  .fbar-ctl>*{flex:1 1 100%}.fbar-sel select{max-width:none;width:100%}.fbar-esp{display:none}.fbar-per .fbar-b{width:100%}.fbar-pop{right:0}
  .fbar .b{flex:1 1 calc(50% - 4px);justify-content:center}.fbar-ref{flex:0 0 36px}
}
/* widgets flotantes del inicio (resumen_widgets.js 1.2 del sistema anterior) */
.secc-acc{display:inline-flex;gap:4px}
#main.dwraiz{position:relative}
#wids.dwcapa{display:block;position:static;margin:0}
.dwfranja{position:relative;height:0;margin:4px 0 18px;border-top:1.5px dashed color-mix(in srgb,var(--az3) 35%,transparent)}
.dwfranja:hover,.dwfranja.mueve{border-top-style:solid;border-top-color:color-mix(in srgb,var(--az3) 75%,transparent)}
.dwf-tri{position:absolute;left:-8px;top:-12px;width:24px;height:24px;cursor:ns-resize;touch-action:none;z-index:29;outline:none}
.dwf-tri::after{content:"";position:absolute;left:6px;top:4px;border-top:8px solid transparent;border-bottom:8px solid transparent;border-left:12px solid var(--az3);filter:drop-shadow(0 1px 1px rgba(15,23,42,.25))}
.dwf-tri:focus-visible{outline:2px solid color-mix(in srgb,var(--az3) 50%,transparent);border-radius:6px}
.dwf-ley{position:absolute;left:24px;top:-10px;font-size:10.5px;font-weight:650;color:var(--az);background:rgba(255,255,255,.94);padding:1px 8px;border-radius:8px;border:1px solid color-mix(in srgb,var(--az3) 30%,transparent);display:none;white-space:nowrap}
.dwfranja:hover .dwf-ley,.dwfranja.mueve .dwf-ley{display:block}
.dw{position:absolute;z-index:30;box-sizing:border-box;overflow:hidden;border-radius:22px;border:1.5px solid transparent;background:transparent;cursor:grab;user-select:none;-webkit-user-select:none;touch-action:none;transition:box-shadow .18s,border-color .18s,background-color .18s}
.dw:hover,.dw:focus-visible,.dw.toca,.dw.mueve{border-color:color-mix(in srgb,var(--az3) 70%,transparent);background:linear-gradient(160deg,rgba(255,255,255,.86),rgba(232,242,255,.76));-webkit-backdrop-filter:blur(10px) saturate(1.2);backdrop-filter:blur(10px) saturate(1.2);box-shadow:0 8px 24px rgba(15,23,42,.13),0 1px 2px rgba(15,23,42,.08)}
.dw:focus{outline:none}.dw:focus-visible{outline:2px solid color-mix(in srgb,var(--az3) 50%,transparent);outline-offset:3px}
.dw.mueve{cursor:grabbing;box-shadow:0 18px 44px rgba(15,23,42,.26);transition:none}
.dw-in{padding:10px;box-sizing:content-box;transform-origin:0 0}.dw-in .kpis{margin:0}.dw-in .widget,.dw-in .tarjeta{margin:0}
.dw-esq{position:absolute;right:0;bottom:0;width:26px;height:26px;cursor:nwse-resize;touch-action:none;z-index:3;opacity:0;transition:opacity .15s}
.dw-esq::after{content:"";position:absolute;right:7px;bottom:7px;width:10px;height:10px;border-right:2.5px solid var(--az3);border-bottom:2.5px solid var(--az3);border-bottom-right-radius:5px}
.dw:hover .dw-esq,.dw:focus-visible .dw-esq,.dw.mueve .dw-esq,.dw.toca .dw-esq{opacity:1}
.dw-vol{position:absolute;right:8px;top:6px;z-index:3;width:24px;height:24px;border-radius:50%;border:1px solid color-mix(in srgb,var(--az3) 45%,transparent);background:rgba(255,255,255,.92);color:var(--az);font:700 13px/1 system-ui,sans-serif;cursor:pointer;display:none;align-items:center;justify-content:center;padding:0}
.dw.mio:hover .dw-vol,.dw.mio:focus-within .dw-vol,.dw.mio.toca .dw-vol{display:flex}
.cargando-g{display:flex;align-items:center;gap:10px;padding:10px 14px;border-radius:10px;color:var(--az3);font-weight:600;background:color-mix(in srgb,var(--az3) 7%,#fff)}
.cargando-g i{width:16px;height:16px;border:2px solid color-mix(in srgb,var(--az3) 25%,#fff);border-top-color:var(--az3);border-radius:50%;animation:giro .7s linear infinite}@keyframes giro{to{transform:rotate(360deg)}}
.vacio-g{display:flex;flex-direction:column;align-items:center;gap:8px;padding:40px 20px;color:var(--gris);text-align:center;border:2px dashed var(--borde);border-radius:14px;margin:6px;background:linear-gradient(135deg,#fbfcfe,#f3f6fb)}.vacio-g svg{width:34px;height:34px;opacity:.6}.vacio-g b{color:var(--txt)}
/* principal + miniaturas dentro de un widget flotante */
.dw .pm{display:grid!important;grid-template-columns:repeat(var(--pm-n,1),minmax(0,1fr))!important;gap:8px}
.dw .pm>.pm-p{grid-column:1/-1!important}
.dw .pm>.pm-mini{cursor:pointer;padding:7px 9px;min-height:0;overflow:hidden;transition:box-shadow .15s,transform .15s}
.dw .pm>.pm-mini:hover,.dw .pm>.pm-mini:focus-visible{box-shadow:0 0 0 2px color-mix(in srgb,var(--az3) 40%,transparent);transform:translateY(-1px);outline:none}
.dw .pm>.pm-mini *{pointer-events:none}
.dw .pm>.pm-mini .pm-no,.dw .pm>.pm-mini .graf-ley,.dw .pm>.pm-mini .dg-pie,.dw .pm>.pm-mini .dg-ch button,.dw .pm>.pm-mini .dg-ch small{display:none!important}
.dw .pm>.pm-mini .dg-ch b{font-size:11px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.dw .pm>.pm-mini .dg-cb{min-height:0;margin-top:2px}.dw .pm>.pm-mini .dg-cb svg{max-height:64px}
/* señales IoT del inicio */
.iotw{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px}
.iotc{position:relative;background:#fff;border:1px solid var(--borde);border-radius:14px;padding:10px 12px 8px;box-shadow:var(--sombra);min-width:0;border-left:4px solid var(--ic,#43a047)}
.iotc small{display:block;font-size:10.5px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:var(--gris);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.iotc b{font-size:22px;line-height:1.15;color:var(--ic,#2e7d32)}.iotc b i{font-style:normal;font-size:12px;font-weight:600;color:var(--gris);margin-left:3px}
.iotc .pm-no{display:block;font-size:11px;color:var(--gris);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.iotc svg.chispa{display:block;width:100%;height:46px;margin-top:4px}.pm-p.iotc svg.chispa{height:90px}.pm-mini.iotc svg.chispa{height:26px}.pm-mini.iotc b{font-size:15px}
.iot-cab{display:flex;align-items:center;gap:8px;margin:0 0 8px}.iot-cab b{flex:1;font-size:14px;color:var(--az)}.iot-cab button{border:1px solid var(--borde);background:#fff;border-radius:9px;font:inherit;font-size:12px;padding:4px 9px;cursor:pointer}
/* «Ver como» */
.vcbar{position:fixed;left:50%;bottom:14px;transform:translateX(-50%);z-index:60;display:flex;align-items:center;gap:10px;flex-wrap:wrap;max-width:calc(100% - 24px);padding:9px 12px 9px 14px;border-radius:16px;color:#fff;background:linear-gradient(120deg,#4a148c,#6a1b9a 55%,#8e24aa);box-shadow:0 12px 34px rgba(74,20,140,.38);font-size:13.5px;animation:entra .25s ease-out}
.vcbar>svg{width:20px;height:20px;flex:none}.vcbar em{font-style:normal;font-size:11px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;background:rgba(255,255,255,.2);border-radius:8px;padding:2px 7px;margin-left:4px}
.vcbar button.b{height:32px;min-height:0;padding:0 12px;font-size:13px;width:auto}.vcbar button.b.sec{background:rgba(255,255,255,.14);color:#fff;border-color:rgba(255,255,255,.5)}.vcbar button.b:not(.sec){background:#fff;color:#4a148c}
body.vc-on #main{padding-bottom:84px}
.vc-g{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px}
@media (prefers-reduced-motion:reduce){#main.entra>*,.fbar-pop,.vcbar{animation:none}}
@media (prefers-reduced-motion:reduce){*{transition:none!important;animation:none!important}}
</style>
</head>
<body>
<div id="raiz"></div>
<div class="velo" id="velo"></div>
<aside class="panel" id="panel"></aside>
<script src="app.js?v=<?= $v ?>.<?= @hash_file('crc32b', __DIR__ . '/app.js') ?: '0' ?>"></script>
</body>
</html>
