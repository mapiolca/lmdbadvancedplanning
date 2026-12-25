<?php

require_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

class modLmdbAdvancedPlanning extends DolibarrModules
{
    public function __construct($db)
    {
        global $conf;

        $this->db = $db;
        $this->numero = 501730;
        $this->rights_class = 'lmdbadvancedplanning';
        $this->family = 'projects';
        $this->name = 'LmdbAdvancedPlanning';
        $this->description = 'Planning journalier des tâches Dolibarr';
        $this->version = '0.1.0';
        $this->const_name = 'MAIN_MODULE_LMDBADVANCEDPLANNING';
        $this->picto = 'project';
        $this->need_dolibarr_version = array(20, 0);
        $this->phpmin = array(7, 4);
        $this->depends = array('modProjet');
        $this->langfiles = array('lmdbadvancedplanning@lmdbadvancedplanning');
        $this->module_parts = array(
            'hooks' => array('data' => array('main'), 'entity' => '0'),
            'moduleforexternal' => 1,
        );
        if (!isset($conf->lmdbadvancedplanning)) {
            $conf->lmdbadvancedplanning = new stdClass();
            $conf->lmdbadvancedplanning->enabled = 0;
        }

        $this->menu = array(array(
            'fk_menu' => 'fk_mainmenu=project',
            'type' => 'left',
            'titre' => 'LmdbPlanning',
            'mainmenu' => 'project',
            'leftmenu' => 'lmdbadvancedplanning',
            'url' => '/lmdbadvancedplanning/planning.php',
            'langs' => 'lmdbadvancedplanning@lmdbadvancedplanning',
            'position' => 130,
            'enabled' => 'isModEnabled("lmdbadvancedplanning")',
            'perms' => '$user->hasRight("projet", "lire") || $user->hasRight("projet", "all", "lire")',
            'target' => '',
            'user' => 2,
        ));
        $this->menu[] = array(
            'fk_menu' => 'fk_mainmenu=project',
            'type' => 'left',
            'titre' => 'LmdbRoutes',
            'mainmenu' => 'project',
            'leftmenu' => 'lmdbadvancedplanningroutes',
            'url' => '/lmdbadvancedplanning/routes.php',
            'langs' => 'lmdbadvancedplanning@lmdbadvancedplanning',
            'position' => 131,
            'enabled' => 'isModEnabled("lmdbadvancedplanning")',
            'perms' => '$user->hasRight("projet", "lire") || $user->hasRight("projet", "all", "lire")',
            'target' => '',
            'user' => 0,
        );
    }

    public function init($options = '')
    {
        require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
        if ($this->_load_tables('/lmdbadvancedplanning/sql/') < 0) {
            return -1;
        }

        $fields = new ExtraFields($this->db);
        $labels = $fields->fetch_name_optionals_label('projet_task');
        if (!isset($labels['lmdb_required_staff'])) {
            $result = $fields->addExtraField(
                'lmdb_required_staff', 'LmdbRequiredStaff', 'int', 100, '10', 'projet_task',
                0, 0, '', '', 0, '', '0', '', '', '', 'lmdbadvancedplanning@lmdbadvancedplanning'
            );
            if ($result < 0) {
                $this->error = $fields->error;
                return -1;
            }
        }

        return $this->_init(array(), $options);
    }

    public function remove($options = '')
    {
        return $this->_remove(array(), $options);
    }
}
