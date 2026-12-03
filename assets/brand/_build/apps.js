// App family on the approved U1 system (Jose 12-02): EzChat, EzTech, EzCall, EzClient.
// Large near-white glyph surface, name across it ("Ez" in the app colour, rest ink), coloured "By EzBizi" under it,
// soft drop shadows, darker gradient background. 120 px = white glyph + name, 60 px = white glyph only.
const fs=require('fs'),path=require('path');
const I=require('./ideas2.js'),I3=require('./ideas3.js'),I5=require('./ideas5.js'),G=require('./glyphs.js'),P=require('./path.js');
const X=G.X,S=G.S,BASE=G.BASE,CAP=G.CAP,XH=G.XH,R=X.r0;
const WHITE='#FFFFFF',INK='#0D151D';
// ---------- letters for the new names (same construction as the Chat/Tech letters) ----------
function l(x0){return {d:X.glyph([[[x0,CAP,R],[x0+X.SW,CAP,R],[x0+X.SW,BASE,R],[x0,BASE,R]]]),w:X.SW};}
function n(x0){const W=236,s=X.SW;return {d:X.glyph([[[x0,XH,R],[x0+W,XH,X.RL],[x0+W,BASE,R],[x0+W-s,BASE,R],[x0+W-s,XH+s,R],[x0+s,XH+s,R],[x0+s,BASE,R],[x0,BASE,R]]]),w:W};}
function i(x0){const dx=x0-1152.8;return {d:X.translateD(X.istem1,dx),dot:X.translateD(X.idot1,dx),w:64.3};}
const LET={ezchat:[X.C_,X.h,X.a,X.t],eztech:[X.T,X.e,X.c,X.h],ezcall:[X.C_,X.a,l,l],ezclient:[X.C_,l,i,X.e,n,X.t]};
const KERN={'T,e':-70};
const WORD_SHIFT={eztech:-60};
function nameWord(app){let x=X.WORD_X+(WORD_SHIFT[app]||0),prev=null;const ds=[],dots=[];for(const L of LET[app]){const k=prev&&KERN[prev.name+','+L.name];if(k)x+=k;const g=L(x);ds.push(g.d);if(g.dot)dots.push(g.dot);x+=g.w+X.GAP;prev=L;}return {d:ds.join(''),dots:dots.join('')};}
function bboxD(ds){let b=[1e9,1e9,-1e9,-1e9];for(const d of ds){if(!d)continue;const q=P.bbox(P.parse(d));b=[Math.min(b[0],q[0]),Math.min(b[1],q[1]),Math.max(b[2],q[2]),Math.max(b[3],q[3])];}return b;}
function nameMark(app,ezCol,nameCol,dotCol=ezCol){const w=nameWord(app);const parts=[[G.E+G.z,ezCol,''],[w.d,nameCol,' fill-rule="evenodd"'],[w.dots,dotCol,'']].filter(p=>p[0]);const b=bboxD(parts.map(p=>p[0]));
  return {inner:parts.map(([d,c,r])=>`<path fill="${c}"${r} d="${d}"/>`).join(''),bbox:b,w:b[2]-b[0],h:b[3]-b[1]};}
// ---------- upright geometric glyphs ----------
const rp=pts=>P.toD(X.rpoly(pts));
function circD(cx,cy,r){const K=0.5523*r;return `M${cx+r},${cy}C${cx+r},${cy+K} ${cx+K},${cy+r} ${cx},${cy+r}C${cx-K},${cy+r} ${cx-r},${cy+K} ${cx-r},${cy}C${cx-r},${cy-K} ${cx-K},${cy-r} ${cx},${cy-r}C${cx+K},${cy-r} ${cx+r},${cy-K} ${cx+r},${cy}Z`;}
const rot=(pts,deg)=>{const a=deg*Math.PI/180,c=Math.cos(a),s=Math.sin(a);return pts.map(([x,y,r])=>[x*c-y*s,x*s+y*c,r]);};
const mv=(pts,dx,dy,k=1)=>pts.map(([x,y,r])=>[x*k+dx,y*k+dy,r*k]);
function handsetPolys(tilt){const Rm=150,t=58,a0=-158,a1=-22,A=d=>d*Math.PI/180;const band=[];
  for(let k=0;k<=24;k++){const a=A(a0+(a1-a0)*k/24);band.push([(Rm+t/2)*Math.cos(a),(Rm+t/2)*Math.sin(a),0]);}
  for(let k=24;k>=0;k--){const a=A(a0+(a1-a0)*k/24);band.push([(Rm-t/2)*Math.cos(a),(Rm-t/2)*Math.sin(a),0]);}
  const cup=ang=>{const a=A(ang),c=Math.cos(a),s=Math.sin(a);const r1=Rm-96,r2=Rm+36,hw=64;return [[r1,-hw],[r2,-hw],[r2,hw],[r1,hw]].map(([r,w])=>[r*c-w*s,r*s+w*c,30]);};
  return [band,cup(a0+14),cup(a1-14)].map(p=>rot(mv(p,0,40),tilt));}
