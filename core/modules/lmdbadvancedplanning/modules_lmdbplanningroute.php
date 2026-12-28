<?php
require_once DOL_DOCUMENT_ROOT.'/core/class/commondocgenerator.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';

abstract class ModelePDFLmdbPlanningRoute extends CommonDocGenerator
{
	public static function liste_modeles($db, $maxfilenamelength = 0)
	{
		$models = getListOfModels($db,'lmdbplanningroute',$maxfilenamelength);
		return is_array($models) ? array_intersect_key($models,array('tournee'=>true)) : array();
	}
}
