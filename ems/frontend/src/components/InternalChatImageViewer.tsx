/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: ems/frontend/src/components/InternalChatImageViewer.tsx
 * - Thuộc: Phân hệ EMS (Quản lý Nhân sự, Chấm công Face ID, Đào tạo & Tính lương) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import {PointerEvent as ReactPointerEvent,WheelEvent,useCallback,useEffect,useMemo,useRef,useState} from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import {Download,Image as ImageIcon,Minus,Plus,RotateCcw,X} from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import {createPortal} from 'react-dom'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái

type Props={src:string;downloadUrl:string;name:string;sizeLabel:string;onClose:()=>void};
type Size={width:number;height:number};
type Point={x:number;y:number};
const clamp=(value:number,min:number,max:number)=>Math.min(max,Math.max(min,value));

export default function InternalChatImageViewer({src,downloadUrl,name,sizeLabel,onClose}:Props){ // Hàm xử lý nghiệp vụ: InternalChatImageViewer
 const stageRef=useRef<HTMLDivElement>(null),closeRef=useRef<HTMLButtonElement>(null);
 const drag=useRef<{id:number;x:number;y:number;left:number;top:number}|null>(null); // Tham chiếu trực tiếp tới phần tử DOM / giá trị "drag" không gây render lại
 const [zoom,setZoom]=useState(1),[position,setPosition]=useState<Point>({x:0,y:0});
 const [natural,setNatural]=useState<Size|null>(null),[stage,setStage]=useState<Size>({width:0,height:0});
 const [loading,setLoading]=useState(true),[failed,setFailed]=useState(false),[dragging,setDragging]=useState(false); // State lưu trạng thái "loading" hiển thị và cập nhật trên giao diện
 const available=useMemo(()=>({width:Math.max(1,stage.width-48),height:Math.max(1,stage.height-48)}),[stage]); // Tính toán và ghi nhớ (cache) dữ liệu "available" để tối ưu tốc độ render
 const fitScale=useMemo(()=>natural?Math.min(1,available.width/natural.width,available.height/natural.height):1,[natural,available]); // Tính toán và ghi nhớ (cache) dữ liệu "fitScale" để tối ưu tốc độ render
 const fitted=useMemo(()=>natural?{width:natural.width*fitScale,height:natural.height*fitScale}:{width:0,height:0},[natural,fitScale]); // Tính toán và ghi nhớ (cache) dữ liệu "fitted" để tối ưu tốc độ render
 const constrain=useCallback((point:Point,nextZoom=zoom)=>{const maxX=Math.max(0,(fitted.width*nextZoom-available.width)/2),maxY=Math.max(0,(fitted.height*nextZoom-available.height)/2);return{x:clamp(point.x,-maxX,maxX),y:clamp(point.y,-maxY,maxY)}},[zoom,fitted,available]); // Khai báo hàm xử lý "constrain" có cache tham chiếu
 const setZoomLevel=useCallback((next:number)=>{const value=clamp(next,1,5);setZoom(value);setPosition(current=>value===1?{x:0,y:0}:constrain(current,value))},[constrain]); // Khai báo hàm xử lý "setZoomLevel" có cache tham chiếu
 const reset=useCallback(()=>{setZoom(1);setPosition({x:0,y:0})},[]); // Khai báo hàm xử lý "reset" có cache tham chiếu

 useEffect(()=>{const node=stageRef.current;if(!node)return;const measure=()=>setStage({width:node.clientWidth,height:node.clientHeight});measure();const observer=new ResizeObserver(measure);observer.observe(node);return()=>observer.disconnect()},[]); // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
 useEffect(()=>setPosition(current=>zoom===1?{x:0,y:0}:constrain(current)),[stage,natural,zoom,constrain]); // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
 useEffect(()=>{const overflow=document.body.style.overflow;document.body.style.overflow='hidden';closeRef.current?.focus();const key=(event:globalThis.KeyboardEvent)=>{if(event.key==='Escape')onClose();if(event.key==='+'||event.key==='=')setZoomLevel(zoom+.25);if(event.key==='-')setZoomLevel(zoom-.25);if(event.key==='0')reset()};window.addEventListener('keydown',key);return()=>{document.body.style.overflow=overflow;window.removeEventListener('keydown',key)}},[onClose,reset,setZoomLevel,zoom]); // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
 const pointerDown=(event:ReactPointerEvent<HTMLDivElement>)=>{if(zoom<=1)return;event.currentTarget.setPointerCapture(event.pointerId);drag.current={id:event.pointerId,x:event.clientX,y:event.clientY,left:position.x,top:position.y};setDragging(true)};
 const pointerMove=(event:ReactPointerEvent<HTMLDivElement>)=>{if(!drag.current||drag.current.id!==event.pointerId)return;setPosition(constrain({x:drag.current.left+event.clientX-drag.current.x,y:drag.current.top+event.clientY-drag.current.y}))};
 const pointerUp=(event:ReactPointerEvent<HTMLDivElement>)=>{if(drag.current?.id===event.pointerId){drag.current=null;setDragging(false)}};
 const wheel=(event:WheelEvent<HTMLDivElement>)=>{event.preventDefault();setZoomLevel(zoom+(event.deltaY<0?.25:-.25))};
 const tool='grid h-10 w-10 shrink-0 place-items-center rounded-xl border border-white/15 bg-white/10 text-slate-100 transition hover:-translate-y-0.5 hover:border-blue-400 hover:bg-blue-600 disabled:cursor-not-allowed disabled:opacity-30';
 const actualPercent=Math.max(1,Math.round(fitScale*zoom*100));

 return createPortal(<div className="fixed inset-0 z-[5000] grid place-items-center bg-slate-950/80 p-5 text-slate-100 backdrop-blur-lg max-sm:p-0" onMouseDown={event=>{if(event.target===event.currentTarget)onClose()}}>
  <section role="dialog" aria-modal="true" aria-label={`Xem ảnh ${name}`} className="grid h-full max-h-[920px] w-full max-w-[1380px] grid-rows-[72px_minmax(0,1fr)_40px] overflow-hidden rounded-[18px] border border-slate-400/20 bg-slate-950 shadow-2xl max-sm:rounded-none max-sm:border-0">
   <header className="flex min-w-0 items-center justify-between gap-5 border-b border-white/10 bg-slate-900/95 px-5">
    <div className="flex min-w-0 items-center gap-3"><span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl border border-blue-300/20 bg-blue-500/15 text-blue-300"><ImageIcon className="h-5 w-5"/></span><div className="min-w-0"><b className="block max-w-[42vw] truncate text-xs" title={name}>{name}</b><small className="mt-1 block truncate text-[10px] text-slate-400">{sizeLabel}{natural?` · ${natural.width} × ${natural.height} px`:''}</small></div></div>
    <div className="flex items-center gap-2"><button type="button" className={tool} onClick={()=>setZoomLevel(zoom-.25)} disabled={zoom<=1} title="Thu nhỏ"><Minus className="h-4 w-4"/></button><output className="grid min-w-[72px] place-items-center text-center leading-none"><b className="text-[11px]">{zoom===1?'Vừa khung':`${Math.round(zoom*100)}%`}</b><small className="mt-1 text-[8px] text-slate-500">{actualPercent}% ảnh gốc</small></output><button type="button" className={tool} onClick={()=>setZoomLevel(zoom+.25)} disabled={zoom>=5} title="Phóng to"><Plus className="h-4 w-4"/></button><button type="button" className={tool} onClick={reset} disabled={zoom===1} title="Đưa ảnh về vừa khung"><RotateCcw className="h-4 w-4"/></button><a className={tool} href={downloadUrl} download={name} title="Tải ảnh"><Download className="h-4 w-4"/></a><button ref={closeRef} type="button" className={`${tool} ml-2 border-rose-400/30 bg-rose-500/15 text-rose-200 hover:border-rose-400 hover:bg-rose-600`} onClick={onClose} title="Đóng"><X className="h-5 w-5"/></button></div>
   </header>
   <div ref={stageRef} className={`relative grid min-h-0 min-w-0 touch-none select-none place-items-center overflow-hidden bg-[radial-gradient(circle_at_center,rgba(48,91,158,.22),transparent_46%)] p-6 ${zoom>1?(dragging?'cursor-grabbing':'cursor-grab'):'cursor-zoom-in'}`} onWheel={wheel} onPointerDown={pointerDown} onPointerMove={pointerMove} onPointerUp={pointerUp} onPointerCancel={pointerUp} onDoubleClick={()=>setZoomLevel(zoom===1?2:1)}>
    {loading&&!failed&&<div className="absolute z-10 grid place-items-center gap-3 text-xs text-slate-400"><i className="h-8 w-8 animate-spin rounded-full border-[3px] border-white/15 border-t-blue-400"/>Đang tải ảnh từ aurora_db…</div>}
    {failed?<div className="grid place-items-center gap-2 text-center text-xs text-slate-400"><ImageIcon className="h-11 w-11 text-slate-600"/><b className="text-sm text-slate-200">Không thể hiển thị ảnh</b><span>Hãy thử tải ảnh xuống hoặc mở lại cuộc trò chuyện.</span></div>:<img src={src} alt={name} draggable={false} width={fitted.width||undefined} height={fitted.height||undefined} className={`block max-h-none max-w-none rounded-md object-contain shadow-2xl ${dragging?'':'transition-transform duration-100'} ${loading?'h-0 w-0 opacity-0':'opacity-100'}`} style={natural?{width:`${fitted.width}px`,height:`${fitted.height}px`,transform:`translate3d(${position.x}px,${position.y}px,0) scale(${zoom})`}:undefined} onLoad={event=>{setNatural({width:event.currentTarget.naturalWidth,height:event.currentTarget.naturalHeight});setLoading(false)}} onError={()=>{setLoading(false);setFailed(true)}}/>}
   </div>
   <footer className="flex items-center justify-center gap-2 border-t border-white/10 bg-slate-950/90 text-[10px] text-slate-500"><span>Cuộn để zoom · Kéo ảnh khi phóng to · Nhấp đúp để phóng nhanh</span><kbd className="rounded border border-white/15 bg-white/5 px-1.5 py-0.5 text-slate-300">ESC</kbd><span>để đóng</span></footer>
  </section>
 </div>,document.body);
}
