<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use Random\Randomizer;

/** 一則市場消息會影響哪些股票、影響多少。自動新聞和管理員發布的消息共用。 */
final class NewsImpact {
    /** 強度 => 每次報價影響幾 bps。 */
    public const RANGES = ['none' => [0, 0], 'low' => [10, 25], 'medium' => [26, 60], 'high' => [61, 100]];

    /** 直接受影響的股票。ETF 沒有自己的產業和公司消息，它只跟著成分公司走。 */
    public static function direct(array $market, string $scope, string $target): array {
        return array_keys(array_filter($market['companies'], fn($c, $symbol) => match ($scope) { 'market' => true, 'sector' => $c['sector'] === $target && empty($c['etf']), 'company' => $symbol === $target && empty($c['etf']) }, ARRAY_FILTER_USE_BOTH));
    }

    /** 消息內容的共同部分。公司的好消息對競爭對手是壞消息，影響按比例反過來。 */
    public static function describe(array $market, string $scope, string $target, int $impact): array {
        $direct = self::direct($market, $scope, $target);
        $effects = array_map(fn($s) => ['symbol' => $s, 'impact_bps' => $impact, 'kind' => 'direct'], $direct);
        $rival = $scope === 'company' && $impact !== 0 ? $market['rivals'][$target] ?? null : null;
        if ($rival) $effects[] = ['symbol' => $rival['symbol'], 'impact_bps' => -(int)round($impact * $rival['ratio_bps'] / 10000), 'kind' => 'competitor'];
        return ['rule_version' => MarketRules::EVENT_VERSION, 'scope' => $scope, 'target_id' => $target,
            'target_name' => match ($scope) { 'market' => '全市場', 'sector' => $market['sectors'][$target], 'company' => $market['companies'][$target]['name'] },
            'direct_symbols' => $direct, 'affected_symbols' => array_column($effects, 'symbol'), 'effects' => $effects,
            'rival_impacts' => $rival ? [$rival['symbol'] => end($effects)['impact_bps']] : [], 'impact_bps' => $impact, 'tick_seconds' => MarketRules::TICK_SECONDS];
    }

    /** 產生 UUID v4。 */
    public static function uuid(string $bytes): string {
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** 寫進資料庫：一列消息，加上每檔股票一列影響。 */
    public static function save(Db $db, array $event, DateTimeImmutable $now, array $extra = []): void {
        $db->insert('game_events', ['id' => $event['id'], 'competition_id' => 1, 'payload' => json($event), 'active_at' => stamp(new DateTimeImmutable($event['active_at'])), 'expires_at' => stamp(new DateTimeImmutable($event['expires_at'])), 'created_at' => stamp($now)] + $extra);
        foreach ($event['effects'] as $e) $db->run('INSERT INTO event_impacts(event_id,symbol,impact_bps) VALUES(?,?,?)', [$event['id'], $e['symbol'], $e['impact_bps']]);
    }
}

/** 自動新聞：依機率抽範圍、好壞、強度，再從 config/market.php 抽一句標題，盡量不和最近的重複。 */
final class TemplateEventProvider implements EventProvider {
    public function __construct(private array $market, private Randomizer $random = new Randomizer()) {}

