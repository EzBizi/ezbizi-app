// Round 12b (Jose 12-03): the EzBizi app icon is the template. Each app's wordmark ("Ez" bright + name white) sits exactly
// like "EzBizi" on its icon: same scale (equal cap height), same baseline, centred horizontally; darker gradient of the hue.
// A = wordmark alone. B = wordmark + the app glyph as a small mark where EzBizi has its arrow.
const fs=require('fs'),path=require('path'),url=require('url');
const A=require('./apps.js'),I=require('./ideas2.js'),M=require('./mark.js'),G=require('./glyphs.js'),P=require('./path.js'),C=require('./cdp.js'),PNG=require('./png.js');

const WHITE='#FFFFFF';const BASE=G.BASE,CAP=G.CAP,XH=G.XH;
const APPS={
  ezchat:{key:'U',bright:'#2BD687',bg:['#021A0E','#042A18','#063D23']},
  eztech:{key:'A',bright:'#FF4655',bg:['#1E0204','#300408','#45070D']},
  ezcall:{key:'M',bright:'#A78BFA',bg:['#0F0722','#180B36','#231049']},
  ezclient:{key:'A',bright:'#FF9A3C',bg:['#200B01','#331203','#471A05']}};
const EZBIZI_BG=['#0d151d','#0c1721','#07344a'];
const bgDefs=(c,S)=>`<linearGradient id="bg" x1="0" y1="${S}" x2="${S}" y2="0" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="${c[0]}"/><stop offset=".08" stop-color="${c[1]}"/><stop offset="1" stop-color="${c[2]}"/></linearGradient>`;
// ---- the EzBizi template: exactly what _build/build.js does for the EzBizi icon (squareSVG -> markBox -> place) ----
function template(S,kind){const m=M.mark('ezbizi','dark',kind);let box;
  if(kind==='monogram'){const f=0.66;box={x:S*(1-f)/2,y:S*(1-f*0.82)/2,w:S*f,h:S*f*0.82};}else{box={x:S*0.14,y:S*0.3,w:S*0.72,h:S*0.4};}
  const s=Math.min(box.w/m.w,box.h/m.h);const tx=box.x+(box.w-m.w*s)/2-m.bbox[0]*s,ty=box.y+(box.h-m.h*s)/2-m.bbox[1]*s;
  return {s,tx,ty,m,cx:box.x+box.w/2};}
const bbox=ds=>{let b=[1e9,1e9,-1e9,-1e9];for(const d of ds){if(!d)continue;const q=P.bbox(P.parse(d));b=[Math.min(b[0],q[0]),Math.min(b[1],q[1]),Math.max(b[2],q[2]),Math.max(b[3],q[3])];}return b;};
// glyph as a small mark in master units: height h, right edge rx, bottom by
function glyphMark(app,col,h,rx,by){const g=A.GLYPHS[`${app}:${APPS[app].key}`];const gl=I.glyphInner(g.white(),{top:col,bot:col});const k=h/gl.h;
  return {svg:`<g transform="translate(${(rx-gl.bbox[2]*k).toFixed(2)} ${(by-gl.bbox[3]*k).toFixed(2)}) scale(${k.toFixed(5)})">${gl.inner}</g>`,box:[rx-gl.w*k,by-h,rx,by]};}
// app wordmark (or monogram) in master units; returns inner + bbox
function appMark(app,variant,kind){const a=APPS[app];
  if(kind==='monogram'){let inner=`<path fill="${a.bright}" d="${G.E+G.z}"/>`;let b=bbox([G.E+G.z]);
    if(variant==='B'){const zr=b[2];const gm=glyphMark(app,'#FFFFFF',210,zr,XH-46);inner+=gm.svg;b=[Math.min(b[0],gm.box[0]),Math.min(b[1],gm.box[1]),Math.max(b[2],gm.box[2]),b[3]];}
    return {inner,bbox:b};}
  const nm=A.nameMark(app,a.bright,WHITE,a.bright);let inner=nm.inner;let b=nm.bbox.slice();
  if(variant==='B'){const gm=glyphMark(app,a.bright,230,b[2],CAP-34);inner+=gm.svg;b=[b[0],Math.min(b[1],gm.box[1]),Math.max(b[2],gm.box[2]),b[3]];}
  return {inner,bbox:b};}
const MAXW=0.825;
const BODY={ezchat:{cy:140/372}};
function glyphAt(app,col,h,cx,cy,op=1){const g=A.GLYPHS[`${app}:${APPS[app].key}`];const gl=I.glyphInner(g.white(),{top:col,bot:col});const k=h/gl.h;
  const oc=(BODY[app]||{cy:0.5}).cy;const x=cx-(gl.bbox[0]+gl.w/2)*k,y=cy-(gl.bbox[1]+gl.h*oc)*k;
  return `<g opacity="${op}" transform="translate(${x.toFixed(2)} ${y.toFixed(2)}) scale(${k.toFixed(5)})">${gl.inner}</g>`;}
