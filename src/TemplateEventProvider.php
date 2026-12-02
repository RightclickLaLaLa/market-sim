<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Random\Randomizer;

final class TemplateEventProvider implements EventProvider {
    public function __construct(private array $market, private Randomizer $random = new Randomizer()) {}

    /**
     * Weighted draws (rule version 4): company news is the most common and market-wide news the rarest; neutral
     * filler is rare; most news is low strength and big news is rare. $avoidTemplateIds lists recently used
     * headlines, which are skipped while an alternative exists.
     */
    public function generate(DateTimeImmutable $now, ?string $scope = null, ?string $sentiment = null, array $avoidTemplateIds = []): array {
        if ($scope !== null && !in_array($scope, ['market', 'sector', 'company'], true)) {
            throw new InvalidArgumentException('不支援的事件範圍。');
        }
        if ($sentiment !== null && !in_array($sentiment, ['positive', 'negative', 'neutral'], true)) {
            throw new InvalidArgumentException('不支援的事件方向。');
        }
        $scope ??= $this->weighted(['market' => 3, 'sector' => 7, 'company' => 10]);
        $sentiment ??= $this->weighted(['positive' => 9, 'negative' => 9, 'neutral' => 2]);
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
        $strength = $sentiment === 'neutral' ? 'none' : $this->weighted(['low' => 11, 'medium' => 7, 'high' => 2]);
        $templates = $sentiment === 'neutral' ? $this->market['templates'][$scope]['neutral'] : $this->market['templates'][$scope][$sentiment][$strength];
        $prefix = $sentiment === 'neutral' ? "$scope.neutral" : "$scope.$sentiment.$strength";
        $choices = array_values(array_filter(array_keys($templates), static fn(int $i): bool => !in_array("$prefix.$i", $avoidTemplateIds, true)));
        if ($choices) {
            $templateIndex = $choices[$this->random->getInt(0, count($choices) - 1)];
        } else {
            // Every headline of this kind was used recently ($avoidTemplateIds is newest first): reuse the oldest.
            $age = array_flip(array_reverse($avoidTemplateIds));
            $keys = array_keys($templates);
            usort($keys, static fn(int $a, int $b): int => ($age["$prefix.$a"] ?? -1) <=> ($age["$prefix.$b"] ?? -1));
            $templateIndex = $keys[0];
        }
        [$min, $max] = match ($strength) { 'none' => [0, 0], 'low' => [10, 25], 'medium' => [26, 60], 'high' => [61, 100] };
        [$pctMin, $pctMax] = match ($strength) { 'none', 'low' => [1, 4], 'medium' => [5, 15], 'high' => [16, 40] };
        $pct = $this->random->getInt($pctMin, $pctMax);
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
            'template_id' => "$prefix.$templateIndex",
            'title' => str_replace(['{target}', '{pct}'], [$targetName, (string)$pct], $templates[$templateIndex]),
            'scope' => $scope, 'target_id' => $targetId, 'target_name' => $targetName,
            'direct_symbols' => $direct, 'affected_symbols' => $affected, 'effects' => $effects,
            'rival_impacts' => $rivalImpacts, 'sentiment' => $sentiment,
            'strength' => $strength, 'impact_bps' => $impact,
            'duration_ticks' => $duration, 'tick_seconds' => MarketRules::TICK_SECONDS,
            'created_at' => $now->format(DATE_ATOM), 'active_at' => $now->format(DATE_ATOM),
            'expires_at' => $now->modify('+' . ($duration * MarketRules::TICK_SECONDS) . ' seconds')->format(DATE_ATOM),
        ];
    }

    private function weighted(array $weights): string {
        $roll = $this->random->getInt(1, array_sum($weights));
        foreach ($weights as $item => $weight) { $roll -= $weight; if ($roll <= 0) return $item; }
        return array_key_last($weights);
    }

    private function pick(array $items): mixed {
        return $items[$this->random->getInt(0, count($items) - 1)];
    }
}
