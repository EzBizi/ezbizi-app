// EzBizi glyph library. Original letters come verbatim from Jose's ezbizi-apple.svg.
// Chat/Tech letters are constructed upright on the same metrics, then sheared with the
// same slant as the originals (dx/dy = 0.3822).
const fs=require('fs');const P=require('./path.js');
const SRC=require('path').join(__dirname,'..','source','ezbizi-apple.svg');
const svg=fs.readFileSync(SRC,'utf8');
const orig=[...svg.matchAll(/<path class="(cls-\d)" d="([^"]+)"/g)].map(m=>m[2]);
const polys=[...svg.matchAll(/<polygon class="cls-1" points="([^"]+)"/g)].map(m=>m[1]);
const [E,z,B,idot1,istem1,z2,idot2,istem2]=orig;
const S=0.3822,BASE=1189.53,XH=914.82,CAP=811.47;
const SW=64.33;      // lowercase stem/bar
const CSW=76.5;      // cap stem
const CBAR=68.54;    // cap bar
const GAP=42;        // upright gap between letters
const r0=5.3;        // small corner radius
const skew=q=>[q[0]+S*(BASE-q[1]),q[1]];
const unskewX=(x,y)=>x-S*(BASE-y);
// rounded polygon: pts = [[x,y,r],...] (upright), returns segs
function rpoly(pts){
  const n=pts.length,K=0.5523,segs=[];
  const cut=k=>{const [x,y,r]=pts[k];const p=pts[(k-1+n)%n],q=pts[(k+1)%n];
    const d1=Math.hypot(p[0]-x,p[1]-y),d2=Math.hypot(q[0]-x,q[1]-y);const rr=Math.min(r,d1/2,d2/2);
    const a=[x+(p[0]-x)*rr/d1,y+(p[1]-y)*rr/d1],b=[x+(q[0]-x)*rr/d2,y+(q[1]-y)*rr/d2];
    return {a,b,c1:[a[0]+(x-a[0])*K,a[1]+(y-a[1])*K],c2:[b[0]+(x-b[0])*K,b[1]+(y-b[1])*K]};};
  const cs=pts.map((_,k)=>cut(k));
  segs.push({t:'M',p:cs[0].b});
  for(let k=1;k<=n;k++){const c=cs[k%n];const prev=cs[k-1].b;segs.push({t:'C',p:[prev,prev,c.a,c.a],line:1});segs.push({t:'C',p:[c.a,c.c1,c.c2,c.b]});}
  segs.push({t:'Z'});return segs;
}
function glyph(polyList){return polyList.map(pl=>P.toD(P.mapSegs(rpoly(pl),skew))).join('');}
const B_=BASE,X_=XH,T_=CAP,R=r0;
const RL=50; // lowercase big radius (z: ~48-55)
// ---- constructed letters, x0 = upright left edge ----
function C_(x0){ // E with the middle bar removed (exact original geometry otherwise)
  const d=E.replace('l-27.41,71.71c-1.34,3.52-.26,5.27,3.26,5.27h161.88c3.51,0,4.6,1.76,3.26,5.27l-23.18,60.64c-1.34,3.52-3.78,5.27-7.29,5.27h-161.88c-3.52,0-5.95,1.76-7.29,5.27l-29.22,76.46','l-87.87,229.89');
  if(d===E)throw new Error('C cut failed');
  const dx=x0-235.3; // E upright left
  return {d:translateD(d,dx),w:261.6};
}
function T(x0){const W=300,cx=x0+W/2,h=CSW/2,y1=T_+CBAR;
  return {d:glyph([[[x0,T_,R],[x0+W,T_,R],[x0+W,y1,R],[cx+h,y1,R],[cx+h,B_,R],[cx-h,B_,R],[cx-h,y1,R],[x0,y1,R]]]),w:W};}
function h(x0){const W=236,s=SW;
  return {d:glyph([[[x0,T_,R],[x0+s,T_,R],[x0+s,X_,R],[x0+W,X_,RL],[x0+W,B_,R],[x0+W-s,B_,R],[x0+W-s,X_+s,R],[x0+s,X_+s,R],[x0+s,B_,R],[x0,B_,R]]]),w:W};}
function a(x0){const W=236,s=SW,tb=62,gap=44,mb=56,m=X_+tb+gap,bb=62;
  return {d:glyph([
    [[x0,X_,R],[x0+W,X_,RL],[x0+W,B_,R],[x0,B_,RL],[x0,m,30],[x0+W-s,m,R],[x0+W-s,X_+tb,R],[x0,X_+tb,R]],
  ])+holes([[[x0+s,m+mb,R],[x0+s,B_-bb,R],[x0+W-s,B_-bb,R],[x0+W-s,m+mb,R]]]),w:W};}
