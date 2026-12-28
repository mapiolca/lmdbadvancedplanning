<?php
if (!defined('DOL_DOCUMENT_ROOT')) exit;
$form = new Form($db);
print '<p>'.$langs->trans('LmdbDepotHelp').'</p>';
print '<table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('Address').'</th><th class="right">'.$langs->trans('LmdbRoute_depot').'</th></tr>';
$sites = LmdbRouteDepots::choices($db,(int) $conf->entity,$mysoc,true);
foreach ($sites as $key=>$name) {
	print '<tr class="oddeven"><td>'.($name !== '' ? dol_escape_htmltag($name) : $langs->trans('LmdbInvalidDepot')).'</td><td class="right">';
	print ajax_constantonoff('LMDBADVANCEDPLANNING_DEPOT_'.$key,array(),(int) $conf->entity);
	print '</td></tr>';
}
if (!$sites) print '<tr class="oddeven"><td colspan="2">'.$langs->trans('NoRecordFound').'</td></tr>';
print '</table>';
print load_fiche_titre($langs->trans('LmdbAddDepot'));
print '<form method="post" action="'.$url.'?tab=depots"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="adddepot">';
print '<table class="border centpercent">';
foreach (array('label'=>'Label','address'=>'Address','zip'=>'Zip','town'=>'Town') as $field=>$title) {
	print '<tr><td class="titlefield'.($field !== 'zip' ? ' fieldrequired' : '').'"><label for="'.$field.'">'.$langs->trans($title).'</label></td>';
	print '<td><input id="'.$field.'" name="'.$field.'" class="minwidth200" value="'.dol_escape_htmltag((string) $site->$field).'"'.($field !== 'zip' ? ' required' : '').'></td></tr>';
}
print '<tr><td class="fieldrequired">'.$langs->trans('Country').'</td><td>'.$form->select_country($site->country_id ?: $mysoc->country_id,'countryid').'</td></tr></table>';
print '<div class="center"><button class="button button-save">'.$langs->trans('Create').'</button></div></form>';