function arcBand(cx,cy,r,t,a0,a1){const A=d=>d*Math.PI/180,pts=[];for(let k=0;k<=16;k++){const a=A(a0+(a1-a0)*k/16);pts.push([cx+(r+t/2)*Math.cos(a),cy+(r+t/2)*Math.sin(a),k===0||k===16?t/2:0]);}
  for(let k=16;k>=0;k--){const a=A(a0+(a1-a0)*k/16);pts.push([cx+(r-t/2)*Math.cos(a),cy+(r-t/2)*Math.sin(a),k===0||k===16?t/2:0]);}return pts;}
// EzCall final (Jose 12-02: "just the phone logo"): a big upright classic receiver - a thick arched handle that
// carries the name, with flared ear/mouth cups at its ends, tilted outward
function fatHandset(){const top=[],bot=[];const L=250;
  for(let k=0;k<=24;k++){const x=-L+2*L*k/24,u=1-(x/L)**2;top.push([x,-110-74*u,0]);}
  for(let k=24;k>=0;k--){const x=-L+2*L*k/24,u=1-(x/L)**2;bot.push([x,96-30*u,0]);}
  top[0][2]=70;top[24][2]=70;bot[0][2]=30;bot[24][2]=30;
  // cup: flared block hanging from the handle end, wider at the face, rotated outward
  const cup=side=>{const base=[[-78,0,30],[78,0,30],[112,190,46],[-112,190,46]];const ang=-side*22*Math.PI/180,c=Math.cos(ang),s2=Math.sin(ang);
    return base.map(([x,y,r])=>[side*(L-50)+x*c-y*s2,20+x*s2+y*c,r]);};
  return [[...top,...bot],cup(1),cup(-1)];}
// EzCall final (desk 12-02): the standard dialer handset, lying diagonally (ear cup top-left, mouth cup bottom-right),
// drawn heavy so "EzCall" can sit across its middle
function dialHandset(){const Rm=150,t=86,a0=-158,a1=-22,A=d=>d*Math.PI/180;const band=[];
  for(let k=0;k<=28;k++){const a=A(a0+(a1-a0)*k/28);band.push([(Rm+t/2)*Math.cos(a),(Rm+t/2)*Math.sin(a),0]);}
  for(let k=28;k>=0;k--){const a=A(a0+(a1-a0)*k/28);band.push([(Rm-t/2)*Math.cos(a),(Rm-t/2)*Math.sin(a),0]);}
  const cup=ang=>{const a=A(ang),c=Math.cos(a),s2=Math.sin(a);const r1=Rm-104,r2=Rm+t/2+6,hw=78;return [[r1,-hw,40],[r2,-hw,44],[r2,hw,44],[r1,hw,40]].map(([r,w,rr])=>[r*c-w*s2,r*s2+w*c,rr]);};
  return [band,cup(a0+16),cup(a1-16)].map(p=>rot(mv(p,0,40),-135));}
