// Round 3 ideas: refined glyphs, glyph-hero icon layout, coloured "By EzBizi" on a badge.
const fs=require('fs'),path=require('path'),url=require('url');
const G=require('./glyphs.js'),P=require('./path.js'),C=require('./cdp.js'),PNG=require('./png.js');
const X=G.X,S=G.S,BASE=G.BASE,CAP=G.CAP,XH=G.XH,R=X.r0;
const OUTD=path.join(require('os').tmpdir(),'ezbizi-brand-preview');fs.mkdirSync(OUTD,{recursive:true});
const INK='#0D151D',WHITE='#FFFFFF',CYAN='#00AEEF';
const BG={ezchat:['#00A863','#00C875','#14DB8C'],eztech:['#BF0A19','#ED1123','#F7424F']};
// ---------------- geometry helpers (glyph-local, upright, y down; sheared at the end) ----------------
const sk=q=>[q[0]-S*q[1],q[1]];
const rot=(pts,deg,cx=0,cy=0)=>{const a=deg*Math.PI/180,c=Math.cos(a),s=Math.sin(a);return pts.map(([x,y,r])=>[cx+(x-cx)*c-(y-cy)*s,cy+(x-cx)*s+(y-cy)*c,r]);};
const mv=(pts,dx,dy,k=1)=>pts.map(([x,y,r])=>[x*k+dx,y*k+dy,r*k]);
function circ(cx,cy,r){const K=0.5523*r;const segs=[{t:'M',p:[cx+r,cy]}];
  const q=[[cx+r,cy],[cx,cy+r],[cx-r,cy],[cx,cy-r],[cx+r,cy]];const cp=[[[cx+r,cy+K],[cx+K,cy+r]],[[cx-K,cy+r],[cx-r,cy+K]],[[cx-r,cy-K],[cx-K,cy-r]],[[cx+K,cy-r],[cx+r,cy-K]]];
  for(let i=0;i<4;i++)segs.push({t:'C',p:[q[i],cp[i][0],cp[i][1],q[i+1]]});segs.push({t:'Z'});return segs;}
const D=segs=>P.toD(P.mapSegs(segs,sk));
const poly=pts=>D(X.rpoly(pts));
const circle=(cx,cy,r)=>D(circ(cx,cy,r));
// rotate a circle centre with the part it belongs to
const rp=(x,y,deg)=>rot([[x,y,0]],deg)[0];
// ---------------- glyph parts ----------------
const LW=74; // stroke weight in glyph units (letters: 64 on a 378 cap; glyphs are drawn ~1.15x larger)
function bubble(W=400,H=280,Rr=92,flip=false){ // body + tail from the bottom-left corner
  let p=[[0,0,Rr],[W,0,Rr],[W,H,Rr],[170,H,20],[16,H+92,12],[0,H-78,20]];
  if(flip)p=p.map(([x,y,r])=>[W-x,y,r]).reverse();return p;}
function dots(W,H,sz=52,gap=86){const y=H/2;return [0,1,2].map(i=>{const x=W/2+(i-1)*gap;return [[x-sz/2,y-sz/2,12],[x+sz/2,y-sz/2,12],[x+sz/2,y+sz/2,12],[x-sz/2,y+sz/2,12]];});}
function handset(tilt=-38){ // classic receiver: arched band + ear/mouth cups facing the arc centre
  const Rm=150,t=58,a0=-158,a1=-22,A=d=>d*Math.PI/180;const band=[];
  for(let i=0;i<=24;i++){const a=A(a0+(a1-a0)*i/24);band.push([(Rm+t/2)*Math.cos(a),(Rm+t/2)*Math.sin(a),0]);}
  for(let i=24;i>=0;i--){const a=A(a0+(a1-a0)*i/24);band.push([(Rm-t/2)*Math.cos(a),(Rm-t/2)*Math.sin(a),0]);}
  const cup=(ang)=>{const a=A(ang),c=Math.cos(a),s=Math.sin(a);const tx=-s,ty=c; // radial (c,s), tangent (tx,ty)
    const r1=Rm-92,r2=Rm+34,hw=62;const pts=[[r1,-hw],[r2,-hw],[r2,hw],[r1,hw]].map(([r,w])=>[r*c+w*tx,r*s+w*ty,30]);return pts;};
  return [band,cup(a0+14),cup(a1-14)].map(p=>rot(p,tilt));}