// Round 12e: in every row the letters' ink box (Ez + name, no mark/glyph) is centred exactly on the icon centre.
function iconE(app,variant,S,o={}){const a=APPS[app];const kind=S<=64?'monogram':'wordmark';const T=template(S,kind);
  const L=appMark(app,'A',kind);const lb=L.bbox;let sc=T.s;const w=(lb[2]-lb[0])*sc;if(w>MAXW*S)sc=MAXW*S/(lb[2]-lb[0]);
  const tx=S/2-((lb[0]+lb[2])/2)*sc,ty=S/2-((lb[1]+lb[3])/2)*sc;const inkTop=ty+lb[1]*sc;
  const tr=inner=>`<g transform="translate(${tx.toFixed(3)} ${ty.toFixed(3)}) scale(${sc.toFixed(6)})">${inner}</g>`;
  let body='';
  if(variant==='C_'){const topMargin=S*(kind==='monogram'?0.08:0.10),gap=S*0.05;const room=(inkTop-gap)-topMargin;const gh=Math.min((kind==='monogram'?0.26:0.24)*S,room);
    body+=glyphAt(app,a.bright,gh,S/2,topMargin+room/2);}
  if(variant[0]==='D')body+=kind==='monogram'?glyphAt(app,'#FFFFFF',0.48*S,S/2,S/2,0.12):glyphAt(app,a.bright,0.48*S,S/2,S/2,0.22);
  body+=tr(variant[0]==='B'?appMark(app,'B',kind).inner:L.inner);
  if(variant.length>1&&kind!=='monogram'){const by=I.byBlock('none');const byW=(lb[2]-lb[0])*sc*0.33,k=byW/by.w;const top=ty+lb[3]*sc+S*0.04;
    const inner=by.inner.split('fill="#000000"').join('fill="#FFFFFF"');const bx=variant[1]==='3'?(tx+lb[2]*sc)-by.bbox[2]*k:S/2-(by.bbox[0]+by.w/2)*k;body+=`<g transform="translate(${bx.toFixed(2)} ${(top-by.bbox[1]*k).toFixed(2)}) scale(${k.toFixed(6)})">${inner}</g>`;}
  const K=o.k||1,wrap=x=>K===1?x:`<g transform="translate(${(S*(1-K)/2).toFixed(3)} ${(S*(1-K)/2).toFixed(3)}) scale(${K})">${x}</g>`;
  return {svg:A.svg(S,S,o.noBg?'':bgDefs(a.bg,S),(o.noBg?'':`<rect width="${S}" height="${S}" fill="url(#bg)"/>`)+wrap(body)),textOnly:A.svg(S,S,'',wrap(tr(L.inner))),info:{scale:sc/T.s}};}
// EzBizi, same rule: the letters' ink box (no arrow) centred on the icon; the arrow keeps its place relative to the letters
function ezbiziIcon(S,o={}){const kind=S<=64?'monogram':'wordmark';const T=template(S,kind);const g=G.build('ezbizi');
  const letters=kind==='monogram'?[G.E+G.z]:[g.ez,g.accent2,g.word];const lb=bbox(letters);const sc=T.s;
  const tx=S/2-((lb[0]+lb[2])/2)*sc,ty=S/2-((lb[1]+lb[3])/2)*sc;
  const tr=inner=>`<g transform="translate(${tx.toFixed(3)} ${ty.toFixed(3)}) scale(${sc.toFixed(6)})">${inner}</g>`;
  const lettersInner=kind==='monogram'?`<path fill="#00AEEF" d="${G.E+G.z}"/>`:`<path fill="#00AEEF" d="${g.ez}"/><path fill="#00AEEF" d="${g.accent2}"/><path fill="#FFFFFF" d="${g.word}"/>`;
  const K=o.k||1,wrap=x=>K===1?x:`<g transform="translate(${(S*(1-K)/2).toFixed(3)} ${(S*(1-K)/2).toFixed(3)}) scale(${K})">${x}</g>`;
  return {svg:A.svg(S,S,o.noBg?'':bgDefs(EZBIZI_BG,S),(o.noBg?'':`<rect width="${S}" height="${S}" fill="url(#bg)"/>`)+wrap(tr(T.m.inner))),textOnly:A.svg(S,S,'',wrap(tr(lettersInner))),info:{scale:1}};}

// the approved round-12 icon: D3 (app) / B2 (web); every size of 64 px and under is the B2 monogram with the white mark
function r12(app,use,S,o={}){if(app==='ezbizi')return ezbiziIcon(S,o);return iconE(app,S<=64?'B2':(use==='web'?'B2':'D3'),S,o);}
module.exports={r12,APPS,bgDefs,EZBIZI_BG,template};
