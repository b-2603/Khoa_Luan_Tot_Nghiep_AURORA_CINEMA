/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/lib/posSessionReportPdf.ts
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend TypeScript (Logic/Service)
 * - Bảng CSDL liên quan: payments
 * - Dịch vụ / Thư viện tích hợp: Cổng thanh toán VNPAY (HMAC)
 */
import type { Content, TableCell, TDocumentDefinitions } from 'pdfmake/interfaces'; // Nạp module/thành phần từ pdfmake/interfaces

type ReportGroup = { label:string; quantity:number; revenue:number; items:Array<{code:string;name:string;quantity:number;unit_price:number;revenue:number}> };
export type PosSessionReportPdfData = {
  shift:{id:number;full_name:string;employee_code?:string;theater_name?:string;counter:string;opened_at:string;closed_at?:string|null;status:string};
  summary:{order_count:number;gross_revenue:number;promotion_discount:number;total_revenue:number;total_quantity:number};
  groups:Record<string,ReportGroup>;
  promotion:{order_count:number;discount_amount:number};
  payments:Array<{method:string;order_count:number;revenue:number}>;
  orders:Array<{order_code:string;created_at:string;item_summary?:string;item_quantity:number;payment_method:string;discount_amount:number;total_amount:number}>;
  reconciliation:{initial_cash:number;cash_revenue:number;expected_cash:number;cash_at_close:number|null;cash_difference:number|null};
  generated_at:string;
};

const NAVY='#0d1b2e',BLUE='#245fa8',GOLD='#f0bd43',TEXT='#263a52',MUTED='#718398',BORDER='#dbe4ee',PALE='#f5f8fc',GREEN='#167158';
const money=(value:number|null|undefined)=>`${new Intl.NumberFormat('vi-VN').format(Number(value)||0)} đ`;
const dateTime=(value:string|null|undefined)=>{if(!value)return 'Chưa kết phiên';const normalized=value.includes('T')?value:value.replace(' ','T');const parsed=new Date(normalized);return Number.isNaN(parsed.getTime())?value:new Intl.DateTimeFormat('vi-VN',{hour:'2-digit',minute:'2-digit',day:'2-digit',month:'2-digit',year:'numeric',hour12:false}).format(parsed);};
const paymentLabel=(value:string)=>({CASH:'Tiền mặt',CARD:'Thẻ ngân hàng',TRANSFER:'Chuyển khoản',QR_VNPAY:'VNPAY QR'}[value]||value||'—');
const safeFile=(value:string)=>value.replace(/[^A-Za-z0-9_-]+/g,'-').replace(/^-+|-+$/g,'')||'session';
const headCell=(text:string,alignment:'left'|'right'|'center'='left'):TableCell=>({text,color:'#fff',fillColor:BLUE,bold:true,fontSize:7.5,alignment,margin:[5,5,5,5]});
const bodyCell=(text:string,alignment:'left'|'right'|'center'='left',bold=false):TableCell=>({text,color:TEXT,fontSize:8,alignment,bold,margin:[5,4,5,4]});
const emptyRow=(columns:number,message:string):TableCell[]=>[
  {text:message,colSpan:columns,alignment:'center',color:MUTED,fontSize:8,margin:[5,9,5,9]},
  ...Array.from({length:Math.max(0,columns-1)},()=>({text:''} as TableCell)),
];
const sectionTitle=(title:string,note:string):Content=>({columns:[{text:title,color:NAVY,fontSize:12,bold:true},{text:note,color:MUTED,fontSize:7.5,alignment:'right',margin:[0,3,0,0]}],margin:[0,10,0,5]});
const metric=(label:string,value:string,note:string,color=TEXT):TableCell=>({stack:[{text:label.toUpperCase(),color:MUTED,fontSize:7,bold:true,characterSpacing:.5},{text:value,color,fontSize:15,bold:true,margin:[0,5,0,2]},{text:note,color:MUTED,fontSize:7.5}],fillColor:'#fff',margin:[9,8,9,8]});

