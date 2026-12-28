<?php
if (!defined('DOL_DOCUMENT_ROOT')) exit;
require_once __DIR__.'/../class/lmdbplanningroute.class.php';
require_once __DIR__.'/../class/routeavailability.class.php';
require_once __DIR__.'/route.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/images.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';
$langs->loadLangs(array('lmdbadvancedplanning@lmdbadvancedplanning','agenda','other','companies','link','projects'));
$hookmanager->initHooks(array('lmdbplanningroute'.$tab,'globalcard'));
$id = GETPOSTINT('id');
$entity = (int) $conf->entity;
$object = new LmdbPlanningRoute($db);
try {
	$object->loadDraft($id,$user,$entity,(new LmdbRouteAvailability($db,$user,$entity))->candidates());
	$upload_dir = $object->documentDirectory();
} catch (Throwable $e) {
	accessforbidden();
}
$permissiontoadd = $permissionnote = $user->hasRight('projet','creer') || $user->hasRight('projet','all','creer');
$action = GETPOST('action','aZ09');
$confirm = GETPOST('confirm','alpha');
$form = new Form($db);
$formfile = new FormFile($db);
$modulepart = $object->module;
$param = '';
$error = 0;
$sortfield = GETPOST('sortfield','aZ09comma');
$sortorder = GETPOST('sortorder','alpha') === 'ASC' ? 'ASC' : 'DESC';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post || in_array($action,array('confirm_deletefile','confirm_deletelink','setnote_private','setnote_public','renamefile','confirm_updateline'),true)) {
	$token = GETPOST('token','alpha',$post ? 2 : 1);
	if (!$token || !is_string($token) || !hash_equals((string) currentToken(),$token) || (!$permissiontoadd && $tab !== 'agenda')) accessforbidden();
}
if ($tab === 'note') {
	if (!$post && str_starts_with($action,'setnote')) accessforbidden();
	include DOL_DOCUMENT_ROOT.'/core/actions_setnotes.inc.php';
	if ($post && str_starts_with($action,'setnote') && !$error && !$object->error) {
		header('Location: '.dol_buildpath('/lmdbadvancedplanning/route_note.php',1).'?id='.$id);
		exit;
	}
} elseif ($tab === 'document') {
	if ($action === 'builddoc') {
		if (!$post || !$permissiontoadd || GETPOST('model','alphanohtml',2) !== 'tournee') accessforbidden();
		try {
			require_once __DIR__.'/../core/modules/lmdbadvancedplanning/doc/pdf_tournee.modules.php';
			$ok = (new pdf_tournee($db))->write_file($object,$langs)>0;
		} catch (Throwable $e) {
			dol_syslog('Route PDF '.get_class($e).' '.basename($e->getFile()).' '.$e->getLine(),LOG_ERR);
			$ok = false;
		}
		setEventMessages($langs->trans($ok ? 'RecordSaved' : 'Error'),null,$ok ? 'mesgs' : 'errors');
		header('Location: '.dol_buildpath('/lmdbadvancedplanning/'.(GETPOST('origin','alpha') === 'card' ? 'routes.php' : 'route_document.php'),1).'?id='.$id);
		exit;
	}
	if (!$post && (GETPOST('sendit','alpha') || GETPOST('linkit','alpha') || GETPOST('renamefilesave','alpha'))) accessforbidden();
	$relativepathwithnofile = $object->element.'/'.dol_sanitizeFileName($object->ref).'/';
	$sortfield = in_array($sortfield,array('name','size','date'),true) ? $sortfield : 'name';
	include DOL_DOCUMENT_ROOT.'/core/actions_linkedfiles.inc.php';
	if ($post && GETPOST('sendit','alpha') && !$error) {
		header('Location: '.dol_buildpath('/lmdbadvancedplanning/route_document.php',1).'?id='.$id);
		exit;
	}
} elseif ($tab !== 'agenda' || !isModEnabled('agenda') || !$user->hasRight('agenda','myactions','read')) accessforbidden();
llxHeader('',$object->ref);
lmdbRouteBanner($object,$tab);
if ($tab === 'note') {
	$cssclass = 'titlefield';
	include DOL_DOCUMENT_ROOT.'/core/tpl/notes.tpl.php';
}
print dol_get_fiche_end();
if ($tab === 'document') {
	lmdbRouteDocuments($object,$permissiontoadd,'document');
	$filearray = dol_dir_list($upload_dir,'files',0,'','(\.meta|_preview.*\.png)$',$sortfield,$sortorder === 'DESC' ? SORT_DESC : SORT_ASC,1);
	include DOL_DOCUMENT_ROOT.'/core/tpl/document_actions_post_headers.tpl.php';
} elseif ($tab === 'agenda') {
	$filters = array();
	foreach (array('search_agenda_label','search_rowid','search_complete','search_filtert') as $key) $filters[$key] = GETPOST($key,'alphanohtml');
	if (!in_array($sortfield,array('a.id','a.datep','a.label','a.percent'),true)) $sortfield = 'a.datep,a.id';
	show_actions_done($conf,$langs,$db,$object,null,0,'','',$filters,$sortfield,$sortorder,$object->module);
}
llxFooter();
$db->close();
