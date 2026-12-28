<?php

require_once DOL_DOCUMENT_ROOT.'/projet/class/project.class.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
require_once DOL_DOCUMENT_ROOT.'/projet/class/task.class.php';

require_once __DIR__.'/agencytime.class.php';

class LmdbPlanningConflict extends RuntimeException
{
    public $tasks;

    public function __construct(array $tasks)
    {
        parent::__construct('Le planning a été modifié. Vérifiez les tâches signalées avant de réessayer.', 409);
        $this->tasks = $tasks;
    }
}

class LmdbPlanningBoard
{
    private $db;
    private $user;
    private $entity;
    private $project;
    private $mine;
    private $projects = array();

    public function __construct($db, $user, int $entity, int $project = 0, string $ref = '', bool $mine = false)
    {
        $this->db = $db;
        $this->user = $user;
        $this->entity = $entity;
        $this->mine = $mine;

        if (!isModEnabled('lmdbadvancedplanning') || !$user->id
            || (!$user->hasRight('projet', 'lire') && !$user->hasRight('projet', 'all', 'lire'))) {
            throw new RuntimeException('Vous ne pouvez pas accéder à ce planning.', 403);
        }

        $object = new Project($db);
        $entities = array_map('intval', explode(',', getEntity('project')));
        $this->project = $project;
        if ($project || $ref !== '') {
            if ($object->fetch($project, $ref) <= 0 || !in_array((int) $object->entity, $entities, true)
                || !$this->canSeeCompany($object->socid) || $object->restrictedProjectArea($user, 'read') <= 0) {
                throw new RuntimeException('Projet inaccessible.', 403);
            }
            $this->project = (int) $object->id;
            $this->projects[$this->project] = $object->restrictedProjectArea($user, 'write') > 0;
            return;
        }

        $globalRead = $user->hasRight('projet', 'all', 'lire');
        $globalWrite = $user->hasRight('projet', 'all', 'creer');
        $company = (int) $user->socid;
        $authorized = $object->getProjectsAuthorizedForUser($user, 0, 0, $company);
        $ids = $globalRead || $company ? '' : ' AND p.rowid IN ('.self::ids(array_keys($authorized)).')';
        $companyFilter = $company ? ' AND (p.fk_soc IS NULL OR p.fk_soc = 0 OR p.fk_soc = '.$company.')' : '';
        $sql = 'SELECT p.rowid FROM '.MAIN_DB_PREFIX.'projet p WHERE p.entity IN ('.self::ids($entities).')'
            .$ids.$companyFilter;
        foreach ($this->rows($sql) as $row) {
            $id = (int) $row->rowid;
            if ($company) {
                if ($object->fetch($id) <= 0 || $object->restrictedProjectArea($user, 'read') <= 0) {
                    continue;
                }
                $this->projects[$id] = $object->restrictedProjectArea($user, 'write') > 0;
            } else {
                $this->projects[$id] = $globalWrite || ($user->hasRight('projet', 'creer') && isset($authorized[$id]));
            }
        }
    }

    public function projectId(): int
    {
        return $this->project;
    }

    public static function date($value): bool
    {
        return is_string($value) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }

    private static function staff($value): bool
    {
        return $value === null || (is_int($value) && $value >= 0 && $value <= 2147483647);
    }

    private static function ids(array $items): string
    {
        return implode(',', array_map('intval', $items ?: array(0)));
    }

    private function canSeeCompany($company): bool
    {
        return !$this->user->socid || !$company || (int) $company === (int) $this->user->socid;
    }

    private function run(string $sql)
    {
        $result = $this->db->query($sql);
        if (!$result) {
            dol_syslog($this->db->lasterror(), LOG_ERR);
            throw new RuntimeException('La base de données du planning est indisponible.');
        }
        return $result;
    }

    private function rows(string $sql): array
    {
        $result = $this->run($sql);
        $rows = array();
        while ($row = $this->db->fetch_object($result)) {
            $rows[] = $row;
        }
        $this->db->free($result);
        return $rows;
    }

