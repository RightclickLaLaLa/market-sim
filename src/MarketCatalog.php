<?php
declare(strict_types=1);
namespace MarketSim;

use PDO;

final class MarketCatalog {
    /** Schema must already exist. Prices, holdings and balances are preserved; a company renamed in config gets its new name (the symbol is its identity). */
    public static function sync(PDO $db,array $market): void {
        $ownsTransaction=!$db->inTransaction();
        if($ownsTransaction)$db->beginTransaction();
        try {
            // Workers and orders lock the same competition row; nobody observes a partial catalog.
            $db->query('SELECT id FROM competitions ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
            $insertCompany=$db->prepare('INSERT INTO companies(symbol,name,sector_code,sector,initial_price_cents) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name)');
            $insertHistory=$db->prepare('INSERT INTO prices(batch_id,symbol,price_cents,change_bps,noise_bps,event_bps) SELECT b.id,c.symbol,c.initial_price_cents,0,0,0 FROM market_batches b CROSS JOIN companies c WHERE c.symbol=? ON DUPLICATE KEY UPDATE price_cents=prices.price_cents');
            foreach($market['companies'] as $symbol=>$company){
                $insertCompany->execute([$symbol,$company['name'],$company['sector'],$market['sectors'][$company['sector']],$company['initial_price_cents']]);
                // Backfill every existing batch, including its latest executable quote.
                $insertHistory->execute([$symbol]);
            }
            $insertRelationship=$db->prepare('INSERT INTO company_relationships(company_symbol,rival_symbol,ratio_bps) VALUES(?,?,?) ON DUPLICATE KEY UPDATE ratio_bps=company_relationships.ratio_bps');
            foreach($market['rivals'] as $symbol=>$rival)$insertRelationship->execute([$symbol,$rival['symbol'],$rival['ratio_bps']]);
            if($db->query("SHOW COLUMNS FROM companies LIKE 'shares_outstanding'")->fetch())CompanyProfiles::sync($db,$market);
            if($ownsTransaction)$db->commit();
        }catch(\Throwable $e){
            if($ownsTransaction&&$db->inTransaction())$db->rollBack();
            throw $e;
        }
    }
}
