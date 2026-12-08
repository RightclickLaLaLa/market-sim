<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Administrator cash grants and member balance overview.
 * Grants increase invested basis (initial_cash + grants), never investment return.
 */
final class AdminFunding {
    public function __construct(private PDO $db) {}

    public function summary(int $actor, DateTimeImmutable $now): array {
        $this->db->beginTransaction();
        try {
            $this->requireAdmin($actor, false);
            // Single set-based query via v_account_equity (eliminates per-member short_positions N+1 and includes margin loans).
            $members = $this->db->query(
                'SELECT username, name, user_id, membership_id, cash_cents, initial_cash_cents,
                        holdings_value_cents, margin_loan_cents, grants_cents, equity_cents
                 FROM v_account_equity
                 WHERE competition_id = 1 AND is_demo = 0 AND username IS NOT NULL
                 ORDER BY username'
            )->fetchAll(PDO::FETCH_ASSOC);

            foreach ($members as &$member) {
                foreach (['user_id', 'membership_id', 'cash_cents', 'initial_cash_cents', 'holdings_value_cents', 'margin_loan_cents', 'grants_cents', 'equity_cents'] as $field) {
                    $member[$field] = (int)$member[$field];
                }
            }
            unset($member);

            $grantRows = $this->db->query(
                'SELECT g.id, u.username, u.name, a.username AS actor_username, g.amount_cents, g.reason, g.created_at
                 FROM admin_grants g
                 JOIN memberships m ON m.id = g.membership_id
                 JOIN users u ON u.id = m.user_id
                 JOIN users a ON a.id = g.actor_user_id
                 WHERE m.competition_id = 1
                 ORDER BY g.id DESC'
            )->fetchAll(PDO::FETCH_ASSOC);

            $grants = array_map(fn(array $row): array => $this->grantView($row), $grantRows);
            $this->db->commit();
            return ['members' => $members, 'grants' => $grants];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function grant(int $actor, string $username, int $amountCents, string $reason, string $key, DateTimeImmutable $now): array {
        $this->db->beginTransaction();
        try {
            // Match TradingEngine lock order (competitions -> users -> memberships) to prevent deadlocks.
            $comp = $this->db->query(
                'SELECT id, status, starts_at, ends_at FROM competitions WHERE id = 1 FOR UPDATE'
            )->fetch(PDO::FETCH_ASSOC);
            $this->requireAdmin($actor, true);

            $username = strtolower(trim($username));
            $reason = trim($reason);
            $this->validateGrantInput($username, $amountCents, $reason, $key);

            $hash = hash('sha256', json_encode([$username, $amountCents, $reason], JSON_THROW_ON_ERROR));
            $existing = $this->findExistingGrant($actor, $key);
            if ($existing) {
                if ($existing['request_hash'] !== $hash) {
                    throw new GameError('相同識別碼已用於其他發放內容。', 'key_conflict', 409);
                }
                $this->db->commit();
                return $this->grantView($existing);
            }

            $utc = new DateTimeZone('UTC');
            if (!$comp || $comp['status'] !== 'active' || MarketWindow::hasEnded($comp, $now)) {
                throw new GameError('競賽已結束，無法發放。', 'competition_closed', 409);
            }
            if ($now < new DateTimeImmutable($comp['starts_at'], $utc)) {
                throw new GameError('競賽尚未開始。', 'competition_not_started', 409);
            }

            $member = $this->lockRecipient($username);
            if (!$member) {
                throw new GameError('此正式帳號尚未參賽。', 'recipient_not_joined', 409);
            }

            $stamp = $now->setTimezone($utc)->format('Y-m-d H:i:s');
            $balance = (int)$member['cash_cents'] + $amountCents;

            $this->db->prepare(
                'INSERT INTO admin_grants(actor_user_id, membership_id, amount_cents, reason, idempotency_key, request_hash, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$actor, $member['id'], $amountCents, $reason, $key, $hash, $stamp]);
            $grantId = (int)$this->db->lastInsertId();

            $this->db->prepare('UPDATE memberships SET cash_cents = ? WHERE id = ?')->execute([$balance, $member['id']]);
            $this->db->prepare(
                "INSERT INTO cash_ledger(membership_id, grant_id, entry_type, delta_cents, balance_after_cents)
                 VALUES (?, ?, 'admin_grant', ?, ?)"
            )->execute([$member['id'], $grantId, $amountCents, $balance]);

            $this->db->commit();
            return $this->grantView([
                'id' => $grantId,
                'username' => $username,
                'amount_cents' => $amountCents,
                'reason' => $reason,
                'created_at' => $stamp,
            ]);
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function validateGrantInput(string $username, int $amountCents, string $reason, string $key): void {
        if (!preg_match('/^.{1,40}$/usD', $username) || preg_match('/\p{Cc}/u', $username)) {
            throw new GameError('名稱須為 1–40 個字，且不可包含控制字元。', 'invalid_username');
        }
        if ($amountCents < 100 || $amountCents > 10000000) {
            throw new GameError('每筆發放須為 1 至 100,000 元。', 'invalid_amount');
        }
        if (!preg_match('/^.{2,200}$/usD', $reason) || preg_match('/[\x00-\x1f\x7f]/u', $reason)) {
            throw new GameError('原因須為 2 至 200 字元。', 'invalid_reason');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/D', $key)) {
            throw new GameError('請求識別碼格式不正確。', 'invalid_key');
        }
    }

    private function findExistingGrant(int $actor, string $key): ?array {
        $q = $this->db->prepare(
            'SELECT g.id, g.amount_cents, g.reason, g.request_hash, g.created_at, u.username
             FROM admin_grants g
             JOIN memberships m ON m.id = g.membership_id
             JOIN users u ON u.id = m.user_id
             WHERE g.actor_user_id = ? AND g.idempotency_key = ?'
        );
        $q->execute([$actor, $key]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function lockRecipient(string $username): ?array {
        $q = $this->db->prepare(
            'SELECT m.id, m.cash_cents
             FROM memberships m
             JOIN users u ON u.id = m.user_id
             WHERE m.competition_id = 1 AND u.username = ? AND u.is_demo = 0 AND u.username IS NOT NULL
             FOR UPDATE'
        );
        $q->execute([$username]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function requireAdmin(int $actor, bool $lock = false): void {
        $q = $this->db->prepare(
            "SELECT id FROM users WHERE id = ? AND role = 'admin' AND is_demo = 0 AND username IS NOT NULL" . ($lock ? ' FOR UPDATE' : '')
        );
        $q->execute([$actor]);
        if (!$q->fetch()) {
            throw new GameError('只有管理員可以使用此功能。', 'admin_required', 403);
        }
    }

    private function grantView(array $row): array {
        $result = [
            'id' => (int)$row['id'],
            'username' => $row['username'],
            'amount_cents' => (int)$row['amount_cents'],
            'reason' => $row['reason'],
            'created_at' => (new DateTimeImmutable($row['created_at'], new DateTimeZone('UTC')))->format(DATE_ATOM),
        ];
        foreach (['name', 'actor_username'] as $field) {
            if (array_key_exists($field, $row)) {
                $result[$field] = $row[$field];
            }
        }
        return $result;
    }
}