function wrench(deg,L=168){ // open-end + ring wrench along x, centred on 0, then rotated
const solids=[poly(rot([[-L,-36,10],[L,-36,10],[L,36,10],[-L,36,10]],deg)),circle(...rp(L+18,0,deg).slice(0,2),104),circle(...rp(-L-4,0,deg).slice(0,2),84)];
  const jaw=rot([[L+18,-40,0],[L+170,-40,0],[L+170,40,0],[L+18,40,0]],deg);
  const cuts=[poly(jaw.map(([x,y])=>[x,y,6])),circle(...rp(L+18,0,deg).slice(0,2),40),circle(...rp(-L-4,0,deg).slice(0,2),40)];
  const outline=solids; // for gap strokes
  return {solids,cuts,outline};}
function brush(deg){ // chimney sweep brush seen from the side: bristle head with fringes top and bottom, rod, grip
  const x0=40,x1=300,n=6,core=40,tip=120;const top=[],bot=[];
  for(let i=0;i<=2*n;i++){const x=x0+(x1-x0)*i/(2*n);const tipRow=i%2===1;top.push([x,tipRow?-tip+(i%4===1?0:14):-core,tipRow?9:5]);}
  for(let i=2*n;i>=0;i--){const x=x0+(x1-x0)*i/(2*n);const tipRow=i%2===1;bot.push([x,tipRow?tip-(i%4===1?0:14):core,tipRow?9:5]);}
  const head=[[x0-6,-core,4],...top.slice(1,-1),[x1+10,-core,18],[x1+10,core,18],...bot.slice(1,-1),[x0-6,core,4]];
  return {solids:[poly(rot(head,deg)),poly(rot([[-250,-22,20],[x0+10,-22,4],[x0+10,22,4],[-250,22,20]],deg)),poly(rot([[-262,-38,30],[-128,-38,12],[-128,38,12],[-262,38,30]],deg))],cuts:[],outline:[]};}
function brushStar(deg){ // (unused) star head
  const hx=150;const n=26,ro=138,ri=104;const star=[];for(let i=0;i<2*n;i++){const a=Math.PI*i/n;const r=i%2?ri:ro;star.push([hx+r*Math.cos(a),r*Math.sin(a),i%2?3:5]);}
  const solids=[poly(rot(star,deg)),circle(...rp(hx,0,deg).slice(0,2),70),poly(rot([[-250,-26,24],[hx,-26,6],[hx,26,6],[-250,26,24]],deg)),poly(rot([[-262,-40,30],[-120,-40,12],[-120,40,12],[-262,40,30]],deg))];
  return {solids,cuts:[circle(...rp(hx,0,deg).slice(0,2),26)],outline:solids};}
function gear(k=1){const n=8,ro=176*k,rr=138*k,tw=10,bw=16;const pts=[];
  for(let i=0;i<n;i++){const a=i*360/n;const A=d=>d*Math.PI/180;
    pts.push([rr*Math.cos(A(a-bw)),rr*Math.sin(A(a-bw)),10],[ro*Math.cos(A(a-tw)),ro*Math.sin(A(a-tw)),12],[ro*Math.cos(A(a+tw)),ro*Math.sin(A(a+tw)),12],[rr*Math.cos(A(a+bw)),rr*Math.sin(A(a+bw)),10]);}
  return {solids:[poly(pts)],cuts:[circle(0,0,62)],outline:[poly(pts)]};}
