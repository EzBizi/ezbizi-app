// EzBizi brand kit builder. Usage: node build.js <group...>   (g1 g2 g3 g4 g5 g6 g7 g8 sheet)
const fs=require('fs'),path=require('path'),url=require('url');
const C=require('./cdp.js'),M=require('./mark.js'),PNG=require('./png.js');
const OUT=path.join(__dirname,'..');
const MAN=path.join(__dirname,'manifest.json'); // per-file use notes, feeds README
const manifest=fs.existsSync(MAN)?JSON.parse(fs.readFileSync(MAN,'utf8')):{};
const APPS=['ezbizi','ezchat','eztech'];
const NAME={ezbizi:'EzBizi',ezchat:'EzChat',eztech:'EzTech'};
let GROUP='';
function rec(rel,w,h,use){manifest[rel]={w,h,use,group:GROUP,bytes:fs.statSync(path.join(OUT,rel)).size};}
function write(rel,buf,use,w,h){const p=path.join(OUT,rel);fs.mkdirSync(path.dirname(p),{recursive:true});fs.writeFileSync(p,buf);rec(rel,w,h,use);return p;}
async function png(rel,svg,w,h,use,{opaque=false}={}){
  const raw=await C.renderSVG(svg,w,h);const img=PNG.decode(raw);
  if(img.w!==w||img.h!==h)throw new Error(`size mismatch ${rel}: ${img.w}x${img.h} != ${w}x${h}`);
  return write(rel,PNG.encode(img,{alpha:!opaque}),use,w,h);
}
function svgFile(rel,svg,use,w,h){return write(rel,Buffer.from('<?xml version="1.0" encoding="UTF-8"?>\n'+svg+'\n'),use,w,h);}
const doc=M.svgDoc,grad=M.gradDef;
// ---------- tiles ----------
// kind auto: monogram at <=64 px
function kindFor(size,force){return force||(size<=64?'monogram':'wordmark');}
function markBox(S,kind,inset=0,frac){ // returns box for the mark inside an S x S area offset by inset
  const A=S-2*inset;
  if(kind==='monogram'){const f=frac||0.66;return {x:inset+A*(1-f)/2,y:inset+A*(1-f*0.82)/2,w:A*f,h:A*f*0.82};}
  const f=frac||0.72;return {x:inset+A*(1-f)/2,y:inset+A*0.3,w:A*f,h:A*0.4};
}
function bgRect(S,scheme,id='g',{x=0,y=0,w=S,h=S,rx=0}={}){
  if(scheme==='light')return {defs:'',body:`<rect x="${x}" y="${y}" width="${w}" height="${h}" rx="${rx}" fill="#FFFFFF"/>`};
  return {defs:`<linearGradient id="${id}" x1="${x}" y1="${y+h}" x2="${x+w}" y2="${y}" gradientUnits="userSpaceOnUse"><stop offset="0" stop-color="#0d151d"/><stop offset=".08" stop-color="#0c1721"/><stop offset="1" stop-color="#07344a"/></linearGradient>`,body:`<rect x="${x}" y="${y}" width="${w}" height="${h}" rx="${rx}" fill="url(#${id})"/>`};
}
// full-bleed square (iOS, Android legacy, Play, apple-touch, maskable)
function squareSVG(app,S,scheme,{kind,frac}={}){const k=kindFor(S,kind);const bg=bgRect(S,scheme);
  return doc(S,S,bg.body+M.place(M.mark(app,scheme,k),markBox(S,k,0,frac)),bg.defs);}
// transparent glyph only (iOS 18 dark/tinted, Android fg/mono)
function glyphSVG(app,S,scheme,{kind,frac,box}={}){const k=kindFor(S,kind);return doc(S,S,M.place(M.mark(app,scheme,k),box||markBox(S,k,0,frac)));}
// rounded tile with transparent corners (Windows, PWA any, web, marketplace, oauth)
function tileSVG(app,S,scheme,{kind,rf=0.2,inset=0,frac,border}={}){const k=kindFor(S,kind);const w=S-2*inset;
  const bg=bgRect(S,scheme,'g',{x:inset,y:inset,w,h:w,rx:w*rf});
  const stroke=border?`<rect x="${inset+0.5}" y="${inset+0.5}" width="${w-1}" height="${w-1}" rx="${w*rf}" fill="none" stroke="${border}" stroke-width="1"/>`:'';
  return doc(S,S,bg.body+stroke+M.place(M.mark(app,scheme,k),markBox(w,k,0,frac&&frac)).replace('<g transform="translate(',`<g transform="translate(`)
    .replace(/translate\(([\d.\-]+) ([\d.\-]+)\)/,(m,a,b)=>`translate(${(+a+inset).toFixed(3)} ${(+b+inset).toFixed(3)})`),bg.defs);}
