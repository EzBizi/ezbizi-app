// Minimal SVG path parser -> absolute segments; bbox; transforms
function tokenize(d){return d.match(/[a-zA-Z]|-?(?:\d+\.?\d*|\.\d+)(?:e-?\d+)?/g);}
function parse(d){
  const t=tokenize(d);let i=0,cmd,x=0,y=0,sx=0,sy=0;const segs=[];let cur=[];
  const num=()=>parseFloat(t[i++]);
  while(i<t.length){
    if(/[a-zA-Z]/.test(t[i]))cmd=t[i++];
    const rel=cmd===cmd.toLowerCase();const C=cmd.toUpperCase();
    if(C==='Z'){segs.push({t:'Z'});x=sx;y=sy;continue;}
    if(C==='M'){let nx=num(),ny=num();if(rel){nx+=x;ny+=y;}x=nx;y=ny;sx=x;sy=y;segs.push({t:'M',p:[x,y]});cmd=rel?'l':'L';continue;}
    if(C==='L'){let nx=num(),ny=num();if(rel){nx+=x;ny+=y;}segs.push({t:'C',p:[[x,y],[x,y],[nx,ny],[nx,ny]],line:1});x=nx;y=ny;continue;}
    if(C==='H'){let nx=num();if(rel)nx+=x;segs.push({t:'C',p:[[x,y],[x,y],[nx,y],[nx,y]],line:1});x=nx;continue;}
    if(C==='V'){let ny=num();if(rel)ny+=y;segs.push({t:'C',p:[[x,y],[x,y],[x,ny],[x,ny]],line:1});y=ny;continue;}
    if(C==='C'){let a=[num(),num(),num(),num(),num(),num()];if(rel){a=a.map((v,k)=>v+(k%2?y:x));}segs.push({t:'C',p:[[x,y],[a[0],a[1]],[a[2],a[3]],[a[4],a[5]]]});x=a[4];y=a[5];continue;}
    if(C==='S'){let a=[num(),num(),num(),num()];if(rel){a=a.map((v,k)=>v+(k%2?y:x));}const pv=segs[segs.length-1];let c1=[x,y];if(pv&&pv.t==='C'&&!pv.line)c1=[2*x-pv.p[2][0],2*y-pv.p[2][1]];segs.push({t:'C',p:[[x,y],c1,[a[0],a[1]],[a[2],a[3]]]});x=a[2];y=a[3];continue;}
    throw new Error('unsupported '+cmd);
  }
  return segs;
}
function polyPoints(s){const nums=s.trim().split(/[\s,]+/).map(Number);const pts=[];for(let k=0;k<nums.length;k+=2)pts.push([nums[k],nums[k+1]]);return pts;}
function fromPoly(pts){const segs=[{t:'M',p:pts[0]}];for(let k=1;k<pts.length;k++)segs.push({t:'C',p:[pts[k-1],pts[k-1],pts[k],pts[k]],line:1});segs.push({t:'Z'});return segs;}
function mapSegs(segs,f){return segs.map(s=>s.t==='Z'?s:s.t==='M'?{t:'M',p:f(s.p)}:{...s,p:s.p.map(f)});}
function bez(p,t){const u=1-t;return[u*u*u*p[0][0]+3*u*u*t*p[1][0]+3*u*t*t*p[2][0]+t*t*t*p[3][0],u*u*u*p[0][1]+3*u*u*t*p[1][1]+3*u*t*t*p[2][1]+t*t*t*p[3][1]];}
function bbox(segs){let b=[1e9,1e9,-1e9,-1e9];const add=q=>{b[0]=Math.min(b[0],q[0]);b[1]=Math.min(b[1],q[1]);b[2]=Math.max(b[2],q[0]);b[3]=Math.max(b[3],q[1]);};
  for(const s of segs){if(s.t==='M')add(s.p);else if(s.t==='C')for(let k=0;k<=40;k++)add(bez(s.p,k/40));}return b;}
const f=v=>(Math.round(v*100)/100).toString();
function toD(segs){let d='';for(const s of segs){if(s.t==='M')d+=`M${f(s.p[0])},${f(s.p[1])}`;else if(s.t==='Z')d+='Z';else if(s.line)d+=`L${f(s.p[3][0])},${f(s.p[3][1])}`;else d+=`C${s.p.slice(1).map(q=>f(q[0])+','+f(q[1])).join(' ')}`;}return d;}
module.exports={parse,polyPoints,fromPoly,mapSegs,bbox,toD,bez};
