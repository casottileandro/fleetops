<?php

$vendorAutoload = getenv('FARE_TEST_VENDOR_AUTOLOAD');
if (!$vendorAutoload || !is_file($vendorAutoload)) {
    throw new RuntimeException('Isolated test dependencies are unavailable.');
}

require $vendorAutoload;
require dirname(__DIR__) . '/src/Support/PassengerFareProposalRules.php';
