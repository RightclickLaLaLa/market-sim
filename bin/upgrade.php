<?php
declare(strict_types=1);
// 一次性升級：舊版資料庫（44 張表）搬到新版（26 張表）。bin/setup.php 發現舊表時會自動執行。
// 做法：舊表改名成 old_*，建立新表，搬資料，對帳無誤才刪掉舊表；中途出錯就把舊表改回原名。
// 正式站升級完成後，這個檔案可以刪掉。
use MarketSim\{Db, IntegrityAudit, Schema};

function upgradeOldDatabase(Db $db): void {
    $tables = fn() => array_column($db->rows("SELECT TABLE_NAME t FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'"), 't');
    $columns = fn(string $t) => array_column($db->rows('SELECT COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$t]), 'c');
    $old = $tables();
    $rename = fn(array $names, string $from, string $to) => $db->exec('RENAME TABLE ' . implode(',', array_map(fn($t) => "`$from$t` TO `$to$t`", $names)));
    foreach ($db->rows('SELECT TABLE_NAME v FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE()') as $v) $db->exec("DROP VIEW `{$v['v']}`");
    Schema::dropCode($db);
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    $rename($old, '', 'old_');
    try {
        Schema::createTables($db);
        // 名字和舊表一樣的欄位直接搬；不一樣的列在這裡。competitions 最後才搬，還在執行的舊行情程式就不會寫進來。
        $special = [
            'users' => ['bot_kind' => '(SELECT kind FROM old_market_bots WHERE user_id=o.id)', 'avatar_mime' => '(SELECT mime FROM old_user_avatars WHERE user_id=o.id)', 'avatar_bytes' => '(SELECT bytes FROM old_user_avatars WHERE user_id=o.id)'],
            'orders' => ['source' => "IF(source='bot','user',source)"],
            'trade_instructions' => ['time_in_force' => "COALESCE(time_in_force,IF(order_type='limit','ROD','IOC'))"],
            'companies' => ['shares_outstanding' => 'COALESCE(shares_outstanding,100000000)', 'volatility_pct' => 'COALESCE(volatility_pct,100)'],
            'game_events' => ['created_at' => 'COALESCE((SELECT created_at FROM old_market_interventions WHERE event_id=o.id),generation_slot)'],
        ];
        $new = array_diff($tables(), array_map(fn($t) => "old_$t", $old));
        foreach ([...array_diff($new, ['competitions']), 'competitions'] as $t) {
            if (!in_array($t, $old, true) || $t === 'price_bars_1h') continue; // 時 K 由 bin/setup.php 從分 K 重建
            $map = $special[$t] ?? [];
            foreach (array_intersect($columns($t), $columns("old_$t")) as $c) $map[$c] ??= "`$c`";
            $db->run("INSERT INTO `$t`(" . implode(',', array_map(fn($c) => "`$c`", array_keys($map))) . ') SELECT ' . implode(',', $map) . " FROM `old_$t` o");
            if ($db->value("SELECT COUNT(*) FROM `$t`") !== $db->value("SELECT COUNT(*) FROM `old_$t`")) throw new RuntimeException("row count differs: $t");
        }
        // 合併成一張的表
        $db->exec('UPDATE game_events e JOIN old_market_interventions i ON i.event_id=e.id SET e.actor_user_id=i.actor_user_id,e.api_key_id=i.api_key_id,e.idempotency_key=i.idempotency_key,e.request_hash=i.request_hash,
            e.reason=i.reason,e.cancelled_at=i.cancelled_at,e.cancelled_by_user_id=i.cancelled_by_user_id,e.cancel_reason=i.cancel_reason');
        $db->exec('INSERT INTO price_bars(competition_id,symbol,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside,volume,fills)
            SELECT competition_id,symbol,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside,COALESCE(volume,0),COALESCE(fills,0) FROM old_price_bars_1m LEFT JOIN old_fill_volume_1m USING(competition_id,symbol,bucket_at)');
        $db->exec("INSERT INTO audit_log(category,user_id,api_key_id,order_id,meta,created_at) SELECT * FROM (
            SELECT 'login' category,user_id,NULL api_key_id,NULL order_id,JSON_OBJECT('kind',kind,'device',device) meta,created_at FROM old_login_log
            UNION ALL SELECT 'agent',user_id,api_key_id,order_id,JSON_OBJECT('resource',resource,'method',method,'status_code',status_code),created_at FROM old_agent_audit
            UNION ALL SELECT 'role',user_id,NULL,NULL,JSON_OBJECT('previous_role',previous_role,'new_role',new_role,'source',source),created_at FROM old_admin_role_audit
            UNION ALL SELECT 'clock',actor_user_id,NULL,NULL,JSON_OBJECT('old_rate',old_rate,'new_rate',new_rate,'reason',reason,'real_at',CAST(real_at AS CHAR),'sim_at',CAST(sim_at AS CHAR)),real_at FROM old_market_clock_changes) a ORDER BY created_at");
        $db->exec("INSERT INTO oauth_store(id,kind,client_id,source,payload,created_at) SELECT client_id,'client',client_id,source,JSON_OBJECT('client_name',client_name,'redirect_uris',redirect_uris),created_at FROM old_oauth_clients");
        Schema::migrate($db);
        if ($bad = array_filter(IntegrityAudit::run($db))) echo 'Integrity audit found existing differences: ', json_encode($bad), "\n";
    } catch (Throwable $e) {
        $db->exec('DROP TABLE IF EXISTS ' . implode(',', array_map(fn($t) => "`$t`", array_diff($tables(), array_map(fn($t) => "old_$t", $old)) ?: ['_none'])));
        $rename($old, 'old_', '');
        throw $e;
    }
    $db->exec('DROP TABLE ' . implode(',', array_map(fn($t) => "`old_$t`", $old)));
    $db->exec('SET FOREIGN_KEY_CHECKS=1');
    echo 'Upgraded ', count($old), ' old tables to ', count($tables()), " tables.\n";
}
