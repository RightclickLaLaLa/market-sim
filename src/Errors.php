<?php
declare(strict_types=1);
namespace MarketSim;

/** 使用者看得到的錯誤：中文訊息、給程式看的代號、HTTP 狀態碼。 */
final class GameError extends \RuntimeException {
    public function __construct(string $message, public string $tag, public int $status = 422) { parent::__construct($message); }
}

/** 撮合時某一方無法交割：告訴撮合引擎要取消哪一張委託。 */
final class FillRejected extends \RuntimeException {
    public function __construct(public int $instructionId, public GameError $error) { parent::__construct($error->getMessage()); }
}

/** 走勢圖要的資料點太多，建議改用較大的間隔。 */
final class HistoryIntervalError extends \RuntimeException {
    public string $tag = 'interval_too_fine';
    public int $status = 422;
    public function __construct(public int $suggestedInterval) { parent::__construct('間隔太密了，縮短時間範圍，或把間隔加大。'); }
}

interface EventProvider {
    public function generate(\DateTimeImmutable $now, ?string $scope = null, ?string $sentiment = null): array;
}

/** 各功能共用的輸入檢查。 */
final class Check {
    public static function reason(string $reason, int $max = 200): string {
        $reason = trim($reason);
        if (!preg_match("/^.{2,$max}$/usD", $reason) || preg_match('/[\x00-\x1f\x7f]/u', $reason)) throw new GameError("原因要寫 2 到 $max 個字。", 'invalid_reason');
        return $reason;
    }

    /** 防重複送出的識別碼：同一個識別碼送兩次只會執行一次。 */
    public static function key(mixed $key): string {
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/D', $key)) throw new GameError('請求識別碼要是 8–64 個英數字、_ 或 -。', 'invalid_key');
        return $key;
    }

    /** 同一個識別碼不能用在不同內容。 */
    public static function sameRequest(array $row, string $hash): void {
        if ($row['request_hash'] !== $hash) throw new GameError('這個識別碼已經用在別的內容。', 'key_conflict', 409);
    }

    public static function admin(Db $db, int $userId): void {
        if (!$db->row("SELECT id FROM users WHERE id=? AND role='admin' AND is_demo=0 AND username IS NOT NULL", [$userId])) throw new GameError('這個功能只有管理員能用。', 'admin_required', 403);
    }

    public static function player(Db $db, int $userId): void {
        if (!$db->row('SELECT id FROM users WHERE id=? AND is_demo=0 AND username IS NOT NULL', [$userId])) throw new GameError('要用註冊過的帳號。', 'registration_required', 403);
    }

    /** 競賽要在進行中。 */
    public static function open(?array $competition, \DateTimeImmutable $now): void {
        if (!$competition || MarketWindow::hasEnded($competition, $now)) throw new GameError('這場競賽結束了，不能再加入或交易。', 'competition_closed', 409);
        if ($now < utc($competition['starts_at'])) throw new GameError('競賽還沒開始。', 'competition_not_started', 409);
    }
}
