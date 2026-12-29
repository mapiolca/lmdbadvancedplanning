<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../class/routesource.class.php';
$count = 0;
function verifyRoute($value, $name) {
	global $count;
	if (!$value) throw new RuntimeException($name);
	$count++;
}
function solveDay(array $day, ?array $order = null): array {
	return (new LmdbDailyRoute($day,1))->solve($order);
}
$d = ['version'=>1,'entity'=>1,'timezone'=>'Europe/Paris','date'=>'2026-12-21','start'=>'08:00','end'=>'17:00',
	'mode'=>'balanced','depot'=>'Base','source'=>'manual','breaks'=>[['12:00','13:00']],
	'staff'=>[['id'=>'T','name'=>'Ana','free'=>[['08:00','19:00']]]], 'jobs'=>[], 'matrix'=>[]];
foreach (['A','B','C'] as $id) $d['jobs'][] = ['id'=>$id,'name'=>$id,'duration'=>60,'amount'=>0,'services'=>[['staff'=>1,'weather'=>'safe']]];
foreach (['D','A','B','C'] as $id) $d['matrix'][$id] = ['D'=>20,'A'=>10,'B'=>20,'C'=>30];
$r = solveDay($d);
verifyRoute(count($r['routes']) === 3 && count(array_unique(array_map('serialize',array_column($r['routes'],'order')))) === 3,'three');
verifyRoute($r === solveDay($d),'stable');
$plan = $r['routes'][0];
$key = LmdbDailyRoute::validationKey($plan);
verifyRoute($key !== '' && $key === LmdbDailyRoute::validationKey(solveDay($d)['routes'][0]),'stable confirmation');
verifyRoute(LmdbDailyRoute::validationKey([]) === '', 'reject impossible');
verifyRoute(LmdbDailyRoute::validationKey(solveDay($d,['A'])['routes'][0]) === '', 'reject partial');
$partial = solveDay($d,['A'])['routes'][0];
verifyRoute(LmdbDailyRoute::validationKey($partial,true) !== '' && count($partial['excluded'])===2,'explicit subset');
verifyRoute(LmdbDailyRoute::validationKey(solveDay($d,[])['failure'],true) === '','never freeze an empty day');
$large = $d;
$large['jobs'] = [];
for ($n=1;$n<=50;$n++) {
	$large['jobs'][] = ['id'=>'K'.$n]+$d['jobs'][0];
	$large['matrix']['D']['K'.$n]=15;
	$large['matrix']['K'.$n]=['D'=>15];
}
verifyRoute(count(solveDay($large)['routes'][0]['excluded'])===49,'50 candidates with known return trips');
verifyRoute($key !== LmdbDailyRoute::validationKey($r['routes'][1]), 'changed sequence');
$plan['stops'][0]['begin']++;
verifyRoute($key !== LmdbDailyRoute::validationKey($plan),'changed schedule');
$x=$d; $x['jobs'][1]['amount']=10000;
verifyRoute(array_column(solveDay($x)['routes'],'rank') === array_column($r['routes'],'rank'),'price');
foreach (['travel','due','custom'] as $mode) {
	$x['mode']=$mode; $x['weights']=[0,0,100];
	verifyRoute(count(solveDay($x)['routes'])===3,$mode);
}
$x=$d; $x['jobs']=[$d['jobs'][0]];
verifyRoute(count(solveDay($x)['routes'])===1,'one');
verifyRoute(solveDay($x)['routes'][0]['travel']===30,'asymmetric');
verifyRoute(solveDay($x)['routes'][0]['amount']===0,'zero');
$x['jobs'][0]['amount']=null;
verifyRoute(solveDay($x)['routes'][0]['amount']===null,'unknown fee');
$x['jobs'][0]['duration']=null;
verifyRoute(solveDay($x)['failure']['excluded']['A']==='duration','unknown duration');
$x['jobs'][0]['duration']=460;
verifyRoute(!solveDay($x)['routes'],'strict pause');
$x['jobs'][0]['duration']=180; $x['jobs'][0]['lock']='14:00';
verifyRoute(!solveDay($x)['routes'],'strict');
$x['tolerance']=15;
verifyRoute(!solveDay($x)['routes'],'soft limit');
$x['tolerance']=30;
$one=solveDay($x)['routes'][0];
verifyRoute($one['overtime']===20 && $one['pause']===60 && $one['stops'][0]['begin']===840,'soft lock break');
$x['jobs'][0]['lock']='12:30';
verifyRoute(solveDay($x)['failure']['error']==='lock','lock');
unset($x['jobs'][0]['lock']);
$x['jobs'][0]['windows']=[['08:00','08:30']];
verifyRoute(!solveDay($x)['routes'],'window');
unset($x['jobs'][0]['windows']);
$x['jobs'][0]['services']=[['staff'=>2,'minutes'=>60],['minutes'=>45],['minutes'=>30]];
verifyRoute(!solveDay($x)['routes'],'crew');
$x['staff'][]=['id'=>'U','name'=>'Bob','free'=>[['08:00','17:00']]];
verifyRoute(solveDay($x)['routes'][0]['personMinutes']===360,'person hours');
unset($x['jobs'][0]['duration']);
$x['jobs'][0]['prep']=10;
verifyRoute(solveDay($x)['routes'][0]['site']===115,'parallel');
$x['staff'][1]['busy']=[['08:01','08:05']];
verifyRoute(!solveDay($x)['routes'],'busy drive');
$x=$d; $x['jobs'][0]['services'][0]['weather']='blocked';
verifyRoute(solveDay($x)['routes'][0]['excluded']['A']==='weather','blocked');
$x['jobs'][0]['services'][0]['weather']='unknown';
verifyRoute(solveDay($x,['A'])['routes'][0]['parts'][2]===null,'unknown weather');
$x['matrix']['A']['D']=null;
verifyRoute(solveDay($x,['A'])['failure']['error']==='roadReturn','missing return');
$x=$d; $x['end']='09:50';$x['breaks']=[]; array_pop($x['jobs']);
verifyRoute(count(solveDay($x)['routes'])===2,'two');
$x['jobs'][1]['due']='2026-11-01';
verifyRoute(solveDay($x)['routes'][0]['order']===['B'],'late');
$x['jobs'][0]['status']='urgent';$x['jobs'][0]['isolated']=true;
verifyRoute(solveDay($x)['routes'][0]['order']===['A'],'urgent');
$x=$d; $x['jobs'][0]['status']='upcoming'; $x['jobs'][1]['lock']='10:00';
verifyRoute(solveDay($x,['A','B'])['routes'][0]['return']===680,'manual');
verifyRoute(solveDay($x,['A'])['failure']['error']==='lock','missing lock');
$x['jobs'][0]['duration']=120;
verifyRoute(solveDay($x,['A','B'])['failure']['error']==='lock','manual conflict');
$x=$d; $x['jobs'][0]['amount']=$x['jobs'][1]['amount']=30;
$x['jobs'][0]['package']=$x['jobs'][1]['package']='P';
verifyRoute(solveDay($x,['A','B'])['routes'][0]['amount']===30,'bundle');
$x['jobs'][0]['included']=true;
verifyRoute(solveDay($x,['A'])['routes'][0]['amount']===0,'included');
verifyRoute((new LmdbDailyRoute($d,1,1))->solve()['limited'],'bound');
$cache=[]; LmdbRouteMatrixV1::prepare($d,$cache,1); $x=$d; $x['matrix']['A']['B']=33;
LmdbRouteMatrixV1::prepare($x,$cache,2);verifyRoute($cache['at']===2,'invalidate');
$future=['2026-12-22'=>['staff'=>$d['staff'],'windows'=>['A'=>[['09:30','11:30']]],'weather'=>['A'=>['safe']]]];
verifyRoute(LmdbRouteReportsV1::suggest($d,$future,['A'])['A']['at']===570,'report');
unset($future['2026-12-22']['weather']);
verifyRoute(!LmdbRouteReportsV1::suggest($d,$future,['A']),'unknown report');
foreach (['entity','identity','weights','time','tolerance'] as $bad) {
	$x=$d;
	if ($bad==='entity') $x['entity']=2;
	if ($bad==='identity') $x['jobs'][]=$x['jobs'][0];
	if ($bad==='weights') { $x['mode']='custom';$x['weights']=[5,5,5]; }
	if ($bad==='time') $x['start']='25:00';
	if ($bad==='tolerance') $x['tolerance']=7;
	try {solveDay($x);throw new RuntimeException($bad);} catch (InvalidArgumentException $e) { verifyRoute($e->getMessage()===$bad,$bad); }
}
require_once __DIR__.'/../class/routedemo.class.php';
$demo=(new LmdbRouteDemoV1(1,'2026-12-28','Europe/Paris'))->day();
$routes=solveDay($demo)['routes'];
verifyRoute(array_column($routes,'return')===[913,934,934],'demo returns');
verifyRoute(array_column($routes,'amount')===[790,790,790],'demo fees');
foreach ($routes as $route) {
	verifyRoute($route['stops'][1]['begin']===615 && $route['order'][1]==='B','demo lock');
}
$future['2026-12-22']['weather']=['A'=>['indoor']];
verifyRoute(!LmdbRouteReportsV1::suggest($d,$future,['A']),'outdoor stays outdoor');
require_once __DIR__.'/../class/siteweather.class.php';
$x=$d;
$x['jobs']=[$d['jobs'][0]];
$x['jobs'][0]['services']=[['name'=>'Roof','weather'=>'forecast','rain'=>0,'effect'=>'risk'],['name'=>'Inside','weather'=>'indoor']];
$t=strtotime('2026-12-21 08:00 Europe/Paris');
$h=['time'=>$t,'weatherCode'=>0,'precipitationMm'=>0,'temperatureC'=>0];
$f=['A'=>['source'=>'fixture','hours'=>[$t=>$h,$t+3600=>['time'=>$t+3600,'weatherCode'=>61,'precipitationMm'=>2]]]];
$run=static fn($x,$f)=>(new LmdbDailyRoute($x,1,6000,$f))->solve();
$r=$run($x,$f)['routes'][0];
verifyRoute(!$r['unknown'] && $r['stops'][0]['risk']===100 && $r['stops'][0]['weather'][1][1]==='indoor','risk on second hour, indoor unaffected');
$x['jobs'][0]['services'][0]['effect']='blocked';
verifyRoute($run($x,$f)['failure']['excludedWeather']['A'][0][1]==='blocked','block rain');
$x['jobs'][0]['duration']=50;
verifyRoute($run($x,$f)['routes'][0]['stops'][0]['risk']===0,'zero valid and exclusive end');
$x['forecasts']=$f;
verifyRoute($run($x,[])['routes'][0]['unknown'],'ignore posted forecasts');
$f['A']['hours'][$t]['thunder']=true;
verifyRoute((new LmdbDailyRoute($x,1,6000,$f))->simulate(['A'])['error']==='weather','storm in manual order');
$days=LmdbSiteWeather::days($f['A'],new DateTimeZone('Europe/Paris'));
verifyRoute($days['2026-12-21']['kind']===8 && $days['2026-12-21']['temperatureC']===[0],'planning storm and zero');
$f['A']['hours'][$t]['thunder']=false;
$x['jobs'][0]['duration']=60;
$x['jobs'][0]['services'][0]['wind']=0;
$x['jobs'][0]['services'][0]['effect']='risk';
$r=$run($x,$f)['routes'][0];
verifyRoute($r['unknown'] && $r['stops'][0]['risk']===100 && $r['stops'][0]['weather'][0][2]['limits']['rain']===0,'missing wind does not hide rainfall or zero limit');
$x['jobs'][0]['longitude']=181;
try {
	$run($x,$f);
	verifyRoute(false,'invalid longitude accepted');
} catch (InvalidArgumentException $e) {
	verifyRoute($e->getMessage()==='coordinates','longitude range');
}
verifyRoute($days['2026-12-21']['slots'] === [['08:00',0,0,null,null],['09:00',null,2,null,null]],'hourly tooltip local time and missing data');