    /** $recent：最近用過的標題代號，最新的在前。 */
    public function generate(DateTimeImmutable $now, ?string $scope = null, ?string $sentiment = null, array $recent = []): array {
        $scope ??= $this->weighted(['market' => 3, 'sector' => 7, 'company' => 10]);
        $sentiment ??= $this->weighted(['positive' => 9, 'negative' => 9, 'neutral' => 2]);
        if (!isset($this->market['templates'][$scope][$sentiment])) throw new \InvalidArgumentException('不支援的事件範圍或方向。');
        $nonEtfs = array_keys(array_filter($this->market['companies'], fn($c) => empty($c['etf'])));
        $target = match ($scope) { 'market' => 'all', 'sector' => $this->pick(array_keys($this->market['sectors'])), 'company' => $this->pick($nonEtfs ?: array_keys($this->market['companies'])) };
        $strength = $sentiment === 'neutral' ? 'none' : $this->weighted(['low' => 11, 'medium' => 7, 'high' => 2]);

        $titles = $this->market['templates'][$scope][$sentiment];
        $prefix = "$scope.$sentiment";
        if ($strength !== 'none') [$titles, $prefix] = [$titles[$strength], "$prefix.$strength"];
        $ids = array_map(fn($i) => "$prefix.$i", array_keys($titles));
        $id = ($fresh = array_diff($ids, $recent)) ? $this->pick(array_values($fresh)) : array_values(array_intersect(array_reverse(array_unique($recent)), $ids))[0]; // 全用過就用最久以前的

        $pct = $this->random->getInt(...match ($strength) { 'medium' => [5, 15], 'high' => [16, 40], default => [1, 4] });
        $event = NewsImpact::describe($this->market, $scope, $target, $this->random->getInt(...NewsImpact::RANGES[$strength]) * ($sentiment === 'negative' ? -1 : 1));
        $ticks = $this->random->getInt(3, 8);
        return $event + ['id' => NewsImpact::uuid($this->random->getBytes(16)), 'source' => 'template', 'template_id' => $id,
            'title' => str_replace(['{target}', '{pct}'], [$event['target_name'], (string)$pct], $titles[array_search($id, $ids, true)]), 'sentiment' => $sentiment, 'strength' => $strength, 'duration_ticks' => $ticks,
            'created_at' => stamp($now, DATE_ATOM), 'active_at' => stamp($now, DATE_ATOM), 'expires_at' => stamp($now->modify('+' . $ticks * MarketRules::TICK_SECONDS . ' seconds'), DATE_ATOM)];
    }

    private function weighted(array $weights): string {
        $roll = $this->random->getInt(1, array_sum($weights));
        foreach ($weights as $item => $weight) if (($roll -= $weight) <= 0) return $item;
    }
    private function pick(array $items): string { return $items[$this->random->getInt(0, count($items) - 1)]; }
}

/** 管理員（或管理員的 AI 工具）發布與取消市場消息。每則都記錄是誰、為什麼。 */
final class MarketInterventions {
    public const SITE_KEY_LABEL = '網站「發布消息」按鈕';
    private const SELECT = 'SELECT e.*,e.id event_id,u.name actor_name,k.label key_label FROM game_events e JOIN users u ON u.id=e.actor_user_id JOIN api_keys k ON k.id=e.api_key_id';
    public function __construct(private Db $db, private array $market) {}

    /** 現在能不能發布；不能就回傳原因代號。 */
    public function readiness(int $userId, int $keyId, DateTimeImmutable $now): array {
        try {
            $this->authorize($userId, $keyId);
            $this->checkPolicy($userId, $now);
            return [];
        } catch (GameError $e) {
            return [$e->tag];
        }
    }

    public function listOwn(int $userId, ?string $key = null, ?DateTimeImmutable $now = null): array {
        return $this->list($userId, 'e.actor_user_id=?' . ($key === null ? '' : ' AND e.idempotency_key=?'), $key === null ? [$userId] : [$userId, Check::key($key)], $now);
    }
    public function listAdmin(int $userId, ?DateTimeImmutable $now = null): array { return $this->list($userId, '1=1', [], $now); }

    /** 進行中的全部，加上最近結束的 100 則。 */
    private function list(int $userId, string $where, array $args, ?DateTimeImmutable $now): array {
        $this->authorize($userId);
        $now ??= \utcNow();
        $open = 'e.cancelled_at IS NULL AND e.expires_at>?';
        $args[] = stamp($now);
        $rows = [...$this->db->rows(self::SELECT . " WHERE $where AND $open ORDER BY e.created_at DESC,e.id DESC", $args), ...$this->db->rows(self::SELECT . " WHERE $where AND NOT ($open) ORDER BY e.created_at DESC,e.id DESC LIMIT 100", $args)];
        return array_map(fn($r) => $this->view($r, $now), $rows);
    }

