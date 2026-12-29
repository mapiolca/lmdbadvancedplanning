<?php
if (!defined('DOL_DOCUMENT_ROOT')) exit;
$route = $values['confirmedRoute'];
$jobs = array_column($values['jobs'],null,'id');
$time = static fn(int $minutes): string => sprintf('%02d:%02d',intdiv($minutes,60),$minutes%60);
print '<p>'.$langs->trans('LmdbRoute_team').' · '.dol_escape_htmltag(implode(', ',$route['team'])).' · '.$langs->trans('LmdbRoute_return').' '.$time($route['return']).'</p>';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent"><tr class="liste_titre">';
foreach (['visit','travel','arrival','windowTitle','weather'] as $key) print '<th>'.$langs->trans('LmdbRoute_'.$key).'</th>';
print '</tr>';
foreach ($route['stops'] as $stop) {
	$job = $jobs[$stop['id']];
	print '<tr class="oddeven" id="visit-'.dol_escape_htmltag($stop['id']).'"><td>'.dol_escape_htmltag($job['name'].' · '.($job['place'] ?? '')).'</td>';
	print '<td>'.((int) $stop['drive']).' min</td><td>'.$time($stop['arrive']).'</td><td>'.$time($stop['begin']).' – '.$time($stop['time']).'</td><td>';
	foreach ($stop['weather'] as $entry) print dol_escape_htmltag($entry[0]).' · '.$langs->trans('LmdbRoute_'.$entry[1]).'<br>';
	print '</td></tr>';
}
print '</table></div>';
