<?php
// Isolated Dolibarr adapter contract test. No connection or business writes.
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../class/routeavailability.class.php';
define('MAIN_DB_PREFIX','fixture_');
function isModEnabled($module) { return in_array($module,['agenda','holiday'],true); }
final class CalendarFixture
{
	public $socid = 0;
	public $id = 8;
	public $read = false;
	public $queries = 0;
	public function hasRight(...$right) { return $this->read && !in_array('allactions',$right,true); }
	public function sanitize($ids) { return $ids; }
	public function escape($day) { return $day; }
	public function free($res) {}
	public function fetch_object($res) { return array_shift($res->rows); }
	public function query($sql) {
		$this->queries++;
		if (strpos($sql,'SELECT ')!==0 || strpos($sql,'entity=2')===false) throw new RuntimeException('scope');
		if (strpos($sql,'firstname')!==false) {
			if (strpos($sql,' AND rowid=8 ORDER')===false) throw new RuntimeException('rights');
			$row=['rowid'=>8,'firstname'=>'Test','lastname'=>'A'];
		} elseif (strpos($sql,'actioncomm')!==false) {
			$row=['datep'=>'2026-12-21 09:00:00','datep2'=>'2026-12-21 10:00:32','owner'=>9,'resource_id'=>8];
		} else {
			$row=['uid'=>8];
		}
		return (object)['rows'=>[(object)$row]];
	}
}
$db=new CalendarFixture();
$adapter=new LmdbRouteAvailability($db,$db,2);
if ($adapter->candidates() || $db->queries) throw new RuntimeException('denied');
$db->read=true;
$people=$adapter->candidates();
if ($people!==[8=>'Test A']) throw new RuntimeException('own');
foreach ([[['user'=>9]],[['user'=>8],['user'=>8]]] as $bad) {
	try { $adapter->apply($bad,'2026-12-21',$people); throw new RuntimeException('invalid staff'); }
	catch (InvalidArgumentException $expected) {}
}
$staff=$adapter->apply([['user'=>8,'free'=>[['08:00','17:00']]]],'2026-12-21',$people);
if ($staff[0]['busy']!==[['09:00','10:01']] || $staff[0]['free']!==[] || $db->queries!==3) throw new RuntimeException('busy');
echo "Calendar adapter OK\n";
foreach (glob(__DIR__.'/../langs/*/*.lang') as $file) {
	foreach (file($file) as $line) {
		if (strpos($line,'LmdbRoute_')===0) sprintf(explode('=',$line,2)[1],'','','','','');
	}
}
