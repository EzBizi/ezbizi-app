// Full native/brand set for an app on the approved U1 system.  Usage: node fullset.js <app>[:<glyph>] ...   e.g. ezchat:A eztech:A
const fs=require('fs'),path=require('path');
const A=require('./apps.js'),C=require('./cdp.js'),PNG=require('./png.js');
const OUT=path.join(__dirname,'..');const REPO=path.join(__dirname,'..','..','..')+'/';
const MAN=path.join(__dirname,'manifest.json');const manifest=JSON.parse(fs.readFileSync(MAN,'utf8'));
function rec(rel,w,h,use){manifest[rel]={w,h,use,group:'u1',bytes:fs.statSync(path.join(OUT,rel)).size};}
function write(rel,buf,use,w=0,h=0){const p=path.join(OUT,rel);fs.mkdirSync(path.dirname(p),{recursive:true});fs.writeFileSync(p,buf);rec(rel,w,h,use);return p;}
async function raster(svg,w,h){const img=PNG.decode(await C.renderSVG(svg,w,h));if(img.w!==w||img.h!==h)throw new Error(`size ${img.w}x${img.h}`);return img;}
async function png(rel,svg,w,h,use,{opaque=false}={}){return write(rel,PNG.encode(await raster(svg,w,h),{alpha:!opaque}),use,w,h);}
const svgFile=(rel,svg,use,w,h)=>write(rel,Buffer.from('<?xml version="1.0" encoding="UTF-8"?>\n'+svg+'\n'),use,w,h);
// ---- containers (same as _build/build.js) ----
function ico(entries){const parts=entries.map(e=>{if(e.size>=256)return e.png;const img=e.img,S=e.size;const hdr=Buffer.alloc(40);hdr.writeUInt32LE(40,0);hdr.writeInt32LE(S,4);hdr.writeInt32LE(S*2,8);hdr.writeUInt16LE(1,12);hdr.writeUInt16LE(32,14);
  const maskRow=Math.ceil(S/32)*4;const px=Buffer.alloc(S*S*4),mask=Buffer.alloc(maskRow*S);hdr.writeUInt32LE(px.length+mask.length,20);
  for(let y=0;y<S;y++)for(let x=0;x<S;x++){const o=(y*S+x)*4,d=((S-1-y)*S+x)*4;px[d]=img.data[o+2];px[d+1]=img.data[o+1];px[d+2]=img.data[o];px[d+3]=img.data[o+3];if(img.data[o+3]===0)mask[(S-1-y)*maskRow+(x>>3)]|=0x80>>(x&7);}
  return Buffer.concat([hdr,px,mask]);});
  const head=Buffer.alloc(6);head.writeUInt16LE(1,2);head.writeUInt16LE(entries.length,4);const dir=Buffer.alloc(16*entries.length);let off=6+16*entries.length;
  entries.forEach((e,i)=>{const b=i*16;dir[b]=e.size>=256?0:e.size;dir[b+1]=e.size>=256?0:e.size;dir.writeUInt16LE(1,b+4);dir.writeUInt16LE(32,b+6);dir.writeUInt32LE(parts[i].length,b+8);dir.writeUInt32LE(off,b+12);off+=parts[i].length;});
  return Buffer.concat([head,dir,...parts]);}
function icns(map){const ch=Object.entries(map).map(([t,b])=>{const h=Buffer.alloc(8);h.write(t,0,'ascii');h.writeUInt32BE(b.length+8,4);return Buffer.concat([h,b]);});const body=Buffer.concat(ch);const h=Buffer.alloc(8);h.write('icns',0,'ascii');h.writeUInt32BE(body.length+8,4);return Buffer.concat([h,body]);}
const IOS_CONTENTS=fs.readFileSync(REPO+'client/ios/Runner/Assets.xcassets/AppIcon.appiconset/Contents.json');
const MAC_CONTENTS=fs.readFileSync(REPO+'client/macos/Runner/Assets.xcassets/AppIcon.appiconset/Contents.json');
const LAUNCH_CONTENTS=fs.readFileSync(REPO+'assets/logo/ezchat/ios/LaunchImage.imageset/Contents.json');
const IOS_SIZES=[['20x20@1x',20],['20x20@2x',40],['20x20@3x',60],['29x29@1x',29],['29x29@2x',58],['29x29@3x',87],['40x40@1x',40],['40x40@2x',80],['40x40@3x',120],['60x60@2x',120],['60x60@3x',180],['76x76@1x',76],['76x76@2x',152],['83.5x83.5@2x',167],['1024x1024@1x',1024]];
const DPI=[['mdpi',48,108],['hdpi',72,162],['xhdpi',96,216],['xxhdpi',144,324],['xxxhdpi',192,432]];
// ---- compositions ----
const svg=A.svg;
function content(app,key,S,paper){ // S x S content area, transparent: U1 at >=180, glyph+name below, glyph only <=64
  if(S>=180)return A.u1Body(app,key,S,S,paper?'paper':'glass',S<=200);return A.smallBody(app,key,S,{paper,name:S>64});}
