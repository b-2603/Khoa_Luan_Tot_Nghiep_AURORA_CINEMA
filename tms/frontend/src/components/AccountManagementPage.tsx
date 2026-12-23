/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/AccountManagementPage.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: OAuth 2.0 (Google/Facebook)
 */
import { useMemo, useState } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { Activity, Building2, CheckCircle2, Edit3, ExternalLink, IdCard, KeyRound, LockKeyhole, Monitor, Plus, RefreshCw, Search, Trash2, UserRound, Users, X } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import './AccountManagementPage.css';

export type IdentitySystem = 'tms' | 'pos' | 'ems' | 'customer';
export type IdentityAccount = {
  account_key:string; id:number; system:IdentitySystem; system_label:string; full_name:string; username:string;
  email?:string; phone?:string; role:string; role_label:string; status:string; scope_name:string; scope_type:string;
  last_login?:string|null; created_at?:string; theater_id?:number; membership_level?:string; points?:number;
  booking_count?:number; total_spent?:number; oauth_providers?:string; employee_code?:string; open_shift_id?:number;
  shift_status?:string; department?:string; join_date?:string; performance_score?:number;
  manageable?:number; management_policy?:'tms_rbac'|'ems_manager'|'read_only';
};
export type IdentitySystemSummary = { label:string; total:number; active:number; restricted:number; role_count:number };
export type IdentitySummary = { total:number; active:number; restricted:number; system_count:number; role_count:number; open_pos_shifts:number };
type Props = { accounts:IdentityAccount[]; systems:Record<IdentitySystem,IdentitySystemSummary>; summary:IdentitySummary; loading:boolean;
  formatLastLogin:(value?:string|null)=>string; onRefresh:()=>void; onCreateInternal:()=>void;
  onEditInternal:(user:IdentityAccount)=>void; onDeleteInternal:(user:IdentityAccount)=>void; onToggleStatus:(user:IdentityAccount)=>void;
  onViewCustomer?:(user:IdentityAccount)=>void };

const SYSTEMS:Record<IdentitySystem,{title:string;subtitle:string;color:string;icon:typeof Building2}> = {
  tms:{title:'TMS',subtitle:'Quản trị & vận hành rạp',color:'#2563eb',icon:Building2},
  pos:{title:'POS',subtitle:'Thu ngân & điểm bán',color:'#059669',icon:Monitor},
  ems:{title:'EMS',subtitle:'Nhân sự & phòng ban',color:'#d97706',icon:IdCard},
  customer:{title:'Customer',subtitle:'Thành viên & CRM',color:'#7c3aed',icon:UserRound},
};
const money=(value?:number)=>`${Number(value||0).toLocaleString('vi-VN')} ₫`;
const initials=(name:string)=>name.trim().split(/\s+/).slice(-2).map(v=>v[0]).join('').toUpperCase()||'AU';
const statusLabel=(value:string)=>value==='active'?'Đang hoạt động':value==='leave'?'Đang nghỉ phép':value==='locked'?'Tạm khóa':'Ngừng hoạt động';

