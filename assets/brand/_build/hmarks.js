// Horizontal header wordmarks with the app mark at the top right (Bar 01a23d0f, approved): like EzBizi's wordmark and its arrow.
// Letters from the master paths (EzTech joined, WORD_SHIFT), mark = round-12 B2 glyph (230 units, bottom at cap-34), in the "Ez" colour.
// The glyph is one evenodd path (no SVG masks), so flutter_svg draws holes (gear, bubble dots, house door) correctly.
const fs=require('fs');const A=require('./apps.js'),G=require('./glyphs.js'),P=require('./path.js'),C=require('./cdp.js'),PNG=require('./png.js');
const KEY={ezchat:'U',eztech:'A',ezcall:'M'};const COL={dark:{ezchat:'#2BD687',eztech:'#FF4655',ezcall:'#A78BFA',name:'#FFFFFF'},light:{ezchat:'#00B368',eztech:'#E3101F',ezcall:'#7C3AED',name:'#0D151D'}};
const bb=ds=>{let b=[1e9,1e9,-1e9,-1e9];for(const d of ds){const q=P.bbox(P.parse(d));b=[Math.min(b[0],q[0]),Math.min(b[1],q[1]),Math.max(b[2],q[2]),Math.max(b[3],q[3])];}return b;};
function build(app,mode){const ez=COL[mode][app],nm=COL[mode].name;const N=A.nameMark(app,ez,nm,ez);
  const g=A.GLYPHS[`${app}:${KEY[app]}`].white()[0];const ds=[...g.solids,...(g.cuts||[])];const gb=bb(ds);const h=170,k=h/(gb[3]-gb[1]);const rx=N.bbox[2],by=G.CAP-22;
  const tx=rx-gb[2]*k,ty=by-gb[3]*k;const mark=`<path fill="${ez}" fill-rule="evenodd" transform="translate(${tx.toFixed(2)} ${ty.toFixed(2)}) scale(${k.toFixed(5)})" d="${ds.join('')}"/>`;
  const box=[N.bbox[0],Math.min(N.bbox[1],by-h),Math.max(N.bbox[2],tx+gb[2]*k),N.bbox[3]];const pad=6;const vb=[box[0]-pad,box[1]-pad,box[2]-box[0]+2*pad,box[3]-box[1]+2*pad].map(v=>+v.toFixed(2));
  return `<?xml version="1.0" encoding="UTF-8"?>\n<svg xmlns="http://www.w3.org/2000/svg" viewBox="${vb.join(' ')}" width="${Math.round(vb[2])}" height="${Math.round(vb[3])}">${N.inner}${mark}</svg>\n`;}
(async()=>{const out=[];for(const app of Object.keys(KEY))for(const m of ['dark','light']){const s=build(app,m);for(const p of [`H:/Development/EzBizi/client/assets/logo/${app}-wordmark-h-${m}.svg`,`H:/Development/EzBizi/assets/brand/wordmark/${app}-wordmark-h-${m}.svg`])fs.writeFileSync(p,s);out.push(`${app}-${m}`);}
 // check render: four top bars (EzBizi first) at a header size, dark and light, exactly as theme.dart sizes them (height = size * 1.5)
 await C.start();try{const size=28,url=require('url');const R='H:/Development/EzBizi/client/assets/logo/';
  const bar=(m,f)=>`<div style="height:64px;display:flex;align-items:center;padding:0 16px;background:${m==='dark'?'#101820':'#ffffff'};border-bottom:1px solid #8884"><img src="${url.pathToFileURL(R+f).href}" style="height:${f.startsWith('ezbizi')?size*1.5:size*1.15*1.43}px"></div>`;
  const html=`<html><body style="margin:0;width:900px;font:14px Segoe UI">${['dark','light'].map(m=>['ezbizi-wordmark-'+m+'.svg',...Object.keys(KEY).map(a=>`${a}-wordmark-h-${m}.svg`)].map(f=>bar(m,f)).join('')).join('')}</body></html>`;
  fs.writeFileSync(__dirname+'/hbars.html',html);await C.send('Emulation.setDeviceMetricsOverride',{width:900,height:520,deviceScaleFactor:2,mobile:false});await C.send('Page.navigate',{url:url.pathToFileURL(__dirname+'/hbars.html').href});await new Promise(r=>setTimeout(r,1200));
  const s=await C.send('Page.captureScreenshot',{format:'png'});fs.writeFileSync(__dirname+'/hbars.png',Buffer.from(s.data,'base64'));}finally{C.stop();}console.log(out.join(' '));})();
