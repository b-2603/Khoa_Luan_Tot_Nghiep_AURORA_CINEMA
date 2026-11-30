import { useState } from 'react';
import { ClipboardCheck, Gift, TicketPercent } from 'lucide-react';
import { PromotionApprovalWorkspace } from './PromotionWorkspace';
import VoucherPlanWorkspace from './VoucherPlanWorkspace';
import './PromotionApprovalCenter.css';

type ConfirmAction=(message:string,action:()=>void|Promise<void>,actionLabel?:string,title?:string)=>void;
export default function PromotionApprovalCenter({apiBase,notify,requestConfirm}:{apiBase:string;notify:(message:string)=>void;requestConfirm:ConfirmAction}){
  const [tab,setTab]=useState<'promotions'|'vouchers'>('promotions');
  return <div className="approval-center"><section className="approval-center-head"><div><span><ClipboardCheck/></span><div><small>TRUNG TÂM KẾ HOẠCH · ADMIN TỔNG</small><h2>Phê duyệt ưu đãi Marketing</h2><p>Kiểm soát chương trình khuyến mãi và kế hoạch voucher trong cùng một quy trình quản trị.</p></div></div><nav><button className={tab==='promotions'?'active':''} onClick={()=>setTab('promotions')}><TicketPercent/><span><b>Chương trình khuyến mãi</b><small>Hồ sơ CTKM tổng thể</small></span></button><button className={tab==='vouchers'?'active':''} onClick={()=>setTab('vouchers')}><Gift/><span><b>Kế hoạch voucher</b><small>Bước duyệt voucher chuyên biệt</small></span></button></nav></section>{tab==='promotions'?<PromotionApprovalWorkspace apiBase={apiBase} notify={notify} requestConfirm={requestConfirm}/>:<VoucherPlanWorkspace apiBase={apiBase} notify={notify} requestConfirm={requestConfirm} mode="admin"/>}</div>;
}
