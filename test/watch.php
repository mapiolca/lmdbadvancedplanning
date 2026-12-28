<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../class/routewatch.class.php';
$now = 1800000000;
$cases = 0;
foreach ([
	[604801,'risk',0,false,null,null],
	[604800,'risk',0,false,1,'New'],
	[172801,'risk',1,false,1,null],
	[172800,'risk',1,false,1,'Soon'],
	[172800,'blocked',1,false,2,'Worse'],
	[172799,'blocked',2,true,2,null],
	[60,'unknown',2,true,2,null],
	[60,'unknown',0,false,0,'Soon'],
	[60,'safe',2,true,0,'Clear'],
	[60,'safe',0,true,0,null],
	[0,'risk',0,false,null,null],
	[-1,'blocked',0,false,null,null],
] as [$delta,$status,$old,$urgent,$level,$event]) {
	$result = LmdbRouteWatch::transition($now,$now+$delta,['status'=>$status,'missing'=>$status==='unknown'],$old,$urgent,true);
	if ([$result['severity'] ?? null,$result['event'] ?? null] !== [$level,$event]) throw new RuntimeException('transition '.$cases);
	$cases++;
}
$gap = LmdbRouteWatch::transition($now,$now+60,['status'=>'unknown','missing'=>true],0,true,false);
if ($gap['event'] !== 'Soon') throw new RuntimeException('lost forecast inside 48 hours');
$cases++;
$forecast = ['hours'=>[$now=>['weatherCode'=>0,'windKmh'=>12]]];
foreach ([5=>'risk',12=>'safe',15=>'safe'] as $limit=>$expected) {
	$r = LmdbDailyRoute::evaluateWeather(['wind'=>$limit,'effect'=>'risk'],$forecast,$now,$now+3600);
	if ($r['status'] !== $expected) throw new RuntimeException('threshold');
	$cases++;
}
echo $cases." watch tests OK\n";
