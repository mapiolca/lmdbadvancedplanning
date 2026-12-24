<?php

require_once DOL_DOCUMENT_ROOT.'/core/class/commonhookactions.class.php';

class ActionsLmdbAdvancedPlanning extends CommonHookActions
{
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
}
