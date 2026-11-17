<?php
/* Copyright (C) 2026 School contributors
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
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */
declare(strict_types=1);

/**
 * \file    core/modules/modSchool.class.php
 * \ingroup school
 * \brief   Descriptor of the School external module.
 */

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * School management synchronized with Chamilo. The technical name is lowercase because Dolibarr derives paths from it.
 */
class modSchool extends DolibarrModules
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;

		$this->numero = 104802;
		$this->rights_class = 'school';
		$this->family = 'crm';
		$this->module_position = '91';
		$this->name = 'school';
		$this->description = 'ModuleSchoolDesc';
		$this->descriptionlong = 'ModuleSchoolDesc';
		$this->editor_name = 'School';
		$this->editor_url = '';
		$this->version = '0.1.0';
		$this->const_name = 'MAIN_MODULE_'.dol_strtoupper($this->name);
		$this->picto = 'fa-graduation-cap';

		$this->module_parts = array(
			'triggers' => 1,
			'login' => 0,
			'substitutions' => 0,
			'menus' => 0,
			'tpl' => 0,
			'barcode' => 0,
			'models' => 0,
			'printing' => 0,
			'theme' => 0,
			'css' => array(),
			'js' => array(),
			'hooks' => array('aimcp', 'resource_card'),
			'moduleforexternal' => 0,
		);

		$this->dirs = array();
		$this->config_page_url = array('setup.php@school');
		$this->hidden = 0;
		$this->depends = array('modSociete', 'modProduct', 'modService', 'modAgenda', 'modFacture', 'modResource');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('school@school');
		$this->phpmin = array(8, 1);
		$this->need_dolibarr_version = array(24, 0);
		$this->need_javascript_ajax = 0;
		$this->warnings_activation = array();
		$this->warnings_activation_ext = array();
		$this->const = array();
		// "Children" tab on the card of a third party: the students it is a parent of.
		$this->tabs = array(
			'thirdparty:+schoolchildren:SchoolChildren:school@school:isModEnabled("school") && $user->hasRight("school", "read"):/school/parent_children.php?socid=__ID__',
		);
		$this->dictionaries = array();
		$this->boxes = array();

		$this->cronjobs = array(
			0 => array(
				'label' => 'SchoolSyncQueue:school@school',
				'jobtype' => 'method',
				'class' => '/school/class/schoolcron.class.php',
				'objectname' => 'SchoolCron',
				'method' => 'runSync',
				'parameters' => '',
				'comment' => 'SchoolCronSyncComment',
				'frequency' => 5,
				'unitfrequency' => 60,
				'status' => 1,
				'test' => 'isModEnabled("school")',
				'priority' => 50,
			),
		);

		$this->rights = array();
		$r = 0;
		$this->rights[$r][0] = 10480201;
		$this->rights[$r][1] = 'Read school data';
		$this->rights[$r][4] = 'read';
		$r++;
		$this->rights[$r][0] = 10480202;
		$this->rights[$r][1] = 'Create and update school data';
		$this->rights[$r][4] = 'write';
		$r++;
		$this->rights[$r][0] = 10480203;
		$this->rights[$r][1] = 'Delete school data';
		$this->rights[$r][4] = 'delete';
		$r++;
		$this->rights[$r][0] = 10480204;
		$this->rights[$r][1] = 'Run and inspect the Chamilo synchronization';
		$this->rights[$r][4] = 'sync';
		$r++;
		$this->rights[$r][0] = 10480205;
		$this->rights[$r][1] = 'Configure the Chamilo connection';
		$this->rights[$r][4] = 'setup';
		$r++;
		$this->rights[$r][0] = 10480206;
		$this->rights[$r][1] = 'Manage teachers and their Chamilo accounts';
		$this->rights[$r][4] = 'teacher';
		$r++;
		$this->rights[$r][0] = 10480207;
		$this->rights[$r][1] = 'Manage classes, announcements and class activity invoicing';
		$this->rights[$r][4] = 'class';
		$r++;
		$this->rights[$r][0] = 10480208;
		$this->rights[$r][1] = 'Invoice enrolments and class activities to the parents';
		$this->rights[$r][4] = 'invoice';

		$canRead = '$user->hasRight("school", "read")';
		$this->menu = array();
		$r = 0;
		$this->menu[$r++] = array(
			'fk_menu' => '',
			'type' => 'top',
			'titre' => 'School',
			'prefix' => img_picto('', $this->picto, 'class="pictofixedwidth valignmiddle"'),
			'mainmenu' => 'school',
			'leftmenu' => '',
			'url' => '/school/index.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school',
			'type' => 'left',
			'titre' => 'SchoolHome',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolhome',
			'url' => '/school/index.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school',
			'type' => 'left',
			'titre' => 'SchoolCourses',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolcourses',
			'url' => '/school/course_list.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school',
			'type' => 'left',
			'titre' => 'SchoolPeople',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolpeople',
			'url' => '/school/student_list.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school,fk_leftmenu=schoolpeople',
			'type' => 'left',
			'titre' => 'SchoolStudents',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolstudents',
			'url' => '/school/student_list.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school,fk_leftmenu=schoolpeople',
			'type' => 'left',
			'titre' => 'SchoolTeachers',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolteachers',
			'url' => '/school/teacher_list.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school,fk_leftmenu=schoolpeople',
			'type' => 'left',
			'titre' => 'SchoolParents',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolparents',
			'url' => '/school/parent_list.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school',
			'type' => 'left',
			'titre' => 'SchoolClasses',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolclasses',
			'url' => '/school/class_list.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school',
			'type' => 'left',
			'titre' => 'SchoolBilling',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolbilling',
			'url' => '/school/billing.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school') && isModEnabled('invoice')",
			'perms' => '$user->hasRight("school", "invoice")',
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school',
			'type' => 'left',
			'titre' => 'SchoolSessions',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolsessions',
			'url' => '/school/session_list.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school',
			'type' => 'left',
			'titre' => 'SchoolSchedule',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolschedule',
			'url' => '/school/schedule.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school') && isModEnabled('resource')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school',
			'type' => 'left',
			'titre' => 'SchoolBranches',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolbranches',
			'url' => '/school/branch_list.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school',
			'type' => 'left',
			'titre' => 'SchoolBranches',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolbranches',
			'url' => '/school/branch_list.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school',
			'type' => 'left',
			'titre' => 'SchoolRooms',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolrooms',
			'url' => '/school/room_list.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school') && isModEnabled('resource')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school',
			'type' => 'left',
			'titre' => 'SchoolSyncLog',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolsynclog',
			'url' => '/school/sync_log.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school')",
			'perms' => $canRead,
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=school',
			'type' => 'left',
			'titre' => 'SchoolReconcile',
			'mainmenu' => 'school',
			'leftmenu' => 'schoolreconcile',
			'url' => '/school/reconcile.php',
			'langs' => 'school@school',
			'position' => 1100 + $r,
			'enabled' => "isModEnabled('school')",
			'perms' => '$user->hasRight("school", "sync")',
			'target' => '',
			'user' => 0,
		);
	}

	/**
	 * Enable the module. Tables stay on disable.
	 *
	 * @param string $options Options
	 * @return int 1 if OK, 0 or -1 if KO
	 */
	public function init($options = '')
	{
		$result = $this->_load_tables('/school/sql/');
		if ($result < 0) {
			return -1;
		}
		$this->remove($options);
		return $this->_init(array(), $options);
	}

	/**
	 * Disable the module. Menus and rights go away. School data stays, and so does the cron job, which does nothing while the module is off.
	 *
	 * @param string $options Options
	 * @return int 1 if OK, 0 or -1 if KO
	 */
	public function remove($options = '')
	{
		$sql = array();
		return $this->_remove($sql, $options);
	}
}
