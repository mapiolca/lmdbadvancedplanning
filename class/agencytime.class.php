<?php
/** One non-nominative native time entry per task and working day. */
final class LmdbAgencyTime
{
	public const SETTING = 'LMDBADVANCEDPLANNING_AGENCY_USER';
	private const MARK = '[LMDBADVANCEDPLANNING]';

	/** Create only on explicit administrative request, never reuse another login. */
	public static function provision($db, $conf, User $user, string $label): void
	{
		$entity = (int) $conf->entity;
		if ($entity <= 0 || !$user->admin || $user->socid || !$user->hasRight('user', 'user', 'write')
			|| getDolGlobalInt(self::SETTING) || (getDolGlobalString('MAIN_DEFAULT_WAREHOUSE_USER') && getDolGlobalString('STOCK_USERSTOCK_AUTOCREATE'))) {
			throw new RuntimeException('LmdbAgencyUnavailable', 403);
		}
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		if (!$db->begin()) throw new RuntimeException('LmdbAgencyUnavailable');
		try {
			$profile = new User($db);
			$profile->entity = $entity;
			$profile->login = 'lmdb.interim.'.$entity;
			$profile->lastname = $label;
			$profile->admin = 0;
			if (getDolGlobalInt('USER_MAIL_REQUIRED')) $profile->email = $profile->login.'@example.invalid';
			if ($profile->create($user, 1) <= 0
				|| $profile->setValueFrom('statut', 0, 'user', $profile->id, 'int', 'rowid', $user, '', '') <= 0
				|| dolibarr_set_const($db, self::SETTING, (string) $profile->id, 'chaine', 0, '', $entity) <= 0
				|| !$db->commit()) throw new RuntimeException('LmdbAgencyUnavailable');
		} catch (Throwable $e) {
			$db->rollback();
			throw $e;
		}
	}

	/** @param object[] $rows
	 * @return array{employees:int,agency:int,revision:string,entry:int}
	 */
	public static function split(array $rows, int $profile, int $task, string $date): array
	{
		$employees = $agency = $entry = 0;
		foreach ($rows as $row) {
			if ((int) $row->fk_user !== $profile) {
				$employees += (int) $row->element_duration;
				continue;
			}
			if ($entry || strpos((string) $row->note, self::MARK.' ') !== 0 || $row->invoice_id || $row->invoice_line_id
				|| $row->intervention_id || $row->intervention_line_id || $row->fk_product) {
				throw new RuntimeException('LmdbAgencyProtected', 409);
			}
			$entry = (int) $row->rowid;
			$agency = (int) $row->element_duration;
		}
		$revision = hash('sha256', serialize([$profile, $task, $date, $rows]));
		return compact('employees', 'agency', 'entry', 'revision');
	}

	/** Called inside the board transaction after locking the authorised task.
	 * @param array{employees:int,agency:int,revision:string,entry:int} $state
	 */
	public static function save(Task $task, User $user, int $profile, string $date, array $state, string $revision, int $minutes, string $label): void
	{
		if (!hash_equals($state['revision'], $revision)) throw new RuntimeException('LmdbAgencyConflict', 409);
		if ($minutes < 0 || $minutes > 599999) throw new RuntimeException('LmdbAgencyInvalid', 400);
		$seconds = $minutes * 60;
		if ($seconds === $state['agency']) return;
		if ($state['entry']) {
			$id = $task->id;
			if ($task->fetchTimeSpent($state['entry']) <= 0 || (int) $task->id !== (int) $id
				|| (int) $task->timespent_fk_user !== $profile) throw new RuntimeException('LmdbAgencyConflict', 409);
			$task->timespent_old_duration = $task->timespent_duration;
			if (!$seconds) {
				$result = $task->delTimeSpent($user);
			} else {
				$task->timespent_duration = $seconds;
				$result = $task->updateTimeSpent($user);
			}
		} else {
			$task->timespent_fk_user = $profile;
			$task->timespent_date = dol_stringtotime($date.' 12:00:00');
			$task->timespent_withhour = 0;
			$task->timespent_duration = $seconds;
			$task->timespent_note = self::MARK.' '.$label;
			$result = $task->addTimeSpent($user);
		}
		if ($result <= 0) throw new RuntimeException('LmdbAgencyRejected', 422);
	}
}
