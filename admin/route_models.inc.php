<?php
if (!defined('DOL_DOCUMENT_ROOT')) exit;
require_once __DIR__.'/../core/modules/lmdbadvancedplanning/modules_lmdbplanningroute.php';
$active = isset(ModelePDFLmdbPlanningRoute::liste_modeles($db)['tournee']);
$setting = 'LMDBADVANCEDPLANNING_ROUTE_ADDON_PDF';
$default = $active && getDolGlobalString($setting) === 'tournee';
$operation = GETPOST('action','aZ09');
if (in_array($operation,array('activatepdf','disablepdf','defaultpdf','unsetpdf'),true)) {
	$token = GETPOST('token','alpha',2);
	if (!$user->admin || $_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($token) || !$token || !hash_equals((string) currentToken(),$token)) accessforbidden();
	$db->begin();
	$ok = true;
	if ($operation === 'activatepdf' && !$active) $ok = addDocumentModel('tournee','lmdbplanningroute') > 0;
	if ($operation === 'disablepdf' && $active) $ok = delDocumentModel('tournee','lmdbplanningroute') > 0;
	if ($operation === 'defaultpdf' && !$active) $ok = false;
	if ($ok && $operation !== 'activatepdf') {
		$ok = dolibarr_set_const($db,$setting,$operation === 'defaultpdf' ? 'tournee' : '','chaine',0,'',(int) $conf->entity) > 0;
	}
	if (!$ok) $db->rollback();
	elseif (!$db->commit()) $ok = false;
	setEventMessages($langs->trans($ok ? 'RecordSaved' : 'Error'),null,$ok ? 'mesgs' : 'errors');
	header('Location: '.$url);
	exit;
}
