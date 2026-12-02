const zlib=require('zlib');
function crc32(buf){let c,crc=0xffffffff;for(let n=0;n<buf.length;n++){c=(crc^buf[n])&0xff;for(let k=0;k<8;k++)c=c&1?0xedb88320^(c>>>1):c>>>1;crc=(crc>>>8)^c;}return (crc^0xffffffff)>>>0;}
function decode(buf){
  let pos=8,w,h,bd,ct,idat=[],plte=null,trns=null;
  while(pos<buf.length){const len=buf.readUInt32BE(pos),type=buf.toString('ascii',pos+4,pos+8),data=buf.slice(pos+8,pos+8+len);
    if(type==='IHDR'){w=data.readUInt32BE(0);h=data.readUInt32BE(4);bd=data[8];ct=data[9];if(data[12])throw new Error('interlaced');}
    else if(type==='IDAT')idat.push(data);else if(type==='PLTE')plte=data;else if(type==='tRNS')trns=data;else if(type==='IEND')break;pos+=12+len;}
  if(bd!==8)throw new Error('bitdepth '+bd);
  const ch={0:1,2:3,3:1,4:2,6:4}[ct];const raw=zlib.inflateSync(Buffer.concat(idat));const stride=w*ch;const out=Buffer.alloc(w*h*4);let prev=Buffer.alloc(stride);
  for(let y=0;y<h;y++){const f=raw[y*(stride+1)];const line=Buffer.from(raw.slice(y*(stride+1)+1,(y+1)*(stride+1)));
    for(let i=0;i<stride;i++){const a=i>=ch?line[i-ch]:0,b=prev[i],c=i>=ch?prev[i-ch]:0;let v=line[i];
      if(f===1)v+=a;else if(f===2)v+=b;else if(f===3)v+=(a+b)>>1;else if(f===4){const p=a+b-c,pa=Math.abs(p-a),pb=Math.abs(p-b),pc=Math.abs(p-c);v+=(pa<=pb&&pa<=pc)?a:(pb<=pc?b:c);}line[i]=v&255;}
    for(let x=0;x<w;x++){const o=(y*w+x)*4,i=x*ch;
      if(ct===6){out[o]=line[i];out[o+1]=line[i+1];out[o+2]=line[i+2];out[o+3]=line[i+3];}
      else if(ct===2){out[o]=line[i];out[o+1]=line[i+1];out[o+2]=line[i+2];out[o+3]=255;}
      else if(ct===0){out[o]=out[o+1]=out[o+2]=line[i];out[o+3]=255;}
      else if(ct===4){out[o]=out[o+1]=out[o+2]=line[i];out[o+3]=line[i+1];}
      else if(ct===3){const k=line[i];out[o]=plte[k*3];out[o+1]=plte[k*3+1];out[o+2]=plte[k*3+2];out[o+3]=trns&&k<trns.length?trns[k]:255;}}
    prev=line;}
  return {w,h,data:out};
}
function chunk(type,data){const len=Buffer.alloc(4);len.writeUInt32BE(data.length);const td=Buffer.concat([Buffer.from(type,'ascii'),data]);const c=Buffer.alloc(4);c.writeUInt32BE(crc32(td));return Buffer.concat([len,td,c]);}
function encode(img,{alpha=true}={}){const {w,h,data}=img;const ch=alpha?4:3;const raw=Buffer.alloc((w*ch+1)*h);
  for(let y=0;y<h;y++){raw[y*(w*ch+1)]=0;for(let x=0;x<w;x++){const o=(y*w+x)*4,r=y*(w*ch+1)+1+x*ch;raw[r]=data[o];raw[r+1]=data[o+1];raw[r+2]=data[o+2];if(alpha)raw[r+3]=data[o+3];}}
  const ihdr=Buffer.alloc(13);ihdr.writeUInt32BE(w,0);ihdr.writeUInt32BE(h,4);ihdr[8]=8;ihdr[9]=alpha?6:2;ihdr[10]=0;ihdr[11]=0;ihdr[12]=0;
  return Buffer.concat([Buffer.from([137,80,78,71,13,10,26,10]),chunk('IHDR',ihdr),chunk('IDAT',zlib.deflateSync(raw,{level:9})),chunk('IEND',Buffer.alloc(0))]);}
module.exports={decode,encode};
