<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Admin/Agent market news interventions stored directly on game_events (actor_user_id IS NOT NULL).
 * Market lock serializes publication, cancellation, quota checks and the quote worker.
 */
final class MarketInterventions {
    public const SITE_KEY_LABEL = '網站「發布消息」按鈕';
    public function __construct(private PDO $db, private array $market) {}

    public function readiness(int $userId, int $keyId, DateTimeImmutable $now): array {
        try {
            $this->authorize($userId, $keyId, false);
            $this->policy($this->one('SELECT status,starts_at,ends_at,last_tick_at,worker_heartbeat_at,clock_rate FROM competitions WHERE id=1'), $userId, $now);
            return [];
        } catch (GameError $e) {
            return [$e->tag];
        }
    }

    public function listOwn(int $userId, ?string $idempotencyKey = null, ?DateTimeImmutable $now = null): array {
        $this->authorize($userId, null, false);
        $args = [$userId];
        $where = 'e.actor_user_id=?';
        if ($idempotencyKey !== null) {
            $this->validKey($idempotencyKey);
            $where .= ' AND e.idempotency_key=?';
            $args[] = $idempotencyKey;
        }
        return $this->listing($where, $args, $now ?? \utcNow());
    }

    public function listAdmin(int $userId, ?DateTimeImmutable $now = null): array {
        $this->authorize($userId, null, false);
        return $this->listing('e.actor_user_id IS NOT NULL', [], $now ?? \utcNow());
    }

    private function listing(string $where, array $args, DateTimeImmutable $now): array {
        $stamp = $this->stamp($now);
        $open = $this->all($this->select() . " WHERE $where AND e.cancelled_at IS NULL AND e.expires_at>? ORDER BY e.created_at DESC, e.id DESC", [...$args, $stamp]);
        $done = $this->all($this->select() . " WHERE $where AND (e.cancelled_at IS NOT NULL OR e.expires_at<=?) ORDER BY e.created_at DESC, e.id DESC LIMIT 100", [...$args, $stamp]);
        return array_map(fn($r) => $this->view($r, $now), [...$open, ...$done]);
    }

    public function preview(int $userId, int $keyId, array $input, DateTimeImmutable $now): array {
        return $this->tx(function () use ($userId, $keyId, $input, $now): array {
            $this->authorize($userId, $keyId, false);
            $n = $this->normalize($input);
            $existing = $this->existing($userId, $n);
            if (!$existing) {
                $c = $this->one('SELECT status,starts_at,ends_at,last_tick_at,worker_heartbeat_at,clock_rate FROM competitions WHERE id=1');
                $this->policy($c, $userId, $now);
            }
            [$min, $max] = $this->range($n);
            $direct = $this->direct($n);
            $affected = $direct;
            if ($n['scope'] === 'company' && $n['sentiment'] !== 'neutral' && isset($this->market['rivals'][$n['target_id']])) {
                $affected[] = $this->market['rivals'][$n['target_id']]['symbol'];
            }
            return [
                'preview_only' => true, 'valid' => true, 'normalized_event' => $n,
                'impact_range_bps' => [$min, $max], 'direct_symbols' => $direct, 'affected_symbols' => $affected,
                'existing_intervention' => $existing ? $this->view($existing, $now) : null,
                'warnings' => ['Publication revalidates permissions, market readiness and quotas. Preview allocates no event or random impact.'],
            ];
        });
    }