// EzCall handsets (Jose 12-02 "change the ezcall icon"): smooth, rounded classic receivers
function smoothHandset({Rm=150,t=64,a0=-150,a1=-30,hw=70,r1off=-84,r2off=40,cr=62,tilt=-135,waves=false}={}){const A=d=>d*Math.PI/180;const band=[];
  for(let k=0;k<=32;k++){const a=A(a0+(a1-a0)*k/32);band.push([(Rm+t/2)*Math.cos(a),(Rm+t/2)*Math.sin(a),0]);}
  for(let k=32;k>=0;k--){const a=A(a0+(a1-a0)*k/32);band.push([(Rm-t/2)*Math.cos(a),(Rm-t/2)*Math.sin(a),0]);}
  const cup=ang=>{const a=A(ang),c=Math.cos(a),s2=Math.sin(a);return [[Rm+r1off,-hw,cr],[Rm+r2off,-hw,cr*0.7],[Rm+r2off,hw,cr*0.7],[Rm+r1off,hw,cr]].map(([r,w,rr])=>[r*c-w*s2,r*s2+w*c,rr]);};
  const T=p=>rot(mv(p,0,40),tilt);
  const out=[band,cup(a0+10),cup(a1-10)].map(p=>rp(T(p)));
  if(waves){out.push(rp(arcBand(26,-26,104,28,-80,-10)),rp(arcBand(26,-26,154,28,-80,-10)));}
  return out;}
function bubbleUpright(){const W=400,H=280;const body=rp([[0,0,92],[W,0,92],[W,H,92],[170,H,20],[16,H+92,12],[0,H-78,20]]);
  const dots=[0,1,2].map(i=>{const x=W/2+(i-1)*86,y=H/2,z=26;return rp([[x-z,y-z,12],[x+z,y-z,12],[x+z,y+z,12],[x-z,y+z,12]]);});return {body,dots};}
