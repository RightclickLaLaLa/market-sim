<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Random\Randomizer;

final class TemplateEventProvider implements EventProvider {
    public function __construct(private array $market, private Randomizer $random = new Randomizer()) {}

    public function generate(DateTimeImmutable $now, ?string $scope = null, ?string $sentiment = null): array {
        if ($scope !== null && !in_array($scope, ['market', 'sector', 'company'], true)) {
            throw new InvalidArgumentException('不支援的事件範圍。');
        }
        if ($sentiment !== null && !in_array($sentiment, ['positive', 'negative', 'neutral'], true)) {
            throw new InvalidArgumentException('不支援的事件方向。');
        }
        // Weighted lists: broad market events are rarer; neutral news is less common.
        $scope ??= $this->pick(['market', 'sector', 'sector', 'company', 'company']);
        $sentiment ??= $this->pick(['positive', 'positive', 'negative', 'negative', 'neutral']);
        $targetId = match ($scope) {
            'market' => 'all',
            'sector' => $this->pick(array_keys($this->market['sectors'])),
            'company' => $this->pick(array_keys($this->market['companies'])),
        };
        $targetName = match ($scope) {
            'market' => '全市場',
            'sector' => $this->market['sectors'][$targetId],
            'company' => $this->market['companies'][$targetId]['name'],
        };
        $affected = [];
        foreach ($this->market['companies'] as $symbol => $company) {
            if ($scope === 'market' || ($scope === 'sector' && $company['sector'] === $targetId) || ($scope === 'company' && $symbol === $targetId)) {
                $affected[] = $symbol;
            }
        }
        $templates = $this->market['templates'][$scope][$sentiment];
        $templateIndex = $this->random->getInt(0, count($templates) - 1);
        $strength = $sentiment === 'neutral' ? 'none' : $this->pick(['low', 'medium', 'high']);
        [$min, $max] = match ($strength) { 'none' => [0, 0], 'low' => [10, 25], 'medium' => [26, 60], 'high' => [61, 100] };
        $impact = $this->random->getInt($min, $max) * ($sentiment === 'negative' ? -1 : 1);
        $direct = $affected;
        $effects = array_map(static fn(string $symbol): array => ['symbol'=>$symbol,'impact_bps'=>$impact,'kind'=>'direct'], $direct);
        $rivalImpacts = [];
        if ($scope === 'company' && $impact !== 0 && isset($this->market['rivals'][$targetId])) {
            $rival = $this->market['rivals'][$targetId];
            $rivalImpact = -(int)round($impact * $rival['ratio_bps'] / 10000);
            $effects[] = ['symbol'=>$rival['symbol'],'impact_bps'=>$rivalImpact,'kind'=>'competitor'];
            $affected[] = $rival['symbol'];
            $rivalImpacts[$rival['symbol']] = $rivalImpact;
        }
        $duration = $this->random->getInt(3, 8);
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $bytes = $this->random->getBytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        $id = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
        return [
            'id' => $id, 'source' => 'template', 'rule_version' => MarketRules::EVENT_VERSION,
            'template_id' => "$scope.$sentiment.$templateIndex",
            'title' => str_replace('{target}', $targetName, $templates[$templateIndex]),
            'scope' => $scope, 'target_id' => $targetId, 'target_name' => $targetName,
            'direct_symbols' => $direct, 'affected_symbols' => $affected, 'effects' => $effects,
            'rival_impacts' => $rivalImpacts, 'sentiment' => $sentiment,
            'strength' => $strength, 'impact_bps' => $impact,
            'duration_ticks' => $duration, 'tick_seconds' => MarketRules::TICK_SECONDS,
            'created_at' => $now->format(DATE_ATOM), 'active_at' => $now->format(DATE_ATOM),
            'expires_at' => $now->modify('+' . ($duration * MarketRules::TICK_SECONDS) . ' seconds')->format(DATE_ATOM),
        ];
    }

    private function pick(array $items): mixed {
        return $items[$this->random->getInt(0, count($items) - 1)];
    }
}
