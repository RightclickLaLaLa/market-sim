<?php
declare(strict_types=1);
function migrateFundingSchema(PDO $db): void {
    $endColumn=$db->query("SHOW COLUMNS FROM competitions LIKE 'ends_at'")->fetch(PDO::FETCH_ASSOC);
    if($endColumn&&$endColumn['Null']!=='YES')$db->exec('ALTER TABLE competitions MODIFY ends_at DATETIME NULL');
    $identityColumn=$db->query("SHOW COLUMNS FROM users LIKE 'username'")->fetch(PDO::FETCH_ASSOC);
    if($identityColumn&&strtolower($identityColumn['Type'])!=='varchar(40)')$db->exec('ALTER TABLE users MODIFY username VARCHAR(40) NULL');
    if(!$db->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch())$db->exec("ALTER TABLE users ADD COLUMN role ENUM('player','admin') NOT NULL DEFAULT 'player'");
    if(!$db->query("SHOW COLUMNS FROM memberships LIKE 'initial_cash_cents'")->fetch()){
        $db->exec('ALTER TABLE memberships ADD COLUMN initial_cash_cents BIGINT NULL');
        $db->exec('UPDATE memberships m SET initial_cash_cents=COALESCE((SELECT SUM(l.delta_cents) FROM cash_ledger l WHERE l.membership_id=m.id AND l.order_id IS NULL),10000000)');
        $db->exec('ALTER TABLE memberships MODIFY initial_cash_cents BIGINT NOT NULL DEFAULT 10000000');
    }
    if(!$db->query("SHOW COLUMNS FROM cash_ledger LIKE 'grant_id'")->fetch())$db->exec('ALTER TABLE cash_ledger ADD COLUMN grant_id BIGINT UNSIGNED NULL UNIQUE');
    if(!$db->query("SHOW COLUMNS FROM cash_ledger LIKE 'entry_type'")->fetch()){
        $db->exec("ALTER TABLE cash_ledger ADD COLUMN entry_type ENUM('initial','trade','admin_grant') NOT NULL DEFAULT 'trade'");
        $db->exec("UPDATE cash_ledger SET entry_type='initial' WHERE order_id IS NULL AND grant_id IS NULL");
    }
    $adminSchema=dirname(__DIR__).'/database/admin-schema.sql';
    if(is_file($adminSchema)){
        $db->exec(file_get_contents($adminSchema));
        $exists=$db->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='cash_ledger' AND COLUMN_NAME='grant_id' AND REFERENCED_TABLE_NAME='admin_grants'")->fetchColumn();
        if(!$exists)$db->exec('ALTER TABLE cash_ledger ADD CONSTRAINT fk_ledger_grant FOREIGN KEY(grant_id) REFERENCES admin_grants(id)');
    }
    $db->exec('UPDATE competitions SET initial_cash_cents=10000000 WHERE id=1 AND initial_cash_cents<>10000000');
}