    public function publish(int $userId, int $keyId, array $input, DateTimeImmutable $now): array {
        $started = hrtime(true);
        $n = $this->normalize($input);
        return $this->tx(function () use ($userId, $keyId, $n, $now, $started): array {
            $c = $this->one('SELECT status,starts_at,ends_at,last_tick_at,worker_heartbeat_at,clock_rate FROM competitions WHERE id=1 FOR UPDATE');
            $u = $this->authorize($userId, $keyId, true);
            $existing = $this->existing($userId, $n);
            if ($existing) return $this->view($existing, $now);
            $now = $now->modify('+' . intdiv(hrtime(true) - $started, 1000000000) . ' seconds');
            $this->policy($c, $userId, $now);
            [$min, $max] = $this->range($n);
            $impact = random_int($min, $max);
            $bytes = random_bytes(16);
            $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
            $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
            $hex = bin2hex($bytes);
            $id = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
            $active = (new DateTimeImmutable('@' . ((intdiv($now->getTimestamp(), 5) + 1) * 5)))->setTimezone(new DateTimeZone('UTC'));
            $expires = $active->modify('+' . $n['duration_seconds'] . ' seconds');
            $direct = $this->direct($n);
            $affected = $direct;
            $effects = array_map(fn($s) => ['symbol' => $s, 'impact_bps' => $impact, 'kind' => 'direct'], $direct);
            $rivals = [];
            if ($n['scope'] === 'company' && $impact !== 0 && isset($this->market['rivals'][$n['target_id']])) {
                $r = $this->market['rivals'][$n['target_id']];
                $rivals[$r['symbol']] = -(int)round($impact * $r['ratio_bps'] / 10000);
                $effects[] = ['symbol' => $r['symbol'], 'impact_bps' => $rivals[$r['symbol']], 'kind' => 'competitor'];
                $affected[] = $r['symbol'];
            }
            $event = array_intersect_key($n, array_flip(['scope', 'target_id', 'sentiment', 'strength', 'title', 'duration_seconds'])) + [
                'id' => $id, 'source' => 'admin_agent', 'trigger' => 'admin_agent', 'actor_name' => $u['name'],
                'rule_version' => MarketRules::EVENT_VERSION,
                'target_name' => match ($n['scope']) { 'market' => '全市場', 'sector' => $this->market['sectors'][$n['target_id']], 'company' => $this->market['companies'][$n['target_id']]['name'] },
                'impact_bps' => $impact, 'effects' => $effects, 'direct_symbols' => $direct, 'affected_symbols' => $affected, 'rival_impacts' => $rivals,
                'duration_ticks' => intdiv($n['duration_seconds'], 5), 'tick_seconds' => 5,
                'created_at' => $now->format(DATE_ATOM), 'active_at' => $active->format(DATE_ATOM), 'expires_at' => $expires->format(DATE_ATOM),
            ];
            $stampNow = $this->stamp($now);
            $this->run(
                'INSERT INTO game_events(id,competition_id,payload,active_at,expires_at,generation_slot,generation_kind,actor_user_id,api_key_id,idempotency_key,request_hash,reason,created_at)
                 VALUES(?,1,?,?,?,?,?,?,?,?,?,?,?)',
                [$id, json_encode($event, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $this->stamp($active), $this->stamp($expires), $stampNow, 'admin_agent:' . $id, $userId, $keyId, $n['idempotency_key'], $this->hash($n), $n['reason'], $stampNow]
            );
            foreach ($effects as $effect) {
                $this->run('INSERT INTO event_impacts(event_id,symbol,impact_bps) VALUES(?,?,?)', [$id, $effect['symbol'], $effect['impact_bps']]);
            }
            return $this->view($this->one($this->select() . ' WHERE e.id=?', [$id]), $now);
        });
    }

    public function publishFromSite(int $userId, string $target, string $sentiment, string $idempotencyKey, DateTimeImmutable $now): array {
        $this->authorize($userId, null, false);
        $this->validKey($idempotencyKey);
        $scope = $target === 'all' ? 'market' : 'company';
        if (!in_array($sentiment, ['positive', 'negative'], true) || ($scope === 'company' && !isset($this->market['companies'][$target]))) {
            throw new GameError('消息對象或方向不正確。', 'invalid_event');
        }
        $titles = $this->market['templates'][$scope][$sentiment]['high'];
        $pick = crc32($idempotencyKey);
        $title = str_replace(['{target}', '{pct}'], [$this->market['companies'][$target]['name'] ?? '', (string)(16 + intdiv($pick, count($titles)) % 25)], $titles[$pick % count($titles)]);
        $key = $this->one('SELECT id FROM api_keys WHERE user_id=? AND label=? AND scope=? AND revoked_at IS NULL ORDER BY id LIMIT 1', [$userId, self::SITE_KEY_LABEL, 'market_events'])
            ?? (new ApiKeys($this->db))->create($userId, self::SITE_KEY_LABEL, 'market_events')['key'];
        $before = $this->one('SELECT payload FROM game_events WHERE actor_user_id=? AND idempotency_key=?', [$userId, $idempotencyKey]);
        $seconds = $before ? (int)json_decode($before['payload'], true)['duration_seconds'] : (GameService::isLively($this->one('SELECT lively_until FROM competitions WHERE id=1'), $now) ? 30 : 60);
        try {
            return $this->publish($userId, (int)$key['id'], ['scope' => $scope, 'target_id' => $target, 'sentiment' => $sentiment, 'strength' => 'high', 'title' => $title, 'reason' => '管理員在網站發布', 'duration_seconds' => $seconds, 'idempotency_key' => $idempotencyKey], $now);
        } catch (GameError $e) {
            throw new GameError(match ($e->tag) {
                'event_cooldown' => '兩則消息要間隔 30 秒，請稍候再發布。',
                'actor_event_limit', 'market_event_limit' => '同時進行的消息太多，請等前面的消息結束。',
                'worker_offline', 'stale_market' => '行情暫停更新，恢復後才能發布消息。',
                'competition_closed', 'competition_not_started' => '市場未開放，無法發布消息。',
                default => $e->getMessage(),
            }, $e->tag, $e->status);
        }
    }

    public function cancel(int $userId, ?int $keyId, string $eventId, string $reason, DateTimeImmutable $now, bool $adminOverride = false): array {
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $eventId)) throw new GameError('Invalid event ID.', 'invalid_event');
        $reason = $this->text($reason, 5, 300);
        $started = hrtime(true);
        return $this->tx(function () use ($userId, $keyId, $eventId, $reason, $now, $adminOverride, $started): array {
            $this->one('SELECT id FROM competitions WHERE id=1 FOR UPDATE');
            if (!$adminOverride && $keyId === null) throw new GameError('Event key required.', 'insufficient_scope', 403);
            $this->authorize($userId, $adminOverride ? null : $keyId, true);
            $r = $this->one($this->select() . ' WHERE e.id=? AND e.actor_user_id IS NOT NULL', [$eventId]);
            if (!$r || (!$adminOverride && (int)$r['actor_user_id'] !== $userId)) throw new GameError('Event not found.', 'event_not_found', 404);
            $now = $now->modify('+' . intdiv(hrtime(true) - $started, 1000000000) . ' seconds');
            if ($r['cancelled_at'] === null && $this->date($r['expires_at']) > $now) {
                $stamp = $this->stamp($now);
                $expiry = max($this->date($r['active_at']), min($this->date($r['expires_at']), $now));
                $event = json_decode($r['payload'], true, 512, JSON_THROW_ON_ERROR);
                $event['expires_at'] = $expiry->format(DATE_ATOM);
                $event['cancelled_at'] = $now->format(DATE_ATOM);
                $event['status'] = 'cancelled';
                $this->run('UPDATE game_events SET expires_at=?, payload=?, cancelled_at=?, cancelled_by_user_id=?, cancel_reason=? WHERE id=?', [$this->stamp($expiry), json_encode($event, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $stamp, $userId, $reason, $eventId]);
                $r = $this->one($this->select() . ' WHERE e.id=?', [$eventId]);
            }
            return $this->view($r, $now);
        });
    }

