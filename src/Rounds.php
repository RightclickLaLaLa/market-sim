<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;

/** 一局制：開局時記下每個人的總資產當起點，結束時比誰的報酬率最高。用真實時間計時。 */
final class Rounds {
    public const MINUTES = [0, 3, 5, 10, 15, 20, 30]; // 0 = 管理員手動結束
    public const MANUAL_MAX_HOURS = 12;
    public const SHOWN_MINUTES = 10;                  // 結束後頒獎台顯示多久
    public const SETTLE_BATCHES = 24;                 // 結算時參考最後幾次報價（約 2 分鐘）
    public function __construct(private Db $db) {}

    public function start(int $userId, int $minutes, DateTimeImmutable $wall): void {
        if (!in_array($minutes, self::MINUTES, true)) throw new GameError('一局要選手動結束或 ' . implode('、', array_filter(self::MINUTES)) . ' 分鐘。', 'invalid_round');
        if ($this->running($wall)) throw new GameError('這一局還沒結束。', 'round_running', 409);
        $this->settle($wall);
        $this->db->run('INSERT INTO game_rounds(started_by,starts_at,ends_at,manual_end,first_order_id) SELECT ?,?,?,?,COALESCE(MAX(id),0) FROM orders',
            [$userId, stamp($wall), stamp($wall->modify($minutes ? "+$minutes minutes" : '+' . self::MANUAL_MAX_HOURS . ' hours')), (int)!$minutes]);
        $this->db->run('INSERT INTO round_entries(round_id,membership_id,start_equity_cents,start_grants_cents)
            SELECT ?,membership_id,equity_cents,grants_cents FROM v_account_equity WHERE competition_id=1 AND bot_kind IS NULL AND is_demo=0 AND username IS NOT NULL AND equity_cents>0', [$this->db->lastInsertId()]);
    }

    /** 中途加入的玩家：從起始資金開始算。 */
    public function joined(int $membershipId, int $cash, DateTimeImmutable $wall): void {
        if ($round = $this->running($wall)) $this->db->insert('round_entries', ['round_id' => $round['id'], 'membership_id' => $membershipId, 'start_equity_cents' => $cash]);
    }

    public function stop(DateTimeImmutable $wall): void {
        $round = $this->running($wall) ?? throw new GameError('現在沒有進行中的一局。', 'no_round', 409);
        $this->db->run('UPDATE game_rounds SET ends_at=? WHERE id=?', [stamp(max($wall, utc($round['starts_at'])->modify('+1 second'))), $round['id']]);
    }

    /** 背景程式呼叫：時間到就把名次寫進資料庫，只會寫一次。 */
    public function settle(DateTimeImmutable $wall): bool {
        if (!$this->due($wall)) return false;
        return $this->db->tx(function () use ($wall): bool {
            $this->db->lockMarket();
            if (!$round = $this->due($wall)) return false;
            foreach ($this->live($round, true) as $e) $this->db->run('UPDATE round_entries SET profit_cents=?,final_rank=? WHERE round_id=? AND membership_id=?', [$e['profit_cents'], $e['place'], $round['id'], $e['membership_id']]);
            $this->db->run('DELETE FROM round_entries WHERE round_id=? AND final_rank IS NULL', [$round['id']]);
            $this->db->run('UPDATE game_rounds SET settled_at=? WHERE id=?', [stamp($wall), $round['id']]);
            return true;
        });
    }

    /** 進行中或剛結束的一局；$ranking 用來取名字和大頭貼。 */
    public function view(array $ranking, DateTimeImmutable $wall): ?array {
        $round = $this->db->row('SELECT * FROM game_rounds WHERE is_final=0 AND ends_at>? ORDER BY id DESC LIMIT 1', [stamp($wall->modify('-' . self::SHOWN_MINUTES . ' minutes'))]);
        if (!$round) return null;
        $finished = $round['settled_at'] !== null;
        $entries = $finished ? $this->db->rows('SELECT *,final_rank place FROM round_entries WHERE round_id=? AND final_rank IS NOT NULL ORDER BY final_rank,membership_id', [$round['id']]) : $this->live($round);
        $players = array_column($ranking, null, 'membership_id');
        $standings = [];
        foreach ($entries as $e) {
            if (!$p = $players[$e['membership_id']] ?? null) continue;
            $standings[] = ['place' => $e['place'], 'user_id' => $p['user_id'], 'name' => $p['name'], 'avatar' => $p['avatar'], 'profit_cents' => (int)$e['profit_cents'], 'return_pct' => round($e['profit_cents'] * 100 / $e['start_equity_cents'], 3)];
        }
        return ['id' => $round['id'], 'number' => $this->db->value('SELECT COUNT(*) FROM game_rounds WHERE id<=? AND starts_at>=?', [$round['id'], stamp(taipeiDay($wall))]) ?: 1,
            'starts_at' => iso($round['starts_at']), 'ends_at' => iso($round['ends_at']), 'manual' => (bool)$round['manual_end'], 'finished' => $finished, 'standings' => $standings];
    }

    /**
     * 即時排名：獲利 = 現在總資產 − 起始總資產 − 這段期間管理員發的錢。沒動過的人不列入。
     * 結算（$final）時多一道保護：持股用「最新價和最後 2 分鐘均價較低者」、空單用較高者，最後幾秒拉抬或打壓沒有用。
     */
    private function live(array $round, bool $final = false): array {
        return $this->db->rows("WITH recent AS (SELECT p.symbol,ROUND(AVG(p.price_cents)) avg_cents FROM prices p
                    JOIN (SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT " . self::SETTLE_BATCHES . ") b ON b.id=p.batch_id GROUP BY p.symbol),
                haircut AS (SELECT x.membership_id,SUM(x.cents) cents FROM (
                    SELECT h.membership_id,h.quantity*(LEAST(q.price_cents,r.avg_cents)-q.price_cents) cents FROM positions h JOIN v_latest_quotes q USING(symbol) JOIN recent r USING(symbol)
                    UNION ALL SELECT s.membership_id,s.quantity*(q.price_cents-GREATEST(q.price_cents,r.avg_cents)) FROM short_positions s JOIN v_latest_quotes q USING(symbol) JOIN recent r USING(symbol)) x GROUP BY x.membership_id)
            SELECT *,RANK() OVER (ORDER BY profit_cents*1e0/start_equity_cents DESC) place FROM (
                SELECT e.membership_id,e.start_equity_cents,a.equity_cents+IF(?,COALESCE(h.cents,0),0)-e.start_equity_cents-(a.grants_cents-e.start_grants_cents) profit_cents
                FROM round_entries e JOIN v_account_equity a USING(membership_id) JOIN users u ON u.id=a.user_id LEFT JOIN haircut h ON h.membership_id=e.membership_id
                WHERE e.round_id=? AND (u.last_seen_at>=? OR EXISTS (SELECT 1 FROM orders o WHERE o.membership_id=e.membership_id AND o.id>? AND o.source='user'))) t
            WHERE profit_cents<>0 ORDER BY place,membership_id", [(int)$final, $round['id'], stamp(utc($round['starts_at'])->modify('-60 seconds')), $round['first_order_id']]);
    }

    private function open(): ?array { return $this->db->row('SELECT * FROM game_rounds WHERE is_final=0 AND settled_at IS NULL ORDER BY id DESC LIMIT 1'); }
    private function running(DateTimeImmutable $wall): ?array { $r = $this->open(); return $r && $wall < utc($r['ends_at']) ? $r : null; }
    private function due(DateTimeImmutable $wall): ?array { $r = $this->open(); return $r && $wall >= utc($r['ends_at']) ? $r : null; }
}
