/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/AuditLogManagement.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: movies
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { useEffect, useMemo, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import {
  Activity, AlertTriangle, CalendarDays, CheckCircle2, ChevronLeft, ChevronRight,
  Clock3, Eye, FileClock, FilterX, Fingerprint, Search,
  ShieldCheck, UserRound, Users, X, XCircle
} from 'lucide-react';
import './AuditLogManagement.css';

type AuditRow = {
  id:number; user_id:number|null; username:string; actor_name:string; role:string; action:string;
  module:string; entity_type:string; entity_id:string; details:string; severity:'info'|'success'|'warning'|'error';
  status_code:number|null; http_method:string; request_path:string; ip_address:string; user_agent:string;
  event_hash:string; created_at:string; metadata:Record<string,unknown>|null; verified:boolean;
};
type Option = { value?:string; action?:string; total:number|string };
type ResponseShape = {
  success:boolean; message?:string; data:AuditRow[];
  summary:{total:number;today:number;last_24h:number;failed:number;unique_users:number};
  meta:{page:number;per_page:number;total:number;total_pages:number};
  filters:{actions:Option[];roles:Option[];modules:Option[]};
};
type Props = { apiBase:string; notify:(message:string)=>void };

const EMPTY_SUMMARY = { total:0, today:0, last_24h:0, failed:0, unique_users:0 };
const ROLE_LABELS:Record<string,string> = { super_admin:'Quản lý tổng',cinema_admin:'Quản lý rạp',supervisor:'Giám sát',accounting:'Kế toán',marketing_manager:'Marketing',system:'Hệ thống',guest:'Khách' };
const MODULE_LABELS:Record<string,string> = { security:'Bảo mật & tài khoản',schedules:'Lịch chiếu',movies:'Phim & phân bổ',finance:'Tài chính',operations:'Vận hành & POS',system:'Hệ thống' };

function formatDateTime(value:string) { // Hàm xử lý nghiệp vụ: formatDateTime
  if (!value) return '—';
  const parsed = new Date(value.replace(' ', 'T') + '+07:00');
  if (Number.isNaN(parsed.getTime())) return value;
  return new Intl.DateTimeFormat('vi-VN',{day:'2-digit',month:'2-digit',year:'numeric',hour:'2-digit',minute:'2-digit',second:'2-digit',hour12:false}).format(parsed);
}

function actionLabel(value:string) { // Hàm xử lý nghiệp vụ: actionLabel
  return value.toLowerCase().split('_').map(word => word.charAt(0).toUpperCase()+word.slice(1)).join(' ');
}

function severityOf(row:AuditRow) { // Hàm xử lý nghiệp vụ: severityOf
  if (row.severity && row.severity !== 'info') return row.severity;
  if ((row.status_code || 0) >= 400 || row.action.includes('FAILED') || row.action.includes('DELETE')) return row.action.includes('DELETE') ? 'warning' : 'error';
  if (row.action.includes('SUCCESS') || row.action.includes('CREATE') || row.action.includes('APPROVE')) return 'success';
  return 'info';
}

export default function AuditLogManagement({apiBase}:Props) { // Hàm xử lý nghiệp vụ: AuditLogManagement
  const [rows,setRows] = useState<AuditRow[]>([]); // State lưu trạng thái "rows" hiển thị và cập nhật trên giao diện
  const [summary,setSummary] = useState(EMPTY_SUMMARY); // State lưu trạng thái "summary" hiển thị và cập nhật trên giao diện
  const [meta,setMeta] = useState({page:1,per_page:20,total:0,total_pages:1}); // State lưu trạng thái "meta" hiển thị và cập nhật trên giao diện
  const [options,setOptions] = useState<ResponseShape['filters']>({actions:[],roles:[],modules:[]}); // State lưu trạng thái "options" hiển thị và cập nhật trên giao diện
  const [query,setQuery] = useState(''); // State lưu trạng thái "query" hiển thị và cập nhật trên giao diện
  const [action,setAction] = useState(''); // State lưu trạng thái "action" hiển thị và cập nhật trên giao diện
  const [role,setRole] = useState(''); // State lưu trạng thái "role" hiển thị và cập nhật trên giao diện
  const [module,setModule] = useState(''); // State lưu trạng thái "module" hiển thị và cập nhật trên giao diện
  const [severity,setSeverity] = useState(''); // State lưu trạng thái "severity" hiển thị và cập nhật trên giao diện
  const [dateFrom,setDateFrom] = useState(''); // State lưu trạng thái "dateFrom" hiển thị và cập nhật trên giao diện
  const [dateTo,setDateTo] = useState(''); // State lưu trạng thái "dateTo" hiển thị và cập nhật trên giao diện
  const [page,setPage] = useState(1); // State lưu trạng thái "page" hiển thị và cập nhật trên giao diện
  const [loading,setLoading] = useState(true); // State lưu trạng thái "loading" hiển thị và cập nhật trên giao diện
  const [error,setError] = useState(''); // State lưu trạng thái "error" hiển thị và cập nhật trên giao diện
  const [selected,setSelected] = useState<AuditRow|null>(null); // State lưu trạng thái "selected" hiển thị và cập nhật trên giao diện
  const [refreshKey,setRefreshKey] = useState(0); // State lưu trạng thái "refreshKey" hiển thị và cập nhật trên giao diện

  const makeParams = (targetPage:number, perPage=20) => { // Hàm xử lý sự kiện / nghiệp vụ: makeParams
    const params = new URLSearchParams({action:'audit-log-workspace',page:String(targetPage),per_page:String(perPage)});
    if (query.trim()) params.set('q',query.trim());
    if (action) params.set('event_action',action);
    if (role) params.set('role',role);
    if (module) params.set('module',module);
    if (severity) params.set('severity',severity);
    if (dateFrom) params.set('date_from',dateFrom);
    if (dateTo) params.set('date_to',dateTo);
    return params;
  };

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    const controller = new AbortController();
    const timer = window.setTimeout(async () => {
      setLoading(true); setError('');
      try {
        const response = await fetch(`${apiBase}?${makeParams(page)}`,{credentials:'include',cache:'no-store',signal:controller.signal}); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
        const result:ResponseShape = await response.json();
        if (!response.ok || !result.success) throw new Error(result.message || 'Không thể tải nhật ký hệ thống.');
        setRows(result.data || []); setSummary(result.summary || EMPTY_SUMMARY); setMeta(result.meta); setOptions(result.filters || {actions:[],roles:[],modules:[]});
      } catch (caught) {
        if ((caught as Error).name !== 'AbortError') setError((caught as Error).message);
      } finally { if (!controller.signal.aborted) setLoading(false); }
    }, query ? 350 : 0);
    return () => { window.clearTimeout(timer); controller.abort(); };
  },[apiBase,page,query,action,role,module,severity,dateFrom,dateTo,refreshKey]);

  const hasFilters = Boolean(query || action || role || module || severity || dateFrom || dateTo);
  const visibleRange = useMemo(() => ({from:meta.total ? (meta.page-1)*meta.per_page+1 : 0,to:Math.min(meta.page*meta.per_page,meta.total)}),[meta]); // Tính toán và ghi nhớ (cache) dữ liệu "visibleRange" để tối ưu tốc độ render
  const setFilter = (setter:(value:string)=>void,value:string) => { setter(value); setPage(1); };
  const resetFilters = () => { setQuery('');setAction('');setRole('');setModule('');setSeverity('');setDateFrom('');setDateTo('');setPage(1); };

  return <section className="audit-workspace">
    <div className="audit-kpis">
      <article><span className="audit-kpi-icon blue"><FileClock/></span><div><small>Tổng bản ghi</small><strong>{summary.total.toLocaleString('vi-VN')}</strong><em>Toàn bộ lịch sử</em></div></article>
      <article><span className="audit-kpi-icon green"><Activity/></span><div><small>Hôm nay</small><strong>{summary.today.toLocaleString('vi-VN')}</strong><em>{summary.last_24h.toLocaleString('vi-VN')} trong 24 giờ</em></div></article>
      <article><span className="audit-kpi-icon violet"><Users/></span><div><small>Người dùng phát sinh</small><strong>{summary.unique_users.toLocaleString('vi-VN')}</strong><em>Tài khoản duy nhất</em></div></article>
      <article><span className="audit-kpi-icon red"><AlertTriangle/></span><div><small>Sự kiện cần chú ý</small><strong>{summary.failed.toLocaleString('vi-VN')}</strong><em>Lỗi hoặc bị từ chối</em></div></article>
    </div>

    <div className="audit-panel">
      <div className="audit-filter-primary">
        <label className="audit-search"><Search size={18}/><input value={query} onChange={event=>{setQuery(event.target.value);setPage(1)}} placeholder="Tìm người dùng, hành động, đối tượng, IP..."/><kbd>⌘ K</kbd></label>
        <div className="audit-date"><CalendarDays size={17}/><input type="date" value={dateFrom} max={dateTo||undefined} onChange={event=>setFilter(setDateFrom,event.target.value)}/><span>đến</span><input type="date" value={dateTo} min={dateFrom||undefined} onChange={event=>setFilter(setDateTo,event.target.value)}/></div>
      </div>
      <div className="audit-filter-secondary">
        <select value={action} onChange={event=>setFilter(setAction,event.target.value)}><option value="">Tất cả hành động</option>{options.actions.map(item=><option key={item.action} value={item.action}>{actionLabel(item.action||'')} ({item.total})</option>)}</select>
        <select value={role} onChange={event=>setFilter(setRole,event.target.value)}><option value="">Tất cả vai trò</option>{options.roles.map(item=><option key={item.value} value={item.value}>{ROLE_LABELS[item.value||'']||item.value} ({item.total})</option>)}</select>
        <select value={module} onChange={event=>setFilter(setModule,event.target.value)}><option value="">Tất cả phân hệ</option>{options.modules.map(item=><option key={item.value} value={item.value}>{MODULE_LABELS[item.value||'']||item.value} ({item.total})</option>)}</select>
        <select value={severity} onChange={event=>setFilter(setSeverity,event.target.value)}><option value="">Tất cả mức độ</option><option value="success">Thành công</option><option value="info">Thông tin</option><option value="warning">Cảnh báo</option><option value="error">Lỗi</option></select>
        {hasFilters&&<button className="audit-clear" onClick={resetFilters}><FilterX size={15}/> Xóa bộ lọc</button>}
      </div>

      {error&&<div className="audit-error"><XCircle size={18}/><span>{error}</span><button onClick={()=>setRefreshKey(key=>key+1)}>Thử lại</button></div>}
      <div className="audit-table-wrap">
        <table className="audit-table">
          <thead><tr><th>Thời gian</th><th>Người thực hiện</th><th>Hành động</th><th>Phân hệ / Đối tượng</th><th>Địa chỉ IP</th><th>Mức độ</th><th aria-label="Chi tiết"/></tr></thead>
          <tbody>
            {loading&&Array.from({length:6}).map((_,index)=><tr className="audit-skeleton" key={index}><td colSpan={7}><span/></td></tr>)}
            {!loading&&!rows.length&&<tr><td colSpan={7}><div className="audit-empty"><FileClock size={34}/><strong>Chưa có bản ghi phù hợp</strong><span>Hãy thay đổi điều kiện lọc hoặc chọn khoảng thời gian khác.</span>{hasFilters&&<button onClick={resetFilters}>Xóa bộ lọc</button>}</div></td></tr>}
            {!loading&&rows.map(row=>{const tone=severityOf(row);return <tr key={row.id}>
              <td><div className="audit-time"><strong>{formatDateTime(row.created_at).split(' ')[1]||''}</strong><span>{formatDateTime(row.created_at).split(' ')[0]}</span></div></td>
              <td><div className="audit-actor"><span className={`audit-avatar ${row.role}`}><UserRound size={16}/></span><div><strong>{row.actor_name||row.username}</strong><small>@{row.username} · {ROLE_LABELS[row.role]||row.role}</small></div></div></td>
              <td><span className={`audit-action ${tone}`}>{actionLabel(row.action)}</span><small className="audit-code">{row.action}</small></td>
              <td><div className="audit-target"><strong>{MODULE_LABELS[row.module]||row.module||'Hệ thống'}</strong><span>{[row.entity_type,row.entity_id].filter(Boolean).join(' #')||row.details||'TMS System'}</span></div></td>
              <td><code className="audit-ip">{row.ip_address||'—'}</code></td>
              <td><span className={`audit-severity ${tone}`}>{tone==='success'?<CheckCircle2/>:tone==='error'?<XCircle/>:tone==='warning'?<AlertTriangle/>:<Activity/>}{tone==='success'?'Thành công':tone==='error'?'Lỗi':tone==='warning'?'Cảnh báo':'Thông tin'}</span></td>
              <td><button className="audit-view" onClick={()=>setSelected(row)} aria-label={`Xem chi tiết nhật ký ${row.id}`}><Eye size={17}/></button></td>
            </tr>})}
          </tbody>
        </table>
      </div>
      <footer className="audit-pagination"><span>Hiển thị <strong>{visibleRange.from}–{visibleRange.to}</strong> trong <strong>{meta.total.toLocaleString('vi-VN')}</strong> bản ghi</span><div><button disabled={page<=1||loading} onClick={()=>setPage(value=>Math.max(1,value-1))}><ChevronLeft size={17}/></button><span>Trang <strong>{meta.page}</strong> / {meta.total_pages}</span><button disabled={page>=meta.total_pages||loading} onClick={()=>setPage(value=>value+1)}><ChevronRight size={17}/></button></div></footer>
    </div>

    {selected&&<div className="audit-modal-backdrop" onMouseDown={event=>{if(event.target===event.currentTarget)setSelected(null)}}>
      <aside className="audit-detail" role="dialog" aria-modal="true" aria-labelledby="audit-detail-title">
        <header><div><span><Fingerprint size={18}/></span><div><small>BẢN GHI #{selected.id}</small><h3 id="audit-detail-title">Chi tiết sự kiện</h3></div></div><button onClick={()=>setSelected(null)} aria-label="Đóng"><X/></button></header>
        <div className="audit-detail-status"><span className={`audit-severity ${severityOf(selected)}`}>{severityOf(selected)==='success'?<CheckCircle2/>:severityOf(selected)==='error'?<XCircle/>:severityOf(selected)==='warning'?<AlertTriangle/>:<Activity/>}{actionLabel(selected.action)}</span>{selected.verified&&<span className="audit-verified"><ShieldCheck size={15}/> Đã gắn mã kiểm chứng</span>}</div>
        <dl>
          <div><dt>Thời gian</dt><dd><Clock3 size={15}/>{formatDateTime(selected.created_at)}</dd></div>
          <div><dt>Người thực hiện</dt><dd>{selected.actor_name} <small>@{selected.username}</small></dd></div>
          <div><dt>Vai trò</dt><dd>{ROLE_LABELS[selected.role]||selected.role}</dd></div>
          <div><dt>Phân hệ</dt><dd>{MODULE_LABELS[selected.module]||selected.module}</dd></div>
          <div><dt>Đối tượng</dt><dd>{[selected.entity_type,selected.entity_id].filter(Boolean).join(' #')||'TMS System'}</dd></div>
          <div><dt>HTTP / trạng thái</dt><dd>{selected.http_method||'—'} · {selected.status_code||'—'}</dd></div>
          <div><dt>Địa chỉ IP</dt><dd><code>{selected.ip_address||'—'}</code></dd></div>
        </dl>
        <section><h4>Nội dung thay đổi</h4><p>{selected.details||'Không có mô tả bổ sung.'}</p></section>
        {selected.metadata&&<section><h4>Dữ liệu ngữ cảnh</h4><pre>{JSON.stringify(selected.metadata,null,2)}</pre></section>}
        {selected.request_path&&<section><h4>Yêu cầu hệ thống</h4><code className="audit-path">{selected.request_path}</code></section>}
        <footer><button onClick={()=>setSelected(null)}>Đóng chi tiết</button></footer>
      </aside>
    </div>}
  </section>;
}
