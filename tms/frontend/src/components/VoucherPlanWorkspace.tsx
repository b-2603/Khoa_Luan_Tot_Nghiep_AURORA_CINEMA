/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/VoucherPlanWorkspace.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { FormEvent, useCallback, useEffect, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { AlertTriangle, BadgeCheck, Banknote, Check, CheckCircle2, ChevronRight, Clock3, Edit3, Eye, Gift, History, Pause, Plus, RefreshCw, RotateCcw, Search, Send, ShieldCheck, Sparkles, Trash2, Users, X } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { formatVietnameseDate } from './VietnameseDateInput'; // Nạp module/thành phần từ ./VietnameseDateInput
import VoucherPlanEditor, { type VoucherForm, voucherAudiences } from './VoucherPlanEditor'; // Nạp module/thành phần từ ./VoucherPlanEditor
import './VoucherPlanWorkspace.css';

type Row=Record<string,any>&{id:number};
type ConfirmAction=(message:string,action:()=>void|Promise<void>,actionLabel?:string,title?:string)=>void;
type Props={apiBase:string;notify:(message:string)=>void;requestConfirm:ConfirmAction;mode:'marketing'|'admin';canReview?:boolean;focusId?:number;onFocusHandled?:()=>void};
const emptyForm=():VoucherForm=>({id:0,voucher_code:'',name:'',description:'',plan_objective:'',terms_text:'',discount_type:'percent',discount_value:10,quantity:100,audience:'all',min_order_amount:0,max_discount:0,start_date:'',end_date:''});
const approvalLabel:Record<string,string>={draft:'Bản nháp',pending_approval:'Chờ Quản lý tổng',approved:'Đã phê duyệt',revision_requested:'Cần chỉnh sửa'};
const publicationLabel:Record<string,string>={draft:'Chưa phát hành',active:'Đang phát hành',paused:'Tạm dừng',expired:'Hết hạn'};
const date=(value:any)=>formatVietnameseDate(value?String(value):'','—');
const money=(value:any)=>`${Number(value||0).toLocaleString('vi-VN')} ₫`;
const offer=(row:Row)=>row.discount_type==='percent'?`${Number(row.discount_value)}%`:money(row.discount_value);

async function request(apiBase:string,action:string,suffix:string,options?:RequestInit){const response=await fetch(`${apiBase}?action=${action}${suffix}`,{credentials:'include',cache:'no-store',...options});const result=await response.json();if(!response.ok||!result.success)throw new Error(result.message||'Không thể xử lý kế hoạch voucher.');return result}

export default function VoucherPlanWorkspace({apiBase,notify,requestConfirm,mode,canReview=false,focusId,onFocusHandled}:Props){ // Hàm xử lý nghiệp vụ: VoucherPlanWorkspace
  const [rows,setRows]=useState<Row[]>([]),[summary,setSummary]=useState<any>({}),[loading,setLoading]=useState(true),[query,setQuery]=useState(''),[filter,setFilter]=useState(mode==='admin'?'pending_approval':'all'); // State lưu trạng thái "rows" hiển thị và cập nhật trên giao diện
  const [editing,setEditing]=useState<VoucherForm|null>(null),[detail,setDetail]=useState<Row|null>(null),[saving,setSaving]=useState(false),[decision,setDecision]=useState<'approved'|'revision_requested'|''>(''),[note,setNote]=useState(''); // State lưu trạng thái "editing" hiển thị và cập nhật trên giao diện
  const [saveError,setSaveError]=useState(''); // State lưu trạng thái "saveError" hiển thị và cập nhật trên giao diện
  const [detailId,setDetailId]=useState<number>(); // State lưu trạng thái "detailId" hiển thị và cập nhật trên giao diện
  const [detailError,setDetailError]=useState(''); // State lưu trạng thái "detailError" hiển thị và cập nhật trên giao diện
  const [detailVersion,setDetailVersion]=useState(0); // State lưu trạng thái "detailVersion" hiển thị và cập nhật trên giao diện
  const action=mode==='admin'?'voucher-plan-approvals':'marketing-voucher-plans';
  const call=useCallback((suffix:string,options?:RequestInit)=>request(apiBase,action,suffix,options),[apiBase,action]); // Khai báo hàm xử lý "call" có cache tham chiếu

  const load=useCallback(async (signal?:AbortSignal)=>{ // Khai báo hàm xử lý "load" có cache tham chiếu
    setLoading(true);
    try {
      const params=new URLSearchParams();
      if(query.trim())params.set('q',query.trim());
      if(filter!=='all')params.set('approval_status',filter);
      const result=await call('&'+params,{signal});
      if(!signal?.aborted){setRows(result.data||[]);setSummary(result.meta?.summary||{});}
    } catch(error) {
      if(!signal?.aborted)notify(error instanceof Error?error.message:'Không thể tải kế hoạch voucher.');
    } finally {
      if(!signal?.aborted)setLoading(false);
    }
  },[call,filter,notify,query]);

  useEffect(()=>{ // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const controller=new AbortController();
    const timer=setTimeout(()=>void load(controller.signal),query?250:0);
    return ()=>{clearTimeout(timer);controller.abort();};
  },[load,query]);

  const openDetail=(id:number)=>{setDetail(null);setDecision('');setNote('');setDetailError('');setDetailId(id);setDetailVersion(value=>value+1);};
  const closeDetail=()=>{setDetailId(undefined);setDetail(null);setDecision('');setNote('');setDetailError('');};
  useEffect(()=>{ // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if(!focusId)return;
    openDetail(focusId);
    onFocusHandled?.();
  },[focusId,onFocusHandled]);
  useEffect(()=>{ // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if(!detailId)return;
    const controller=new AbortController();
    call('&id='+detailId,{signal:controller.signal})
      .then(result=>{if(!controller.signal.aborted)setDetail(result.data);})
      .catch(error=>{if(!controller.signal.aborted)setDetailError(error instanceof Error?error.message:'Không thể đọc hồ sơ.');});
    return ()=>controller.abort();
  },[call,detailId,detailVersion]);

  const submit = async (event: FormEvent) => { // Hàm xử lý sự kiện / nghiệp vụ: submit
    event.preventDefault();
    if (!editing || saving) return;
    setSaving(true);
    setSaveError('');
    try {
      const result = await call( editing.id ? '&id=' + editing.id : '', {
        method: editing.id ? 'PUT' : 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ ...editing, operation:'save', min_order_amount: editing.min_order_amount || 0, max_discount: editing.max_discount || 0 }),
      });
      notify(result.message);
      setEditing(null);
      await load();
    } catch (error) {
      setSaveError(error instanceof Error ? error.message : 'Không thể lưu kế hoạch.');
    } finally {
      setSaving(false);
    }
  };
  const act=(row:Row,operation:string)=>{const copy:Record<string,[string,string,string]>={submit:['Gửi kế hoạch voucher này đến Quản lý tổng? Trong thời gian chờ duyệt, Marketing không thể chỉnh sửa.','Gửi phê duyệt','Gửi Quản lý tổng'],withdraw:['Thu hồi kế hoạch đang chờ duyệt về bản nháp?','Thu hồi kế hoạch','Thu hồi'],publish:['Phát hành voucher từ kế hoạch đã được duyệt và đồng bộ sang hệ thống bán hàng?','Phát hành voucher','Phát hành'],pause:['Tạm dừng voucher trên hệ thống bán hàng?','Tạm dừng voucher','Tạm dừng'],delete:['Xóa vĩnh viễn bản nháp này khỏi aurora_db?','Xóa kế hoạch','Xóa']};const [message,title,label]=copy[operation];requestConfirm(message,async()=>{try{const result=operation==='delete'?await call(`&id=${row.id}`,{method:'DELETE'}):await call(`&id=${row.id}&operation=${operation}`,{method:'PUT',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:row.id,operation})});notify(result.message);closeDetail();await load()}catch(error){notify(error instanceof Error?error.message:'Không thể xử lý kế hoạch.')}},label,title)};
  const review=async()=>{if(!canReview||!detail||!decision||saving)return;if(decision==='revision_requested'&&!note.trim()){notify('Vui lòng nhập nội dung cần Marketing chỉnh sửa.');return}setSaving(true);try{const result=await call(`&id=${detail.id}&operation=review`,{method:'PUT',headers:{'Content-Type':'application/json'},body:JSON.stringify({id:detail.id,operation:'review',decision,note})});notify(result.message);closeDetail();await load()}catch(error){notify(error instanceof Error?error.message:'Không thể lưu quyết định.')}finally{setSaving(false)}};
  const tabs=[['all','Tất cả',summary.total],['draft','Bản nháp',summary.draft],['pending_approval','Chờ duyệt',summary.pending],['approved','Đã duyệt',summary.approved],['revision_requested','Cần sửa',summary.revision]];
  return <div className={`voucher-plan-workspace ${mode}`}>
    <section className="voucher-kpis"><Kpi icon={Gift} label="Tổng kế hoạch" value={summary.total} note="Hồ sơ trong aurora_db" tone="blue"/><Kpi icon={Clock3} label="Chờ Quản lý tổng" value={summary.pending} note="Đang chờ quyết định" tone="amber"/><Kpi icon={BadgeCheck} label="Đã phê duyệt" value={summary.approved} note="Đủ điều kiện phát hành" tone="green"/><Kpi icon={Sparkles} label="Đang phát hành" value={summary.published} note="Đồng bộ hệ thống bán hàng" tone="violet"/></section>
    <section className="voucher-board"><header><div><h2>{mode==='admin'?'Hồ sơ kế hoạch voucher':'Trung tâm kế hoạch voucher'}</h2><p>{mode==='admin'?'Xem nội dung Marketing đề xuất, lịch sử gửi duyệt và quyết định xử lý.':'Quản lý xuyên suốt từ ý tưởng đến voucher đang áp dụng.'}</p></div>{mode==='marketing'&&<button onClick={()=>{setSaveError('');setEditing(emptyForm())}}><Plus/>Lập kế hoạch mới</button>}</header>
      <div className="voucher-tools"><label><Search/><input value={query} onChange={event=>setQuery(event.target.value)} placeholder="Tìm mã, tên hoặc nội dung kế hoạch…"/></label><nav>{tabs.map(([key,label,count])=><button key={String(key)} className={filter===key?'active':''} onClick={()=>setFilter(String(key))}>{label}<b>{Number(count||0)}</b></button>)}</nav><button className="refresh" onClick={()=>void load()}><RefreshCw/></button></div>
      {loading?<State icon={RefreshCw} title="Đang đọc kế hoạch từ aurora_db…" spin/>:rows.length?<div className="voucher-table-wrap"><table><thead><tr><th>Kế hoạch voucher</th><th>Quyền lợi</th><th>Phát hành dự kiến</th><th>Phê duyệt</th><th>Vận hành</th><th/></tr></thead><tbody>{rows.map(row=><tr key={row.id} className={row.approval_status==='revision_requested'?'revision':''}><td><div className="voucher-title"><i><Gift/></i><span><code>{row.voucher_code}</code><b>{row.name}</b><small>{row.description}</small></span></div></td><td><strong>{offer(row)}</strong><small>Đơn tối thiểu {money(row.min_order_amount)}</small></td><td><strong>{Number(row.quantity).toLocaleString('vi-VN')} mã</strong><small>{date(row.start_date)} – {date(row.end_date)}</small></td><td><Approval value={row.approval_status}/>{row.approval_note&&<small className="review-note">{row.approval_note}</small>}</td><td><Publication value={row.status}/>{row.status==='active'&&<small>{Number(row.core_used_count||0)} lượt đã dùng</small>}</td><td><div className="voucher-actions"><button title="Xem chi tiết" onClick={()=>openDetail(Number(row.id))}><Eye/></button>{mode==='marketing'&&['draft','revision_requested'].includes(row.approval_status)&&<button title="Chỉnh sửa" onClick={()=>{setSaveError('');setEditing({...emptyForm(),...row,description:row.description??'',terms_text:row.terms_text??'',start_date:row.start_date??'',end_date:row.end_date??''})}}><Edit3/></button>}{mode==='marketing'&&['draft','revision_requested'].includes(row.approval_status)&&<button className="send" title="Gửi duyệt" onClick={()=>act(row,'submit')}><Send/></button>}{mode==='marketing'&&row.approval_status==='pending_approval'&&<button title="Thu hồi" onClick={()=>act(row,'withdraw')}><RotateCcw/></button>}{mode==='marketing'&&row.approval_status==='approved'&&row.status!=='active'&&<button className="publish" onClick={()=>act(row,'publish')}><Sparkles/>Phát hành</button>}{mode==='marketing'&&row.status==='active'&&<button title="Tạm dừng" onClick={()=>act(row,'pause')}><Pause/></button>}{mode==='marketing'&&['draft','revision_requested'].includes(row.approval_status)&&<button className="danger" onClick={()=>act(row,'delete')}><Trash2/></button>}{mode==='admin'&&row.approval_status==='pending_approval'&&<button className="review" onClick={()=>openDetail(Number(row.id))}>Xử lý<ChevronRight/></button>}</div></td></tr>)}</tbody></table></div>:<State icon={CheckCircle2} title={mode==='admin'?'Không có hồ sơ phù hợp':'Chưa có kế hoạch voucher'} note="Kế hoạch phù hợp sẽ xuất hiện tại đây."/>}
    </section>
    {editing&&<VoucherPlanEditor form={editing} setForm={setEditing} saving={saving} error={saveError} onClose={()=>setEditing(null)} onSubmit={submit}/>}
    {detailId && !detail && <div className="voucher-modal-backdrop">
      <section className="voucher-detail voucher-detail-loading" role="dialog" aria-modal="true" aria-label="Chi tiết kế hoạch voucher">
        <header><div><h2>Hồ sơ voucher #{detailId}</h2></div><button type="button" aria-label="Đóng" onClick={closeDetail}><X/></button></header>
        {detailError ? <div className="voucher-state" role="alert"><b>{detailError}</b><button type="button" onClick={()=>{setDetailError('');setDetailVersion(value=>value+1);}}>Thử lại</button></div>
          : <State icon={RefreshCw} title="Đang tải hồ sơ…" spin/>}
      </section>
    </div>}
    {detail&&<VoucherDetail row={detail} mode={mode} canReview={canReview} decision={decision} note={note} saving={saving} onDecision={setDecision} onNote={setNote} onReview={review} onClose={closeDetail}/>}
  </div>;
}

