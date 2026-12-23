<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/backend/database/migrate_communication_attachments_to_database.php
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: Không truy vấn trực tiếp (giao tiếp qua API / State)
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

/**
 * One-time migration for legacy communication files.
 *
 * Usage: php migrate_communication_attachments_to_database.php
 * The script copies missing file bytes to aurora_db, verifies their size, then
 * removes only the successfully migrated legacy files.
 */

require_once __DIR__ . '/../app/Support/Database.php';

$db = Database::connect();
$legacyDirectory = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'communications';

function failMigration($message)
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

function storeChunks($db, $attachmentId, $path)
{
    $handle = @fopen($path, 'rb');
    if (!$handle) return false;
    $statement = $db->prepare('INSERT INTO aurora_message_attachment_chunks (attachment_id, chunk_index, chunk_size, chunk_data, created_at) VALUES (?, ?, ?, ?, NOW())'); // Thêm bản ghi mới (INSERT) vào bảng `aurora_message_attachment_chunks`
    if (!$statement) { fclose($handle); return false; }
    $index = 0;
    $size = 0;
    $blob = null;
    $statement->bind_param('iiib', $attachmentId, $index, $size, $blob);
    $ok = true;
    while (!feof($handle)) {
        $chunk = fread($handle, 524288);
        if ($chunk === false) { $ok = false; break; }
        if ($chunk === '') break;
        $size = strlen($chunk);
        $blob = null;
        if (!$statement->send_long_data(3, $chunk) || !$statement->execute()) { $ok = false; break; }
        $index++;
    }
    fclose($handle);
    $statement->close();
    return $ok && $index > 0;
}

function databaseChecksum($db, $attachmentId)
{
    $result = $db->query('SELECT chunk_data FROM aurora_message_attachment_chunks WHERE attachment_id=' . (int) $attachmentId . ' ORDER BY chunk_index'); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_message_attachment_chunks`
    if (!$result || !$result->num_rows) return null;
    $hash = hash_init('sha256');
    while ($row = $result->fetch_assoc()) hash_update($hash, $row['chunk_data']);
    return hash_final($hash);
}

if (!$db->query("CREATE TABLE IF NOT EXISTS aurora_message_attachment_chunks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    attachment_id BIGINT UNSIGNED NOT NULL,
    chunk_index INT UNSIGNED NOT NULL,
    chunk_size INT UNSIGNED NOT NULL,
    chunk_data MEDIUMBLOB NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_attachment_chunk (attachment_id, chunk_index),
    KEY idx_attachment_chunks_attachment (attachment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci")) failMigration($db->error);

foreach (array(
    'storage_mode' => "VARCHAR(16) NOT NULL DEFAULT 'database' AFTER size_bytes",
    'checksum_sha256' => 'CHAR(64) NULL AFTER storage_mode'
) as $column => $definition) {
    $found = $db->query("SHOW COLUMNS FROM aurora_message_attachments LIKE '" . $db->real_escape_string($column) . "'");
    if ((!$found || !$found->num_rows) && !$db->query("ALTER TABLE aurora_message_attachments ADD COLUMN `{$column}` {$definition}")) failMigration($db->error);
}
$db->query("ALTER TABLE aurora_message_attachments ALTER storage_mode SET DEFAULT 'database'");

$result = $db->query("SELECT a.id, a.stored_name, a.size_bytes, a.checksum_sha256,
    COALESCE(SUM(c.chunk_size), 0) AS database_size
    FROM aurora_message_attachments a
    LEFT JOIN aurora_message_attachment_chunks c ON c.attachment_id = a.id
    GROUP BY a.id, a.stored_name, a.size_bytes, a.checksum_sha256
    ORDER BY a.id");
if (!$result) failMigration($db->error);

$migrated = 0;
$alreadyStored = 0;
$missing = 0;
$deleted = 0;
while ($row = $result->fetch_assoc()) {
    $attachmentId = (int) $row['id'];
    $expectedSize = (int) $row['size_bytes'];
    $databaseSize = (int) $row['database_size'];
    $storedName = basename((string) $row['stored_name']);
    $path = $storedName === '' ? '' : $legacyDirectory . DIRECTORY_SEPARATOR . $storedName;

    $expectedChecksum = strtolower((string) $row['checksum_sha256']);
    $actualChecksum = $databaseSize === $expectedSize && $databaseSize > 0 ? databaseChecksum($db, $attachmentId) : null;
    if ($actualChecksum !== null && ($expectedChecksum === '' || hash_equals($expectedChecksum, $actualChecksum))) {
        $alreadyStored++;
    } elseif ($path !== '' && is_file($path) && filesize($path) === $expectedSize) {
        $db->begin_transaction();
        $ok = $db->query("DELETE FROM aurora_message_attachment_chunks WHERE attachment_id={$attachmentId}"); // Xóa bản ghi (DELETE) khỏi bảng `aurora_message_attachment_chunks`
        if ($ok) $ok = storeChunks($db, $attachmentId, $path);
        $sizeCheck = $ok ? $db->query("SELECT COALESCE(SUM(chunk_size),0) total FROM aurora_message_attachment_chunks WHERE attachment_id={$attachmentId}") : false; // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_message_attachment_chunks`
        $sizeRow = $sizeCheck ? $sizeCheck->fetch_assoc() : null;
        $databaseChecksum = $ok ? databaseChecksum($db, $attachmentId) : null;
        $fileChecksum = hash_file('sha256', $path);
        $ok = $ok && $sizeRow && (int) $sizeRow['total'] === $expectedSize && $databaseChecksum !== null && hash_equals($fileChecksum, $databaseChecksum);
        if ($ok) {
            $checksum = $db->real_escape_string($fileChecksum);
            $ok = $db->query("UPDATE aurora_message_attachments SET storage_mode='database', checksum_sha256='{$checksum}' WHERE id={$attachmentId}"); // Cập nhật dữ liệu (UPDATE) trên bảng `aurora_message_attachments`
        }
        if (!$ok) {
            $db->rollback(); // Hoàn tác toàn bộ giao dịch ACID nếu xảy ra lỗi (chống ghi dữ liệu nửa vời)
            failMigration("Không thể chuyển attachment #{$attachmentId}: " . $db->error);
        }
        $db->commit(); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
        $migrated++;
    } else {
        $missing++;
        fwrite(STDERR, "Attachment #{$attachmentId} thiếu dữ liệu nguồn hợp lệ." . PHP_EOL);
        continue;
    }

    if ($path !== '' && is_file($path) && @unlink($path)) $deleted++;
    $db->query("UPDATE aurora_message_attachments SET stored_name='', storage_mode='database' WHERE id={$attachmentId}"); // Cập nhật dữ liệu (UPDATE) trên bảng `aurora_message_attachments`
}

echo "Migrated: {$migrated}; already in database: {$alreadyStored}; deleted legacy files: {$deleted}; missing: {$missing}" . PHP_EOL;
if ($missing > 0) exit(2);