    private function taskRows(?array $ids = null, bool $lock = false): array
    {
        $scope = 't.fk_projet IN ('.$this->db->sanitize(self::ids(array_keys($this->projects))).')'
            .' AND t.entity IN ('.$this->db->sanitize(getEntity('project')).')';
        if ($ids !== null) {
            $scope .= ' AND t.rowid IN ('.$this->db->sanitize(self::ids($ids)).')';
        }
        if ($this->mine) {
            $scope .= ' AND EXISTS (SELECT 1 FROM '.MAIN_DB_PREFIX.'element_contact ec'
                .' JOIN '.MAIN_DB_PREFIX.'c_type_contact c ON c.rowid = ec.fk_c_type_contact'
                ." WHERE c.element = 'project_task' AND c.source = 'internal' AND ec.statut = 4"
                .' AND ec.element_id = t.rowid AND ec.fk_socpeople = '.((int) $this->user->id).')';
        }

        $table = MAIN_DB_PREFIX.'projet_task';
        if ($lock) {
            // Lock in ID order before reading native and module-managed values.
            $this->rows('SELECT t.rowid FROM '.$table.' t WHERE '.$scope.' ORDER BY t.rowid FOR UPDATE');
        }
        $tasks = array();
        $sql = 'SELECT t.rowid, t.fk_projet, t.ref, t.label, t.dateo, t.datee,'
            .' p.fk_statut AS project_status, p.entity AS project_entity, t.entity AS task_entity, p.ref AS project_ref, p.title AS project_title, p.public AS project_public, e.lmdb_required_staff'
            .' FROM '.$table.' t JOIN '.MAIN_DB_PREFIX.'projet p ON p.rowid = t.fk_projet'
            .' LEFT JOIN '.$table.'_extrafields e ON e.fk_object = t.rowid WHERE '.$scope
            .' ORDER BY p.ref, p.rowid, t.rang, t.rowid';
        foreach ($this->rows($sql) as $row) {
            $tasks[(int) $row->rowid] = array(
                'id' => (int) $row->rowid,
                'project' => (int) $row->fk_projet,
                'projectPublic' => (int) $row->project_public,
                'projectRef' => $row->project_ref,
                'projectTitle' => $row->project_title,
                'projectLabel' => trim($row->project_ref.' · '.$row->project_title),
                'ref' => $row->ref,
                'label' => $row->label,
                'start' => $row->dateo ? substr($row->dateo, 0, 10) : null,
                'end' => $row->datee ? substr($row->datee, 0, 10) : null,
                'startTime' => $row->dateo,
                'endTime' => $row->datee,
                'required' => $row->lmdb_required_staff === null ? null : (int) $row->lmdb_required_staff,
                'agency' => (int) $row->project_status === 1 && (int) $row->project_entity === $this->entity
                    && (int) $row->task_entity === $this->entity && $this->projects[(int) $row->fk_projet]
                    && !$this->user->socid && isModEnabled('projet') && getDolGlobalInt(LmdbAgencyTime::SETTING) > 0
                    && $this->user->hasRight('projet', 'time') && $this->user->hasRight('projet', 'all', 'creer'),
                'editable' => $this->projects[(int) $row->fk_projet],
                'days' => array(),
            );
        }

        if ($tasks) {
            $sql = 'SELECT fk_task, work_date, staff FROM '.MAIN_DB_PREFIX.'lmdbplanning_day'
                .' WHERE fk_task IN ('.self::ids(array_keys($tasks)).') ORDER BY fk_task, work_date';
            foreach ($this->rows($sql) as $day) {
                $tasks[(int) $day->fk_task]['days'][$day->work_date] = (int) $day->staff;
            }
        }
        foreach ($tasks as &$task) {
            $task['version'] = hash('sha256', serialize(array(
                $task['project'], $task['startTime'], $task['endTime'], $task['required'], $task['days'],
            )));
        }
        unset($task);
        return $tasks;
    }

