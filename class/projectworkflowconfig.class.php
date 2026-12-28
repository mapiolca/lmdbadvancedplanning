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

	public static function active(string $key): bool
	{
		return isModEnabled('lmdbadvancedplanning') && !empty(self::values()[$key])
			&& !(isModEnabled('jpsun') && getDolGlobalInt('JPSUN_'.$key));
	}

	public static function massActions(): bool
	{
		return isModEnabled('lmdbadvancedplanning') && isModEnabled('project')
			&& !isModEnabled('jpsun') && (int) DOL_VERSION < 25;
	}
}
