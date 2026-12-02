// Round 6: final direction A-U1 for EzChat (bubble with dots) and EzTech (gear, upright).
// Overlay text uses a soft drop shadow, no keyline. The gear is a true circle with no slant.
const fs=require('fs'),path=require('path'),url=require('url');
const I=require('./ideas2.js'),I3=require('./ideas3.js'),G=require('./glyphs.js'),P=require('./path.js'),C=require('./cdp.js'),PNG=require('./png.js');
const X=G.X;const OUTD=path.join(require('os').tmpdir(),'ezbizi-brand-preview');fs.mkdirSync(OUTD,{recursive:true});
const WHITE='#FFFFFF',INK='#0D151D';
const TONE={ezchat:{top:'#74E6B8',bot:'#45D398'},eztech:{top:'#F98F98',bot:'#F2646F'}};
const PALE={ezchat:{top:'#DDF9EC',bot:'#C3F1DC'},eztech:{top:'#FDE3E5',bot:'#FACBCF'}};
const ACC={ezchat:'#00C875',eztech:'#ED1123'};
// ---- upright geometric gear ----
function circD(cx,cy,r){const K=0.5523*r;return `M${cx+r},${cy}C${cx+r},${cy+K} ${cx+K},${cy+r} ${cx},${cy+r}C${cx-K},${cy+r} ${cx-r},${cy+K} ${cx-r},${cy}C${cx-r},${cy-K} ${cx-K},${cy-r} ${cx},${cy-r}C${cx+K},${cy-r} ${cx+r},${cy-K} ${cx+r},${cy}Z`;}
function gearUpright(withHole=true){const n=8,ro=176,rr=140,tw=10.5,bw=16.5;const pts=[];const A=d=>d*Math.PI/180;
  for(let i=0;i<n;i++){const a=i*360/n-90;pts.push([rr*Math.cos(A(a-bw)),rr*Math.sin(A(a-bw)),10],[ro*Math.cos(A(a-tw)),ro*Math.sin(A(a-tw)),10],[ro*Math.cos(A(a+tw)),ro*Math.sin(A(a+tw)),10],[rr*Math.cos(A(a+bw)),rr*Math.sin(A(a+bw)),10]);}
  return [{solids:[P.toD(X.rpoly(pts))],cuts:withHole?[circD(0,0,68)]:[]}];}
function glyphLayers(app,{toned}){ if(app==='eztech')return gearUpright(true);
  let lay=I.glyph('ezchat','A');if(toned)lay=lay.map(L=>({...L,cuts:[]}));return lay;}
// ---- soft drop shadow (no keyline) ----
let SID=0;
function shadowed(m,op=0.42){const id='s'+(++SID);const h=m.h;
  return {inner:`<defs><filter id="${id}" x="-10%" y="-30%" width="120%" height="170%"><feDropShadow dx="0" dy="${(h*0.045).toFixed(1)}" stdDeviation="${(h*0.055).toFixed(1)}" flood-color="#000" flood-opacity="${op}"/></filter></defs><g filter="url(#${id})">${m.inner}</g>`,bbox:m.bbox,w:m.w,h:m.h};}
function byWhite(){const b=I.byBlock('none');return {inner:b.inner.replace(/fill="#000000"/g,'fill="#FFFFFF"'),bbox:b.bbox,w:b.w,h:b.h};}
const fitW=I3.fitW;const bgRect=(W,H)=>`<rect width="${W}" height="${H}" fill="url(#bg)"/>`;
const OX={ezchat:-0.014,eztech:0};const VC={ezchat:0.40,eztech:0.5};
// U1 composition into a W x H frame; scheme 'colour' | 'white'
function u1Body(app,W,H,scheme,small){const S=Math.min(W,H);const gl=I.glyphInner(glyphLayers(app,{toned:true}),scheme==='white'?PALE[app]:TONE[app],{shadow:false});
  const g=fitW(gl,0,0,S*0.70,S*0.62);const c=g.h*VC[app];
  const nm=scheme==='white'?I.nameMark(app,ACC[app],'#000000'):I.nameMark(app,WHITE,INK);
  const n=fitW(shadowed(nm,scheme==='white'?0.16:(small?0.55:0.45)),0,0,S*(small?0.62:0.56),S);
  const byM=scheme==='white'?I.byBlock('none'):byWhite();const b=fitW(shadowed(byM,scheme==='white'?0.14:(small?0.6:0.5)),0,0,S*(small?0.40:0.30),S);
  const gap=S*0.03;const t=c-(n.h+gap+b.h)/2+b.h*0.25;
  const items=[[g,W/2+OX[app]*S,0],[n,W/2,t],[b,W/2,t+n.h+gap]];
  const top=Math.min(...items.map(i=>i[2])),bot=Math.max(...items.map(i=>i[2]+i[0].h));const shift=H/2-(top+bot)/2;
  return items.map(([p,cx,t])=>p.at(cx,t+shift)).join('');}
