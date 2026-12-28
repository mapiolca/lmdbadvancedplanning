<?php
if (!defined('DOL_DOCUMENT_ROOT')) exit;
require_once DOL_DOCUMENT_ROOT.'/hrm/class/establishment.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';
require_once __DIR__.'/../class/routedepots.class.php';
$langs->loadLangs(array('companies','hrm'));
$site = new Establishment($db);
if (GETPOST('action','aZ09') === 'adddepot') {
	$token = GETPOST('token','alpha',2);
	if (!$user->admin || $_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($token) || !$token || !hash_equals((string) currentToken(),$token)) accessforbidden();
	$site->status = Establishment::STATUS_OPEN;
	$site->entity = (int) $conf->entity;
	$site->country_id = GETPOSTINT('countryid',2);
	$country = getCountry($site->country_id,'all');
	$valid = $site->country_id > 0 && is_array($country) && (int) $country['id'] === $site->country_id;
	foreach (array('label','address','zip','town') as $field) {
		$value = GETPOST($field,'alphanohtml',2);
		$site->$field = is_string($value) ? trim($value) : '';
		if (($field !== 'zip' && $site->$field === '') || !$site->validateField($site->fields,$field,$site->$field)) $valid = false;
	}
	if ($valid && $db->begin()) {
		$id = $site->create($user);
		$sites = LmdbRouteDepots::choices($db,(int) $conf->entity,$mysoc,true);
		if ($id > 0 && ($sites[$id] ?? '') !== ''
			&& dolibarr_set_const($db,'LMDBADVANCEDPLANNING_DEPOT_'.$id,1,'yesno',0,'',(int) $conf->entity)>0) {
			if ($db->commit()) {
				setEventMessages($langs->trans('RecordSaved'),null,'mesgs');
				header('Location: '.$url.'?tab=depots');
				exit;
			}
		} else $db->rollback();
	}
	setEventMessages($langs->trans('LmdbInvalidDepot'),null,'errors');
}