export default function AccountManagementPage({accounts,systems,summary,loading,formatLastLogin,onRefresh,onCreateInternal,onEditInternal,onDeleteInternal,onToggleStatus,onViewCustomer}:Props){ // Hàm xử lý nghiệp vụ: AccountManagementPage
  const [system,setSystem]=useState<'all'|IdentitySystem>('all'); // State lưu trạng thái "system" hiển thị và cập nhật trên giao diện
  const [query,setQuery]=useState(''); const [role,setRole]=useState('all'); const [access,setAccess]=useState<'all'|'active'|'restricted'>('all'); // State lưu trạng thái "query" hiển thị và cập nhật trên giao diện
  const [selected,setSelected]=useState<IdentityAccount|null>(null); // State lưu trạng thái "selected" hiển thị và cập nhật trên giao diện
  const roles=useMemo(()=>{const map=new Map<string,string>();accounts.filter(a=>system==='all'||a.system===system).forEach(a=>map.set(`${a.system}:${a.role}`,`${a.role_label} · ${a.system_label}`));return [...map.entries()].sort((a,b)=>a[1].localeCompare(b[1],'vi'));},[accounts,system]); // Tính toán và ghi nhớ (cache) dữ liệu "roles" để tối ưu tốc độ render
  const rows=useMemo(()=>{const key=query.trim().toLocaleLowerCase('vi');return accounts.filter(a=>{const text=`${a.full_name} ${a.username} ${a.email||''} ${a.phone||''} ${a.employee_code||''} ${a.scope_name||''}`.toLocaleLowerCase('vi');return(system==='all'||a.system===system)&&(!key||text.includes(key))&&(role==='all'||`${a.system}:${a.role}`===role)&&(access==='all'||(access==='active'?a.status==='active':a.status!=='active'));});},[accounts,system,query,role,access]); // Tính toán và ghi nhớ (cache) dữ liệu "rows" để tối ưu tốc độ render
  const chooseSystem=(value:'all'|IdentitySystem)=>{setSystem(value);setRole('all');};
  return <div className="identity-center">
    <section className="identity-kpis">
      <article><span><Users/></span><div><small>Tổng danh tính</small><b>{summary.total}</b><em>4 phân hệ nghiệp vụ</em></div></article>
      <article><span className="green"><CheckCircle2/></span><div><small>Được phép truy cập</small><b>{summary.active}</b><em>{summary.total?Math.round(summary.active/summary.total*100):0}% tổng tài khoản</em></div></article>
      <article><span className="red"><LockKeyhole/></span><div><small>Đang hạn chế</small><b>{summary.restricted}</b><em>Khóa, nghỉ hoặc ngừng</em></div></article>
      <article><span className="violet"><KeyRound/></span><div><small>Vai trò phân biệt</small><b>{summary.role_count}</b><em>{summary.open_pos_shifts} phiên POS đang mở</em></div></article>
    </section>
    <section className="identity-systems">{(Object.keys(SYSTEMS) as IdentitySystem[]).map(key=>{const cfg=SYSTEMS[key],Icon=cfg.icon,stats=systems[key];return <button key={key} className={system===key?'active':''} style={{'--system-color':cfg.color} as React.CSSProperties} onClick={()=>chooseSystem(system===key?'all':key)}><span><Icon size={20}/></span><div><strong>{cfg.title}</strong><small>{cfg.subtitle}</small></div><aside><b>{stats?.total||0}</b><small>{stats?.active||0} hoạt động · {stats?.role_count||0} vai trò</small></aside></button>;})}</section>
    <section className="identity-directory">
      <header><div><span>DANH BẠ HỢP NHẤT</span><h3>{system==='all'?'Tất cả tài khoản':`Tài khoản ${SYSTEMS[system].title}`}</h3><p>{system==='pos'||system==='customer'?'Chế độ chỉ xem · quyền tài khoản được cố định tại hệ thống nguồn':'Quản trị tài khoản TMS và Quản lý nhân sự EMS'}</p></div><aside className="identity-directory-head-actions"><button onClick={onRefresh} disabled={loading}><RefreshCw size={15}/>Làm mới</button><button className="primary" onClick={onCreateInternal}><Plus size={15}/>Tạo tài khoản quản trị</button></aside></header>
      <div className="identity-filters"><label><Search size={16}/><input value={query} onChange={e=>setQuery(e.target.value)} placeholder="Tìm tên, username, email, SĐT, mã nhân viên..."/></label><select value={system} onChange={e=>chooseSystem(e.target.value as 'all'|IdentitySystem)}><option value="all">Tất cả hệ thống</option>{(Object.keys(SYSTEMS) as IdentitySystem[]).map(key=><option key={key} value={key}>{SYSTEMS[key].title}</option>)}</select><select value={role} onChange={e=>setRole(e.target.value)}><option value="all">Tất cả vai trò</option>{roles.map(([value,label])=><option key={value} value={value}>{label}</option>)}</select><select value={access} onChange={e=>setAccess(e.target.value as typeof access)}><option value="all">Mọi trạng thái</option><option value="active">Đang hoạt động</option><option value="restricted">Đang hạn chế</option></select>{(query||system!=='all'||role!=='all'||access!=='all')&&<button className="clear" onClick={()=>{setQuery('');setSystem('all');setRole('all');setAccess('all');}}>Xóa lọc</button>}</div>
      {loading?<div className="identity-loading"><i/><i/><i/><i/></div>:rows.length?<div className="identity-table-wrap"><table><thead><tr><th>Tài khoản</th><th>Hệ thống</th><th>Vai trò</th><th>Phạm vi</th><th>Hoạt động gần nhất</th><th>Trạng thái</th><th>Quản trị</th></tr></thead><tbody>{rows.map(a=>{const cfg=SYSTEMS[a.system],Icon=cfg.icon,canManage=Number(a.manageable)===1;return <tr key={a.account_key} className={canManage?'managed':'read-only'}><td><div className="identity-person"><span style={{background:`${cfg.color}14`,color:cfg.color}}>{initials(a.full_name)}</span><div><b>{a.full_name}</b><small>{a.employee_code||`@${a.username}`} · {a.email||'Chưa có email'}</small></div></div></td><td><span className={`identity-system-badge ${a.system}`}><Icon size={13}/>{cfg.title}</span></td><td><b className="identity-value">{a.role_label}</b><small className="identity-sub">{a.role}</small></td><td><b className="identity-value">{a.scope_name||'Chưa phân phạm vi'}</b><small className="identity-sub">{a.scope_type}</small></td><td>{a.open_shift_id?<><b className="identity-shift">PS-{String(a.open_shift_id).padStart(5,'0')}</b><small className="identity-sub">{a.shift_status==='paused'?'Đang tạm nghỉ':'Đang bán hàng'}</small></>:<><b className="identity-value">{formatLastLogin(a.last_login)}</b><small className="identity-sub">Đăng nhập gần nhất</small></>}</td><td><span className={`identity-status ${a.status}`}>{statusLabel(a.status)}</span></td><td><div className="identity-actions"><button title={a.system==='customer'?'Xem hồ sơ, hóa đơn & vé':'Xem hồ sơ'} onClick={()=>a.system==='customer'&&onViewCustomer?onViewCustomer(a):setSelected(a)}><ExternalLink size={14}/></button>{canManage&&<><button title="Chỉnh sửa tài khoản và vai trò" onClick={()=>onEditInternal(a)}><Edit3 size={14}/></button><button title={a.status==='active'?'Hạn chế truy cập':'Khôi phục truy cập'} onClick={()=>onToggleStatus(a)}>{a.status==='active'?<LockKeyhole size={14}/>:<CheckCircle2 size={14}/>}</button>{a.system==='tms'&&<button className="danger" title="Xóa tài khoản TMS" onClick={()=>onDeleteInternal(a)}><Trash2 size={14}/></button>}</>}{!canManage&&<span className="identity-fixed"><LockKeyhole size={11}/>Cố định</span>}</div></td></tr>;})}</tbody></table></div>:<div className="identity-empty"><Search size={28}/><b>Không có tài khoản phù hợp</b><span>Thử đổi từ khóa hoặc bỏ bớt điều kiện lọc.</span></div>}
    </section>
    {selected&&<IdentityDetail account={selected} formatLastLogin={formatLastLogin} onClose={()=>setSelected(null)} onToggle={()=>onToggleStatus(selected)}/>}
  </div>;
}

