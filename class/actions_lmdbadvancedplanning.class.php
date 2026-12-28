<?php

require_once DOL_DOCUMENT_ROOT.'/core/class/commonhookactions.class.php';

require_once __DIR__.'/projectworkflowconfig.class.php';
require_once __DIR__.'/projectworkflows.trait.php';

class ActionsLmdbAdvancedPlanning extends CommonHookActions
{
	use LmdbProjectWorkflows;
	private $db;

	public function __construct($db)
	{
		$this->db = $db;
	}

	/** Core only auto-detects PDF previews for a fixed set of built-in elements. */
	public function formDolBanner($parameters, &$object, &$action, $hookmanager): int
	{
		global $conf;
		if (!$object instanceof LmdbPlanningRoute || !$object->id || (int) $object->entity !== (int) $conf->entity
			|| getDolGlobalString('MAIN_DISABLE_PDF_THUMBS') || !is_string($parameters['morehtmlleft'] ?? null)) return 0;

		$ref = dol_sanitizeFileName($object->ref);
		$file = $object->documentDirectory().'/'.$ref.'.pdf';
		$thumb = $file.'_preview.png';
		if (!is_file($file) || !is_file($thumb) || is_link($file) || is_link($thumb) || !filesize($thumb) || filemtime($thumb)<filemtime($file)) return 0;

		// Keep the native photo container and all other contributions to the banner.
		$picto = img_picto('No photo','object_'.$object->picto);
		$link = DOL_URL_ROOT.'/document.php?modulepart=lmdbadvancedplanning&amp;attachment=0&amp;file='.rawurlencode($object->element.'/'.$ref.'/'.$ref.'.pdf');
		$height = empty($conf->dol_optimize_smallscreen) ? 80 : 60;
		$image = '<a href="'.$link.'"><img class="photo photowithborder" height="'.$height.'" alt="PDF" src="'.$link.'_preview.png&amp;v='.filemtime($thumb).'"></a>';
		$parameters['morehtmlleft'] = str_replace($picto,$image,$parameters['morehtmlleft']);
		return 0;
	}