function tile(app,key,S,paper,{rf=0.2235,inset=0,shadow=false}={}){const w=S-2*inset;const fill=paper?'#FFFFFF':'url(#bg)';
  const sh=shadow?`<filter id="sh" x="-20%" y="-20%" width="140%" height="140%"><feDropShadow dx="0" dy="${w*0.012}" stdDeviation="${w*0.015}" flood-color="#000" flood-opacity="0.3"/></filter>`:'';
  const stroke=paper?`<rect x=".5" y=".5" width="${w-1}" height="${w-1}" rx="${w*rf}" fill="none" stroke="#000" stroke-opacity="0.12"/>`:'';
  return svg(S,S,(paper?'':A.bgDefs(app,w,w))+sh,`<g transform="translate(${inset} ${inset})"><rect width="${w}" height="${w}" rx="${w*rf}" fill="${fill}"${shadow?' filter="url(#sh)"':''}/>${stroke}${content(app,key,w,paper)}</g>`);}
function grayscale(img){const d=Buffer.from(img.data);for(let k=0;k<d.length;k+=4){const y=Math.round(0.2126*d[k]+0.7152*d[k+1]+0.0722*d[k+2]);d[k]=d[k+1]=d[k+2]=y;}return {...img,data:d};}
function alphaBox(img){let x0=1e9,y0=1e9,x1=-1,y1=-1;for(let y=0;y<img.h;y++)for(let x=0;x<img.w;x++)if(img.data[(y*img.w+x)*4+3]>6){if(x<x0)x0=x;if(x>x1)x1=x;if(y<y0)y0=y;if(y>y1)y1=y;}return [x0,y0,x1+1,y1+1];}
async function build(app,key){const N=A.PAL[app].NAME;const D=`apps/${app}`;
  // remove the drafts this replaces
  const kill=[path.join(OUT,D)];for(const dir of ['wordmark','monogram','integrations/play-feature-graphic','integrations/social'])for(const f of fs.readdirSync(path.join(OUT,dir)))if(f.startsWith(app+'-'))kill.push(path.join(OUT,dir,f));
  for(const [dpi] of DPI){const f=path.join(OUT,`client-dropin/android/mipmap-${dpi}/ic_launcher_${app}.png`);if(fs.existsSync(f))kill.push(f);}
  for(const k of kill)fs.rmSync(k,{recursive:true,force:true});for(const k of Object.keys(manifest))if(k.startsWith(D+'/')||/^(wordmark|monogram|integrations\/play-feature-graphic|integrations\/social)\//.test(k)&&k.split('/').pop().startsWith(app+'-')||k.endsWith(`ic_launcher_${app}.png`))delete manifest[k];
  for(const paper of [false,true]){const B=paper?`${D}/light`:D;const L=paper?' (light mode, white background)':'';
    for(const [n,S] of IOS_SIZES)await png(`${B}/ios/AppIcon.appiconset/Icon-App-${n}.png`,A.icon(app,key,S,{paper}),S,S,`${N} iOS app icon${L}${S===1024?', App Store marketing, no alpha':''}${S<180?(S<=64?' (glyph only)':' (glyph + name)'):''}`,{opaque:true});
    write(`${B}/ios/AppIcon.appiconset/Contents.json`,IOS_CONTENTS,'Xcode icon set manifest (same names as client/ios/Runner)');
    const macMap={};for(const S of [16,32,64,128,256,512,1024]){const s=S/1024;const p=await png(`${B}/macos/AppIcon.appiconset/app_icon_${S}.png`,tile(app,key,S,paper,{rf:185.4/824,inset:100*s,shadow:S>=64}),S,S,`${N} macOS app icon${L} (Apple template: 824 body, margin, shadow)`);macMap[S]=fs.readFileSync(p);}
    write(`${B}/macos/AppIcon.appiconset/Contents.json`,MAC_CONTENTS,'Xcode icon set manifest (same names as client/macos/Runner)');
    write(`${B}/macos/AppIcon.icns`,icns({icp4:macMap[16],icp5:macMap[32],icp6:macMap[64],ic07:macMap[128],ic08:macMap[256],ic09:macMap[512],ic10:macMap[1024],ic11:macMap[32],ic12:macMap[64],ic13:macMap[256],ic14:macMap[512]}),`${N} macOS .icns${L} (16-1024)`,1024,1024);
    const ents=[];for(const S of [16,24,32,48,64,128,256]){const img=await raster(tile(app,key,S,paper,{rf:0.18}),S,S);ents.push({size:S,img,png:PNG.encode(img,{alpha:true})});}
    write(`${B}/windows/app_icon.ico`,ico(ents),`${N} Windows app icon${L} (16-256; glyph only to 64, glyph + name at 128, full at 256)`,256,256);
    const R=`${B}/android/res`;
    for(const [dpi,leg,fg] of DPI){
      await png(`${R}/mipmap-${dpi}/ic_launcher.png`,A.icon(app,key,leg,{paper}),leg,leg,`${N} Android legacy launcher icon${L}`,{opaque:true});
      const F=fg*0.66,o=(fg-F)/2;
      await png(`${R}/mipmap-${dpi}/ic_launcher_foreground.png`,svg(fg,fg,'',`<g transform="translate(${o} ${o})">${A.u1Body(app,key,F,F,paper?'paper':'glass',true)}</g>`),fg,fg,`${N} Android adaptive foreground${L} (108dp, inside the 66% safe zone)`);
      await png(`${R}/mipmap-${dpi}/ic_launcher_background.png`,svg(fg,fg,paper?'':A.bgDefs(app,fg,fg),`<rect width="${fg}" height="${fg}" fill="${paper?'#FFFFFF':'url(#bg)'}"/>`),fg,fg,`${N} Android adaptive background${L}`,{opaque:true});
      if(!paper){const gl=require('./ideas2.js').glyphInner(A.GLYPHS[`${app}:${key}`].white(),{top:'#FFFFFF',bot:'#FFFFFF'});await png(`${R}/mipmap-${dpi}/ic_launcher_monochrome.png`,svg(fg,fg,'',A.fitW(gl,0,0,fg*0.42,fg*0.42).at(fg/2,fg/2-A.fitW(gl,0,0,fg*0.42,fg*0.42).h/2)),fg,fg,`${N} Android 13+ themed-icon monochrome layer (glyph)`);}
    }
    write(`${R}/mipmap-anydpi-v26/ic_launcher.xml`,Buffer.from(`<?xml version="1.0" encoding="utf-8"?>\n<adaptive-icon xmlns:android="http://schemas.android.com/apk/res/android">\n    <background android:drawable="@mipmap/ic_launcher_background"/>\n    <foreground android:drawable="@mipmap/ic_launcher_foreground"/>\n${paper?'':'    <monochrome android:drawable="@mipmap/ic_launcher_monochrome"/>\n'}</adaptive-icon>\n`),'Adaptive icon definition');
    write(`${R}/values/ic_launcher_background.xml`,Buffer.from(`<?xml version="1.0" encoding="utf-8"?>\n<resources>\n    <color name="ic_launcher_background">${paper?'#FFFFFF':A.PAL[app].BG[1]}</color>\n</resources>\n`),'Fallback flat background colour');
    await png(`${B}/android/play-icon-512.png`,A.icon(app,key,512,{paper}),512,512,`${N} Google Play store icon${L}`,{opaque:true});
  }
  // iOS 18 appearances
  const I18=`${D}/ios/AppIcon-ios18.appiconset`;
  await png(`${I18}/AppIcon-1024.png`,A.icon(app,key,1024),1024,1024,`${N} iOS 18 default appearance (no alpha)`,{opaque:true});
  const dark=await raster(svg(1024,1024,'',A.u1Body(app,key,1024,1024,'glassdark',false)),1024,1024);
  write(`${I18}/AppIcon-dark-1024.png`,PNG.encode(dark,{alpha:true}),`${N} iOS 18 dark appearance (transparent background)`,1024,1024);
  write(`${I18}/AppIcon-tinted-1024.png`,PNG.encode(grayscale(dark),{alpha:true}),`${N} iOS 18 tinted appearance (grayscale of the dark one)`,1024,1024);
  write(`${I18}/Contents.json`,Buffer.from(JSON.stringify({images:[{filename:'AppIcon-1024.png',idiom:'universal',platform:'ios',size:'1024x1024'},{appearances:[{appearance:'luminosity',value:'dark'}],filename:'AppIcon-dark-1024.png',idiom:'universal',platform:'ios',size:'1024x1024'},{appearances:[{appearance:'luminosity',value:'tinted'}],filename:'AppIcon-tinted-1024.png',idiom:'universal',platform:'ios',size:'1024x1024'}],info:{author:'xcode',version:1}},null,2)+'\n'),'Xcode 16+ single-size icon set with dark + tinted');
  // launch images
  for(const [n,S] of [['LaunchImage',120],['LaunchImage@2x',240],['LaunchImage@3x',360]])await png(`${D}/ios/LaunchImage.imageset/${n}.png`,tile(app,key,S,false),S,S,`${N} iOS launch image`);
  write(`${D}/ios/LaunchImage.imageset/Contents.json`,LAUNCH_CONTENTS,'Xcode image set manifest');
  // client drop-ins (flavoured launcher names)
  if(!process.env.NODROPIN)for(const [dpi,leg] of DPI)await png(`client-dropin/android/mipmap-${dpi}/ic_launcher_${app}.png`,A.icon(app,key,leg),leg,leg,`${N} drop-in for client/android/app/src/main/res/mipmap-${dpi}/ic_launcher_${app}.png`,{opaque:true});
  // logo lockups (wordmark/): tight crop measured from a render
  const uses={light:'for light backgrounds',dark:'for dark backgrounds',black:'one colour black',white:'one colour white'};
  for(const [sc,scheme] of [['light','paper'],['dark','glassdark'],['black','black'],['white','white']]){const body=A.u1Body(app,key,1000,1000,scheme,false);
    const box=alphaBox(await raster(svg(1000,1000,'',body),1000,1000));const pad=12;const vb=[box[0]-pad,box[1]-pad,box[2]-box[0]+2*pad,box[3]-box[1]+2*pad];
    const vsvg=`<svg xmlns="http://www.w3.org/2000/svg" viewBox="${vb.join(' ')}" width="${vb[2]}" height="${vb[3]}">${body}</svg>`;
    svgFile(`wordmark/${app}-wordmark-${sc}.svg`,vsvg,`${N} logo (U1 lockup) ${uses[sc]}`,vb[2],vb[3]);
    for(const W of [512,1024,2048]){const H=Math.round(W*vb[3]/vb[2]);await png(`wordmark/${app}-wordmark-${sc}-${W}.png`,vsvg.replace(/width="[^"]+" height="[^"]+">/,`width="${W}" height="${H}">`),W,H,`${N} logo (U1 lockup) ${uses[sc]}, transparent`);}}
  // monograms (the glyph alone)
  const I2=require('./ideas2.js');const p=A.PAL[app];
  for(const [sc,fill] of [['light',{top:p.BG[2],bot:p.BG[0]}],['dark',{top:'#FFFFFF',bot:'#EEF1F4'}],['black',{top:'#000000',bot:'#000000'}],['white',{top:'#FFFFFF',bot:'#FFFFFF'}]]){
    const gl=I2.glyphInner(A.GLYPHS[`${app}:${key}`].white(),fill);const pd=gl.h*0.04;const vb=[gl.bbox[0]-pd,gl.bbox[1]-pd,gl.w+2*pd,gl.h+2*pd].map(v=>+v.toFixed(2));
    svgFile(`monogram/${app}-monogram-${sc}.svg`,`<svg xmlns="http://www.w3.org/2000/svg" viewBox="${vb.join(' ')}" width="${vb[2]}" height="${vb[3]}">${gl.inner}</svg>`,`${N} glyph (monogram), ${sc} scheme`,Math.round(vb[2]),Math.round(vb[3]));
    for(const S of [16,32,48,64,128,256,512]){const f=A.fitW(gl,0,0,S*0.92,S*0.92);await png(`monogram/${app}-monogram-${sc}-${S}.png`,svg(S,S,'',f.at(S/2,(S-f.h)/2)),S,S,`${N} glyph (monogram), ${sc} scheme, square transparent`);}}
  // store / social
  for(const paper of [false,true]){const sc=paper?'light':'dark';
    await png(`integrations/play-feature-graphic/${app}-feature-1024x500-${sc}.png`,svg(1024,500,paper?'':A.bgDefs(app,1024,500),`<rect width="1024" height="500" fill="${paper?'#FFFFFF':'url(#bg)'}"/>`+A.u1Body(app,key,1024,500,paper?'paper':'glass',false)),1024,500,`${N} Google Play feature graphic (${sc})`,{opaque:true});
    await png(`integrations/social/${app}-avatar-400-${sc}.png`,svg(400,400,paper?'':A.bgDefs(app,400,400),`<rect width="400" height="400" fill="${paper?'#FFFFFF':'url(#bg)'}"/><g transform="translate(24 24)">${A.u1Body(app,key,352,352,paper?'paper':'glass',false)}</g>`),400,400,`${N} social profile avatar 400 (${sc}; inside the circle crop)`,{opaque:true});}
  console.log('built',app,key);
}
(async()=>{await C.start();try{for(const a of process.argv.slice(2)){const [app,key='A']=a.split(':');await build(app,key);}fs.writeFileSync(MAN,JSON.stringify(manifest,null,1));}finally{C.stop();}})().catch(e=>{console.error(e);process.exit(1);});
