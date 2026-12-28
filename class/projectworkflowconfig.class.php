<?php

final class LmdbProjectWorkflowConfig
{
	public const OPTIONS = array(
		'AUTOPROJECT_ON_PROPAL_SIGNED' => 0,
		'AUTOPROJECT_GUARD_ALLOW_PROJECTS_WITHOUT_THIRDPARTY' => 0,
		'AUTOPROJECT_DELIVERY_WINDOW_WORKDAYS' => 5,
		'PROJECT_CLOSE_SET_TASK_END_DATE' => 0,
		'PROJECT_CLOSE_COMPLETE_TASKS' => 0,
		'PROJECT_CLOSE_FORCE_PROJECT_END_DATE' => 0,
	);

	/** @return array<string,int> */
	public static function values(): array
	{
		$values = array();
		foreach (self::OPTIONS as $key => $default) {
			$values[$key] = getDolGlobalInt('LMDBADVANCEDPLANNING_'.$key, getDolGlobalInt('JPSUN_'.$key, $default));
		}
		return $values;
	}

	/** Only take over once the persisted hooks and trigger path are ready. */
	public static function readyForHandover(): bool
	{
		global $conf;
		$hooks = $conf->modules_parts['hooks']['lmdbadvancedplanning'] ?? array();
		if (is_string($hooks)) $hooks = explode(':', $hooks);
		return isModEnabled('lmdbadvancedplanning') && isModEnabled('project')
			&& !empty($conf->modules_parts['triggers']['lmdbadvancedplanning'])
			&& is_array($hooks) && !array_diff(array('propalcard', 'tasklist', 'projecttasklist', 'projecttaskscard'), $hooks);
	}

	public static function legacyOwner(): bool
	{
		if (!isModEnabled('jpsun')) return false;
		if (!class_exists('JpsunProjectDelegation', false)) {
			dol_include_once('/jpsun/class/jpsunprojectdelegation.class.php');
		}
		return !is_callable(array('JpsunProjectDelegation', 'active')) || !JpsunProjectDelegation::active();
	}

	public static function active(string $key): bool
	{
		return isModEnabled('lmdbadvancedplanning') && !empty(self::values()[$key])
			&& !(self::legacyOwner() && getDolGlobalInt('JPSUN_'.$key));
	}

	public static function massActions(): bool
	{
		return isModEnabled('lmdbadvancedplanning') && isModEnabled('project')
			&& !self::legacyOwner() && (int) DOL_VERSION < 25;
	}
}