	public function checkSecureAccess($parameters, &$object, &$action, $hookmanager): int
	{
		global $conf, $user;
		if (($parameters['modulepart'] ?? '') !== 'lmdbadvancedplanning') return 0;
		$actor = $parameters['fuser'] ?? null;
		$file = $parameters['original_file'] ?? '';
		$entity = (int) $conf->entity;
		if (!isModEnabled('lmdbadvancedplanning') || !isModEnabled('projet') || !$actor instanceof User || !$actor->id
			|| $actor->socid || (int) $actor->id !== (int) $user->id || (int) $parameters['entity'] !== $entity
			|| (!$actor->hasRight('projet','lire') && !$actor->hasRight('projet','all','lire'))
			|| !is_string($file) || !is_file($file) || is_link($file)) return 0;
		require_once __DIR__.'/lmdbplanningroute.class.php';
		require_once __DIR__.'/routeavailability.class.php';
		$ref = basename(dirname($file));
		$res = $this->db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."lmdbplanning_route WHERE entity=".$entity." AND fk_user_creat=".(int) $actor->id." AND ref='".$this->db->escape($ref)."'");
		if (!$res || !($row = $this->db->fetch_object($res))) return 0;
		try {
			$route = new LmdbPlanningRoute($this->db);
			$route->loadDraft((int) $row->rowid,$actor,$entity,(new LmdbRouteAvailability($this->db,$actor,$entity))->candidates());
			$dir = $route->documentDirectory();
			if (dirname($file) !== $dir || realpath(dirname($file)) !== realpath($dir)) return 0;
		} catch (Throwable $e) {
			return 0;
		}
		$this->results = array('accessallowed'=>1, 'original_file'=>$file);
		return 1;
	}

    public function addHtmlHeader($parameters, &$object, &$action, $hookmanager): int
    {
        global $user;

        $native = '/projet/ganttview.php';
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        $this->resprints = '';
        if (substr($script, -strlen($native)) !== $native
            || (!$user->hasRight('projet', 'lire') && !$user->hasRight('projet', 'all', 'lire'))) {
            return 0;
        }

        $query = array();
        foreach (array('id', 'ref', 'mode', 'withproject') as $key) {
            if (isset($_GET[$key]) && is_string($_GET[$key])) {
                $query[$key] = $_GET[$key];
            }
        }
        $target = dol_buildpath('/lmdbadvancedplanning/planning.php', 1);
        if ($query) {
            $target .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $this->resprints = '<meta http-equiv="refresh" content="0;url='.dol_escape_htmltag($target).'">'."\n";
        return 0;
    }

	/** @param array<string,string> $parameters */
	public function doActions($parameters, &$object, &$action, $hookmanager): int
	{
		global $user, $langs, $conf;
		if ($object instanceof Propal && in_array('propalcard', explode(':', $parameters['context'] ?? ''), true)) {
			return $this->proposalAction($parameters, $object, $action, $hookmanager);
		}
		if ($action !== 'lmdbsite' || !in_array('projectcard', explode(':', $parameters['context'] ?? ''), true)) return 0;
		$token = GETPOST('token', 'alpha', 2);
		if (!$object instanceof Project || $object->id <= 0 || !isModEnabled('lmdbadvancedplanning')
			|| !isModEnabled('societe') || $user->socid || $_SERVER['REQUEST_METHOD'] !== 'POST'
			|| !is_string($token) || $token === '' || !hash_equals((string) currentToken(), $token)
			|| !$user->hasRight('societe', 'contact', 'lire') || !$user->hasRight('societe', 'lire')
			|| (!$user->hasRight('projet', 'creer') && !$user->hasRight('projet', 'all', 'creer'))
			|| (!$user->hasRight('projet', 'lire') && !$user->hasRight('projet', 'all', 'lire'))
			|| $object->restrictedProjectArea($user, 'read') <= 0 || $object->restrictedProjectArea($user, 'write') <= 0) {
			accessforbidden();
		}
		require_once __DIR__.'/projectsite.class.php';
		$langs->load('lmdbadvancedplanning@lmdbadvancedplanning');
		$choice = GETPOST('lmdbcontact', 'alphanohtml', 2);
		$link = GETPOST('lmdblink', 'alphanohtml', 2);
		try {
			if (!is_string($choice) || !preg_match('/^(-1|0|[1-9][0-9]*)$/D', $choice)
				|| !is_string($link) || !ctype_digit($link)) throw new RuntimeException('LmdbSiteError');
			LmdbProjectSite::save($object, $user, (int) $conf->entity, (int) $link, max(0, (int) $choice));
			setEventMessages($langs->trans('RecordSaved'), null, 'mesgs');
		} catch (RuntimeException $e) {
			setEventMessages($langs->trans('LmdbSiteError'), null, 'errors');
		}
		header('Location: '.DOL_URL_ROOT.'/projet/card.php?id='.(int) $object->id);
		exit;
	}

	/** @param array<string,string> $parameters */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager): int
	{
		global $user, $langs, $conf, $db;
		$this->resprints = '';
		if (!in_array('projectcard', explode(':', $parameters['context'] ?? ''), true) || !$object instanceof Project
			|| $object->id <= 0 || (int) $object->entity !== (int) $conf->entity || $user->socid
			|| !isModEnabled('lmdbadvancedplanning') || !isModEnabled('societe')
			|| in_array($action, array('edit', 'presend', 'create', 'update'), true)
			|| !$user->hasRight('societe', 'contact', 'lire') || !$user->hasRight('societe', 'lire')
			|| (!$user->hasRight('projet', 'lire') && !$user->hasRight('projet', 'all', 'lire'))
			|| $object->restrictedProjectArea($user, 'read') <= 0) return 0;
		require_once __DIR__.'/projectsite.class.php';
		$langs->load('lmdbadvancedplanning@lmdbadvancedplanning');
		$html = '<div class="left fichecenter"><strong>'.$langs->trans('LmdbProjectAddress').'</strong> ';
		try {
			$site = LmdbProjectSite::read($object, $user, (int) $conf->entity);
			$source = $site['source'];
			if (!$site['id']) $html .= '<span class="opacitymedium">'.$langs->trans('LmdbProjectDefault').'</span> ';
			if ($source) {
				$html .= $source->getNomUrl(1).' '.dol_escape_htmltag($source->getFullAddress(1, ', '));
			} else {
				$html .= '—';
			}
			if (($user->hasRight('projet', 'creer') || $user->hasRight('projet', 'all', 'creer'))
				&& $object->restrictedProjectArea($user, 'write') > 0) {
				$form = new Form($db);
				$select = $form->selectcontacts(0, $site['id'] ?: -1, 'lmdbcontact', 1, '', '', 0, 'minwidth300', 0, 1);
				if (is_string($select)) {
					$html .= '<details><summary class="cursorpointer">'.img_edit().' '.$langs->trans('Modify').'</summary>'
						.'<form method="post" action="'.DOL_URL_ROOT.'/projet/card.php?id='.(int) $object->id.'">'
						.'<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="lmdbsite">'
						.'<input type="hidden" name="lmdblink" value="'.$site['link'].'">'
						.'<label for="lmdbcontact">'.$langs->trans('Contact').'</label> '.$select
						.' <button class="button" type="submit">'.$langs->trans('Save').'</button>'
						.' <span class="opacitymedium">'.$langs->trans('LmdbSiteReset').'</span></form></details>';
				}
			}
		} catch (RuntimeException $e) {
			$html .= $langs->trans('LmdbSiteError');
		}
		// Project cards do not print resPrint for addMoreActionsButtons.
		print $html.'</div>';
		return 0;
	}
}
