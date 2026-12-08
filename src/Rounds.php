<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Timed or manually ended classroom rounds: every active player starts at 0% return,
 * regardless of prior gains, and the highest return on starting equity wins.
 */
final class Rounds {
    /** 0 = open-ended (administrator ends manually); positive = fixed duration in minutes. */
    public const MINUTES = [0, 3, 5, 10, 15, 20, 30];
    public const MANUAL_MAX_HOURS = 12;
    /** Finished rounds remain visible in snapshots and on /screen.php for this long. */
    public const SHOWN_MINUTES = 10;
    private const COLUMNS = 'id, started_by, starts_at, ends_at, settled_at, manual_end, first_order_id';

    public function __construct(private PDO $db) {}

    public static function migrate(PDO $db): void {
        foreach (preg_split('/^--;;\s*$/m', file_get_contents(dirname(__DIR__).'/database/rounds.sql')) as $sql) {
            if (trim($sql) !== '') {
                $db->exec($sql);
            }
        }
        if (!$db->query("SHOW COLUMNS FROM game_rounds LIKE 'manual_end'")->fetch()) {
            $db->exec("ALTER TABLE game_rounds ADD COLUMN manual_end TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: ends when admin clicks stop', ADD CONSTRAINT rounds_manual_flag CHECK (manual_end IN (0, 1))");
        }
        if (!$db->query("SHOW INDEX FROM game_rounds WHERE Key_name = 'ends_at'")->fetch()) {
            $db->exec('ALTER TABLE game_rounds ADD INDEX ends_at (ends_at)');
        }
    }

    /** Starts a new round inside the caller's locked transaction. */
    public function start(int $userId, int $minutes, DateTimeImmutable $wall): void {
        if (!in_array($minutes, self::MINUTES, true)) {
            $timed = implode('、', array_filter(self::MINUTES));
            throw new GameError("一局時間須為手動結束或 {$timed} 分鐘。", 'invalid_round', 422);
        }
        $open = $this->openRound();
        if ($open && $wall < $this->utc($open['ends_at'])) {
            throw new GameError('這一局還沒結束。', 'round_running', 409);
        }
        if ($open) {
            $this->finalizeRound($open, $wall);
        }

        $manual = $minutes === 0 ? 1 : 0;
        $endsAt = $manual ? $wall->modify('+' . self::MANUAL_MAX_HOURS . ' hours') : $wall->modify("+{$minutes} minutes");
        $this->run(
            'INSERT INTO game_rounds(started_by, starts_at, ends_at, manual_end, first_order_id)
             SELECT ?, ?, ?, ?, COALESCE(MAX(id), 0) FROM orders',
            [$userId, $this->sql($wall), $this->sql($endsAt), $manual]
        );
        $roundId = (int)$this->db->lastInsertId();

        $this->run(
            'INSERT INTO round_entries(round_id, membership_id, start_equity_cents, start_grants_cents)
             SELECT ?, membership_id, equity_cents, grants_cents
             FROM v_account_equity
             WHERE competition_id = 1 AND bot_kind IS NULL AND is_demo = 0 AND username IS NOT NULL AND equity_cents > 0',
            [$roundId]
        );
    }

    /** Enrolls a player who joins mid-round with their initial cash as baseline. */
    public function joined(int $membershipId, int $cashCents, DateTimeImmutable $wall): void {
        $open = $this->openRound();
        if (!$open || $wall >= $this->utc($open['ends_at'])) {
            return;
        }
        $this->run(
            'INSERT IGNORE INTO round_entries(round_id, membership_id, start_equity_cents, start_grants_cents) VALUES (?, ?, ?, 0)',
            [$open['id'], $membershipId, $cashCents]
        );
    }

    /** Ends the active round immediately; the worker writes final ranks on the next settle(). */
    public function stop(DateTimeImmutable $wall): void {
        $open = $this->openRound();
        if (!$open || $wall >= $this->utc($open['ends_at'])) {
            throw new GameError('現在沒有進行中的一局。', 'no_round', 409);
        }
        $minEnd = $this->utc($open['starts_at'])->modify('+1 second');
        $this->run('UPDATE game_rounds SET ends_at = ? WHERE id = ?', [$this->sql(max($wall, $minEnd)), $open['id']]);
    }