    private function authorize(int $userId, ?int $keyId, bool $lock): array {
        if ($keyId !== null) {
            $k = $this->one('SELECT id, scope, revoked_at FROM api_keys WHERE id=? AND user_id=?' . ($lock ? ' FOR UPDATE' : ''), [$keyId, $userId]);
            if (!$k || $k['revoked_at'] !== null) throw new GameError('Inactive key.', 'invalid_token', 401);
            if ($k['scope'] !== 'market_events') throw new GameError('Market event scope required.', 'insufficient_scope', 403);
        }
        $u = $this->one('SELECT id, name, role, is_demo, username FROM users WHERE id=?' . ($lock ? ' FOR UPDATE' : ''), [$userId]);
        if (!$u || $u['role'] !== 'admin' || $u['is_demo'] || $u['username'] === null) throw new GameError('Administrator role required.', 'admin_required', 403);
        return $u;
    }

    private function policy(?array $c, int $userId, DateTimeImmutable $now): void {
        if (!$c || $c['status'] !== 'active' || MarketWindow::hasEnded($c, $now)) throw new GameError('Market closed.', 'competition_closed', 409);
        if ($now < $this->date($c['starts_at'])) throw new GameError('Market not started.', 'competition_not_started', 409);
        if ($c['worker_heartbeat_at'] === null || abs($now->getTimestamp() - $this->date($c['worker_heartbeat_at'])->getTimestamp()) > 8 * MarketClock::rate($c)) throw new GameError('Worker offline.', 'worker_offline', 409);
        $b = $this->one('SELECT slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1');
        if (!$b || $now->getTimestamp() - $this->date($b['slot_at'])->getTimestamp() > MarketClock::seconds($c, MarketRules::STALE_QUOTE_SECONDS) || $now->getTimestamp() - $this->date($c['last_tick_at'])->getTimestamp() > MarketClock::seconds($c, MarketRules::STALE_QUOTE_SECONDS)) throw new GameError('Stale market.', 'stale_market', 409);
        $last = $this->one('SELECT created_at FROM game_events WHERE actor_user_id=? ORDER BY created_at DESC LIMIT 1', [$userId]);
        if ($last && $now->getTimestamp() - $this->date($last['created_at'])->getTimestamp() < MarketClock::seconds($c ?? [], 30)) throw new GameError('Wait thirty seconds between publications.', 'event_cooldown', 429);
        $q = $this->one('SELECT COUNT(*) AS total, COALESCE(SUM(actor_user_id=?),0) AS own FROM game_events WHERE competition_id=1 AND actor_user_id IS NOT NULL AND cancelled_at IS NULL AND expires_at>?', [$userId, $this->stamp($now)]);
        if ((int)$q['own'] >= 3) throw new GameError('Actor event quota reached.', 'actor_event_limit', 409);
        if ((int)$q['total'] >= 5) throw new GameError('Global event quota reached.', 'market_event_limit', 409);
    }