// macOS: Apple template, 1024 canvas -> body 824 at 100, radius 185.4, soft shadow
function macSVG(app,S,scheme){const k=kindFor(S);const s=S/1024,inset=100*s,w=824*s,rx=185.4*s;
  const bg=bgRect(S,scheme,'g',{x:inset,y:inset,w,h:w,rx});
  const sh=S>=64?`<filter id="sh" x="-20%" y="-20%" width="140%" height="140%"><feDropShadow dx="0" dy="${10*s}" stdDeviation="${12*s}" flood-color="#000" flood-opacity="0.3"/></filter>`:'';
  const body=bg.body.replace('<rect ',S>=64?'<rect filter="url(#sh)" ':'<rect ')+(scheme==='light'?`<rect x="${inset+0.5*s}" y="${inset+0.5*s}" width="${w-s}" height="${w-s}" rx="${rx}" fill="none" stroke="#000" stroke-opacity="0.12" stroke-width="${Math.max(1,2*s)}"/>`:'');
  const box=markBox(w,k,0,k==='wordmark'?0.76:0.68);box.x+=inset;box.y+=inset;
  return doc(S,S,body+M.place(M.mark(app,scheme,k),box),bg.defs+sh);}
// ---------- containers ----------
function ico(entries){ // entries: [{size, png(Buffer RGBA png), img}] -> BMP for <256, PNG for 256
  const parts=entries.map(e=>{if(e.size>=256)return e.png;const img=e.img;const S=e.size;
    const hdr=Buffer.alloc(40);hdr.writeUInt32LE(40,0);hdr.writeInt32LE(S,4);hdr.writeInt32LE(S*2,8);hdr.writeUInt16LE(1,12);hdr.writeUInt16LE(32,14);hdr.writeUInt32LE(0,16);
    const maskRow=Math.ceil(S/32)*4;const px=Buffer.alloc(S*S*4),mask=Buffer.alloc(maskRow*S);hdr.writeUInt32LE(px.length+mask.length,20);
    for(let y=0;y<S;y++)for(let x=0;x<S;x++){const o=(y*S+x)*4,d=((S-1-y)*S+x)*4;px[d]=img.data[o+2];px[d+1]=img.data[o+1];px[d+2]=img.data[o];px[d+3]=img.data[o+3];
      if(img.data[o+3]===0)mask[(S-1-y)*maskRow+(x>>3)]|=0x80>>(x&7);}
    return Buffer.concat([hdr,px,mask]);});
  const head=Buffer.alloc(6);head.writeUInt16LE(0,0);head.writeUInt16LE(1,2);head.writeUInt16LE(entries.length,4);
  const dir=Buffer.alloc(16*entries.length);let off=6+16*entries.length;
  entries.forEach((e,i)=>{const b=i*16;dir[b]=e.size>=256?0:e.size;dir[b+1]=e.size>=256?0:e.size;dir[b+2]=0;dir[b+3]=0;dir.writeUInt16LE(1,b+4);dir.writeUInt16LE(32,b+6);dir.writeUInt32LE(parts[i].length,b+8);dir.writeUInt32LE(off,b+12);off+=parts[i].length;});
  return Buffer.concat([head,dir,...parts]);
}
function icns(map){ // map: {type: pngBuffer}
  const chunks=Object.entries(map).map(([t,b])=>{const h=Buffer.alloc(8);h.write(t,0,'ascii');h.writeUInt32BE(b.length+8,4);return Buffer.concat([h,b]);});
  const body=Buffer.concat(chunks);const h=Buffer.alloc(8);h.write('icns',0,'ascii');h.writeUInt32BE(body.length+8,4);return Buffer.concat([h,body]);
}
async function renderBuf(svg,S){const raw=await C.renderSVG(svg,S,S);const img=PNG.decode(raw);return {img,png:PNG.encode(img,{alpha:true})};}
// ---------- Contents.json ----------
const IOS_CONTENTS=fs.readFileSync(path.join(__dirname,'../../..','client/ios/Runner/Assets.xcassets/AppIcon.appiconset/Contents.json'));
const MAC_CONTENTS=fs.readFileSync(path.join(__dirname,'../../..','client/macos/Runner/Assets.xcassets/AppIcon.appiconset/Contents.json'));
const LAUNCH_CONTENTS=fs.readFileSync(path.join(__dirname,'../../..','assets/logo/ezchat/ios/LaunchImage.imageset/Contents.json'));
const IOS_SIZES=[['20x20@1x',20],['20x20@2x',40],['20x20@3x',60],['29x29@1x',29],['29x29@2x',58],['29x29@3x',87],['40x40@1x',40],['40x40@2x',80],['40x40@3x',120],['60x60@2x',120],['60x60@3x',180],['76x76@1x',76],['76x76@2x',152],['83.5x83.5@2x',167],['1024x1024@1x',1024]];
const MAC_SIZES=[16,32,64,128,256,512,1024];
const DPI=[['mdpi',48,108],['hdpi',72,162],['xhdpi',96,216],['xxhdpi',144,324],['xxxhdpi',192,432]];
// adaptive foreground box: wordmark inside the 66% safe circle of the 108dp canvas
function adaptiveBox(S,kind){const D=S*0.61;if(kind==='monogram'){const w=D*0.8,h=w*0.76;return {x:(S-w)/2,y:(S-h)/2,w,h};}
  const w=D*0.94,h=D*0.34;return {x:(S-w)/2,y:(S-h)/2,w,h};}
