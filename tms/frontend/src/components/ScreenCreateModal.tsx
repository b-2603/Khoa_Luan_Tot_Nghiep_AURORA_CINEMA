/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/frontend/src/components/ScreenCreateModal.tsx
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Frontend React/TypeScript (Giao diện)
 * - Bảng CSDL liên quan: screens, seats
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */
import { useEffect, useMemo, useState, type FormEvent } from 'react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái
import { Monitor, Plus, Save, Sparkles, X } from 'lucide-react'; // Nạp thư viện React để xây dựng giao diện và quản lý trạng thái

export type ScreenCreateResult = {
  id: number;
  theater_id: number;
  name: string;
  screen_code: string;
  screen_type: string;
  total_seats: number;
  status: string;
};

type Props = {
  open: boolean;
  apiBase: string;
  theaterId: number;
  theaterName: string;
  existingScreenCount: number;
  onClose: () => void;
  onCreated: (screen: ScreenCreateResult, message: string) => void;
};

type PreviewSeat = { row: string; number: number; type: 'STANDARD' | 'VIP' | 'COUPLE' };

const ROW_LABELS = ['A','B','C','D','E','F','G','H','J','K','L','M','N','P','Q','R','S','T','U','V','W','X','Y','Z','AA','AB','AC','AD'];

function buildSeatPreview(standard: number, vip: number, couple: number, seatsPerRow: number): { rows: { label: string; type: 'STANDARD' | 'VIP' | 'COUPLE'; seats: PreviewSeat[] }[]; total: number } { // Hàm xử lý nghiệp vụ: buildSeatPreview
  const rows: { label: string; type: 'STANDARD' | 'VIP' | 'COUPLE'; seats: PreviewSeat[] }[] = [];
  let rowCursor = 0;

  let remStd = Math.max(0, standard);
  while (remStd > 0) {
    const label = ROW_LABELS[rowCursor] || `R${rowCursor + 1}`;
    const take = Math.min(seatsPerRow, remStd);
    rows.push({
      label,
      type: 'STANDARD',
      seats: Array.from({ length: take }, (_, i) => ({ row: label, number: i + 1, type: 'STANDARD' })),
    });
    remStd -= take;
    rowCursor++;
  }

  let remVip = Math.max(0, vip);
  while (remVip > 0) {
    const label = ROW_LABELS[rowCursor] || `R${rowCursor + 1}`;
    const take = Math.min(seatsPerRow, remVip);
    rows.push({
      label,
      type: 'VIP',
      seats: Array.from({ length: take }, (_, i) => ({ row: label, number: i + 1, type: 'VIP' })),
    });
    remVip -= take;
    rowCursor++;
  }

  const couplePerRow = Math.max(4, Math.floor(seatsPerRow / 2));
  let remCouple = Math.max(0, couple);
  while (remCouple > 0) {
    const label = ROW_LABELS[rowCursor] || `R${rowCursor + 1}`;
    const take = Math.min(couplePerRow, remCouple);
    rows.push({
      label,
      type: 'COUPLE',
      seats: Array.from({ length: take }, (_, i) => ({ row: label, number: i + 1, type: 'COUPLE' })),
    });
    remCouple -= take;
    rowCursor++;
  }

  return { rows, total: standard + vip + couple };
}