    private function normalize(array $input): array {
        $fields = ['scope', 'target_id', 'sentiment', 'strength', 'title', 'reason', 'duration_seconds', 'idempotency_key'];
        if (array_diff(array_keys($input), [...$fields, 'action'])) throw new GameError('Unknown event fields.', 'invalid_event');
        $n = [];
        foreach ($fields as $f) $n[$f] = $input[$f] ?? null;
        if (!in_array($n['scope'], ['market', 'sector', 'company'], true) || !is_string($n['target_id']) || !match ($n['scope']) {
            'market' => $n['target_id'] === 'all',
            'sector' => isset($this->market['sectors'][$n['target_id']]),
            'company' => isset($this->market['companies'][$n['target_id']]),
        }) throw new GameError('Invalid event target.', 'invalid_event');
        if (!in_array($n['sentiment'], ['positive', 'negative', 'neutral'], true) || !in_array($n['strength'], $n['sentiment'] === 'neutral' ? ['none'] : ['low', 'medium', 'high'], true) || !is_int($n['duration_seconds']) || $n['duration_seconds'] < 15 || $n['duration_seconds'] > 120 || $n['duration_seconds'] % 5 !== 0) throw new GameError('Invalid event direction, strength or duration.', 'invalid_event');
        $n['title'] = $this->text($n['title'], 6, 140);
        $n['reason'] = $this->text($n['reason'], 5, 300);
        $this->validKey($n['idempotency_key']);
        return $n;
    }