// A glyph = layers [{solids:[d], cuts:[d], gapCuts:[d]}]
function glyph(app,letter){
  if(app==='ezchat'){
    if(letter==='A'){const W=400,H=280;return [{solids:[poly(bubble(W,H))],cuts:dots(W,H).map(poly)}];}
    if(letter==='B'){const W=400,H=280;const hs=handset().map(p=>mv(p,W/2+8,H/2+62,0.74));return [{solids:[poly(bubble(W,H))],cuts:hs.map(poly)}];}
    if(letter==='C'){const back=mv(bubble(330,230,78,true),150,-150),front=bubble(360,250,84);
      return [{solids:[poly(back)],cuts:[],gapCuts:[poly(front)]},{solids:[poly(front)],cuts:dots(360,250,44,74).map(poly)}];}
  } else {
    if(letter==='A'){const g=gear();return [{solids:g.solids,cuts:[circle(0,0,70)]}];}
    if(letter==='B'){const g=gear(1.32),w=wrench(-40,150);return [{solids:g.solids,cuts:[circle(0,0,92)],gapCuts:w.outline},{solids:w.solids,cuts:w.cuts}];}
    if(letter==='C'){const w=wrench(-40);return [{solids:w.solids,cuts:w.cuts}];}
    if(letter==='D'){const b=brush(-140),w=wrench(-40);return [{solids:b.solids,cuts:b.cuts,gapCuts:w.outline},{solids:w.solids,cuts:w.cuts}];}
  }
  throw new Error('glyph '+app+letter);
}
function layersBBox(layers){let b=[1e9,1e9,-1e9,-1e9];for(const L of layers)for(const d of L.solids){const q=P.bbox(P.parse(d));b=[Math.min(b[0],q[0]),Math.min(b[1],q[1]),Math.max(b[2],q[2]),Math.max(b[3],q[3])];}return b;}
// fill: {top,bot} gradient colours; returns {inner, bbox} in glyph-local coords
let UID=0;
function glyphInner(layers,fill,{shadow=false,gap=26}={}){const id='g'+(++UID);const b=layersBBox(layers);const pad=200;
  let defs=`<linearGradient id="${id}f" gradientUnits="userSpaceOnUse" x1="${b[0]}" y1="${b[1]}" x2="${b[2]}" y2="${b[3]}"><stop offset="0" stop-color="${fill.top}"/><stop offset="1" stop-color="${fill.bot}"/></linearGradient>`;
  if(shadow)defs+=`<filter id="${id}s" x="-25%" y="-25%" width="150%" height="150%"><feDropShadow dx="0" dy="${(b[3]-b[1])*0.03}" stdDeviation="${(b[3]-b[1])*0.035}" flood-color="#000" flood-opacity="0.22"/></filter>`;
  let body='';layers.forEach((L,i)=>{
    const hasMask=(L.cuts&&L.cuts.length)||(L.gapCuts&&L.gapCuts.length);
    if(hasMask)defs+=`<mask id="${id}m${i}" maskUnits="userSpaceOnUse" x="${b[0]-pad}" y="${b[1]-pad}" width="${b[2]-b[0]+2*pad}" height="${b[3]-b[1]+2*pad}"><rect x="${b[0]-pad}" y="${b[1]-pad}" width="${b[2]-b[0]+2*pad}" height="${b[3]-b[1]+2*pad}" fill="#fff"/>${(L.cuts||[]).map(d=>`<path d="${d}" fill="#000"/>`).join('')}${(L.gapCuts||[]).map(d=>`<path d="${d}" fill="#000" stroke="#000" stroke-width="${2*gap}" stroke-linejoin="round"/>`).join('')}</mask>`;
    body+=`<path d="${L.solids.join('')}" fill="url(#${id}f)"${hasMask?` mask="url(#${id}m${i})"`:''}/>`;});
  return {inner:`<defs>${defs}</defs><g${shadow?` filter="url(#${id}s)"`:''}>${body}</g>`,bbox:b,w:b[2]-b[0],h:b[3]-b[1]};}
const FILL={white:{top:'#FFFFFF',bot:'#E3ECE8'},whiteR:{top:'#FFFFFF',bot:'#F1E4E5'},ink:{top:'#22323E',bot:'#0B1218'},black:{top:'#2B2B2B',bot:'#000000'}};
function place(m,box){const s=Math.min(box.w/m.w,box.h/m.h);const tx=box.x+(box.w-m.w*s)/2-m.bbox[0]*s,ty=box.y+(box.h-m.h*s)/2-m.bbox[1]*s;return `<g transform="translate(${tx.toFixed(3)} ${ty.toFixed(3)}) scale(${s.toFixed(6)})">${m.inner}</g>`;}
function placeAt(m,x,y,s){return `<g transform="translate(${(x-m.bbox[0]*s).toFixed(3)} ${(y-m.bbox[1]*s).toFixed(3)}) scale(${s.toFixed(6)})">${m.inner}</g>`;}
function bboxD(ds){let b=[1e9,1e9,-1e9,-1e9];for(const d of ds){if(!d)continue;const q=P.bbox(P.parse(d));b=[Math.min(b[0],q[0]),Math.min(b[1],q[1]),Math.max(b[2],q[2]),Math.max(b[3],q[3])];}return b;}
// ---------------- By EzBizi block (real coloured wordmark) ----------------
function yPts(x0){const W=236,s=X.SW,Dd=BASE+112,B=BASE,Xh=XH;
  return [[x0,Xh,R],[x0+s,Xh,R],[x0+s,B-s,R],[x0+W-s,B-s,R],[x0+W-s,Xh,R],[x0+W,Xh,R],[x0+W,Dd,X.RL],[x0+14,Dd,R],[x0+14,Dd-s,R],[x0+W-s,Dd-s,R],[x0+W-s,B,R],[x0,B,X.RL]];}