const MATERIAL_CALL='M20.01 15.38c-1.23 0-2.42-.2-3.53-.56-.35-.12-.74-.03-1.01.24l-1.57 1.97c-2.83-1.35-5.48-3.9-6.89-6.83l1.95-1.66c.27-.28.35-.67.24-1.02-.37-1.11-.56-2.3-.56-3.53 0-.54-.45-.99-.99-.99H4.19C3.65 3 3 3.24 3 3.99 3 13.28 10.73 21 20.01 21c.71 0 .99-.63.99-1.18v-3.45c0-.54-.45-.99-.99-.99z';
function materialCall(k=22){return P.toD(P.mapSegs(P.parse(MATERIAL_CALL),q=>[(q[0]-12)*k,(q[1]-12)*k]));}
const GLYPHS={
  'ezchat:U':{surface:()=>[{solids:[bubbleUpright().body],cuts:[]}],white:()=>[{solids:[bubbleUpright().body],cuts:bubbleUpright().dots}],vc:0.40,ox:0,gw:0.76,gh:0.74,tb:[0.11,0.12,0.89,0.63]},
  'ezchat:A':{surface:()=>I.glyph('ezchat','A').map(L=>({...L,cuts:[]})),white:()=>I.glyph('ezchat','A'),vc:0.40,ox:-0.004,tx:0.024},
  'eztech:A':{gw:0.74,gh:0.74,tb:[0.17,0.36,0.83,0.64],surface:()=>I5.gearUpright(true),white:()=>I5.gearUpright(true),vc:0.5,ox:0},
  // EzCall: a round call-button surface with the handset embossed in a light tint; small sizes = white handset
  // EzCall: a round call-button surface with a small handset embossed above the name; small sizes = white handset
  'ezcall:A':{surface:()=>[{solids:[circD(0,0,200)],cuts:[]}],emboss:()=>handsetPolys(-135).map(p=>rp(mv(p,0,-112,0.40))),white:()=>[{solids:handsetPolys(-135).map(rp),cuts:[]}],vc:0.6,ox:0,nw:0.54,nws:0.58},
  'ezcall:B':{surface:()=>[{solids:[circD(0,0,200)],cuts:[]}],emboss:()=>handsetPolys(-135).map(p=>rp(mv(p,-12,-94,0.34))).concat([rp(arcBand(-8,-100,46,14,-78,-12)),rp(arcBand(-8,-100,68,14,-78,-12))]),
    white:()=>[{solids:handsetPolys(-135).map(p=>rp(mv(p,-20,20,0.86))).concat([rp(arcBand(10,-10,120,30,-80,-10)),rp(arcBand(10,-10,176,30,-80,-10))]),cuts:[]}],vc:0.6,ox:0,nw:0.54,nws:0.58},
  'ezcall:M':{surface:()=>[{solids:[materialCall()],cuts:[]}],white:()=>[{solids:[materialCall()],cuts:[]}],vc:0.5,ox:0,gw:0.74,gh:0.74,tb:[0.40,0.05,0.97,0.60]},
  'ezcall:a':{surface:()=>[{solids:smoothHandset(),cuts:[]}],white:()=>[{solids:smoothHandset(),cuts:[]}],vc:0.5,ox:0,gw:0.70,gh:0.70},
  'ezcall:b':{surface:()=>[{solids:smoothHandset({Rm:160,t:96,a0:-155,a1:-25,hw:86,r1off:-96,r2off:52,cr:40}),cuts:[]}],white:()=>[{solids:smoothHandset({Rm:160,t:96,a0:-155,a1:-25,hw:86,r1off:-96,r2off:52,cr:40}),cuts:[]}],vc:0.5,ox:0,gw:0.72,gh:0.72},
  'ezcall:c':{surface:()=>[{solids:smoothHandset({waves:true}),cuts:[]}],white:()=>[{solids:smoothHandset({waves:true}),cuts:[]}],vc:0.55,ox:0,gw:0.72,gh:0.72},
  'ezcall:R':{surface:()=>[{solids:handsetPolys(-135).map(rp),cuts:[]}],white:()=>[{solids:handsetPolys(-135).map(rp),cuts:[]}],vc:0.5,ox:0,gw:0.70,gh:0.70},
  'ezcall:D':{surface:()=>[{solids:handsetPolys(-135).map(rp),cuts:[]}],white:()=>[{solids:handsetPolys(-135).map(rp),cuts:[]}],vc:0.80,hx:0.645,ox:0,nw:0.33,nws:0.38,gh:0.74,gw:0.74},
  'ezcall:H':{surface:()=>[{solids:fatHandset().map(rp),cuts:[]}],white:()=>[{solids:fatHandset().map(rp),cuts:[]}],vc:0.34,ox:0,nw:0.40,nws:0.40,gh:0.66},
  'ezclient:A':{gw:0.74,gh:0.72,tb:[0.19,0.36,0.81,0.64],surface:()=>[{solids:[rp([[-188,-8,22],[0,-188,26],[188,-8,22],[162,-8,0],[162,176,30],[-162,176,30],[-162,-8,0]])],cuts:[]}],
    white:()=>[{solids:[rp([[-188,-8,22],[0,-188,26],[188,-8,22],[162,-8,0],[162,176,30],[-162,176,30],[-162,-8,0]])],cuts:[rp([[-44,62,26],[44,62,26],[44,176,0],[-44,176,0]])]}],vc:0.63,ox:0,nw:0.52,nws:0.54},
  'ezclient:B':{surface:()=>[{solids:[circD(0,-126,74),rp([[-182,214,30],[-182,56,80],[-120,-6,40],[120,-6,40],[182,56,80],[182,214,30]])],cuts:[]}],
    white:()=>[{solids:[circD(0,-126,74),rp([[-182,214,30],[-182,56,80],[-120,-6,40],[120,-6,40],[182,56,80],[182,214,30]])],cuts:[]}],vc:0.76,ox:0,gh:0.70,nw:0.50,nws:0.56},
  'ezclient:C':{surface:()=>[{solids:[rp([[-178,-136,44],[178,-136,44],[178,176,44],[-178,176,44]]),rp([[-112,-186,18],[-74,-186,18],[-74,-104,18],[-112,-104,18]]),rp([[74,-186,18],[112,-186,18],[112,-104,18],[74,-104,18]])],cuts:[]}],
    white:()=>[{solids:[rp([[-178,-136,44],[178,-136,44],[178,176,44],[-178,176,44]]),rp([[-112,-196,18],[-74,-196,18],[-74,-96,18],[-112,-96,18]]),rp([[74,-196,18],[112,-196,18],[112,-96,18],[74,-96,18]])],
      cuts:[rp([[-178,-64,0],[178,-64,0],[178,-40,0],[-178,-40,0]]),rp([[-96,48,12],[-60,12,12],[-20,52,8],[64,-32,12],[100,4,12],[-20,124,12]])]}],vc:0.58,ox:0},
};
// ---------- palettes ----------
const PAL={
  ezchat:{BG:['#00733F','#008E51','#0AA064'],EZS:'#00703D',EZSD:'#2BD687',EZG:'sat',EZ:'#00B368',ACC:'#00C875',SURF:{top:'#F4FFFA',bot:'#D3F6E6'},PALE:{top:'#E6FAF1',bot:'#CFF3E3'},EMB:'#C9EEDC',NAME:'EzChat',EZL:'#B4F8D7'},
  eztech:{EZS:'#FF2A3D',BG:['#9E0713','#C90D1D','#DA2F3C'],EZ:'#E3101F',ACC:'#ED1123',SURF:{top:'#FFF6F7',bot:'#FBDDE0'},PALE:{top:'#FEEAEC',bot:'#FBD5D9'},EMB:'#F7CDD1',NAME:'EzTech',EZL:'#FFC9CE'},
  ezcall:{EZS:'#8F4DFF',BG:['#3F1585','#5B21B6','#7334D6'],EZ:'#7C3AED',ACC:'#7C3AED',SURF:{top:'#FBF8FF',bot:'#E9DFFC'},PALE:{top:'#F2ECFE',bot:'#E3D6FB'},EMB:'#A98BEB',NAME:'EzCall',EZL:'#C9B0FF',GLASSNAME:'#FFFFFF',SMALLNAME:'#FFFFFF'},
  ezclient:{EZS:'#FF7A1A',BG:['#B23A06','#DD5A0A','#F07A1C'],EZ:'#F26A0C',ACC:'#F97316',SURF:{top:'#FFFAF5',bot:'#FCE5D2'},PALE:{top:'#FEF1E6',bot:'#FCE2CC'},EMB:'#F9D7BC',NAME:'EzClient',EZL:'#FFD6B5'},
};
function bgDefs(app,W,H,id='bg'){const [a,b,c]=PAL[app].BG;return `<linearGradient id="${id}" x1="0" y1="${H}" x2="${W}" y2="0" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="${a}"/><stop offset=".5" stop-color="${b}"/><stop offset="1" stop-color="${c}"/></linearGradient>`;}
const fitW=I3.fitW;
// glyph inner with optional emboss (ezcall)
function surfaceMark(app,key,fill,{shadow,opacity=1,embossCol}={}){const g=GLYPHS[`${app}:${key}`];const gl=I.glyphInner(g.surface(),fill,{shadow});
  if(g.emboss&&embossCol){const ds=g.emboss();gl.inner+=`<path fill="${embossCol}" d="${ds.join('')}"/>`;}
  if(opacity<1)gl.inner=`<g opacity="${opacity}">${gl.inner}</g>`;return gl;}