    private function text(mixed $v, int $min, int $max): string { if (!is_string($v) || !preg_match('/^.{'.$min.','.$max.'}$/usD', trim($v)) || preg_match('/[\x00-\x1f\x7f]/u', $v)) throw new GameError('Invalid event text.', 'invalid_event'); return trim($v); }
    private function validKey(mixed $v): void { if (!is_string($v) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/D', $v)) throw new GameError('Invalid idempotency key.', 'invalid_key'); }
    private function range(array $n): array { [$a, $b] = match ($n['strength']) { 'none' => [0, 0], 'low' => [10, 25], 'medium' => [26, 60], 'high' => [61, 100] }; return $n['sentiment'] === 'negative' ? [-$b, -$a] : [$a, $b]; }
    private function direct(array $n): array { $out = []; foreach ($this->market['companies'] as $s => $c) if ($n['scope'] === 'market' || ($n['scope'] === 'sector' && $c['sector'] === $n['target_id']) || ($n['scope'] === 'company' && $s === $n['target_id'])) $out[] = $s; return $out; }
    private function existing(int $userId, array $n): ?array { $r = $this->one($this->select() . ' WHERE e.actor_user_id=? AND e.idempotency_key=?', [$userId, $n['idempotency_key']]); if ($r && $r['request_hash'] !== $this->hash($n)) throw new GameError('Key used with different content.', 'key_conflict', 409); return $r; }
    private function hash(array $n): string { return hash('sha256', json_encode($n, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)); }
    private function select(): string { return 'SELECT e.id AS event_id, e.actor_user_id, e.api_key_id, e.idempotency_key, e.request_hash, e.reason, e.created_at, e.cancelled_at, e.cancelled_by_user_id, e.cancel_reason, e.payload, e.active_at, e.expires_at, u.name AS actor_name, k.label AS key_label FROM game_events e JOIN users u ON u.id=e.actor_user_id JOIN api_keys k ON k.id=e.api_key_id'; }
    private function view(array $r, DateTimeImmutable $now): array {
        $e = json_decode($r['payload'], true, 512, JSON_THROW_ON_ERROR);
        $v = array_intersect_key($r, array_flip(['event_id', 'actor_name', 'key_label', 'reason', 'cancel_reason', 'idempotency_key']));
        foreach (['actor_user_id', 'api_key_id', 'cancelled_by_user_id'] as $f) $v[$f] = $r[$f] === null ? null : (int)$r[$f];
        foreach (['created_at', 'active_at', 'expires_at', 'cancelled_at'] as $f) $v[$f] = $r[$f] === null ? null : $this->date($r[$f])->format(DATE_ATOM);
        $v['status'] = $r['cancelled_at'] !== null ? 'cancelled' : ($this->date($r['expires_at']) <= $now ? 'expired' : ($this->date($r['active_at']) > $now ? 'scheduled' : 'active'));
        return $v + array_intersect_key($e, array_flip(['scope', 'target_id', 'title', 'sentiment', 'strength', 'impact_bps', 'duration_seconds'])) + ['event' => $e];
    }
    private function tx(callable $f): mixed { $this->db->beginTransaction(); try { $r = $f(); $this->db->commit(); return $r; } catch (\Throwable $e) { if ($this->db->inTransaction()) $this->db->rollBack(); throw $e; } }
    private function all(string $sql, array $args = []): array { $q = $this->db->prepare($sql); $q->execute($args); return $q->fetchAll(PDO::FETCH_ASSOC); }
    private function one(string $sql, array $args = []): ?array { return $this->all($sql, $args)[0] ?? null; }
    private function run(string $sql, array $args = []): void { $q = $this->db->prepare($sql); $q->execute($args); }
    private function stamp(DateTimeImmutable $d): string { return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
    private function date(string $s): DateTimeImmutable { return new DateTimeImmutable($s, new DateTimeZone('UTC')); }
}
