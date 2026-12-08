<?php
declare(strict_types=1);
namespace MarketSim;

/** 建立資料庫：資料表 → 觸發器 → 檢視表。可以重複執行，不會動到資料。 */
final class Schema {
    public static function migrate(Db $db): void {
        self::createTables($db);
        self::dropCode($db);
        self::runFile($db, 'triggers.sql');
        self::runFile($db, 'views.sql');
    }

    public static function createTables(Db $db): void { self::runFile($db, 'schema.sql'); }

    /** 刪掉所有觸發器與函式（更新時整批重建，不會漏掉改過的）。 */
    public static function dropCode(Db $db): void {
        foreach ($db->rows('SELECT TRIGGER_NAME name FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()') as $t) $db->exec("DROP TRIGGER `{$t['name']}`");
        foreach ($db->rows('SELECT ROUTINE_TYPE type, ROUTINE_NAME name FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()') as $r) $db->exec("DROP {$r['type']} `{$r['name']}`");
    }

    /** 測試用：整個重建。只允許名稱以 _test 結尾的資料庫。 */
    public static function resetTest(Db $db): void { self::clearTest($db, 'DROP'); self::migrate($db); }

    /** 測試用：清空所有資料。 */
    public static function truncateTest(Db $db): void { self::clearTest($db, 'TRUNCATE'); AuthLimits::resetFile(); }

    private static function clearTest(Db $db, string $how): void {
        if (!str_ends_with((string)$db->value('SELECT DATABASE()'), '_test')) throw new \RuntimeException('This requires a _test database.');
        $db->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($db->rows("SELECT TABLE_NAME name FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'") as $t) $db->exec("$how TABLE `{$t['name']}`");
        $db->exec('SET FOREIGN_KEY_CHECKS=1');
    }

    /** 每一段都以行首的 CREATE 開頭，照這個切開後逐一執行。 */
    private static function runFile(Db $db, string $file): void {
        $sql = preg_replace('/--\s.*$/m', '', (string)file_get_contents(dirname(__DIR__) . '/database/' . $file));
        foreach (preg_split('/^(?=CREATE )/m', $sql) as $statement) if (trim($statement) !== '') $db->exec($statement);
    }
}