function t(x0){const W=176,s=SW,sx=x0+44,top=X_-72,cb=62,fb=62;
  return {d:glyph([[[sx,top,R],[sx+s,top,R],[sx+s,X_,R],[x0+W,X_,R],[x0+W,X_+cb,R],[sx+s,X_+cb,R],[sx+s,B_-fb,R],[x0+W,B_-fb,R],[x0+W,B_,R],[sx,B_,RL],[sx,X_+cb,R],[x0,X_+cb,R],[x0,X_,R],[sx,X_,R]]]),w:W};}
function e(x0){const W=236,s=SW,tb=62,mb=56,bb=62;const ct=X_+tb,cbm=X_+(274.71-tb-bb-mb)/2+tb+3; // counter bottom
  const mt=cbm,mbot=mt+mb;
  return {d:glyph([[[x0,X_,RL],[x0+W,X_,RL],[x0+W,mbot,R],[x0+s,mbot,R],[x0+s,B_-bb,R],[x0+W,B_-bb,R],[x0+W,B_,R],[x0,B_,RL]]])
    +holes([[[x0+s,ct,R],[x0+s,mt,R],[x0+W-s,mt,R],[x0+W-s,ct,R]]]),w:W};}
function c(x0){const W=224,s=SW,tb=62,bb=62;
  return {d:glyph([[[x0,X_,RL],[x0+W,X_,R],[x0+W,X_+tb,R],[x0+s,X_+tb,R],[x0+s,B_-bb,R],[x0+W,B_-bb,R],[x0+W,B_,R],[x0,B_,RL]]]),w:W};}
// holes are wound the other way (pts given counter-clockwise) and filled with evenodd-safe nonzero
function holes(list){return glyph(list);} // drawn with fill-rule evenodd on the group
function translateD(d,dx){const segs=P.parse(d);return P.toD(P.mapSegs(segs,q=>[q[0]+dx,q[1]]));}
// word builder (upright x start)
const KERN={'T,e':-70};
function word(letters,x0){let x=x0;const ds=[];const pos=[];let prev=null;for(const L of letters){if(prev&&KERN[prev.name+','+L.name])x+=KERN[prev.name+','+L.name];const g=L(x);pos.push(x);ds.push(g.d);x+=g.w+GAP;prev=L;}return {d:ds.join(''),right:x-GAP,pos};}
const WORD_X=819.0; // upright left of B
function arrowFor(leftUp,rightUp){ // upright left/right of the word at cap height -> sheared x
  const L=leftUp+S*(BASE-CAP)-1.2, Rt=rightUp+S*(BASE-CAP)-1.5;
  const [shaft,head]=polys.map(P.polyPoints);
  const dxHead=Rt-1747.72;
  const sh=[[L,762.57],[1606.51+dxHead,752.32],[1606.51+dxHead,772.82]];
  const hd=head.map(p=>[p[0]+dxHead,p[1]]);
  return P.toD(P.fromPoly(sh))+P.toD(P.fromPoly(hd));
}
const ARROW_BIZI=polys.map(s=>P.toD(P.fromPoly(P.polyPoints(s)))).join('');
function build(app){
  if(app==='ezbizi')return {ez:E+z,accent2:idot1+idot2,word:B+istem1+z2+istem2,arrow:ARROW_BIZI,evenodd:false};
  const letters=app==='ezchat'?[C_,h,a,t]:[T,e,c,h];
  const w=word(letters,WORD_X);
  // EzTech: the h ascender sits under the arrow head exactly like the last i-dot does in EzBizi
  const tipUp=app==='eztech'?w.pos[3]+SW:w.right;
  return {ez:E+z,accent2:'',word:w.d,arrow:arrowFor(WORD_X,tipUp),evenodd:true};
}
// monogram arrow: over "Ez" (E upright left 235.3 .. z upright right 776.9)
function monoArrow(){return arrowFor(235.3+8,776.9);}
module.exports={build,monoArrow,E,z,S,BASE,CAP,XH};
// ---- internals for the app-glyph / By EzBizi round (2026-12-02) ----
module.exports.X={rpoly,glyph,skew,word,C_,T,e,c,h,a,t,B,istem1,istem2,z2,idot1,idot2,ARROW_BIZI,WORD_X,SW,CSW,GAP,r0,RL,translateD};
