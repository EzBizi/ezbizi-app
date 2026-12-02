const {spawn}=require('child_process');const path=require('path');const fs=require('fs');
const CHROME=process.env.CHROME||'C:/Users/jose/AppData/Local/ms-playwright/chromium-1234/chrome-win64/chrome.exe';
let ws,id=0,pending={},proc;
async function start(){
  const ud=path.join(__dirname,'chrome-profile');
  proc=spawn(CHROME,['--headless=new','--disable-gpu','--hide-scrollbars','--remote-debugging-port=9333','--user-data-dir='+ud,'--force-device-scale-factor=1','--font-render-hinting=none','about:blank'],{stdio:'ignore'});
  let list;for(let k=0;k<50;k++){try{list=await (await fetch('http://127.0.0.1:9333/json/list')).json();if(list.find(t=>t.type==='page'))break;}catch(e){}await new Promise(r=>setTimeout(r,200));}
  const page=list.find(t=>t.type==='page');
  ws=new WebSocket(page.webSocketDebuggerUrl);
  await new Promise(r=>ws.onopen=r);
  ws.onmessage=e=>{const m=JSON.parse(e.data);if(m.id&&pending[m.id]){pending[m.id](m);delete pending[m.id];}};
  await send('Emulation.setDefaultBackgroundColorOverride',{color:{r:0,g:0,b:0,a:0}});
}
function send(method,params={}){return new Promise((res,rej)=>{const i=++id;pending[i]=m=>m.error?rej(new Error(method+': '+JSON.stringify(m.error))):res(m.result);ws.send(JSON.stringify({id:i,method,params}));});}
async function renderHTML(html,w,h){
  await send('Emulation.setDeviceMetricsOverride',{width:w,height:h,deviceScaleFactor:1,mobile:false});
  await send('Runtime.evaluate',{expression:`document.open();document.write(${JSON.stringify(html)});document.close();new Promise(r=>{const imgs=[...document.images];Promise.all(imgs.map(i=>i.complete?1:new Promise(z=>{i.onload=i.onerror=z;}))).then(()=>requestAnimationFrame(()=>requestAnimationFrame(r)));})`,awaitPromise:true});
  const r=await send('Page.captureScreenshot',{format:'png',clip:{x:0,y:0,width:w,height:h,scale:1}});
  return Buffer.from(r.data,'base64');
}
function svgPage(svg,w,h){return `<!doctype html><html><head><style>html,body{margin:0;padding:0;width:${w}px;height:${h}px;overflow:hidden;background:transparent}svg{display:block;width:${w}px;height:${h}px}</style></head><body>${svg}</body></html>`;}
async function renderSVG(svg,w,h){return renderHTML(svgPage(svg,w,h),w,h);}
async function evalJS(expr){const r=await send('Runtime.evaluate',{expression:expr,awaitPromise:true,returnByValue:true});return r.result.value;}
function stop(){try{ws.close();}catch(e){}try{proc.kill();}catch(e){}}
module.exports={start,renderHTML,renderSVG,evalJS,stop,send};