    public function preview(int $userId, int $keyId, array $input, DateTimeImmutable $now): array {
        $this->authorize($userId, $keyId);
        $n = $this->normalize($input);
        if (!$existing = $this->existing($userId, $n)) $this->checkPolicy($userId, $now);
        $event = NewsImpact::describe($this->market, $n['scope'], $n['target_id'], (int)($n['sentiment'] !== 'neutral'));
        return ['preview_only' => true, 'valid' => true, 'normalized_event' => $n, 'impact_range_bps' => $this->range($n), 'direct_symbols' => $event['direct_symbols'], 'affected_symbols' => $event['affected_symbols'],
            'existing_intervention' => $existing ? $this->view($existing, $now) : null, 'warnings' => ['Publication revalidates permissions, market readiness and quotas. Preview allocates no event or random impact.']];
    }

    public function publish(int $userId, int $keyId, array $input, DateTimeImmutable $now): array {
        $n = $this->normalize($input);
        $started = hrtime(true);
        return $this->db->tx(function () use ($userId, $keyId, $n, $now, $started): array {
            $this->db->lockMarket();
            $now = afterWait($now, $started);
            $name = $this->authorize($userId, $keyId);
            if ($existing = $this->existing($userId, $n)) return $this->view($existing, $now);
            $this->checkPolicy($userId, $now);
            $active = new DateTimeImmutable('@' . (intdiv($now->getTimestamp(), 5) + 1) * 5); // 從下一次報價開始
            $event = NewsImpact::describe($this->market, $n['scope'], $n['target_id'], random_int(...$this->range($n))) + array_intersect_key($n, array_flip(['sentiment', 'strength', 'title', 'duration_seconds']))
                + ['id' => NewsImpact::uuid(random_bytes(16)), 'source' => 'admin_agent', 'trigger' => 'admin_agent', 'actor_name' => $name, 'duration_ticks' => intdiv($n['duration_seconds'], MarketRules::TICK_SECONDS),
                    'created_at' => stamp($now, DATE_ATOM), 'active_at' => stamp($active, DATE_ATOM), 'expires_at' => stamp($active->modify("+{$n['duration_seconds']} seconds"), DATE_ATOM)];
            NewsImpact::save($this->db, $event, $now, ['actor_user_id' => $userId, 'api_key_id' => $keyId, 'idempotency_key' => $n['idempotency_key'], 'request_hash' => $this->hash($n), 'reason' => $n['reason']]);
            return $this->view($this->db->row(self::SELECT . ' WHERE e.id=?', [$event['id']]), $now);
        });
    }

    /** 網站上的「發布消息」按鈕：標題自動挑，展示模式持續 30 秒，平常 60 秒。 */
    public function publishFromSite(int $userId, string $target, string $sentiment, string $key, DateTimeImmutable $now): array {
        $this->authorize($userId);
        Check::key($key);
        $scope = $target === 'all' ? 'market' : 'company';
        $titles = $this->market['templates'][$scope][$sentiment]['high'] ?? null;
        if (!$titles || ($scope === 'company' && !isset($this->market['companies'][$target]))) throw new GameError('消息對象或方向不正確。', 'invalid_event');
        $pick = crc32($key); // 同一個識別碼重送時要挑到同一句
        $title = str_replace(['{target}', '{pct}'], [$this->market['companies'][$target]['name'] ?? '', (string)(16 + intdiv($pick, count($titles)) % 25)], $titles[$pick % count($titles)]);
        $keyId = $this->db->value("SELECT id FROM api_keys WHERE user_id=? AND label=? AND scope='market_events' AND revoked_at IS NULL LIMIT 1", [$userId, self::SITE_KEY_LABEL]) ?? (new ApiKeys($this->db))->create($userId, self::SITE_KEY_LABEL, 'market_events')['key']['id'];
        $seconds = $this->db->value("SELECT payload->>'$.duration_seconds' FROM game_events WHERE actor_user_id=? AND idempotency_key=?", [$userId, $key]) ?? (GameService::isLively($this->db->row('SELECT lively_until FROM competitions WHERE id=1'), $now) ? 30 : 60);
        return $this->publish($userId, $keyId, ['scope' => $scope, 'target_id' => $target, 'sentiment' => $sentiment, 'strength' => 'high', 'title' => $title, 'reason' => '管理員在網站發布', 'duration_seconds' => (int)$seconds, 'idempotency_key' => $key], $now);
    }

