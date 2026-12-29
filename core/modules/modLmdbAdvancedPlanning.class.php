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
        $this->phpmin = array(8, 0);
        $this->config_page_url = array('setup.php@lmdbadvancedplanning');
        $this->depends = array('modProjet');
        $this->langfiles = array('lmdbadvancedplanning@lmdbadvancedplanning');
        $this->cronjobs = [[
            'label'=>'LmdbWatchJob', 'jobtype'=>'method', 'class'=>'/lmdbadvancedplanning/class/routewatch.class.php',
            'objectname'=>'LmdbRouteWatch', 'method'=>'run', 'parameters'=>'', 'comment'=>'LmdbWatchInfo',
            'frequency'=>12, 'unitfrequency'=>3600, 'status'=>0, 'priority'=>55,
            'test'=>'isModEnabled("lmdbadvancedplanning") && isModEnabled("lmdbweather")',
        ]];
        $this->module_parts = array(
            'triggers' => 1,
            'models' => 1,
            'hooks' => array('data' => array('main', 'lmdbplanningroutecard', 'lmdbplanningroutenote', 'lmdbplanningroutedocument', 'lmdbplanningrouteagenda', 'document', 'viewimage', 'projectcard', 'propalcard', 'tasklist', 'projecttasklist', 'projecttaskscard'), 'entity' => '0'),
            'moduleforexternal' => 1,
        );
        if (!isset($conf->lmdbadvancedplanning)) {
            $conf->lmdbadvancedplanning = new stdClass();
            $conf->lmdbadvancedplanning->enabled = 0;
        }

        $this->dirs = array('/lmdbadvancedplanning/lmdbplanningroute');
        $this->menu = array(array(
            'fk_menu' => 'fk_mainmenu=project',
            'type' => 'left',
            'titre' => 'LmdbPlanningMenu',
            'prefix' => img_picto('', 'fa-calendar-alt', 'class="pictofixedwidth valignmiddle paddingright"'),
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
            'prefix' => img_picto('', 'fa-route', 'class="pictofixedwidth valignmiddle paddingright"'),
            'mainmenu' => 'project',
            'leftmenu' => 'lmdbadvancedplanningroutes',
            'url' => '/lmdbadvancedplanning/list.php',
            'langs' => 'lmdbadvancedplanning@lmdbadvancedplanning',
            'position' => 131,
            'enabled' => 'isModEnabled("lmdbadvancedplanning")',
            'perms' => '$user->hasRight("projet", "lire") || $user->hasRight("projet", "all", "lire")',
            'target' => '',
            'user' => 0,
        );
        foreach (array('route_new'=>'LmdbNewRoute', 'list'=>'LmdbRouteList') as $page=>$title) {
            $create = $page === 'route_new';
            $this->menu[] = array(
                'fk_menu'=>'fk_mainmenu=project,fk_leftmenu=lmdbadvancedplanningroutes',
                'type'=>'left', 'titre'=>$title, 'mainmenu'=>'project',
                'prefix'=>img_picto('', $create ? 'fa-plus-circle' : 'fa-list', 'class="pictofixedwidth valignmiddle paddingright"'),
                'leftmenu'=>'lmdbroute'.$page, 'url'=>'/lmdbadvancedplanning/'.$page.'.php',
                'langs'=>'lmdbadvancedplanning@lmdbadvancedplanning', 'position'=>$create ? 132 : 133,
                'enabled'=>'isModEnabled("lmdbadvancedplanning") && isModEnabled("projet")',
                'perms'=>'($user->hasRight("projet","lire") || $user->hasRight("projet","all","lire"))'
                    .($create ? ' && ($user->hasRight("projet","creer") || $user->hasRight("projet","all","creer"))' : ''),
                'target'=>'', 'user'=>0,
            );
        }
    }

    public function init($options = '')
    {
        require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
        if ($this->_load_tables('/lmdbadvancedplanning/sql/') < 0) {
            return -1;
        }

		$visits = MAIN_DB_PREFIX.'lmdbplanning_route_visit';
		$check = $this->db->query("SHOW COLUMNS FROM ".$visits." WHERE Field = 'fk_task'");
		if (!$check || (!$this->db->num_rows($check) && !$this->db->query('ALTER TABLE '.$visits.' ADD fk_task integer DEFAULT NULL, ADD UNIQUE INDEX uk_lmdbvisit_task (entity,fk_route,fk_task)'))) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		foreach (array('note_public','note_private') as $column) {
			$table = MAIN_DB_PREFIX.'lmdbplanning_route';
			$check = $this->db->query("SHOW COLUMNS FROM ".$table." WHERE Field = '".$column."'");
			if (!$check || (!$this->db->num_rows($check) && !$this->db->query('ALTER TABLE '.$table.' ADD COLUMN '.$column.' text'))) {
				$this->error = $this->db->lasterror();
				return -1;
			}
		}

		// Shared Dolibarr dictionary. Keep any existing PROJECTADD role and its links.
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."c_type_contact (element,source,code,libelle,active,position)"
			." SELECT 'project','external','PROJECTADD','JobsiteProjectAddress',1,1 FROM DUAL"
			." WHERE NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."c_type_contact WHERE element='project' AND source='external' AND code='PROJECTADD')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		global $conf;
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
		$pdfKey = 'LMDBADVANCEDPLANNING_ROUTE_ADDON_PDF';
		if (getDolGlobalString($pdfKey,'__absent__') === '__absent__') {
			require_once __DIR__.'/lmdbadvancedplanning/modules_lmdbplanningroute.php';
			if (!isset(ModelePDFLmdbPlanningRoute::liste_modeles($this->db)['tournee']) && addDocumentModel('tournee','lmdbplanningroute') <= 0) return -1;
			if (dolibarr_set_const($this->db,$pdfKey,'tournee','chaine',0,'',(int) $conf->entity) <= 0) return -1;
		}
		require_once __DIR__.'/../../class/projectworkflowconfig.class.php';
		foreach (LmdbProjectWorkflowConfig::OPTIONS as $key => $default) {
			$name = 'LMDBADVANCEDPLANNING_'.$key;
			$legacy = getDolGlobalString('JPSUN_'.$key, '__absent__');
			if (getDolGlobalString($name, '__absent__') === '__absent__' && $legacy !== '__absent__'
				&& dolibarr_set_const($this->db, $name, $legacy, 'chaine', 0, '', (int) $conf->entity) <= 0) {
				$this->error = $this->db->lasterror();
				return -1;
			}
		}

        $fields = new ExtraFields($this->db);
        $labels = $fields->fetch_name_optionals_label('projet_task');
		if (!isset($labels['lmdb_services'])) {
			// Make the module's originally hidden staffing field available during native task creation.
			$sql = "UPDATE ".MAIN_DB_PREFIX."extrafields SET list='1' WHERE elementtype='projet_task' AND name='lmdb_required_staff'"
				." AND type='int' AND label='LmdbRequiredStaff' AND list='0' AND entity=".(int) $conf->entity;
			if (!$this->db->query($sql)) return -1;
			$param = ['options'=>['product:ref|label:rowid::((fk_product_type:=:1) AND (entity:=:$ENTITY$))'=>null]];
			if ($fields->addExtraField('lmdb_services','Services','chkbxlst',101,'','projet_task',0,0,'',$param,0,
				'$user->hasRight("service","lire")','1','','',(int) $conf->entity,'products','isModEnabled("service")') < 0) {
				$this->error = $fields->error;
				return -1;
			}
		}
        if (!isset($labels['lmdb_required_staff'])) {
            $result = $fields->addExtraField(
                'lmdb_required_staff', 'LmdbRequiredStaff', 'int', 100, '10', 'projet_task',
                0, 0, '', '', 0, '', '1', '', '', '', 'lmdbadvancedplanning@lmdbadvancedplanning'
            );
            if ($result < 0) {
                $this->error = $fields->error;
                return -1;
            }
        }

        return $this->_init(array(), $options);
    }

    // Keep administrator settings. The scheduler checks module activation.
    public function delete_cronjobs()
    {
        return 0;
    }

    public function remove($options = '')
    {
        return $this->_remove(array(), $options);
    }
}
