const G=require('./glyphs.js');const P=require('./path.js');
const ACCENT={ezbizi:'#00AEEF',ezchat:'#00C875',eztech:'#ED1123'};
// scheme: dark (word white), light (word black), black, white, tinted (gray accent, white word)
function colors(app,scheme){const ac=ACCENT[app];
  switch(scheme){case 'dark':return {ac,fg:'#FFFFFF'};case 'light':return {ac,fg:'#000000'};
    case 'black':return {ac:'#000000',fg:'#000000'};case 'white':return {ac:'#FFFFFF',fg:'#FFFFFF'};
    case 'tinted':return {ac:'#A6A6A6',fg:'#FFFFFF'};default:throw new Error(scheme);}}
function bboxOf(ds){let b=[1e9,1e9,-1e9,-1e9];for(const d of ds){if(!d)continue;const q=P.bbox(P.parse(d));b=[Math.min(b[0],q[0]),Math.min(b[1],q[1]),Math.max(b[2],q[2]),Math.max(b[3],q[3])];}return b;}
// kind: 'wordmark' | 'monogram'
function mark(app,scheme,kind='wordmark'){
  const g=G.build(app);const {ac,fg}=colors(app,scheme);
  let parts;
  if(kind==='monogram')parts=[[G.E+G.z,ac,'nonzero'],[G.monoArrow(),fg,'nonzero']];
  else parts=[[g.ez,ac,'nonzero'],[g.accent2,ac,'nonzero'],[g.word,fg,'evenodd'],[g.arrow,fg,'nonzero']];
  parts=parts.filter(p=>p[0]);
  const bb=bboxOf(parts.map(p=>p[0]));
  const inner=parts.map(([d,col,fr])=>`<path fill="${col}"${fr==='evenodd'?' fill-rule="evenodd"':''} d="${d}"/>`).join('');
  return {inner,bbox:bb,w:bb[2]-bb[0],h:bb[3]-bb[1]};
}
// place mark into a box: returns <g> with transform; box = {x,y,w,h}; mode fit
function place(m,box){const s=Math.min(box.w/m.w,box.h/m.h);const tx=box.x+(box.w-m.w*s)/2-m.bbox[0]*s,ty=box.y+(box.h-m.h*s)/2-m.bbox[1]*s;
  return `<g transform="translate(${tx.toFixed(3)} ${ty.toFixed(3)}) scale(${s.toFixed(6)})">${m.inner}</g>`;}
function svgDoc(w,h,body,defs=''){return `<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}" viewBox="0 0 ${w} ${h}">${defs?`<defs>${defs}</defs>`:''}${body}</svg>`;}
// Jose's gradient, mapped to a w x h box (bottom-left #0d151d -> top-right #07344a)
function gradDef(id,w,h){return `<linearGradient id="${id}" x1="0" y1="${h}" x2="${w}" y2="0" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="#0d151d"/><stop offset=".08" stop-color="#0c1721"/><stop offset="1" stop-color="#07344a"/></linearGradient>`;}
// Standalone wordmark SVG in its own tight viewBox (with pad as fraction of height)
function standalone(m,pad=0){const p=m.h*pad;const vb=[m.bbox[0]-p,m.bbox[1]-p,m.w+2*p,m.h+2*p].map(v=>+v.toFixed(2));
  return {svg:`<svg xmlns="http://www.w3.org/2000/svg" viewBox="${vb.join(' ')}" width="${vb[2]}" height="${vb[3]}">${m.inner}</svg>`,w:vb[2],h:vb[3]};}
module.exports={mark,place,svgDoc,gradDef,standalone,ACCENT,colors};
