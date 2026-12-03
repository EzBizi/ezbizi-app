// Install the approved round-12 icons (Jose 12-03): D3 for app icons, B2 for web, the B2 white-mark monogram at <= 64 px.
// Writes the client launchers, assets/logo/<app> (companion builds) and the brand kit sets (assets/brand/apps/<app>, web, client-dropin).
const fs=require('fs'),path=require('path');
const L=require('./r12lib.js'),A=require('./apps.js'),C=require('./cdp.js'),PNG=require('./png.js');
const REPO=path.join(__dirname,'..','..','..')+'/';const KIT=REPO+'assets/brand/';
const written=[];const MAN=path.join(__dirname,'manifest.json');const manifest=JSON.parse(fs.readFileSync(MAN,'utf8'));
const NAME={ezbizi:'EzBizi',ezchat:'EzChat',eztech:'EzTech',ezcall:'EzCall',ezclient:'EzClient'};
function out(rel,buf,use,w=0,h=0){const p=REPO+rel;fs.mkdirSync(path.dirname(p),{recursive:true});fs.writeFileSync(p,buf);written.push(rel);
  if(rel.startsWith('assets/brand/'))manifest[rel.slice(13)]={w,h,use,group:'r12',bytes:buf.length};return p;}
async function raster(svg,S){const img=PNG.decode(await C.renderSVG(svg,S,S));if(img.w!==S||img.h!==S)throw new Error('size');return img;}
// shapes built from the square icon: full square, rounded tile, Apple macOS template
const b64=img=>'data:image/png;base64,'+PNG.encode(img,{alpha:true}).toString('base64');
async function square(app,use,S,o){return raster(L.r12(app,use,S,o).svg,S);}
async function tile(app,use,S,{rf=0.2235,inset=0,shadow=false}={}){const w=Math.round(S-2*inset);const sq=await square(app,use,w);
  const sh=shadow?`<filter id="sh" x="-20%" y="-20%" width="140%" height="140%"><feDropShadow dx="0" dy="${w*0.012}" stdDeviation="${w*0.015}" flood-color="#000" flood-opacity="0.3"/></filter>`:'';
  const svg=`<svg xmlns="http://www.w3.org/2000/svg" width="${S}" height="${S}"><defs><clipPath id="c"><rect x="${inset}" y="${inset}" width="${w}" height="${w}" rx="${w*rf}"/></clipPath>${sh}</defs>${shadow?`<rect x="${inset}" y="${inset}" width="${w}" height="${w}" rx="${w*rf}" fill="#000" filter="url(#sh)"/>`:''}<image href="${b64(sq)}" x="${inset}" y="${inset}" width="${w}" height="${w}" clip-path="url(#c)"/></svg>`;
  return raster(svg,S);}
const png=(img,alpha)=>PNG.encode(img,{alpha});
function gray(img){const d=Buffer.from(img.data);for(let k=0;k<d.length;k+=4){const y=Math.round(0.2126*d[k]+0.7152*d[k+1]+0.0722*d[k+2]);d[k]=d[k+1]=d[k+2]=y;}return {...img,data:d};}
function ico(entries){const parts=entries.map(e=>{if(e.size>=256)return png(e.img,true);const img=e.img,S=e.size;const hdr=Buffer.alloc(40);hdr.writeUInt32LE(40,0);hdr.writeInt32LE(S,4);hdr.writeInt32LE(S*2,8);hdr.writeUInt16LE(1,12);hdr.writeUInt16LE(32,14);
  const mr=Math.ceil(S/32)*4;const px=Buffer.alloc(S*S*4),mask=Buffer.alloc(mr*S);hdr.writeUInt32LE(px.length+mask.length,20);
  for(let y=0;y<S;y++)for(let x=0;x<S;x++){const o=(y*S+x)*4,d=((S-1-y)*S+x)*4;px[d]=img.data[o+2];px[d+1]=img.data[o+1];px[d+2]=img.data[o];px[d+3]=img.data[o+3];if(img.data[o+3]===0)mask[(S-1-y)*mr+(x>>3)]|=0x80>>(x&7);}
  return Buffer.concat([hdr,px,mask]);});
  const head=Buffer.alloc(6);head.writeUInt16LE(1,2);head.writeUInt16LE(entries.length,4);const dir=Buffer.alloc(16*entries.length);let off=6+16*entries.length;
  entries.forEach((e,i)=>{const b=i*16;dir[b]=e.size>=256?0:e.size;dir[b+1]=e.size>=256?0:e.size;dir.writeUInt16LE(1,b+4);dir.writeUInt16LE(32,b+6);dir.writeUInt32LE(parts[i].length,b+8);dir.writeUInt32LE(off,b+12);off+=parts[i].length;});
  return Buffer.concat([head,dir,...parts]);}
