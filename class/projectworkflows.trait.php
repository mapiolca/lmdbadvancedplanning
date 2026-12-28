<?php
/* Project workflows adapted from JPSUN 8f051626, Pierre Ardoin.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

require_once __DIR__."/../lib/delivery.lib.php";
trait LmdbProjectWorkflows
{
	private function proposalAction($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		$contexts = explode(':', $parameters['context']);
		if (!in_array('propalcard', $contexts, true)) {
			return 0;
		}
		if (!LmdbProjectWorkflowConfig::active('AUTOPROJECT_ON_PROPAL_SIGNED') || !isModEnabled('project') || $user->socid || !isModEnabled('propal') || !$user->hasRight('propal', 'lire') || !($user->hasRight('projet', 'lire') || $user->hasRight('projet', 'all', 'lire'))) {
			return 0;
		}
		if (empty($object) || empty($object->id)) {
			return 0;
		}
		if ($action !== 'confirm_closeas') {
			return 0;
		}
		if (GETPOSTINT('statut') !== (int) $object::STATUS_SIGNED) {
			return 0;
		}
		if (GETPOST('cancel', 'alpha') || GETPOST('confirm', 'alpha') !== 'yes') {
			return 0;
		}

		global $conf;
		$token = GETPOST('token', 'alpha');
		if (!is_string($token) || $token === '' || !hash_equals((string) currentToken(), $token)
			|| (int) $object->entity !== (int) $conf->entity || (int) $object->status !== Propal::STATUS_VALIDATED
			|| !(getDolGlobalString('MAIN_USE_ADVANCED_PERMS') ? $user->hasRight('propal', 'propal_advance', 'close') : $user->hasRight('propal', 'creer'))) {
			accessforbidden();
		}
		$langs->load('lmdbadvancedplanning@lmdbadvancedplanning');

		$propalAlreadyLinkedToProject = $this->propalAlreadyLinkedToProject($object);
		$availabilityId = lmdbapGetPropalAvailabilityId($object);
		$deliveryDate = lmdbapGetPropalDeliveryDate($object);

		if (GETPOSTINT('lmdbap_autoproject_guard_confirmed')) {
			if ($deliveryDate <= 0) {
				if ($availabilityId <= 0) {
					$availabilityId = GETPOSTINT('lmdbap_autoproject_availability_id');
					$result = $this->setPropalAvailabilityFromSignatureGuard($object, $availabilityId, $user, $langs);
					if ($result < 0) {
						return -1;
					}
				} elseif ($this->validatePropalAvailabilityDuration($availabilityId, $langs) < 0) {
					return -1;
				}
			}

			if ($propalAlreadyLinkedToProject || empty($object->socid)) {
				return 0;
			}

			$projects = $this->getCustomerProjectsForAutoProjectGuard((int) $object->socid, $user);
			if (empty($projects)) {
				return 0;
			}

			$choice = GETPOST('lmdbap_autoproject_guard_choice', 'aZ09');
			if ($choice === 'new') {
				return 0;
			}
			if ($choice !== 'existing') {
				$this->error = $langs->trans('LmdbapAutoProjectGuardInvalidChoice');
				$this->errors[] = $this->error;
				setEventMessages($this->error, null, 'errors');
				return -1;
			}

			$projectId = GETPOSTINT('lmdbap_autoproject_existing_project_id');
			$project = $this->fetchAutoProjectGuardProject($projectId, (int) $object->socid, $user);
			if (!is_object($project) || empty($project->id)) {
				$this->error = $langs->trans('LmdbapAutoProjectGuardInvalidProject');
				$this->errors[] = $this->error;
				setEventMessages($this->error, null, 'errors');
				return -1;
			}

			$result = $this->linkPropalToExistingProject($object, $project, $user, $langs);
			if ($result < 0) {
				setEventMessages($this->error, $this->errors, 'errors');
				return -1;
			}

			setEventMessages($langs->trans('LmdbapAutoProjectGuardProjectLinked', $object->ref, $project->ref), null, 'mesgs');
			return 0;
		}

		if (GETPOST('confirm', 'alpha') !== 'yes') {
			return 0;
		}

		if ($deliveryDate <= 0 && $availabilityId > 0 && $this->validatePropalAvailabilityDuration($availabilityId, $langs) < 0) {
			return -1;
		}

		$needsAvailability = ($deliveryDate <= 0 && $availabilityId <= 0);
		$projects = (!$propalAlreadyLinkedToProject && !empty($object->socid) ? $this->getCustomerProjectsForAutoProjectGuard((int) $object->socid, $user) : array());
		if (!$needsAvailability && empty($projects)) {
			return 0;
		}

		$action = 'lmdbap_autoproject_guard';
		return 1;
	}

	/**
	 * Hook called after Dolibarr built a confirmation modal.
	 *
	 * @param	array		$parameters		Hook metadata
	 * @param	CommonObject	$object		Current object
	 * @param	string		$action		Current action
	 * @param	HookManager	$hookmanager	Hook manager
	 * @return	int					0 to append, 1 to replace
	 */
	public function formConfirm($parameters, &$object, &$action, $hookmanager)
	{
		global $db, $form, $langs, $user;

		$contexts = explode(':', $parameters['context']);
		if (!in_array('propalcard', $contexts, true)) {
			return 0;
		}
		if (!LmdbProjectWorkflowConfig::active('AUTOPROJECT_ON_PROPAL_SIGNED') || !isModEnabled('project') || $user->socid || !isModEnabled('propal') || !$user->hasRight('propal', 'lire') || !($user->hasRight('projet', 'lire') || $user->hasRight('projet', 'all', 'lire'))) {
			return 0;
		}
		if ($action !== 'lmdbap_autoproject_guard') {
			return 0;
		}
		if (empty($object) || empty($object->id)) {
			return 0;
		}

		$needsAvailability = (lmdbapGetPropalDeliveryDate($object) <= 0 && lmdbapGetPropalAvailabilityId($object) <= 0);
		$projects = (!$this->propalAlreadyLinkedToProject($object) && !empty($object->socid) ? $this->getCustomerProjectsForAutoProjectGuard((int) $object->socid, $user) : array());
		if (!$needsAvailability && empty($projects)) {
			return 0;
		}
		if (!is_object($form)) {
			require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
			$form = new Form($db);
		}

		$langs->loadLangs(array('lmdbadvancedplanning@lmdbadvancedplanning', 'propal'));

		$formquestion = array();
		$this->addAutoProjectGuardHiddenFields($formquestion);
		if ($needsAvailability) {
			$formquestion[] = $this->buildAutoProjectDeliveryDelayQuestion();
		}
		if (!empty($projects)) {
			$formquestion[] = $this->buildAutoProjectGuardQuestion($projects);
			$formquestion[] = array('type' => 'onecolumn', 'value' => $this->buildAutoProjectGuardScript());
		}

		$this->resprints = $form->formconfirm(
			$_SERVER['PHP_SELF'].'?id='.$object->id,
			$langs->trans('LmdbapAutoProjectSignatureGuardTitle'),
			$langs->trans('LmdbapAutoProjectSignatureGuardConfirmText'),
			'confirm_closeas',
			$formquestion,
			'',
			1,
			($needsAvailability && !empty($projects) ? 430 : 340),
			700,
			0,
			$langs->trans('Yes'),
			$langs->trans('LmdbapAutoProjectGuardCancelSignature')
		);
		return 1;
	}

	/**
	 * Build the required delivery delay row added to the signature guard modal.
	 *
	 * @return	array	Form question row
	 */
	private function buildAutoProjectDeliveryDelayQuestion()
	{
		global $form, $langs;

		ob_start();
		$form->selectAvailabilityDelay('', 'lmdbap_autoproject_availability_id', '', 1, 'minwidth300 maxwidth500');
		$availabilitySelect = ob_get_clean();

		return array(
			'type' => 'other',
			'name' => 'lmdbap_autoproject_availability_id',
			'label' => $langs->trans('LmdbapAutoProjectDeliveryDelayLabel'),
			'value' => $availabilitySelect
		);
	}

	/**
	 * Save the delivery delay selected in the signature guard.
	 *
	 * @param	CommonObject	$object			Proposal object
	 * @param	int				$availabilityId	Availability id
	 * @param	User			$user			Current user
	 * @param	Translate		$langs			Language object
	 * @return	int								1 if OK, <0 if KO
	 */
	private function setPropalAvailabilityFromSignatureGuard(&$object, $availabilityId, $user, $langs)
	{
		$availabilityId = (int) $availabilityId;
		if ($this->validatePropalAvailabilityDuration($availabilityId, $langs) < 0) {
			return -1;
		}

		if (!$user->hasRight('propal', 'creer') || !method_exists($object, 'set_availability')) {
			$this->error = $langs->trans('LmdbapAutoProjectDeliveryDelaySaveError');
			$this->errors[] = $this->error;
			setEventMessages($this->error, null, 'errors');
			return -1;
		}

		$result = $object->set_availability($user, $availabilityId);
		if ($result < 0) {
			$this->error = !empty($object->error) ? $object->error : $langs->trans('LmdbapAutoProjectDeliveryDelaySaveError');
			$this->errors[] = $this->error;
			setEventMessages($this->error, $object->errors, 'errors');
			return -1;
		}

		$object->availability_id = $availabilityId;
		$object->fk_availability = $availabilityId;

		return 1;
	}

	/**
	 * Ensure the selected delivery delay can be used for project date calculation.
	 *
	 * @param	int			$availabilityId	Availability id
	 * @param	Translate	$langs			Language object
	 * @return	int							1 if OK, <0 if KO
	 */
	private function validatePropalAvailabilityDuration($availabilityId, $langs)
	{
		$availabilityId = (int) $availabilityId;
		if ($availabilityId <= 0) {
			$this->error = $langs->trans('LmdbapAutoProjectDeliveryDelayRequired');
			$this->errors[] = $this->error;
			setEventMessages($this->error, null, 'errors');
			return -1;
		}

		$duration = lmdbapGetAvailabilityDurationSpec($this->db, $availabilityId, $langs);
		if ($duration['result'] <= 0) {
			$label = trim(($duration['label'] ?? '').' '.($duration['code'] ?? ''));
			if ($label === '') {
				$label = (string) $availabilityId;
			}
			$this->error = $langs->trans('LmdbapAutoProjectDeliveryDelayInvalid', $label);
			$this->errors[] = $this->error;
			setEventMessages($this->error, null, 'errors');
			return -1;
		}

		return 1;
	}

	/**
	 * Add the native close/signature values as hidden fields for the guard modal.
	 *
	 * @param	array		$formquestion	Form question array
	 * @return	void
	 */
	private function addAutoProjectGuardHiddenFields(&$formquestion)
	{
		$formquestion[] = array('type' => 'hidden', 'name' => 'statut', 'value' => (string) GETPOSTINT('statut'));
		$formquestion[] = array('type' => 'hidden', 'name' => 'note_private', 'value' => GETPOST('note_private', 'restricthtml'));
		$formquestion[] = array('type' => 'hidden', 'name' => 'lmdbap_autoproject_guard_confirmed', 'value' => '1');

		foreach (array('generate_deposit', 'validate_generated_deposit') as $field) {
			if (GETPOSTISSET($field)) {
				$formquestion[] = array('type' => 'hidden', 'name' => $field, 'value' => '1');
			}
		}

		foreach (array('cond_reglement_id') as $field) {
			if (GETPOSTISSET($field)) {
				$formquestion[] = array('type' => 'hidden', 'name' => $field, 'value' => (string) GETPOSTINT($field));
			}
		}

		foreach (array(
			'datef',
			'datefday',
			'datefmonth',
			'datefyear',
			'datefhour',
			'datefmin',
			'date_pointoftax',
			'date_pointoftaxday',
			'date_pointoftaxmonth',
			'date_pointoftaxyear',
			'date_pointoftaxhour',
			'date_pointoftaxmin',
			'backtopage',
			'backtopageforcancel',
			'contextpage',
			'optioncss'
		) as $field) {
			if (GETPOSTISSET($field)) {
				$formquestion[] = array('type' => 'hidden', 'name' => $field, 'value' => GETPOST($field, 'alphanohtml'));
			}
		}
	}

	/**
	 * Build the auto-project guard row added to the second signature modal.
	 *
	 * @param	array	$projects	Eligible projects
	 * @return	array				Form question row
	 */
	private function buildAutoProjectGuardQuestion($projects)
	{
		global $form, $langs;

		$projectOptions = array();
		foreach ($projects as $project) {
			$projectOptions[(int) $project['id']] = $project['label'];
		}

		if (is_object($form) && method_exists($form, 'selectarray')) {
			$projectSelect = $form->selectarray(
				'lmdbap_autoproject_existing_project_id',
				$projectOptions,
				'',
				0,
				0,
				0,
				'',
				0,
				0,
				0,
				'',
				'flat minwidth300 maxwidth500',
				1
			);
		} else {
			$projectSelect = '<select class="flat minwidth300 maxwidth500" name="lmdbap_autoproject_existing_project_id" id="lmdbap_autoproject_existing_project_id">';
			foreach ($projectOptions as $projectId => $projectLabel) {
				$projectSelect .= '<option value="'.((int) $projectId).'">'.dol_escape_htmltag($projectLabel).'</option>';
			}
			$projectSelect .= '</select>';
		}

		$html = '<div id="lmdbap-autoproject-guard" class="lmdbap-autoproject-guard">';
		$html .= '<div class="opacitymedium marginbottomonly">'.$langs->trans('LmdbapAutoProjectGuardIntro').'</div>';
		$html .= '<div class="marginbottomonly"><label><input type="radio" name="lmdbap_autoproject_guard_choice" value="existing" checked="checked"> '.$langs->trans('LmdbapAutoProjectGuardUseExisting').'</label></div>';
		$html .= '<div class="marginleftonly marginbottomonly">'.$projectSelect.'</div>';
		$html .= '<div><label><input type="radio" name="lmdbap_autoproject_guard_choice" value="new"> '.$langs->trans('LmdbapAutoProjectGuardCreateNew').'</label></div>';
		$html .= '</div>';

		return array(
			'type' => 'other',
			'name' => 'lmdbap_autoproject_guard_choice,lmdbap_autoproject_existing_project_id',
			'label' => $langs->trans('LmdbapAutoProjectGuardLabel'),
			'value' => $html
		);
	}

	/**
	 * Build Javascript for the guard confirmation modal.
	 *
	 * @return	string	HTML script
	 */
	private function buildAutoProjectGuardScript()
	{
		return '<script nonce="'.getNonce().'">
			(function() {
				function updateGuard() {
					var guard = document.getElementById("lmdbap-autoproject-guard");
					if (!guard) return;
					var selectedChoice = guard.querySelector("input[name=lmdbap_autoproject_guard_choice]:checked");
					var projectSelect = guard.querySelector("select[name=lmdbap_autoproject_existing_project_id]");
					if (projectSelect) {
						projectSelect.disabled = !(selectedChoice && selectedChoice.value === "existing");
						if (typeof jQuery !== "undefined") {
							jQuery(projectSelect).trigger("change.select2");
						}
					}
				}
				function initGuard() {
					document.querySelectorAll("input[name=lmdbap_autoproject_guard_choice]").forEach(function(input) {
						input.addEventListener("change", updateGuard);
					});
					updateGuard();
				}
				if (document.readyState === "loading") {
					document.addEventListener("DOMContentLoaded", initGuard);
				} else {
					initGuard();
				}
			})();
		</script>';
	}

	/**
	 * Check whether a proposal already has a project link.
	 *
	 * @param	CommonObject	$object	Proposal object
	 * @return	bool
	 */
	private function propalAlreadyLinkedToProject($object)
	{
		if (!empty($object->fk_projet) || !empty($object->fk_project)) {
			return true;
		}

		if (!method_exists($object, 'fetchObjectLinked')) {
			return false;
		}

		$element = !empty($object->element) ? $object->element : 'propal';
		$object->fetchObjectLinked((int) $object->id, $element, null, 'project', 'OR', 0, 'sourcetype', 0);
		return (!empty($object->linkedObjectsIds['project']) || !empty($object->linkedObjectsIds['projet']));
	}

	/**
	 * Fetch existing projects eligible for a proposal customer.
	 *
	 * @param	int		$socid	Thirdparty id
	 * @param	User	$user	Current user
	 * @return	array			Array of projects with id and label
	 */
	private function getCustomerProjectsForAutoProjectGuard($socid, $user)
	{
		global $db;

		$socid = (int) $socid;
		if ($socid <= 0) {
			return array();
		}

		require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
		$projectStatic = new Project($db);
		$projectListFilter = '';
		if (!$user->hasRight('projet', 'all', 'creer') || !$user->hasRight('projet', 'all', 'lire')) {
			$projectsListId = $projectStatic->getProjectsAuthorizedForUser($user, 0, 1, 0);
			if (empty($projectsListId)) {
				return array();
			}
			$projectListFilter = " AND p.rowid IN (".$db->sanitize($projectsListId).")";
		}
		$allowProjectsWithoutThirdparty = LmdbProjectWorkflowConfig::values()['AUTOPROJECT_GUARD_ALLOW_PROJECTS_WITHOUT_THIRDPARTY'];

		$sql = "SELECT p.rowid, p.ref, p.title";
		$sql .= " FROM ".MAIN_DB_PREFIX."projet AS p";
		$sql .= " WHERE 1 = 1";
		if ($allowProjectsWithoutThirdparty) {
			$sql .= " AND (p.fk_soc = ".$socid." OR p.fk_soc IS NULL OR p.fk_soc = 0)";
		} else {
			$sql .= " AND p.fk_soc = ".$socid;
		}
		$sql .= " AND p.entity = ".((int) $GLOBALS['conf']->entity);
		$sql .= $projectListFilter;
		$sql .= " ORDER BY p.rowid DESC";

		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog(__METHOD__.' SQL error: '.$db->lasterror(), LOG_ERR);
			return array();
		}

		$projects = array();
		while ($obj = $db->fetch_object($resql)) {
			$label = $obj->ref;
			if (!empty($obj->title)) {
				$label .= ' - '.$obj->title;
			}
			$projects[] = array(
				'id' => (int) $obj->rowid,
				'label' => $label
			);
		}

		return $projects;
	}

	/**
	 * Fetch and validate a project selected in the guard modal.
	 *
	 * @param	int		$projectId	Project id
	 * @param	int		$socid		Proposal thirdparty id
	 * @param	User	$user		Current user
	 * @return	Project|null
	 */
	private function fetchAutoProjectGuardProject($projectId, $socid, $user)
	{
		global $db;

		$projectId = (int) $projectId;
		if ($projectId <= 0) {
			return null;
		}

		$authorizedProjects = $this->getCustomerProjectsForAutoProjectGuard($socid, $user);
		$isAuthorized = false;
		foreach ($authorizedProjects as $projectData) {
			if ((int) $projectData['id'] === $projectId) {
				$isAuthorized = true;
				break;
			}
		}
		if (!$isAuthorized) {
			return null;
		}

		require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
		$project = new Project($db);
		if ($project->fetch($projectId) <= 0 || $project->restrictedProjectArea($user, 'write') <= 0) {
			return null;
		}

		return $project;
	}

	/**
	 * Link a proposal to an existing project.
	 *
	 * @param	CommonObject	$object		Proposal object
	 * @param	Project		$project	Project object
	 * @param	User		$user		Current user
	 * @param	Translate	$langs		Language object
	 * @return	int					1 if OK, <0 on error
	 */
	private function linkPropalToExistingProject(&$object, $project, $user, $langs)
	{
		$propalId = (int) $object->id;
		if ($propalId <= 0 || empty($project->id)) {
			$this->error = $langs->trans('LmdbapAutoProjectGuardInvalidProject');
			$this->errors[] = $this->error;
			return -1;
		}

		$result = $project->update_element('propal', $propalId);
		if ($result < 0) {
			$this->error = $langs->trans('LmdbapPropalSignedProjectLinkError', $object->ref, $propalId, $project->id);
			$this->errors[] = $this->error;
			dol_syslog(__METHOD__.' failed to set fk_projet on propal id='.$propalId.' project id='.$project->id.' : '.$project->error, LOG_ERR);
			return -1;
		}

		$object->fk_projet = $project->id;
		$object->fk_project = $project->id;

		$linkResult = $project->add_object_linked('propal', $propalId, $user);
		if ($linkResult < 0) {
			dol_syslog(__METHOD__.' add_object_linked warning for propal id='.$propalId.' project id='.$project->id.' : '.$project->error, LOG_WARNING);
		}

		return 1;
	}

	/**
	 * Overloading the doActions function : replacing the parent's function with the one below
	 *
	 * @param   array()         $parameters     Hook metadatas (context, etc...)
	 * @param   CommonObject    $object         The object to process (an invoice if you are in invoice module, a propale in propale's module, etc...)
	 * @param   string          $action         Current action (if set). Generally create or edit or null
	 * @param   HookManager     $hookmanager    Hook manager propagated to allow calling another hook
	 * @return  int                             < 0 on error, 0 on success, 1 to replace standard code
	 */
	public function doMassActions($parameters, &$object, &$action, $hookmanager)
	{
	    global $conf, $user, $langs, $db;

		$error = 0;
		$done = 0;
		$contexts = explode(':', $parameters['context']);
		$isCompatibleVersion = LmdbProjectWorkflowConfig::massActions() && !$user->socid;
		$requestedAction = GETPOST('action', 'aZ09');
		$massactionFromHook = (isset($parameters['massaction']) && $parameters['massaction'] !== '' ? $parameters['massaction'] : '');
		$massactionFromRequest = GETPOST('massaction', 'aZ09');
		$toselect = GETPOST('toselect', 'array:int');
		if (empty($toselect)) {
			$toselectCsv = GETPOST('toselect', 'alphanohtml');
			if ($toselectCsv !== '') {
				$toselect = array_map('intval', explode(',', $toselectCsv));
			}
		}
		$allowedMassActions = array(
			'lmdbap_cloturer_taches_projet',
			'lmdbap_modifier_avancement_taches_projet',
			'lmdbap_modifier_date_debut_taches_projet',
			'lmdbap_modifier_echeance_taches_projet',
			'lmdbap_modifier_charge_travail_prevue_taches_projet'
		);
		$massaction = '';
		if (in_array($requestedAction, $allowedMassActions, true)) {
			$massaction = $requestedAction;
		} elseif (in_array($massactionFromHook, $allowedMassActions, true)) {
			$massaction = $massactionFromHook;
		} elseif (in_array($massactionFromRequest, $allowedMassActions, true)) {
			$massaction = $massactionFromRequest;
		}

		if (!$isCompatibleVersion || (!in_array('tasklist', $contexts) && !in_array('projecttasklist', $contexts) && !in_array('projecttaskscard', $contexts))) {
			return 0;
		}

		if (!in_array($massaction, $allowedMassActions, true) || GETPOST('cancel', 'alpha') || GETPOST('confirm', 'alpha') === 'no') {
			return 0;
		}
		$langs->load('lmdbadvancedplanning@lmdbadvancedplanning');

		$token = GETPOST('token', 'alpha');
		if (!is_string($token) || $token === '' || !hash_equals((string) currentToken(), $token)) accessforbidden();
		if (!$user->hasRight('projet', 'creer')) {
			setEventMessages($langs->trans('ErrorNotEnoughPermissions'), null, 'errors');
			return 0;
		}

		$toselect = array_unique(array_filter(array_map('intval', (array) $toselect)));
		if (empty($toselect)) {
			setEventMessages($langs->trans('NoRecordSelected'), null, 'warnings');
			return 0;
		}

		$tasksById = $this->getAuthorizedProjectTasks($toselect, $user, true);
		if (empty($tasksById)) {
			setEventMessages($langs->trans('NoRecordSelected'), null, 'warnings');
			return 0;
		}

		if ($massaction === 'lmdbap_cloturer_taches_projet') {
			$sql = "UPDATE ".MAIN_DB_PREFIX."projet_task AS t";
			$sql .= " INNER JOIN ".MAIN_DB_PREFIX."projet AS p ON p.rowid = t.fk_projet AND p.entity = t.entity";
			$sql .= " SET t.progress = 100, t.fk_statut = 3";
			$sql .= " WHERE t.rowid IN (".$db->sanitize(implode(',', array_keys($tasksById))).")";
			$sql .= " AND p.entity = ".((int) $GLOBALS['conf']->entity);

			$resql = $db->query($sql);
			if (!$resql) {
				setEventMessages($db->lasterror(), null, 'errors');
				return 0;
			}

			$done = (int) $db->affected_rows($resql);
			setEventMessages($langs->trans('LmdbapMassActionProjectTasksClosed', $done), null, 'mesgs');
			$action = 'list';
			return $error < 0 ? -1 : 0;
		}

		if ($massaction === 'lmdbap_modifier_avancement_taches_projet') {
			$this->errors = array();
			foreach ($tasksById as $taskId => $taskObject) {
				$progressRaw = GETPOST('lmdbap_task_progress_'.$taskId, 'alphanohtml');
				if ($progressRaw === '' || !is_numeric($progressRaw)) {
					$error++;
					$this->errors[] = $langs->trans('LmdbapMassActionInvalidProgressValue', $taskId);
					continue;
				}
				$progress = max(0, min(100, (int) $progressRaw));
				$taskStatus = ($progress >= 100 ? 3 : 1);
				$updateSql = "UPDATE ".MAIN_DB_PREFIX."projet_task";
				$updateSql .= " SET progress = ".((int) $progress).", fk_statut = ".((int) $taskStatus);
				$updateSql .= " WHERE rowid = ".((int) $taskId)." AND fk_projet = ".((int) $taskObject->fk_projet)." AND entity = ".((int) $conf->entity);
				$updateRes = $db->query($updateSql);
				if (!$updateRes) {
					$error++;
					$this->errors[] = $db->lasterror();
				} else {
					$done++;
				}
			}

			if ($error) {
				setEventMessages('', $this->errors, 'errors');
			}
			if ($done > 0) {
				setEventMessages($langs->trans('LmdbapMassActionProjectTasksProgressUpdated', $done), null, 'mesgs');
			} elseif (!$error) {
				setEventMessages($langs->trans('NoRecordSelected'), null, 'warnings');
			}
			$action = 'list';
			return $error < 0 ? -1 : 0;
		}

		if ($massaction === 'lmdbap_modifier_charge_travail_prevue_taches_projet') {
			$this->errors = array();
			foreach ($tasksById as $taskId => $taskObject) {
				$workloadRaw = GETPOST('lmdbap_task_planned_workload_'.$taskId, 'alphanohtml');
				$workloadSeconds = $this->parsePlannedWorkloadToSeconds($workloadRaw);
				if ($workloadSeconds === null) {
					$error++;
					$this->errors[] = $langs->trans('LmdbapMassActionInvalidPlannedWorkloadValue', $taskId);
					continue;
				}
				$updateSql = "UPDATE ".MAIN_DB_PREFIX."projet_task";
				$updateSql .= " SET planned_workload = ".((int) $workloadSeconds);
				$updateSql .= " WHERE rowid = ".((int) $taskId)." AND fk_projet = ".((int) $taskObject->fk_projet)." AND entity = ".((int) $conf->entity);
				$updateRes = $db->query($updateSql);
				if (!$updateRes) {
					$error++;
					$this->errors[] = $db->lasterror();
				} else {
					$done++;
				}
			}

			if ($error) {
				setEventMessages('', $this->errors, 'errors');
			}
			if ($done > 0) {
				setEventMessages($langs->trans('LmdbapMassActionProjectTasksPlannedWorkloadUpdated', $done), null, 'mesgs');
			} elseif (!$error) {
				setEventMessages($langs->trans('NoRecordSelected'), null, 'warnings');
			}
			$action = 'list';
			return $error < 0 ? -1 : 0;
		}

		$globalTimestamp = 0;
		$globalDateDay = GETPOSTINT('lmdbap_global_dateday');
		$globalDateMonth = GETPOSTINT('lmdbap_global_datemonth');
		$globalDateYear = GETPOSTINT('lmdbap_global_dateyear');
		if ($globalDateDay > 0 && $globalDateMonth > 0 && $globalDateYear > 0) {
			$globalTimestamp = dol_mktime(0, 0, 0, $globalDateMonth, $globalDateDay, $globalDateYear);
		}

		foreach ($tasksById as $taskId => $taskObject) {
			$setValues = array();
			$keepDuration = (GETPOSTINT('lmdbap_keep_duration_'.$taskId) ? true : false);
			$taskTimestamp = 0;
			$taskDatetimeRaw = GETPOST('lmdbap_task_datetime_'.$taskId, 'alphanohtml');
			if (!empty($taskDatetimeRaw)) {
				$taskTimestamp = (int) strtotime(str_replace('T', ' ', $taskDatetimeRaw));
			}
			if ($taskTimestamp <= 0 && $globalTimestamp > 0) {
				$taskTimestamp = $globalTimestamp;
			}
			if ($taskTimestamp <= 0) {
				$error++;
				$this->errors[] = $langs->trans('LmdbapMassActionInvalidDateValue', $taskId);
				continue;
			}
			$oldStartTimestamp = !empty($taskObject->dateo) ? (int) $db->jdate($taskObject->dateo) : 0;
			$oldEndTimestamp = !empty($taskObject->datee) ? (int) $db->jdate($taskObject->datee) : 0;
			$durationSeconds = ($oldStartTimestamp > 0 && $oldEndTimestamp > 0 ? ($oldEndTimestamp - $oldStartTimestamp) : null);

			if ($massaction === 'lmdbap_modifier_date_debut_taches_projet') {
				$setValues[] = "dateo = '".$db->idate($taskTimestamp)."'";
				if ($keepDuration && $durationSeconds !== null) {
					$setValues[] = "datee = '".$db->idate($taskTimestamp + $durationSeconds)."'";
				}
			} elseif ($massaction === 'lmdbap_modifier_echeance_taches_projet') {
				$setValues[] = "datee = '".$db->idate($taskTimestamp)."'";
				if ($keepDuration && $durationSeconds !== null) {
					$setValues[] = "dateo = '".$db->idate($taskTimestamp - $durationSeconds)."'";
				}
			}

			if (empty($setValues)) {
				continue;
			}

			$updateSql = "UPDATE ".MAIN_DB_PREFIX."projet_task";
			$updateSql .= " SET ".implode(', ', $setValues);
			$updateSql .= " WHERE rowid = ".((int) $taskId)." AND fk_projet = ".((int) $taskObject->fk_projet)." AND entity = ".((int) $conf->entity);
			$updateRes = $db->query($updateSql);
			if (!$updateRes) {
				$error++;
				$this->errors[] = $db->lasterror();
			} else {
				$done++;
			}
		}

		if ($error) {
			setEventMessages($langs->trans('Error'), $this->errors, 'errors');
		}
		if ($done > 0) {
			if ($massaction === 'lmdbap_modifier_date_debut_taches_projet') {
				setEventMessages($langs->trans('LmdbapMassActionProjectTasksStartDateUpdated', $done), null, 'mesgs');
			} else {
				setEventMessages($langs->trans('LmdbapMassActionProjectTasksDeadlineUpdated', $done), null, 'mesgs');
			}
		} elseif (!$error) {
			setEventMessages($langs->trans('NoRecordSelected'), null, 'warnings');
		}
		$action = 'list';

		return $error < 0 ? -1 : 0;
	}

	/**
	 * Overloading the doPreMassActions function: generate native Dolibarr pre-massaction popup.
	 *
	 * @param	array		$parameters		Hook metadata
	 * @param	CommonObject	$object		Current object
	 * @param	string		$action		Current action
	 * @param	HookManager	$hookmanager	Hook manager
	 * @return	int					0 on success, 1 if replacing standard code
	 */
	public function doPreMassActions($parameters, &$object, &$action, $hookmanager)
	{
		global $db, $form, $langs, $user;

		$contexts = explode(':', $parameters['context']);
		$isCompatibleVersion = LmdbProjectWorkflowConfig::massActions() && !$user->socid;
		$massaction = (!empty($parameters['massaction']) ? $parameters['massaction'] : GETPOST('massaction', 'aZ09'));
		$toselect = GETPOST('toselect', 'array:int');
		if (empty($toselect) && !empty($parameters['toselect']) && is_array($parameters['toselect'])) {
			$toselect = array_map('intval', $parameters['toselect']);
		}
		$allowedPreMassActions = array(
			'prelmdbap_modifier_avancement_taches_projet' => 'lmdbap_modifier_avancement_taches_projet',
			'prelmdbap_modifier_date_debut_taches_projet' => 'lmdbap_modifier_date_debut_taches_projet',
			'prelmdbap_modifier_echeance_taches_projet' => 'lmdbap_modifier_echeance_taches_projet',
			'prelmdbap_modifier_charge_travail_prevue_taches_projet' => 'lmdbap_modifier_charge_travail_prevue_taches_projet'
		);

		if (!$isCompatibleVersion || (!in_array('tasklist', $contexts) && !in_array('projecttasklist', $contexts) && !in_array('projecttaskscard', $contexts))) {
			return 0;
		}
		if (!isset($allowedPreMassActions[$massaction])) {
			return 0;
		}
		if (!is_object($form)) {
			require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
			$form = new Form($db);
		}

		$langs->load('lmdbadvancedplanning@lmdbadvancedplanning');
		$token = GETPOST('token', 'alpha');
		if (!is_string($token) || $token === '' || !hash_equals((string) currentToken(), $token)) accessforbidden();
		if (!$user->hasRight('projet', 'creer')) {
			setEventMessages($langs->trans('ErrorNotEnoughPermissions'), null, 'errors');
			return 0;
		}

		$toselect = array_unique(array_filter(array_map('intval', (array) $toselect)));
		$tasksById = $this->getAuthorizedProjectTasks($toselect, $user, true);
		if (empty($tasksById)) {
			setEventMessages($langs->trans('NoRecordSelected'), null, 'warnings');
			return 0;
		}

		$formquestion = array();
		$finalAction = $allowedPreMassActions[$massaction];
		$modalheight = 300;
		$modalwidth = 700;
		$modalWrapperId = '';
		$extraBodyHeight = 35;
		$contextpage = GETPOST('contextpage', 'aZ09');
		$formquestion[] = array('type' => 'hidden', 'name' => 'massaction', 'value' => $finalAction);
		if (!empty($contextpage)) {
			$formquestion[] = array('type' => 'hidden', 'name' => 'contextpage', 'value' => $contextpage);
		}
		$formquestion[] = array('type' => 'hidden', 'name' => 'toselect', 'value' => $db->sanitize(implode(',', array_keys($tasksById))));

		if ($finalAction === 'lmdbap_modifier_avancement_taches_projet') {
			$progressInputNames = array();
			$progressRowCount = count($tasksById) + 2;
			$progressBodyHeight = min(600, max(220, 48 + ($progressRowCount * 32) + $extraBodyHeight));
			$modalheight = min(760, $progressBodyHeight + 170);
			$modalWrapperId = 'lmdbap_massaction_progress_wrapper';
			$tableHtml = '<div id="'.$modalWrapperId.'" data-row-count="'.$progressRowCount.'" data-body-height="'.$progressBodyHeight.'"><table class="noborder centpercent">';
			$tableHtml .= '<tr class="liste_titre"><th>'.$langs->trans('Task').'</th><th class="right">'.$langs->trans('Progress').'</th></tr>';
			foreach ($tasksById as $taskId => $taskObject) {
				$inputName = 'lmdbap_task_progress_'.$taskId;
				$progressInputNames[] = $inputName;
				$tableHtml .= '<tr><td>'.dol_escape_htmltag($taskObject->label ? $taskObject->label : $langs->trans('Task').' #'.$taskId).'</td>';
				$tableHtml .= '<td class="right"><input type="text" class="flat right width75" maxlength="6" id="'.dol_escape_htmltag($inputName).'" name="'.dol_escape_htmltag($inputName).'" value="'.((string) min(100, max(0, (int) $taskObject->progress))).'"> %</td></tr>';
			}
			$tableHtml .= '</table></div>';
			$formquestion[] = array(
				'type' => 'other',
				'name' => implode(',', $progressInputNames),
				'label' => '',
				'value' => $tableHtml
			);
			$title = $langs->trans('LmdbapMassActionModifierAvancementTachesProjet');
		} elseif ($finalAction === 'lmdbap_modifier_charge_travail_prevue_taches_projet') {
			$workloadInputNames = array();
			$workloadRowCount = count($tasksById) + 2;
			$workloadBodyHeight = min(600, max(220, 48 + ($workloadRowCount * 32) + $extraBodyHeight));
			$modalheight = min(760, $workloadBodyHeight + 170);
			$modalWrapperId = 'lmdbap_massaction_workload_wrapper';
			$tableHtml = '<div id="'.$modalWrapperId.'" data-row-count="'.$workloadRowCount.'" data-body-height="'.$workloadBodyHeight.'"><table class="noborder centpercent">';
			$tableHtml .= '<tr class="liste_titre"><th>'.$langs->trans('Task').'</th><th class="right">'.$langs->trans('PlannedWorkload').'</th></tr>';
			foreach ($tasksById as $taskId => $taskObject) {
				$inputName = 'lmdbap_task_planned_workload_'.$taskId;
				$workloadInputNames[] = $inputName;
				$currentWorkload = $this->formatPlannedWorkloadToHourMinute((int) $taskObject->planned_workload);
				$tableHtml .= '<tr><td>'.dol_escape_htmltag($taskObject->label ? $taskObject->label : $langs->trans('Task').' #'.$taskId).'</td>';
				$tableHtml .= '<td class="right"><input type="text" class="flat right width75" maxlength="6" placeholder="00:00" id="'.dol_escape_htmltag($inputName).'" name="'.dol_escape_htmltag($inputName).'" value="'.dol_escape_htmltag($currentWorkload).'"></td></tr>';
			}
			$tableHtml .= '</table></div>';
			$formquestion[] = array(
				'type' => 'other',
				'name' => implode(',', $workloadInputNames),
				'label' => '',
				'value' => $tableHtml
			);
			$title = $langs->trans('LmdbapMassActionModifierChargeTravailPrevueTachesProjet');
		} else {
			$dateInputNames = array();
			$keepDurationNames = array();
			$dateRowCount = count($tasksById) + 2;
			$dateBodyHeight = min(600, max(220, 48 + ($dateRowCount * 32) + $extraBodyHeight));
			$modalheight = min(760, $dateBodyHeight + 170);
			$modalWrapperId = 'lmdbap_massaction_date_wrapper';
			$dateTableHtml = '<div id="'.$modalWrapperId.'" data-row-count="'.$dateRowCount.'" data-body-height="'.$dateBodyHeight.'"><table class="noborder centpercent">';
			$dateTableHtml .= '<tr class="liste_titre"><th>'.$langs->trans('Task').'</th><th class="center">'.$langs->trans('DateHour').'</th><th class="center">'.$langs->trans('LmdbapMassActionKeepDuration').'</th></tr>';
			foreach ($tasksById as $taskId => $taskObject) {
				$datetimeName = 'lmdbap_task_datetime_'.$taskId;
				$keepDurationName = 'lmdbap_keep_duration_'.$taskId;
				$dateInputNames[] = $datetimeName;
				$keepDurationNames[] = $keepDurationName;
				$currentTimestamp = 0;
				if ($finalAction === 'lmdbap_modifier_date_debut_taches_projet') {
					$currentTimestamp = (!empty($taskObject->dateo) ? (int) $db->jdate($taskObject->dateo) : 0);
				} else {
					$currentTimestamp = (!empty($taskObject->datee) ? (int) $db->jdate($taskObject->datee) : 0);
				}
				if ($currentTimestamp <= 0) {
					$currentTimestamp = dol_now();
				}
				$datetimeValue = dol_print_date($currentTimestamp, '%Y-%m-%dT%H:%M');
				$dateTableHtml .= '<tr><td>'.dol_escape_htmltag($taskObject->label ? $taskObject->label : $langs->trans('Task').' #'.$taskId).'</td>';
				$dateTableHtml .= '<td class="center"><input type="datetime-local" class="flat" id="'.dol_escape_htmltag($datetimeName).'" name="'.dol_escape_htmltag($datetimeName).'" value="'.dol_escape_htmltag($datetimeValue).'"></td>';
				$dateTableHtml .= '<td class="center"><input type="checkbox" class="flat" id="'.dol_escape_htmltag($keepDurationName).'" name="'.dol_escape_htmltag($keepDurationName).'" value="1"></td></tr>';
			}
			$dateTableHtml .= '</table></div>';
			$formquestion[] = array(
				'type' => 'other',
				'name' => implode(',', array_merge($dateInputNames, $keepDurationNames)),
				'label' => '',
				'value' => $dateTableHtml
			);
			$title = ($finalAction === 'lmdbap_modifier_date_debut_taches_projet' ? $langs->trans('LmdbapMassActionModifierDateDebutTachesProjet') : $langs->trans('LmdbapMassActionModifierEcheanceTachesProjet'));
		}

		$pageUrl = $_SERVER['PHP_SELF'];
		$projectId = GETPOSTINT('id');
		if ($projectId > 0) {
			$pageUrl .= (strpos($pageUrl, '?') === false ? '?' : '&').'id='.$projectId;
		}
		$this->resprints = $form->formconfirm($pageUrl, $title, $langs->trans('LmdbapMassActionPopupDescription'), $finalAction, $formquestion, '', 1, $modalheight, $modalwidth, 0, 'Validate', 'Cancel');
		if (!empty($modalWrapperId)) {
			$this->resprints .= '<script nonce="'.getNonce().'">
				(function() {
					var wrapperId = "'.dol_escape_js($modalWrapperId).'";
					function lmdbapAdjustProgressDialogSize() {
						var wrapper = document.getElementById(wrapperId);
						if (!wrapper) return;
						var content = wrapper.closest(".ui-dialog-content");
						if (!content) return;
						var dialog = content.closest(".ui-dialog");
						if (!dialog) return;
							var rowCount = parseInt(wrapper.getAttribute("data-row-count"), 10) || 1;
							var expectedBodyHeight = parseInt(wrapper.getAttribute("data-body-height"), 10) || Math.max(220, 48 + (rowCount * 32) + 35);
						content.style.height = "auto";
						dialog.style.height = "auto";
						var nonContentHeight = Math.max(120, dialog.offsetHeight - content.offsetHeight);
						var requestedModalHeight = expectedBodyHeight + nonContentHeight;
						var maxModalHeight = Math.max(240, window.innerHeight - 100);
						var finalModalHeight = Math.min(requestedModalHeight, maxModalHeight);
						var finalBodyHeight = Math.max(140, finalModalHeight - nonContentHeight);
						content.style.height = finalBodyHeight + "px";
						content.style.maxHeight = finalBodyHeight + "px";
						content.style.overflowY = "auto";
						dialog.style.height = finalModalHeight + "px";
						dialog.style.maxHeight = finalModalHeight + "px";
						var viewportTop = window.pageYOffset || document.documentElement.scrollTop || 0;
						dialog.style.top = (viewportTop + Math.max(50, Math.floor((window.innerHeight - finalModalHeight) / 2))) + "px";
						if (window.jQuery) {
							var jqContent = window.jQuery(content);
							if (jqContent && jqContent.dialog) {
								jqContent.dialog("option", "position", { my: "center", at: "center", of: window });
							}
						}
					}
					lmdbapAdjustProgressDialogSize();
					window.addEventListener("resize", lmdbapAdjustProgressDialogSize);
					setTimeout(lmdbapAdjustProgressDialogSize, 0);
				})();
			</script>';
		}
		return 1;
	}


	/**
	 * Overloading the addMoreMassActions function : replacing the parent's function with the one below
	 *
	 * @param   array()         $parameters     Hook metadatas (context, etc...)
	 * @param   CommonObject    $object         The object to process (an invoice if you are in invoice module, a propale in propale's module, etc...)
	 * @param   string          $action         Current action (if set). Generally create or edit or null
	 * @param   HookManager     $hookmanager    Hook manager propagated to allow calling another hook
	 * @return  int                             < 0 on error, 0 on success, 1 to replace standard code
	 */
	public function addMoreMassActions($parameters, &$object, &$action, $hookmanager)
	{
	    global $conf, $user, $langs;

		$error = 0;
		$contexts = explode(':', $parameters['context']);
		$isCompatibleVersion = LmdbProjectWorkflowConfig::massActions() && !$user->socid;
		$canCloseTasks = $user->hasRight('projet', 'creer');
		$langs->load('lmdbadvancedplanning@lmdbadvancedplanning');

		if ($isCompatibleVersion && (in_array('tasklist', $contexts) || in_array('projecttasklist', $contexts) || in_array('projecttaskscard', $contexts))) {
			$label = $langs->trans('LmdbapMassActionCloturerTachesProjet');
			$html = img_picto('', 'tick', '', false, 0, 0, '', 'pictofixedwidth').' '.$label;
			$this->resprints .= '<option value="lmdbap_cloturer_taches_projet"'.($canCloseTasks ? '' : ' disabled="disabled"').' data-html="'.dol_escape_htmltag($html).'">'.$html.'</option>';
			$progressLabel = $langs->trans('LmdbapMassActionModifierAvancementTachesProjet');
			$progressHtml = img_picto('', 'projecttask', '', false, 0, 0, '', 'pictofixedwidth').' '.$progressLabel;
			$this->resprints .= '<option value="prelmdbap_modifier_avancement_taches_projet"'.($canCloseTasks ? '' : ' disabled="disabled"').' data-html="'.dol_escape_htmltag($progressHtml).'">'.$progressHtml.'</option>';
			$plannedWorkloadLabel = $langs->trans('LmdbapMassActionModifierChargeTravailPrevueTachesProjet');
			$plannedWorkloadHtml = img_picto('', 'cron', '', false, 0, 0, '', 'pictofixedwidth').' '.$plannedWorkloadLabel;
			$this->resprints .= '<option value="prelmdbap_modifier_charge_travail_prevue_taches_projet"'.($canCloseTasks ? '' : ' disabled="disabled"').' data-html="'.dol_escape_htmltag($plannedWorkloadHtml).'">'.$plannedWorkloadHtml.'</option>';
			$startDateLabel = $langs->trans('LmdbapMassActionModifierDateDebutTachesProjet');
			$startDateHtml = img_picto('', 'calendar', '', false, 0, 0, '', 'pictofixedwidth').' '.$startDateLabel;
			$this->resprints .= '<option value="prelmdbap_modifier_date_debut_taches_projet"'.($canCloseTasks ? '' : ' disabled="disabled"').' data-html="'.dol_escape_htmltag($startDateHtml).'">'.$startDateHtml.'</option>';
			$deadlineLabel = $langs->trans('LmdbapMassActionModifierEcheanceTachesProjet');
			$deadlineHtml = img_picto('', 'calendar', '', false, 0, 0, '', 'pictofixedwidth').' '.$deadlineLabel;
			$this->resprints .= '<option value="prelmdbap_modifier_echeance_taches_projet"'.($canCloseTasks ? '' : ' disabled="disabled"').' data-html="'.dol_escape_htmltag($deadlineHtml).'">'.$deadlineHtml.'</option>';
		}

		return $error < 0 ? -1 : 0;
	}

	/**
	 * Fetch authorized tasks for selected ids with project entity/user permission filters.
	 *
	 * @param	array	$toselect	List of selected task ids
	 * @param	User	$user		Current user
	 * @param	bool	$loadProgress	Load progress field when true
	 * @return	array				Array indexed by task id
	 */
	private function getAuthorizedProjectTasks($toselect, $user, $loadProgress = false)
	{
		global $db;

		$toselect = array_unique(array_filter(array_map('intval', (array) $toselect)));
		if (empty($toselect)) {
			return array();
		}

		require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
		$projectStatic = new Project($db);
		$projectListFilter = '';
		if (!$user->hasRight('projet', 'all', 'creer') || !$user->hasRight('projet', 'all', 'lire')) {
			$projectsListId = $projectStatic->getProjectsAuthorizedForUser($user, 0, 1, 0);
			$projectListFilter = " AND p.rowid IN (".$db->sanitize($projectsListId ? $projectsListId : '0').")";
		}

		$sql = "SELECT t.rowid, t.fk_projet, t.label, t.dateo, t.datee, t.planned_workload";
		if ($loadProgress) {
			$sql .= ", t.progress";
		}
		$sql .= " FROM ".MAIN_DB_PREFIX."projet_task AS t";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."projet AS p ON p.rowid = t.fk_projet AND p.entity = t.entity";
		$sql .= " WHERE t.rowid IN (".$db->sanitize(implode(',', $toselect)).")";
		$sql .= " AND p.entity = ".((int) $GLOBALS['conf']->entity);
		$sql .= $projectListFilter;

		$resql = $db->query($sql);
		if (!$resql) {
			return array();
		}

		$tasksById = array();
		while ($obj = $db->fetch_object($resql)) {
			$tasksById[(int) $obj->rowid] = $obj;
		}

		return $tasksById;
	}

	/**
	 * Convert planned workload input (hh:mm) to seconds.
	 *
	 * @param	string	$value	Raw input value
	 * @return	int|null	Seconds or null if value is invalid
	 */
	private function parsePlannedWorkloadToSeconds($value)
	{
		$value = trim((string) $value);
		if ($value === '') {
			return null;
		}
		if (!preg_match('/^([0-9]{1,4}):([0-5][0-9])$/', $value, $matches)) {
			return null;
		}

		$hours = (int) $matches[1];
		$minutes = (int) $matches[2];

		return ($hours * 3600) + ($minutes * 60);
	}

	/**
	 * Convert planned workload in seconds to hh:mm string.
	 *
	 * @param	int	$seconds	Planned workload in seconds
	 * @return	string			Formatted string
	 */
	private function formatPlannedWorkloadToHourMinute($seconds)
	{
		$seconds = max(0, (int) $seconds);
		$hours = (int) floor($seconds / 3600);
		$minutes = (int) floor(($seconds % 3600) / 60);

		return sprintf('%02d:%02d', $hours, $minutes);
	}
}