function recol(m,map){let s=m.inner;for(const [a,b] of Object.entries(map))s=s.split(`fill="${a}"`).join(`fill="${b}"`);return {...m,inner:s};}
// scheme: 'colour' (icon surface), 'paper' (on white), 'black', 'white' (one colour)
function u1Body(app,key,W,H,scheme,small){const p=PAL[app],g=GLYPHS[`${app}:${key}`];const S0=Math.min(W,H);
  let gl,nm,by;const byNone=I.byBlock('none');
  if(scheme==='glass'||scheme==='glassdark'){gl=surfaceMark(app,key,{top:'#FFFFFF',bot:'#FFFFFF'},{opacity:0.38});
    // on a dark or unknown background (iOS dark icon, dark logo, dark email) the rest of the name is white, not ink
    nm=I5.shadowed(nameMark(app,p.EZG==='sat'?(scheme==='glassdark'?(p.EZSD||p.EZS):p.EZS):p.EZL,WHITE),small?0.55:0.48); /* dark contexts get a brighter green so Ez still reads */ /* Jose 12-02: the text after Ez is white */by=I5.shadowed(recol(byNone,{'#000000':WHITE}),small?0.55:0.45);}
  else if(scheme==='colour'||scheme==='paper'){gl=surfaceMark(app,key,scheme==='paper'?p.PALE:p.SURF,{shadow:scheme==='colour',embossCol:scheme==='paper'?p.PALE.bot:p.EMB});
    nm=I5.shadowed(nameMark(app,p.EZ,INK),scheme==='paper'?0.14:(small?0.30:0.22));by=I5.shadowed(byNone,scheme==='paper'?0.12:(small?0.26:0.18));}
  else{const c=scheme==='black'?'#000000':WHITE;gl=surfaceMark(app,key,{top:c,bot:c},{opacity:scheme==='black'?0.10:0.20});
    nm=nameMark(app,c,c);by=recol(byNone,{'#000000':c,'#00AEEF':c});}
  const G1=fitW(gl,0,0,S0*(g.gw||0.70),S0*(g.gh||0.62));const c=G1.h*g.vc;
  if(g.tb){const bx=[g.tb[0]*G1.w,g.tb[1]*G1.h,g.tb[2]*G1.w,g.tb[3]*G1.h];const tw=bx[2]-bx[0],th=bx[3]-bx[1];const pad=Math.min(tw,th)*0.08;
    const nr=nm.h/nm.w,br=by.h/by.w,bwr=0.54,gr=0.06; // by width = 0.54 x name width, gap = 0.06 x name width
    const nwid=Math.min(tw-2*pad,(th-2*pad)/(nr+gr+bwr*br));const N2=fitW(nm,0,0,nwid,S0),B2=fitW(by,0,0,nwid*bwr,S0);
    const blockH=N2.h+nwid*gr+B2.h;const gx=W/2-G1.w/2+g.ox*S0;const tcx=gx+(bx[0]+bx[2])/2;const ttop=(bx[1]+bx[3])/2-blockH/2;
    const items=[[G1,W/2+g.ox*S0,0],[N2,tcx,ttop],[B2,tcx,ttop+N2.h+nwid*gr]];
    const top=Math.min(...items.map(q=>q[2])),bot=Math.max(...items.map(q=>q[2]+q[0].h));const shift=H/2-(top+bot)/2;
    return items.map(([q,cx,tt])=>q.at(cx,tt+shift)).join('');}
  const N=fitW(nm,0,0,S0*(small?(g.nws||0.62):(g.nw||0.56)),S0);const B=fitW(by,0,0,S0*(small?0.40:0.30)*(g.nw?g.nw/0.56:1),S0);
  const gap=S0*0.03;const t=c-(N.h+gap+B.h)/2+B.h*0.25;
  const tx=(g.tx||0)*S0+(g.hx!=null?(g.hx-0.5)*G1.w:0);const items=[[G1,W/2+g.ox*S0,0],[N,W/2+tx,t],[B,W/2+tx,t+N.h+gap]];
  const top=Math.min(...items.map(q=>q[2])),bot=Math.max(...items.map(q=>q[2]+q[0].h));const shift=H/2-(top+bot)/2;
  return items.map(([q,cx,tt])=>q.at(cx,tt+shift)).join('');}