$zone = new DateTimeZone('Europe/Paris');
$visit = LmdbSiteWeather::days($f['A'],$zone,$t+600,$t+3600);
verifyRoute($visit['2026-12-21']['slots'] === [['08:00',0,0,null,null]],'visit tooltip excludes next hour at exact end');
$visit = LmdbSiteWeather::days($f['A'],$zone,$t+3600,$t+3660);
verifyRoute($visit['2026-12-21']['kind']===6 && !isset($visit['2026-12-21']['temperatureC']),'rain, unknown temperature, previous hour excluded');
verifyRoute(LmdbSiteWeather::days($f['A'],$zone,$t+7200,$t+7300)===[],'no forecast outside visit');
$conf = (object) ['entity'=>1];
$sites = new LmdbSiteWeather(null,(object) ['id'=>1,'socid'=>0],1);
$saved = ['depotId'=>2,'depot'=>'Base — 4 rue Alfred Kastler 33380 Mios FR',
	'jobs'=>[['id'=>'A','latitude'=>44.6,'longitude'=>-1.0],['id'=>'B']]];
$locations = LmdbRouteMatrixV1::locations($saved,$sites);
verifyRoute($locations === ['D'=>['address'=>'4 rue Alfred Kastler 33380 Mios FR'],
	'A'=>['latitude'=>44.6,'longitude'=>-1.0],'B'=>[]],'depot address, visit, unknown location');
