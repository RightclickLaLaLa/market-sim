<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** 資料庫連線。全站的 SQL 都走這五個方法，參數一律用 ? 帶入（防 SQL 注入）。 */
final class Db extends PDO {
    /** 查多列。 */
    public function rows(string $sql, array $args = []): array {
        $q = $this->prepare($sql);
        $q->execute($args);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 查一列，沒有就是 null。 */
    public function row(string $sql, array $args = []): ?array { return $this->rows($sql, $args)[0] ?? null; }

    /** 查一個值（第一列第一欄），沒有就是 null。 */
    public function value(string $sql, array $args = []): mixed {
        $row = $this->row($sql, $args);
        return $row ? reset($row) : null;
    }

    /** 寫入，回傳影響的列數。 */
    public function run(string $sql, array $args = []): int {
        $q = $this->prepare($sql);
        $q->execute($args);
        return $q->rowCount();
    }

    /** 新增一列，回傳新的 id。 */
    public function insert(string $table, array $values): int {
        $this->run("INSERT INTO $table(" . implode(',', array_keys($values)) . ') VALUES(' . implode(',', array_fill(0, count($values), '?')) . ')', array_values($values));
        return (int)$this->lastInsertId();
    }

    /** 交易：全部成功才寫入，中途出錯就全部復原。已經在交易裡就直接執行。 */
    public function tx(callable $work): mixed {
        if ($this->inTransaction()) return $work();
        $this->beginTransaction();
        try {
            $result = $work();
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->inTransaction()) $this->rollBack();
            throw $e;
        }
    }

    /** 鎖住整個市場再動作：下單、報價、發錢都排隊執行，所以不會互相打架。 */
    public function lockMarket(): ?array { return $this->row('SELECT * FROM competitions WHERE id=1 FOR UPDATE'); }
}

/** 資料庫裡的時間字串 → 時間物件（資料庫一律存 UTC）。 */
function utc(string $stamp): DateTimeImmutable { return new DateTimeImmutable($stamp, new DateTimeZone('UTC')); }
/** 時間物件 → 存進資料庫的字串。 */
function stamp(DateTimeImmutable $at, string $format = 'Y-m-d H:i:s'): string { return $at->setTimezone(new DateTimeZone('UTC'))->format($format); }
/** 資料庫時間字串 → 給網頁用的 ISO 格式。 */
function iso(?string $stamp): ?string { return $stamp === null ? null : utc(substr($stamp, 0, 19))->format(DATE_ATOM); }
/** 加上排隊等鎖花掉的時間，這樣輪到時才截止的就會被擋下。 */
function afterWait(DateTimeImmutable $at, int $started): DateTimeImmutable { return $at->modify('+' . intdiv(hrtime(true) - $started, 1000) . ' microseconds'); }
/** 台北某一天的開始。 */
function taipeiDay(DateTimeImmutable $at): DateTimeImmutable { return $at->setTimezone(new DateTimeZone('Asia/Taipei'))->setTime(0, 0); }
function json(mixed $value): string { return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); }