export default function ScreenCreateModal({ // Hàm xử lý nghiệp vụ: ScreenCreateModal
  open,
  apiBase,
  theaterId,
  theaterName,
  existingScreenCount,
  onClose,
  onCreated,
}: Props) {
  const nextIndex = existingScreenCount + 1;
  const padded = String(nextIndex).padStart(2, '0');

  const [name, setName] = useState(`Phòng ${padded}`); // State lưu trạng thái "name" hiển thị và cập nhật trên giao diện
  const [screenCode, setScreenCode] = useState(`P${padded}`); // State lưu trạng thái "screenCode" hiển thị và cập nhật trên giao diện
  const [screenType, setScreenType] = useState('2D'); // State lưu trạng thái "screenType" hiển thị và cập nhật trên giao diện
  const [status, setStatus] = useState<'active' | 'inactive'>('active'); // State lưu trạng thái "status" hiển thị và cập nhật trên giao diện
  const [seatsPerRow, setSeatsPerRow] = useState(12); // State lưu trạng thái "seatsPerRow" hiển thị và cập nhật trên giao diện
  const [standardSeats, setStandardSeats] = useState(36); // State lưu trạng thái "standardSeats" hiển thị và cập nhật trên giao diện
  const [vipSeats, setVipSeats] = useState(60); // State lưu trạng thái "vipSeats" hiển thị và cập nhật trên giao diện
  const [coupleSeats, setCoupleSeats] = useState(6); // State lưu trạng thái "coupleSeats" hiển thị và cập nhật trên giao diện
  const [saving, setSaving] = useState(false); // State lưu trạng thái "saving" hiển thị và cập nhật trên giao diện
  const [error, setError] = useState(''); // State lưu trạng thái "error" hiển thị và cập nhật trên giao diện

  useEffect(() => { // Hook tự động chạy khi mở màn hình hoặc khi dữ liệu phụ thuộc thay đổi
    if (!open) return;
    const idx = existingScreenCount + 1;
    const pad = String(idx).padStart(2, '0');
    setName(`Phòng ${pad}`);
    setScreenCode(`P${pad}`);
    setScreenType('2D');
    setStatus('active');
    setSeatsPerRow(12);
    setStandardSeats(36);
    setVipSeats(60);
    setCoupleSeats(6);
    setError('');
    setSaving(false);
  }, [open, theaterId, existingScreenCount]);

  const preview = useMemo( // Tính toán và ghi nhớ (cache) dữ liệu "preview" để tối ưu tốc độ render
    () => buildSeatPreview(standardSeats, vipSeats, coupleSeats, seatsPerRow),
    [standardSeats, vipSeats, coupleSeats, seatsPerRow]
  );

  if (!open) return null;

  const applyPreset = (std: number, vip: number, cpl: number, spr: number, type: string) => { // Hàm xử lý sự kiện / nghiệp vụ: applyPreset
    setStandardSeats(std);
    setVipSeats(vip);
    setCoupleSeats(cpl);
    setSeatsPerRow(spr);
    setScreenType(type);
    setError('');
  };

  async function handleSubmit(event: FormEvent) { // Hàm xử lý nghiệp vụ: handleSubmit
    event.preventDefault();
    if (saving) return;
    if (!name.trim()) {
      setError('Vui lòng nhập tên phòng chiếu.');
      return;
    }
    if (preview.total < 10 || preview.total > 500) {
      setError('Tổng số ghế phải nằm trong khoảng từ 10 đến 500 ghế.');
      return;
    }
    setSaving(true);
    setError('');
    try {
      const response = await fetch(`${apiBase}?action=cinema-system-screens`, {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          theater_id: theaterId,
          name: name.trim(),
          screen_code: screenCode.trim().toUpperCase(),
          screen_type: screenType,
          status,
          seats_per_row: seatsPerRow,
          standard_seats: standardSeats,
          vip_seats: vipSeats,
          couple_seats: coupleSeats,
        }),
      });
      const result = await response.json();
      if (!response.ok || !result.success) {
        throw new Error(result.message || 'Không thể tạo phòng chiếu mới.');
      }
      onCreated(result.data as ScreenCreateResult, result.message || 'Đã tạo phòng chiếu mới thành công.');
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Lỗi kết nối khi lưu phòng chiếu.');
    } finally {
      setSaving(false);
    }
  }

  return (
    <div
      style={{
        position: 'fixed', inset: 0, zIndex: 1200,
        background: 'rgba(15, 23, 42, 0.55)', backdropFilter: 'blur(4px)',
        display: 'flex', alignItems: 'center', justifyContent: 'center', padding: 16,
      }}
      onClick={onClose}
    >
      <div
        style={{
          background: '#ffffff', borderRadius: 18, width: '100%', maxWidth: 960,
          maxHeight: '92vh', overflowY: 'auto', boxShadow: '0 24px 60px rgba(15,23,42,0.28)',
          border: '1px solid #e2e8f0',
        }}
        onClick={(e) => e.stopPropagation()}
      >
        {/* Header */}
        <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', padding: '18px 24px', borderBottom: '1px solid #e2e8f0', background: '#f8fafc' }}>
          <div style={{ display: 'flex', alignItems: 'center', gap: 12 }}>
            <div style={{ width: 42, height: 42, borderRadius: 12, background: '#1e3a8a', color: '#fbbf24', display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
              <Monitor size={20} />
            </div>
            <div>
              <div style={{ fontSize: 11, fontWeight: 700, color: '#2563eb', letterSpacing: 0.6, textTransform: 'uppercase' }}>
                QUẢN LÝ TỔNG · MỞ RỘNG PHÒNG CHIẾU
              </div>
              <h3 style={{ margin: 0, fontSize: 18, fontWeight: 800, color: '#0f172a' }}>
                Thêm phòng chiếu mới cho {theaterName}
              </h3>
            </div>
          </div>
          <button
            type="button"
            onClick={onClose}
            style={{ width: 34, height: 34, borderRadius: 10, border: '1px solid #e2e8f0', background: '#fff', cursor: 'pointer', display: 'flex', alignItems: 'center', justifyContent: 'center', color: '#475569' }}
          >
            <X size={18} />
          </button>
        </div>

        <form onSubmit={handleSubmit} style={{ padding: 24, display: 'grid', gap: 20 }}>
          {error && (
            <div style={{ padding: '10px 14px', borderRadius: 10, background: '#fef2f2', border: '1px solid #fecaca', color: '#b91c1c', fontSize: 13, fontWeight: 600 }}>
              {error}
            </div>
          )}

          {/* Thông tin phòng */}
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(155px, 1fr))', gap: 14 }}>
            <label style={{ display: 'grid', gap: 5, minWidth: 0, fontSize: 12, fontWeight: 700, color: '#334155' }}>
              Tên phòng chiếu *
              <input
                type="text"
                value={name}
                onChange={(e) => setName(e.target.value)}
                required
                placeholder="VD: Phòng 01"
                style={{ width: '100%', minWidth: 0, boxSizing: 'border-box', padding: '9px 12px', borderRadius: 10, border: '1px solid #cbd5e1', fontSize: 13, fontWeight: 600 }}
              />
            </label>
            <label style={{ display: 'grid', gap: 5, minWidth: 0, fontSize: 12, fontWeight: 700, color: '#334155' }}>
              Mã phòng
              <input
                type="text"
                value={screenCode}
                onChange={(e) => setScreenCode(e.target.value.toUpperCase())}
                placeholder="VD: P01"
                style={{ width: '100%', minWidth: 0, boxSizing: 'border-box', padding: '9px 12px', borderRadius: 10, border: '1px solid #cbd5e1', fontSize: 13, fontWeight: 700, fontFamily: 'monospace' }}
              />
            </label>
            <label style={{ display: 'grid', gap: 5, minWidth: 0, fontSize: 12, fontWeight: 700, color: '#334155' }}>
              Định dạng phòng
              <select
                value={screenType}
                onChange={(e) => setScreenType(e.target.value)}
                style={{ width: '100%', minWidth: 0, boxSizing: 'border-box', padding: '9px 12px', borderRadius: 10, border: '1px solid #cbd5e1', fontSize: 13, fontWeight: 600, background: '#fff' }}
              >
                <option value="2D">2D Tiêu chuẩn</option>
                <option value="3D">3D Digital</option>
                <option value="IMAX">IMAX Laser</option>
                <option value="4DX">4DX</option>
                <option value="VIP">VIP Gold Class</option>
              </select>
            </label>
            <label style={{ display: 'grid', gap: 5, minWidth: 0, fontSize: 12, fontWeight: 700, color: '#334155' }}>
              Số ghế mỗi hàng
              <select
                value={seatsPerRow}
                onChange={(e) => setSeatsPerRow(Number(e.target.value))}
                style={{ width: '100%', minWidth: 0, boxSizing: 'border-box', padding: '9px 12px', borderRadius: 10, border: '1px solid #cbd5e1', fontSize: 13, fontWeight: 600, background: '#fff' }}
              >
                {[8, 10, 12, 14, 16, 18].map(n => <option key={n} value={n}>{n} ghế / hàng</option>)}
              </select>
            </label>
            <label style={{ display: 'grid', gap: 5, minWidth: 0, fontSize: 12, fontWeight: 700, color: '#334155' }}>
              Trạng thái
              <select
                value={status}
                onChange={(e) => setStatus(e.target.value as 'active' | 'inactive')}
                style={{ width: '100%', minWidth: 0, boxSizing: 'border-box', padding: '9px 12px', borderRadius: 10, border: '1px solid #cbd5e1', fontSize: 13, fontWeight: 600, background: '#fff' }}
              >
                <option value="active">Sẵn sàng hoạt động</option>
                <option value="inactive">Tạm ngưng (đang lắp đặt)</option>
              </select>
            </label>
          </div>

          {/* Mẫu cấu hình nhanh + Nhập số lượng ghế theo phân loại */}
          <div style={{ background: '#f8fafc', border: '1px solid #e2e8f0', borderRadius: 14, padding: 16, display: 'grid', gap: 14 }}>
            <div style={{ display: 'flex', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: 8 }}>
              <div style={{ fontSize: 13, fontWeight: 800, color: '#0f172a', display: 'flex', alignItems: 'center', gap: 6 }}>
                <Sparkles size={15} color="#d97706" />
                Số lượng ghế theo phân loại (tự động sinh sơ đồ ghế)
              </div>
              <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6 }}>
                <button type="button" onClick={() => applyPreset(20, 30, 4, 10, '2D')} style={{ padding: '5px 10px', borderRadius: 8, border: '1px solid #cbd5e1', background: '#fff', fontSize: 11, fontWeight: 700, cursor: 'pointer' }}>
                  Phòng nhỏ (54 ghế)
                </button>
                <button type="button" onClick={() => applyPreset(36, 60, 6, 12, '2D')} style={{ padding: '5px 10px', borderRadius: 8, border: '1px solid #cbd5e1', background: '#fff', fontSize: 11, fontWeight: 700, cursor: 'pointer' }}>
                  Tiêu chuẩn (102 ghế)
                </button>
                <button type="button" onClick={() => applyPreset(48, 96, 8, 16, 'IMAX')} style={{ padding: '5px 10px', borderRadius: 8, border: '1px solid #cbd5e1', background: '#fff', fontSize: 11, fontWeight: 700, cursor: 'pointer' }}>
                  Phòng lớn IMAX (152 ghế)
                </button>
              </div>
            </div>

            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(3, minmax(0, 1fr))', gap: 12 }}>
              <label style={{ display: 'grid', gap: 6, background: '#eff6ff', border: '1px solid #bfdbfe', borderRadius: 12, padding: 12 }}>
                <span style={{ fontSize: 12, fontWeight: 800, color: '#1d4ed8' }}>Ghế Thường (STANDARD)</span>
                <input
                  type="number"
                  min={0}
                  max={400}
                  value={standardSeats}
                  onChange={(e) => setStandardSeats(Math.max(0, Math.min(400, Number(e.target.value) || 0)))}
                  style={{ padding: '8px 10px', borderRadius: 8, border: '1px solid #93c5fd', fontSize: 15, fontWeight: 800, color: '#0f172a', background: '#fff' }}
                />
                <span style={{ fontSize: 11, color: '#475569' }}>Xếp ở các hàng đầu gần màn hình</span>
              </label>

              <label style={{ display: 'grid', gap: 6, background: '#fffbeb', border: '1px solid #fde68a', borderRadius: 12, padding: 12 }}>
                <span style={{ fontSize: 12, fontWeight: 800, color: '#b45309' }}>Ghế VIP (VIP)</span>
                <input
                  type="number"
                  min={0}
                  max={400}
                  value={vipSeats}
                  onChange={(e) => setVipSeats(Math.max(0, Math.min(400, Number(e.target.value) || 0)))}
                  style={{ padding: '8px 10px', borderRadius: 8, border: '1px solid #fcd34d', fontSize: 15, fontWeight: 800, color: '#0f172a', background: '#fff' }}
                />
                <span style={{ fontSize: 11, color: '#475569' }}>Xếp ở khu vực trung tâm đẹp nhất</span>
              </label>

              <label style={{ display: 'grid', gap: 6, background: '#fdf2f8', border: '1px solid #fbcfe8', borderRadius: 12, padding: 12 }}>
                <span style={{ fontSize: 12, fontWeight: 800, color: '#be185d' }}>Ghế Đôi (COUPLE)</span>
                <input
                  type="number"
                  min={0}
                  max={100}
                  value={coupleSeats}
                  onChange={(e) => setCoupleSeats(Math.max(0, Math.min(100, Number(e.target.value) || 0)))}
                  style={{ padding: '8px 10px', borderRadius: 8, border: '1px solid #f9a8d4', fontSize: 15, fontWeight: 800, color: '#0f172a', background: '#fff' }}
                />
                <span style={{ fontSize: 11, color: '#475569' }}>Xếp ở hàng cuối cùng của phòng</span>
              </label>
            </div>
          </div>

          {/* Xem trước sơ đồ ghế trực quan */}
          <div style={{ background: '#0f172a', borderRadius: 14, padding: '16px 20px', color: '#e2e8f0' }}>
            <div style={{ display: 'flex', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: 8, marginBottom: 12 }}>
              <div style={{ fontSize: 12, fontWeight: 700, color: '#fbbf24' }}>
                XEM TRƯỚC SƠ ĐỒ GHẾ TỰ ĐỘNG ({preview.total} ghế · {preview.rows.length} hàng)
              </div>
              <div style={{ display: 'flex', gap: 12, fontSize: 11 }}>
                <span style={{ display: 'inline-flex', alignItems: 'center', gap: 5 }}>
                  <i style={{ width: 12, height: 12, borderRadius: 3, background: '#3b82f6', display: 'inline-block' }} /> Thường ({standardSeats})
                </span>
                <span style={{ display: 'inline-flex', alignItems: 'center', gap: 5 }}>
                  <i style={{ width: 12, height: 12, borderRadius: 3, background: '#f59e0b', display: 'inline-block' }} /> VIP ({vipSeats})
                </span>
                <span style={{ display: 'inline-flex', alignItems: 'center', gap: 5 }}>
                  <i style={{ width: 18, height: 12, borderRadius: 3, background: '#ec4899', display: 'inline-block' }} /> Đôi ({coupleSeats})
                </span>
              </div>
            </div>

            <div style={{ textAlign: 'center', marginBottom: 14 }}>
              <div style={{ height: 5, width: '65%', margin: '0 auto 4px', borderRadius: 99, background: 'linear-gradient(90deg, transparent, #94a3b8, transparent)' }} />
              <span style={{ fontSize: 10, letterSpacing: 2, color: '#94a3b8', fontWeight: 700 }}>MÀN HÌNH CHIẾU</span>
            </div>

            <div style={{ display: 'grid', gap: 5, maxHeight: 240, overflowY: 'auto', paddingRight: 4 }}>
              {preview.rows.map((r) => (
                <div key={r.label} style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', gap: 5 }}>
                  <span style={{ width: 20, fontSize: 10, fontWeight: 800, color: '#94a3b8', textAlign: 'right' }}>{r.label}</span>
                  <div style={{ display: 'flex', flexWrap: 'wrap', justifyContent: 'center', gap: 4 }}>
                    {r.seats.map((s) => {
                      const bg = s.type === 'VIP' ? '#f59e0b' : s.type === 'COUPLE' ? '#ec4899' : '#3b82f6';
                      const w = s.type === 'COUPLE' ? 38 : 24;
                      return (
                        <span
                          key={`${s.row}${s.number}`}
                          title={`${s.row}${s.number} (${s.type})`}
                          style={{
                            width: w, height: 20, borderRadius: 4, background: bg, color: s.type === 'VIP' ? '#0f172a' : '#fff',
                            fontSize: 9, fontWeight: 800, display: 'inline-flex', alignItems: 'center', justifyContent: 'center',
                          }}
                        >
                          {s.row}{s.number}
                        </span>
                      );
                    })}
                  </div>
                </div>
              ))}
              {preview.rows.length === 0 && (
                <div style={{ textAlign: 'center', padding: 20, fontSize: 12, color: '#94a3b8' }}>
                  Nhập số lượng ghế lớn hơn 0 để xem trước sơ đồ ghế.
                </div>
              )}
            </div>
          </div>

          {/* Footer actions */}
          <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'flex-end', gap: 10, borderTop: '1px solid #e2e8f0', paddingTop: 14 }}>
            <button
              type="button"
              onClick={onClose}
              style={{ padding: '10px 18px', borderRadius: 10, border: '1px solid #cbd5e1', background: '#fff', color: '#334155', fontSize: 13, fontWeight: 700, cursor: 'pointer' }}
            >
              Hủy bỏ
            </button>
            <button
              type="submit"
              disabled={saving || preview.total < 10}
              style={{
                padding: '10px 20px', borderRadius: 10, border: 'none',
                background: saving || preview.total < 10 ? '#94a3b8' : '#16a34a',
                color: '#fff', fontSize: 13, fontWeight: 800, cursor: saving ? 'wait' : 'pointer',
                display: 'inline-flex', alignItems: 'center', gap: 8,
              }}
            >
              {saving ? <Plus size={16} /> : <Save size={16} />}
              {saving ? 'Đang lưu phòng chiếu...' : `Lưu phòng chiếu & Sơ đồ ghế (${preview.total} ghế)`}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}