function Kpi({icon:Icon,label,value,note,tone}:{icon:any;label:string;value:any;note:string;tone:string}){return <article><i className={tone}><Icon/></i><span><small>{label}</small><b>{Number(value||0)}</b><em>{note}</em></span></article>}
function Approval({value}:{value:string}){const Icon=value==='approved'?CheckCircle2:value==='pending_approval'?Clock3:value==='revision_requested'?AlertTriangle:Edit3;return <span className={`voucher-badge ${value}`}><Icon/>{approvalLabel[value]||value}</span>}
function Publication({value}:{value:string}){return <span className={`voucher-publication ${value}`}><i/>{publicationLabel[value]||value}</span>}
function State({icon:Icon,title,note,spin}:{icon:any;title:string;note?:string;spin?:boolean}){return <div className="voucher-state"><Icon className={spin?'spin':''}/><b>{title}</b>{note&&<span>{note}</span>}</div>}

function VoucherDetail({row,mode,canReview,decision,note,saving,onDecision,onNote,onReview,onClose}:{row:Row;mode:string;canReview:boolean;decision:string;note:string;saving:boolean;onDecision:(value:'approved'|'revision_requested')=>void;onNote:(value:string)=>void;onReview:()=>void;onClose:()=>void}){return <div className="voucher-modal-backdrop" onMouseDown={event=>event.currentTarget===event.target&&!saving&&onClose()}><aside className="voucher-detail" role="dialog" aria-modal="true" aria-labelledby="voucher-approval-title"><header><div><span>HỒ SƠ VOUCHER · {row.voucher_code}</span><h2 id="voucher-approval-title">{row.name}</h2><p><Approval value={row.approval_status}/><Publication value={row.status}/></p></div><button type="button" aria-label="Đóng hồ sơ" disabled={saving} onClick={onClose}><X/></button></header><div className="voucher-detail-body"><section className="voucher-detail-overview"><article><Gift/><span><small>Quyền lợi</small><b>{offer(row)}</b></span></article><article><Users/><span><small>Số lượng</small><b>{Number(row.quantity).toLocaleString('vi-VN')} mã</b></span></article><article><Banknote/><span><small>Đơn tối thiểu</small><b>{money(row.min_order_amount)}</b></span></article></section><section className="voucher-detail-copy"><h3>Nội dung kế hoạch</h3><p>{row.description}</p><h3>Điều kiện sử dụng</h3><p>{row.terms_text}</p>{row.plan_objective&&<><h3>Mục tiêu nội bộ</h3><p>{row.plan_objective}</p></>}<dl><div><dt>Đối tượng</dt><dd>{voucherAudiences[row.audience]?.label||row.audience}</dd></div><div><dt>Trần giảm mỗi lượt</dt><dd>{Number(row.max_discount)>0?money(row.max_discount):'Không đặt trần'}</dd></div><div><dt>Hiệu lực</dt><dd>{date(row.start_date)} – {date(row.end_date)}</dd></div><div><dt>Người lập</dt><dd>{row.creator_name||'Marketing'}</dd></div><div><dt>Gửi duyệt</dt><dd>{row.submitted_at?new Date(row.submitted_at.replace(' ','T')).toLocaleString('vi-VN'):'—'}</dd></div></dl></section>{row.history?.length>0&&<section className="voucher-history"><h3><History/>Lịch sử xử lý</h3>{row.history.map((item:Row)=><p key={item.id}><i/><span><b>{item.actor_name}</b><small>{item.note||item.action_name} · {new Date(item.created_at.replace(' ','T')).toLocaleString('vi-VN')}</small></span></p>)}</section>}{mode==='admin'&&canReview&&row.approval_status==='pending_approval'&&<section className="voucher-decision"><header><ShieldCheck/><div><h3>Quyết định của Quản lý tổng</h3><p>Phê duyệt sẽ mở quyền phát hành cho Marketing.</p></div></header><div><button className={decision==='approved'?'selected approved':''} onClick={()=>onDecision('approved')}><CheckCircle2/><span><b>Phê duyệt kế hoạch</b><small>Cho phép Marketing phát hành</small></span></button><button className={decision==='revision_requested'?'selected revision':''} onClick={()=>onDecision('revision_requested')}><RotateCcw/><span><b>Yêu cầu chỉnh sửa</b><small>Trả hồ sơ kèm phản hồi</small></span></button></div><label><span>Ý kiến phê duyệt</span><textarea maxLength={500} disabled={saving} value={note} onChange={e=>onNote(e.target.value)} placeholder={decision==='revision_requested'?'Nêu rõ nội dung cần chỉnh sửa…':'Ghi chú cho Marketing (không bắt buộc)…'}/></label><button className={`submit ${decision}`} disabled={!decision||saving||(decision==='revision_requested'&&!note.trim())} onClick={onReview}>{saving?<RefreshCw className="spin"/>:decision==='approved'?<Check/>:<Send/>}{saving?'Đang xử lý…':decision==='approved'?'Phê duyệt kế hoạch':'Gửi yêu cầu chỉnh sửa'}</button></section>}</div></aside></div>}