	/** @return array{employees:int,agency:int,revision:string,entry:int} */
	public function agencyTime(int $id, string $date, ?int $minutes, string $revision, string $label): array
	{
		$user = $this->user;
		$profile = getDolGlobalInt(LmdbAgencyTime::SETTING);
		if (!$profile || $this->entity <= 0 || $user->socid || !isModEnabled('projet')
			|| !$user->hasRight('projet', 'time') || !$user->hasRight('projet', 'all', 'creer')
			|| $id <= 0 || !self::date($date) || $date < '1000-01-01') throw new RuntimeException('LmdbAgencyUnavailable', 403);
		$db = $this->db;
		if (!$db->begin()) throw new RuntimeException('LmdbAgencyRejected');
		try {
			$task = $this->taskRows([$id], true)[$id] ?? null;
			if (!$task || !$task['agency']) throw new RuntimeException('LmdbAgencyUnavailable', 403);
			$entity = $this->entity;
			$account = $this->rows("SELECT rowid FROM ".MAIN_DB_PREFIX."user WHERE rowid=".$profile." AND entity=".$entity
				." AND statut=0 AND admin=0 AND fk_soc IS NULL AND login='lmdb.interim.".$entity."' FOR UPDATE");
			if (!$account) throw new RuntimeException('LmdbAgencyUnavailable', 403);
			$sql = "SELECT e.rowid,e.fk_user,e.element_duration,e.note,e.invoice_id,e.invoice_line_id,e.intervention_id,e.intervention_line_id,e.fk_product,e.tms"
				." FROM ".MAIN_DB_PREFIX."element_time e JOIN ".MAIN_DB_PREFIX."projet_task t ON t.rowid=e.fk_element"
				." WHERE t.entity=".$entity." AND t.rowid=".$id." AND e.elementtype='task' AND e.element_date='".$db->escape($date)."' ORDER BY e.rowid FOR UPDATE";
			$state = LmdbAgencyTime::split($this->rows($sql), $profile, $id, $date);
			if ($minutes !== null) {
				$native = new Task($db);
				if ($native->fetch($id) <= 0 || (int) $native->fk_project !== $task['project'] || $native->fetchProject() <= 0
					|| (int) $native->project->status !== 1 || (int) $native->project->entity !== $entity
					|| $native->project->restrictedProjectArea($user, 'write') <= 0) throw new RuntimeException('LmdbAgencyUnavailable', 403);
				LmdbAgencyTime::save($native, $user, $profile, $date, $state, $revision, $minutes, $label);
				$state = LmdbAgencyTime::split($this->rows($sql), $profile, $id, $date);
				if ($state['agency'] !== $minutes * 60) throw new RuntimeException('LmdbAgencyRejected', 422);
			}
			if (!$db->commit()) throw new RuntimeException('LmdbAgencyRejected');
			return $state;
		} catch (Throwable $e) {
			$db->rollback();
			throw $e;
		}
	}

	/** Resolve only tasks visible in this board, including the personal filter. */
	public function weather(array $ids): array
	{
		$user = $this->user;
		if ($user->socid || !isModEnabled('lmdbweather') || !$user->hasRight('lmdbweather','forecast','read')) {
			throw new RuntimeException('Weather',403);
		}
		require_once __DIR__.'/siteweather.class.php';
		$service = new LmdbSiteWeather($this->db,$user,$this->entity);
		$zone = new DateTimeZone(date_default_timezone_get());
		$today = new DateTimeImmutable('today',$zone);
		$results = [];
		foreach ($this->taskRows($ids) as $task) {
			$id = $task['project'];
			if (isset($results[$id])) continue;
			$f = $service->forecast(['projectId'=>$id],$today->getTimestamp(),$today->modify('+7 days')->getTimestamp());
			$results[$id] = ['source'=>$f['source'] ?? '', 'days'=>LmdbSiteWeather::days($f,$zone),
				'reason'=>($f['reason'] ?? '') === 'noLocation' ? 'noLocation' : 'noForecast'];
		}
		return $results;
	}

