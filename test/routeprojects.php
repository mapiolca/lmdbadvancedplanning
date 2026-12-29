<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../class/routeprojects.class.php';
function taskFixture(int $id, int $work, ?int $staff, int $progress = 0, int $status = 1): object
{
	return (object) array('fk_projet'=>$id,'ref'=>'P','title'=>'Test','due'=>null,'progress'=>$progress,'fk_statut'=>$status,'planned_workload'=>$work,'lmdb_required_staff'=>$staff);
}
$p = LmdbRouteProjects::estimate(array(taskFixture(1,36000,2),taskFixture(1,3600,1),taskFixture(1,0,null,100),
	taskFixture(2,56160,2),taskFixture(3,28079,1),taskFixture(4,36000,1),taskFixture(5,3600,null),
	taskFixture(6,0,1),taskFixture(7,9000,1,0,3),taskFixture(8,9000,1,0,9),taskFixture(9,1200,1),taskFixture(9,12,0)));
if ($p[1]['seconds'] !== 21600.0 || $p[1]['staff'] !== 2 || $p[1]['reason'] || $p[3]['reason']
	|| $p[2]['reason'] !== 'LmdbFullDay' || $p[4]['reason'] !== 'LmdbFullDay' || isset($p[7]) || isset($p[8])) exit(1);
foreach (array(5,6,9) as $id) if ($p[$id]['reason'] !== 'LmdbIncomplete') exit(2);
$extended = LmdbRouteProjects::estimate(array(taskFixture(1,35999,1),taskFixture(2,36000,1),taskFixture(3,36001,1)),600);
if ($extended[1]['reason'] || !$extended[2]['reason'] || !$extended[3]['reason']) exit(3);
echo "Project duration OK\n";

$rows = [];
foreach ([1,2,3,4,5] as $i) {
	$row = taskFixture(7,$i === 5 ? 28080 : 7200,2,$i === 3 ? 100 : 0);
	$row->taskid = $i;
	$row->label = 'Entretien';
	$row->taskref = 'T'.$i;
	$row->deadline = '2026-12-31 10:00:00';
	$row->starts = $i === 4 ? '2027-01-01' : null;
	if ($i === 5) $row->lmdb_required_staff = 1;
	$rows[] = $row;
}
$tasks = LmdbRouteProjects::tasks($rows,'2026-12-30',468);
if (array_keys($tasks) !== [1,2,5] || $tasks[1]['projectId'] !== 7 || $tasks[1]['seconds'] != 3600
	|| $tasks[2]['due'] !== '2026-12-31' || $tasks[5]['reason'] !== 'LmdbFullDay') exit(4);
echo "Task candidates OK\n";
