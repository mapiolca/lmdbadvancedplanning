<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../class/routedepots.class.php';
$conf = (object) array('entity'=>2);
$active = array();
function getDolGlobalInt($key) { global $active; return $active[$key] ?? 0; }
function getCountry($key,$mode) {return 'FR';}
$db = new class {
	public $rows = array();
	public function query($sql) {
		if (!str_contains($sql,'entity=2 AND status=1')) throw new Exception('scope');
		return new ArrayIterator($this->rows);
	}
	public function fetch_object($res) {
		$row = $res->current();
		$res->next();
		return $row;
	}
};
define('MAIN_DB_PREFIX','test_');
$company = (object) array('name'=>'HQ','address'=>'1 rue A','town'=>'Paris','zip'=>'75001','country_id'=>1);
$db->rows[] = (object) array('rowid'=>3,'label'=>'Site','address'=>'2 rue B','town'=>'Lyon','zip'=>'69001','fk_country'=>1);
if (LmdbRouteDepots::choices($db,2,$company)!==array(0=>'HQ — 1 rue A 75001 Paris FR')) throw new Exception('fallback');
$active['LMDBADVANCEDPLANNING_DEPOT_3'] = 1;
if (LmdbRouteDepots::choices($db,2,$company)!==array(3=>'Site — 2 rue B 69001 Lyon FR')) throw new Exception('selection');
$db->rows[0]->town = '';
if (LmdbRouteDepots::choices($db,2,$company)!==array(3=>'')) throw new Exception('invalid');
try { LmdbRouteDepots::choices($db,1,$company); throw new Exception('entity'); } catch (RuntimeException $e) {}
echo "Depots OK\n";