    public function snapshot(string $first, string $last): array
    {
        $tasks = $this->taskRows();
        $noTooltip = getDolGlobalInt('MAIN_ENABLE_AJAX_TOOLTIP') ? 0 : 1;
        $projectLinks = array();
        foreach ($tasks as &$task) {
            // Build links only for the authorised snapshot, outside the save transaction.
            if (!isset($projectLinks[$task['project']])) {
                $project = new Project($this->db);
                $project->id = $task['project'];
                $project->public = $task['projectPublic'];
                $project->ref = dol_escape_htmltag((string) $task['projectRef']);
                $projectLinks[$project->id] = $project->getNomUrl(1, '', 0, '', ' - ', $noTooltip, 0);
            }
            $task['projectHtml'] = $projectLinks[$task['project']];
            $item = new Task($this->db);
            $item->id = $task['id'];
            $item->fk_project = $task['project'];
            $item->ref = dol_escape_htmltag((string) $task['ref']);
            $task['taskHtml'] = $item->getNomUrl(2, '', 'task', 0, ' - ', $noTooltip, 0);
            unset($task['startTime'], $task['endTime'], $task['projectPublic']);
            $task['days'] = (object) array_filter($task['days'], static function ($date) use ($first, $last) {
                return $date >= $first && $date <= $last;
            }, ARRAY_FILTER_USE_KEY);
            $task['actual'] = array();
        }
        unset($task);

        if ($tasks) {
            $sql = 'SELECT fk_element, element_date, SUM(element_duration) AS seconds FROM '.MAIN_DB_PREFIX.'element_time'
                ." WHERE elementtype = 'task' AND element_date >= '".$this->db->escape($first)
                ."' AND element_date <= '".$this->db->escape($last)."' AND fk_element IN (".self::ids(array_keys($tasks)).')'
                .' GROUP BY fk_element, element_date';
            foreach ($this->rows($sql) as $time) {
                if ($time->seconds !== null) {
                    $tasks[(int) $time->fk_element]['actual'][$time->element_date] = (float) $time->seconds / 3600;
                }
            }
        }

        return array('tasks' => array_values($tasks), 'presence' => $this->participants(array_keys($tasks)));
    }