// ================= GROUPS =================
const G={};
G.g1=async()=>{ // EzBizi wordmarks
  for(const sc of ['light','dark','black','white']){const m=M.mark('ezbizi',sc);const st=M.standalone(m,0.03);
    const use={light:'Wordmark for light backgrounds (Bizi + arrow black)',dark:'Wordmark for dark backgrounds (Bizi + arrow white)',black:'One-colour black (print, fax, stamps, embossing)',white:'One-colour white (photos, coloured backgrounds)'}[sc];
    svgFile(`wordmark/ezbizi-wordmark-${sc}.svg`,st.svg,use,Math.round(st.w),Math.round(st.h));
    for(const W of [512,1024,2048]){const H=Math.round(W*st.h/st.w),pp=m.h*0.03*W/st.w;await png(`wordmark/ezbizi-wordmark-${sc}-${W}.png`,doc(W,H,M.place(m,{x:pp,y:pp,w:W-2*pp,h:H-2*pp})),W,H,use+', transparent');}}
};
G.g2=async()=>{ // monograms (all apps; EzBizi is the main one)
  for(const app of APPS)for(const sc of ['light','dark','black','white']){const m=M.mark(app,sc,'monogram');const st=M.standalone(m,0);
    const use=`${NAME[app]} monogram "Ez" + arrow for sizes <= 64 px, ${sc} scheme`;
    svgFile(`monogram/${app}-monogram-${sc}.svg`,st.svg,use,Math.round(st.w),Math.round(st.h));
    for(const S of [16,32,48,64,128,256,512]){await png(`monogram/${app}-monogram-${sc}-${S}.png`,glyphSVG(app,S,sc,{kind:'monogram',box:{x:S*0.04,y:S*0.04,w:S*0.92,h:S*0.92}}),S,S,use+', square transparent');}}
};
G.g3=async()=>{ // EzChat + EzTech wordmarks
  for(const app of ['ezchat','eztech'])for(const sc of ['light','dark','black','white']){const m=M.mark(app,sc);const st=M.standalone(m,0.03);
    const use=`${NAME[app]} wordmark (DRAFT letters), ${sc} scheme`;
    svgFile(`wordmark/${app}-wordmark-${sc}.svg`,st.svg,use,Math.round(st.w),Math.round(st.h));
    for(const W of [512,1024,2048]){const H=Math.round(W*st.h/st.w),pp=m.h*0.03*W/st.w;await png(`wordmark/${app}-wordmark-${sc}-${W}.png`,doc(W,H,M.place(m,{x:pp,y:pp,w:W-2*pp,h:H-2*pp})),W,H,use+', transparent');}}
};
async function appIcons(app){
  const A=`apps/${app}`;const N=NAME[app];
  for(const sc of ['dark','light']){const D=sc==='dark'?A:`${A}/light`;const L=sc==='light'?' (light mode)':'';
    // iOS
    for(const [n,S] of IOS_SIZES)await png(`${D}/ios/AppIcon.appiconset/Icon-App-${n}.png`,squareSVG(app,S,sc),S,S,`${N} iOS app icon${L}${S===1024?', App Store marketing, no alpha':''}`,{opaque:true});
    write(`${D}/ios/AppIcon.appiconset/Contents.json`,IOS_CONTENTS,'Xcode icon set manifest (same names as client/ios/Runner)',0,0);
    // macOS
    const macMap={};
    for(const S of MAC_SIZES){const p=await png(`${D}/macos/AppIcon.appiconset/app_icon_${S}.png`,macSVG(app,S,sc),S,S,`${N} macOS app icon${L} (Apple template: 824 body, margin, shadow)`);macMap[S]=fs.readFileSync(p);}
    write(`${D}/macos/AppIcon.appiconset/Contents.json`,MAC_CONTENTS,'Xcode icon set manifest (same names as client/macos/Runner)',0,0);
    write(`${D}/macos/AppIcon.icns`,icns({icp4:macMap[16],icp5:macMap[32],icp6:macMap[64],ic07:macMap[128],ic08:macMap[256],ic09:macMap[512],ic10:macMap[1024],ic11:macMap[32],ic12:macMap[64],ic13:macMap[256],ic14:macMap[512]}),`${N} macOS .icns${L} (16-1024, for DMG/installer)`,1024,1024);
    // Windows
    const ents=[];for(const S of [16,24,32,48,64,128,256]){const r=await renderBuf(tileSVG(app,S,sc,{rf:0.18,border:sc==='light'&&S>=32?'rgba(0,0,0,0.15)':null}),S);ents.push({size:S,...r});}
    write(`${D}/windows/app_icon.ico`,ico(ents),`${N} Windows app icon${L} (16,24,32,48,64,128,256), drop-in for client/windows/runner/resources/app_icon.ico`,256,256);
    // Android
    const R=`${D}/android/res`;
    for(const [dpi,leg,fg] of DPI){
      await png(`${R}/mipmap-${dpi}/ic_launcher.png`,squareSVG(app,leg,sc,{frac:0.78}),leg,leg,`${N} Android legacy launcher icon${L}`,{opaque:true});
      await png(`${R}/mipmap-${dpi}/ic_launcher_foreground.png`,glyphSVG(app,fg,sc,{kind:'wordmark',box:adaptiveBox(fg,'wordmark')}),fg,fg,`${N} Android adaptive foreground${L} (108dp, mark inside 66% safe zone)`);
      await png(`${R}/mipmap-${dpi}/ic_launcher_background.png`,doc(fg,fg,bgRect(fg,sc).body,bgRect(fg,sc).defs),fg,fg,`${N} Android adaptive background${L}`,{opaque:true});
      if(sc==='dark')await png(`${R}/mipmap-${dpi}/ic_launcher_monochrome.png`,glyphSVG(app,fg,'white',{kind:'wordmark',box:adaptiveBox(fg,'wordmark')}),fg,fg,`${N} Android 13+ themed-icon monochrome layer`);
    }
    write(`${R}/mipmap-anydpi-v26/ic_launcher.xml`,Buffer.from(`<?xml version="1.0" encoding="utf-8"?>\n<adaptive-icon xmlns:android="http://schemas.android.com/apk/res/android">\n    <background android:drawable="@mipmap/ic_launcher_background"/>\n    <foreground android:drawable="@mipmap/ic_launcher_foreground"/>\n${sc==='dark'?'    <monochrome android:drawable="@mipmap/ic_launcher_monochrome"/>\n':''}</adaptive-icon>\n`),'Adaptive icon definition (background + foreground'+(sc==='dark'?' + monochrome)':')'),0,0);
    write(`${R}/values/ic_launcher_background.xml`,Buffer.from(`<?xml version="1.0" encoding="utf-8"?>\n<resources>\n    <color name="ic_launcher_background">${sc==='dark'?'#0A2533':'#FFFFFF'}</color>\n</resources>\n`),'Fallback flat background colour (gradient midpoint)',0,0);
    await png(`${D}/android/play-icon-512.png`,squareSVG(app,512,sc),512,512,`${N} Google Play store icon${L} (512, full square; Play applies the mask)`,{opaque:true});
  }
  // iOS 18 appearances (dark + tinted) -> single-size set
  const I=`${A}/ios/AppIcon-ios18.appiconset`;
  await png(`${I}/AppIcon-1024.png`,squareSVG(app,1024,'dark'),1024,1024,`${N} iOS 18 default appearance (no alpha)`,{opaque:true});
  await png(`${I}/AppIcon-dark-1024.png`,glyphSVG(app,1024,'dark'),1024,1024,`${N} iOS 18 dark appearance (transparent bg, light glyph)`);
  await png(`${I}/AppIcon-tinted-1024.png`,glyphSVG(app,1024,'tinted'),1024,1024,`${N} iOS 18 tinted appearance (grayscale, transparent bg)`);
  write(`${I}/Contents.json`,Buffer.from(JSON.stringify({images:[{filename:'AppIcon-1024.png',idiom:'universal',platform:'ios',size:'1024x1024'},{appearances:[{appearance:'luminosity',value:'dark'}],filename:'AppIcon-dark-1024.png',idiom:'universal',platform:'ios',size:'1024x1024'},{appearances:[{appearance:'luminosity',value:'tinted'}],filename:'AppIcon-tinted-1024.png',idiom:'universal',platform:'ios',size:'1024x1024'}],info:{author:'xcode',version:1}},null,2)+'\n'),'Xcode 16+ single-size icon set with dark + tinted appearances',0,0);
  // drop-in names for client/android (flavoured launcher names)
  const suffix=app==='ezbizi'?'':'_'+app;
  for(const [dpi,leg] of DPI)await png(`client-dropin/android/mipmap-${dpi}/ic_launcher${suffix}.png`,squareSVG(app,leg,'dark',{frac:0.78}),leg,leg,`${N} drop-in for client/android/app/src/main/res/mipmap-${dpi}/ic_launcher${suffix}.png`,{opaque:true});
}
G.g4ezbizi=()=>appIcons('ezbizi');G.g4ezchat=()=>appIcons('ezchat');G.g4eztech=()=>appIcons('eztech');
G.g5=async()=>{ // web (EzBizi)
  const ents=[];for(const S of [16,32,48]){const r=await renderBuf(tileSVG('ezbizi',S,'dark',{rf:0.2}),S);ents.push({size:S,...r});}
  const icoBuf=ico(ents);
  write('web/favicon.ico',icoBuf,'Browser favicon (16/32/48), drop-in for client/web and site root',48,48);
  write('web/public/favicon.ico',icoBuf,'Drop-in for public/favicon.ico (currently a 0-byte file)',48,48);
  await png('web/favicon.png',tileSVG('ezbizi',64,'dark',{rf:0.2}),64,64,'Drop-in for client/web/favicon.png (64)');
  await png('web/favicon-32.png',tileSVG('ezbizi',32,'dark',{rf:0.2}),32,32,'PNG favicon 32 (<link rel=icon sizes=32x32>)');
  await png('web/apple-touch-icon.png',squareSVG('ezbizi',180,'dark'),180,180,'iOS home-screen bookmark icon (180, opaque)',{opaque:true});
  await png('web/icons/Icon-192.png',tileSVG('ezbizi',192,'dark',{rf:0.2}),192,192,'PWA icon "any" 192, drop-in for client/web/icons');
  await png('web/icons/Icon-512.png',tileSVG('ezbizi',512,'dark',{rf:0.2}),512,512,'PWA icon "any" 512, drop-in for client/web/icons');
  await png('web/icons/Icon-maskable-192.png',squareSVG('ezbizi',192,'dark',{frac:0.66}),192,192,'PWA maskable 192 (full bleed, mark inside 80% safe circle)',{opaque:true});
  await png('web/icons/Icon-maskable-512.png',squareSVG('ezbizi',512,'dark',{frac:0.66}),512,512,'PWA maskable 512 (full bleed, mark inside 80% safe circle)',{opaque:true});
  const ms=M.standalone(M.mark('ezbizi','black','monogram'),0.04);
  svgFile('web/safari-pinned-tab.svg',ms.svg.replace(/fill="#000000"/g,'fill="#000"'),'Safari pinned tab / mask-icon (one colour)',Math.round(ms.w),Math.round(ms.h));
  const fav=doc(64,64,'').replace('<svg ','<svg ');
  svgFile('web/favicon.svg',tileSVG('ezbizi',64,'dark',{rf:0.2,kind:'monogram'}),'Scalable SVG favicon',64,64);
};
G.g6=async()=>{ // integrations & stores
  await png('integrations/logo-oauth-120.png',tileSVG('ezbizi',120,'dark',{rf:0.2,kind:'wordmark',frac:0.8}),120,120,'OAuth consent logo 120 (drop-in for assets/logo/logo-oauth-120.png)');
  await png('integrations/google-consent-logo-120.png',squareSVG('ezbizi',120,'dark',{frac:0.8}),120,120,'Google OAuth consent screen logo (square 120x120, opaque)',{opaque:true});
  await png('integrations/meta-app-icon-1024.png',squareSVG('ezbizi',1024,'dark'),1024,1024,'Meta (Facebook) developer app icon 1024',{opaque:true});
  await png('integrations/stripe-icon-512.png',squareSVG('ezbizi',512,'dark',{frac:0.8}),512,512,'Stripe Connect branding icon (square, >=128)',{opaque:true});
  {const m=M.mark('ezbizi','light');const W=1200,H=400;await png('integrations/stripe-logo-1200x400.png',doc(W,H,`<rect width="${W}" height="${H}" fill="#fff"/>`+M.place(m,{x:100,y:60,w:1000,h:280})),W,H,'Stripe Connect branding logo (light, white bg)',{opaque:true});}
  for(const S of [32,48,96,128])await png(`integrations/marketplace/icon-${S}.png`,tileSVG('ezbizi',S,'dark',{rf:0.2}),S,S,`Marketplace listing icon ${S} (drop-in for assets/marketplace/icon-${S}.png)`);
  {const W=220,H=140;const bg=bgRect(W,'dark','g',{w:W,h:H});await png('integrations/marketplace/banner-220x140.png',doc(W,H,bg.body+M.place(M.mark('ezbizi','dark'),{x:24,y:30,w:172,h:80}),bg.defs),W,H,'Marketplace banner 220x140 (drop-in for assets/marketplace/banner-220x140.png)',{opaque:true});}
  for(const app of APPS)for(const sc of ['dark','light']){const W=1024,H=500;const bg=bgRect(W,sc,'g',{w:W,h:H});
    const tag=app==='ezbizi'?`<text x="512" y="${sc==='dark'?395:395}" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif" font-weight="600" font-size="30" fill="${sc==='dark'?'#FFFFFF':'#0d151d'}" opacity="0.85">Field-service CRM for multi-location operations</text>`:'';
    await png(`integrations/play-feature-graphic/${app}-feature-1024x500-${sc}.png`,doc(W,H,bg.body+M.place(M.mark(app,sc),{x:192,y:app==='ezbizi'?80:110,w:640,h:260})+tag,bg.defs),W,H,`${NAME[app]} Google Play feature graphic (${sc})`,{opaque:true});}
  for(const app of APPS)for(const sc of ['dark','light']){const S=400;const bg=bgRect(S,sc);
    await png(`integrations/social/${app}-avatar-400-${sc}.png`,doc(S,S,bg.body+M.place(M.mark(app,sc),{x:S*0.17,y:S*0.3,w:S*0.66,h:S*0.4}),bg.defs),S,S,`${NAME[app]} social profile avatar 400 (${sc}; mark inside the circle crop)`,{opaque:true});}
  for(const sc of ['light','dark'])for(const [W,sfx] of [[600,''],[1200,'@2x']]){const H=W/600*140;const bg=sc==='light'?`<rect width="${W}" height="${H}" fill="#FFFFFF"/>`:`<rect width="${W}" height="${H}" fill="#0d151d"/>`;
    await png(`integrations/email/email-header-600-${sc}${sfx}.png`,doc(W,H,bg+M.place(M.mark('ezbizi',sc),{x:W*0.25,y:H*0.18,w:W*0.5,h:H*0.64})),W,H,`Email header logo, ${sc} (${W}x${H}${sfx?', retina':''})`,{opaque:true});}
};
G.g7=async()=>{ // website (WordPress)
  for(const sc of ['light','dark']){const m=M.mark('ezbizi',sc);const st=M.standalone(m,0.06);
    svgFile(`website/header-logo-${sc}.svg`,st.svg,`WordPress header logo for ${sc} header`,Math.round(st.w),Math.round(st.h));
    const H=120,W=Math.round(H*st.w/st.h);await png(`website/header-logo-${sc}@2x.png`,doc(W,H,M.place(m,{x:0,y:H*0.06/1.12,w:W,h:H/1.12})),W,H,`WordPress header logo ${sc}, 2x for a 60 px tall header`);}
  {const m=M.mark('ezbizi','light');const st=M.standalone(m,0.03);svgFile('website/site-logo.svg',st.svg,'WordPress Site Logo (Appearance > Customize > Site Identity), light',Math.round(st.w),Math.round(st.h));
   const W=1200,H=Math.round(W*st.h/st.w),pp=m.h*0.03*W/st.w;await png('website/site-logo@2x.png',doc(W,H,M.place(m,{x:pp,y:pp,w:W-2*pp,h:H-2*pp})),W,H,'WordPress Site Logo, 2x PNG (light)');}
  await png('website/site-icon-512.png',squareSVG('ezbizi',512,'dark',{frac:0.78}),512,512,'WordPress Site Icon (square 512; WP makes favicons from it)',{opaque:true});
};
G.g8=async()=>{ // launch images
  for(const app of APPS)for(const [n,S] of [['LaunchImage',120],['LaunchImage@2x',240],['LaunchImage@3x',360]]){
    await png(`apps/${app}/ios/LaunchImage.imageset/${n}.png`,tileSVG(app,S,'dark',{rf:0.2235}),S,S,`${NAME[app]} iOS launch image (${n.includes('@')?n.split('@')[1]:'1x'})`);
    if(n==='LaunchImage')write(`apps/${app}/ios/LaunchImage.imageset/Contents.json`,LAUNCH_CONTENTS,'Xcode image set manifest',0,0);}
};
// ---------- contact sheets ----------
async function sheet(name,files,{cols=6,bg='#9aa0a6',title=''}={}){
  const cells=files.map(f=>{const m=manifest[f]||{};const dk=!f.includes('/light/')&&/(-dark|-white|monochrome|tinted|AppIcon-dark|ic_launcher_foreground)/.test(f)&&!/light/.test(f.split('/').pop());return `<figure><div class="im${dk?' dk':''}"><img src="${url.pathToFileURL(path.join(OUT,f)).href}"></div><figcaption>${f.replace(/^.*?\/(?=[^/]*\/[^/]*$)/,'')}<br><b>${m.w}x${m.h}</b></figcaption></figure>`;}).join('');
  const W=1800;
  const html=`<!doctype html><html><head><style>body{margin:0;background:${bg};font:13px Segoe UI,Arial,sans-serif;color:#111;width:${W}px}h1{margin:0;padding:18px 24px 0;font-size:22px}.g{display:grid;grid-template-columns:repeat(${cols},1fr);gap:16px;padding:20px 24px 24px}figure{margin:0;background:rgba(255,255,255,.35);border-radius:8px;padding:10px}.im{height:220px;display:flex;align-items:center;justify-content:center;background:#ffffff;border-radius:4px}.im.dk{background:#0f1c26}.im img{max-width:100%;max-height:210px}figcaption{margin-top:6px;word-break:break-all}</style></head><body><h1>${title}</h1><div class="g">${cells}</div></body></html>`;
  const hp=path.join(__dirname,name+'.html');fs.writeFileSync(hp,html);
  await C.send('Emulation.setDeviceMetricsOverride',{width:W,height:800,deviceScaleFactor:1,mobile:false});
  await C.send('Page.navigate',{url:url.pathToFileURL(hp).href});await new Promise(r=>setTimeout(r,1200));
  const h=await C.evalJS('document.body.scrollHeight');
  await C.send('Emulation.setDeviceMetricsOverride',{width:W,height:h,deviceScaleFactor:1,mobile:false});await new Promise(r=>setTimeout(r,300));
  const r=await C.send('Page.captureScreenshot',{format:'png',clip:{x:0,y:0,width:W,height:h,scale:1}});
  const p=path.join(__dirname,'sheets',name+'.png');fs.mkdirSync(path.dirname(p),{recursive:true});fs.writeFileSync(p,Buffer.from(r.data,'base64'));return p;
}
module.exports={sheet,manifest,OUT};
(async()=>{
  const args=process.argv.slice(2);await C.start();
  try{for(const a of args){if(G[a]){GROUP=a;await G[a]();console.log('built',a);}}
    fs.writeFileSync(MAN,JSON.stringify(manifest,null,1));
    if(args.includes('sheet')){const [nm,title,cols,...files]=JSON.parse(fs.readFileSync(path.join(__dirname,'sheetspec.json'),'utf8'));console.log(await sheet(nm,files,{title,cols}));}
  }finally{C.stop();}
})().catch(e=>{console.error(e);process.exit(1);});
