import {PointerEvent as ReactPointerEvent,WheelEvent,useCallback,useEffect,useMemo,useRef,useState} from 'react';
import {Download,Image as ImageIcon,Minus,Plus,RotateCcw,X} from 'lucide-react';
import {createPortal} from 'react-dom';
import './CommunicationImageViewer.css';

type Props={src:string;downloadUrl:string;name:string;sizeLabel:string;onClose:()=>void};
type Size={width:number;height:number};
type Point={x:number;y:number};
const clamp=(value:number,min:number,max:number)=>Math.min(max,Math.max(min,value));

export default function CommunicationImageViewer({src,downloadUrl,name,sizeLabel,onClose}:Props){
 const stageRef=useRef<HTMLDivElement>(null);
 const closeRef=useRef<HTMLButtonElement>(null);
 const drag=useRef<{pointerId:number;x:number;y:number;left:number;top:number}|null>(null);
 const [zoom,setZoom]=useState(1);
 const [position,setPosition]=useState<Point>({x:0,y:0});
 const [natural,setNatural]=useState<Size|null>(null);
 const [stage,setStage]=useState<Size>({width:0,height:0});
 const [loading,setLoading]=useState(true);
 const [failed,setFailed]=useState(false);
 const [dragging,setDragging]=useState(false);

 const available=useMemo(()=>({width:Math.max(1,stage.width-48),height:Math.max(1,stage.height-48)}),[stage]);
 const fitScale=useMemo(()=>natural?Math.min(1,available.width/natural.width,available.height/natural.height):1,[natural,available]);
 const fitted=useMemo(()=>natural?{width:natural.width*fitScale,height:natural.height*fitScale}:{width:0,height:0},[natural,fitScale]);
 const actualPercent=Math.max(1,Math.round(fitScale*zoom*100));

 const constrain=useCallback((point:Point,nextZoom=zoom)=>{
  const maxX=Math.max(0,(fitted.width*nextZoom-available.width)/2);
  const maxY=Math.max(0,(fitted.height*nextZoom-available.height)/2);
  return {x:clamp(point.x,-maxX,maxX),y:clamp(point.y,-maxY,maxY)};
 },[zoom,fitted,available]);
 const setZoomLevel=useCallback((next:number)=>{
  const value=clamp(next,1,5);
  setZoom(value);
  setPosition(current=>value===1?{x:0,y:0}:constrain(current,value));
 },[constrain]);
 const reset=useCallback(()=>{setZoom(1);setPosition({x:0,y:0})},[]);

 useEffect(()=>{
  const node=stageRef.current;
  if(!node)return;
  const measure=()=>setStage({width:node.clientWidth,height:node.clientHeight});
  measure();
  const observer=new ResizeObserver(measure);
  observer.observe(node);
  return()=>observer.disconnect();
 },[]);
 useEffect(()=>setPosition(current=>zoom===1?{x:0,y:0}:constrain(current)),[stage,natural,zoom,constrain]);
 useEffect(()=>{
  const previous=document.body.style.overflow;
  document.body.style.overflow='hidden';
  closeRef.current?.focus();
  const key=(event:globalThis.KeyboardEvent)=>{
   if(event.key==='Escape')onClose();
   if(event.key==='+'||event.key==='=')setZoomLevel(zoom+.25);
   if(event.key==='-')setZoomLevel(zoom-.25);
   if(event.key==='0')reset();
  };
  window.addEventListener('keydown',key);
  return()=>{document.body.style.overflow=previous;window.removeEventListener('keydown',key)};
 },[onClose,reset,setZoomLevel,zoom]);

 const pointerDown=(event:ReactPointerEvent<HTMLDivElement>)=>{
  if(zoom<=1)return;
  event.currentTarget.setPointerCapture(event.pointerId);
  drag.current={pointerId:event.pointerId,x:event.clientX,y:event.clientY,left:position.x,top:position.y};
  setDragging(true);
 };
 const pointerMove=(event:ReactPointerEvent<HTMLDivElement>)=>{
  if(!drag.current||drag.current.pointerId!==event.pointerId)return;
  setPosition(constrain({x:drag.current.left+event.clientX-drag.current.x,y:drag.current.top+event.clientY-drag.current.y}));
 };
 const pointerUp=(event:ReactPointerEvent<HTMLDivElement>)=>{
  if(drag.current?.pointerId===event.pointerId){drag.current=null;setDragging(false)}
 };
 const wheel=(event:WheelEvent<HTMLDivElement>)=>{event.preventDefault();setZoomLevel(zoom+(event.deltaY<0?.25:-.25))};

 return createPortal(<div className="communication-image-backdrop" onMouseDown={event=>{if(event.target===event.currentTarget)onClose()}}>
  <section className="communication-image-viewer" role="dialog" aria-modal="true" aria-label={`Xem ảnh ${name}`}>
   <header>
    <div className="image-viewer-title"><span><ImageIcon/></span><div><b title={name}>{name}</b><small>{sizeLabel}{natural?` · ${natural.width} × ${natural.height} px`:''}</small></div></div>
    <div className="image-viewer-actions">
     <button type="button" onClick={()=>setZoomLevel(zoom-.25)} disabled={zoom<=1} title="Thu nhỏ"><Minus/></button>
     <output title={`${actualPercent}% kích thước gốc`}><b>{zoom===1?'Vừa khung':`${Math.round(zoom*100)}%`}</b><small>{actualPercent}% ảnh gốc</small></output>
     <button type="button" onClick={()=>setZoomLevel(zoom+.25)} disabled={zoom>=5} title="Phóng to"><Plus/></button>
     <button type="button" onClick={reset} disabled={zoom===1} title="Đưa ảnh về vừa khung"><RotateCcw/></button>
     <a href={downloadUrl} download={name} title="Tải ảnh xuống"><Download/></a>
     <button ref={closeRef} type="button" className="image-viewer-close" onClick={onClose} title="Đóng"><X/></button>
    </div>
   </header>
   <div ref={stageRef} className={`image-viewer-stage ${zoom>1?'is-zoomed':''} ${dragging?'is-dragging':''}`} onWheel={wheel} onPointerDown={pointerDown} onPointerMove={pointerMove} onPointerUp={pointerUp} onPointerCancel={pointerUp} onDoubleClick={()=>setZoomLevel(zoom===1?2:1)}>
    {loading&&!failed&&<div className="image-viewer-loading"><i/><span>Đang tải ảnh từ aurora_db…</span></div>}
    {failed?<div className="image-viewer-error"><ImageIcon/><b>Không thể hiển thị ảnh</b><span>Hãy thử tải ảnh xuống hoặc mở lại cuộc trò chuyện.</span></div>:<img src={src} alt={name} draggable={false} className={loading?'is-loading':''} width={fitted.width||undefined} height={fitted.height||undefined} style={natural?{width:`${fitted.width}px`,height:`${fitted.height}px`,transform:`translate3d(${position.x}px,${position.y}px,0) scale(${zoom})`}:undefined} onLoad={event=>{setNatural({width:event.currentTarget.naturalWidth,height:event.currentTarget.naturalHeight});setLoading(false)}} onError={()=>{setLoading(false);setFailed(true)}}/>}
   </div>
   <footer><span>Cuộn để phóng to · Kéo ảnh khi đã zoom · Nhấp đúp để phóng nhanh</span><kbd>ESC</kbd><span>để đóng</span></footer>
  </section>
 </div>,document.body);
}
