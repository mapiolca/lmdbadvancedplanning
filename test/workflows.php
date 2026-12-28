<?php
if (PHP_SAPI !== 'cli') exit;
define('DOL_VERSION', $argv[1] ?? '25.0.0-alpha');
require_once __DIR__.'/../class/projectworkflowconfig.class.php';
require_once __DIR__.'/../class/projectworkflows.trait.php';
function dol_include_once($path) {return false;}
function isModEnabled($name) {return $GLOBALS['modules'][$name] ?? false;}
function getDolGlobalInt($key, $default = 0) {return $GLOBALS['settings'][$key] ?? $default;}
function verify($ok) {if (!$ok) throw new RuntimeException('Workflow check failed');}
$modules = array('lmdbadvancedplanning'=>true, 'project'=>true, 'jpsun'=>true);
$key = 'AUTOPROJECT_ON_PROPAL_SIGNED';
$settings = array('JPSUN_'.$key=>1);
verify(!LmdbProjectWorkflowConfig::active($key));
verify(!LmdbProjectWorkflowConfig::massActions());
$modules['jpsun'] = false;
verify(LmdbProjectWorkflowConfig::active($key));
verify(LmdbProjectWorkflowConfig::massActions() === ((int) DOL_VERSION < 25));
$settings['LMDBADVANCEDPLANNING_'.$key] = 0;
verify(!LmdbProjectWorkflowConfig::active($key));
$case = new class {use LmdbProjectWorkflows {parsePlannedWorkloadToSeconds as public parse;}};
verify($case->parse('07:48') === 28080);
verify($case->parse('00:00') === 0);
verify($case->parse('02:60') === null);
verify(lmdbapParseAvailabilityDuration('2 semaines')['unit'] === 'week');
verify(!lmdbapParseAvailabilityDuration('0 jours')['result']);
echo "Workflow fixtures OK\n";
if (isset($argv[2])) {
	require_once $argv[2];
	$modules['jpsun'] = true;
	$conf = (object) array('modules_parts'=>array('hooks'=>array('lmdbadvancedplanning'=>'propalcard:tasklist:projecttasklist:projecttaskscard')));
	verify(!JpsunProjectDelegation::active());
	$conf->modules_parts['triggers']['lmdbadvancedplanning'] = '/lmdbadvancedplanning/core/triggers/';
	verify(JpsunProjectDelegation::active());
	verify(!LmdbProjectWorkflowConfig::active($key));
	$settings['LMDBADVANCEDPLANNING_'.$key] = 1;
	verify(LmdbProjectWorkflowConfig::active($key));
	verify(LmdbProjectWorkflowConfig::massActions() === ((int) DOL_VERSION < 25));
	$modules['lmdbadvancedplanning'] = false;
	verify(!JpsunProjectDelegation::active());
	echo "Handover OK\n";
}
