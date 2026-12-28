<?php
/* Copyright (C) 2025	Pierre Ardoin		<developpeur@lesmetiersdubatiment.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 *	\file		core/triggers/interface_999_modLmdbAdvancedPlanning_LmdbPlanningProjects.class.php
 *	\ingroup	lmdbap
 *	\brief		Trigger file for LMDBADVANCEDPLANNING
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';
require_once dirname(__DIR__, 2).'/lib/delivery.lib.php';
require_once dirname(__DIR__, 2).'/class/projectworkflowconfig.class.php';

/**
 *	\class		InterfaceLmdbPlanningProjects
 *	\brief		Class of trigger for LMDBADVANCEDPLANNING
 */
class InterfaceLmdbPlanningProjects extends DolibarrTriggers
{
	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;

		$this->name = preg_replace('/^Interface/i', '', get_class($this));
		$this->family = 'lmdbap';
		$this->description = 'LmdbapTriggerAutoProjectOnPropalSignedDesc';
		$this->version = 'dolibarr';
		$this->picto = 'lmdbadvancedplanning@lmdbadvancedplanning';
	}

	/**
	 * Function called when a Dolibarr business event is done.
	 *
	 * @param string     $action Trigger action code
	 * @param Object     $object Object
	 * @param User       $user   Object user
	 * @param Translate  $langs  Object langs
	 * @param Conf       $conf   Object conf
	 * @return int                Return integer <0 if KO, 0 if no action is done, >0 if OK
	 */
	public function runTrigger($action, $object, $user, $langs, $conf)
	{
		if (!isModEnabled('lmdbadvancedplanning') || !isModEnabled('project')
			|| !in_array($action, array('PROPAL_CLOSE_SIGNED','PROJECT_CLOSE'), true)) return 0;
		if ($action === 'PROJECT_CLOSE') {
			if (!LmdbProjectWorkflowConfig::active('PROJECT_CLOSE_SET_TASK_END_DATE')
				&& !LmdbProjectWorkflowConfig::active('PROJECT_CLOSE_COMPLETE_TASKS')
				&& !LmdbProjectWorkflowConfig::active('PROJECT_CLOSE_FORCE_PROJECT_END_DATE')) return 0;
			if (!$object instanceof Project || (int) $object->entity !== (int) $conf->entity
				|| $user->socid || (!$user->hasRight('projet', 'creer') && !$user->hasRight('projet', 'all', 'creer'))
				|| $object->restrictedProjectArea($user, 'write') <= 0) return -1;
		}
		if ($action === 'PROJECT_CLOSE' && !empty($object->element) && $object->element === 'project' && LmdbProjectWorkflowConfig::active('PROJECT_CLOSE_SET_TASK_END_DATE')) {
			$result = $this->closeOpenTasksOnProjectClose($object);
			if ($result < 0) {
				return -1;
			}
		}
		if ($action === 'PROJECT_CLOSE' && !empty($object->element) && $object->element === 'project' && LmdbProjectWorkflowConfig::active('PROJECT_CLOSE_COMPLETE_TASKS')) {
			$result = $this->completeProjectTasksOnProjectClose($object);
			if ($result < 0) {
				return -1;
			}
		}
		if ($action === 'PROJECT_CLOSE' && !empty($object->element) && $object->element === 'project' && LmdbProjectWorkflowConfig::active('PROJECT_CLOSE_FORCE_PROJECT_END_DATE')) {
			$result = $this->forceProjectEndDateOnClose($object);
			if ($result < 0) {
				return -1;
			}
		}

		// EN: Ensure we only handle proposal signature event
		// FR: S'assurer que l'on traite uniquement la signature du devis
		if ($action == 'PROPAL_CLOSE_SIGNED') {

		    // EN: Check expected object type // EN: Stop if proposal not already has a native project link // EN: Stop if project module is enabled

			$propalHasProject = (!empty($object->fk_projet) || !empty($object->fk_project));
			if (!$propalHasProject && isModEnabled('project') && LmdbProjectWorkflowConfig::active('AUTOPROJECT_ON_PROPAL_SIGNED')) {

			    $langs->loadLangs(array('lmdbadvancedplanning@lmdbadvancedplanning'));

		// EN: Avoid duplicates when a project is already linked
		// FR: Éviter les doublons lorsqu'un projet est déjà lié
		$object->fetchObjectLinked($object->id, $object->element, null, 'project', 'OR', 0, 'sourcetype', 0);
				if ($user->socid || !$object instanceof Propal || (int) $object->entity !== (int) $conf->entity
					|| !$user->hasRight('projet', 'creer') || !$user->hasRight('propal', 'lire')
					|| !(getDolGlobalString('MAIN_USE_ADVANCED_PERMS') ? $user->hasRight('propal','propal_advance','close') : $user->hasRight('propal','creer'))) {
					$this->error = $langs->trans('ErrorNotEnoughPermissions');
					return -1;
				}
				// The proposal's native close transaction owns this lock.
				$res = $this->db->query("SELECT fk_projet FROM ".MAIN_DB_PREFIX."propal WHERE rowid=".(int) $object->id
					." AND entity=".(int) $conf->entity." AND fk_soc=".(int) $object->socid." FOR UPDATE");
				if (!$res || !is_object($row = $this->db->fetch_object($res))) return -1;
				if ($row->fk_projet > 0) return 0;
		if (!empty($object->linkedObjectsIds['project'])) {
			dol_syslog($langs->trans('LmdbapPropalSignedProjectAlreadyLinked', $object->ref, $object->id), LOG_INFO);
			return 0;
		}

		// EN: Load required classes
		// FR: Charger les classes nécessaires
		require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';

		// EN: Ensure thirdparty data is available for naming and numbering
		// FR: S'assurer que les données du tiers sont disponibles pour le nommage et la numérotation
		if (empty($object->thirdparty) && !empty($object->socid)) {
			$object->fetch_thirdparty();
		}

		$project = new Project($this->db);
		$project->entity = (int) $conf->entity;
				$project->socid = $object->socid;
		// EN: Build title with thirdparty name and customer reference
		// FR: Construire le libellé avec le nom du client et la référence client
		$titleParts = array();
		if (!empty($object->thirdparty) && !empty($object->thirdparty->name)) {
			$titleParts[] = $object->thirdparty->name;
		}
		if (!empty($object->ref_client)) {
			$titleParts[] = $object->ref_client;
		}
		$project->title = implode(' - ', $titleParts);
		if (empty($project->title)) {
			$project->title = !empty($object->title) ? $object->title : $object->ref;
		}
		$project->description = $object->note_public;
		$project->status = Project::STATUS_VALIDATED;
		$project->statut = Project::STATUS_VALIDATED;

				$resProjectDates = $this->setProjectDatesFromPropalDeliveryDelay($project, $object, $langs);
				if ($resProjectDates < 0) {
					return -1;
				}

		// EN: Copy extrafields with matching codes
		// FR: Copier les extrachamps avec les mêmes codes
		$extrafields = new ExtraFields($this->db);
		$extrafields->fetch_name_optionals_label($project->table_element);
		$object->fetch_optionals();
		$project->array_options = array();
		$copiedExtraFields = 0;
		if (!empty($object->array_options) && !empty($extrafields->attributes[$project->table_element]['label'])) {
			foreach ($object->array_options as $key => $value) {
				if (strpos($key, 'options_') !== 0) {
					continue;
				}
				$extraCode = substr($key, 8);
				if (array_key_exists($extraCode, $extrafields->attributes[$project->table_element]['label'])) {
					$project->array_options[$key] = $value;
					$copiedExtraFields++;
				}
			}
		}

		// EN: Build project reference using numbering module
		// FR: Générer la référence projet via le module de numérotation
		$obj = getDolGlobalString('PROJECT_ADDON', 'mod_project_simple');
		$dirmodels = array_merge(array('/'), (array) $conf->modules_parts['models']);
		$defaultref = '';
		$filefound = '';
		foreach ($dirmodels as $reldir) {
			$file = dol_buildpath($reldir.'core/modules/project/'.$obj.'.php', 0);
			if (file_exists($file)) {
				$filefound = $file;
				dol_include_once($reldir.'core/modules/project/'.$obj.'.php');
				$modProject = new $obj();
				$project->date_c = dol_now();
				$defaultref = $modProject->getNextValue(is_object($object->thirdparty) ? $object->thirdparty : null, $project);
				break;
			}
		}
		dol_syslog('LMDBADVANCEDPLANNING AutoProject: numbering model='.$obj.' file='.$filefound.' ref='.$defaultref, LOG_DEBUG);
		if (empty($defaultref) || (is_numeric($defaultref) && $defaultref <= 0)) {
					$this->error = $langs->trans('LmdbapPropalSignedProjectNoRef', $object->ref, $object->id);
					return -1;
				}
				$project->ref = $defaultref;
		$res = $project->create($user);
		if ($res <= 0) {
			$this->error = $project->error;
			$this->errors = $project->errors;
			dol_syslog($langs->trans('LmdbapPropalSignedProjectCreateError', $object->ref, $object->id, $this->error), LOG_ERR);
			return -1;
		}

				$this->addPropalAuthorAsProjectContributor($project, $object);

		$resLink = $project->update_element('propal', $object->id);
		if ($resLink < 0) {
			$this->error = $langs->trans('LmdbapPropalSignedProjectLinkError', $object->ref, $object->id, $project->id);
			$this->errors[] = $this->error;
			dol_syslog('LMDBADVANCEDPLANNING AutoProject: failed to set fk_projet on propal id='.$object->id.' project id='.$project->id.' : '.$project->error.' '.$this->db->lasterror(), LOG_ERR);
			return -1;
		}
		if ($resLink > 0) {
			$object->fk_projet = $project->id;
		}
		dol_syslog('LMDBADVANCEDPLANNING AutoProject: linked propal id='.$object->id.' to project id='.$project->id.' (fk_projet updated)', LOG_INFO);

				if ($project->add_object_linked('propal', $object->id, $user) < 0) return -1;

		$linkedOrders = 0;
		$object->fetchObjectLinked($object->id, $object->element, null, 'commande', 'OR', 0, 'sourcetype', 0);
		$linkedOrderIds = array();
		if (!empty($object->linkedObjectsIds['commande'])) {
			$linkedOrderIds = $object->linkedObjectsIds['commande'];
		}
				foreach ($linkedOrderIds as $idcommande) {
					$res = $this->db->query("SELECT fk_projet FROM ".MAIN_DB_PREFIX."commande WHERE rowid=".(int) $idcommande
						." AND entity=".(int) $conf->entity." AND fk_soc=".(int) $object->socid." FOR UPDATE");
					if (!$res || !is_object($row = $this->db->fetch_object($res))) return -1;
					if ($row->fk_projet > 0 && (int) $row->fk_projet !== (int) $project->id) continue;
					if (!$user->hasRight('commande', 'lire') || !checkUserAccessToObject($user, array('commande'), (int) $idcommande, 'commande', '', 'fk_soc')) continue;
					if (getDolGlobalInt('WORKFLOW_PROPAL_AUTOCREATE_ORDER') && !$row->fk_projet
						&& (!$user->hasRight('commande','creer') || $project->update_element('commande', $idcommande) < 0)) return -1;
					if ($project->add_object_linked('commande', $idcommande, $user) < 0) return -1;
					$linkedOrders++;
				}
		dol_syslog($langs->trans('LmdbapPropalSignedProjectCreated', $object->ref, $object->id, $project->id, $project->ref), LOG_INFO);
		dol_syslog($langs->trans('LmdbapPropalSignedProjectCreatedDetails', $copiedExtraFields, $linkedOrders), LOG_INFO);
		// EN: Notify user about project creation
		// FR: Notifier l'utilisateur de la création du projet
		setEventMessage($langs->trans('LmdbapPropalSignedProjectCreated', $object->ref, $object->id, $project->id, $project->ref));

				return 0;
			}
		}

		return 1;
	}

	/**
	 * Add proposal author as project contributor without blocking project creation.
	 *
	 * @param Project $project Created project
	 * @param Propal  $propal  Source proposal
	 * @return int             >0 if added, 0 if ignored/already linked, <0 if failed
	 */
	private function addPropalAuthorAsProjectContributor($project, $propal)
	{
		$authorId = $this->getPropalAuthorId($propal);
		if ($authorId <= 0) {
			dol_syslog(__METHOD__.' no proposal author found for propal id='.(int) $propal->id.' project id='.(int) $project->id, LOG_WARNING);
			return 0;
		}
		if (!method_exists($project, 'add_contact')) {
			dol_syslog(__METHOD__.' project object has no add_contact method for project id='.(int) $project->id, LOG_WARNING);
			return 0;
		}

		$result = $project->add_contact($authorId, 'PROJECTCONTRIBUTOR', 'internal');
		if ($result < 0) {
			dol_syslog(__METHOD__.' unable to add proposal author id='.$authorId.' as PROJECTCONTRIBUTOR on project id='.(int) $project->id.' error='.$project->error, LOG_WARNING);
			return $result;
		}
		if ($result > 0) {
			dol_syslog(__METHOD__.' proposal author id='.$authorId.' added as PROJECTCONTRIBUTOR on project id='.(int) $project->id, LOG_INFO);
		} else {
			dol_syslog(__METHOD__.' proposal author id='.$authorId.' already linked or PROJECTCONTRIBUTOR unavailable on project id='.(int) $project->id, LOG_DEBUG);
		}

		return $result;
	}

	/**
	 * Return proposal author id with fallbacks for older object shapes.
	 *
	 * @param Propal $propal Source proposal
	 * @return int          User id
	 */
	private function getPropalAuthorId($propal)
	{
		foreach (array('user_author_id', 'fk_user_author', 'fk_user_creat') as $property) {
			if (isset($propal->{$property}) && (int) $propal->{$property} > 0) {
				return (int) $propal->{$property};
			}
		}

		return 0;
	}

	/**
	 * Set project dates from the proposal native delivery date or delivery delay.
	 *
	 * @param	Project		$project	Project being created
	 * @param	Propal		$propal		Source proposal
	 * @param	Translate	$langs		Language object
	 * @return	int						1 if OK, <0 if KO
	 */
	private function setProjectDatesFromPropalDeliveryDelay($project, $propal, $langs)
	{
		$availabilityId = lmdbapGetPropalAvailabilityId($propal);
		$propalDeliveryDate = lmdbapGetPropalDeliveryDate($propal);
		$signatureDate = !empty($propal->date_signature) ? (int) $propal->date_signature : dol_now();
		$workdays = LmdbProjectWorkflowConfig::values()['AUTOPROJECT_DELIVERY_WINDOW_WORKDAYS'];
		$duration = array('quantity' => 0, 'unit' => '');
		$dateSource = 'delivery_date';

		if ($propalDeliveryDate > 0) {
			$deliveryDate = lmdbapNormalizeDateTimestamp($propalDeliveryDate);
			$window = lmdbapBuildBusinessDayWindowAroundDate($deliveryDate, $workdays);
		} else {
			if ($availabilityId <= 0) {
				$this->error = $langs->trans('LmdbapAutoProjectDeliveryDelayRequired');
				$this->errors[] = $this->error;
				dol_syslog(__METHOD__.' missing delivery date and availability delay on propal id='.(int) $propal->id, LOG_ERR);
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
				dol_syslog(__METHOD__.' invalid availability delay on propal id='.(int) $propal->id.' availability='.$availabilityId.' label='.$label, LOG_ERR);
				setEventMessages($this->error, null, 'errors');
				return -1;
			}

			$deliveryDate = lmdbapAddAvailabilityDurationToDate($signatureDate, $duration);
			if ($deliveryDate <= 0) {
				$this->error = $langs->trans('LmdbapAutoProjectDeliveryDelayInvalid', (string) $availabilityId);
				$this->errors[] = $this->error;
				dol_syslog(__METHOD__.' unable to calculate delivery date on propal id='.(int) $propal->id.' availability='.$availabilityId, LOG_ERR);
				setEventMessages($this->error, null, 'errors');
				return -1;
			}

			if (($duration['mode'] ?? '') === 'from_signature') {
				$dateSource = 'availability_from_signature';
				$window = lmdbapBuildBusinessDayWindowFromDate($signatureDate, $workdays);
			} else {
				$dateSource = 'availability_duration';
				$window = lmdbapBuildBusinessDayWindowAroundDate($deliveryDate, $workdays);
			}
		}
		$project->date_start = $window['date_start'];
		$project->date_end = $window['date_end'];
		$durationLog = (!empty($duration['unit']) ? (int) $duration['quantity'].' '.$duration['unit'] : 'none');

		dol_syslog(
			__METHOD__.' propal id='.(int) $propal->id
			.' availability='.$availabilityId
			.' duration='.$durationLog
			.' date_source='.$dateSource
			.' calendar_source='.($window['calendar_source'] ?? lmdbapGetBusinessCalendarSource())
			.' signature='.$signatureDate
			.' delivery='.$deliveryDate
			.' propal_delivery='.$propalDeliveryDate
			.' project_start='.$project->date_start
			.' project_end='.$project->date_end,
			LOG_INFO
		);

		return 1;
	}

	/**
	 * Set end date on project tasks without end date when project is closed.
	 *
	 * @param Object $project Project object
	 * @return int				1 if OK, <0 if KO
	 */
	private function closeOpenTasksOnProjectClose($project)
	{
		$projectId = (int) $project->id;
		if ($projectId <= 0) {
			return 0;
		}

		$sql = "UPDATE ".MAIN_DB_PREFIX."projet_task AS pt";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."projet AS p ON p.rowid = pt.fk_projet AND p.entity = pt.entity";
		$sql .= " SET pt.datee = p.date_close";
		$sql .= " WHERE p.rowid = ".$projectId;
		$sql .= " AND p.date_close IS NOT NULL";
		$sql .= " AND pt.datee IS NULL";
		if (isset($project->entity)) {
			$sql .= " AND pt.entity = ".((int) $project->entity);
		}

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			$this->errors[] = $this->error;
			dol_syslog(__METHOD__.' SQL error: '.$this->error, LOG_ERR);
			return -1;
		}

		dol_syslog(__METHOD__.' tasks updated for project id='.$projectId.' rows='.$this->db->affected_rows($resql), LOG_INFO);
		return 1;
	}

	/**
	 * Complete project tasks when project is closed.
	 *
	 * @param Object $project Project object
	 * @return int				1 if OK, <0 if KO
	 */
	private function completeProjectTasksOnProjectClose($project)
	{
		$projectId = (int) $project->id;
		if ($projectId <= 0) {
			return 0;
		}

		$sql = "UPDATE ".MAIN_DB_PREFIX."projet_task AS pt";
		$sql .= " SET pt.progress = 100, pt.fk_statut = 3";
		$sql .= " WHERE pt.fk_projet = ".$projectId;
		$sql .= " AND (COALESCE(pt.progress, 0) < 100 OR COALESCE(pt.fk_statut, 0) <> 3)";
		$sql .= " AND pt.entity IN (".((int) $project->entity).")";

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			$this->errors[] = $this->error;
			dol_syslog(__METHOD__.' SQL error: '.$this->error, LOG_ERR);
			return -1;
		}

		dol_syslog(__METHOD__.' tasks completed for project id='.$projectId.' rows='.$this->db->affected_rows($resql), LOG_INFO);
		return 1;
	}

	/**
	 * Force project end date with project close date when project is closed.
	 *
	 * @param Object $project Project object
	 * @return int				1 if OK, <0 if KO
	 */
	private function forceProjectEndDateOnClose($project)
	{
		$projectId = (int) $project->id;
		if ($projectId <= 0) {
			return 0;
		}

		$sql = "UPDATE ".MAIN_DB_PREFIX."projet";
		$sql .= " SET datee = date_close";
		$sql .= " WHERE rowid = ".$projectId;
		$sql .= " AND date_close IS NOT NULL";
		if (isset($project->entity)) {
			$sql .= " AND entity = ".((int) $project->entity);
		}

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			$this->errors[] = $this->error;
			dol_syslog(__METHOD__.' SQL error: '.$this->error, LOG_ERR);
			return -1;
		}

		dol_syslog(__METHOD__.' project end date forced for project id='.$projectId.' rows='.$this->db->affected_rows($resql), LOG_INFO);
		return 1;
	}

}
