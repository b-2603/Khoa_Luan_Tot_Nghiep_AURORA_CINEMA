-- Đồng bộ quyền Nhân viên & Phiên của Supervisor với Admin Rạp.
-- Dữ liệu nghiệp vụ tiếp tục dùng các bảng pos_users, pos_shifts,
-- pos_work_schedules và pos_management_audit_logs trong aurora_db.

UPDATE tms_rbac_permissions supervisor
INNER JOIN tms_rbac_permissions cinema_admin
    ON cinema_admin.module_key = supervisor.module_key
   AND cinema_admin.role_code = 'cinema_admin'
SET supervisor.access_level = cinema_admin.access_level,
    supervisor.permission_note = cinema_admin.permission_note,
    supervisor.can_view = cinema_admin.can_view,
    supervisor.can_create = cinema_admin.can_create,
    supervisor.can_update = cinema_admin.can_update,
    supervisor.can_delete = cinema_admin.can_delete,
    supervisor.can_approve = cinema_admin.can_approve,
    supervisor.can_export = cinema_admin.can_export,
    supervisor.actions_initialized = 1,
    supervisor.updated_at = NOW()
WHERE supervisor.role_code = 'supervisor'
  AND supervisor.module_key = 'staff';

-- Xóa quyền riêng cũ của tài khoản Supervisor tại module này để chính sách
-- chung mới có hiệu lực nhất quán như Admin Rạp.
DELETE override_permission
FROM tms_rbac_user_permissions override_permission
INNER JOIN users account ON account.id = override_permission.user_id
WHERE account.role = 'supervisor'
  AND override_permission.module_key = 'staff';
