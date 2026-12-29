<?php
$res = @include __DIR__.'/../../main.inc.php';
if (!$res) $res = @include __DIR__.'/../main.inc.php';
if (!$res) exit('Dolibarr unavailable');

if (!isModEnabled('lmdbadvancedplanning') || !isModEnabled('projet') || (int) ($conf->entity ?? 0) <= 0 || (int) $user->id <= 0 || $user->socid
	|| (!$user->hasRight('projet','lire') && !$user->hasRight('projet','all','lire'))) {
	accessforbidden();
}
require_once __DIR__.'/class/lmdbplanningroute.class.php';
$langs->loadLangs(array('projects','lmdbadvancedplanning@lmdbadvancedplanning'));
$form = new Form($db);
$object = new LmdbPlanningRoute($db);
$contextpage = 'lmdbplanningroutelist';
$hookmanager->initHooks(array($contextpage,'globalcard'));
$action = GETPOST('action','aZ09');
$arrayfields = array();
foreach (array('ref'=>'Ref','route_date'=>'Date','label'=>'LmdbRoute_depot','status'=>'Status') as $key=>$title) {
	$arrayfields['t.'.$key] = array('label'=>$title,'checked'=>1,'enabled'=>1,'position'=>count($arrayfields)+1);
}
require DOL_DOCUMENT_ROOT.'/core/actions_changeselectedfields.inc.php';
$sortfield = GETPOST('sortfield','aZ09comma');
if (!isset($arrayfields[$sortfield])) $sortfield = 't.route_date';
$sortorder = GETPOST('sortorder','alpha') === 'ASC' ? 'ASC' : 'DESC';
$limit = GETPOSTINT('limit') > 0 ? min(1000,GETPOSTINT('limit')) : $conf->liste_limit;
$page = max(0,GETPOSTINT('page'));
$reset = GETPOSTISSET('button_removefilter') || GETPOSTISSET('button_removefilter_x');
$date = $reset ? null : GETPOSTDATE('rd');
$param = '';
$where = ' FROM '.MAIN_DB_PREFIX.'lmdbplanning_route t WHERE t.entity='.(int) $conf->entity.' AND t.status IN (0,1) AND t.fk_user_creat='.(int) $user->id;
$filterStatus = $reset ? '' : GETPOST('search_status','alpha');
$statuses = ['0'=>$langs->trans('Draft'),'1'=>$langs->trans('LmdbValidated')];
if (in_array($filterStatus,['0','1'],true)) {
	$where .= ' AND t.status='.(int) $filterStatus;
	$param .= '&search_status='.$filterStatus;
}
foreach (array('ref','label') as $field) {
	$search[$field] = $reset ? '' : GETPOST('search_'.$field,'alphanohtml');
	if ($search[$field] !== '') {
		$where .= natural_search('t.'.$field,$search[$field]);
		$param .= '&search_'.$field.'='.urlencode($search[$field]);
	}
}
if ($date > 0) {
	$where .= " AND t.route_date='".dol_print_date($date,'%Y-%m-%d')."'";
	$param .= dol_print_date($date,'&rdyear=%Y&rdmonth=%m&rdday=%d');
}
$count = $db->query('SELECT COUNT(*) AS nb'.$where);
if (!$count) accessforbidden();
$total = (int) $db->fetch_object($count)->nb;
if ($page*$limit >= $total) $page = 0;
$res = $db->query('SELECT t.rowid,t.ref,t.route_date,t.label,t.status'.$where.$db->order($sortfield,$sortorder).$db->plimit($limit,$page*$limit));
if (!$res) accessforbidden();
$num = $db->num_rows($res);
$canCreate = $user->hasRight('projet','creer') || $user->hasRight('projet','all','creer');
$buttons = '<a href="'.dol_buildpath('/lmdbadvancedplanning/routes.php',1).'">'.$langs->trans('LmdbSimulator').'</a> ';
$buttons .= dolGetButtonTitle($langs->trans('LmdbNewRoute'),'','fa fa-plus-circle',dol_buildpath('/lmdbadvancedplanning/route_new.php',1),'',$canCreate);
llxHeader('',$langs->trans('LmdbRouteList'));
print '<form method="post" id="searchFormList" name="searchFormList" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="formfilteraction" value="list">';
print_barre_liste($langs->trans('LmdbRouteList'),$page,$_SERVER['PHP_SELF'],$param,$sortfield,$sortorder,'',$num,$total,'fa-route',0,$buttons,'',$limit);
$left = $conf->main_checkbox_left_column;
$columns = $form->multiSelectArrayWithCheckbox('selectedfields',$arrayfields,$contextpage,$left,1);
$visible = array_filter($arrayfields,static fn($f)=>!empty($f['checked']));
$filter = '<td class="liste_titre center">'.$form->showFilterButtons($left ? 'left' : 'right').'</td>';
print '<div class="div-table-responsive"><table class="liste centpercent"><tr class="liste_titre_filter">'.($left ? $filter : '');
foreach ($visible as $key=>$field) {
	print '<td class="liste_titre">';
	$name = substr($key,2);
	if (isset($search[$name])) print '<input class="flat maxwidth125" name="search_'.$name.'" value="'.dol_escape_htmltag($search[$name]).'">';
	if ($name === 'status') print Form::selectarray('search_status',[''=>$langs->trans('All')]+$statuses,$filterStatus,0,0,0,'',0,0,0,'','minwidth100');
	if ($name === 'route_date') print $form->selectDate($date ?: -1,'rd',0,0,1,'searchFormList');
	print '</td>';
}
print ($left ? '' : $filter).'</tr><tr class="liste_titre">';
if ($left) print getTitleFieldOfList($columns,0,'','','','','class="center"');
foreach ($visible as $key=>$field) print getTitleFieldOfList($field['label'],0,$_SERVER['PHP_SELF'],$key,'',$param,'',$sortfield,$sortorder);
if (!$left) print getTitleFieldOfList($columns,0,'','','','','class="center"');
print '</tr>';
while ($row = $db->fetch_object($res)) {
	$object->id = (int) $row->rowid;
	$object->ref = $row->ref;
	$object->status = (int) $row->status;
	print '<tr class="oddeven">'.($left ? '<td></td>' : '');
	foreach ($visible as $key=>$field) {
		print '<td>'.match ($key) {
			't.ref'=>$object->getNomUrl(1),
			't.route_date'=>dol_print_date($db->jdate($row->route_date),'day'),
			't.label'=>dol_escape_htmltag($row->label),
			't.status'=>$object->getLibStatut(5),
		}.'</td>';
	}
	print ($left ? '' : '<td></td>').'</tr>';
}
if (!$num) print '<tr class="oddeven"><td colspan="'.(count($visible)+1).'"><span class="opacitymedium">'.$langs->trans('NoRecordFound').'</span></td></tr>';
print '</table></div></form>';
llxFooter();
$db->close();