    /** 取消還沒結束的消息。$anyone：管理員在網站上可以取消別人的。 */
    public function cancel(int $userId, ?int $keyId, string $eventId, string $reason, DateTimeImmutable $now, bool $anyone = false): array {
        if (!preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $eventId)) throw new GameError('消息編號不正確。', 'invalid_event');
        $reason = $this->text($reason, 5, 300);
        return $this->db->tx(function () use ($userId, $keyId, $eventId, $reason, $now, $anyone): array {
            $this->db->lockMarket();
            if (!$anyone && $keyId === null) throw new GameError('需要市場消息權限的金鑰。', 'insufficient_scope', 403);
            $this->authorize($userId, $anyone ? null : $keyId);
            $find = fn() => $this->db->row(self::SELECT . ' WHERE e.id=?', [$eventId]);
            $r = $find();
            if (!$r || (!$anyone && $r['actor_user_id'] !== $userId)) throw new GameError('找不到這則消息。', 'event_not_found', 404);
            if ($r['cancelled_at'] === null && utc($r['expires_at']) > $now) {
                $end = max(utc($r['active_at']), $now);
                $payload = ['expires_at' => stamp($end, DATE_ATOM), 'cancelled_at' => stamp($now, DATE_ATOM), 'status' => 'cancelled'] + json_decode($r['payload'], true);
                $this->db->run('UPDATE game_events SET expires_at=?,payload=?,cancelled_at=?,cancelled_by_user_id=?,cancel_reason=? WHERE id=?', [stamp($end), json($payload), stamp($now), $userId, $reason, $eventId]);
                $r = $find();
            }
            return $this->view($r, $now);
        });
    }

    /** 必須是管理員；用金鑰時，金鑰要有效且有市場消息權限。回傳管理員名字。 */
    private function authorize(int $userId, ?int $keyId = null): string {
        if ($keyId !== null) {
            $scope = $this->db->value('SELECT scope FROM api_keys WHERE id=? AND user_id=? AND revoked_at IS NULL', [$keyId, $userId]) ?? throw new GameError('金鑰已失效。', 'invalid_token', 401);
            if ($scope !== 'market_events') throw new GameError('需要市場消息權限的金鑰。', 'insufficient_scope', 403);
        }
        Check::admin($this->db, $userId);
        return $this->db->value('SELECT name FROM users WHERE id=?', [$userId]);
    }