foreach ([[],array_fill(0,12,$saved['jobs'][0])] as $jobs) {
	$saved['jobs']=$jobs;
	try {
		LmdbRouteMatrixV1::locations($saved,$sites);
		throw new RuntimeException('matrix size accepted');
	} catch (InvalidArgumentException $e) {
		verifyRoute($e->getMessage()==='roadScope','Zoning matrix size');
	}
}
$visits = [];
for ($i=1; $i<=50; $i++) $visits[] = ['id'=>'V'.$i,'projectId'=>42,'place'=>'A'];
$batches = LmdbRouteMatrixV1::batches($visits);
verifyRoute(count($batches)===1 && count($batches[0])===1,'50 visits at one site');
$roads = LmdbRouteMatrixV1::expand($batches[0],['D'=>['V1'=>27],'V1'=>['D'=>32,'V1'=>0]]);
verifyRoute($roads['V1']['V50']===0 && $roads['D']['V49']===27 && $roads['V48']['D']===32,'cross-batch visits and return');
verifyRoute(LmdbRouteMatrixV1::expand($batches[0],[])['V2']['V3']===null,'unknown is not zero');
foreach ($visits as $i=>$visit) $visits[$i]['projectId'] = $i+1;
verifyRoute(count(LmdbRouteMatrixV1::batches($visits))===5,'distinct project locations remain independent');
echo "$count tests OK\n";
