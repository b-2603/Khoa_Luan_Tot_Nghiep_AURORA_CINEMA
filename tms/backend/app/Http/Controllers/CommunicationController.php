<?php
/*
 * [HƯỚNG DẪN ĐỌC CODE BẢO VỆ] Tệp: tms/backend/app/Http/Controllers/CommunicationController.php
 * - Thuộc: Phân hệ TMS (Quản trị Chuỗi rạp, Lập lịch Heuristic, RBAC 5 vai trò & Kế toán) | Tầng: Backend PHP API
 * - Bảng CSDL liên quan: users, ems_users, aurora_internal_messages
 * - Dịch vụ / Thư viện tích hợp: Nội bộ hệ thống AURORA CINEMA
 */

/** One-to-one EMS/TMS messaging. Metadata lives in aurora_db. */
class CommunicationController // Lớp Controller/Service xử lý nghiệp vụ: CommunicationController
{
    const MAX_FILE_SIZE = 26214400;
    private $db;
    private $topics = array('Hỗ trợ vận hành', 'Lịch làm việc', 'Sự cố hệ thống', 'Thông báo nghiệp vụ');
    private $reactionCodes = array('👍'=>'like', '❤️'=>'heart', '😂'=>'laugh', '😮'=>'wow', '😢'=>'sad', '🎉'=>'celebrate');

    public function __construct($db) { $this->db = $db; }

