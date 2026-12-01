<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

final class FileEventStore {
    public function __construct(private string $path, private EventProvider $provider, private int $interval = 120) {
        if ($interval < 10 || $interval > 3600) { throw new \InvalidArgumentException('Interval must be 10..3600 seconds.'); }
    }

    public function snapshot(DateTimeImmutable $now): array {
        return $this->locked(function (array &$state) use ($now): array {
            $result = $state;
            $result['server_time'] = $this->iso($now);
            $result['interval_seconds'] = $this->interval;
            $result['active_count'] = count(array_filter($state['events'], static fn(array $event): bool =>
                $event['active_at'] <= $now->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)
                && new DateTimeImmutable($event['expires_at']) > $now));
            $heartbeat = isset($state['worker_heartbeat_at']) ? new DateTimeImmutable($state['worker_heartbeat_at']) : null;
            $result['worker_online'] = $heartbeat !== null && abs($now->getTimestamp() - $heartbeat->getTimestamp()) <= 8;
            return $result;
        }, false);
    }

    public function generateNow(DateTimeImmutable $now, ?string $scope = null, ?string $sentiment = null): array {
        return $this->locked(function (array &$state) use ($now, $scope, $sentiment): array {
            $event = $this->provider->generate($now, $scope, $sentiment);
            $event['trigger'] = 'manual';
            $this->append($state, $event);
            return $event;
        });
    }

    public function runDue(DateTimeImmutable $now): bool {
        return $this->locked(function (array &$state) use ($now): bool {
            $state['worker_heartbeat_at'] = $this->iso($now);
            if ($state['next_event_at'] !== null && new DateTimeImmutable($state['next_event_at']) > $now) { return false; }
            $event = $this->provider->generate($now);
            $event['trigger'] = 'scheduled';
            $this->append($state, $event);
            $state['next_event_at'] = $this->iso($now->modify('+' . $this->interval . ' seconds'));
            return true;
        });
    }

    private function append(array &$state, array $event): void {
        array_unshift($state['events'], $event);
        $state['events'] = array_slice($state['events'], 0, 100);
        $state['total_generated']++;
    }

    private function iso(DateTimeImmutable $time): string { return $time->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM); }

    private function locked(callable $operation, bool $write = true): mixed {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) { throw new RuntimeException('Cannot create storage directory.'); }
        $lock = fopen($this->path . '.lock', 'c+');
        if ($lock === false) { throw new RuntimeException('Cannot open state lock.'); }
        $temp = null;
        try {
            if (!flock($lock, LOCK_EX)) { throw new RuntimeException('Cannot lock event state.'); }
            $state = ['version' => 1, 'total_generated' => 0, 'next_event_at' => null, 'worker_heartbeat_at' => null, 'events' => []];
            if (is_file($this->path)) {
                $raw = file_get_contents($this->path);
                if ($raw === false) { throw new RuntimeException('Cannot read event state.'); }
                $state = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($state) || ($state['version'] ?? null) !== 1 || !is_array($state['events'] ?? null) || !is_int($state['total_generated'] ?? null) || !array_key_exists('next_event_at', $state)) {
                    throw new RuntimeException('Invalid event state; restore from backup.');
                }
            }
            $result = $operation($state);
            if ($write) {
                $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                $temp = tempnam($dir, 'events-');
                if ($temp === false || file_put_contents($temp, $json) !== strlen($json) || !rename($temp, $this->path)) {
                    throw new RuntimeException('Cannot persist event state.');
                }
            }
            return $result;
        } finally {
            if ($temp !== null && is_file($temp)) { unlink($temp); }
            flock($lock, LOCK_UN); fclose($lock);
        }
    }
}