function smallBody(app,Sz){const gl=I.glyphInner(glyphLayers(app,{toned:false}),I3.FILLS[app],{shadow:false});const parts=[];
  if(Sz<=64)parts.push([fitW(gl,0,0,Sz*0.56,Sz*0.5),0]);else{parts.push([fitW(gl,0,0,Sz*0.42,Sz*0.36),0]);parts.push([fitW(I.nameMark(app,WHITE,INK),0,0,Sz*0.5,Sz),Sz*0.06]);}
  const total=parts.reduce((a,[p,g])=>a+p.h+g,0);let y=Sz/2-total/2,body='';for(const [p,g] of parts){y+=g;body+=p.at(Sz/2,y);y+=p.h;}return body;}
function iconU1(app,Sz){return I.svg(Sz,Sz,I.bgDefs(app,Sz,Sz),bgRect(Sz,Sz)+(Sz<180?smallBody(app,Sz):u1Body(app,Sz,Sz,'colour',Sz<=200)));}
function wordmarkU1(app,scheme,W=1200,H=600){return I.svg(W,H,scheme==='colour'?I.bgDefs(app,W,H):'',(scheme==='colour'?bgRect(W,H):'')+u1Body(app,W,H,scheme,false).replace(/^/,''));}
module.exports={iconU1,wordmarkU1,glyphLayers,shadowed,byWhite,u1Body,smallBody,gearUpright,TONE,PALE};
async function render(rel,s,w,h){const img=PNG.decode(await C.renderSVG(s,w,h));if(img.w!==w||img.h!==h)throw new Error('size '+rel);const p=path.join(OUTD,rel);fs.writeFileSync(p,PNG.encode(img,{alpha:true}));return p;}
(async()=>{if(require.main!==module)return;await C.start();
 try{for(const app of ['ezchat','eztech']){const N=app==='ezchat'?'EzChat':'EzTech';const f={};
   for(const s of [1024,180,120,60])f[s]=await render(`${app}-U1-${s}.png`,iconU1(app,s),s,s);
   f.ww=await render(`${app}-U1-wordmark-white.png`,wordmarkU1(app,'white'),1200,600);f.wc=await render(`${app}-U1-wordmark-colour.png`,wordmarkU1(app,'colour'),1200,600);
   const u=p=>url.pathToFileURL(p).href;
   const html=`<!doctype html><html><head><style>body{margin:0;width:1900px;background:#eceef1;font:600 24px Segoe UI,Arial,sans-serif;color:#111}h1{margin:0;padding:26px 32px 4px;font-size:32px}p.n{margin:0 32px 16px;font:400 19px Segoe UI}
   .r{display:flex;gap:28px;padding:0 32px 24px;align-items:flex-end}.big{width:620px;height:620px;border-radius:22.37%;display:block}.home{background:linear-gradient(160deg,#2b3a55,#6d5a7a 60%,#c98f6b);border-radius:22px;padding:26px;display:flex;gap:30px;align-items:flex-end}
   .home figure{margin:0;text-align:center;color:#fff;font:500 15px Segoe UI}.home img{display:block;border-radius:22.37%;margin:0 auto 6px}.wm img{width:900px;display:block;border-radius:12px}.wm .w{background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.1)}h2{margin:8px 32px 12px;font-size:24px}</style></head><body>
   <h1>${N} - A-U1 refined</h1><p class="n">Name and "By EzBizi" now use a soft drop shadow (no outline).${app==='eztech'?' The gear is upright and geometric: a true circle, 8 evenly spaced teeth, no slant.':''} Small icons: 120 px = glyph + name, 60 px = glyph only.</p>
   <div class="r"><img class="big" src="${u(f[1024])}"><div class="home"><figure><img src="${u(f[180])}" width="180" height="180">180 px</figure><figure><img src="${u(f[120])}" width="120" height="120">120 px</figure><figure><img src="${u(f[60])}" width="60" height="60">60 px</figure></div></div>
   <h2>Logo (wordmark) versions</h2><div class="r wm"><img class="w" src="${u(f.ww)}"><img src="${u(f.wc)}"></div></body></html>`;
   const hp=path.join(OUTD,`${app}-U1.html`);fs.writeFileSync(hp,html);
   await C.send('Emulation.setDeviceMetricsOverride',{width:1900,height:800,deviceScaleFactor:1,mobile:false});
   await C.send('Page.navigate',{url:u(hp)});await new Promise(r=>setTimeout(r,1500));
   const h=await C.evalJS('document.body.scrollHeight');await C.send('Emulation.setDeviceMetricsOverride',{width:1900,height:h,deviceScaleFactor:1,mobile:false});await new Promise(r=>setTimeout(r,400));
   const shot=await C.send('Page.captureScreenshot',{format:'png',clip:{x:0,y:0,width:1900,height:h,scale:1}});
   fs.writeFileSync(path.join(OUTD,`${app}-U1-sheet.png`),Buffer.from(shot.data,'base64'));console.log('sheet',app,h);}
 }finally{C.stop();}})().catch(e=>{console.error(e);process.exit(1);});