export function buildPosSessionReportDocument(report:PosSessionReportPdfData):TDocumentDefinitions{ // Hàm xử lý nghiệp vụ: buildPosSessionReportDocument
  const groups=Object.values(report.groups||{});
  const detailRows:TableCell[][]=[];
  groups.forEach(group=>group.items.forEach(item=>detailRows.push([
    bodyCell(group.label),bodyCell(`${item.name}\n${item.code}`),bodyCell(String(item.quantity),'right'),bodyCell(money(item.unit_price),'right'),bodyCell(money(item.revenue),'right',true)
  ])));
  const orderRows:TableCell[][]=report.orders.map(order=>[
    bodyCell(`${order.order_code}\n${dateTime(order.created_at)}`),bodyCell(order.item_summary||'—'),bodyCell(String(order.item_quantity),'right'),
    bodyCell(paymentLabel(order.payment_method)),bodyCell(money(order.discount_amount),'right'),bodyCell(money(order.total_amount),'right',true)
  ]);
  const paymentRows:TableCell[][]=report.payments.map(payment=>[bodyCell(paymentLabel(payment.method)),bodyCell(String(payment.order_count),'right'),bodyCell(money(payment.revenue),'right',true)]);
  const groupCards:TableCell[]=groups.map(group=>metric(group.label,String(group.quantity),money(group.revenue),BLUE));
  const content:Content[]=[
    {table:{widths:['*',155],body:[[
      {stack:[{text:'AURORA CINEMA',color:GOLD,fontSize:9,bold:true,characterSpacing:1.5},{text:'BÁO CÁO DOANH THU PHIÊN',color:'#fff',fontSize:20,bold:true,margin:[0,6,0,4]},{text:'Đối soát bán hàng, thanh toán và tiền mặt cuối phiên',color:'#c8d8e9',fontSize:8}],fillColor:NAVY,margin:[16,12,12,12]},
      {stack:[{text:`PS-${String(report.shift.id).padStart(5,'0')}`,color:GOLD,fontSize:13,bold:true,alignment:'right'},{text:`Lập lúc ${dateTime(report.generated_at)}`,color:'#d2e0ee',fontSize:7.5,alignment:'right',margin:[0,8,0,0]},{text:'NGUỒN: AURORA_DB',color:'#a9bfd4',fontSize:7,bold:true,alignment:'right',margin:[0,5,0,0]}],fillColor:BLUE,margin:[12,14,12,12]}
    ]]},layout:'noBorders',margin:[0,0,0,9]},
    {table:{widths:['*','*','*','*'],body:[[
      metric('Nhân viên',report.shift.full_name,report.shift.employee_code||'Nhân viên POS'),
      metric('Rạp / quầy',`${report.shift.theater_name||'Aurora Cinema'} · ${report.shift.counter}`,'Điểm bán được cấp quyền'),
      metric('Mở phiên',dateTime(report.shift.opened_at),'Thời gian hệ thống'),
      metric('Đóng phiên',dateTime(report.shift.closed_at),report.shift.status==='closed'?'Phiên đã hoàn tất':'Phiên đang hoạt động')
    ]]},layout:{hLineColor:()=>BORDER,vLineColor:()=>BORDER,hLineWidth:()=>.7,vLineWidth:()=>.7},margin:[0,0,0,8]},
    {table:{widths:['*','*','*','*'],body:[[
      metric('Doanh thu gộp',money(report.summary.gross_revenue),`${report.summary.total_quantity} sản phẩm`,BLUE),
      metric('Giảm giá / CTKM',money(report.summary.promotion_discount),`${report.promotion.order_count} đơn áp dụng`,'#b47712'),
      metric('Doanh thu thuần',money(report.summary.total_revenue),`${report.summary.order_count} đơn đã thanh toán`,GREEN),
      metric('Chênh lệch quỹ',report.reconciliation.cash_difference===null?'Chưa chốt':money(report.reconciliation.cash_difference),`Dự kiến ${money(report.reconciliation.expected_cash)}`,report.reconciliation.cash_difference===0?GREEN:TEXT)
    ]]},layout:{hLineColor:()=>BORDER,vLineColor:()=>BORDER,hLineWidth:()=>.7,vLineWidth:()=>.7}},
    sectionTitle('1. Doanh thu theo nhóm hàng','Số lượng và giá trị bán thực tế'),
    {table:{widths:groupCards.map(()=>'*'),body:[groupCards]},layout:{hLineColor:()=>BORDER,vLineColor:()=>BORDER,hLineWidth:()=>.6,vLineWidth:()=>.6}},
    sectionTitle('2. Chi tiết vé, combo, F&B và hàng hóa',`${detailRows.length} dòng sản phẩm`),
    {table:{headerRows:1,widths:[78,'*',42,75,78],body:[[headCell('Nhóm'),headCell('Sản phẩm / mã'),headCell('SL','right'),headCell('Đơn giá','right'),headCell('Thành tiền','right')],...(detailRows.length?detailRows:[emptyRow(5,'Chưa phát sinh chi tiết bán hàng.')])]},layout:{hLineColor:()=>BORDER,vLineColor:()=>BORDER,hLineWidth:()=>.5,vLineWidth:()=>.5},margin:[0,0,0,2]},
    {columns:[
      {width:'*',stack:[sectionTitle('3. Phương thức thanh toán','Doanh thu đã thu'),{table:{headerRows:1,widths:['*',45,90],body:[[headCell('Phương thức'),headCell('Số đơn','right'),headCell('Doanh thu','right')],...(paymentRows.length?paymentRows:[emptyRow(3,'Chưa có thanh toán.')])]},layout:{hLineColor:()=>BORDER,vLineColor:()=>BORDER,hLineWidth:()=>.5,vLineWidth:()=>.5}}]},
      {width:18,text:''},
      {width:'*',stack:[sectionTitle('4. Đối soát phiên','Kiểm đếm quỹ'),{table:{widths:['*',100],body:[
        [bodyCell('Tiền đầu phiên'),bodyCell(money(report.reconciliation.initial_cash),'right',true)],
        [bodyCell('Thu tiền mặt'),bodyCell(money(report.reconciliation.cash_revenue),'right',true)],
        [bodyCell('Quỹ dự kiến'),bodyCell(money(report.reconciliation.expected_cash),'right',true)],
        [bodyCell('Tiền thực tế'),bodyCell(report.reconciliation.cash_at_close===null?'Chưa chốt':money(report.reconciliation.cash_at_close),'right',true)],
        [bodyCell('Chênh lệch'),bodyCell(report.reconciliation.cash_difference===null?'—':money(report.reconciliation.cash_difference),'right',true)]
      ]},layout:{hLineColor:()=>BORDER,vLineColor:()=>BORDER,hLineWidth:()=>.5,vLineWidth:()=>.5}}]}
    ],columnGap:0},
    sectionTitle('5. Danh sách đơn hàng',`${report.orders.length} đơn gần nhất trong phiên`),
    {table:{headerRows:1,widths:[100,'*',35,72,65,75],body:[[headCell('Mã đơn / thời gian'),headCell('Nội dung bán'),headCell('SL','right'),headCell('Thanh toán'),headCell('Giảm giá','right'),headCell('Tổng tiền','right')],...(orderRows.length?orderRows:[emptyRow(6,'Chưa phát sinh đơn hàng.')])]},layout:{hLineColor:()=>BORDER,vLineColor:()=>BORDER,hLineWidth:()=>.5,vLineWidth:()=>.5}},
    {text:'Báo cáo được tổng hợp trực tiếp từ đơn hàng và chi tiết đơn đã thanh toán thuộc phiên trong aurora_db.',color:MUTED,fontSize:7.5,margin:[0,10,0,0]}
  ];
  return {pageSize:'A4',pageOrientation:'landscape',pageMargins:[28,26,28,30],info:{title:`Báo cáo phiên PS-${String(report.shift.id).padStart(5,'0')}`,author:'Aurora Cinema',subject:'Báo cáo doanh thu phiên bán hàng',keywords:'Aurora Cinema, POS, session report, aurora_db'},content,defaultStyle:{font:'Roboto',color:TEXT,fontSize:8},background:()=>({canvas:[{type:'rect',x:0,y:0,w:842,h:595,color:'#fff'}]}),footer:(page,pages)=>({columns:[{text:'Aurora Cinema • Theater Management System',color:MUTED,fontSize:7},{text:`Trang ${page}/${pages}`,alignment:'right',color:MUTED,fontSize:7}],margin:[28,8,28,0]}),styles:{}};
}

export async function downloadPosSessionReportPdf(report:PosSessionReportPdfData){ // Hàm xử lý nghiệp vụ: downloadPosSessionReportPdf
  const [{default:pdfMake},{default:pdfFonts}]=await Promise.all([import('pdfmake/build/pdfmake'),import('pdfmake/build/vfs_fonts')]);
  pdfMake.addVirtualFileSystem(pdfFonts);
  const blob=await pdfMake.createPdf(buildPosSessionReportDocument(report)).getBlob();
  const fileName=`Aurora-Bao-cao-phien-${safeFile(`PS-${String(report.shift.id).padStart(5,'0')}`)}.pdf`;
  const url=URL.createObjectURL(blob);const anchor=document.createElement('a');anchor.href=url;anchor.download=fileName;anchor.rel='noopener';document.body.appendChild(anchor);anchor.click();anchor.remove();window.setTimeout(()=>URL.revokeObjectURL(url),30000);
  return fileName;
}
