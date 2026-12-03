// EzPay (Jose 12-03): payments, in the round-12 family. A = gold, B = teal. Glyph: a coin with a check.
const fs=require('fs'),path=require('path'),url=require('url');
const A=require('./apps.js'),L=require('./r12lib.js'),G=require('./glyphs.js'),P=require('./path.js'),C=require('./cdp.js'),PNG=require('./png.js');
const X=G.X,CAP=G.CAP,XH=G.XH,BASE=G.BASE,R=X.r0;

// ---- letters: P (cap, like B's top bowl and stem) and y (descender, as in "By") ----
function Pl(x0){const W=294,s=X.CSW,M=1034,tb=880,mb=962;
  return {d:X.glyph([[[x0,CAP,R],[x0+W,CAP,74],[x0+W,M,74],[x0+s,M,R],[x0+s,BASE,R],[x0,BASE,R]]])+X.glyph([[[x0+s,tb,R],[x0+s,mb,R],[x0+W-X.SW,mb,R],[x0+W-X.SW,tb,R]]]),w:W};}
Object.defineProperty(Pl,'name',{value:'P'});
function yl(x0){const W=236,s=X.SW,D=BASE+112;
  return {d:X.glyph([[[x0,XH,R],[x0+s,XH,R],[x0+s,BASE-s,R],[x0+W-s,BASE-s,R],[x0+W-s,XH,R],[x0+W,XH,R],[x0+W,D,X.RL],[x0+14,D,R],[x0+14,D-s,R],[x0+W-s,D-s,R],[x0+W-s,BASE,R],[x0,BASE,X.RL]]]),w:W};}
A.LET.ezpay=[Pl,X.a,yl];
// ---- glyph: coin with a check (evenodd: disc + inner ring cut + check cut) ----
const rp=pts=>P.toD(X.rpoly(pts));
function circ(cx,cy,r){const K=0.5523*r;return `M${cx+r},${cy}C${cx+r},${cy+K} ${cx+K},${cy+r} ${cx},${cy+r}C${cx-K},${cy+r} ${cx-r},${cy+K} ${cx-r},${cy}C${cx-r},${cy-K} ${cx-K},${cy-r} ${cx},${cy-r}C${cx+K},${cy-r} ${cx+r},${cy-K} ${cx+r},${cy}Z`;}
function circRev(cx,cy,r){const K=0.5523*r;return `M${cx+r},${cy}C${cx+r},${cy-K} ${cx+K},${cy-r} ${cx},${cy-r}C${cx-K},${cy-r} ${cx-r},${cy-K} ${cx-r},${cy}C${cx-r},${cy+K} ${cx-K},${cy+r} ${cx},${cy+r}C${cx+K},${cy+r} ${cx+r},${cy+K} ${cx+r},${cy}Z`;}
// annulus: outer clockwise, inner counter-clockwise, so it is a ring under nonzero (mask) and evenodd fills alike
function ring(cx,cy,ro,ri){return circ(cx,cy,ro)+circRev(cx,cy,ri);}
const coin=()=>[{solids:[circ(0,0,200)],cuts:[ring(0,0,164,140),rp([[-92,6,14],[-56,-30,14],[-22,4,10],[66,-84,14],[102,-48,14],[-22,76,14]])]}];
A.GLYPHS['ezpay:A']={surface:coin,white:coin,vc:0.5,ox:0};
const VAR={A:{name:'gold',bright:'#FFC233',light:'#C98A00',bg:['#1F1500','#322200','#463000']},B:{name:'teal',bright:'#2DD4BF',light:'#0E9F8E',bg:['#021A18','#042A27','#063D38']}};
// ---- horizontal wordmark with the mark top right (same construction as hmarks.js) ----
const bb=ds=>{let b=[1e9,1e9,-1e9,-1e9];for(const d of ds){const q=P.bbox(P.parse(d));b=[Math.min(b[0],q[0]),Math.min(b[1],q[1]),Math.max(b[2],q[2]),Math.max(b[3],q[3])];}return b;};
function hmark(ez,nm){const N=A.nameMark('ezpay',ez,nm,ez);const g=coin()[0];const ds=[...g.solids,...g.cuts];const gb=bb(ds);const h=170,k=h/(gb[3]-gb[1]);const rx=N.bbox[2],by=CAP-22;
  const tx=rx-gb[2]*k,ty=by-gb[3]*k;const mark=`<path fill="${ez}" fill-rule="evenodd" transform="translate(${tx.toFixed(2)} ${ty.toFixed(2)}) scale(${k.toFixed(5)})" d="${ds.join('')}"/>`;
  const box=[N.bbox[0],Math.min(N.bbox[1],by-h),Math.max(N.bbox[2],tx+gb[2]*k),N.bbox[3]];const pad=6;const vb=[box[0]-pad,box[1]-pad,box[2]-box[0]+2*pad,box[3]-box[1]+2*pad].map(v=>+v.toFixed(2));
  return `<?xml version="1.0" encoding="UTF-8"?>\n<svg xmlns="http://www.w3.org/2000/svg" viewBox="${vb.join(' ')}" width="${Math.round(vb[2])}" height="${Math.round(vb[3])}">${N.inner}${mark}</svg>\n`;}
// ---- 24 px tab icon: the coin glyph alone, one colour (currentColor), 24x24 grid with 2 px padding ----
function tabIcon(col='currentColor'){const g=coin()[0];const ds=[...g.solids,...g.cuts];const k=20/400;
  return `<?xml version="1.0" encoding="UTF-8"?>\n<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24"><path fill="${col}" fill-rule="evenodd" transform="translate(12 12) scale(${k})" d="${ds.join('')}"/></svg>\n`;}
// Jose 12-03: "Teal definitely"
L.APPS.ezpay={key:'A',bright:VAR.B.bright,bg:VAR.B.bg};
module.exports={hmark,tabIcon,VAR,TEAL:VAR.B};