// badge: 'none' (on white: By black + light EzBizi), 'dark' (master gradient pill, By white + dark EzBizi), 'white' (white pill, By ink + light EzBizi)
function byBlock(badge){const id='b'+(++UID);
  const yx=819+294.2+X.GAP;const yd=X.glyph([yPts(yx)]);const dx=yx+236+170-235.3;const t=d=>X.translateD(d,dx);const g=G.build('ezbizi');
  const fg=badge==='dark'?WHITE:(badge==='white'?INK:'#000000');
  const parts=[[X.B,fg],[yd,fg],[t(g.ez),CYAN],[t(g.accent2),CYAN],[t(g.word),fg],[t(g.arrow),fg]];
  const b=bboxD(parts.map(p=>p[0]));let inner=parts.map(([d,c])=>`<path fill="${c}" d="${d}"/>`).join('');let bb=b;
  if(badge!=='none'){const h=b[3]-b[1];const px=h*0.42,py=h*0.24;const r=[b[0]-px,b[1]-py,b[2]-b[0]+2*px,h+2*py];const rx=r[3]/2;
    const fill=badge==='dark'?`url(#${id}p)`:WHITE;
    const defs=badge==='dark'?`<defs><linearGradient id="${id}p" gradientUnits="userSpaceOnUse" x1="${r[0]}" y1="${r[1]+r[3]}" x2="${r[0]+r[2]}" y2="${r[1]}"><stop offset="0" stop-color="#0d151d"/><stop offset=".08" stop-color="#0c1721"/><stop offset="1" stop-color="#07344a"/></linearGradient></defs>`:'';
    inner=defs+`<rect x="${r[0]}" y="${r[1]}" width="${r[2]}" height="${r[3]}" rx="${rx}" fill="${fill}"/>`+inner;bb=[r[0],r[1],r[0]+r[2],r[1]+r[3]];}
  return {inner,bbox:bb,w:bb[2]-bb[0],h:bb[3]-bb[1]};}
// ---------------- name ----------------
function nameWord(app){const letters=app==='ezchat'?[X.C_,X.h,X.a,X.t]:[X.T,X.e,X.c,X.h];return X.word(letters,X.WORD_X);}
function nameMark(app,ezCol,nameCol){const w=nameWord(app);const parts=[[G.E+G.z,ezCol,''],[w.d,nameCol,' fill-rule="evenodd"']];const b=bboxD([G.E+G.z,w.d]);
  return {inner:parts.map(([d,c,r])=>`<path fill="${c}"${r} d="${d}"/>`).join(''),bbox:b,w:b[2]-b[0],h:b[3]-b[1],rightUp:w.right};}
// ---------------- layout 1: name lockup (glyph over the name end, By EzBizi under) ----------------
function lockup1(app,letter,{ez,name,glyphFill,badge,by=true}){
  const nm=nameMark(app,ez,name);const gl=glyphInner(glyph(app,letter),FILL[glyphFill]);
  const gh=250,gb=CAP-38;const gs=gh/gl.h;const nameRightAtGlyph=nm.rightUp+S*(BASE-(gb-gh/2))+(app==='eztech'?-20:0);
  let inner=nm.inner+placeAt(gl,nameRightAtGlyph-gl.w*gs,gb-gh,gs);let bb=[nm.bbox[0],gb-gh,Math.max(nm.bbox[2],nameRightAtGlyph),nm.bbox[3]];
  if(by){const bl=byBlock(badge);const k=(badge==='none'?0.30:0.30);const x=nm.rightUp-bl.w*k,y=BASE+72;inner+=placeAt(bl,x,y,k);bb=[Math.min(bb[0],x),bb[1],Math.max(bb[2],x+bl.w*k),y+bl.h*k];}
  return {inner,bbox:bb,w:bb[2]-bb[0],h:bb[3]-bb[1]};}
