// Round 4: Layout 2 only, glyph sized on Apple's grid, 3 size steps, centred group.
const fs=require('fs'),path=require('path'),url=require('url');
const I=require('./ideas2.js'),C=require('./cdp.js'),PNG=require('./png.js');
const OUTD=path.join(require('os').tmpdir(),'ezbizi-brand-preview');fs.mkdirSync(OUTD,{recursive:true});
const WHITE='#FFFFFF',INK='#0D151D';
const FILLS={ezchat:{top:'#FFFFFF',bot:'#EEF4F1'},eztech:{top:'#FFFFFF',bot:'#F6EEEF'}};
// fit m into width w (and max height h); returns {svg,w,h}
function fitW(m,x,y,w,h){const s=Math.min(w/m.w,h/m.h);return {s,w:m.w*s,h:m.h*s,at:(cx,top)=>`<g transform="translate(${(cx-m.w*s/2-m.bbox[0]*s).toFixed(3)} ${(top-m.bbox[1]*s).toFixed(3)}) scale(${s.toFixed(6)})">${m.inner}</g>`};}
const STEPS={S:0.36,M:0.41,L:0.46,XS:0.30,XM:0.33};
function icon(app,letter,step,Sz,opts={}){
  const gf=STEPS[step];const shadow=Sz>=180;
  const gl=I.glyphInner(I.glyph(app,letter),FILLS[app],{shadow});
  const parts=[];
  if(Sz<=64){parts.push([fitW(gl,0,0,Sz*0.58,Sz*0.52),0]);}
  else{
    const gw=Sz*gf*(Sz<=200?0.88:1);parts.push([fitW(gl,0,0,gw,gw*0.86),0]);
    const small=Sz<=200;const f=Math.min(1,Math.sqrt(gf/0.41));const nameW=Sz*(small?0.47:0.40*f);parts.push([fitW(I.nameMark(app,WHITE,INK),0,0,nameW,Sz),Sz*(small?0.05:0.06)]);
    if(Sz>=180)parts.push([fitW(byOnColour(opts.aid||'plain'),0,0,Sz*(small?0.38:0.24*f),Sz),Sz*(small?0.035:0.04)]);
  }
  const total=parts.reduce((a,[p,g])=>a+p.h+g,0);let y=Sz*0.5-total/2;let body='';
  const OPT={ezchat:{A:-0.014,C:-0.012},eztech:{A:0}};let k=0;for(const [p,g] of parts){y+=g;body+=p.at(Sz/2+(k===0?(OPT[app][letter]||0)*Sz:0),y);y+=p.h;k++;}
  return I.svg(Sz,Sz,I.bgDefs(app,Sz,Sz),`<rect width="${Sz}" height="${Sz}" fill="url(#bg)"/>`+body);
}
// "By EzBizi" straight on the colour: By white, real EzBizi dark-scheme colours (cyan Ez + i-dots, white Bizi + arrow)
let BID=0;
function byOnColour(aid){const b=I.byBlock('none');let inner=b.inner.replace(/fill="#000000"/g,'fill="#FFFFFF"');const h=b.h;const id='by'+(++BID);
  if(aid==='shadow')inner=`<defs><filter id="${id}" x="-10%" y="-30%" width="120%" height="160%"><feDropShadow dx="0" dy="${h*0.025}" stdDeviation="${h*0.035}" flood-color="#0D151D" flood-opacity="0.55"/></filter></defs><g filter="url(#${id})">${inner}</g>`;
  if(aid==='keyline'){const under=b.inner.replace(/fill="[^"]+"/g,'fill="#0D151D" stroke="#0D151D" stroke-width="'+(h*0.05).toFixed(1)+'" stroke-linejoin="round"');inner=under+inner;}
  return {inner,bbox:b.bbox,w:b.w,h:b.h};}
module.exports={icon,byOnColour,fitW,FILLS};
async function render(rel,s,w,h){const img=PNG.decode(await C.renderSVG(s,w,h));if(img.w!==w||img.h!==h)throw new Error('size '+rel);const p=path.join(OUTD,rel);fs.writeFileSync(p,PNG.encode(img,{alpha:true}));return p;}
const NAMES={ezchat:{A:'bubble with dots',C:'two overlapping bubbles'},eztech:{A:'gear'}};
(async()=>{if(require.main!==module)return;await C.start();
 try{const mode=process.argv[2]||'sheet';
  if(mode==='one'){const [,,,app,L,st,sz,aid='plain']=process.argv;const p=await render(`${app}-${L}-${st}-${sz}-${aid}.png`,icon(app,L,st,+sz,{aid}),+sz,+sz);console.log(p);return;}
  for(const app of ['ezchat','eztech']){const N=app==='ezchat'?'EzChat':'EzTech';const rows=[];
   for(const L of Object.keys(NAMES[app])){const cols=[];
     for(const st of ['S','M','L']){const r={st,h3:`${L}-${st} &nbsp;<span style="font-weight:400">glyph ${({S:'36%',M:'41%',L:'46%'})[st]} of width</span>`};for(const s of [1024,180,120,60])r['f'+s]=await render(`${app}-${L}-${st}-${s}-keyline.png`,icon(app,L,st,s,{aid:'keyline'}),s,s);cols.push(r);}
     rows.push({L,title:NAMES[app][L],cols});}
   {const cols=[];for(const [aid,lab] of [['plain','P - plain, no aid'],['shadow','S - soft dark shadow'],['keyline','K - thin dark keyline (recommended)']]){const r={h3:lab};for(const s of [1024,180,120,60])r['f'+s]=await render(`${app}-A-M-${s}-${aid}.png`,icon(app,'A','M',s,{aid}),s,s);cols.push(r);}rows.push({L:'By',title:'"By EzBizi" on the colour with no background: plain vs legibility aid (glyph A, size M)',cols});}
   const u=p=>url.pathToFileURL(p).href;const pct={S:'36%',M:'41%',L:'46%'};
   const html=`<!doctype html><html><head><style>body{margin:0;width:2040px;background:#eceef1;font:600 24px Segoe UI,Arial,sans-serif;color:#111}h1{margin:0;padding:26px 32px 4px;font-size:32px}p.n{margin:0 32px 10px;font:400 19px Segoe UI}
   .row{padding:14px 32px 26px;border-top:2px solid #d3d6da}.lab{font-size:26px;margin:6px 0 14px}.lab b{display:inline-block;background:#111;color:#fff;border-radius:8px;padding:2px 12px;margin-right:10px}
   .cols{display:grid;grid-template-columns:repeat(3,1fr);gap:28px}.col{background:#fff;border-radius:18px;padding:18px;box-shadow:0 1px 3px rgba(0,0,0,.08)}.col h3{margin:0 0 12px;font-size:22px}
   .big{width:100%;aspect-ratio:1;border-radius:22.37%;display:block}.home{margin-top:16px;background:linear-gradient(160deg,#2b3a55,#6d5a7a 60%,#c98f6b);border-radius:18px;padding:18px;display:flex;gap:22px;align-items:flex-end}
   .home figure{margin:0;text-align:center;color:#fff;font:500 14px Segoe UI}.home img{display:block;border-radius:22.37%;margin:0 auto 6px}</style></head><body>
   <h1>${N} - round 4: glyph in the middle, sized on the Apple icon grid</h1><p class="n">Three sizes per glyph: S (glyph 36% of the icon width), M (41%), L (46%). Glyph, name and "By EzBizi" are one centred group; "By EzBizi" sits on the colour with no background, with a thin dark keyline (compare P/S/K in the last row). Home screen at real pixel size: 180 px (iPhone 60pt@3x) keeps everything, 120 px drops "By EzBizi", 60 px shows the glyph only. Reply e.g. "${N} A-M, K".</p>
   ${rows.map(r=>`<div class="row"><div class="lab"><b>${r.L}</b>${r.title}</div><div class="cols">${r.cols.map(c=>`<div class="col"><h3>${c.h3}</h3><img class="big" src="${u(c.f1024)}"><div class="home"><figure><img src="${u(c.f180)}" width="180" height="180">180 px</figure><figure><img src="${u(c.f120)}" width="120" height="120">120 px</figure><figure><img src="${u(c.f60)}" width="60" height="60">60 px</figure></div></div>`).join('')}</div></div>`).join('')}</body></html>`;
   const hp=path.join(OUTD,`${app}-round4.html`);fs.writeFileSync(hp,html);
   await C.send('Emulation.setDeviceMetricsOverride',{width:2040,height:800,deviceScaleFactor:1,mobile:false});
   await C.send('Page.navigate',{url:u(hp)});await new Promise(r=>setTimeout(r,1800));
   const h=await C.evalJS('document.body.scrollHeight');await C.send('Emulation.setDeviceMetricsOverride',{width:2040,height:h,deviceScaleFactor:1,mobile:false});await new Promise(r=>setTimeout(r,500));
   const shot=await C.send('Page.captureScreenshot',{format:'png',clip:{x:0,y:0,width:2040,height:h,scale:1}});
   fs.writeFileSync(path.join(OUTD,`${app}-round4-sheet.png`),Buffer.from(shot.data,'base64'));console.log('sheet',app,h);}
 }finally{C.stop();}})().catch(e=>{console.error(e);process.exit(1);});