    /** 市場要正常運作；兩則間隔 30 秒；每人最多 3 則、全部最多 5 則同時進行。 */
    private function checkPolicy(int $userId, DateTimeImmutable $now): void {
        $c = $this->db->row('SELECT * FROM competitions WHERE id=1');
        Check::open($c, $now);
        $age = fn(?string $at) => $at === null ? PHP_INT_MAX : $now->getTimestamp() - utc($at)->getTimestamp();
        if (abs($age($c['worker_heartbeat_at'])) > MarketClock::seconds($c, 8)) throw new GameError('行情程式沒有在執行，恢復後才能發布消息。', 'worker_offline', 409);
        if ($age($c['last_tick_at']) > MarketClock::seconds($c, MarketRules::STALE_QUOTE_SECONDS)) throw new GameError('行情暫停更新，恢復後才能發布消息。', 'stale_market', 409);
        if ($age($this->db->value('SELECT MAX(created_at) FROM game_events WHERE actor_user_id=?', [$userId])) < MarketClock::seconds($c, 30)) throw new GameError('兩則消息要隔 30 秒，等一下再發。', 'event_cooldown', 429);
        $open = array_column($this->db->rows('SELECT actor_user_id id FROM game_events WHERE competition_id=1 AND actor_user_id IS NOT NULL AND cancelled_at IS NULL AND expires_at>?', [stamp($now)]), 'id');
        if (count(array_keys($open, $userId, true)) >= 3) throw new GameError('同時進行的消息太多了，等前面的消息結束。', 'actor_event_limit', 409);
        if (count($open) >= 5) throw new GameError('同時進行的消息太多了，等前面的消息結束。', 'market_event_limit', 409);
    }

    private function normalize(array $input): array {
        $fields = array_fill_keys(['scope', 'target_id', 'sentiment', 'strength', 'title', 'reason', 'duration_seconds', 'idempotency_key'], null);
        $n = array_replace($fields, array_intersect_key($input, $fields));
        ['scope' => $scope, 'target_id' => $target, 'sentiment' => $sentiment, 'duration_seconds' => $seconds] = $n;
        if (array_diff_key($input, $fields + ['action' => 1]) || !in_array($scope, ['market', 'sector', 'company'], true) || !is_string($target) || ($scope === 'market' ? $target !== 'all' : !NewsImpact::direct($this->market, $scope, $target))
            || !in_array($sentiment, ['positive', 'negative', 'neutral'], true) || !in_array($n['strength'], $sentiment === 'neutral' ? ['none'] : ['low', 'medium', 'high'], true)
            || !is_int($seconds) || $seconds < 15 || $seconds > 120 || $seconds % 5) throw new GameError('消息的對象、方向、強度或時間不正確。', 'invalid_event');
        $n['title'] = $this->text($n['title'], 6, 140);
        $n['reason'] = $this->text($n['reason'], 5, 300);
        Check::key($n['idempotency_key']);
        return $n;
    }

    private function text(mixed $v, int $min, int $max): string {
        if (!is_string($v) || !preg_match("/^.{{$min},$max}$/usD", trim($v)) || preg_match('/[\x00-\x1f\x7f]/u', $v)) throw new GameError("文字要 $min 到 $max 個字。", 'invalid_event');
        return trim($v);
    }
    private function range(array $n): array { [$low, $high] = NewsImpact::RANGES[$n['strength']]; return $n['sentiment'] === 'negative' ? [-$high, -$low] : [$low, $high]; }
    private function hash(array $n): string { return hash('sha256', json($n)); }

    private function existing(int $userId, array $n): ?array {
        $r = $this->db->row(self::SELECT . ' WHERE e.actor_user_id=? AND e.idempotency_key=?', [$userId, $n['idempotency_key']]);
        if ($r) Check::sameRequest($r, $this->hash($n));
        return $r;
    }

    private function view(array $r, DateTimeImmutable $now): array {
        $event = json_decode($r['payload'], true);
        $status = match (true) { $r['cancelled_at'] !== null => 'cancelled', utc($r['expires_at']) <= $now => 'expired', utc($r['active_at']) > $now => 'scheduled', default => 'active' };
        return array_map(iso(...), array_intersect_key($r, array_flip(['created_at', 'active_at', 'expires_at', 'cancelled_at'])))
            + array_intersect_key($r, array_flip(['event_id', 'actor_name', 'key_label', 'reason', 'cancel_reason', 'idempotency_key', 'actor_user_id', 'api_key_id', 'cancelled_by_user_id']))
            + array_intersect_key($event, array_flip(['scope', 'target_id', 'title', 'sentiment', 'strength', 'impact_bps', 'duration_seconds'])) + ['status' => $status, 'event' => $event];
    }
}