function bgDefs(app,W,H){const [a,b,c]=BG[app];return `<linearGradient id="bg" x1="0" y1="${H}" x2="${W}" y2="0" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="${a}"/><stop offset=".5" stop-color="${b}"/><stop offset="1" stop-color="${c}"/></linearGradient>`;}
const svg=(W,H,defs,body)=>`<svg xmlns="http://www.w3.org/2000/svg" width="${W}" height="${H}" viewBox="0 0 ${W} ${H}"><defs>${defs}</defs>${body}</svg>`;
// icon, layout 1 or 2
function icon(app,letter,layout,badge,Sz){
  const bg=`<rect width="${Sz}" height="${Sz}" fill="url(#bg)"/>`;const wf=app==='ezchat'?'white':'whiteR';let body='';
  if(layout===1){const m=lockup1(app,letter,{ez:WHITE,name:INK,glyphFill:'ink',badge,by:Sz>=180});const fw=Sz>=180?0.76:0.8;body=place(m,{x:Sz*(1-fw)/2,y:Sz*0.16,w:Sz*fw,h:Sz*0.68});}
  else{const gl=glyphInner(glyph(app,letter),FILL[wf],{shadow:true});
    if(Sz<=64){body=place(gl,{x:Sz*0.17,y:Sz*0.17,w:Sz*0.66,h:Sz*0.66});}
    else if(Sz<180){body=place(gl,{x:Sz*0.2,y:Sz*0.12,w:Sz*0.6,h:Sz*0.54})+place(nameMark(app,WHITE,INK),{x:Sz*0.2,y:Sz*0.71,w:Sz*0.6,h:Sz*0.16});}
    else{body=place(gl,{x:Sz*0.22,y:Sz*0.1,w:Sz*0.56,h:Sz*0.5})+place(nameMark(app,WHITE,INK),{x:Sz*0.24,y:Sz*0.635,w:Sz*0.52,h:Sz*0.14})+place(byBlock(badge),{x:Sz*0.3,y:Sz*0.82,w:Sz*0.4,h:Sz*0.085});}}
  return svg(Sz,Sz,bgDefs(app,Sz,Sz),bg+body);}
function wordmark(app,letter,onColour,badge,W){
  const m=onColour?lockup1(app,letter,{ez:WHITE,name:INK,glyphFill:'ink',badge}):lockup1(app,letter,{ez:app==='ezchat'?'#00C875':'#ED1123',name:'#000000',glyphFill:'black',badge:'none'});
  const H=Math.round(W*m.h/m.w*1.14);const pad=W*0.05;
  return {svg:svg(W,H,onColour?bgDefs(app,W,H):'',(onColour?`<rect width="${W}" height="${H}" fill="url(#bg)"/>`:'')+place(m,{x:pad,y:pad,w:W-2*pad,h:H-2*pad})),H};}
