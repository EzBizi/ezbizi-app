// Web/PWA icons + email header for an app on the U1 system.  Usage: node webset.js ezclient:A
const fs=require('fs'),path=require('path');
const A=require('./apps.js'),C=require('./cdp.js'),PNG=require('./png.js');
const OUT=path.join(__dirname,'..');const MAN=path.join(__dirname,'manifest.json');const manifest=JSON.parse(fs.readFileSync(MAN,'utf8'));
function write(rel,buf,use,w=0,h=0){const p=path.join(OUT,rel);fs.mkdirSync(path.dirname(p),{recursive:true});fs.writeFileSync(p,buf);manifest[rel]={w,h,use,group:'u1-web',bytes:buf.length};return p;}
async function raster(svg,w,h){const img=PNG.decode(await C.renderSVG(svg,w,h));if(img.w!==w||img.h!==h)throw new Error('size');return img;}
async function png(rel,svg,w,h,use,{opaque=false}={}){return write(rel,PNG.encode(await raster(svg,w,h),{alpha:!opaque}),use,w,h);}
function ico(entries){const parts=entries.map(e=>{const img=e.img,S=e.size;const hdr=Buffer.alloc(40);hdr.writeUInt32LE(40,0);hdr.writeInt32LE(S,4);hdr.writeInt32LE(S*2,8);hdr.writeUInt16LE(1,12);hdr.writeUInt16LE(32,14);
  const maskRow=Math.ceil(S/32)*4;const px=Buffer.alloc(S*S*4),mask=Buffer.alloc(maskRow*S);hdr.writeUInt32LE(px.length+mask.length,20);
  for(let y=0;y<S;y++)for(let x=0;x<S;x++){const o=(y*S+x)*4,d=((S-1-y)*S+x)*4;px[d]=img.data[o+2];px[d+1]=img.data[o+1];px[d+2]=img.data[o];px[d+3]=img.data[o+3];if(img.data[o+3]===0)mask[(S-1-y)*maskRow+(x>>3)]|=0x80>>(x&7);}
  return Buffer.concat([hdr,px,mask]);});
  const head=Buffer.alloc(6);head.writeUInt16LE(1,2);head.writeUInt16LE(entries.length,4);const dir=Buffer.alloc(16*entries.length);let off=6+16*entries.length;
  entries.forEach((e,i)=>{const b=i*16;dir[b]=e.size;dir[b+1]=e.size;dir.writeUInt16LE(1,b+4);dir.writeUInt16LE(32,b+6);dir.writeUInt32LE(parts[i].length,b+8);dir.writeUInt32LE(off,b+12);off+=parts[i].length;});
  return Buffer.concat([head,dir,...parts]);}
const svg=A.svg;
// rounded tile with content (glyph only <=64, glyph + name <180, full U1 >=180)
function tile(app,key,S,rf=0.2){const body=S>=180?A.u1Body(app,key,S,S,'glass',S<=200):A.smallBody(app,key,S,{name:S>64});
  return svg(S,S,A.bgDefs(app,S,S),`<rect width="${S}" height="${S}" rx="${S*rf}" fill="url(#bg)"/>${body}`);}
// maskable: full bleed, content inside the 80% safe circle
function maskable(app,key,S){const F=S*0.80,o=(S-F)/2;const body=S>=180?A.u1Body(app,key,F,F,'glass',S<=200):A.smallBody(app,key,F,{name:true});
  return svg(S,S,A.bgDefs(app,S,S),`<rect width="${S}" height="${S}" fill="url(#bg)"/><g transform="translate(${o} ${o})">${body}</g>`);}
(async()=>{await C.start();try{for(const a of process.argv.slice(2)){const [app,key='A']=a.split(':');const N=A.PAL[app].NAME;const W=`apps/${app}/web`;
  const ents=[];for(const S of [16,32,48]){const img=await raster(tile(app,key,S),S,S);ents.push({size:S,img});}
  write(`${W}/favicon.ico`,ico(ents),`${N} browser favicon (16/32/48, glyph only)`,48,48);
  await png(`${W}/favicon.png`,tile(app,key,64),64,64,`${N} PNG favicon 64`);
  await png(`${W}/favicon-32.png`,tile(app,key,32),32,32,`${N} PNG favicon 32`);
  write(`${W}/favicon.svg`,Buffer.from('<?xml version="1.0" encoding="UTF-8"?>\n'+tile(app,key,64)+'\n'),`${N} scalable SVG favicon (glyph only)`,64,64);
  await png(`${W}/apple-touch-icon.png`,A.icon(app,key,180),180,180,`${N} iOS home-screen bookmark icon (180, opaque)`,{opaque:true});
  for(const S of [192,512])await png(`${W}/icons/Icon-${S}.png`,tile(app,key,S),S,S,`${N} PWA icon "any" ${S}`);
  for(const S of [192,512])await png(`${W}/icons/Icon-maskable-${S}.png`,maskable(app,key,S),S,S,`${N} PWA maskable ${S} (full bleed, content inside the 80% safe circle)`,{opaque:true});
  // email header: lockup centred in a 600 x 140 band (and 1200 x 280 @2x)
  for(const [sc,bg] of [['light','#FFFFFF'],['dark','#0D151D']])for(const [Wd,sfx] of [[600,''],[1200,'@2x']]){const H=Wd/600*140;
    await png(`integrations/email/${app}-email-header-600-${sc}${sfx}.png`,svg(Wd,H,'',`<rect width="${Wd}" height="${H}" fill="${bg}"/>`+A.u1Body(app,key,Wd,H,sc==='light'?'paper':'glassdark',false)),Wd,H,`${N} email header logo, ${sc} (${Wd}x${H}${sfx?', retina':''})`,{opaque:true});}
  console.log('web built',app);}
  fs.writeFileSync(MAN,JSON.stringify(manifest,null,1));}finally{C.stop();}})().catch(e=>{console.error(e);process.exit(1);});
