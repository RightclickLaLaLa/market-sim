<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
if(!class_exists('MarketSim\\MarketWindow')){fwrite(STDERR,"FAIL: unlimited market lifecycle not implemented\n");exit(1);}
$now=new DateTimeImmutable('2100-01-01T00:00:00Z');
$open=['status'=>'active','starts_at'=>'2026-11-01 00:00:00','ends_at'=>null];
if(!MarketSim\MarketWindow::isActive($open,$now)||MarketSim\MarketWindow::hasEnded($open,$now))throw new RuntimeException('Unlimited market must remain active without an expiry');
if(!MarketSim\MarketWindow::hasEnded(array_replace($open,['ends_at'=>'2099-12-31 00:00:00']),$now))throw new RuntimeException('Finite market expiry must still work');
if(!MarketSim\MarketWindow::hasEnded(array_replace($open,['status'=>'closed']),$now))throw new RuntimeException('Explicit closure must still work');
if(MarketSim\MarketWindow::isActive(array_replace($open,['starts_at'=>'2101-01-01 00:00:00']),$now))throw new RuntimeException('Future market cannot trade before opening');
echo "PASS: nullable expiry, far-future unlimited activity, finite/manual closure and future opening\n";