    public static function ensureSchema($db)
    {
        $queries = array(
            "CREATE TABLE IF NOT EXISTS aurora_internal_messages (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                sender_system VARCHAR(8) NOT NULL, sender_user_id BIGINT UNSIGNED NOT NULL,
                recipient_system VARCHAR(8) NOT NULL, recipient_user_id BIGINT UNSIGNED NOT NULL,
                content TEXT NOT NULL, topic_tag VARCHAR(80) NULL, reply_to_id BIGINT UNSIGNED NULL,
                message_type VARCHAR(16) NOT NULL DEFAULT 'text', read_at DATETIME NULL,
                deleted_at DATETIME NULL, deleted_by_system VARCHAR(8) NULL, deleted_by_user_id BIGINT UNSIGNED NULL,
                created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
                KEY idx_message_sender(sender_system,sender_user_id,created_at),
                KEY idx_message_recipient(recipient_system,recipient_user_id,read_at,created_at),
                KEY idx_message_thread(sender_system,sender_user_id,recipient_system,recipient_user_id,id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS aurora_message_attachments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, message_id BIGINT UNSIGNED NOT NULL,
                original_name VARCHAR(255) NOT NULL, stored_name VARCHAR(255) NOT NULL,
                mime_type VARCHAR(120) NOT NULL, size_bytes BIGINT UNSIGNED NOT NULL,
                storage_mode VARCHAR(16) NOT NULL DEFAULT 'database', checksum_sha256 CHAR(64) NULL,
                created_at DATETIME NOT NULL,
                UNIQUE KEY uq_attachment_message(message_id), KEY idx_attachment_message(message_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS aurora_message_attachment_chunks (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                attachment_id BIGINT UNSIGNED NOT NULL, chunk_index INT UNSIGNED NOT NULL,
                chunk_size INT UNSIGNED NOT NULL, chunk_data MEDIUMBLOB NOT NULL, created_at DATETIME NOT NULL,
                UNIQUE KEY uq_attachment_chunk(attachment_id,chunk_index),
                KEY idx_attachment_chunks_attachment(attachment_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS aurora_message_reactions (
                message_id BIGINT UNSIGNED NOT NULL, actor_system VARCHAR(8) NOT NULL,
                actor_user_id BIGINT UNSIGNED NOT NULL, emoji VARCHAR(191) NOT NULL, created_at DATETIME NOT NULL,
                PRIMARY KEY(message_id,actor_system,actor_user_id,emoji), KEY idx_reaction_message(message_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS aurora_emoji_history (
                actor_system VARCHAR(8) NOT NULL, actor_user_id BIGINT UNSIGNED NOT NULL,
                emoji VARCHAR(191) NOT NULL, use_count INT UNSIGNED NOT NULL DEFAULT 1,
                last_used_at DATETIME NOT NULL,
                PRIMARY KEY(actor_system,actor_user_id,emoji),
                KEY idx_emoji_history_recent(actor_system,actor_user_id,last_used_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS aurora_message_pins (
                message_id BIGINT UNSIGNED NOT NULL, actor_system VARCHAR(8) NOT NULL,
                actor_user_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL,
                PRIMARY KEY(message_id,actor_system,actor_user_id),
                KEY idx_message_pins_actor(actor_system,actor_user_id,created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS aurora_message_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, message_id BIGINT UNSIGNED NOT NULL,
                actor_system VARCHAR(8) NOT NULL, actor_user_id BIGINT UNSIGNED NOT NULL,
                event_type VARCHAR(24) NOT NULL, metadata_json TEXT NULL, created_at DATETIME NOT NULL,
                KEY idx_message_events_message(message_id,created_at),
                KEY idx_message_events_actor(actor_system,actor_user_id,created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS aurora_conversation_preferences (
                actor_system VARCHAR(8) NOT NULL, actor_user_id BIGINT UNSIGNED NOT NULL,
                conversation_ref VARCHAR(40) NOT NULL, is_pinned TINYINT(1) NOT NULL DEFAULT 0,
                is_muted TINYINT(1) NOT NULL DEFAULT 0, is_hidden TINYINT(1) NOT NULL DEFAULT 0,
                hidden_before_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                pinned_at DATETIME NULL, updated_at DATETIME NOT NULL,
                PRIMARY KEY(actor_system,actor_user_id,conversation_ref),
                KEY idx_conversation_preferences_actor(actor_system,actor_user_id,is_pinned,updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS aurora_conversation_events (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                actor_system VARCHAR(8) NOT NULL, actor_user_id BIGINT UNSIGNED NOT NULL,
                conversation_ref VARCHAR(40) NOT NULL, event_type VARCHAR(32) NOT NULL,
                created_at DATETIME NOT NULL,
                KEY idx_conversation_events_actor(actor_system,actor_user_id,created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS aurora_chat_groups (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL,
                description VARCHAR(255) NULL, created_by_system VARCHAR(8) NOT NULL,
                created_by_user_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL,
                KEY idx_chat_group_updated(updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS aurora_chat_group_members (
                group_id BIGINT UNSIGNED NOT NULL, member_system VARCHAR(8) NOT NULL,
                member_user_id BIGINT UNSIGNED NOT NULL, member_role VARCHAR(16) NOT NULL DEFAULT 'member',
                joined_at DATETIME NOT NULL, left_at DATETIME NULL,
                PRIMARY KEY(group_id,member_system,member_user_id), KEY idx_group_member(member_system,member_user_id,left_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci",
            "CREATE TABLE IF NOT EXISTS aurora_chat_group_reads (
                group_id BIGINT UNSIGNED NOT NULL, member_system VARCHAR(8) NOT NULL,
                member_user_id BIGINT UNSIGNED NOT NULL, last_read_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                read_at DATETIME NOT NULL, PRIMARY KEY(group_id,member_system,member_user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci"
        );
        foreach ($queries as $query) if (!$db->query($query)) return false;
        foreach (array('reply_to_id'=>'BIGINT UNSIGNED NULL AFTER topic_tag','message_type'=>"VARCHAR(16) NOT NULL DEFAULT 'text' AFTER reply_to_id",'group_id'=>'BIGINT UNSIGNED NULL AFTER recipient_user_id','deleted_at'=>'DATETIME NULL AFTER read_at','deleted_by_system'=>'VARCHAR(8) NULL AFTER deleted_at','deleted_by_user_id'=>'BIGINT UNSIGNED NULL AFTER deleted_by_system') as $name=>$definition) {
            $found = $db->query("SHOW COLUMNS FROM aurora_internal_messages LIKE '{$name}'");
            if ((!$found || !$found->num_rows) && !$db->query("ALTER TABLE aurora_internal_messages ADD COLUMN `{$name}` {$definition}")) return false;
        }
        foreach (array('storage_mode'=>"VARCHAR(16) NOT NULL DEFAULT 'database' AFTER size_bytes",'checksum_sha256'=>'CHAR(64) NULL AFTER storage_mode') as $name=>$definition) {
            $found = $db->query("SHOW COLUMNS FROM aurora_message_attachments LIKE '{$name}'");
            if ((!$found || !$found->num_rows) && !$db->query("ALTER TABLE aurora_message_attachments ADD COLUMN `{$name}` {$definition}")) return false;
        }
        $reactionColumn=$db->query("SHOW COLUMNS FROM aurora_message_reactions LIKE 'emoji'");
        $reactionDefinition=$reactionColumn?$reactionColumn->fetch_assoc():null;
        if($reactionDefinition&&strtolower($reactionDefinition['Type'])!=='varchar(191)'&&!$db->query("ALTER TABLE aurora_message_reactions MODIFY emoji VARCHAR(191) NOT NULL"))return false;
        $indexes = array(
            'aurora_internal_messages'=>array('idx_message_thread'=>'sender_system,sender_user_id,recipient_system,recipient_user_id,id'),
            'aurora_message_attachments'=>array('idx_attachment_message'=>'message_id'),
            'aurora_message_attachment_chunks'=>array('idx_attachment_chunks_attachment'=>'attachment_id'),
            'aurora_message_reactions'=>array('idx_reaction_message'=>'message_id'),
            'aurora_message_pins'=>array('idx_message_pins_actor'=>'actor_system,actor_user_id,created_at'),
            'aurora_message_events'=>array('idx_message_events_message'=>'message_id,created_at','idx_message_events_actor'=>'actor_system,actor_user_id,created_at'),
            'aurora_conversation_preferences'=>array('idx_conversation_preferences_actor'=>'actor_system,actor_user_id,is_pinned,updated_at'),
            'aurora_conversation_events'=>array('idx_conversation_events_actor'=>'actor_system,actor_user_id,created_at')
        );
        foreach ($indexes as $table=>$tableIndexes) foreach ($tableIndexes as $name=>$columns) {
            $found=$db->query("SHOW INDEX FROM `{$table}` WHERE Key_name='{$name}'");
            if ((!$found || !$found->num_rows) && !$db->query("CREATE INDEX `{$name}` ON `{$table}` ({$columns})")) return false;
        }
        return true;
    }

    private function failDatabase($message) { jsonResponse(array('success'=>false,'message'=>$message.' '.$this->db->error), 500); }
    /** Store Unicode emoji as ASCII hex so this also works on legacy utf8 tables. */
    private function encodeReaction($emoji)
    {
        $emoji=trim((string)$emoji);
        $emojiPattern='/^(?=[\s\S]*[\x{1F000}-\x{1FAFF}\x{1F1E6}-\x{1F1FF}\x{200D}\x{20E3}\x{2300}-\x{23FF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}])\X$/u';
        if($emoji===''||strlen($emoji)>64||!preg_match($emojiPattern,$emoji))return null;
        return 'u'.bin2hex($emoji);
    }

    private function decodeReaction($stored)
    {
        $legacy=array_search($stored,$this->reactionCodes,true);if($legacy!==false)return $legacy;
        if(strlen($stored)>1&&$stored[0]==='u'&&ctype_xdigit(substr($stored,1))&&strlen(substr($stored,1))%2===0){$decoded=pack('H*',substr($stored,1));if($decoded!==false)return $decoded;}
        return $stored;
    }

    private function recentEmojis($me)
    {
        $items=array();
        $result=$this->db->query("SELECT emoji FROM aurora_emoji_history WHERE actor_system='tms' AND actor_user_id=".(int)$me." ORDER BY last_used_at DESC,use_count DESC LIMIT 24"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_emoji_history`
        if(!$result)return $items;
        while($row=$result->fetch_assoc())$items[]=$this->decodeReaction($row['emoji']);
        return $items;
    }

    private function partner($value)
    {
        if (!preg_match('/^(tms|ems|group):(\d+)$/', (string)$value, $match)) jsonResponse(array('success'=>false,'message'=>'Cuộc trò chuyện không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        return array('system'=>$match[1], 'id'=>(int)$match[2], 'ref'=>$match[1].':'.(int)$match[2]);
    }

    private function contacts($me)
    {
        $items = array();
        $result = $this->db->query("SELECT id,full_name AS name,role,email,theater_id,avatar_updated_at,IF(avatar_path IS NULL OR avatar_path='',0,1) AS has_avatar FROM users WHERE status='active' AND role<>'customer' ORDER BY full_name,id"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `users`
        if (!$result) $this->failDatabase('Không thể đọc danh bạ TMS.');
        while ($row=$result->fetch_assoc()) {
            if ((int)$row['id']===$me) continue;
            $row['id']=(int)$row['id']; $row['system']='tms'; $row['ref']='tms:'.$row['id'];
            $row['department']='Theater Management System'; $row['has_avatar']=!empty($row['has_avatar']); $row['avatar']=null; $items[]=$row;
        }
        $result = $this->db->query("SELECT id,name,role,email,department,CASE WHEN avatar LIKE 'http://%' OR avatar LIKE 'https://%' THEN avatar ELSE NULL END AS avatar FROM ems_users WHERE status='active' ORDER BY name,id"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `ems_users`
        if (!$result) $this->failDatabase('Không thể đọc danh bạ EMS.');
        while ($row=$result->fetch_assoc()) {
            $row['id']=(int)$row['id']; $row['system']='ems'; $row['ref']='ems:'.$row['id']; $items[]=$row;
        }
        return $items;
    }

    private function requireContact($me,$partner)
    {
        if($partner['system']==='group'){
            $result=$this->db->query("SELECT g.id FROM aurora_chat_groups g JOIN aurora_chat_group_members gm ON gm.group_id=g.id WHERE g.id=".(int)$partner['id']." AND gm.member_system='tms' AND gm.member_user_id={$me} AND gm.left_at IS NULL LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_chat_groups`
            if($result&&$result->fetch_assoc())return;
            jsonResponse(array('success'=>false,'message'=>'Bạn không phải thành viên của nhóm này.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        foreach ($this->contacts($me) as $contact) if ($contact['ref']===$partner['ref']) return;
        jsonResponse(array('success'=>false,'message'=>'Tài khoản nhận không tồn tại hoặc đã ngừng hoạt động.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function groupMembers($groupId)
    {
        $result=$this->db->query("SELECT gm.member_system system,gm.member_user_id id,gm.member_role,CASE WHEN gm.member_system='tms' THEN tu.full_name ELSE eu.name END name,CASE WHEN gm.member_system='tms' THEN tu.role ELSE eu.role END role FROM aurora_chat_group_members gm LEFT JOIN users tu ON gm.member_system='tms' AND tu.id=gm.member_user_id LEFT JOIN ems_users eu ON gm.member_system='ems' AND eu.id=gm.member_user_id WHERE gm.group_id={$groupId} AND gm.left_at IS NULL ORDER BY FIELD(gm.member_role,'owner','admin','member'),name"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_chat_group_members`
        if(!$result)$this->failDatabase('Không thể đọc thành viên nhóm.');$items=array();while($row=$result->fetch_assoc()){$row['id']=(int)$row['id'];$row['ref']=$row['system'].':'.$row['id'];$items[]=$row;}return $items;
    }

    private function createGroup($me,$input)
    {
        $name=trim((string)(isset($input['name'])?$input['name']:''));$description=trim((string)(isset($input['description'])?$input['description']:''));$refs=isset($input['members'])&&is_array($input['members'])?array_values(array_unique($input['members'])):array();
        if(strlen($name)<3||strlen($name)>80)jsonResponse(array('success'=>false,'message'=>'Tên nhóm phải có từ 3 đến 80 ký tự.'),422);if(strlen($description)>240)jsonResponse(array('success'=>false,'message'=>'Mô tả nhóm không được vượt quá 240 ký tự.'),422);if(count($refs)<1||count($refs)>99)jsonResponse(array('success'=>false,'message'=>'Hãy chọn từ 1 đến 99 thành viên.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $available=array();foreach($this->contacts($me) as $contact)$available[$contact['ref']]=$contact;foreach($refs as $ref)if(!isset($available[$ref]))jsonResponse(array('success'=>false,'message'=>'Danh sách thành viên có tài khoản không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $n=$this->db->real_escape_string($name);$d=$this->db->real_escape_string($description);$this->db->query('START TRANSACTION');$ok=$this->db->query("INSERT INTO aurora_chat_groups(name,description,created_by_system,created_by_user_id,created_at,updated_at) VALUES('{$n}','{$d}','tms',{$me},NOW(),NOW())");$groupId=(int)$this->db->insert_id;$ok=$ok&&$this->db->query("INSERT INTO aurora_chat_group_members(group_id,member_system,member_user_id,member_role,joined_at) VALUES({$groupId},'tms',{$me},'owner',NOW())"); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
        foreach($refs as $ref){$member=$this->partner($ref);if($ok)$ok=$this->db->query("INSERT INTO aurora_chat_group_members(group_id,member_system,member_user_id,member_role,joined_at) VALUES({$groupId},'{$member['system']}',{$member['id']},'member',NOW())");}
        if(!$ok){$error=$this->db->error;$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể tạo nhóm: '.$error),500);}$this->db->query('COMMIT');jsonResponse(array('success'=>true,'data'=>array('ref'=>'group:'.$groupId)),201); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
    }

    private function addGroupMembers($me,$groupId,$input)
    {
        $owner=$this->db->query("SELECT 1 FROM aurora_chat_group_members WHERE group_id={$groupId} AND member_system='tms' AND member_user_id={$me} AND member_role IN('owner','admin') AND left_at IS NULL");if(!$owner||!$owner->fetch_assoc())jsonResponse(array('success'=>false,'message'=>'Chỉ chủ nhóm hoặc quản trị viên nhóm được thêm thành viên.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $refs=isset($input['members'])&&is_array($input['members'])?array_values(array_unique($input['members'])):array();if(!$refs)jsonResponse(array('success'=>false,'message'=>'Hãy chọn thành viên cần thêm.'),422);$available=array();foreach($this->contacts($me) as $contact)$available[$contact['ref']]=$contact; // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        foreach($refs as $ref){if(!isset($available[$ref]))continue;$member=$this->partner($ref);$this->db->query("INSERT INTO aurora_chat_group_members(group_id,member_system,member_user_id,member_role,joined_at,left_at) VALUES({$groupId},'{$member['system']}',{$member['id']},'member',NOW(),NULL) ON DUPLICATE KEY UPDATE left_at=NULL,joined_at=NOW()");}$this->db->query("UPDATE aurora_chat_groups SET updated_at=NOW() WHERE id={$groupId}");jsonResponse(array('success'=>true,'data'=>array('members'=>$this->groupMembers($groupId)))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function thread($me,$system,$id,$alias='m')
    {
        $p=$alias.'.';
        return "(({$p}sender_system='tms' AND {$p}sender_user_id={$me} AND {$p}recipient_system='{$system}' AND {$p}recipient_user_id={$id}) OR ({$p}sender_system='{$system}' AND {$p}sender_user_id={$id} AND {$p}recipient_system='tms' AND {$p}recipient_user_id={$me}))";
    }

    private function conversationRef($system,$id) { return $system.':'.(int)$id; }

    private function conversationPreference($me,$system,$id)
    {
        $ref=$this->db->real_escape_string($this->conversationRef($system,$id));
        $result=$this->db->query("SELECT is_pinned,is_muted,is_hidden,hidden_before_message_id FROM aurora_conversation_preferences WHERE actor_system='tms' AND actor_user_id={$me} AND conversation_ref='{$ref}' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_conversation_preferences`
        $row=$result?$result->fetch_assoc():null;
        return $row?$row:array('is_pinned'=>0,'is_muted'=>0,'is_hidden'=>0,'hidden_before_message_id'=>0);
    }

    private function summaries($me)
    {
        $items=array();
        $ref="IF(sender_system='tms' AND sender_user_id={$me},CONCAT(recipient_system,':',recipient_user_id),CONCAT(sender_system,':',sender_user_id))";
        $result=$this->db->query("SELECT latest.ref,m.id,m.content,m.message_type,m.created_at,m.sender_system,m.sender_user_id FROM (SELECT {$ref} ref,MAX(id) last_id FROM aurora_internal_messages WHERE deleted_at IS NULL AND group_id IS NULL AND ((sender_system='tms' AND sender_user_id={$me}) OR (recipient_system='tms' AND recipient_user_id={$me})) GROUP BY ref) latest JOIN aurora_internal_messages m ON m.id=latest.last_id ORDER BY m.id DESC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_internal_messages`
        if(!$result)$this->failDatabase('Không thể đọc danh sách hội thoại.');
        while($row=$result->fetch_assoc()){$row['id']=(int)$row['id'];$row['sender_user_id']=(int)$row['sender_user_id'];$row['mine']=$row['sender_system']==='tms'&&$row['sender_user_id']===$me;$row['unread_count']=0;$items[$row['ref']]=$row;}
        $result=$this->db->query("SELECT CONCAT(sender_system,':',sender_user_id) ref,COUNT(*) total FROM aurora_internal_messages WHERE deleted_at IS NULL AND recipient_system='tms' AND recipient_user_id={$me} AND read_at IS NULL GROUP BY sender_system,sender_user_id"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_internal_messages`
        if(!$result)$this->failDatabase('Không thể đọc trạng thái tin nhắn.');
        while($row=$result->fetch_assoc())if(isset($items[$row['ref']]))$items[$row['ref']]['unread_count']=(int)$row['total'];
        $result=$this->db->query("SELECT g.id,g.name,g.description,g.updated_at,COUNT(DISTINCT members.member_user_id) member_count,MAX(m.id) last_id FROM aurora_chat_groups g JOIN aurora_chat_group_members mine ON mine.group_id=g.id AND mine.member_system='tms' AND mine.member_user_id={$me} AND mine.left_at IS NULL JOIN aurora_chat_group_members members ON members.group_id=g.id AND members.left_at IS NULL LEFT JOIN aurora_internal_messages m ON m.group_id=g.id AND m.deleted_at IS NULL GROUP BY g.id ORDER BY g.updated_at DESC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_chat_groups`
        if(!$result)$this->failDatabase('Không thể đọc danh sách nhóm.');
        while($group=$result->fetch_assoc()){
            $last=null;if($group['last_id']){$message=$this->db->query("SELECT content,message_type,created_at,sender_system,sender_user_id FROM aurora_internal_messages WHERE id=".(int)$group['last_id']);$last=$message?$message->fetch_assoc():null;}
            $read=$this->db->query("SELECT last_read_message_id FROM aurora_chat_group_reads WHERE group_id=".(int)$group['id']." AND member_system='tms' AND member_user_id={$me}");$readRow=$read?$read->fetch_assoc():null;$lastRead=$readRow?(int)$readRow['last_read_message_id']:0; // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_chat_group_reads`
            $unread=$this->db->query("SELECT COUNT(*) total FROM aurora_internal_messages WHERE deleted_at IS NULL AND group_id=".(int)$group['id']." AND id>{$lastRead} AND NOT(sender_system='tms' AND sender_user_id={$me})");$unreadRow=$unread?$unread->fetch_assoc():array('total'=>0); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_internal_messages`
            $senderId=$last?(int)$last['sender_user_id']:0;$mine=$last&&$last['sender_system']==='tms'&&$senderId===$me;
            $items[]=array('ref'=>'group:'.$group['id'],'id'=>$last?(int)$group['last_id']:0,'content'=>$last?$last['content']:'Nhóm vừa được tạo','message_type'=>$last?$last['message_type']:'text','created_at'=>$last?$last['created_at']:$group['updated_at'],'sender_system'=>$last?$last['sender_system']:'system','sender_user_id'=>$senderId,'mine'=>$mine,'unread_count'=>(int)$unreadRow['total'],'group'=>array('id'=>(int)$group['id'],'name'=>$group['name'],'description'=>$group['description'],'member_count'=>(int)$group['member_count']));
        }
        $preferences=array();$result=$this->db->query("SELECT conversation_ref,is_pinned,is_muted,is_hidden,hidden_before_message_id FROM aurora_conversation_preferences WHERE actor_system='tms' AND actor_user_id={$me}"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_conversation_preferences`
        if(!$result)$this->failDatabase('Không thể đọc tùy chọn hội thoại.');
        while($row=$result->fetch_assoc())$preferences[$row['conversation_ref']]=$row;
        $visible=array();foreach($items as $item){$preference=isset($preferences[$item['ref']])?$preferences[$item['ref']]:array('is_pinned'=>0,'is_muted'=>0,'is_hidden'=>0,'hidden_before_message_id'=>0);if(!empty($preference['is_hidden'])&&(int)$item['id']<=(int)$preference['hidden_before_message_id'])continue;$item['is_pinned']=!empty($preference['is_pinned']);$item['is_muted']=!empty($preference['is_muted']);$visible[]=$item;}
        $items=$visible;usort($items, array('CommunicationController', 'compareConversationDate'));
        return array_values($items);
    }

    public static function compareConversationDate($left, $right)
    {
        if(!empty($left['is_pinned'])!==!empty($right['is_pinned']))return !empty($left['is_pinned'])?-1:1;
        return strcmp($right['created_at'], $left['created_at']);
    }

    private function messages($me,$system,$id)
    {
        $preference=$this->conversationPreference($me,$system,$id);$hiddenBefore=(int)$preference['hidden_before_message_id'];
        $condition=($system==='group'?"source.group_id={$id}":$this->thread($me,$system,$id,'source'))." AND source.id>{$hiddenBefore}";$items=array();$ids=array();
        $result=$this->db->query("SELECT m.*,a.id attachment_id,a.original_name,a.mime_type,a.size_bytes,r.content reply_content,r.message_type reply_message_type,r.sender_system reply_sender_system,CASE WHEN r.sender_system='tms' THEN rtu.full_name WHEN r.sender_system='ems' THEN reu.name ELSE NULL END reply_sender_name,CASE WHEN m.sender_system='tms' THEN tu.full_name ELSE eu.name END sender_name,EXISTS(SELECT 1 FROM aurora_message_pins pin WHERE pin.message_id=m.id AND pin.actor_system='tms' AND pin.actor_user_id={$me}) is_pinned FROM (SELECT source.* FROM aurora_internal_messages source WHERE source.deleted_at IS NULL AND {$condition} ORDER BY source.id DESC LIMIT 200) m LEFT JOIN aurora_message_attachments a ON a.message_id=m.id LEFT JOIN aurora_internal_messages r ON r.id=m.reply_to_id AND r.deleted_at IS NULL LEFT JOIN users rtu ON r.sender_system='tms' AND rtu.id=r.sender_user_id LEFT JOIN ems_users reu ON r.sender_system='ems' AND reu.id=r.sender_user_id LEFT JOIN users tu ON m.sender_system='tms' AND tu.id=m.sender_user_id LEFT JOIN ems_users eu ON m.sender_system='ems' AND eu.id=m.sender_user_id ORDER BY m.id ASC"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_message_pins`
        if(!$result)$this->failDatabase('Không thể đọc nội dung hội thoại.');
        while($row=$result->fetch_assoc()){
            $key=(int)$row['id'];$row['id']=$key;$row['sender_user_id']=(int)$row['sender_user_id'];$row['mine']=$row['sender_system']==='tms'&&$row['sender_user_id']===$me;
            $row['attachment']=$row['attachment_id']?array('id'=>(int)$row['attachment_id'],'name'=>$row['original_name'],'mime'=>$row['mime_type'],'size'=>(int)$row['size_bytes']):null;
            $row['reply']=$row['reply_to_id']?array('id'=>(int)$row['reply_to_id'],'content'=>$row['reply_content'],'type'=>$row['reply_message_type'],'sender_system'=>$row['reply_sender_system'],'sender_name'=>$row['reply_sender_name']):null;
            $row['is_pinned']=!empty($row['is_pinned']);$row['reactions']=array();$items[$key]=$row;$ids[]=$key;
        }
        if($ids){
            $result=$this->db->query("SELECT message_id,emoji,COUNT(*) total,MAX(actor_system='tms' AND actor_user_id={$me}) mine FROM aurora_message_reactions WHERE message_id IN (".implode(',',$ids).") GROUP BY message_id,emoji ORDER BY MIN(created_at)"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_message_reactions`
            if(!$result)$this->failDatabase('Không thể đọc cảm xúc tin nhắn.');
            while($row=$result->fetch_assoc()){$items[(int)$row['message_id']]['reactions'][]=array('emoji'=>$this->decodeReaction($row['emoji']),'count'=>(int)$row['total'],'mine'=>(bool)$row['mine']);}
        }
        return array_values($items);
    }

    private function prepareUpload($file)
    {
        if(!$file||!isset($file['error'])||$file['error']!==UPLOAD_ERR_OK||intval($file['size'])<1||intval($file['size'])>self::MAX_FILE_SIZE)jsonResponse(array('success'=>false,'message'=>'Tệp không hợp lệ hoặc vượt quá 25 MB.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if(empty($file['tmp_name'])||!is_uploaded_file($file['tmp_name'])||!is_readable($file['tmp_name']))jsonResponse(array('success'=>false,'message'=>'Không thể đọc dữ liệu tệp tải lên.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $mime=isset($file['type'])?$file['type']:'application/octet-stream';
        if(function_exists('finfo_open')){$f=finfo_open(FILEINFO_MIME_TYPE);if($f){$detected=finfo_file($f,$file['tmp_name']);finfo_close($f);if($detected)$mime=$detected;}}
        if(in_array(strtolower($mime),array('text/html','image/svg+xml','application/x-php','application/x-httpd-php','application/x-msdownload'),true))jsonResponse(array('success'=>false,'message'=>'Định dạng tệp này không được phép.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $origName=substr(basename(str_replace('\\','/',$file['name'])),0,255);
        $isAudioFile=strpos($mime,'audio/')===0||(in_array(strtolower($mime),array('video/webm','video/ogg','application/octet-stream'),true)&&preg_match('/\.(webm|mp3|wav|ogg|m4a|aac)$/i',$origName));
        if($isAudioFile&&stripos($origName,'.webm')!==false)$mime='audio/webm';
        return array('original'=>$origName,'path'=>$file['tmp_name'],'mime'=>$mime,'size'=>(int)$file['size'],'checksum'=>hash_file('sha256',$file['tmp_name']),'type'=>strpos($mime,'image/')===0?'image':($isAudioFile?'audio':'file'));
    }

    private function storeAttachmentChunks($attachmentId,$path)
    {
        $handle=@fopen($path,'rb');
        if(!$handle)return false;
        $statement=$this->db->prepare("INSERT INTO aurora_message_attachment_chunks(attachment_id,chunk_index,chunk_size,chunk_data,created_at) VALUES(?,?,?,?,NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `aurora_message_attachment_chunks`
        if(!$statement){fclose($handle);return false;}
        $index=0;$size=0;$blob=null;
        $statement->bind_param('iiib',$attachmentId,$index,$size,$blob);
        $ok=true;
        while(!feof($handle)){
            $chunk=fread($handle,524288);
            if($chunk===false){$ok=false;break;}
            if($chunk==='')break;
            $size=strlen($chunk);$blob=null;
            if(!$statement->send_long_data(3,$chunk)||!$statement->execute()){$ok=false;break;}
            $index++;
        }
        fclose($handle);$statement->close();
        return $ok&&$index>0;
    }

    private function react($me,$system,$id,$input)
    {
        $messageId=(int)(isset($input['message_id'])?$input['message_id']:0);
        $code=$this->encodeReaction(isset($input['emoji'])?$input['emoji']:'');
        if(!$messageId||$code===null)jsonResponse(array('success'=>false,'message'=>'Vui lòng chọn đúng một biểu tượng cảm xúc.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

        $thread=$system==='group'?"m.group_id={$id}":$this->thread($me,$system,$id);
        $message=$this->db->query("SELECT m.id FROM aurora_internal_messages m WHERE m.id={$messageId} AND m.deleted_at IS NULL AND {$thread} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_internal_messages`
        if(!$message||!$message->fetch_assoc())jsonResponse(array('success'=>false,'message'=>'Tin nhắn không thuộc cuộc trò chuyện này.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị

        $code=$this->db->real_escape_string($code);
        $exists=$this->db->query("SELECT 1 FROM aurora_message_reactions WHERE message_id={$messageId} AND actor_system='tms' AND actor_user_id={$me} AND emoji='{$code}' LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_message_reactions`
        $active=!($exists&&$exists->num_rows);
        $sql=$active
            ? "INSERT INTO aurora_message_reactions(message_id,actor_system,actor_user_id,emoji,created_at) VALUES({$messageId},'tms',{$me},'{$code}',NOW())"
            : "DELETE FROM aurora_message_reactions WHERE message_id={$messageId} AND actor_system='tms' AND actor_user_id={$me} AND emoji='{$code}'";
        if(!$this->db->query($sql))$this->failDatabase('Không thể cập nhật cảm xúc.');
        if(!$this->db->query("INSERT INTO aurora_emoji_history(actor_system,actor_user_id,emoji,use_count,last_used_at) VALUES('tms',{$me},'{$code}',1,NOW()) ON DUPLICATE KEY UPDATE use_count=use_count+1,last_used_at=NOW()"))$this->failDatabase('Không thể lưu lịch sử emoji.'); // Thêm bản ghi mới (INSERT) vào bảng `aurora_emoji_history`
        jsonResponse(array('success'=>true,'data'=>array('active'=>$active))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function pinMessage($me,$system,$id,$input)
    {
        $messageId=(int)(isset($input['message_id'])?$input['message_id']:0);
        if(!$messageId)jsonResponse(array('success'=>false,'message'=>'Tin nhắn cần ghim không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $thread=$system==='group'?"m.group_id={$id}":$this->thread($me,$system,$id);
        $message=$this->db->query("SELECT m.id FROM aurora_internal_messages m WHERE m.id={$messageId} AND m.deleted_at IS NULL AND {$thread} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_internal_messages`
        if(!$message||!$message->fetch_assoc())jsonResponse(array('success'=>false,'message'=>'Tin nhắn không tồn tại trong cuộc trò chuyện này.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $exists=$this->db->query("SELECT 1 FROM aurora_message_pins WHERE message_id={$messageId} AND actor_system='tms' AND actor_user_id={$me} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_message_pins`
        $active=!($exists&&$exists->num_rows);
        $this->db->query('START TRANSACTION'); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
        $ok=$active
            ? $this->db->query("INSERT INTO aurora_message_pins(message_id,actor_system,actor_user_id,created_at) VALUES({$messageId},'tms',{$me},NOW())")
            : $this->db->query("DELETE FROM aurora_message_pins WHERE message_id={$messageId} AND actor_system='tms' AND actor_user_id={$me}"); // Xóa bản ghi (DELETE) khỏi bảng `aurora_message_pins`
        if($ok)$ok=$this->db->query("INSERT INTO aurora_message_events(message_id,actor_system,actor_user_id,event_type,created_at) VALUES({$messageId},'tms',{$me},'".($active?'PIN':'UNPIN')."',NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `aurora_message_events`
        if(!$ok){$error=$this->db->error;$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể cập nhật trạng thái ghim: '.$error),500);}
        $this->db->query('COMMIT'); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
        jsonResponse(array('success'=>true,'data'=>array('active'=>$active))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function deleteMessage($me,$system,$id,$input)
    {
        $messageId=(int)(isset($input['message_id'])?$input['message_id']:0);
        if(!$messageId)jsonResponse(array('success'=>false,'message'=>'Tin nhắn cần xóa không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $thread=$system==='group'?"m.group_id={$id}":$this->thread($me,$system,$id);
        $message=$this->db->query("SELECT m.id,m.sender_system,m.sender_user_id FROM aurora_internal_messages m WHERE m.id={$messageId} AND m.deleted_at IS NULL AND {$thread} LIMIT 1"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_internal_messages`
        $row=$message?$message->fetch_assoc():null;
        if(!$row)jsonResponse(array('success'=>false,'message'=>'Tin nhắn không tồn tại hoặc đã được xóa.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($row['sender_system']!=='tms'||(int)$row['sender_user_id']!==$me)jsonResponse(array('success'=>false,'message'=>'Bạn chỉ có thể xóa tin nhắn do chính mình gửi.'),403); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $this->db->query('START TRANSACTION'); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
        $ok=$this->db->query("UPDATE aurora_internal_messages SET deleted_at=NOW(),deleted_by_system='tms',deleted_by_user_id={$me},updated_at=NOW() WHERE id={$messageId} AND deleted_at IS NULL"); // Cập nhật dữ liệu (UPDATE) trên bảng `aurora_internal_messages`
        if($ok)$ok=$this->db->query("DELETE FROM aurora_message_pins WHERE message_id={$messageId}"); // Xóa bản ghi (DELETE) khỏi bảng `aurora_message_pins`
        if($ok)$ok=$this->db->query("INSERT INTO aurora_message_events(message_id,actor_system,actor_user_id,event_type,created_at) VALUES({$messageId},'tms',{$me},'DELETE',NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `aurora_message_events`
        if(!$ok){$error=$this->db->error;$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể xóa tin nhắn: '.$error),500);}
        $this->db->query('COMMIT'); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
        jsonResponse(array('success'=>true,'data'=>array('id'=>$messageId))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function manageConversation($me,$system,$id,$operation)
    {
        $ref=$this->db->real_escape_string($this->conversationRef($system,$id));
        $thread=$system==='group'?"group_id={$id}":$this->thread($me,$system,$id,'aurora_internal_messages');
        $latestResult=$this->db->query("SELECT COALESCE(MAX(id),0) id FROM aurora_internal_messages WHERE deleted_at IS NULL AND {$thread}"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_internal_messages`
        if(!$latestResult)$this->failDatabase('Không thể xác định hội thoại.');$latestRow=$latestResult->fetch_assoc();$latestId=(int)$latestRow['id'];
        if($operation==='conversation_pin'||$operation==='conversation_mute'){
            $column=$operation==='conversation_pin'?'is_pinned':'is_muted';
            $preference=$this->conversationPreference($me,$system,$id);$active=empty($preference[$column]);
            $pinSql=$column==='is_pinned'?",pinned_at=".($active?'NOW()':'NULL'):'';
            $sql="INSERT INTO aurora_conversation_preferences(actor_system,actor_user_id,conversation_ref,{$column},updated_at".($column==='is_pinned'?',pinned_at':'').") VALUES('tms',{$me},'{$ref}',".($active?1:0).",NOW()".($column==='is_pinned'?($active?',NOW()':',NULL'):'').") ON DUPLICATE KEY UPDATE {$column}=".($active?1:0)."{$pinSql},updated_at=NOW()";
            if(!$this->db->query($sql))$this->failDatabase('Không thể cập nhật tùy chọn hội thoại.');
            $event=$operation==='conversation_pin'?($active?'CONVERSATION_PIN':'CONVERSATION_UNPIN'):($active?'CONVERSATION_MUTE':'CONVERSATION_UNMUTE');
            $this->db->query("INSERT INTO aurora_conversation_events(actor_system,actor_user_id,conversation_ref,event_type,created_at) VALUES('tms',{$me},'{$ref}','{$event}',NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `aurora_conversation_events`
            jsonResponse(array('success'=>true,'data'=>array('active'=>$active))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if($operation==='conversation_unread'){
            if($system==='group'){
                $incoming=$this->db->query("SELECT COALESCE(MAX(id),0) id FROM aurora_internal_messages WHERE deleted_at IS NULL AND group_id={$id} AND NOT(sender_system='tms' AND sender_user_id={$me})"); // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_internal_messages`
                $row=$incoming?$incoming->fetch_assoc():array('id'=>0);$incomingId=(int)$row['id'];
                if($incomingId>0&&!$this->db->query("INSERT INTO aurora_chat_group_reads(group_id,member_system,member_user_id,last_read_message_id,read_at) VALUES({$id},'tms',{$me},".max(0,$incomingId-1).",NOW()) ON DUPLICATE KEY UPDATE last_read_message_id=VALUES(last_read_message_id),read_at=NOW()"))$this->failDatabase('Không thể đánh dấu hội thoại chưa đọc.'); // Thêm bản ghi mới (INSERT) vào bảng `aurora_chat_group_reads`
            }else{
                $incoming=$this->db->query("SELECT id FROM aurora_internal_messages WHERE deleted_at IS NULL AND sender_system='{$system}' AND sender_user_id={$id} AND recipient_system='tms' AND recipient_user_id={$me} ORDER BY id DESC LIMIT 1");$row=$incoming?$incoming->fetch_assoc():null; // Truy vấn đọc dữ liệu (SELECT) từ bảng `aurora_internal_messages`
                if($row&&!$this->db->query("UPDATE aurora_internal_messages SET read_at=NULL,updated_at=NOW() WHERE id=".(int)$row['id']))$this->failDatabase('Không thể đánh dấu hội thoại chưa đọc.'); // Cập nhật dữ liệu (UPDATE) trên bảng `aurora_internal_messages`
            }
            $this->db->query("INSERT INTO aurora_conversation_events(actor_system,actor_user_id,conversation_ref,event_type,created_at) VALUES('tms',{$me},'{$ref}','CONVERSATION_UNREAD',NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `aurora_conversation_events`
            jsonResponse(array('success'=>true,'data'=>array('unread_count'=>1))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        if($operation==='conversation_delete'){
            $this->db->query('START TRANSACTION'); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
            $ok=$this->db->query("INSERT INTO aurora_conversation_preferences(actor_system,actor_user_id,conversation_ref,is_pinned,is_hidden,hidden_before_message_id,updated_at) VALUES('tms',{$me},'{$ref}',0,1,{$latestId},NOW()) ON DUPLICATE KEY UPDATE is_pinned=0,pinned_at=NULL,is_hidden=1,hidden_before_message_id={$latestId},updated_at=NOW()"); // Thêm bản ghi mới (INSERT) vào bảng `aurora_conversation_preferences`
            if($ok&&$system==='group')$ok=$this->db->query("INSERT INTO aurora_chat_group_reads(group_id,member_system,member_user_id,last_read_message_id,read_at) VALUES({$id},'tms',{$me},{$latestId},NOW()) ON DUPLICATE KEY UPDATE last_read_message_id=VALUES(last_read_message_id),read_at=NOW()"); // Thêm bản ghi mới (INSERT) vào bảng `aurora_chat_group_reads`
            if($ok&&$system!=='group')$ok=$this->db->query("UPDATE aurora_internal_messages SET read_at=COALESCE(read_at,NOW()),updated_at=NOW() WHERE deleted_at IS NULL AND sender_system='{$system}' AND sender_user_id={$id} AND recipient_system='tms' AND recipient_user_id={$me}"); // Cập nhật dữ liệu (UPDATE) trên bảng `aurora_internal_messages`
            if($ok)$ok=$this->db->query("INSERT INTO aurora_conversation_events(actor_system,actor_user_id,conversation_ref,event_type,created_at) VALUES('tms',{$me},'{$ref}','CONVERSATION_DELETE',NOW())"); // Thêm bản ghi mới (INSERT) vào bảng `aurora_conversation_events`
            if(!$ok){$error=$this->db->error;$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể xóa hội thoại: '.$error),500);}$this->db->query('COMMIT'); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
            jsonResponse(array('success'=>true,'data'=>array('ref'=>$this->conversationRef($system,$id),'hidden_before_message_id'=>$latestId))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        }
        jsonResponse(array('success'=>false,'message'=>'Thao tác hội thoại không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }

    private function send($me,$system,$id,$input)
    {
        $content=trim((string)(isset($input['content'])?$input['content']:''));$topic=trim((string)(isset($input['topic_tag'])?$input['topic_tag']:''));$reply=(int)(isset($input['reply_to_id'])?$input['reply_to_id']:0);$file=isset($_FILES['attachment'])?$_FILES['attachment']:null;
        $length=function_exists('mb_strlen')?mb_strlen($content,'UTF-8'):strlen($content);if($content===''&&!$file)jsonResponse(array('success'=>false,'message'=>'Hãy nhập nội dung hoặc chọn một tệp.'),422);if($length>4000)jsonResponse(array('success'=>false,'message'=>'Tin nhắn không được vượt quá 4.000 ký tự.'),422);if($topic!==''&&!in_array($topic,$this->topics,true))jsonResponse(array('success'=>false,'message'=>'Chủ đề trao đổi không hợp lệ.'),422); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($reply){$thread=$system==='group'?"m.group_id={$id}":$this->thread($me,$system,$id);$result=$this->db->query("SELECT m.id FROM aurora_internal_messages m WHERE m.id={$reply} AND m.deleted_at IS NULL AND {$thread} LIMIT 1");if(!$result||!$result->fetch_assoc())jsonResponse(array('success'=>false,'message'=>'Tin nhắn trả lời không hợp lệ.'),422);}
        $upload=$file?$this->prepareUpload($file):null;$c=$this->db->real_escape_string($content);$t=$this->db->real_escape_string($topic);$type=$upload?$upload['type']:'text';$this->db->query('START TRANSACTION'); // Bắt đầu giao dịch ACID MySQL InnoDB (đảm bảo toàn vẹn dữ liệu)
        $groupId=$system==='group'?$id:'NULL';$recipient=$system==='group'?'group':$system;$ok=$this->db->query("INSERT INTO aurora_internal_messages(sender_system,sender_user_id,recipient_system,recipient_user_id,group_id,content,topic_tag,reply_to_id,message_type,created_at,updated_at) VALUES('tms',{$me},'{$recipient}',{$id},{$groupId},'{$c}','{$t}',".($reply?$reply:'NULL').",'{$type}',NOW(),NOW())");$messageId=(int)$this->db->insert_id;if($ok&&$system==='group')$ok=$this->db->query("UPDATE aurora_chat_groups SET updated_at=NOW() WHERE id={$id}"); // Thêm bản ghi mới (INSERT) vào bảng `aurora_internal_messages`
        if($ok&&$upload){$o=$this->db->real_escape_string($upload['original']);$m=$this->db->real_escape_string($upload['mime']);$checksum=$this->db->real_escape_string($upload['checksum']);$ok=$this->db->query("INSERT INTO aurora_message_attachments(message_id,original_name,stored_name,mime_type,size_bytes,storage_mode,checksum_sha256,created_at) VALUES({$messageId},'{$o}','','{$m}',{$upload['size']},'database','{$checksum}',NOW())");if($ok)$ok=$this->storeAttachmentChunks((int)$this->db->insert_id,$upload['path']);}
        if(!$ok){$error=$this->db->error;$this->db->query('ROLLBACK');jsonResponse(array('success'=>false,'message'=>'Không thể gửi tin nhắn: '.$error),500);}
        $this->db->query('COMMIT');$ref=$this->db->real_escape_string($this->conversationRef($system,$id));$this->db->query("UPDATE aurora_conversation_preferences SET is_hidden=0,updated_at=NOW() WHERE actor_system='tms' AND actor_user_id={$me} AND conversation_ref='{$ref}'");jsonResponse(array('success'=>true,'data'=>array('id'=>$messageId)),201); // Xác nhận lưu chính thức toàn bộ thay đổi của giao dịch ACID vào CSDL
    }

    public function download()
    {
        $user=requireAdmin();if(!self::ensureSchema($this->db))$this->failDatabase('Không thể chuẩn bị dữ liệu tệp.');$id=(int)(isset($_GET['id'])?$_GET['id']:0);$me=(int)$user['id'];
        $result=$this->db->query("SELECT a.* FROM aurora_message_attachments a JOIN aurora_internal_messages m ON m.id=a.message_id WHERE a.id={$id} AND m.deleted_at IS NULL AND (((m.sender_system='tms' AND m.sender_user_id={$me}) OR (m.recipient_system='tms' AND m.recipient_user_id={$me})) OR (m.group_id IS NOT NULL AND EXISTS(SELECT 1 FROM aurora_chat_group_members gm WHERE gm.group_id=m.group_id AND gm.member_system='tms' AND gm.member_user_id={$me} AND gm.left_at IS NULL))) LIMIT 1");$row=$result?$result->fetch_assoc():null;if(!$row)jsonResponse(array('success'=>false,'message'=>'Không tìm thấy tệp hoặc bạn không có quyền truy cập.'),404); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $chunks=$this->db->query("SELECT chunk_data FROM aurora_message_attachment_chunks WHERE attachment_id=".(int)$row['id']." ORDER BY chunk_index");if(!$chunks||!$chunks->num_rows)jsonResponse(array('success'=>false,'message'=>'Dữ liệu tệp không tồn tại trong aurora_db.'),404);$name=str_replace(array("\r","\n",'"'),'',basename($row['original_name']));$lowerMime=strtolower($row['mime_type']);$isAudioExt=preg_match('/\.(webm|mp3|wav|ogg|m4a|aac)$/i',$name)===1;$preview=(in_array($lowerMime,array('image/jpeg','image/png','image/gif','image/webp','audio/mpeg','audio/wav','audio/ogg','audio/webm','audio/mp4','audio/x-m4a','audio/aac','video/webm','video/ogg'),true)||$isAudioExt)&&!empty($_GET['preview']);$outMime=($preview&&$isAudioExt&&in_array($lowerMime,array('video/webm','application/octet-stream'),true))?'audio/webm':$row['mime_type']; // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        header('X-Content-Type-Options: nosniff');header('Cache-Control: private, max-age=300');header('Accept-Ranges: bytes');header('Content-Security-Policy: default-src \'none\'; sandbox');header('Content-Type: '.$outMime);header('Content-Length: '.(int)$row['size_bytes']);header('Content-Disposition: '.($preview?'inline':'attachment')."; filename*=UTF-8''".rawurlencode($name));while($chunk=$chunks->fetch_assoc())echo $chunk['chunk_data'];exit;
    }

    public function handle($method)
    {
        $user=requireAdmin();$me=(int)$user['id'];if(!self::ensureSchema($this->db))$this->failDatabase('Không thể khởi tạo kênh trao đổi trong aurora_db.');
        $adminController=new AdminController($this->db);
        if($method==='GET')$adminController->requireRbacPermission('communications','view');
        if($method==='GET'&&empty($_GET['partner']))jsonResponse(array('success'=>true,'data'=>array('contacts'=>$this->contacts($me),'conversations'=>$this->summaries($me),'recent_emojis'=>$this->recentEmojis($me)))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        $input=$method==='GET'?$_GET:requestJson();
        if($method==='POST'){
            $operation=isset($input['operation'])?(string)$input['operation']:'';
            $permissionAction='create';
            if(in_array($operation,array('react','pin','add_members','conversation_pin','conversation_mute','conversation_unread'),true))$permissionAction='update';
            if(in_array($operation,array('delete','conversation_delete'),true))$permissionAction='delete';
            $adminController->requireRbacPermission('communications',$permissionAction);
        }else if($method==='PUT')$adminController->requireRbacPermission('communications','view');
        if($method==='POST'&&isset($input['operation'])&&$input['operation']==='create_group')$this->createGroup($me,$input);$partner=$this->partner(isset($input['partner'])?$input['partner']:'');$this->requireContact($me,$partner);$system=$this->db->real_escape_string($partner['system']);$id=(int)$partner['id'];
        if($method==='POST'&&isset($input['operation'])&&$input['operation']==='add_members'&&$system==='group')$this->addGroupMembers($me,$id,$input);
        if($method==='GET')jsonResponse(array('success'=>true,'data'=>array('items'=>$this->messages($me,$system,$id),'members'=>$system==='group'?$this->groupMembers($id):array()))); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
        if($method==='PUT'){if($system==='group'){$last=$this->db->query("SELECT COALESCE(MAX(id),0) id FROM aurora_internal_messages WHERE group_id={$id} AND deleted_at IS NULL")->fetch_assoc();$lastId=(int)$last['id'];if(!$this->db->query("INSERT INTO aurora_chat_group_reads(group_id,member_system,member_user_id,last_read_message_id,read_at) VALUES({$id},'tms',{$me},{$lastId},NOW()) ON DUPLICATE KEY UPDATE last_read_message_id=VALUES(last_read_message_id),read_at=NOW()"))$this->failDatabase('Không thể cập nhật trạng thái đã đọc.');}else if(!$this->db->query("UPDATE aurora_internal_messages SET read_at=COALESCE(read_at,NOW()),updated_at=NOW() WHERE deleted_at IS NULL AND sender_system='{$system}' AND sender_user_id={$id} AND recipient_system='tms' AND recipient_user_id={$me} AND read_at IS NULL"))$this->failDatabase('Không thể cập nhật trạng thái đã đọc.');jsonResponse(array('success'=>true));}
        if($method==='POST'&&isset($input['operation'])&&$input['operation']==='react')$this->react($me,$system,$id,$input);
        if($method==='POST'&&isset($input['operation'])&&$input['operation']==='pin')$this->pinMessage($me,$system,$id,$input);
        if($method==='POST'&&isset($input['operation'])&&$input['operation']==='delete')$this->deleteMessage($me,$system,$id,$input);
        if($method==='POST'&&isset($input['operation'])&&in_array($input['operation'],array('conversation_pin','conversation_mute','conversation_unread','conversation_delete'),true))$this->manageConversation($me,$system,$id,$input['operation']);
        if($method==='POST')$this->send($me,$system,$id,$input);
        jsonResponse(array('success'=>false,'message'=>'Phương thức không được hỗ trợ.'),405); // Trả kết quả định dạng JSON về cho giao diện Frontend hiển thị
    }
}
