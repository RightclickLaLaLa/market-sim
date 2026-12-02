<?php
declare(strict_types=1);
namespace MarketSim;
/** One side of a fill could not settle; tells the matcher which instruction to cancel. */
final class FillRejected extends \RuntimeException {
    public function __construct(public int $instructionId,public GameError $error) {parent::__construct($error->getMessage());}
}
