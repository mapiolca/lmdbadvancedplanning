<?php
$res = @include __DIR__.'/../../main.inc.php';
if (!$res) $res = @include __DIR__.'/../main.inc.php';
if (!$res) exit;
if (!isModEnabled('lmdbadvancedplanning') || !isModEnabled('projet') || (int) ($conf->entity ?? 0) <= 0 || (int) $user->id <= 0 || $user->socid
	|| !$user->hasRight('projet','all','lire')) accessforbidden();
require_once __DIR__.'/class/planningsnapshot.class.php';
$langs->loadLangs(['projects','lmdbadvancedplanning@lmdbadvancedplanning']);
$entity = (int)$conf->entity;
try {
	$snapshot = LmdbPlanningSnapshot::read($entity);
} catch (Throwable $e) {
	accessforbidden();
}
$year = GETPOSTINT('year') ?: 2026;
if (!isset($snapshot['years'][$year])) accessforbidden();
[$first,$length,$totals,$jobs] = $snapshot['years'][$year];
$base = new DateTimeImmutable($first);
$links = $snapshot['links'][$year];
$ids = array_map('intval',array_column($links,1));
$sql = "SELECT t.rowid,t.fk_projet,p.ref,t.ref AS taskref,d.work_date,d.staff FROM ".MAIN_DB_PREFIX."projet_task t"
	." JOIN ".MAIN_DB_PREFIX."projet p ON p.rowid=t.fk_projet AND p.entity=".$entity." AND p.fk_soc IS NULL"
	." LEFT JOIN ".MAIN_DB_PREFIX."lmdbplanning_day d ON d.fk_task=t.rowid"
	." WHERE t.entity=".$entity." AND t.rowid IN (".$db->sanitize(implode(',',$ids)).")";
$result = $db->query($sql);
if (!$result) accessforbidden();
$live = $refs = [];
while ($rec = $db->fetch_object($result)) {
	$id = (int)$rec->rowid;
	$refs[$id] = [(int)$rec->fk_projet,$rec->ref,$rec->taskref];
	if ($rec->work_date) $live[$id][$rec->work_date] = (int)$rec->staff;
}
$dates = $months = [];
for ($i=0;$i<$length;$i++) {
	$date = $base->modify('+'.$i.' days');
	$dates[$i] = $date;
	$months[(int)$date->format('n')][] = $i;
}
$month = GETPOSTINT('month');
if (!isset($months[$month])) $month = $year===2026 ? 6 : (int)$base->format('n');
$count = $diff = 0;
foreach ($jobs as [$row,$name,$rows]) {
	[$pid,$tid] = $links[$row];
	if (($refs[$tid][0] ?? 0)!==$pid) accessforbidden();
	foreach ($rows[0][5] as $i=>$v) {
		if (!is_int($v)) continue;
		$count++;
		if (($live[$tid][$dates[$i]->format('Y-m-d')] ?? null)!==$v) $diff++;
	}
}
$url = dol_buildpath('/lmdbadvancedplanning/compare.php',1);
$board = dol_buildpath('/lmdbadvancedplanning/planning.php',1);
llxHeader('', $langs->trans('LmdbCompare'), '', '', 0, 0, [], ['/lmdbadvancedplanning/css/compare.css']);
print load_fiche_titre($langs->trans('LmdbCompare'),'<a href="'.$board.'">'.$langs->trans('LmdbPlanning').'</a>','project');
print '<section id="lmdb-compare"><nav>';
foreach (array_keys($snapshot['years']) as $y) {
	print '<a class="'.($y===$year?'badge badge-status4':'bold').'" href="'.$url.'?year='.$y.'">'.$y.'</a>';
}
foreach ($months as $m=>$indexes) {
	print '<a class="'.($m===$month?'badge badge-status4':'').'" href="'.$url.'?year='.$year.'&amp;month='.$m.'">'.dol_print_date($dates[$indexes[0]]->getTimestamp(),'%b').'</a>';
}
print '</nav><p>'.$langs->trans('LmdbCounts',count($jobs),$count,$diff).' · '.$langs->trans('LmdbSnapshotHelp').'</p>';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent"><thead><tr class="liste_titre">';
foreach (['Project','Date','Status','Duration','LmdbSold','LmdbProgress'] as $label) print '<th>'.$langs->trans($label).'</th>';
foreach ($months[$month] as $i) {
	$date = $dates[$i];
	print '<th title="'.$date->format('Y-m-d').'">'.dol_print_date($date->getTimestamp(),'%a').'<br>'.$date->format('d').'</th>';
}
print '</tr></thead><tbody>';
$cell = static function ($value,$note,$date,bool $changed=false) use ($langs) {
	$class = $changed ? 'changed' : ($value!==null ? 'filled' : ((int)$date->format('N')>5 ? 'weekend' : ''));
	if ($note) $class .= ' annotated';
	$text = $value===null ? '' : (is_numeric($value) ? price($value,0,$langs,0,0) : dol_escape_htmltag((string)$value));
	print '<td class="'.$class.'" title="'.dol_escape_htmltag((string)$note).'">'.$text.'</td>';
};
foreach ($totals as $k=>[$values,$notes]) {
	print '<tr class="liste_titre"><th colspan="6">'.$langs->trans(['LmdbExpected','LmdbRecorded','LmdbLeave','LmdbAvailable'][$k]).'</th>';
	foreach ($months[$month] as $i) $cell($values[$i] ?? null,$notes[$i] ?? '',$dates[$i]);
	print '</tr>';
}
foreach ($jobs as [$row,$name,$rows,$note]) {
	[$pid,$tid] = $links[$row];
	foreach ($rows as $k=>[$stamp,$status,$duration,$sold,$progress,$values,$notes]) {
		print '<tr class="'.($k?'actual':'planned').'">';
		if (!$k) {
			print '<th rowspan="2" title="'.dol_escape_htmltag($name.($note?" — ".$note:'')).'"><a href="'.DOL_URL_ROOT.'/projet/card.php?id='.(int)$pid.'">'.dol_escape_htmltag($name).'</a>';
			print '<br><a class="opacitymedium" href="'.DOL_URL_ROOT.'/projet/tasks/task.php?id='.(int)$tid.'">'.dol_escape_htmltag($refs[$tid][2]).'</a> · <a href="'.$board.'?id='.(int)$pid.'">'.$langs->trans('LmdbGrid').'</a></th>';
		}
		if (is_string($stamp) && preg_match('~^(\d{2})/(\d{2})/(\d{4})$~D',$stamp,$parts)) {
			$stamp = dol_print_date(dol_mktime(12,0,0,(int)$parts[2],(int)$parts[1],(int)$parts[3]),'day');
		}
		print '<td>'.dol_escape_htmltag((string)$stamp).'</td><td>'.dol_escape_htmltag($status).'</td>';
		foreach ([$duration,$sold,$progress] as $j=>$v) {
			print '<td>'.(is_numeric($v) ? price(round($v*($k && $j===2?100:1),2),0,$langs,0,0).($k && $j===2?' %':'') : '—').'</td>';
		}
		foreach ($months[$month] as $i) {
			$v = $values[$i] ?? null;
			$current = $live[$tid][$dates[$i]->format('Y-m-d')] ?? null;
			$changed = !$k && (is_int($v)?$v!==$current:$current!==null);
			$hint = $notes[$i] ?? '';
			if ($changed) $hint .= ' · Dolibarr '.($current ?? '—');
			$cell($v,$hint,$dates[$i],$changed);
		}
		print '</tr>';
	}
}
print '</tbody></table></div></section>';
llxFooter();
$db->close();
