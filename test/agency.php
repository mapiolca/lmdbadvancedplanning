<?php
/** Standalone fixtures for the native Task boundary, without any real ERP data. */
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../class/agencytime.class.php';
class User {}
function dol_stringtotime(string $value) { return strtotime($value); }
class Task
{
	public $id = 17, $timespent_fk_user, $timespent_duration, $timespent_date, $timespent_note, $timespent_withhour, $timespent_old_duration;
	public $calls = [];
	public function fetchTimeSpent($id) { return $id === 12 ? 1 : 0; }
	public function addTimeSpent($user) { $this->calls[] = 'create'; return 12; }
	public function updateTimeSpent($user) { $this->calls[] = 'update'; return 1; }
	public function delTimeSpent($user) { $this->calls[] = 'delete'; return 1; }
}
function expectAgency(bool $test): void
{
	if (!$test) throw new Exception('Unexpected result');
}
function deniedAgency(callable $fn, int $code): void
{
	try {
		$fn();
	} catch (RuntimeException $e) {
		expectAgency($e->getCode() === $code);
		return;
	}
	throw new Exception('Expected refusal');
}
$task = new Task();
$actor = new User();
$date = '2026-06-02';
$employee = (object) ['fk_user'=>2, 'element_duration'=>28080];
$split = static function (array $rows) use ($date) {
	return LmdbAgencyTime::split($rows, 3, 17, $date);
};
$save = static function (array $state, int $minutes, ?string $revision = null) use ($task, $actor, $date) {
	LmdbAgencyTime::save($task, $actor, 3, $date, $state, $revision ?? $state['revision'], $minutes, 'Test');
};
$initial = $split([$employee]);
expectAgency($initial['employees'] === 28080 && $initial['agency'] === 0);
$save($initial, 0);
deniedAgency(fn() => $save($initial, -1), 400);
deniedAgency(fn() => $save($initial, 600000), 400);
$save($initial, 1260);
expectAgency($task->timespent_fk_user === 3 && $task->timespent_duration === 75600);
$row = (object) ['fk_user'=>3, 'rowid'=>12, 'element_duration'=>75600, 'note'=>$task->timespent_note,
	'invoice_id'=>null, 'invoice_line_id'=>null, 'intervention_id'=>null, 'intervention_line_id'=>null, 'fk_product'=>null];
$state = $split([$employee, $row]);
expectAgency($state['agency'] === 75600 && $state['employees'] === 28080);
deniedAgency(fn() => $save($state, 1260, $initial['revision']), 409);
$save($state, 1260);
$save($state, 468);
expectAgency($task->timespent_old_duration === 75600 && $task->timespent_duration === 28080);
$row->element_duration = 28080;
$save($split([$employee, $row]), 0);
expectAgency($task->calls === ['create','update','delete']);
deniedAgency(fn() => $split([$row, $row]), 409);
foreach (['invoice_id','invoice_line_id','intervention_id','intervention_line_id','fk_product','note'] as $field) {
	$copy = clone $row;
	$copy->$field = 1;
	deniedAgency(fn() => $split([$copy]), 409);
}
echo "Agency time fixtures OK\n";
