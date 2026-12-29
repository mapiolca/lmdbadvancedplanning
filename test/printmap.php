<?php
require_once __DIR__.'/../class/routeprintmap.class.php';
$paris = ['latitude'=>48.856,'longitude'=>2.35];
$points = [null,$paris,['latitude'=>48.8,'longitude'=>2.12],['latitude'=>48.4,'longitude'=>2.7],$paris];
$paths = [2=>[[2.35,48.856],[2.25,48.82],[2.12,48.8]]];
foreach ([[$paris],$points,[null,$paris,$paris]] as $batch) {
	[$cx,$cy,$ratio,$scale] = LmdbRoutePrintMap::bounds($batch,[]);
	foreach (array_filter($batch) as $p) {
		if ($scale<=0 || abs($p['longitude']-$cx)*$ratio*$scale>42.51 || abs($p['latitude']-$cy)*$scale>24.51) throw new RuntimeException('bounds');
	}
}
if (PHP_SAPI==='cli' && getenv('DOLIBARR_TEST_ROOT')) {
	require_once getenv('DOLIBARR_TEST_ROOT').'/includes/tecnickcom/tcpdf/tcpdf.php';
	$pdf = new TCPDF();
	$pdf->setPrintHeader(false);
	$pdf->AddPage();
	LmdbRoutePrintMap::draw($pdf,'dejavusans',14,$points,$paths);
	if ($pdf->getNumPages()!==1) throw new RuntimeException('page');
	$pdf->Output('test.pdf','I');
	exit;
}
echo "Map bounds OK\n";
