/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/CinemaCreateModal.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: theaters
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { useEffect, useMemo, useState, type FormEvent, type ReactNode } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { Building2, Clock3, Mail, MapPin, Phone, Save, X } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import './CinemaCreateModal.css';

export type CinemaCreateResult = { id: number; theater_code: string; name: string; status: string };
type AddressOption = { code?: string; name: string; full_name?: string };
type FieldErrors = Record<string, string>;
type Props = {
  open: boolean;
  apiBase: string;
  onClose: () => void;
  onCreated: (theater: CinemaCreateResult, message: string) => void;
};

const EMPTY_FORM = {
  theater_code: 'AUR-', name: '', address: '', ward: '', district: '', city: '', province_code: '', district_code: '',
  phone: '', email: '', timezone: 'Asia/Ho_Chi_Minh', opening_time: '08:00', closing_time: '23:30',
  latitude: '', longitude: '', description: '', status: 'inactive',
};

export default function CinemaCreateModal({ open, apiBase, onClose, onCreated }: Props) { // Hàm xử lý nghiệp vụ: CinemaCreateModal
  const [form, setForm] = useState(EMPTY_FORM); // State lưu trạng thái "form" hiển thị và cập nhật trên giao diện
  const [errors, setErrors] = useState<FieldErrors>({});
  const [message, setMessage] = useState(''); // State lưu trạng thái "message" hiển thị và cập nhật trên giao diện
  const [saving, setSaving] = useState(false); // State lưu trạng thái "saving" hiển thị và cập nhật trên giao diện
  const [provinces, setProvinces] = useState<AddressOption[]>([]); // State lưu trạng thái "provinces" hiển thị và cập nhật trên giao diện
  const [districts, setDistricts] = useState<AddressOption[]>([]); // State lưu trạng thái "districts" hiển thị và cập nhật trên giao diện
  const [wards, setWards] = useState<AddressOption[]>([]); // State lưu trạng thái "wards" hiển thị và cập nhật trên giao diện
  const [customWard, setCustomWard] = useState(false); // State lưu trạng thái "customWard" hiển thị và cập nhật trên giao diện
  const [addressLoading, setAddressLoading] = useState(false); // State lưu trạng thái "addressLoading" hiển thị và cập nhật trên giao diện

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (!open) return;
    setForm(EMPTY_FORM);
    setErrors({});
    setMessage('');
    setSaving(false);
    setDistricts([]);
    setWards([]);
    setCustomWard(false);
    setAddressLoading(true);
    fetch(`${apiBase}?action=cinema-address-catalog&level=province`, { credentials: 'include' })
      .then(response => response.json().then(result => ({ response, result })))
      .then(({ response, result }) => {
        if (!response.ok || !result.success) throw new Error(result.message || 'Không thể tải danh mục địa chỉ.');
        const items = (result.data?.items || []) as AddressOption[];
        setProvinces(items);
        const preferred = items.find(item => item.name === 'Hồ Chí Minh');
        if (preferred?.code) selectProvince(preferred.code, items);
      })
      .catch(error => setMessage(error instanceof Error ? error.message : 'Không thể tải danh mục địa chỉ từ aurora_db.'))
      .finally(() => setAddressLoading(false));
  }, [open]);

  async function selectProvince(code: string, source = provinces) { // Hàm xử lý nghiệp vụ: selectProvince
    const selected = source.find(item => item.code === code);
    setForm(current => ({ ...current, province_code: code, city: selected?.name || '', district_code: '', district: '', ward: '' }));
    setDistricts([]); setWards([]); setCustomWard(false);
    if (!code) return;
    try {
      const response = await fetch(`${apiBase}?action=cinema-address-catalog&level=district&province_code=${encodeURIComponent(code)}`, { credentials: 'include' }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
      const result = await response.json();
      if (!response.ok || !result.success) throw new Error(result.message || 'Không thể tải quận/huyện.');
      setDistricts(result.data?.items || []);
    } catch (error) { setMessage(error instanceof Error ? error.message : 'Không thể tải quận/huyện.'); }
  }

  async function selectDistrict(code: string) { // Hàm xử lý nghiệp vụ: selectDistrict
    const selected = districts.find(item => item.code === code);
    setForm(current => ({ ...current, district_code: code, district: selected?.name || '', ward: '' }));
    setWards([]); setCustomWard(false);
    if (!code || !form.province_code) return;
    try {
      const response = await fetch(`${apiBase}?action=cinema-address-catalog&level=ward&province_code=${encodeURIComponent(form.province_code)}&district_code=${encodeURIComponent(code)}`, { credentials: 'include' }); // Gửi yêu cầu HTTP API sang Backend PHP để đọc/ghi CSDL aurora_db
      const result = await response.json();
      if (!response.ok || !result.success) throw new Error(result.message || 'Không thể tải phường/xã.');
      setWards(result.data?.items || []);
    } catch (error) { setMessage(error instanceof Error ? error.message : 'Không thể tải phường/xã.'); }
  }

  const completion = useMemo(() => { // Tính toán và ghi nhớ (cache) dữ liệu "completion" để tối ưu tốc độ render
    const required = ['theater_code', 'name', 'address', 'district', 'city', 'phone', 'email'] as const;
    return Math.round(required.filter(key => String(form[key]).trim()).length / required.length * 100);
  }, [form]);

  if (!open) return null;
  const update = (key: keyof typeof form, value: string) => { // Hàm xử lý sự kiện / nghiệp vụ: update
    setForm(current => ({ ...current, [key]: value }));
    setErrors(current => { const next = { ...current }; delete next[key]; return next; });
    setMessage('');
  };

  async function submit(event: FormEvent) { // Hàm xử lý nghiệp vụ: submit
    event.preventDefault();
    if (saving) return;
    const localErrors: FieldErrors = {};
    if (!/^AUR-[A-Z0-9][A-Z0-9-]{1,16}$/.test(form.theater_code.trim().toUpperCase())) localErrors.theater_code = 'Dùng dạng AUR-Q9 hoặc AUR-THU-DUC.';
    if (form.name.trim().length < 4) localErrors.name = 'Nhập tên rạp đầy đủ.';
    if (form.address.trim().length < 8) localErrors.address = 'Nhập số nhà, tên đường hoặc trung tâm thương mại.';
    if (!form.district_code) localErrors.district = 'Hãy chọn quận/huyện trong danh sách.';
    if (!form.province_code) localErrors.city = 'Hãy chọn tỉnh/thành phố trong danh sách.';
    if (!/^[0-9+().\-\s]{8,20}$/.test(form.phone.trim())) localErrors.phone = 'Số điện thoại không hợp lệ.';
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email.trim())) localErrors.email = 'Email không hợp lệ.';
    if (Object.keys(localErrors).length) { setErrors(localErrors); setMessage('Vui lòng hoàn tất các trường bắt buộc.'); return; }

    setSaving(true);
    setMessage('');
    try {
      const response = await fetch(`${apiBase}?action=cinema-system-theaters`, {
        method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ ...form, theater_code: form.theater_code.trim().toUpperCase() }),
      });
      const result = await response.json();
      if (!response.ok || !result.success) {
        if (result.errors && typeof result.errors === 'object') setErrors(result.errors);
        throw new Error(result.message || 'Không thể tạo rạp trong aurora_db.');
      }
      onCreated(result.data as CinemaCreateResult, result.message || 'Đã tạo rạp mới.');
    } catch (error) {
      setMessage(error instanceof Error ? error.message : 'Không thể kết nối aurora_db.');
    } finally { setSaving(false); }
  }

  const field = (key: keyof typeof form, label: string, input: ReactNode, required = false) => (
    <label className={errors[key] ? 'invalid' : ''}><span>{label}{required && <em>*</em>}</span>{input}{errors[key] && <small>{errors[key]}</small>}</label>
  );

  return <div className="cinema-create-backdrop" role="presentation" onMouseDown={event => { if (event.target === event.currentTarget && !saving) onClose(); }}>
    <section className="cinema-create-modal" role="dialog" aria-modal="true" aria-labelledby="cinema-create-title">
      <header><div className="cinema-create-title-icon"><Building2 size={23}/></div><div><small>HỆ THỐNG RẠP · AURORA_DB</small><h2 id="cinema-create-title">Thêm rạp mới</h2><p>Khởi tạo hồ sơ vận hành cho một cụm rạp trong mạng lưới Aurora Cinema.</p></div><button type="button" aria-label="Đóng" disabled={saving} onClick={onClose}><X size={19}/></button></header>
      <div className="cinema-create-body">
        <aside>
          <div className="cinema-create-progress"><span><b>Mức độ hoàn thiện</b><em>{completion}%</em></span><i><u style={{ width: `${completion}%` }}/></i></div>
          <ol><li className="active"><b>01</b><span><strong>Nhận diện rạp</strong><small>Mã duy nhất và tên hiển thị</small></span></li><li><b>02</b><span><strong>Địa điểm & liên hệ</strong><small>Hồ sơ dùng chung toàn hệ thống</small></span></li><li><b>03</b><span><strong>Vận hành</strong><small>Khung giờ và trạng thái ban đầu</small></span></li></ol>
        </aside>
        <form id="cinema-create-form" onSubmit={submit}>
          <fieldset><legend><Building2 size={17}/><span><b>Thông tin nhận diện</b><small>Dùng để phân biệt rạp trên toàn hệ thống</small></span></legend><div className="cinema-create-grid two">
            {field('theater_code','Mã rạp',<input maxLength={20} value={form.theater_code} onChange={e=>update('theater_code',e.target.value.toUpperCase().replace(/\s+/g,'-'))} placeholder="AUR-Q9"/>,true)}
            {field('name','Tên rạp',<input maxLength={150} value={form.name} onChange={e=>update('name',e.target.value)} placeholder="Aurora Gò Vấp"/>,true)}
          </div></fieldset>
          <fieldset><legend><MapPin size={17}/><span><b>Địa chỉ hoạt động</b><small>Hiển thị trên website khách hàng và báo cáo</small></span></legend><div className="cinema-create-grid">
            {field('address','Địa chỉ chi tiết',<input maxLength={255} value={form.address} onChange={e=>update('address',e.target.value)} placeholder="Tầng, trung tâm thương mại, số nhà và tên đường"/>,true)}
            <div className="cinema-create-grid three">
              {field('city','Tỉnh / Thành phố',<select value={form.province_code} disabled={addressLoading} onChange={e=>selectProvince(e.target.value)}><option value="">{addressLoading?'Đang tải danh mục…':'Chọn tỉnh / thành phố'}</option>{provinces.map(item=><option key={item.code} value={item.code}>{item.full_name || item.name}</option>)}</select>,true)}
              {field('district','Quận / Huyện',<select value={form.district_code} disabled={!form.province_code} onChange={e=>selectDistrict(e.target.value)}><option value="">{form.province_code?'Chọn quận / huyện':'Chọn tỉnh / thành phố trước'}</option>{districts.map(item=><option key={item.code} value={item.code}>{item.full_name || item.name}</option>)}</select>,true)}
              {field('ward','Phường / Xã',customWard?<div className="cinema-ward-custom"><input autoFocus maxLength={100} value={form.ward} onChange={e=>update('ward',e.target.value)} placeholder="Nhập tên phường / xã"/><button type="button" onClick={()=>{setCustomWard(false);update('ward','')}}>Chọn lại</button></div>:<select value={form.ward} disabled={!form.district_code} onChange={e=>{if(e.target.value==='__custom__'){setCustomWard(true);update('ward','')}else update('ward',e.target.value)}}><option value="">{form.district_code?'Chọn phường / xã (nếu có)':'Chọn quận / huyện trước'}</option>{wards.map(item=><option key={item.name} value={item.name}>{item.name}</option>)}<option value="__custom__">＋ Phường / xã khác…</option></select>)}
            </div>
            <div className="cinema-create-grid two">{field('latitude','Vĩ độ',<input type="number" step="0.0000001" min="-90" max="90" value={form.latitude} onChange={e=>update('latitude',e.target.value)} placeholder="10.823099"/>)}{field('longitude','Kinh độ',<input type="number" step="0.0000001" min="-180" max="180" value={form.longitude} onChange={e=>update('longitude',e.target.value)} placeholder="106.629664"/>)}</div>
          </div></fieldset>
          <fieldset><legend><Phone size={17}/><span><b>Liên hệ rạp</b><small>Kênh hỗ trợ vận hành và khách hàng</small></span></legend><div className="cinema-create-grid two">{field('phone','Số điện thoại',<div className="cinema-input-icon"><Phone size={15}/><input maxLength={20} value={form.phone} onChange={e=>update('phone',e.target.value)} placeholder="028 1234 5678"/></div>,true)}{field('email','Email rạp',<div className="cinema-input-icon"><Mail size={15}/><input type="email" maxLength={150} value={form.email} onChange={e=>update('email',e.target.value)} placeholder="govap@auroracinema.vn"/></div>,true)}</div></fieldset>
          <fieldset><legend><Clock3 size={17}/><span><b>Cấu hình vận hành</b><small>Thiết lập ban đầu, có thể cập nhật sau</small></span></legend><div className="cinema-create-grid three">{field('opening_time','Giờ mở cửa',<input type="time" value={form.opening_time} onChange={e=>update('opening_time',e.target.value)}/>,true)}{field('closing_time','Giờ đóng cửa',<input type="time" value={form.closing_time} onChange={e=>update('closing_time',e.target.value)}/>,true)}{field('status','Trạng thái ban đầu',<select value={form.status} onChange={e=>update('status',e.target.value)}><option value="inactive">Chuẩn bị khai trương</option><option value="active">Đang hoạt động</option><option value="maintenance">Đang bảo trì</option></select>,true)}</div>
            {field('description','Ghi chú triển khai',<textarea rows={3} maxLength={500} value={form.description} onChange={e=>update('description',e.target.value)} placeholder="Quy mô dự kiến, mốc khai trương, ghi chú bàn giao..."/>)}
          </fieldset>
          {message && <div className="cinema-create-error" role="alert"><X size={16}/>{message}</div>}
        </form>
      </div>
      <footer><button type="button" disabled={saving} onClick={onClose}>Hủy</button><button type="submit" form="cinema-create-form" className="primary" disabled={saving}><Save size={16}/>{saving?'Đang ghi aurora_db…':'Tạo rạp mới'}</button></footer>
    </section>
  </div>;
}