    /** Worker tick: settles any finished round exactly once under the market lock. */
    public function settle(DateTimeImmutable $wall): bool {
        if (!$this->dueRound($wall)) {
            return false;
        }
        $this->db->beginTransaction();
        try {
            $this->db->query('SELECT id FROM competitions WHERE id = 1 FOR UPDATE')->fetchAll();
            $due = $this->dueRound($wall);
            if ($due) {
                $this->finalizeRound($due, $wall);
            }
            $this->db->commit();
            return $due !== null;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Public snapshot view of the active or recently finished round, or null when idle.
     * @param list<array> $ranking rows from GameService::rankings()
     */
    public function view(array $ranking, DateTimeImmutable $wall): ?array {
        $cutoff = $this->sql($wall->modify('-' . self::SHOWN_MINUTES . ' minutes'));
        $round = $this->rows('SELECT ' . self::COLUMNS . ' FROM game_rounds WHERE ends_at > ? ORDER BY id DESC LIMIT 1', [$cutoff])[0] ?? null;
        if (!$round) {
            return null;
        }

        $midnight = $wall->setTimezone(new DateTimeZone('Asia/Taipei'))->setTime(0, 0);
        $playersByMember = array_column($ranking, null, 'membership_id');
        $entries = $round['settled_at'] !== null
            ? $this->rows('SELECT membership_id, start_equity_cents, profit_cents, final_rank AS place FROM round_entries WHERE round_id = ? AND final_rank IS NOT NULL ORDER BY final_rank, membership_id', [$round['id']])
            : $this->liveStandings($round);

        $standings = [];
        foreach ($entries as $entry) {
            $player = $playersByMember[$entry['membership_id']] ?? null;
            if (!$player) {
                continue;
            }
            $standings[] = [
                'place'        => (int)$entry['place'],
                'user_id'      => (int)$player['user_id'],
                'name'         => $player['name'],
                'avatar'       => $player['avatar'] ?? null,
                'profit_cents' => (int)$entry['profit_cents'],
                'return_pct'   => round($entry['profit_cents'] * 100 / $entry['start_equity_cents'], 3),
            ];
        }

        $roundNumber = (int)$this->rows(
            'SELECT COUNT(*) AS n FROM game_rounds WHERE id <= ? AND starts_at >= ?',
            [$round['id'], $this->sql($midnight)]
        )[0]['n'] ?: 1;

        return [
            'id'        => (int)$round['id'],
            'number'    => $roundNumber,
            'starts_at' => $this->utc($round['starts_at'])->format(DATE_ATOM),
            'ends_at'   => $this->utc($round['ends_at'])->format(DATE_ATOM),
            'manual'    => (bool)($round['manual_end'] ?? 0),
            'finished'  => $round['settled_at'] !== null,
            'standings' => $standings,
        ];
    }

    /** Live rankings of active participants whose equity changed (excludes idle 0% accounts). */
    private function liveStandings(array $round): array {
        $seenCutoff = $this->sql($this->utc($round['starts_at'])->modify('-60 seconds'));
        return $this->rows(
            "WITH current_profit AS (
                SELECT e.membership_id, e.start_equity_cents,
                       a.equity_cents - e.start_equity_cents - (a.grants_cents - e.start_grants_cents) AS profit_cents
                FROM round_entries e
                JOIN v_account_equity a ON a.membership_id = e.membership_id
                JOIN users u ON u.id = a.user_id
                WHERE e.round_id = ?
                  AND (u.last_seen_at >= ?
                       OR EXISTS (SELECT 1 FROM orders o WHERE o.membership_id = e.membership_id AND o.id > ? AND o.source = 'user'))
            )
            SELECT membership_id, start_equity_cents, profit_cents,
                   RANK() OVER (ORDER BY profit_cents * 1e0 / start_equity_cents DESC) AS place
            FROM current_profit
            WHERE profit_cents <> 0
            ORDER BY place, membership_id",
            [$round['id'], $seenCutoff, $round['first_order_id']]
        );
    }

    private function finalizeRound(array $round, DateTimeImmutable $wall): void {
        foreach ($this->liveStandings($round) as $entry) {
            $this->run(
                'UPDATE round_entries SET profit_cents = ?, final_rank = ? WHERE round_id = ? AND membership_id = ?',
                [$entry['profit_cents'], $entry['place'], $round['id'], $entry['membership_id']]
            );
        }
        $this->run('UPDATE game_rounds SET settled_at = ? WHERE id = ?', [$this->sql($wall), $round['id']]);
    }

    private function openRound(): ?array {
        return $this->rows('SELECT ' . self::COLUMNS . ' FROM game_rounds WHERE settled_at IS NULL ORDER BY id DESC LIMIT 1')[0] ?? null;
    }

    private function dueRound(DateTimeImmutable $wall): ?array {
        $open = $this->openRound();
        return $open && $wall >= $this->utc($open['ends_at']) ? $open : null;
    }

    private function utc(string $stamp): DateTimeImmutable {
        return new DateTimeImmutable($stamp, new DateTimeZone('UTC'));
    }

    private function sql(DateTimeImmutable $at): string {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function run(string $sql, array $args): void {
        $this->db->prepare($sql)->execute($args);
    }

    private function rows(string $sql, array $args = []): array {
        $q = $this->db->prepare($sql);
        $q->execute($args);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
}