function IdentityDetail({account,formatLastLogin,onClose,onToggle}:{account:IdentityAccount;formatLastLogin:Props['formatLastLogin'];onClose:()=>void;onToggle:()=>void}){ // Hàm xử lý nghiệp vụ: IdentityDetail
  const cfg=SYSTEMS[account.system],Icon=cfg.icon;
  const extra=account.system==='customer'?[['Hạng thành viên',account.membership_level||'STANDARD'],['Điểm thưởng',Number(account.points||0).toLocaleString('vi-VN')],['Lượt đặt vé',String(account.booking_count||0)],['Tổng chi tiêu',money(account.total_spent)],['Kênh đăng nhập',account.oauth_providers||'Email & mật khẩu']]:account.system==='pos'?[['Mã nhân viên',account.employee_code||'—'],['Phiên hiện tại',account.open_shift_id?`PS-${String(account.open_shift_id).padStart(5,'0')} · ${account.shift_status}`:'Không có phiên mở']]:account.system==='ems'?[['Mã nhân sự',account.employee_code||'—'],['Phòng ban',account.department||'Chưa phân phòng'],['Ngày tham gia',account.join_date||'—'],['Điểm hiệu suất',String(account.performance_score||0)]]:[['Username',`@${account.username}`],['Phạm vi RBAC',account.scope_name||'Toàn hệ thống']];
  const canManage=Number(account.manageable)===1;
  return <div className="identity-drawer-backdrop" onMouseDown={e=>{if(e.currentTarget===e.target)onClose();}}><aside className="identity-drawer"><button className="identity-drawer-close" onClick={onClose}><X size={18}/></button><header style={{'--system-color':cfg.color} as React.CSSProperties}><span><Icon size={24}/></span><small>HỒ SƠ {cfg.title.toUpperCase()}</small><h2>{account.full_name}</h2><p>{account.email||`@${account.username}`}</p></header><section><h3>Định danh & quyền truy cập</h3><dl><div><dt>Hệ thống nguồn</dt><dd>{cfg.title} · {account.scope_type}</dd></div><div><dt>Vai trò</dt><dd>{account.role_label}</dd></div><div><dt>Trạng thái</dt><dd className={account.status==='active'?'ok':'warning'}>{statusLabel(account.status)}</dd></div><div><dt>Phạm vi</dt><dd>{account.scope_name||'Chưa phân phạm vi'}</dd></div><div><dt>Điện thoại</dt><dd>{account.phone||'Chưa cập nhật'}</dd></div><div><dt>Đăng nhập cuối</dt><dd>{formatLastLogin(account.last_login)}</dd></div></dl></section><section><h3>Thông tin theo phân hệ</h3><dl>{extra.map(([label,value])=><div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}</dl></section><footer><div><Activity size={15}/><span>{canManage?'Mọi thay đổi được ghi vào Audit Log.':'Hồ sơ chỉ đọc · quyền được cố định tại hệ thống nguồn.'}</span></div>{canManage&&<button onClick={onToggle}>{account.status==='active'?<><LockKeyhole size={15}/>Hạn chế truy cập</>:<><CheckCircle2 size={15}/>Khôi phục truy cập</>}</button>}</footer></aside></div>;
}