// white glyph (+ name) for small sizes; on paper the glyph uses the app colour
function smallBody(app,key,Sz,{name=true,paper=false,frac=1}={}){const p=PAL[app],g=GLYPHS[`${app}:${key}`];
  const fill=paper?{top:p.BG[2],bot:p.BG[0]}:I3.FILLS[app]||{top:'#FFFFFF',bot:'#EEF1F4'};const gl=I.glyphInner(g.white(),fill,{shadow:false});const parts=[];
  if(Sz<=64||!name)parts.push([fitW(gl,0,0,Sz*0.56*frac,Sz*0.5*frac),0]);
  else{parts.push([fitW(gl,0,0,Sz*0.42*frac,Sz*0.36*frac),0]);parts.push([fitW(paper?nameMark(app,p.EZ,INK):nameMark(app,p.EZL,WHITE),0,0,Sz*0.5*frac,Sz),Sz*0.06*frac]);}
  const total=parts.reduce((a,[q,gg])=>a+q.h+gg,0);let y=Sz/2-total/2,body='';for(const [q,gg] of parts){y+=gg;body+=q.at(Sz/2,y);y+=q.h;}return body;}
const svg=(W,H,defs,body)=>`<svg xmlns="http://www.w3.org/2000/svg" width="${W}" height="${H}" viewBox="0 0 ${W} ${H}"><defs>${defs}</defs>${body}</svg>`;
// full-bleed square icon; paper=true -> white background (light-mode)
function icon(app,key,Sz,{paper=false}={}){const bg=paper?`<rect width="${Sz}" height="${Sz}" fill="#FFFFFF"/>`:`<rect width="${Sz}" height="${Sz}" fill="url(#bg)"/>`;
  return svg(Sz,Sz,paper?'':bgDefs(app,Sz,Sz),bg+(Sz<180?smallBody(app,key,Sz,{paper}):u1Body(app,key,Sz,Sz,paper?'paper':'glass',Sz<=200)));}
module.exports={PAL,GLYPHS,LET,nameMark,u1Body,smallBody,icon,bgDefs,svg,surfaceMark,fitW};
