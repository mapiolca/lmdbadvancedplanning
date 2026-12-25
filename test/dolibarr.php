<?php
/** Read-only smoke test in an installed Dolibarr, using an existing internal test user. */
if (PHP_SAPI !== 'cli') exit;
if (!isset($argv[1]) || !ctype_digit($argv[1])) exit(2);
$res = @include __DIR__.'/../../../master.inc.php';
if (!$res) $res = @include __DIR__.'/../../master.inc.php';
if (!$res) {
	fwrite(STDERR,"Dolibarr master.inc.php unavailable\n");
	exit(2);
}
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
require_once __DIR__.'/../class/routesource.class.php';
require_once __DIR__.'/../class/routeavailability.class.php';
require_once __DIR__.'/../class/routedemo.class.php';
$user = new User($db);
if ($user->fetch((int)$argv[1]) <= 0 || $user->socid || !$user->statut || (int)$user->entity !== (int)$conf->entity) exit(3);
$user->getrights();
if (!isModEnabled('lmdbadvancedplanning') || !isModEnabled('projet')
	|| (!$user->hasRight('projet','lire') && !$user->hasRight('projet','all','lire'))) exit(4);
$entity = (int)$conf->entity;
$calendar = new LmdbRouteAvailability($db,$user,$entity);
$people = $calendar->candidates();
if (!isset($people[$user->id])) exit(5);
$day = (new LmdbRouteDemoV1($entity,date('Y-m-d',strtotime('next monday')),date_default_timezone_get()))->day();
if (count((new LmdbDailyRoute($day,$entity))->solve()['routes']) !== 3) exit(6);
$day['staff'][0]['user'] = (int)$user->id;
$day['staff'] = $calendar->apply($day['staff'],$day['date'],$people);
if ($day['staff'][0]['name'] !== $people[$user->id]) exit(7);
(new LmdbDailyRoute($day,$entity))->solve();
echo DOL_VERSION.' / '.PHP_VERSION." OK\n";
$db->close();
