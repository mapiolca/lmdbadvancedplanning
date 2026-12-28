<?php
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formfile.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formactions.class.php';

function lmdbRouteBanner(LmdbPlanningRoute $object, string $tab): void
{
	global $langs, $user;
	$langs->loadLangs(array('agenda','other','companies'));
	$url = dol_buildpath('/lmdbadvancedplanning/',1);
	$id = '?id='.(int) $object->id;
	$notes = (int) (trim((string) $object->note_private) !== '') + (int) (trim((string) $object->note_public) !== '');
	$files = count(dol_dir_list($object->documentDirectory(),'files',0,'','(\.meta|_preview.*\.png)$'));
	$head = array(
		array($url.'routes.php'.$id,$langs->trans('LmdbRouteCard'),'card'),
		array($url.'route_note.php'.$id,$langs->trans('Notes').($notes ? ' <span class="badge">'.$notes.'</span>' : ''),'note'),
		array($url.'route_document.php'.$id,$langs->trans('Documents').($files ? ' <span class="badge">'.$files.'</span>' : ''),'document'),
	);
	if (isModEnabled('agenda') && $user->hasRight('agenda','myactions','read')) {
		$head[] = array($url.'route_agenda.php'.$id,$langs->trans('Events').'/'.$langs->trans('Agenda'),'agenda');
	}
	$h = count($head);
	complete_head_from_modules($GLOBALS['conf'],$langs,$object,$head,$h,'lmdbplanningroute@lmdbadvancedplanning');
	print dol_get_fiche_head($head,$tab,$langs->trans('LmdbRouteCard'),-1,'fa-route');
	$back = '<a href="'.$url.'list.php">'.$langs->trans('BackToList').'</a>';
	$ref = dol_sanitizeFileName($object->ref);
	$file = $object->documentDirectory().'/'.$ref.'.pdf';
	$thumb = $file.'_preview.png';
	$left = '';
	if (!getDolGlobalString('MAIN_DISABLE_PDF_THUMBS') && is_file($file) && is_file($thumb) && !is_link($file) && !is_link($thumb) && filemtime($thumb)>=filemtime($file)) {
		$link = DOL_URL_ROOT.'/document.php?modulepart=lmdbadvancedplanning&amp;attachment=0&amp;file='.rawurlencode($object->element.'/'.$ref.'/'.$ref.'.pdf');
		$left = '<div class="floatleft inline-block valignmiddle divphotoref"><div class="photoref"><a href="'.$link.'"><img class="photo photowithborder" height="80" alt="PDF" src="'.$link.'_preview.png&amp;v='.filemtime($thumb).'"></a></div></div>';
	}
	dol_banner_tab($object,'id',$back,0,'rowid','ref','<div class="refidno">'.dol_escape_htmltag($object->label).' · '.dol_print_date($object->route_date,'day').'</div>','',0,$left);
	print '<div class="underbanner clearboth"></div>';
}

function lmdbRouteDocuments(LmdbPlanningRoute $route, bool $write, string $origin = 'card'): void
{
	global $db,$langs;
	require_once __DIR__.'/../core/modules/lmdbadvancedplanning/modules_lmdbplanningroute.php';
	$generate = $write && isset(ModelePDFLmdbPlanningRoute::liste_modeles($db)['tournee']);
	$url = dol_buildpath('/lmdbadvancedplanning/route_document.php',1).'?id='.(int) $route->id.'&origin='.$origin;
	if ($generate) print '<div class="opacitymedium">'.$langs->trans('LmdbRoutePDF').'</div>';
	// The native attachments template already lists files and handles uploads on its tab.
	if ($origin === 'document' && !$generate) return;
	$directory = $origin === 'card' ? $route->documentDirectory() : '';
	$files = new FormFile($db);
	print $files->showdocuments($route->module.':LmdbPlanningRoute',$route->element.'/'.dol_sanitizeFileName($route->ref),$directory,$url,(int) $generate,0,getDolGlobalString('LMDBADVANCEDPLANNING_ROUTE_ADDON_PDF'),1,1,0,0,0,'','','','','',$route);
}
