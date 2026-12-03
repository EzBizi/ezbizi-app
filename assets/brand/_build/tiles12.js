// App switcher tiles: the round-12 64 px B2 monogram, drawn as vector and rasterised at 192 px (3x a 64-dp tile).
const L=require('./r12lib.js'),C=require('./cdp.js'),PNG=require('./png.js'),fs=require('fs');
(async()=>{await C.start();try{for(const app of ['ezbizi','ezchat','eztech','ezcall']){
  const svg=L.r12(app,'web',64).svg.replace(/width="64" height="64"/,'width="192" height="192"');
  const img=PNG.decode(await C.renderSVG(svg,192,192));fs.writeFileSync(`'+require('path').join(__dirname,'..','..','..').split(require('path').sep).join('/')+'/client/assets/logo/app-tile-${app}.png`,PNG.encode(img,{alpha:false}));console.log(app,img.w,img.h);}}finally{C.stop();}})();