    public function heartbeat(string $client, array $editing): void
    {
        if (!preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $client)) {
            throw new RuntimeException('Session de planning invalide.', 400);
        }
        $user = (int) $this->user->id;
        $now = time();
        $staff = "'".$this->db->escape(self::ids($editing))."'";
        $table = MAIN_DB_PREFIX.'lmdbplanning_presence';
        $sql = 'INSERT INTO '.$table.' (entity, board_id, fk_user, client_id, seen_at, editing) VALUES ('
            .$this->entity.', '.$this->project.', '.$user.", '".$this->db->escape($client)."', ".$now.', '.$staff.')';
        if ($this->db->type === 'pgsql') {
            $sql .= ' ON CONFLICT (entity, board_id, fk_user, client_id) DO UPDATE SET seen_at = EXCLUDED.seen_at, editing = EXCLUDED.editing';
        } else {
            $sql .= ' ON DUPLICATE KEY UPDATE seen_at = '.$now.', editing = '.$staff;
        }
        $this->run($sql);
        $this->run('DELETE FROM '.$table.' WHERE seen_at < '.($now - 3600));
    }

    private function participants(array $ids): array
    {
        $boards = $this->project ? array(0, $this->project) : array_merge(array(0), array_keys($this->projects));
        $sql = 'SELECT p.fk_user, p.board_id, u.firstname, u.lastname, u.login, u.photo, u.gender, u.statut, u.entity, p.editing FROM '.MAIN_DB_PREFIX.'lmdbplanning_presence p'
            .' JOIN '.MAIN_DB_PREFIX.'user u ON u.rowid = p.fk_user WHERE p.entity = '.$this->entity
            .' AND p.board_id IN ('.self::ids($boards).') AND p.seen_at >= '.(time() - 50).' ORDER BY u.lastname, u.firstname, u.login';
        $active = array();
        foreach ($this->rows($sql) as $row) {
            $id = (int) $row->fk_user;
            $editing = array_values(array_intersect($ids, array_map('intval', explode(',', (string) $row->editing))));
            if ($this->project && !(int) $row->board_id && !$editing) {
                continue;
            }
            if (!isset($active[$id])) {
                $you = $id === (int) $this->user->id;
                $link = '';
                if ($you || (!$this->user->socid && $this->user->hasRight('user', 'user', 'read')
                    && in_array((int) $row->entity, array(0, $this->entity), true))) {
                    $participant = new User($this->db);
                    $participant->id = $id;
                    $participant->entity = (int) $row->entity;
                    $participant->firstname = (string) $row->firstname;
                    $participant->lastname = (string) $row->lastname;
                    $participant->login = $row->login;
                    $participant->photo = (string) $row->photo;
                    $participant->gender = (string) $row->gender;
                    $participant->status = (int) $row->statut;
                    $link = $participant->getNomUrl(-1, '', 0, getDolGlobalInt('MAIN_ENABLE_AJAX_TOOLTIP') ? 0 : 1, 0, 0, trim($participant->firstname.$participant->lastname) === '' ? 'login' : '');
                }
                $active[$id] = array(
                    'name' => trim($row->firstname.' '.$row->lastname) ?: $row->login,
                    'userHtml' => $link,
                    'you' => $you,
                    'editing' => array(),
                );
            }
            $active[$id]['editing'] = array_values(array_unique(array_merge($active[$id]['editing'], $editing)));
        }
        return array_values($active);
    }

    public function save(array $changes): void
    {
        $byId = array();
        foreach ($changes as $change) {
            if (!is_array($change) || !is_int($change['id'] ?? null) || $change['id'] <= 0
                || isset($byId[$change['id']]) || !is_string($change['version'] ?? null)
                || !array_key_exists('required', $change) || !self::staff($change['required'])
                || !array_key_exists('start', $change) || ($change['start'] !== null && !self::date($change['start']))
                || !array_key_exists('end', $change) || ($change['end'] !== null && !self::date($change['end']))
                || ($change['start'] !== null && $change['end'] !== null && $change['start'] > $change['end'])
                || !is_array($change['days'] ?? null)) {
                throw new RuntimeException('Vérifiez les dates et les effectifs de la tâche.', 400);
            }
            foreach ($change['days'] as $date => $staff) {
                if (!self::date($date) || !self::staff($staff)) {
                    throw new RuntimeException('Effectif journalier invalide.', 400);
                }
            }
            $byId[$change['id']] = $change;
        }
        if (!$byId) {
            return;
        }

        if ($this->db->begin() <= 0) {
            throw new RuntimeException('Impossible d’ouvrir la transaction du planning.');
        }
        try {
            $current = $this->taskRows(array_keys($byId), true);
            $conflicts = array();
            foreach ($byId as $id => $change) {
                if (!isset($current[$id])) {
                    $conflicts[] = $id;
                    continue;
                }
                if (!$current[$id]['editable']) {
                    throw new RuntimeException('Vous ne pouvez pas modifier cette tâche.', 403);
                }
                if ($change['version'] !== $current[$id]['version']) {
                    $conflicts[] = $id;
                }
            }
            if ($conflicts) {
                throw new LmdbPlanningConflict($conflicts);
            }
            foreach ($current as $id => $task) {
                $this->saveTask($task, $byId[$id]);
            }
            if ($this->db->commit() <= 0) {
                throw new RuntimeException('Impossible de confirmer l’enregistrement du planning.');
            }
        } catch (Throwable $exception) {
            $this->db->rollback();
            throw $exception;
        }
    }

    private function saveTask(array $previous, array $change): void
    {
        $id = $previous['id'];
        if ($change['start'] !== $previous['start'] || $change['end'] !== $previous['end'] || $change['required'] !== $previous['required']) {
            $task = new Task($this->db);
            if ($task->fetch($id) <= 0) {
                throw new LmdbPlanningConflict(array($id));
            }
            if ($change['start'] !== $previous['start']) {
                $task->date_start = $change['start'] ? $this->db->jdate($change['start'].($previous['startTime'] ? substr($previous['startTime'], 10) : ' 00:00:00')) : null;
            }
            if ($change['end'] !== $previous['end']) {
                $task->date_end = $change['end'] ? $this->db->jdate($change['end'].($previous['endTime'] ? substr($previous['endTime'], 10) : ' 23:59:59')) : null;
            }
            if ($change['required'] !== $previous['required']) {
                if (getDolGlobalString('MAIN_EXTRAFIELDS_DISABLED')) {
                    throw new RuntimeException('Les champs supplémentaires Dolibarr sont désactivés.', 400);
                }
                $task->array_options['options_lmdb_required_staff'] = $change['required'] ?? '';
            }
            if ($task->update($this->user) <= 0) {
                dol_syslog($task->error.' '.implode(' ', $task->errors ?? array()), LOG_ERR);
                throw new RuntimeException('Dolibarr n’a pas pu enregistrer la tâche.', 422);
            }
        }

        $table = MAIN_DB_PREFIX.'lmdbplanning_day';
        foreach ($change['days'] as $date => $staff) {
            if ($staff === ($previous['days'][$date] ?? null)) {
                continue;
            }
            $quoted = "'".$this->db->escape($date)."'";
            $this->run('DELETE FROM '.$table.' WHERE fk_task = '.$id.' AND work_date = '.$quoted);
            if ($staff !== null) {
                $this->run('INSERT INTO '.$table.' (fk_task, work_date, staff) VALUES ('.$id.', '.$quoted.', '.$staff.')');
            }
        }
    }
}
