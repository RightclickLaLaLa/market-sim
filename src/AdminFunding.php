<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;

/** 管理員發錢。發的錢算成本金，不算投資獲利，所以不影響報酬率排名。 */
final class AdminFunding {
    private const GRANTS = 'SELECT g.*,u.username,u.name,a.username actor_username FROM admin_grants g JOIN memberships m ON m.id=g.membership_id JOIN users u ON u.id=m.user_id JOIN users a ON a.id=g.actor_user_id';
    public function __construct(private Db $db) {}

    public function summary(int $actor): array {
        Check::admin($this->db, $actor);
        $members = $this->db->rows('SELECT username,name,user_id,membership_id,cash_cents,initial_cash_cents,holdings_value_cents,margin_loan_cents,grants_cents,equity_cents
            FROM v_account_equity WHERE competition_id=1 AND is_demo=0 AND username IS NOT NULL ORDER BY username');
        foreach ($members as &$m) foreach ($m as $k => $v) if (str_ends_with($k, '_cents')) $m[$k] = (int)$v;
        return ['members' => $members, 'grants' => array_map($this->view(...), $this->db->rows(self::GRANTS . ' ORDER BY g.id DESC'))];
    }

    public function grant(int $actor, string $username, int $amount, string $reason, string $key, DateTimeImmutable $now): array {
        return $this->db->tx(function () use ($actor, $username, $amount, $reason, $key, $now): array {
            $comp = $this->db->lockMarket();
            Check::admin($this->db, $actor);
            $username = strtolower(trim($username));
            Users::checkUsername($username);
            if ($amount < 100 || $amount > 10000000) throw new GameError('每筆要在 1 到 100,000 元之間。', 'invalid_amount');
            $reason = Check::reason($reason);
            Check::key($key);
            $hash = hash('sha256', json([$username, $amount, $reason]));
            $find = fn() => $this->db->row(self::GRANTS . ' WHERE g.actor_user_id=? AND g.idempotency_key=?', [$actor, $key]);
            if ($existing = $find()) {
                Check::sameRequest($existing, $hash);
                return $this->view($existing);
            }
            Check::open($comp, $now);
            $member = $this->db->row('SELECT m.id,m.cash_cents FROM memberships m JOIN users u ON u.id=m.user_id WHERE m.competition_id=1 AND u.username=? AND u.is_demo=0', [$username])
                ?? throw new GameError('這個帳號還沒加入競賽。', 'recipient_not_joined', 409);

            // 三步一起成功：記錄發放 → 加現金 → 寫總帳
            $balance = $member['cash_cents'] + $amount;
            $grant = $this->db->insert('admin_grants', ['actor_user_id' => $actor, 'membership_id' => $member['id'], 'amount_cents' => $amount, 'reason' => $reason, 'idempotency_key' => $key, 'request_hash' => $hash, 'created_at' => stamp($now)]);
            $this->db->run('UPDATE memberships SET cash_cents=? WHERE id=?', [$balance, $member['id']]);
            $this->db->insert('cash_ledger', ['membership_id' => $member['id'], 'grant_id' => $grant, 'entry_type' => 'admin_grant', 'delta_cents' => $amount, 'balance_after_cents' => $balance]);
            return $this->view($find());
        });
    }

    private function view(array $g): array {
        return ['created_at' => iso($g['created_at'])] + array_intersect_key($g, array_flip(['id', 'username', 'name', 'actor_username', 'amount_cents', 'reason']));
    }
}
