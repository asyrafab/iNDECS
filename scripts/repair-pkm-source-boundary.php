<?php

use App\Services\Gis\PkmSourceBoundaryRepairService;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! isset($argv[1]) || ! in_array('--apply', $argv, true)) {
    throw new RuntimeException('Provide a reviewed evidence JSON path and --apply.');
}
$evidence = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
echo json_encode(app(PkmSourceBoundaryRepairService::class)->repair($evidence), JSON_PRETTY_PRINT)."\n";