function icns(map){const ch=Object.entries(map).map(([t,b])=>{const h=Buffer.alloc(8);h.write(t,0,'ascii');h.writeUInt32BE(b.length+8,4);return Buffer.concat([h,b]);});const body=Buffer.concat(ch);const h=Buffer.alloc(8);h.write('icns',0,'ascii');h.writeUInt32BE(body.length+8,4);return Buffer.concat([h,body]);}
const IOS=[['20x20@1x',20],['20x20@2x',40],['20x20@3x',60],['29x29@1x',29],['29x29@2x',58],['29x29@3x',87],['40x40@1x',40],['40x40@2x',80],['40x40@3x',120],['60x60@2x',120],['60x60@3x',180],['76x76@1x',76],['76x76@2x',152],['83.5x83.5@2x',167],['1024x1024@1x',1024]];
const DPI=[['mdpi',48,108],['hdpi',72,162],['xhdpi',96,216],['xxhdpi',144,324],['xxxhdpi',192,432]];
const MAC=[16,32,64,128,256,512,1024];
const cache={};async function sq(app,use,S){const k=app+use+S;if(!cache[k])cache[k]=await square(app,use,S);return cache[k];}
// ---- writers per target ----
async function iosSet(app,dir){for(const [n,S] of IOS)out(`${dir}/Icon-App-${n}.png`,png(await sq(app,'app',S),false),`${NAME[app]} iOS app icon (round 12 D3${S<=64?', monogram':''})`,S,S);}
async function launch(app,dir){for(const [n,S] of [['LaunchImage',120],['LaunchImage@2x',240],['LaunchImage@3x',360]])out(`${dir}/${n}.png`,png(await tile(app,'app',S),true),`${NAME[app]} iOS launch image (round 12 D3)`,S,S);}
async function macSet(app,dir){const map={};for(const S of MAC){const s=S/1024;const img=await tile(app,'app',S,{rf:185.4/824,inset:100*s,shadow:S>=64});const b=png(img,true);map[S]=b;out(`${dir}/app_icon_${S}.png`,b,`${NAME[app]} macOS app icon (round 12 D3, Apple template)`,S,S);}return map;}
async function winIco(app,rel){const ents=[];for(const S of [16,24,32,48,64,128,256])ents.push({size:S,img:await tile(app,'app',S,{rf:0.18})});out(rel,ico(ents),`${NAME[app]} Windows app icon (round 12 D3; B2 monogram to 64)`,256,256);}
async function androidLegacy(app,dir,name){for(const [d,S] of DPI)out(`${dir}/mipmap-${d}/${name}.png`,png(await sq(app,'app',S),false),`${NAME[app]} Android launcher (round 12 D3${S<=64?', monogram':''})`,S,S);}
async function androidAdaptive(app,dir){const isBiz=app==='ezbizi';
  for(const [d,,fg] of DPI){
    out(`${dir}/mipmap-${d}/ic_launcher_foreground.png`,png(await raster(L.r12(app,'app',fg,{k:0.66,noBg:true}).svg,fg),true),`${NAME[app]} adaptive foreground (round 12 D3, safe zone)`,fg,fg);
    const bgc=isBiz?L.EZBIZI_BG:L.APPS[app].bg;out(`${dir}/mipmap-${d}/ic_launcher_background.png`,png(await raster(`<svg xmlns="http://www.w3.org/2000/svg" width="${fg}" height="${fg}"><defs>${L.bgDefs(bgc,fg)}</defs><rect width="${fg}" height="${fg}" fill="url(#bg)"/></svg>`,fg),false),`${NAME[app]} adaptive background`,fg,fg);
    const t=L.r12(app,'app',fg,{k:0.66,noBg:true}).textOnly.replace(/fill="#[0-9A-Fa-f]{6}"/g,'fill="#FFFFFF"');out(`${dir}/mipmap-${d}/ic_launcher_monochrome.png`,png(await raster(t,fg),true),`${NAME[app]} themed-icon monochrome (letters)`,fg,fg);}}
async function web(app,dir,{publicIco}={}){
  const ents=[];for(const S of [16,32,48])ents.push({size:S,img:await tile(app,'web',S,{rf:0.2})});const icoB=ico(ents);
  out(`${dir}/favicon.ico`,icoB,`${NAME[app]} favicon (B2 monogram)`,48,48);if(publicIco)out(publicIco,icoB,'favicon.ico (B2 monogram)',48,48);
  out(`${dir}/favicon.png`,png(await tile(app,'web',64,{rf:0.2}),true),`${NAME[app]} favicon 64 (B2 monogram)`,64,64);
  for(const S of [192,512])out(`${dir}/icons/Icon-${S}.png`,png(await tile(app,'web',S,{rf:0.2}),true),`${NAME[app]} PWA icon ${S} (round 12 B2)`,S,S);
  for(const S of [192,512])out(`${dir}/icons/Icon-maskable-${S}.png`,png(await raster(L.r12(app,'web',S,{k:0.80}).svg,S),false),`${NAME[app]} PWA maskable ${S} (B2, inside the safe circle)`,S,S);
  return {apple:png(await sq(app,'web',180),false)};}
