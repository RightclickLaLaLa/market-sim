<?php
declare(strict_types=1);
// Test helper: replaces the house market maker's quotes on one symbol with an exact bid/ask, so tests can
// trade against known prices without waiting for (random) worker ticks. Requires MarketBots::ensure().
// Prices must be on the TWSE tick grid (MarketRules::tick); the fill guard refuses anything else.
function bookAt(PDO $db,string $symbol,?int $bid,?int $ask,DateTimeImmutable $now,int $qty=1000): void {
    $market=require dirname(__DIR__).'/config/market.php';
    $db->beginTransaction();
    try{
        $db->query('SELECT id FROM competitions WHERE id=1 FOR UPDATE')->fetchAll();
        $mm=(int)$db->query("SELECT m.id FROM market_bots b JOIN memberships m ON m.user_id=b.user_id AND m.competition_id=1 WHERE b.kind='market_maker'")->fetchColumn();
        $batch=(int)$db->query('SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1')->fetchColumn();
        // The maker's bids on other symbols may hold most of its cash (the ladder is deep); free it for this quote.
        $db->prepare("UPDATE trade_instructions SET status='cancelled',reserved_cash_cents=0,completed_at=UTC_TIMESTAMP(),reason='requote' WHERE membership_id=? AND symbol<>? AND side='buy' AND status='pending'")->execute([$mm,$symbol]);
        // The maker can only offer shares it owns (the database guard would refuse more).
        $q=$db->prepare('SELECT COALESCE((SELECT quantity FROM positions WHERE membership_id=? AND symbol=?),0)');
        $q->execute([$mm,$symbol]);$askQty=min($qty,(int)$q->fetchColumn());
        (new MarketSim\TradingEngine($db,$market))->requote($mm,$symbol,['buy'=>$bid===null?[]:[[$bid,$qty]],'sell'=>$ask===null||$askQty<1?[]:[[$ask,$askQty]]],$batch,$now);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
/** Clears every house quote, leaving only player orders on the book. */
function bookClear(PDO $db,DateTimeImmutable $now): void {
    $db->exec("UPDATE trade_instructions i JOIN memberships m ON m.id=i.membership_id JOIN users u ON u.id=m.user_id SET i.status='cancelled',i.reserved_cash_cents=0,i.reason='test_clear',i.completed_at='".$now->format('Y-m-d H:i:s')."' WHERE u.role='bot' AND i.status='pending'");
}
function auditClean(PDO $db): bool {
    $bad=array_filter(MarketSim\IntegrityAudit::run($db));
    if($bad)fwrite(STDERR,'integrity audit: '.json_encode($bad)."\n");
    return $bad===[];
}