module.exports={icon,wordmark,glyph,glyphInner,byBlock,lockup1,nameMark,place,bgDefs,svg,FILL};
// ---------------- sheet ----------------
const NAMES={ezchat:{A:'bubble with dots',B:'bubble with a phone handset',C:'two overlapping bubbles'},eztech:{A:'gear',B:'gear with a wrench',C:'wrench',D:'wrench crossed with a chimney brush'}};
async function render(rel,s,w,h){const img=PNG.decode(await C.renderSVG(s,w,h));if(img.w!==w||img.h!==h)throw new Error('size '+rel);const p=path.join(OUTD,rel);fs.writeFileSync(p,PNG.encode(img,{alpha:true}));return p;}
(async()=>{if(require.main!==module)return;await C.start();
 try{const only=process.argv[2];for(const app of ['ezchat','eztech']){if(only&&only!==app)continue;const N=app==='ezchat'?'EzChat':'EzTech';
  const rows=(app==='eztech'?[['A',2,'dark'],['B',2,'dark'],['C',2,'dark'],['D',2,'dark']]:[['A',2,'dark'],['B',2,'dark'],['C',2,'dark']]).concat([['A',1,'dark'],['A',2,'white']]);const out=[];
  for(const [L,lay,badge] of rows){const id=`${app}-${L}-layout${lay}-${badge}`;const r={};
    r.label=`Glyph ${L} (${NAMES[app][L]}) &middot; Layout ${lay} (${lay===2?'glyph in the middle':'name with the glyph above it'}) &middot; Badge ${badge==='dark'?'D (dark)':'W (white)'}`;
    r.f1024=await render(`${id}-1024.png`,icon(app,L,lay,badge,1024),1024,1024);
    for(const s of [180,120,60])r['f'+s]=await render(`${id}-${s}.png`,icon(app,L,lay,badge,s),s,s);
    const w1=wordmark(app,L,false,badge,900);r.fw=await render(`${id}-wordmark-white.png`,w1.svg,900,w1.H);
    const w2=wordmark(app,L,true,badge,900);r.fc=await render(`${id}-wordmark-colour.png`,w2.svg,900,w2.H);out.push(r);}
  const u=p=>url.pathToFileURL(p).href;
  const html=`<!doctype html><html><head><style>body{margin:0;width:2100px;background:#e9ebee;font:600 24px Segoe UI,Arial,sans-serif;color:#111}h1{margin:0;padding:26px 30px 4px;font-size:32px}p.n{margin:0 30px 12px;font:400 19px Segoe UI}
  .row{display:grid;grid-template-columns:430px 620px 920px;gap:24px;padding:16px 30px 22px;border-top:2px solid #cfd2d6;align-items:center}.lab{grid-column:1/4;font-size:25px}.lab b{display:inline-block;background:#111;color:#fff;border-radius:8px;padding:2px 12px;margin-right:10px}
  .ic img{width:410px;height:410px;border-radius:92px;display:block}.home{background:linear-gradient(160deg,#2b3a55,#6d5a7a 60%,#c98f6b);border-radius:28px;padding:24px;display:flex;gap:30px;align-items:flex-end;height:330px;box-sizing:border-box}
  .home figure{margin:0;text-align:center;color:#fff;font:500 15px Segoe UI}.home img{display:block;border-radius:22.37%;margin:0 auto 6px}.wm{display:flex;flex-direction:column;gap:12px}.wm img{width:900px;display:block;border-radius:10px}.wm .w{background:#fff}</style></head><body>
  <h1>${N} - round 3: refined glyphs, glyph-in-the-middle icon, coloured By EzBizi</h1><p class="n">Answer with letters, e.g. "Glyph B, Layout 2, Badge D". Columns: 1024 App Store icon | phone home screen at real size (180 px = iPhone 60pt@3x, 120 px = 60pt@2x, 60 px) | wordmark on white and on colour. "By EzBizi" is the real coloured EzBizi wordmark; it is dropped below 180 px, the name is dropped at 60 px.</p>
  ${out.map((r,i)=>`<div class="row"><div class="lab"><b>${i+1}</b>${r.label}</div><div class="ic"><img src="${u(r.f1024)}"></div><div class="home"><figure><img src="${u(r.f180)}" width="180" height="180">180 px</figure><figure><img src="${u(r.f120)}" width="120" height="120">120 px</figure><figure><img src="${u(r.f60)}" width="60" height="60">60 px</figure></div><div class="wm"><img class="w" src="${u(r.fw)}"><img src="${u(r.fc)}"></div></div>`).join('')}</body></html>`;
  const hp=path.join(OUTD,`${app}-round3.html`);fs.writeFileSync(hp,html);
  await C.send('Emulation.setDeviceMetricsOverride',{width:2100,height:800,deviceScaleFactor:1,mobile:false});
  await C.send('Page.navigate',{url:u(hp)});await new Promise(r=>setTimeout(r,1800));
  const h=await C.evalJS('document.body.scrollHeight');await C.send('Emulation.setDeviceMetricsOverride',{width:2100,height:h,deviceScaleFactor:1,mobile:false});await new Promise(r=>setTimeout(r,500));
  const shot=await C.send('Page.captureScreenshot',{format:'png',clip:{x:0,y:0,width:2100,height:h,scale:1}});
  fs.writeFileSync(path.join(OUTD,`${app}-round3-sheet.png`),Buffer.from(shot.data,'base64'));console.log('sheet',app,h);}
 }finally{C.stop();}})().catch(e=>{console.error(e);process.exit(1);});