(async()=>{await C.start();try{
  const apps=['ezbizi','ezchat','eztech','ezcall','ezclient'];
  // 1. client (EzBizi app + flavoured Android launchers)
  for(const app of ['ezbizi','ezchat','eztech','ezcall'])await androidLegacy(app,'client/android/app/src/main/res',app==='ezbizi'?'ic_launcher':`ic_launcher_${app}`);
  await iosSet('ezbizi','client/ios/Runner/Assets.xcassets/AppIcon.appiconset');
  await macSet('ezbizi','client/macos/Runner/Assets.xcassets/AppIcon.appiconset');
  await winIco('ezbizi','client/windows/runner/resources/app_icon.ico');
  out('client/assets/logo/app-icon-120.png',png(await sq('ezbizi','app',120),false),'Windows toast icon (round 12 D3)',120,120);
  {await web('ezbizi','client/web',{publicIco:'public/favicon.ico'});fs.rmSync(REPO+'client/web/favicon.ico');written.splice(written.indexOf('client/web/favicon.ico'),1);}
  // 2. assets/logo/<app> (companion builds copy these)
  for(const app of ['ezchat','eztech','ezcall']){const D=`assets/logo/${app}`;await iosSet(app,`${D}/ios/AppIcon.appiconset`);await launch(app,`${D}/ios/LaunchImage.imageset`);await macSet(app,`${D}/macos/AppIcon.appiconset`);
    await androidLegacy(app,`${D}/android/res`,'ic_launcher');await androidAdaptive(app,`${D}/android/res`);
    out(`${D}/${app}-1024.png`,png(await sq(app,'app',1024),false),'',1024,1024);out(`${D}/${app}-512.png`,png(await sq(app,'app',512),false),'',512,512);}
  // 3. brand kit
  for(const app of apps){const D=`assets/brand/apps/${app}`;await iosSet(app,`${D}/ios/AppIcon.appiconset`);
    out(`${D}/ios/AppIcon-ios18.appiconset/AppIcon-1024.png`,png(await sq(app,'app',1024),false),`${NAME[app]} iOS 18 default (round 12 D3)`,1024,1024);
    const dk=await raster(L.r12(app,'app',1024,{noBg:true}).svg,1024);out(`${D}/ios/AppIcon-ios18.appiconset/AppIcon-dark-1024.png`,png(dk,true),`${NAME[app]} iOS 18 dark (transparent)`,1024,1024);out(`${D}/ios/AppIcon-ios18.appiconset/AppIcon-tinted-1024.png`,png(gray(dk),true),`${NAME[app]} iOS 18 tinted (grayscale)`,1024,1024);
    await launch(app,`${D}/ios/LaunchImage.imageset`);const map=await macSet(app,`${D}/macos/AppIcon.appiconset`);
    out(`${D}/macos/AppIcon.icns`,icns({icp4:map[16],icp5:map[32],icp6:map[64],ic07:map[128],ic08:map[256],ic09:map[512],ic10:map[1024],ic11:map[32],ic12:map[64],ic13:map[256],ic14:map[512]}),`${NAME[app]} macOS .icns (round 12)`,1024,1024);
    await winIco(app,`${D}/windows/app_icon.ico`);await androidLegacy(app,`${D}/android/res`,'ic_launcher');await androidAdaptive(app,`${D}/android/res`);
    out(`${D}/android/play-icon-512.png`,png(await sq(app,'app',512),false),`${NAME[app]} Google Play icon (round 12 D3)`,512,512);
    if(app!=='ezbizi'&&app!=='ezclient')for(const [d,S] of DPI)out(`assets/brand/client-dropin/android/mipmap-${d}/ic_launcher_${app}.png`,png(await sq(app,'app',S),false),`${NAME[app]} client drop-in (round 12 D3)`,S,S);}
  for(const [d,S] of DPI)out(`assets/brand/client-dropin/android/mipmap-${d}/ic_launcher.png`,png(await sq('ezbizi','app',S),false),'EzBizi client drop-in (round 12 D3)',S,S);
  {const w=await web('ezbizi','assets/brand/web',{publicIco:'assets/brand/web/public/favicon.ico'});out('assets/brand/web/apple-touch-icon.png',w.apple,'apple-touch-icon 180 (B2)',180,180);}
  {const w=await web('ezclient','assets/brand/apps/ezclient/web');out('assets/brand/apps/ezclient/web/apple-touch-icon.png',w.apple,'EzClient apple-touch-icon 180 (B2)',180,180);}
  fs.writeFileSync(MAN,JSON.stringify(manifest,null,1));fs.writeFileSync(path.join(__dirname,'install12-written.txt'),written.join('\n'));console.log('written',written.length);
}finally{C.stop();}})().catch(e=>{console.error(e);process.exit(1);});
